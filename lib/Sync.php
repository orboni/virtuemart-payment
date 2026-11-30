<?php

/**
 * Orboni for VirtueMart.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */

namespace Orboni\VirtueMart;

defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/**
 * The one place an order changes for a payment: the webhook, the buyer's
 * return, the admin's order view and the cron all come here. Under the
 * order's lock each payment page is read as Orboni shows it now, and the
 * order follows it, whatever arrives first, twice or out of order.
 *
 * - complete + paid → the method's "paid" status (Confirmed by default), the
 *   buyer notified;
 * - on its way (processing), short of the amount (partially_paid) or held for
 *   the merchant's review (held) → a line in the order's history, the order
 *   left waiting;
 * - expired with nothing paid → the method's "cancelled" status, if it is
 *   still the order's own page and the order still waits for payment;
 * - a paid order goes back to waiting only when Orboni says money that paid
 *   it left the chain (the `payment_reversed` event, or the page's
 *   `review_reason`); nothing else downgrades it. Whichever of its pages is
 *   paid in full after that pays it again;
 * - an order whose status was changed in the store before its payment came
 *   is paid all the same, with a word to check it was not paid twice; one
 *   already confirmed, shipped or completed keeps its status.
 *
 * Each change is a line of the order's history (VirtueMart's own work, which
 * goes first) and what this plugin keeps of the page, in one transaction:
 * what was not all done is done by the next call, which Orboni makes by
 * sending the webhook again, the buyer by coming back, or the cron, for three
 * days after the page closed (two after a payment). The webhook's event is
 * taken last.
 */
class Sync
{
    const REVERSED = 'checkout.session.payment_reversed';

    const EXTRA = 'checkout.session.extra_received';

    /** Webhook events remembered per order, so a retry or a replay adds nothing twice. */
    const EVENTS_KEPT = 30;

    /** The order's newest pages that are read back. */
    const PAGES_READ = 10;

    /** Seconds between two reads of the same order by the cron. */
    const RECHECK_SECONDS = 3000;

    /** An unpaid order is read back until this long after its page closed. */
    const OPEN_SECONDS = 259200;

    /** A paid order, or one whose payment left the chain, is read back this long… */
    const SETTLED_SECONDS = 172800;

    /** …every this many seconds. */
    const SETTLED_RECHECK_SECONDS = 21600;

    /** What a call did: the page was applied. */
    const RECEIVED = 'received';

    /** The event was taken before. */
    const DUPLICATE = 'duplicate';

    /** Not this order's page, or no such order. */
    const NONE = 'ignored';

    /** Another request has the order. */
    const BUSY = 'busy';

    /** Orboni could not be asked, or no secret key is saved. */
    const UNAVAILABLE = 'unavailable';

    /** VirtueMart did not save it all: the next call does the rest. */
    const FAILED = 'failed';

    /** A page that was paid while another paid the order. */
    const TWICE = 'twice';

    /** Seconds a request waits for another holding the same order. */
    const LOCK_WAIT = 5;

    /** Statuses of an order not confirmed yet, which a payment moves on to "paid". */
    const UNCONFIRMED = ['P', 'U', 'X', 'D'];

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * The pages read back in this request, by id, as Orboni showed them.
     *
     * @var array<string, array<string, mixed>>
     */
    public $read = [];

    /** @var \plgVmPaymentOrboni */
    private $plugin;

    /** The lock this request holds while it works on an order. */
    private $lock = '';

    /**
     * The step whose transaction is open, finished by finish() if another
     * extension ends the request inside it.
     *
     * @var array<string, mixed>|null
     */
    private static $open = null;

