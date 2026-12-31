<?php
/**
 * Captures and restores managed printers and their assignments.
 *
 * PHP version 7.4+
 *
 * @category PrinterSnapshot
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Service\RemoteHostPrinterApply;

/**
 * Printer snapshot handler. The caller owns the database transaction.
 */
class PrinterSnapshot extends FOGBase
{
    /** The complete managed configuration, including its original identity. */
    private const FIELDS = [
        'pID', 'pAlias', 'pDesc', 'pPort', 'pDefFile', 'pModel', 'pConfig',
        'pConfigFile', 'pIP', 'pURI'
    ];

    /** Assignments without their surrogate row IDs. */
    private const LINKS = [
        'printerAssoc' => [
            'fields' => ['paPrinterID', 'paHostID', 'paIsDefault', 'paAppliedAt', 'paError'],
            'owner' => ['hosts', 'hostID', 'host'],
            'default' => 'paIsDefault'
        ],
        'groupPrinterAssoc' => [
            'fields' => ['gpaPrinterID', 'gpaGroupID', 'gpaIsDefault'],
            'owner' => ['groups', 'groupID', 'group'],
            'default' => 'gpaIsDefault'
        ],
        'bundleItems' => [
            'fields' => ['biItemID', 'biBundleID', 'biType', 'biSequence', 'biState'],
            'owner' => ['bundles', 'bID', 'bundle']
        ]
    ];

    /**
     * LINKS as this server's schema has it.
     *
     * `defaults` fills a field that a snapshot made before it does not have.
     *
     * @return array
     */
    private static function _links()
    {
        $links = self::LINKS;
        // The column comes with a schema step that may not have run yet.
        if (RemoteHostPrinterApply::supported()) {
            $links['printerAssoc']['fields'][] = 'paRemoteApplied';
            $links['printerAssoc']['defaults'] = ['paRemoteApplied' => 0];
        }
        return $links;
    }

    /**
     * Captures the locked printer and locks the assignments before deletion.
     *
     * @param array $row the live printer
     *
     * @return string
     */
    public static function capture(array $row)
    {
        $id = (int)$row['pID'];
        $tables = [];
        foreach (self::_links() as $table => $definition) {
            $tables[$table] = self::_scopedLinkRows($table, $definition, $id, true);
        }
        return RowSnapshot::encode('printers', self::_pick($row, self::FIELDS), $tables);
    }

    /**
     * Throws when a link of the printer reaches a host, group or bundle the
     * caller may not change. The check capture() makes, without its locks,
     * so a refused delete is known before any listener runs.
     *
     * @param int $id the printer ID
     *
     * @throws \Exception code 403 for a link outside the caller's sites
     *
     * @return void
     */
    public static function assertDeleteInScope($id)
    {
        foreach (self::_links() as $table => $definition) {
            self::_scopedLinkRows($table, $definition, (int)$id, false);
        }
    }

    /**
     * Reads one link table of the printer and throws when a row reaches a
     * host, group or bundle outside the caller's sites. capture() and
     * assertDeleteInScope() share it, so the two checks cannot drift.
     *
     * @param string $table      the link table, a key of LINKS
     * @param array  $definition its LINKS entry
     * @param int    $id         the printer ID
     * @param bool   $lock       true: every field, ordered, FOR UPDATE
     *
     * @throws \Exception code 403 for a link outside the caller's sites
     *
     * @return array the link rows
     */
    private static function _scopedLinkRows($table, array $definition, $id, $lock)
    {
        $fields = $definition['fields'];
        $predicate = '`' . $fields[0] . '` = :id';
        $bind = [':id' => $id];
        if ('bundleItems' === $table) {
            $predicate .= ' AND `biType` = :type';
            $bind[':type'] = BundleItem::TYPE_PRINTER;
        }
        $columns = $lock ? implode('`,`', $fields) : $fields[1];
        $sql = 'SELECT `' . $columns . '` FROM `' . $table . '` WHERE ' . $predicate;
        // The lock has no ORDER BY; the rows are sorted here (#3327). An
        // ORDER BY can make the server scan another index and lock the rows
        // of other printers. The owner checks of the table before read
        // without a lock, so on MariaDB 11.6+ any such row that another
        // connection changed since raises error 1020.
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $rows = self::_rows($sql, $bind);
        if ($lock) {
            usort($rows, static function ($a, $b) use ($fields) {
                return $a[$fields[1]] <=> $b[$fields[1]];
            });
        }
        foreach ($rows as $link) {
            self::_assertOwnerScope($definition['owner'][2], (int)$link[$fields[1]]);
        }
        return $rows;
    }

