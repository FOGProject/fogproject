<?php
/**
 * Finds the certificate grants that a write adds or removes (#4440).
 *
 * PHP version 7.4+
 *
 * @category CertificateGrants
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Assign;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGController;
use FOG\Items\Bundle;
use FOG\Items\BundleItem;
use FOG\Items\Certificate;
use FOG\Items\Group;

/**
 * Finds the certificate grants that a write adds or removes (ADR 0073).
 *
 * Six tables can give a computer a certificate, or take one away: the grants
 * of hosts and groups, the items of a bundle, and the bundle grants of hosts,
 * groups and hardware models. FOGController::save() and destroy(),
 * FOGManagerController::insertBatch() and Route::deletemass() ask here before
 * they write, so a writer of one of these tables does not make the check
 * itself. The check is Certificate::assertGrantable().
 *
 * A write that keeps a row's owner and item changes nothing. A cascade that
 * removes the rows of a deleted object is not asked: the delete right of that
 * object is enough.
 *
 * @category CertificateGrants
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class CertificateGrants extends FOGBase
{
    /**
     * Table => its id column, the fields that say who gets what, and the
     * field that names the owner of the row.
     */
    const TABLES = [
        'certificateAssoc' => [
            'id' => 'caID',
            'columns' => ['hostID' => 'caHostID', 'certificateID' => 'caCertificateID'],
            'owner' => ['host', 'hostID']
        ],
        'groupCertificateAssoc' => [
            'id' => 'gcaID',
            'columns' => ['groupID' => 'gcaGroupID', 'certificateID' => 'gcaCertificateID'],
            'owner' => ['group', 'groupID']
        ],
        'bundleItems' => [
            'id' => 'biID',
            'columns' => ['bundleID' => 'biBundleID', 'type' => 'biType', 'itemID' => 'biItemID'],
            'owner' => ['bundle', 'bundleID']
        ],
        'bundleAssoc' => [
            'id' => 'baID',
            'columns' => ['hostID' => 'baHostID', 'bundleID' => 'baBundleID'],
            'owner' => ['host', 'hostID']
        ],
        'groupBundleAssoc' => [
            'id' => 'gbaID',
            'columns' => ['groupID' => 'gbaGroupID', 'bundleID' => 'gbaBundleID'],
            'owner' => ['group', 'groupID']
        ],
        'hardwareModelBundleAssoc' => [
            'id' => 'hmbaID',
            'columns' => ['modelID' => 'hmbaModelID', 'bundleID' => 'hmbaBundleID', 'osID' => 'hmbaOSID'],
            'owner' => ['hardwaremodel', 'modelID']
        ]
    ];

    /**
     * Whether a write of this table can change who gets a certificate.
     *
     * @param string $table the table
     *
     * @return bool
     */
    public static function applies(string $table): bool
    {
        return isset(self::TABLES[$table]);
    }

    /**
     * The certificates that each of these bundles holds.
     *
     * @param array $bundleIDs the bundle ids
     *
     * @return array bundle id => certificate ids. A bundle with none is absent
     */
    public static function ofBundles(array $bundleIDs): array
    {
        $bundleIDs = self::positiveIntIds($bundleIDs);
        if (!$bundleIDs) {
            return [];
        }
        $rows = self::_read(
            'SELECT `biBundleID`, `biItemID` FROM `bundleItems` WHERE `biType` = \''
            . BundleItem::TYPE_CERTIFICATE . '\' AND `biBundleID` IN ('
            . implode(',', $bundleIDs) . ')'
        );
        $held = [];
        foreach ($rows as $row) {
            $held[(int)$row['biBundleID']][] = (int)$row['biItemID'];
        }
        return $held;
    }

    /**
     * Checks one row that is about to be saved.
     *
     * @param string        $table the table of the row
     * @param FOGController $row   the row
     *
     * @throws \Exception code 403 when the user may not make the change
     *
     * @return array the changes, for record()
     */
    public static function beforeSave(string $table, FOGController $row): array
    {
        if (!isset(self::TABLES[$table])) {
            return [];
        }
        $new = [];
        foreach (array_keys(self::TABLES[$table]['columns']) as $field) {
            $new[$field] = self::_value($field, $row->get($field));
        }
        $old = (int)$row->get('id') > 0
            ? self::_rows($table, self::TABLES[$table]['id'], [(int)$row->get('id')])
            : [];
        if ($old && $old[0] === $new) {
            return [];
        }
        // A new row whose key is held already only updates that row.
        if (!$old && self::_held($table, $new)) {
            return [];
        }
        return self::_checked(
            array_merge(
                self::_changes($table, $old, false),
                self::_changes($table, [$new], true)
            )
        );
    }

    /**
     * Checks the rows of a batch insert. A row that is held already changes
     * nothing.
     *
     * @param string $table  the table
     * @param array  $fields the field names of the values
     * @param array  $values one list of values for each row
     *
     * @throws \Exception code 403 when the user may not make the change
     *
     * @return array the changes, for record()
     */
    public static function beforeInsert(string $table, array $fields, array $values): array
    {
        if (!isset(self::TABLES[$table])) {
            return [];
        }
        $added = [];
        foreach ($values as $value) {
            $value = array_values((array)$value);
            $row = [];
            foreach (array_keys(self::TABLES[$table]['columns']) as $field) {
                $at = array_search($field, array_values($fields), true);
                $row[$field] = self::_value($field, false === $at ? null : ($value[$at] ?? null));
            }
            $added[] = $row;
        }
        // Most batches carry no certificate: that is one read, or none.
        $changes = self::_changes($table, $added, true);
        if (!$changes) {
            return [];
        }
        $columns = self::TABLES[$table]['columns'];
        $owners = array_values(array_unique(array_column($changes, 'ownerID')));
        $held = self::_rows($table, $columns[self::TABLES[$table]['owner'][1]], $owners);
        $new = [];
        foreach ($added as $row) {
            if (!in_array($row, $held, true)) {
                $new[] = $row;
            }
        }
        $changes = self::_changes($table, $new, true);
        return self::_checked($changes);
    }

    /**
     * Checks the rows that are about to be deleted.
     *
     * @param string $table  the table
     * @param array  $values the values of the column
     * @param string $column the column, the id column by default
     *
     * @throws \Exception code 403 when the user may not make the change
     *
     * @return array the changes, for record()
     */
    public static function beforeDelete(string $table, array $values, string $column = ''): array
    {
        if (!isset(self::TABLES[$table])) {
            return [];
        }
        $column = $column ?: self::TABLES[$table]['id'];
        return self::_checked(
            self::_changes($table, self::_rows($table, $column, self::positiveIntIds($values)), false)
        );
    }

    /**
     * What a restore from Recently Deleted does with one saved row, which it
     * writes with no model.
     *
     * A restore is a grant. A user without certificate.edit gets the object
     * back without the row. The restore of a certificate itself, which needs
     * that right, also keeps the site limits of the hosts, groups and bundles
     * that got it.
     *
     * @param string $table the table of the row
     * @param array  $row   the saved row, by column name
     * @param string $root  the table of the object that is restored
     *
     * @return array 'changes' for record(), and 'skip': null, or the type, id,
     *               model and reason of a row to leave out
     */
    public static function restoring(string $table, array $row, string $root): array
    {
        $none = ['changes' => [], 'skip' => null];
        if (!isset(self::TABLES[$table])) {
            return $none;
        }
        $fields = [];
        foreach (self::TABLES[$table]['columns'] as $field => $column) {
            $fields[$field] = self::_value($field, $row[$column] ?? null);
        }
        $changes = self::_changes($table, [$fields], true);
        if (!$changes) {
            return $none;
        }
        $change = $changes[0];
        $isBundleGrant = $change['bundleID'] > 0;
        $skip = [
            'type' => $isBundleGrant ? 'bundle' : 'certificate',
            'id' => $isBundleGrant ? $change['bundleID'] : $change['certificateID'],
            'model' => 'hardwaremodel' === $change['ownerType'] ? $change['ownerID'] : 0,
            'reason' => 'certificate'
        ];
        if (!Authorization::can('certificate.edit')) {
            if ('hardwaremodel' === $change['ownerType']) {
                $skip['type'] = 'hardwaremodelbundleassociation';
            }
            return ['changes' => [], 'skip' => $skip];
        }
        if ('certificates' === $root && !self::_ownerInScope($change['ownerType'], $change['ownerID'])) {
            return [
                'changes' => [],
                'skip' => [
                    'type' => $change['ownerType'],
                    'id' => $change['ownerID'],
                    'model' => 0,
                    'reason' => 'scope'
                ]
            ];
        }
        return ['changes' => $changes, 'skip' => null];
    }

    /**
     * Writes one audit row for each grant or removal, with the fingerprint.
     *
     * @param array $changes what a before*() method returned
     *
     * @return void
     */
    public static function record(array $changes): void
    {
        if (!$changes) {
            return;
        }
        $ids = self::positiveIntIds(array_column($changes, 'certificateID'));
        $names = [];
        if ($ids) {
            $rows = self::_read(
                'SELECT `certID`, `certName`, `certSha256` FROM `certificates` WHERE `certID` IN ('
                . implode(',', $ids) . ')'
            );
            foreach ($rows as $row) {
                $names[(int)$row['certID']] = $row;
            }
        }
        foreach ($changes as $change) {
            $certificate = $names[$change['certificateID']] ?? [];
            $what = sprintf(
                '%s %s %d',
                $change['added'] ? 'granted to' : 'removed from',
                $change['ownerType'],
                $change['ownerID']
            );
            if ($change['bundleID'] > 0) {
                $what .= sprintf(' through bundle %d', $change['bundleID']);
            }
            Audit::recordAside(
                [
                    'type' => $change['added'] ? Audit::CERTIFICATE_GRANTED : Audit::CERTIFICATE_REMOVED,
                    'subjectType' => 'certificate',
                    'subjectID' => $change['certificateID'],
                    'subjectLabel' => (string)($certificate['certName'] ?? ''),
                    'permission' => 'certificate.edit',
                    'text' => $what . ', ' . Certificate::auditText((string)($certificate['certSha256'] ?? '')),
                    'affectedCount' => 1,
                    'renderable' => 1
                ]
            );
        }
    }

    /**
     * Whether the user may change what reaches this host, group or bundle,
     * by the site rules of a printer.
     *
     * @param string $type host, group or bundle
     * @param int    $id   the object
     *
     * @return bool
     */
    private static function _ownerInScope(string $type, int $id): bool
    {
        if (!Authorization::objectInScope($type, $id)) {
            return false;
        }
        if ('group' === $type) {
            return !(new Group($id))->hasMembersOutsideScope();
        }
        if ('bundle' === $type) {
            return !(new Bundle($id))->hasGrantorsOutsideScope();
        }
        return true;
    }

    /**
     * Makes the check for a set of changes.
     *
     * @param array $changes the changes
     *
     * @return array the same changes
     */
    private static function _checked(array $changes): array
    {
        $added = $removed = [];
        foreach ($changes as $change) {
            if ($change['added']) {
                $added[] = $change['certificateID'];
            } else {
                $removed[] = $change['certificateID'];
            }
        }
        Certificate::assertGrantable($added, $removed);
        return $changes;
    }

    /**
     * What these rows give, or take away.
     *
     * @param string $table the table
     * @param array  $rows  the rows, by field name
     * @param bool   $added false for a removal
     *
     * @return array
     */
    private static function _changes(string $table, array $rows, bool $added): array
    {
        if (!$rows) {
            return [];
        }
        list($ownerType, $ownerField) = self::TABLES[$table]['owner'];
        $held = [];
        $viaBundle = !isset(self::TABLES[$table]['columns']['certificateID'])
            && 'bundleItems' !== $table;
        if ($viaBundle) {
            $held = self::ofBundles(array_column($rows, 'bundleID'));
        }
        $changes = [];
        foreach ($rows as $row) {
            if ($viaBundle) {
                $ids = $held[$row['bundleID']] ?? [];
            } elseif ('bundleItems' === $table) {
                $ids = BundleItem::TYPE_CERTIFICATE === $row['type'] ? [$row['itemID']] : [];
            } else {
                $ids = [$row['certificateID']];
            }
            foreach ($ids as $id) {
                $changes[] = [
                    'certificateID' => (int)$id,
                    'ownerType' => $ownerType,
                    'ownerID' => (int)$row[$ownerField],
                    'bundleID' => $viaBundle ? (int)$row['bundleID'] : 0,
                    'added' => $added
                ];
            }
        }
        return $changes;
    }

    /**
     * One value as the rows are compared: an id as an integer, with 0 for
     * none, and the type of a bundle item as text.
     *
     * @param string $field the field name
     * @param mixed  $value the value
     *
     * @return int|string
     */
    private static function _value(string $field, $value)
    {
        return 'type' === $field ? strtolower((string)$value) : (int)$value;
    }

    /**
     * Rows of a table, by field name.
     *
     * @param string $table  a key of TABLES
     * @param string $column one of its columns
     * @param int[]  $values the values of the column
     *
     * @return array
     */
    private static function _rows(string $table, string $column, array $values): array
    {
        if (!$values) {
            return [];
        }
        $columns = self::TABLES[$table]['columns'];
        $rows = self::_read(
            'SELECT `' . implode('`,`', $columns) . "` FROM `$table` WHERE `$column` IN ("
            . implode(',', array_map('intval', $values)) . ')'
        );
        $out = [];
        foreach ($rows as $row) {
            $one = [];
            foreach ($columns as $field => $name) {
                $one[$field] = self::_value($field, $row[$name]);
            }
            $out[] = $one;
        }
        return $out;
    }

    /**
     * Whether a row with these values is held.
     *
     * @param string $table a key of TABLES
     * @param array  $row   the values by field name
     *
     * @return bool
     */
    private static function _held(string $table, array $row): bool
    {
        $where = [];
        foreach (self::TABLES[$table]['columns'] as $field => $column) {
            if ('type' === $field) {
                // Only the certificate items reach this.
                $where[] = "`$column` = '" . BundleItem::TYPE_CERTIFICATE . "'";
            } elseif ('osID' === $field && 0 === $row[$field]) {
                $where[] = "(`$column` IS NULL OR `$column` = 0)";
            } else {
                $where[] = "`$column` = " . (int)$row[$field];
            }
        }
        return count(self::_read("SELECT 1 FROM `$table` WHERE " . implode(' AND ', $where))) > 0;
    }

    /**
     * Runs a read and returns its rows, or throws: a failed read must not
     * look like "no certificate".
     *
     * @param string $sql the statement
     *
     * @throws \RuntimeException when the read failed
     *
     * @return array
     */
    private static function _read(string $sql): array
    {
        $res = self::$DB->query($sql);
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false !== $res->error) {
            throw new \RuntimeException(_('FOG cannot read the certificate grants.'), 500);
        }
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