    public function __construct(\plgVmPaymentOrboni $plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * One of the order's pages, as Orboni shows it now, onto the order.
     *
     * @param  string  $event  the webhook's type, when a webhook brought it
     * @param  string  $eventId  the webhook event's id, when a webhook brought it
     * @return string one of the constants above
     */
    public function sync(int $orderId, string $sessionId, string $event = '', string $eventId = ''): string
    {
        return $this->locked($orderId, function (array $record, $bt) use ($orderId, $sessionId, $event, $eventId) {
            if (! in_array($sessionId, $record['sessions'], true)) {
                return self::NONE;
            }
            if ($eventId !== '' && in_array($eventId, $record['events'], true)) {
                return self::DUPLICATE;
            }

            $session = $this->api($record)->getSession($sessionId);
            $this->read[$sessionId] = $session;
            if (! $this->belongs($orderId, $bt, $record, $session)) {
                $this->plugin->log(sprintf('Order %d: session %s is not this order\'s; left alone.', $orderId, isset($session['id']) ? (string) $session['id'] : ''), true);

                return self::NONE;
            }

            $this->apply($orderId, $bt, $record, $session, $event);

            if ($eventId !== '') {
                $record = Records::get($orderId) ?: $record;
                Records::save($orderId, ['events' => array_slice(array_merge($record['events'], [$eventId]), -self::EVENTS_KEPT)]);
            }

            return self::RECEIVED;
        });
    }

    /**
     * The order's newest pages, the oldest of them first: a buyer may have
     * paid any of them. Stops at the first Orboni does not answer for.
     *
     * @return string NONE for an order with no page, BUSY, UNAVAILABLE or
     *                FAILED when a page could not be applied, RECEIVED otherwise
     */
    public function check(int $orderId): string
    {
        $record = Records::get($orderId);
        if ($record === null || $record['sessions'] === []) {
            return self::NONE;
        }

        $failed = '';
        foreach (array_slice($record['sessions'], -self::PAGES_READ) as $sessionId) {
            $one = $this->sync($orderId, (string) $sessionId);
            if (in_array($one, [self::BUSY, self::UNAVAILABLE, self::FAILED], true)) {
                $failed = $one;
            }
            if ($one === self::UNAVAILABLE) {
                break;
            }
        }

        return $failed !== '' ? $failed : self::RECEIVED;
    }

    /**
     * A page made for the order, added to its row with the fields given,
     * under the order's lock: a sync running meanwhile keeps its changes,
     * and the page is never lost.
     *
     * @param  array<string, mixed>  $fields
     */
    public function addPage(int $orderId, string $sessionId, array $fields)
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            $got = (int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() === 1;
        } catch (\Throwable $e) {
            $got = false;
        }

        try {
            $record = Records::get($orderId);
            $sessions = $record !== null ? $record['sessions'] : [];
            $sessions[] = $sessionId;
            Records::save($orderId, array_merge($fields, ['sessions' => $sessions]));
        } finally {
            if ($got) {
                $this->release($name);
            }
        }
    }