    /**
     * The report of a restore that skipped nothing.
     *
     * @return array skipped: [], defaultOff: []
     */
    public static function emptyReport()
    {
        return ['skipped' => [], 'defaultOff' => []];
    }

    /**
     * Restores the printer and every assignment that can still be restored.
     *
     * A host, group or bundle that is gone, or outside the caller's sites,
     * is skipped. A default flag that would give a host a second default
     * printer is restored off. The printer itself throws before commit when
     * its ID or name is taken.
     *
     * @param int    $id      the archived printer ID
     * @param string $name    the archived printer name
     * @param string $encoded the stored snapshot
     *
     * @return array skipped: [type, id, reason]; defaultOff: [type, id, name]
     */
    public static function restore($id, $name, $encoded)
    {
        $snapshot = json_decode($encoded, true);
        if (isset($snapshot['version'])) {
            if (1 !== $snapshot['version'] || 'printers' !== ($snapshot['root']['table'] ?? null)) {
                throw new \RuntimeException(_('The printer snapshot is incomplete or invalid.'), 409);
            }
            $snapshot = ['printer' => $snapshot['root']['row'], 'links' => $snapshot['tables']];
        }
        $row = $snapshot['printer'] ?? null;
        if (!is_array($row) || (int)($row['pID'] ?? 0) !== $id
            || ($row['pAlias'] ?? null) !== $name
        ) {
            throw new \RuntimeException(_('The printer snapshot is incomplete or invalid.'), 409);
        }
        if (self::_rows('SELECT `pID` FROM `printers` WHERE `pID` = :id FOR UPDATE', [':id' => $id])) {
            throw new \RuntimeException(_('The original printer ID is already in use.'), 409);
        }
        if (self::_rows('SELECT `pID` FROM `printers` WHERE `pAlias` = :name FOR UPDATE', [':name' => $name])) {
            throw new \RuntimeException(_('The original printer name is already in use.'), 409);
        }

        $links = [];
        $definitions = self::_links();
        foreach ($definitions as $table => $definition) {
            $rows = $snapshot['links'][$table] ?? null;
            if (!is_array($rows)) {
                throw new \RuntimeException(_('The printer snapshot is missing assignment data.'), 409);
            }
            $fields = $definition['fields'];
            foreach ($rows as $link) {
                $link = self::_pick($link + ($definition['defaults'] ?? []), $fields);
                if ((int)$link[$fields[0]] !== $id
                    || ('bundleItems' === $table && BundleItem::TYPE_PRINTER !== $link['biType'])
                ) {
                    throw new \RuntimeException(_('The printer snapshot contains an invalid assignment.'), 409);
                }
                $links[$table][] = $link;
            }
        }

        RowSnapshot::insert('printers', self::_pick($row, self::FIELDS));
        $report = self::emptyReport();
        foreach ($links as $table => $rows) {
            foreach ($rows as $link) {
                self::_restoreLink($table, $definitions[$table], $link, $report);
            }
        }
        return $report;
    }

