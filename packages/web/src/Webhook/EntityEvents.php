<?php
/**
 * The host, image and snapin webhook events, written beside the change.
 *
 * PHP version 7.4+
 *
 * @category EntityEvents
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Base\FOGBase;
use FOG\Base\FOGController;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Util\StoredSecret;

/**
 * The host, image and snapin webhook events, written beside the change.
 *
 * ADR 0051, amendment of 2026-12-21 (#3216). Nine events: created, updated
 * and deleted for a host, an image and a snapin. A caller reports a change
 * AFTER it has stored it: FOGController::save() and destroy(),
 * FOGManagerController::update() and RouteEntityDelete::_deleteRows().
 *
 * An entity event has no task, so its webhookEvents row has a NULL
 * wevTaskID. UNIQUE (wevTaskID, wevWireName) ignores NULLs, so two events of
 * one kind for one object are two rows.
 *
 * Best effort. Every method runs after the write and never throws: a
 * refused insert logs one fault line and the change stays. No transaction
 * wraps the entity save, because PDODB::transaction() turns on
 * throwOnQueryError and would change how every host, image and snapin save
 * reports its errors. The price: a crash between the save and the insert
 * loses the event.
 *
 * The payload holds ids and, for an update, the NAMES of the properties that
 * changed. It never holds a value.
 *
 * A `*.deleted` row also carries wevAudience: the owners narrowed by site who
 * could see the object before the delete (audienceBefore()). It is decided
 * while the object exists, stored beside the event and never sent.
 *
 * @category EntityEvents
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class EntityEvents extends FOGBase
{
    const HOST_CREATED = 'host.created';
    const HOST_UPDATED = 'host.updated';
    const HOST_DELETED = 'host.deleted';
    const IMAGE_CREATED = 'image.created';
    const IMAGE_UPDATED = 'image.updated';
    const IMAGE_DELETED = 'image.deleted';
    const SNAPIN_CREATED = 'snapin.created';
    const SNAPIN_UPDATED = 'snapin.updated';
    const SNAPIN_DELETED = 'snapin.deleted';

    /**
     * All nine wire names.
     *
     * @var string[]
     */
    const WIRE_NAMES = [
        self::HOST_CREATED,
        self::HOST_UPDATED,
        self::HOST_DELETED,
        self::IMAGE_CREATED,
        self::IMAGE_UPDATED,
        self::IMAGE_DELETED,
        self::SNAPIN_CREATED,
        self::SNAPIN_UPDATED,
        self::SNAPIN_DELETED
    ];

    /**
     * The classes that have events, by the first part of the wire name.
     *
     * @var array
     */
    const CLASSES = [
        'host' => Host::class,
        'image' => Image::class,
        'snapin' => Snapin::class
    ];

    /**
     * The database table of each class.
     *
     * @var array
     */
    const TABLES = [
        'hosts' => 'host',
        'images' => 'image',
        'snapins' => 'snapin'
    ];

    /**
     * The properties whose change alone sends no `*.updated`: the server's
     * own bookkeeping, written by a daemon, a check-in or a task and not by
     * a person. A change to one of them beside a user change is dropped from
     * `fields`; a change to only these sends nothing.
     *
     * @var array
     */
    const BOOKKEEPING = [
        'host' => [
            'deployed', 'pending', 'pub_key', 'sec_tok', 'prev_sec_tok',
            'sec_time', 'pingstatus', 'pingmethod', 'lastping', 'lastcheckin',
            'sbstate', 'sbstatetime', 'sbenrolled', 'sbenrollcert',
            'sbenrollvia', 'token', 'tokenlock', 'tokenlocktime',
            'agentFingerprint', 'agentNotAfter', 'agentVersion',
            'agentCheckin', 'agentUpdateState', 'sec_vouched',
            'authFailSince', 'authFailCode', 'authFailCount', 'authFailIP'
        ],
        'image' => ['deployed', 'size', 'srvsize'],
        'snapin' => ['hash', 'size']
    ];

    /**
     * The class key of an object, or null for a class with no events.
     *
     * @param mixed $obj Any value.
     *
     * @return string|null host, image or snapin.
     */
    public static function keyOf($obj)
    {
        foreach (self::CLASSES as $key => $class) {
            if ($obj instanceof $class) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Reports a stored save of a host, an image or a snapin.
     *
     * @param FOGController $obj          The object that was saved.
     * @param bool          $isNew        True for an insert.
     * @param array         $changedProps The property names the save wrote.
     *
     * @return void
     */
    public static function saved(FOGController $obj, $isNew, array $changedProps)
    {
        try {
            $key = self::keyOf($obj);
            $id = (int)$obj->get('id');
            if (null === $key || $id < 1) {
                return;
            }
            // A temporary maintenance host is not in the host list, and its
            // removal sends no event either (#3146).
            if ($obj instanceof Host && $obj->isMaintenanceOnly()) {
                return;
            }
            if ($isNew) {
                self::_write($key . '.created', $key, [$id], null);
                return;
            }
            $fields = self::fieldsOf($key, $changedProps);
            if ([] === $fields) {
                return;
            }
            self::_write($key . '.updated', $key, [$id], $fields);
        } catch (\Throwable $e) {
            self::_fault('saved', $e);
        }
    }

    /**
     * Reports a delete of hosts, images or snapins.
     *
     * @param string $class    host, image or snapin.
     * @param array  $ids      The ids that were deleted.
     * @param array  $audience audienceBefore() of those ids: [id => owner ids].
     *                         An id with no entry has an empty audience.
     *
     * @return void
     */
    public static function deleted($class, array $ids, array $audience = [])
    {
        try {
            $class = strtolower((string)$class);
            if (!isset(self::CLASSES[$class])) {
                return;
            }
            self::_write(
                $class . '.deleted',
                $class,
                self::_ids($ids),
                null,
                $audience
            );
        } catch (\Throwable $e) {
            self::_fault('deleted', $e);
        }
    }

    /**
     * Reports an object put back from Recently Deleted (#3158, D11).
     *
     * A restore creates the object again, so it sends `<class>.created`,
     * with `restored: true` in the data so a receiver can tell it from a
     * new object. A class with no events sends nothing.
     *
     * @param string $class The type, such as host.
     * @param int    $id    The restored id.
     *
     * @throws \PDOException when the write lost a deadlock
     *
     * @return void
     */
    public static function restored($class, $id)
    {
        try {
            $class = strtolower((string)$class);
            if (!isset(self::CLASSES[$class])) {
                return;
            }
            self::_write($class . '.created', $class, self::_ids([$id]), null, null, ['restored' => true]);
        } catch (\Throwable $e) {
            // A deadlock rolled back the whole restore, not only this row.
            // To go on would delete the entry of an object that is not back.
            if ($e instanceof \PDOException && 1213 === (int)($e->errorInfo[1] ?? 0)) {
                throw $e;
            }
            self::_fault('restored', $e);
        }
    }

    /**
     * Who could see each object now, before a delete removes it.
     *
     * The object is gone when the sender runs, so a site-limited owner can
     * no longer be checked against it. This asks while the rows exist, for
     * each owner of an enabled endpoint who is narrowed by site. An
     * unrestricted or unscoped owner needs no entry: it receives every
     * object. The answer is stored in webhookEvents.wevAudience and never
     * sent. On any failure the audience is empty, so a limited owner gets
     * nothing (fail closed) and one fault line is written.
     *
     * @param string $class host, image or snapin.
     * @param array  $ids   The ids about to be deleted.
     *
     * @return array [id => sorted owner ids].
     */
    public static function audienceBefore($class, array $ids)
    {
        try {
            $class = strtolower((string)$class);
            $ids = self::_ids($ids);
            if (!isset(self::CLASSES[$class]) || [] === $ids) {
                return [];
            }
            $owners = self::$DB->query(
                'SELECT DISTINCT `wepOwnerID` FROM `webhookEndpoints`'
                . ' WHERE `wepEnabled` = 1'
            )->fetch('', 'fetch_all')->get();
            if (self::$DB->error) {
                throw new \RuntimeException(
                    self::stripQueryDebug((string)self::$DB->error)
                );
            }
            $limited = [];
            foreach ((array)$owners as $row) {
                $owner = (int)$row['wepOwnerID'];
                if (Matcher::isSiteLimited($owner)) {
                    $limited[] = $owner;
                }
            }
            sort($limited);
            $audience = [];
            foreach ($ids as $id) {
                $audience[$id] = [];
                foreach ($limited as $owner) {
                    if (Matcher::objectInScope($class, $id, $owner)) {
                        $audience[$id][] = $owner;
                    }
                }
            }
            return $audience;
        } catch (\Throwable $e) {
            self::_fault('audienceBefore', $e);
            return [];
        }
    }

    /**
     * Reads the ids a write is about to touch, before the write.
     *
     * The caller gives the WHERE it will use for the write. A failed read
     * logs one fault line and answers no ids, so the write goes on and no
     * event is sent.
     *
     * @param string $table  The database table.
     * @param string $idCol  The id column.
     * @param mixed  $where  The condition text, without WHERE. Empty for
     *                       every row.
     * @param array  $params The named parameters of the condition.
     *
     * @return int[]
     */
    public static function idsBefore($table, $idCol, $where, array $params)
    {
        try {
            $where = is_scalar($where) ? (string)$where : '1=0';
            $found = self::$DB->query(
                sprintf(
                    'SELECT `%s`.`%s` AS `eventID` FROM `%s`%s',
                    $table,
                    trim((string)$idCol),
                    $table,
                    '' === trim((string)$where) ? '' : ' WHERE ' . $where
                ),
                [],
                $params
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (self::$DB->error) {
                throw new \RuntimeException(
                    self::stripQueryDebug((string)self::$DB->error)
                );
            }
            return self::_ids(array_column((array)$found, 'eventID'));
        } catch (\Throwable $e) {
            self::_fault('idsBefore', $e);
            return [];
        }
    }

    /**
     * The ids where a sealed column's plain value differs from $plain.
     *
     * A sealed value (#3156) carries a random nonce, so a fresh seal never
     * equals the stored one and SQL cannot compare them. This reads the
     * stored values and compares them opened. Best effort, as idsBefore().
     *
     * @param string $table  The database table.
     * @param string $idCol  The id column.
     * @param string $col    The sealed column.
     * @param string $where  The rows' filter, as idsBefore() takes it.
     * @param array  $params The filter's bound values.
     * @param mixed  $plain  The plain value the update writes.
     *
     * @return int[]
     */
    public static function idsWhereOpenedDiffers(
        $table,
        $idCol,
        $col,
        $where,
        array $params,
        $plain
    ) {
        try {
            $found = self::$DB->query(
                sprintf(
                    'SELECT `%s`.`%s` AS `eventID`, `%s`.`%s` AS `eventValue` FROM `%s`%s',
                    $table,
                    trim((string)$idCol),
                    $table,
                    trim((string)$col),
                    $table,
                    '' === trim((string)$where) ? '' : ' WHERE ' . $where
                ),
                [],
                $params
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (self::$DB->error) {
                throw new \RuntimeException(
                    self::stripQueryDebug((string)self::$DB->error)
                );
            }
            $ids = [];
            foreach ((array)$found as $row) {
                $stored = StoredSecret::open($row['eventValue']);
                // The same rule as SQL <=>: NULL equals only NULL.
                $same = (null === $stored || null === $plain)
                    ? $stored === $plain
                    : (string)$stored === (string)$plain;
                if (!$same) {
                    $ids[] = $row['eventID'];
                }
            }
            return self::_ids($ids);
        } catch (\Throwable $e) {
            self::_fault('idsWhereOpenedDiffers', $e);
            return [];
        }
    }

    /**
     * The class of a host, image or snapin wire name.
     *
     * @param string $wire The wire name.
     *
     * @return string host, image or snapin; '' for any other name.
     */
    public static function classOf($wire)
    {
        return in_array($wire, self::WIRE_NAMES, true)
            ? (string)strstr($wire, '.', true)
            : '';
    }

    /**
     * The class and the object id of a host, image or snapin event.
     *
     * @param string $wire    The wire name.
     * @param mixed  $payload The decoded payload.
     *
     * @return array|null [class, id], or null for any other event or a
     *                    payload with no positive id.
     */
    public static function subjectOf($wire, $payload)
    {
        $class = self::classOf($wire);
        if ('' === $class) {
            return null;
        }
        $id = is_array($payload)
            ? (int)($payload['data'][$class . 'ID'] ?? 0)
            : 0;
        return $id < 1 ? null : [$class, $id];
    }

    /**
     * Is this one of the three `*.deleted` wire names.
     *
     * @param string $wire The wire name.
     *
     * @return bool
     */
    public static function isDeleted($wire)
    {
        return in_array($wire, self::WIRE_NAMES, true)
            && '.deleted' === substr((string)$wire, -8);
    }

    /**
     * Reports a bulk update: one `*.updated` per id.
     *
     * @param string $class        host, image or snapin.
     * @param array  $ids          The ids the update matched.
     * @param array  $changedProps The property names the update wrote.
     *
     * @return void
     */
    public static function updatedMany($class, array $ids, array $changedProps)
    {
        try {
            $class = strtolower((string)$class);
            if (!isset(self::CLASSES[$class])) {
                return;
            }
            $fields = self::fieldsOf($class, $changedProps);
            if ([] === $fields) {
                return;
            }
            self::_write(
                $class . '.updated',
                $class,
                self::_ids($ids),
                $fields
            );
        } catch (\Throwable $e) {
            self::_fault('updatedMany', $e);
        }
    }

    /**
     * Sends `*.updated` for ids that changed different fields. Each id gets
     * one event that names only the fields that changed on it. Ids with the
     * same fields share one write.
     *
     * @param string               $class  host, image or snapin.
     * @param array<int, string[]> $fields Id => the property names changed.
     *
     * @return void
     */
    public static function updatedEach($class, array $fields)
    {
        $groups = [];
        foreach ($fields as $id => $props) {
            $props = self::fieldsOf(strtolower((string)$class), (array)$props);
            if ([] === $props) {
                continue;
            }
            $key = implode(',', $props);
            $groups[$key]['props'] = $props;
            $groups[$key]['ids'][] = (int)$id;
        }
        foreach ($groups as $group) {
            self::updatedMany($class, $group['ids'], $group['props']);
        }
    }

    /**
     * The class key of a table, or null when the table has no events.
     *
     * @param string $table The database table.
     *
     * @return string|null
     */
    public static function keyOfTable($table)
    {
        return self::TABLES[(string)$table] ?? null;
    }

    /**
     * The property names of a write that count for `*.updated`: sorted,
     * once each, without bookkeeping.
     *
     * @param string $class        host, image or snapin.
     * @param array  $changedProps The property names.
     *
     * @return string[]
     */
    public static function fieldsOf($class, array $changedProps)
    {
        $names = array_map('strval', array_keys(array_flip($changedProps)));
        $names = array_values(
            array_diff($names, self::BOOKKEEPING[$class] ?? [])
        );
        sort($names);
        return $names;
    }

    /**
     * The positive integer ids, once each.
     *
     * @param array $ids Any ids.
     *
     * @return int[]
     */
    private static function _ids(array $ids)
    {
        return array_values(
            array_unique(
                array_filter(
                    array_map('intval', $ids),
                    static function ($id) {
                        return $id > 0;
                    }
                )
            )
        );
    }

    /**
     * Writes one event row for each id, in multi-row INSERTs.
     *
     * @param string     $wire   The wire name.
     * @param string     $class  host, image or snapin.
     * @param int[]      $ids    The object ids.
     * @param array|null $fields The changed property names for an update.
     * @param array|null $audience For a delete: [id => owner ids]. Null for
     *                             any other event, which stores no audience.
     * @param array      $more     More data keys, such as restored.
     *
     * @return void
     */
    private static function _write(
        $wire,
        $class,
        array $ids,
        $fields,
        $audience = null,
        array $more = []
    ) {
        if ([] === $ids) {
            return;
        }
        $when = self::niceDate();
        foreach (array_chunk($ids, 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $i => $id) {
                $uuid = Outbox::uuid();
                $data = [$class . 'ID' => $id] + $more;
                if (null !== $fields) {
                    $data['fields'] = $fields;
                }
                // One placeholder per value: a native prepare refuses a name
                // used twice.
                $values[] = "(:uuid$i, NULL, :wire$i, :payload$i, :at$i, 0,"
                    . " :aud$i)";
                $params[":aud$i"] = null === $audience
                    ? null
                    : json_encode(
                        array_values(
                            array_unique(array_map('intval', $audience[$id] ?? []))
                        )
                    );
                $params[":uuid$i"] = $uuid;
                $params[":wire$i"] = $wire;
                $params[":at$i"] = $when->format('Y-m-d H:i:s');
                $params[":payload$i"] = json_encode(
                    Outbox::envelope($uuid, $wire, $when, $data),
                    JSON_UNESCAPED_SLASHES
                );
            }
            self::$DB->query(
                'INSERT INTO `webhookEvents`'
                . ' (`wevUuid`, `wevTaskID`, `wevWireName`, `wevPayload`,'
                . ' `wevOccurredAt`, `wevFannedOut`, `wevAudience`) VALUES '
                . implode(', ', $values),
                [],
                $params
            );
            if (self::$DB->error) {
                throw new \RuntimeException(
                    self::stripQueryDebug((string)self::$DB->error)
                );
            }
        }
    }

    /**
     * Writes the one fault line for an event that was not recorded.
     *
     * @param string     $what The method that failed.
     * @param \Throwable $e    What it threw.
     *
     * @return void
     */
    private static function _fault($what, \Throwable $e)
    {
        try {
            self::logFault(
                sprintf(
                    'Webhook entity event (%s) was not recorded: %s',
                    $what,
                    $e->getMessage()
                )
            );
        } catch (\Throwable $ignored) {
            // The log is best effort too.
            return;
        }
    }
}
