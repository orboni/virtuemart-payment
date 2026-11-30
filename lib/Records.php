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

/**
 * One row per order in the plugin's table (VirtueMart makes it from
 * {@see FIELDS} when the payment method is saved, and {@see schema()} adds
 * what a newer version needs): every payment page made for the order (a
 * buyer may still pay an older one), what was applied of each, the webhook
 * events taken, the page that paid the order, the status this plugin left
 * the order in, and the buyer's key back to the store.
 *
 * Read fresh every time (VirtueMart's own getDataByOrderId() keeps a copy for
 * the whole request), and written column by column: what one request saves
 * never puts back what another changed meanwhile.
 */
class Records
{
    const TABLE = '#__virtuemart_payment_plg_orboni';

    const FIELDS = [
        'id' => 'int(1) UNSIGNED NOT NULL AUTO_INCREMENT',
        'virtuemart_order_id' => 'int(1) UNSIGNED',
        'order_number' => 'char(64)',
        'virtuemart_paymentmethod_id' => 'mediumint(1) UNSIGNED',
        'payment_name' => 'varchar(5000)',
        'payment_order_total' => 'decimal(15,5) NOT NULL DEFAULT \'0.00000\'',
        'payment_currency' => 'char(3)',
        'session_id' => 'varchar(64) NOT NULL DEFAULT \'\'',
        'sessions' => 'text',
        'amount' => 'bigint NOT NULL DEFAULT \'0\'',
        'attempt' => 'int(1) NOT NULL DEFAULT \'0\'',
        'state' => 'varchar(128) NOT NULL DEFAULT \'\'',
        'paid_session' => 'varchar(64) NOT NULL DEFAULT \'\'',
        'events' => 'text',
        'token' => 'char(32) NOT NULL DEFAULT \'\'',
        'expires_at' => 'int(1) NOT NULL DEFAULT \'0\'',
        'checked_at' => 'int(1) NOT NULL DEFAULT \'0\'',
        'states' => 'text',
        'step' => 'varchar(255) NOT NULL DEFAULT \'\'',
        'left_status' => 'char(3) NOT NULL DEFAULT \'\'',
        'settled_at' => 'int(1) NOT NULL DEFAULT \'0\'',
        'order_ids' => 'text',
    ];

    /** The columns 1.0.2 added, made on a table an older version made. */
    const ADDED = ['states', 'step', 'left_status', 'settled_at', 'order_ids'];

    /** The columns kept as JSON. */
    const LISTS = ['sessions', 'events', 'states', 'order_ids'];

    const DEFAULTS = [
        'order_number' => '', 'virtuemart_paymentmethod_id' => 0, 'payment_name' => '', 'payment_order_total' => 0,
        'payment_currency' => '', 'session_id' => '', 'sessions' => [], 'amount' => 0, 'attempt' => 0, 'state' => '',
        'paid_session' => '', 'events' => [], 'token' => '', 'expires_at' => 0, 'checked_at' => 0, 'states' => [],
        'step' => '', 'left_status' => '', 'settled_at' => 0, 'order_ids' => [],
    ];

    /** Whether this request has seen the table's columns. */
    private static $schema = false;