    /**
     * Restores one assignment, or records why it was skipped.
     *
     * @param string $table      the assignment table
     * @param array  $definition the table definition
     * @param array  $row        the archived assignment
     * @param array  $report     the skipped and default-off lists
     *
     * @return void
     */
    private static function _restoreLink($table, array $definition, array $row, array &$report)
    {
        list($printer, $owner) = $definition['fields'];
        list($ownerTable, $ownerKey, $node) = $definition['owner'];
        $ownerID = (int)$row[$owner];
        $found = self::_rows(
            'SELECT * FROM `' . $ownerTable
            . '` WHERE `' . $ownerKey . '` = :id FOR UPDATE',
            [':id' => $ownerID]
        );
        if (!$found) {
            $report['skipped'][] = ['type' => $node, 'id' => $ownerID, 'reason' => 'missing'];
            return;
        }
        if (!self::_ownerInScope($node, $ownerID)) {
            $report['skipped'][] = ['type' => $node, 'id' => $ownerID, 'reason' => 'scope'];
            return;
        }
        $where = '`' . $owner . '` = :owner';
        $bind = [':owner' => $ownerID];
        $default = $definition['default'] ?? null;
        if ('bundle' === $node) {
            $where .= ' AND `biType` = :type';
            $bind[':type'] = BundleItem::TYPE_PRINTER;
        }
        $columns = $default ? '`' . $printer . '`,`' . $default . '`' : '`' . $printer . '`';
        $existing = self::_rows(
            'SELECT ' . $columns . ' FROM `' . $table . '` WHERE ' . $where . ' FOR UPDATE',
            $bind
        );
        foreach ($existing as $assignment) {
            if ('bundle' !== $node || (int)$assignment[$printer] !== (int)$row[$printer]) {
                continue;
            }
            $report['skipped'][] = ['type' => $node, 'id' => $ownerID, 'reason' => 'assigned'];
            return;
        }
        if ('bundle' !== $node) {
            // The owner has no row for this printer: its ID was free.
            if ($default && (int)$row[$default] > 0) {
                foreach ($existing as $assignment) {
                    if ((int)$assignment[$default] > 0) {
                        $row[$default] = 0;
                        $label = ['hosts' => 'hostName', 'groups' => 'groupName'][$ownerTable];
                        $report['defaultOff'][] = [
                            'type' => $node,
                            'id' => $ownerID,
                            'name' => (string)($found[0][$label] ?? '')
                        ];
                        break;
                    }
                }
            }
            // The applied state and the last error belong to the old run.
            if ('printerAssoc' === $table) {
                $row['paAppliedAt'] = null;
                $row['paError'] = '';
            }
        } else {
            $max = self::_rows(
                'SELECT COALESCE(MAX(`biSequence`), 0) AS `m` FROM `bundleItems`'
                . ' WHERE `biBundleID` = :owner',
                [':owner' => $ownerID]
            );
            $row['biSequence'] = (int)($max[0]['m'] ?? 0) + 1;
        }
        RowSnapshot::insert($table, $row);
    }

    /**
     * Whether the caller may change the linked host, group or bundle.
     *
     * Only a scope refusal (code 403) means "no". A database error
     * propagates, so the restore rolls back and a failed check is never
     * reported as an owner outside the caller's sites.
     *
     * @param string $node the owner node
     * @param int    $id   the owner ID
     *
     * @throws \Exception anything but a scope refusal
     *
     * @return bool
     */
    private static function _ownerInScope($node, $id)
    {
        try {
            self::_assertOwnerScope($node, $id);
        } catch (\Exception $e) {
            if ($e instanceof \PDOException || 403 !== (int)$e->getCode()) {
                throw $e;
            }
            return false;
        }
        return true;
    }

    /**
     * Enforces the linked host, group or bundle scope.
     *
     * @param string $node the owner node
     * @param int    $id   the owner ID
     *
     * @return void
     */
    private static function _assertOwnerScope($node, $id)
    {
        if (!Authorization::objectInScope($node, $id)) {
            throw new \RuntimeException(_('A printer assignment is outside your sites.'), 403);
        }
        if ('group' === $node && (new Group($id))->hasMembersOutsideScope()) {
            throw new \RuntimeException(_('An assigned group reaches hosts outside your sites.'), 403);
        }
        if ('bundle' === $node) {
            (new Bundle($id))->assertItemsChangeable();
        }
    }

    /**
     * Selects just the known fields, refusing an incomplete row.
     *
     * @param array $row    the input row
     * @param array $fields the required fields
     *
     * @return array
     */
    private static function _pick(array $row, array $fields)
    {
        $selected = array_intersect_key($row, array_flip($fields));
        if (count($selected) !== count($fields)) {
            throw new \RuntimeException(_('The printer snapshot is incomplete or invalid.'), 409);
        }
        return $selected;
    }

    /**
     * Reads rows on the transaction's error-throwing connection.
     *
     * @param string $sql  the query
     * @param array  $bind the parameters
     *
     * @return array
     */
    private static function _rows($sql, array $bind)
    {
        return RowSnapshot::rows($sql, $bind);
    }
}