    /**
     * This order's page: made for it by this store (or for the order it was
     * made again from). The webhook checks the same before reading anything
     * back, and a page read back is checked again here.
     *
     * @param  object  $bt  the order's details (VirtueMart's BT row)
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    public function belongs(int $orderId, $bt, array $record, array $session): bool
    {
        $id = isset($session['id']) ? (string) $session['id'] : '';
        $reference = isset($session['client_reference_id']) ? (string) $session['client_reference_id'] : '';
        $metadata = isset($session['metadata']) && is_array($session['metadata']) ? $session['metadata'] : [];
        $ours = $reference === (string) $orderId
            || (ctype_digit($reference) && in_array((int) $reference, array_map('intval', $record['order_ids']), true));

        return $id !== ''
            && $ours
            && $this->plugin->isOrboniMethod((int) $bt->virtuemart_paymentmethod_id)
            && in_array($id, $record['sessions'], true)
            && (isset($metadata['virtuemart_site']) ? (string) $metadata['virtuemart_site'] : '') === $this->plugin->siteKey();
    }

    /**
     * The work with the order's row and the order, under a database lock:
     * the webhook, the buyer's return and the cron can land in the same
     * second.
     *
     * @param  callable(array<string, mixed>, object): string  $work
     */
    private function locked(int $orderId, callable $work): string
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            if ((int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() !== 1) {
                return self::BUSY;
            }
        } catch (\Throwable $e) {
            $this->plugin->log(sprintf('Order %d: it could not be locked: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        }
        $this->lock = $name;

        try {
            $record = Records::get($orderId);
            if ($record === null) {
                return self::NONE;
            }
            $order = \VmModel::getModel('orders')->getOrder($orderId);
            if (empty($order['details']['BT'])) {
                $this->plugin->log(sprintf('Order %d is gone from VirtueMart; its payment pages left alone.', $orderId), true);

                return self::NONE;
            }

            return $work($record, $order['details']['BT']);
        } catch (ApiException $e) {
            $this->plugin->log(sprintf('Order %d: Orboni could not be asked: %s', $orderId, $e->getMessage()), true);

            return self::UNAVAILABLE;
        } catch (\Throwable $e) {
            $this->plugin->log(sprintf('Order %d: not all was saved, the next call does the rest: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        } finally {
            $this->lock = '';
            $this->release($name);
        }
    }

    /**
     * @param  array<string, mixed>  $record
     *
     * @throws ApiException when the order's method has no secret key
     */
    private function api(array $record): Api
    {
        $method = $this->plugin->method((int) $record['virtuemart_paymentmethod_id']);
        $secret = $method !== null ? trim((string) $method->secret_key) : '';
        if ($secret === '') {
            throw new ApiException('no secret key is saved', 'not_configured', 0);
        }

        return new Api($secret);
    }

    /**
     * "status:payment_status".
     *
     * @param  array<string, mixed>  $session
     */
    private function state(array $session): string
    {
        return (isset($session['status']) ? (string) $session['status'] : '').':'.(isset($session['payment_status']) ? (string) $session['payment_status'] : '');
    }

    /**
     * @param  object  $bt
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private function apply(int $orderId, $bt, array $record, array $session, string $event)
    {
        $method = $this->plugin->method((int) $bt->virtuemart_paymentmethod_id);
        if ($record['paid_session'] !== '') {
            $this->afterPaid($orderId, $bt, $record, $session, $event);

            return;
        }

        $id = (string) $session['id'];
        $state = $this->state($session);
        $last = isset($record['states'][$id]) ? (string) $record['states'][$id] : '';
        if ($last === $state) {
            return;
        }
        if ($state === 'complete:paid') {
            // A page paid while another paid the order pays it once that one is taken back.
            $this->complete($orderId, $bt, $record, $method, $session);

            return;
        }

        $status = isset($session['status']) ? (string) $session['status'] : '';
        $payment = isset($session['payment_status']) ? (string) $session['payment_status'] : '';
        switch ($payment) {
            case 'processing':
                $this->step($orderId, $bt, $record, $session, null, Text::_('PLG_VMPAYMENT_ORBONI_NOTE_PROCESSING'));

                return;

            case 'partially_paid':
                $this->step($orderId, $bt, $record, $session, null, Text::sprintf(
                    $status === 'expired' ? 'PLG_VMPAYMENT_ORBONI_NOTE_PARTLY_CLOSED' : 'PLG_VMPAYMENT_ORBONI_NOTE_PARTLY',
                    Currencies::money($session, 'amount_received'),
                    Currencies::money($session, 'amount_due')
                ));

                return;

            case 'held':
                $this->step($orderId, $bt, $record, $session, null, Text::sprintf(
                    'PLG_VMPAYMENT_ORBONI_NOTE_HELD',
                    isset($session['review_reason']) ? (string) $session['review_reason'] : '—'
                ));

                return;
        }

        // What was on its way is no longer on the chain, and nothing is paid.
        $gone = (explode(':', $last, 2)[1] ?? '') === 'processing';

        // A newer page (the buyer came back and confirmed again) still counts.
        if ($status === 'expired' && $payment === 'unpaid' && $record['session_id'] === $id
            && (string) $bt->order_status === $this->plugin->statusPending($method)) {
            $this->step($orderId, $bt, $record, $session, $this->plugin->statusCanceled($method),
                ($gone ? Text::_('PLG_VMPAYMENT_ORBONI_NOTE_GONE').' ' : '').Text::_('PLG_VMPAYMENT_ORBONI_NOTE_EXPIRED'));

            return;
        }
        if ($gone) {
            $this->step($orderId, $bt, $record, $session, null, Text::_('PLG_VMPAYMENT_ORBONI_NOTE_GONE'));

            return;
        }

        $this->keep($orderId, $record, $session);
    }

    /**
     * @param  object  $bt
     * @param  array<string, mixed>  $record
     * @param  object|null  $method
     * @param  array<string, mixed>  $session
     */
    private function complete(int $orderId, $bt, array $record, $method, array $session)
    {
        $id = (string) $session['id'];
        $asked = isset($session['amount_total']) ? (int) $session['amount_total'] : 0;
        $askedIn = strtoupper(isset($session['currency']) ? (string) $session['currency'] : '');
        [$due, $currency] = $this->plugin->due($bt, $method);

        // The order was edited to cost more (or another currency) after the buyer was sent to pay.
        if ($askedIn !== $currency || $asked < $due) {
            $this->step($orderId, $bt, $record, $session, null, Text::sprintf(
                'PLG_VMPAYMENT_ORBONI_NOTE_TOTAL_CHANGED',
                Currencies::format($asked, $askedIn),
                Currencies::format($due, $currency)
            ));

            return;
        }

        $current = (string) $bt->order_status;
        $pending = $this->plugin->statusPending($method);
        $canceled = $this->plugin->statusCanceled($method);
        // 1.0.1 and before kept no status: what they left was Pending or Cancelled.
        $byHand = $record['left_status'] !== ''
            ? $current !== (string) $record['left_status']
            : ! in_array($current, ['P', $pending, $canceled], true);
        $note = $this->paidNote($session);
        if ($byHand) {
            // Its status changed in the store, not by this plugin: it may have been paid another way.
            $note .= ' '.Text::_('PLG_VMPAYMENT_ORBONI_NOTE_BY_HAND');
        }

        // Confirmed, shipped or completed by hand before the money came: kept as it is.
        $moves = in_array($current, array_merge(self::UNCONFIRMED, [$pending, $canceled]), true);
        $this->step($orderId, $bt, $record, $session, $moves ? $this->plugin->statusSuccess($method) : $current, $note, $moves, [
            'paid_session' => $id,
            'settled_at' => time(),
        ]);
        $this->plugin->log(sprintf('Order %d: paid by session %s.', $orderId, $id));
    }

    /**
     * What Orboni says of an order already paid. A page that only reads as
     * not paid changes nothing: money left the chain when Orboni says so.
     *
     * @param  object  $bt
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function afterPaid(int $orderId, $bt, array $record, array $session, string $event)
    {
        $id = (string) $session['id'];
        $state = $this->state($session);
        $last = isset($record['states'][$id]) ? (string) $record['states'][$id] : '';
        $paidHere = $state === 'complete:paid';
        $new = ($last === self::TWICE ? 'complete:paid' : $last) !== $state;

        if ($record['paid_session'] !== $id) {
            if ($paidHere && $new) {
                // Another of the order's pages was paid too: the buyer paid twice.
                $this->step($orderId, $bt, $record, $session, null, Text::sprintf(
                    'PLG_VMPAYMENT_ORBONI_NOTE_PAID_TWICE',
                    $id,
                    Currencies::money($session, 'amount_received')
                ), false, [], self::TWICE);
                $this->plugin->log(sprintf('Order %d: paid twice, again by session %s.', $orderId, $id), true);
            } elseif ($new && $last !== self::TWICE) {
                $this->keep($orderId, $record, $session);
            }

            return;
        }

        $left = ! $paidHere && ($event === self::REVERSED || (isset($session['review_reason']) ? (string) $session['review_reason'] : '') === 'reversed');
        if ($left && $new) {
            // Unpaid again here, so the page that is paid in full next, this one or another, pays it.
            $method = $this->plugin->method((int) $bt->virtuemart_paymentmethod_id);
            $this->step($orderId, $bt, $record, $session, $this->plugin->statusPending($method), Text::sprintf(
                'PLG_VMPAYMENT_ORBONI_NOTE_REVERSED',
                Currencies::money($session, 'amount_received')
            ), false, ['paid_session' => '', 'settled_at' => time()]);
            $this->plugin->log(sprintf('Order %d: payment reversed on session %s.', $orderId, $id), true);
        } elseif ($new) {
            $this->keep($orderId, $record, $session);
        }

        if ($event === self::EXTRA) {
            \VmModel::getModel('orders')->_updateOrderHist($orderId, (string) $bt->order_status, 0, Text::sprintf(
                'PLG_VMPAYMENT_ORBONI_NOTE_EXTRA',
                Currencies::money($session, 'amount_received')
            ));
        }
    }

    /**
     * Keeps what was applied for the page, with nothing for the order.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function keep(int $orderId, array $record, array $session)
    {
        Records::save($orderId, ['states' => [(string) $session['id'] => $this->state($session)] + $record['states']]);
    }

    /**
     * A line in the order's history, with a new status or under the one it
     * has (`$status` null: a note for the store), and what this plugin keeps
     * of the page, in one transaction; the plugin's part is saved first.
     *
     * VirtueMart swallows its own failures to save an order and goes on to
     * write the history line and the mail, so the step counts only when the
     * order has the status and the line is there. A mark saved before it
     * names the line: when both were written and the rest was not (a
     * request ended halfway), the next call finds them by the mark and saves
     * only the rest, so the buyer is never told twice. When another
     * extension fails after VirtueMart saved the order, the step is kept.
     *
     * @param  object  $bt
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     * @param  array<string, mixed>  $fields  saved with it
     * @param  string  $kept  what is kept as applied, the page's state if empty
     */
    private function step(int $orderId, $bt, array $record, array $session, $status, string $comment, bool $notify = false, array $fields = [], string $kept = '')
    {
        $db = self::db();
        $id = (string) $session['id'];
        $state = $this->state($session);
        $current = (string) $bt->order_status;
        $target = $status !== null ? (string) $status : $current;
        $fields['states'] = [$id => $kept !== '' ? $kept : $state] + $record['states'];
        $fields['step'] = '';
        if ($status !== null) {
            $fields['left_status'] = $target;
        }

        $mark = explode('|', (string) $record['step']);
        if (count($mark) === 4 && $mark[0] === $id && $mark[1] === $state && $this->written($orderId, (int) $mark[2], $mark[3], $target)) {
            Records::save($orderId, $fields);

            return;
        }

        $since = $this->lastHistoryId($orderId);
        $hash = sha1(self::stored($comment));
        Records::save($orderId, ['step' => implode('|', [$id, $state, $since, $hash])]);

        self::$open = ['sync' => $this, 'order' => $orderId, 'since' => $since, 'hash' => $hash, 'status' => $target];
        static $guard = false;
        if (! $guard) {
            $guard = true;
            register_shutdown_function([self::class, 'finish']);
        }

        $db->transactionStart(true);
        try {
            // First, so a row the database refuses stops the step before VirtueMart mails anyone.
            Records::save($orderId, $fields);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }

        $failure = null;
        try {
            $orders = \VmModel::getModel('orders');
            if ($status !== null && ($target !== $current || $notify)) {
                $orders->updateStatusForOneOrder($orderId, ['order_status' => $target, 'customer_notified' => $notify ? 1 : 0, 'comments' => $comment], true);
            } else {
                $orders->_updateOrderHist($orderId, $current, 0, $comment);
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }

        try {
            if (! $this->written($orderId, $since, $hash, $target) || ! $this->holdsLock()) {
                throw $failure ?: new \RuntimeException('VirtueMart did not save the order\'s status and history');
            }
            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }
        self::$open = null;

        if ($failure !== null) {
            $this->plugin->log(sprintf('Order %d: VirtueMart saved it, then another extension failed: %s', $orderId, $failure->getMessage()), true);
        }
    }

    /**
     * Another extension ended the request inside a step: kept whole when
     * VirtueMart saved the order, or none of it. On the test's Joomla 5.4
     * the database connection was gone by then (Joomla connected again),
     * and the open transaction with it: nothing is kept, and the answer is
     * a 503, so Orboni sends the webhook again.
     */
    public static function finish()
    {
        $open = self::$open;
        self::$open = null;
        if ($open === null) {
            return;
        }

        $sync = $open['sync'];
        $db = self::db();
        try {
            if ($sync->written($open['order'], $open['since'], $open['hash'], $open['status'])) {
                $db->transactionCommit(true);
                $sync->plugin->log(sprintf('Order %d: another extension ended the request after VirtueMart saved it; kept.', $open['order']), true);
            } else {
                $db->transactionRollback(true);
                if (! headers_sent()) {
                    http_response_code(503);
                }
                $sync->plugin->log(sprintf('Order %d: another extension ended the request inside the step; nothing kept, the next call does it.', $open['order']), true);
            }
        } catch (\Throwable $e) {
            $sync->plugin->log(sprintf('Order %d: the request ended halfway: %s', $open['order'], $e->getMessage()), true);
        }
    }

    /** Whether the order has the status, with a line of its history after `$since` that has the comment hashed. */
    public function written(int $orderId, int $since, string $hash, string $status): bool
    {
        $db = self::db();
        $now = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('order_status'))
            ->from($db->quoteName('#__virtuemart_orders'))
            ->where($db->quoteName('virtuemart_order_id').' = '.$orderId))->loadResult();
        if ((string) $now !== $status) {
            return false;
        }

        $lines = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('comments'))
            ->from($db->quoteName('#__virtuemart_order_histories'))
            ->where($db->quoteName('virtuemart_order_id').' = '.$orderId)
            ->where($db->quoteName('virtuemart_order_history_id').' > '.$since))->loadColumn();
        foreach ((array) $lines as $line) {
            if (hash_equals($hash, sha1((string) $line))) {
                return true;
            }
        }

        return false;
    }

    private function lastHistoryId(int $orderId): int
    {
        $db = self::db();

        return (int) $db->setQuery($db->getQuery(true)
            ->select('MAX('.$db->quoteName('virtuemart_order_history_id').')')
            ->from($db->quoteName('#__virtuemart_order_histories'))
            ->where($db->quoteName('virtuemart_order_id').' = '.$orderId))->loadResult();
    }

    /**
     * Whether this request still holds the order's lock: Joomla connects
     * again by itself when the connection drops, and the lock and the
     * transaction go with the old one.
     */
    private function holdsLock(): bool
    {
        $db = self::db();

        return $this->lock !== ''
            && (int) $db->setQuery('SELECT IS_USED_LOCK('.$db->quote($this->lock).') = CONNECTION_ID()')->loadResult() === 1;
    }

    private function release(string $name)
    {
        $db = self::db();
        try {
            $db->setQuery('SELECT RELEASE_LOCK('.$db->quote($name).')')->execute();
        } catch (\Throwable $e) {
            // The connection is gone, and its lock with it.
        }
    }

    /** One lock per order, apart from other sites on the same database server. */
    private function lockName(int $orderId): string
    {
        $db = self::db();

        return 'orboni_vm_'.substr(md5(Factory::getApplication()->get('db').'|'.$db->getPrefix()), 0, 10).'_'.$orderId;
    }

    /** The comment as VirtueMart keeps it in the order's history. */
    private static function stored(string $comment): string
    {
        return trim(nl2br(trim($comment)));
    }

    /**
     * "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…."
     *
     * @param  array<string, mixed>  $session
     */
    private function paidNote(array $session): string
    {
        $payment = isset($session['payment']) && is_array($session['payment']) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.Text::_('PLG_VMPAYMENT_ORBONI_NOTE_TEST') : '';
        $late = ! empty($session['paid_late']) ? ' '.Text::_('PLG_VMPAYMENT_ORBONI_NOTE_LATE') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            $chain = isset($payment['chain']) ? (string) $payment['chain'] : '';

            return Text::sprintf(
                'PLG_VMPAYMENT_ORBONI_NOTE_PAID_WITH',
                (string) $payment['amount'],
                (string) $payment['coin'],
                isset(self::CHAIN_NAMES[$chain]) ? self::CHAIN_NAMES[$chain] : ucfirst($chain),
                Currencies::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return Text::sprintf('PLG_VMPAYMENT_ORBONI_NOTE_PAID', Currencies::money($session, 'amount_received'), (string) $session['id']).$test.$late;
    }

    private static function db()
    {
        return Factory::getContainer()->get('DatabaseDriver');
    }
}