    /**
     * @return array<string, mixed>|null
     */
    public static function get(int $orderId)
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('virtuemart_order_id').' = '.(int) $orderId)
            ->order($db->quoteName('id').' DESC');

        try {
            self::schema();
            $row = $db->setQuery($query, 0, 1)->loadAssoc();
        } catch (\Throwable $e) {
            return null; // No table yet: the method was never saved.
        }

        return is_array($row) ? self::read($row) : null;
    }

    /**
     * Saves the fields given, and only them; a row for the order is made
     * when there is none.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function save(int $orderId, array $fields)
    {
        self::schema();
        $db = self::db();
        $row = self::get($orderId);
        $now = Factory::getDate()->toSql();

        $data = (object) ['modified_on' => $now];
        foreach ($row === null ? array_merge(self::DEFAULTS, $fields) : $fields as $name => $value) {
            if (! array_key_exists($name, self::DEFAULTS)) {
                continue;
            }
            $data->$name = self::column($name, $value);
        }

        if ($row === null) {
            $data->virtuemart_order_id = $orderId;
            $data->created_on = $now;
            $db->insertObject(self::TABLE, $data);
        } else {
            $data->id = (int) $row['id'];
            $db->updateObject(self::TABLE, $data, 'id');
        }
    }

    /**
     * The order VirtueMart made again from the buyer's last one ("reuse
     * orders" deletes the pending order when it is confirmed again, with
     * this plugin's row, and makes another with a new id and number): the
     * last order's pages, kept in the buyer's session, become the new
     * order's, so a page the buyer still has open pays the order that is
     * there.
     *
     * @param  array<string, mixed>  $last  {@see \plgVmPaymentOrboni::LAST_ORDER}
     * @param  array<string, mixed>  $fields  the new order's own, saved with them
     * @return array<string, mixed>|null the new order's row, or null
     */
    public static function adopt(int $orderId, array $last, array $fields)
    {
        $previousId = isset($last['order']) ? (int) $last['order'] : 0;
        $sessions = isset($last['sessions']) ? array_values(array_filter((array) $last['sessions'], 'is_string')) : [];
        if ($previousId <= 0 || $previousId === $orderId || $sessions === [] || self::get($previousId) !== null) {
            return null;
        }
        $db = self::db();
        $gone = $db->setQuery($db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__virtuemart_orders'))
            ->where($db->quoteName('virtuemart_order_id').' = '.$previousId))->loadResult();
        if ((int) $gone !== 0) {
            return null; // Still there: its pages are its own.
        }

        $token = isset($last['token']) ? (string) $last['token'] : '';
        $ids = isset($last['order_ids']) ? array_map('intval', (array) $last['order_ids']) : [];
        self::save($orderId, array_merge($fields, [
            'sessions' => $sessions,
            'session_id' => end($sessions),
            'token' => preg_match('/^[a-f0-9]{32}$/', $token) === 1 ? $token : '',
            'order_ids' => array_values(array_unique(array_merge($ids, [$previousId]))),
            'amount' => isset($last['amount']) ? (int) $last['amount'] : 0,
            'payment_currency' => isset($last['payment_currency']) ? (string) $last['payment_currency'] : '',
            'expires_at' => isset($last['expires_at']) ? (int) $last['expires_at'] : 0,
            'checked_at' => time() - Sync::RECHECK_SECONDS + 600,
        ]));

        return self::get($orderId);
    }

    /** The order whose row has this return key, or 0. */
    public static function byToken(string $token): int
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return 0;
        }
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName('virtuemart_order_id'))
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('token').' = '.$db->quote($token))
            ->order($db->quoteName('id').' DESC');
        try {
            return (int) $db->setQuery($query, 0, 1)->loadResult();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The order a payment page was made for: the one its reference names,
     * or the one that took its row over.
     */
    public static function orderOf(string $sessionId, int $reference): int
    {
        $row = self::get($reference);
        if ($row !== null && in_array($sessionId, $row['sessions'], true)) {
            return $reference;
        }

        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['virtuemart_order_id', 'sessions']))
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('sessions').' LIKE '.$db->quote('%"'.$sessionId.'"%'))
            ->order($db->quoteName('id').' DESC');
        try {
            foreach ((array) $db->setQuery($query, 0, 5)->loadAssocList() as $found) {
                if (in_array($sessionId, json_decode((string) $found['sessions'], true) ?: [], true)) {
                    return (int) $found['virtuemart_order_id'];
                }
            }
        } catch (\Throwable $e) {
            // No table yet.
        }

        return 0;
    }

    /**
     * What the cron reads back, the longest unread first: orders of this
     * method not paid, until three days after their page closed, every 50
     * minutes; and paid ones (or ones whose payment left the chain) for two
     * days, every six hours. A new page counts as read 40 minutes before it
     * was made, so its first check comes ten minutes after it.
     *
     * @return list<int>
     */
    public static function due(int $methodId, int $limit = 50): array
    {
        $db = self::db();
        $now = time();
        $query = $db->getQuery(true)
            ->select($db->quoteName('virtuemart_order_id'))
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('virtuemart_paymentmethod_id').' = '.(int) $methodId)
            ->where($db->quoteName('session_id').' <> '.$db->quote(''))
            ->where('(('.$db->quoteName('paid_session').' = '.$db->quote('')
                .' AND '.$db->quoteName('expires_at').' > '.($now - Sync::OPEN_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::RECHECK_SECONDS).')'
                .' OR ('.$db->quoteName('settled_at').' > '.($now - Sync::SETTLED_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::SETTLED_RECHECK_SECONDS).'))')
            ->order($db->quoteName('checked_at').' ASC');

        try {
            self::schema();
            $ids = $db->setQuery($query, 0, $limit)->loadColumn();
        } catch (\Throwable $e) {
            return [];
        }

        return array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
    }

    /**
     * The columns a newer version added, on a table an older one made: the
     * plugin is installed over the old one, and the method is not saved
     * again.
     */
    public static function schema()
    {
        if (self::$schema) {
            return;
        }
        $db = self::db();
        $table = $db->replacePrefix(self::TABLE);
        $have = array_keys((array) $db->getTableColumns($table));
        if ($have === []) {
            return; // No table yet: VirtueMart makes it, with every column, when the method is saved.
        }
        $missing = array_diff(self::ADDED, $have);
        if ($missing !== []) {
            $add = [];
            foreach ($missing as $name) {
                $add[] = 'ADD '.$db->quoteName($name).' '.self::FIELDS[$name];
            }
            try {
                $db->setQuery('ALTER TABLE '.$db->quoteName($table).' '.implode(', ', $add))->execute();
            } catch (\Throwable $e) {
                // Another request added them first.
                if (array_diff(self::ADDED, array_keys((array) $db->getTableColumns($table, false))) !== []) {
                    throw $e;
                }
            }
        }
        self::$schema = true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function read(array $row): array
    {
        $row = array_merge(self::DEFAULTS, $row);
        foreach (self::LISTS as $name) {
            $row[$name] = json_decode((string) $row[$name], true) ?: [];
        }
        // 1.0.1 and before kept only the last state applied, with its page.
        $last = explode(':', (string) $row['state'], 2);
        if ($row['states'] === [] && count($last) === 2) {
            $row['states'] = [$last[0] => $last[1]];
        }

        return $row;
    }

    /** @param  mixed  $value */
    private static function column(string $name, $value)
    {
        switch ($name) {
            case 'sessions':
                return (string) json_encode(array_values(array_unique((array) $value)));
            case 'events':
            case 'order_ids':
                return (string) json_encode(array_values((array) $value));
            case 'states':
                return (string) json_encode((object) $value);
            case 'virtuemart_paymentmethod_id':
            case 'amount':
            case 'attempt':
            case 'expires_at':
            case 'checked_at':
            case 'settled_at':
                return (int) $value;
            case 'payment_order_total':
                return (float) $value;
            default:
                return (string) $value;
        }
    }

    private static function db()
    {
        return Factory::getContainer()->get('DatabaseDriver');
    }
}
