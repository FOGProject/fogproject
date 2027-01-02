<?php
/**
 * Row capture and insertion for the recycle bin.
 *
 * PHP version 7.4+
 *
 * @category RowSnapshot
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

namespace FOG\Items;

use FOG\Assign\CertificateGrants;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Db\SchemaReconciler;
use FOG\Net\NetworkScopes;
use FOG\Router\Route;
use FOG\Router\RouteQuery;
use FOG\Router\RouteRead;
use FOG\Util\WimEdition;

/**
 * Stores a root and its dependent rows. Callers supply table policies and own
 * the transaction. The database supplies the final uniqueness and FK checks.
 */
class RowSnapshot extends FOGBase
{
    /**
     * The join rows that say what a hardware model holds: the class whose
     * canChange() gates them, the column of the held thing and the column of
     * the model (#3584).
     */
    const MODEL_HELD = [
        'hardwareModelImageAssoc' => [
            HardwareModelImageAssociation::class, 'hmiaImageID', 'hmiaModelID'
        ],
        'hardwareModelBundleAssoc' => [
            HardwareModelBundleAssociation::class, 'hmbaBundleID', 'hmbaModelID'
        ]
    ];

    /** Encodes the current format. */
    public static function encode($table, array $row, array $tables, array $omitted = [])
    {
        return json_encode([
            'version' => 1,
            'root' => ['table' => $table, 'row' => $row],
            'tables' => $tables,
            'omitted' => $omitted
        ], JSON_THROW_ON_ERROR);
    }

    /** Reads a locked set of rows using an equality predicate. */
    public static function matching($table, array $where)
    {
        $parts = [];
        $bind = [];
        foreach ($where as $column => $value) {
            $key = ':p' . count($bind);
            $parts[] = self::_identifier($column) . ' = ' . $key;
            $bind[$key] = $value;
        }
        if (!$parts) {
            throw new \LogicException('Snapshot reads need a predicate');
        }
        return self::rows(
            'SELECT * FROM ' . self::_identifier($table)
            . ' WHERE ' . implode(' AND ', $parts) . ' FOR UPDATE',
            $bind
        );
    }

    /** Captures related rows by the root key, with all reads on the current transaction. */
    public static function captureTables($rootID, array $relations)
    {
        $tables = [];
        foreach ($relations as $table => $column) {
            $tables[$table] = self::matching($table, [$column => $rootID]);
        }
        return $tables;
    }

    /**
     * Restores qualified dependent rows in policy order. A policy can return
     * null to skip an association, or normalize a row before it is inserted.
     */
    public static function restoreTables($rootID, array $tables, array $relations, callable $prepare)
    {
        foreach ($relations as $table => $column) {
            $rows = $tables[$table] ?? null;
            if (!is_array($rows)) {
                throw new \RuntimeException(_('The snapshot is missing an association table.'), 409);
            }
            foreach ($rows as $row) {
                if (!is_array($row) || (int)($row[$column] ?? 0) !== $rootID) {
                    throw new \RuntimeException(_('The snapshot contains an invalid assignment.'), 409);
                }
                $row = $prepare($table, $row);
                if (null !== $row) {
                    self::insert($table, $row);
                }
            }
        }
    }

    /**
     * Extends an encoded snapshot before its root is deleted.
     *
     * Ordinary plugin rows use the installed foreign keys. A listener can
     * save namespaced JSON for side effects that have no declared key.
     */
    public static function captureExtensions($type, $id, $encoded)
    {
        $snapshot = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        $root = $snapshot['root'];
        $map = self::_pluginConstraints();
        $installed = null;
        $seen = [];
        $rows = self::_captureCascades($root['table'], $root['row'], $map, $installed, $seen, []);
        if ($rows) {
            $snapshot['pluginRows'] = $rows;
        }
        $extra = self::captureExtra($type, $id);
        if (null !== $extra) {
            $snapshot['extra'] = $extra;
        }
        return json_encode($snapshot, JSON_THROW_ON_ERROR);
    }

    /**
     * Asks the RECYCLEBIN_CAPTURE listeners for their side-effect data.
     *
     * @param string $type the type
     * @param int    $id   the original id
     *
     * @return array|null null when no plugin listens
     */
    public static function captureExtra($type, $id)
    {
        if (!self::$HookManager->hasListeners('RECYCLEBIN_CAPTURE')) {
            return null;
        }
        $extra = [];
        self::$HookManager->processEvent('RECYCLEBIN_CAPTURE', [
            'type' => $type, 'id' => $id, 'extra' => &$extra
        ]);
        return $extra;
    }

    /** Restores declared children, then gives the plugin its side-effect data. */
    public static function restoreExtensions($type, $id, array $snapshot, array &$report)
    {
        if (!empty($snapshot['pluginRows'])) {
            $root = $snapshot['root'];
            $map = self::_pluginConstraints();
            $installed = self::_keysForRestore();
            self::_restoreCascades($root['table'], $root['row'], $snapshot['pluginRows'], $map, $installed, $report);
        }
        self::restoreExtra($type, $id, $snapshot);
    }

    /**
     * Hands the saved side-effect data to the RECYCLEBIN_RESTORE listeners.
     * Refuses when an entry has no listener to take it.
     *
     * @param string $type     the type
     * @param int    $id       the original id
     * @param array  $snapshot the decoded snapshot
     *
     * @return void
     */
    public static function restoreExtra($type, $id, array $snapshot)
    {
        if (!empty($snapshot['extra'])) {
            $handled = [];
            self::$HookManager->processEvent('RECYCLEBIN_RESTORE', [
                'type' => $type, 'id' => $id, 'extra' => $snapshot['extra'], 'handled' => &$handled
            ]);
            if (array_diff(array_keys($snapshot['extra']), $handled)) {
                throw new \RuntimeException(_('A plugin is unavailable to restore saved data.'), 409);
            }
        }
    }

    /**
     * The installed foreign keys, for a restore (#4520).
     *
     * @throws \PDOException     when the server asks to run the transaction
     *                           again: RecycleBin::changeObject() does so
     * @throws \RuntimeException 409 when the keys cannot be read
     *
     * @return array SchemaReconciler::constraintSnapshot()
     */
    private static function _keysForRestore(): array
    {
        try {
            $installed = SchemaReconciler::constraintSnapshot();
            if (null !== $installed) {
                return $installed;
            }
            $cause = self::$DB->error ?: 'no rows';
        } catch (\PDOException $e) {
            if (PDODB::askedToRestart($e)) {
                throw $e;
            }
            $cause = $e->getMessage();
        }
        self::logFault('The foreign keys could not be read for a restore: ' . $cause);
        throw new \RuntimeException(_('The database could not be read. Nothing was restored.'), 409);
    }

    /** Enabled relationships from the shared manifest, indexed by FK name. */
    private static function _pluginConstraints(): array
    {
        $map = [];
        foreach (SchemaReconciler::constraints() as $relation) {
            if (!empty($relation['enabled']) && is_string($relation['group'] ?? null)) {
                $map[strtolower(SchemaReconciler::constraintName($relation))] = $relation;
            }
        }
        return $map;
    }

    /** Whether the live foreign key matches its declared parent and action. */
    private static function _installed(array $relation, array $installed): bool
    {
        $live = $installed[strtolower(SchemaReconciler::constraintName($relation))] ?? [];
        return ($live['parent'] ?? '') === strtolower($relation['parent'])
            && ($live['pcolumn'] ?? '') === strtolower($relation['pcolumn'])
            && ($live['action'] ?? '') === $relation['action'];
    }

    /** Checks that a plugin point-back still describes the actual FK columns. */
    private static function _pointBackInstalled(array $relation, array $installed): bool
    {
        $live = $installed[strtolower(SchemaReconciler::constraintName($relation))] ?? [];
        return ($live['child'] ?? '') === strtolower($relation['child'])
            && ($live['column'] ?? '') === strtolower($relation['column'])
            && self::_installed($relation, $installed);
    }

    /** Whether a relationship is an eligible incoming ownership edge. */
    private static function _owns($table, array $relation): bool
    {
        return $relation['parent'] === $table && $relation['action'] === 'CASCADE'
            && in_array($relation['class'], ['junction', 'satellite'], true);
    }

    /** Captures the plugin branch of the FK graph under its row locks. */
    private static function _captureCascades($table, array $row, array $map, ?array &$installed, array &$seen, array $path)
    {
        $path[$table] = true;
        $children = [];
        foreach ($map as $name => $rel) {
            if (!self::_owns($table, $rel) || !isset($row[$rel['pcolumn']])) {
                continue;
            }
            if (null === $installed) {
                $installed = SchemaReconciler::constraintSnapshot();
                if (null === $installed) {
                    throw new \PDOException('Unable to read installed plugin constraints');
                }
            }
            if (!self::_installed($rel, $installed)) {
                continue;
            }
            $child = $rel['child'];
            if (isset($path[$child])) {
                throw new \RuntimeException(_('A plugin has a circular recycle bin dependency.'), 409);
            }
            foreach (self::matching($child, [$rel['column'] => $row[$rel['pcolumn']]]) as $dependent) {
                $identity = serialize($dependent);
                if (isset($seen[$child][$identity])) {
                    continue;
                }
                $seen[$child][$identity] = true;
                $children[] = [
                    'constraint' => $name, 'row' => $dependent,
                    'children' => self::_captureCascades($child, $dependent, $map, $installed, $seen, $path)
                ];
            }
        }
        return $children;
    }

    /** Restores parent-first and validates each stored edge against the live declaration. */
    private static function _restoreCascades($table, array $parent, array $children, array $map, array $installed, array &$report)
    {
        foreach ($children as $entry) {
            $name = $entry['constraint'];
            $rel = $map[$name] ?? [];
            if (!$rel || !self::_owns($table, $rel) || !self::_installed($rel, $installed)) {
                throw new \RuntimeException(_('A saved plugin relationship is unavailable.'), 409);
            }
            $row = $entry['row'];
            $value = $row[$rel['column']] ?? null;
            if (null === $value || (string)$value !== (string)($parent[$rel['pcolumn']] ?? '')) {
                throw new \RuntimeException(_('The snapshot contains an invalid plugin relationship.'), 409);
            }
            if (!self::_pluginParentsAvailable($name, $rel, $row, $map, $installed, $report)) {
                // The rows that belong to a skipped row stay out with it.
                $report['skippedChildren'] = ($report['skippedChildren'] ?? 0) + self::_countRows($entry['children']);
                continue;
            }
            self::insert($rel['child'], $row);
            self::_restoreCascades($rel['child'], $row, $entry['children'], $map, $installed, $report);
        }
    }

    /** The number of saved plugin rows in these entries, at all levels. */
    private static function _countRows(array $entries): int
    {
        $count = count($entries);
        foreach ($entries as $entry) {
            $count += self::_countRows($entry['children']);
        }
        return $count;
    }

    /** Locks the other FK parents and skips a junction with a missing owner. */
    private static function _pluginParentsAvailable($owner, array $relation, array $row, array $map, array $installed, array &$report): bool
    {
        foreach ($map as $name => $other) {
            if ($name === $owner || $other['child'] !== $relation['child'] || !isset($row[$other['column']])) {
                continue;
            }
            $value = $row[$other['column']];
            if (!self::_installed($other, $installed)) {
                throw new \RuntimeException(_('A saved plugin relationship is unavailable.'), 409);
            }
            if (!self::matching($other['parent'], [$other['pcolumn'] => $value])) {
                $report['skipped'][] = ['type' => $other['parent'], 'id' => (int)$value, 'reason' => 'missing'];
                return false;
            }
            // The declaration names a table, which does not establish a
            // permission node or site membership for an independent owner.
            if (!Authorization::can('*')) {
                $report['skipped'][] = ['type' => $other['parent'], 'id' => (int)$value, 'reason' => 'scope'];
                return false;
            }
        }
        return true;
    }

    /**
     * Starts the generic snapshot of a locked root (#3158).
     *
     * Before DELETEMASS_API runs: it copies the installed CASCADE junction
     * and satellite children, core and plugin, recursively; counts the work
     * and runtime rows the delete removes; records the surviving rows a SET
     * NULL key will clear (D10); and asks RECYCLEBIN_CAPTURE for its data.
     * captureMap() adds the rows of the final cascade map. Every read locks.
     * A failed read throws, so the caller deletes nothing.
     *
     * @param string $type  the type
     * @param array  $entry its RecyclePolicy::registry() entry
     * @param array  $row   the locked root row
     *
     * @throws \PDOException when the keys or a table cannot be read
     *
     * @return array the pending snapshot
     */
    public static function captureRoot($type, array $entry, array $row)
    {
        $installed = SchemaReconciler::constraintSnapshot();
        if (null === $installed) {
            throw new \PDOException('Unable to read the installed foreign keys');
        }
        $table = $entry['table'];
        $state = [
            'installed' => $installed,
            'tables' => [],
            'edges' => [],
            'omitted' => [],
            'unrestorable' => [],
            'seen' => [$table => [self::_identity($table, $row) => true]]
        ];
        // Count the links of a provider first: reading too many of them
        // would use up the memory of the request, and refuse the delete.
        foreach (RecyclePolicy::IDENTITY_LINKS as $child => $link) {
            if ($table === $link['provider'] && self::_tableExists($child)) {
                $size = self::_linkCopySize($child, $link, (int)$row[$entry['key']]);
                $count = $size[0];
                if ($count > RecyclePolicy::MAX_KEPT_LINKS || $size[1] > self::_linkCopyLimit()) {
                    $state['omitted'][$child] = $count;
                    $state['tooMany'][$child] = true;
                }
            }
        }
        self::_captureChildren($table, $row, $state, [$table => true]);
        // A row the type makes again is not kept: the column that names it
        // is saved empty (RecyclePolicy::GENERATED).
        $kept = $row;
        $generated = [];
        foreach (RecyclePolicy::GENERATED[$type] ?? [] as $class => $column) {
            if (array_key_exists($column, $kept)) {
                // The ids it held, so captureMap() leaves out these rows only.
                $generated[$class] = null === $kept[$column] ? [] : [(int)$kept[$column]];
                $kept[$column] = null;
            }
        }
        return [
            'row' => self::_strip($table, $kept),
            'affected' => self::_captureAffected($table, $row, $installed),
            'extra' => self::captureExtra($type, (int)$row[$entry['key']]),
            'state' => $state,
            'generated' => $generated
        ];
    }

    /**
     * Adds the rows of the final cascade map and encodes each snapshot.
     *
     * A map row belongs to the root its owner column names: the filter term
     * whose values are the deleted ids. A runtime or credential row is
     * counted in `omitted`. A plugin row with no declared key to the root
     * and no resolver that names it (RecyclePolicy::OWNERS), or a row with
     * no owner term, cannot be checked on restore (D9): it is counted in
     * `unrestorable`, and a plugin keeps it through RECYCLEBIN_CAPTURE.
     *
     * @param array $entry   the registry entry of the type
     * @param array $pending captureRoot() results by root id
     * @param array $ids     the ids the delete removes
     * @param array $map     the cascade map after DELETEMASS_API
     *
     * @throws \RuntimeException 409 when a snapshot is too large to keep
     *
     * @return array root id => encoded snapshot
     */
    public static function captureMap(array $entry, array $pending, array $ids, array $map)
    {
        $root = $entry['table'];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $runtime = RecyclePolicy::runtimeTables();
        foreach ($map as $class => $where) {
            $class = strtolower((string)$class);
            $where = (array)$where;
            // The rows the type makes again on restore (GENERATED): a term
            // on their own id that names only ids a root held. Any other
            // term, such as one a DELETEMASS_API listener added, is copied or
            // counted below as usual.
            if (isset(RecyclePolicy::GENERATED[$entry['class']][$class]) && ['id'] === array_keys($where)) {
                $held = [];
                foreach ($pending as $snap) {
                    $held = array_merge($held, (array)($snap['generated'][$class] ?? []));
                }
                $named = array_map('intval', (array)$where['id']);
                if ($named && !array_diff($named, $held)) {
                    continue;
                }
            }
            $vars = RouteRead::_classVars($class);
            $table = (string)$vars['databaseTable'];
            $field = self::_ownerField($where, $ids);
            $column = null === $field ? null : ($vars['databaseFields'][$field] ?? null);
            if (null !== $field && isset(RecyclePolicy::IDENTITY_LINKS[$table])) {
                // Not the links captureRoot() counted and did not read.
                $where[$field] = array_values(array_filter($ids, static function ($id) use ($pending, $table) {
                    return !isset($pending[$id]['state']['tooMany'][$table]);
                }));
                if (!$where[$field]) {
                    continue;
                }
            }
            $selection = RouteQuery::_buildSql(
                'SELECT * FROM ' . self::_identifier($table),
                $vars,
                $where,
                false,
                'AND',
                'id'
            );
            $kind = null;
            // A plugin row with no declared key can name the root through a
            // resolver. Then the selector of each row must name this type.
            $declared = RecyclePolicy::isCoreTable($table) || self::_declares($table, $column, $root);
            $selector = $declared ? null : RecyclePolicy::ownerSelector($table, $column, $entry['class']);
            if (in_array($class, RecyclePolicy::RUNTIME, true) || in_array($table, $runtime, true)
                || RecyclePolicy::leftOut($table, $root)
            ) {
                $kind = 'omitted';
            } elseif (null === $column
                || (!$declared && null === $selector)
                || RecyclePolicy::unresolvedPoly($table)
            ) {
                $kind = 'unrestorable';
            }
            // Lock without the ORDER BY, and sort the rows here (#3327).
            // ORDER BY the primary key makes the server scan the whole key
            // of a small table, so the lock reads the rows of other owners
            // too. The guards' plain reads came first, so on MariaDB 11.6+
            // any such row that another connection changed since raises
            // error 1020, and an unrelated write failed the delete.
            // A change to the tail _buildSql() writes must fail here, not
            // silently bring the whole-key scan back.
            $unordered = preg_replace('/ ORDER BY `[^`]+` ASC$/', '', $selection['sql'], 1, $stripped);
            if (1 !== $stripped || !is_string($unordered)) {
                throw new \LogicException('RouteQuery::_buildSql() no longer ends with the ORDER BY this strips');
            }
            $dependents = self::rows($unordered . ' FOR UPDATE', $selection['params']);
            $key = $vars['databaseFields']['id'];
            usort($dependents, static function ($a, $b) use ($key) {
                return $a[$key] <=> $b[$key];
            });
            foreach ($dependents as $dependent) {
                $owner = null === $column
                    ? (1 === count($pending) ? (int)key($pending) : 0)
                    : (int)($dependent[$column] ?? 0);
                if (!isset($pending[$owner])) {
                    // The delete removes the row, but no one root owns it.
                    // Count it on every root, so no report hides it.
                    foreach (array_keys($pending) as $id) {
                        $pending[$id]['state']['unrestorable'][$table]
                            = ($pending[$id]['state']['unrestorable'][$table] ?? 0) + 1;
                    }
                    continue;
                }
                if (null !== $kind) {
                    // Once: a row the foreign keys already counted, such
                    // as a user's API token, is in the map too.
                    self::_countOnce($table, $dependent, $kind, $pending[$owner]['state']);
                    continue;
                }
                if (null !== $selector && !in_array((string)($dependent[$selector[0]] ?? ''), $selector[1], true)) {
                    // The same id, but of another type.
                    self::_countOnce($table, $dependent, 'unrestorable', $pending[$owner]['state']);
                    continue;
                }
                $edge = [$column => [$root, $entry['key']]];
                if (self::_keep($table, $dependent, $edge, $pending[$owner]['state'])) {
                    self::_captureChildren(
                        $table,
                        $dependent,
                        $pending[$owner]['state'],
                        [$root => true, $table => true]
                    );
                }
            }
        }
        $encoded = [];
        foreach ($pending as $id => $snap) {
            $state = $snap['state'];
            $snapshot = [
                'version' => 1,
                'root' => ['table' => $root, 'row' => $snap['row']],
                'tables' => $state['tables'],
                'edges' => $state['edges'],
                'omitted' => $state['omitted'],
                'unrestorable' => $state['unrestorable'],
                'affected' => $snap['affected']
            ];
            if ('' !== $entry['plugin']) {
                $snapshot['plugin'] = $entry['plugin'];
            }
            if (null !== $snap['extra']) {
                $snapshot['extra'] = $snap['extra'];
            }
            $links = array_intersect_key(RecyclePolicy::IDENTITY_LINKS, $state['tables']);
            foreach ($links as $child => $link) {
                $other = $link['users' === $root ? 'owner' : 'user'];
                $ids = array_column($snapshot['tables'][$child], $other);
                if ('users' === $root) {
                    $proofs = self::_proofs($link['provider'], $link['pkey'], $link['same'], $ids, false);
                    $snapshot['providers'][$link['provider']] = $proofs;
                } else {
                    $proofs = self::_proofs('users', 'uId', RecyclePolicy::ACCOUNT_PROOF, $ids, false);
                    $snapshot['accounts'] = $proofs;
                }
                // JSON holds only UTF-8, and a link must not block the delete.
                $unreadable = 0;
                foreach ($snapshot['tables'][$child] as $n => $row) {
                    if ('' === ($proofs[(int)$row[$other]] ?? null) || !preg_match('//u', implode('', $row))) {
                        unset($snapshot['tables'][$child][$n]);
                        $unreadable++;
                    }
                }
                if ($unreadable) {
                    $snapshot['tables'][$child] = array_values($snapshot['tables'][$child]);
                    $snapshot['omitted'][$child] = ($snapshot['omitted'][$child] ?? 0) + $unreadable;
                }
            }
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
            // A provider can have more accounts than an entry can hold. Its
            // delete must work: leave the links out, and count them.
            if ($links && strlen($json) > self::_linkCopyLimit()) {
                foreach (array_keys($links) as $child) {
                    $snapshot['omitted'][$child]
                        = ($snapshot['omitted'][$child] ?? 0) + count($snapshot['tables'][$child]);
                    unset($snapshot['tables'][$child], $snapshot['edges'][$child]);
                }
                unset($snapshot['providers'], $snapshot['accounts']);
                $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
            }
            // PDODB clears sql_mode, so an oversized value would be cut
            // short in silence and the object deleted with a broken copy.
            if (strlen($json) > RecyclePolicy::MAX_SNAPSHOT_BYTES) {
                throw new \RuntimeException(
                    sprintf(
                        _('%s is too large to keep in Recently Deleted, so nothing was deleted.'),
                        (string)($snap['row'][$entry['name']] ?? $id)
                    ),
                    409
                );
            }
            $encoded[$id] = $json;
        }
        return $encoded;
    }

    /**
     * Puts a generic snapshot back with its original ids (#3158).
     *
     * Every lock comes first, on rows that are read again only under it:
     * the unique keys of the root, each live parent and each row to point
     * back. The scope checks, which read without a lock, come after. A
     * MariaDB 11.6 server refuses a locking read of a row that changed
     * after a plain read in the same transaction (error 1020).
     *
     * The root needs every unique key free; a live holder is named when the
     * caller can see it. A missing SET NULL parent is cleared and reported;
     * a missing RESTRICT parent refuses. A dependent row needs a restored
     * owner and live parents the caller can see, or it is skipped and
     * reported. Surviving rows the delete cleared point back to the root
     * when they are still clear and visible (D10).
     *
     * @param array  $entry    the registry entry of the type
     * @param int    $id       the original id (deletedObjects.doObjectID)
     * @param string $name     the original name (deletedObjects.doName)
     * @param array  $snapshot the decoded snapshot
     *
     * @throws \RuntimeException 409 on a conflict or an unreadable snapshot
     *
     * @return array the report
     */
    public static function restoreGeneric(array $entry, $id, $name, array $snapshot)
    {
        $table = $entry['table'];
        $row = $snapshot['root']['row'] ?? null;
        if (is_int($snapshot['version'] ?? null) && $snapshot['version'] > 1) {
            throw new \RuntimeException(
                _('A newer version of FOG saved this item. This version cannot restore it.'),
                409
            );
        }
        if (1 !== ($snapshot['version'] ?? null) || $table !== ($snapshot['root']['table'] ?? null)
            || !is_array($row) || (int)($row[$entry['key']] ?? 0) !== (int)$id
            || (string)($row[$entry['name']] ?? '') !== (string)$name
            || !is_array($snapshot['tables'] ?? null) || !is_array($snapshot['edges'] ?? null)
            || !is_array($snapshot['affected'] ?? [])
        ) {
            throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
        }
        $tables = $snapshot['tables'];
        $edges = $snapshot['edges'];
        $relations = self::_relations();
        self::_assertShape($entry, $tables, $edges, (array)($snapshot['affected'] ?? []), $relations);
        $live = [];
        list($links, $linksLeft) = self::_identityLinks($tables, $snapshot, $entry, $row);
        // An uninstall drops the plugin's records of live objects too, so a
        // record whose table is gone (PLUGIN_RECORDS) is left out and counted.
        // Any other plugin table that is gone refuses the restore.
        $pluginGone = 0;
        foreach (array_intersect_key(RecyclePolicy::PLUGIN_RECORDS, $tables) as $child => list($idColumn)) {
            if (!self::_lockedPluginTable($child)) {
                $pluginGone += count((array)$tables[$child]);
                unset($tables[$child], $edges[$child]);
                continue;
            }
            foreach ((array)$tables[$child] as $n => $record) {
                if (!is_array($record)) {
                    continue;
                }
                // A new id: another row can have the saved one by now.
                unset($tables[$child][$n][$idColumn]);
            }
        }
        // D8: the columns a restore writes whatever the copy holds.
        $restoredAs = RecyclePolicy::RESTORE_AS[$table] ?? [];
        // A user always comes back changed. The share flag of an image or a
        // snapin is news only when the copy was shared.
        $changedAs = 'users' === $table;
        foreach ($restoredAs as $column => $value) {
            $changedAs = $changedAs || (string)($row[$column] ?? $value) !== (string)$value;
            $row[$column] = $value;
        }
        // 1. Locks. A flag that another row holds now stays with that row
        // (YIELDS, D6), before the unique keys: siteCatchAll is one.
        $yielded = false;
        $yield = RecyclePolicy::YIELDS[$table] ?? null;
        if (null !== $yield && $yield['held'] === (string)($row[$yield['column']] ?? '')) {
            $where = [$yield['column'] => $yield['held']];
            if (null !== $yield['within']) {
                $where[$yield['within']] = $row[$yield['within']] ?? null;
            }
            if (self::matching($table, $where)) {
                $row[$yield['column']] = $yield['restored'];
                $yielded = true;
            }
        }
        // Core conflict checks keep using the core manifest.
        $core = RecyclePolicy::isCoreTable($table);
        $keys = $core ? (RecyclePolicy::uniqueKeys($table) ?: [[$entry['key']]]) : [];
        $holders = [];
        foreach ($keys as $columns) {
            $where = [];
            foreach ($columns as $column) {
                if (!isset($row[$column])) {
                    continue 2;
                }
                $where[$column] = $row[$column];
            }
            $found = self::matching($table, $where);
            if ($found) {
                $holders[] = [$columns, $found[0]];
            }
        }
        foreach (self::_parentsOf($table, $row, [], $relations) as $parent) {
            self::_probe($parent, $live);
        }
        foreach ($tables as $child => $rows) {
            if (!is_array($rows) || !is_array($edges[$child] ?? null)) {
                throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
            }
            foreach ($rows as $dependent) {
                if (!is_array($dependent)) {
                    throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
                }
                foreach (self::_parentsOf($child, $dependent, array_keys($edges[$child]), $relations) as $parent) {
                    self::_probe($parent, $live);
                }
            }
        }
        // A live row that records the same is already what we restore. The
        // users are locked by now, which is the order of a sign-in too.
        foreach (array_intersect_key(RecyclePolicy::PLUGIN_RECORDS, $tables) as $child => list(, $same)) {
            foreach ($tables[$child] as $n => $record) {
                if (self::matching($child, array_intersect_key($record, array_flip($same)))) {
                    unset($tables[$child][$n]);
                }
            }
        }
        $pointBack = [];
        $pointBackKeys = [];
        $notRepointed = 0;
        $pluginKeys = [];
        $installed = null;
        foreach ((array)($snapshot['affected'] ?? []) as $n => $affected) {
            $child = $affected['table'];
            $plugin = !RecyclePolicy::isCoreTable($child);
            if ($plugin) {
                self::_lockPluginTable($child);
                $pluginKeys[$child] = RecyclePolicy::pluginKeys($child);
                if (null === $pluginKeys[$child]) {
                    $notRepointed += count((array)($affected['rows'] ?? []));
                    continue;
                }
                $currentKey = RecyclePolicy::pluginPointBackKey($pluginKeys[$child]);
                $installed = $installed ?? self::_keysForRestore();
                if (null === $currentKey || $currentKey !== ($affected['key'] ?? null)
                    || !self::_pointBackInstalled([
                        'child' => $child,
                        'column' => $affected['column'],
                        'parent' => $table,
                        'pcolumn' => $affected['pcolumn'],
                        'action' => 'SET NULL'
                    ], $installed)
                ) {
                    throw new \RuntimeException(_('The plugin relationship in the saved copy has changed.'), 409);
                }
                $key = [$currentKey['column']];
            } else {
                $key = RecyclePolicy::primaryKey($child);
            }
            if (1 !== count($key) || (!$plugin && array_key_exists('key', $affected))) {
                throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
            }
            $pointBackKeys[$n] = $key[0];
            foreach ((array)($affected['rows'] ?? []) as $item) {
                if ($plugin && (!is_array($item) || !is_int($item['id'] ?? null) || $item['id'] < 1)) {
                    throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
                }
                $pointBack[$n][] = [$item, self::matching($child, [$key[0] => $item['id']])[0] ?? null];
            }
        }
        // 2. Decisions, now that every row they depend on is locked.
        foreach ($holders as list($columns, $holder)) {
            $holderID = (int)($holder[$entry['key']] ?? 0);
            throw new \RuntimeException(
                RecyclePolicy::inScope($entry, $holderID)
                    ? sprintf(
                        _('Not restored: %1$s #%2$d (%3$s) already uses the saved %4$s.'),
                        self::_refusalType($table),
                        $holderID,
                        (string)($holder[$entry['name']] ?? ''),
                        self::_refusalFields($table, $columns)
                    )
                    : _('Not restored: the saved id or a saved unique value is already in use.'),
                409
            );
        }
        $report = [
            'skipped' => [],
            'defaultOff' => [],
            'omitted' => (array)($snapshot['omitted'] ?? []),
            'unrestorable' => (array)($snapshot['unrestorable'] ?? []),
            'pluginGone' => $pluginGone,
            'nulled' => [],
            'repointed' => 0,
            'notRepointed' => $notRepointed,
            'restoredAs' => $changedAs,
            'yielded' => $yielded
        ];
        foreach (self::_parentsOf($table, $row, [], $relations) as $parent) {
            list($ptable, , $value, $relation) = $parent;
            if (self::_probe($parent, $live) && self::_visible($ptable, $value)
                // Hosts get the image of a profile. An edition needs its
                // owner in scope too (#3571).
                && ('regProfiles' !== $table || 'images' !== $ptable || WimEdition::mayGive((int)$value))
            ) {
                continue;
            }
            // The ID of the owner is not for a user who may not see it (#3571).
            if ('images' === $table && 'imageWimSourceID' === $relation['column']) {
                throw new \RuntimeException(
                    _('Not restored: the image that holds its WIM file no longer exists or is outside your scope.'),
                    409
                );
            }
            if ('SET NULL' !== $relation['action']) {
                throw new \RuntimeException(
                    sprintf(
                        _('Not restored: it needs %1$s #%2$d, which no longer exists or is outside your scope.'),
                        self::_refusalType($ptable),
                        (int)$value
                    ),
                    409
                );
            }
            $row[$relation['column']] = null;
            $report['nulled'][] = ['type' => self::_label($ptable), 'id' => (int)$value];
        }
        self::_insertRestored($table, $row, $entry, $pluginKeys);
        $restored = [$table => [$row]];
        $mayHold = [];
        $ruleOrder = [];
        foreach (self::_order(array_keys($tables), $table, $relations) as $child) {
            foreach ($tables[$child] as $dependent) {
                $reason = self::_dependentReason($child, $dependent, $edges[$child], $tables, $restored, $relations, $live);
                if (null !== $reason) {
                    $report['skipped'][] = $reason;
                    continue;
                }
                // What a hardware model holds deploys to every machine of the
                // model. A caller who may not change it gets the object back
                // without these rows (#3584).
                if (isset(self::MODEL_HELD[$child])) {
                    list($holder, $column, $modelColumn) = self::MODEL_HELD[$child];
                    if (!isset($mayHold[$child])) {
                        $mayHold[$child] = $holder::canChange();
                    }
                    if (!$mayHold[$child]) {
                        $report['skipped'][] = [
                            'type' => self::_label($child),
                            'id' => (int)($dependent[$column] ?? 0),
                            'model' => (int)($dependent[$modelColumn] ?? 0),
                            'reason' => 'permission'
                        ];
                        continue;
                    }
                }
                // No unique key stops a second rule of any manufacturer, so a
                // rule made since the delete is checked here (#3584).
                if ('hardwareModelRules' === $child
                    && null === ($dependent['hwrManufacturerID'] ?? null)
                    && HardwareModelRule::anyRuleExists(
                        (string)($dependent['hwrSource'] ?? ''),
                        (string)($dependent['hwrMode'] ?? ''),
                        (string)($dependent['hwrPattern'] ?? ''),
                        (string)($dependent['hwrConditionsKey'] ?? '')
                    )
                ) {
                    $report['skipped'][] = [
                        'type' => self::_label($child),
                        'id' => (int)($dependent['hwrID'] ?? 0),
                        'model' => (int)($dependent['hwrModelID'] ?? 0),
                        'reason' => 'duplicate'
                    ];
                    continue;
                }
                // A restore is a grant of a certificate too (#4440).
                $granted = CertificateGrants::restoring($child, $dependent, $entry['table']);
                if (null !== $granted['skip']) {
                    $report['skipped'][] = $granted['skip'];
                    continue;
                }
                // A rule comes back at the end of the list, not at a place
                // that another rule may have now (#3829).
                if ('hardwareModelRules' === $child) {
                    $ruleOrder[(int)$dependent['hwrID']] = $dependent['hwrOrder'] ?? PHP_INT_MAX;
                    $dependent['hwrOrder'] = null;
                }
                self::_insertRestored($child, $dependent, null, $pluginKeys);
                CertificateGrants::record($granted['changes']);
                $restored[$child][] = $dependent;
            }
        }
        if ($ruleOrder) {
            // By id too: a copy from before the column has no order, and a
            // sort of PHP 7.4 does not keep equal items in place.
            uksort($ruleOrder, static function ($a, $b) use ($ruleOrder) {
                return [$ruleOrder[$a], $a] <=> [$ruleOrder[$b], $b];
            });
            HardwareModelRule::settleOrder(array_keys($ruleOrder));
        }
        foreach ($links as $child => $rows) {
            $linksLeft['taken'] += self::_insertLinks((string)$child, $rows);
        }
        $report['links'] = $linksLeft;
        // 3. Surviving rows the delete cleared (D10).
        foreach ($pointBack as $n => $items) {
            $affected = $snapshot['affected'][$n];
            $key = $pointBackKeys[$n];
            $column = (string)$affected['column'];
            $companions = RecyclePolicy::COMPANIONS[$affected['table']][$column] ?? [];
            foreach ($items as list($item, $current)) {
                // Skip a row that the restore already put back from the
                // copy, such as a saved filter that the user owns and created.
                if (self::_holds($restored[$affected['table']] ?? [], $key, $item['id'])) {
                    continue;
                }
                // A scope with no network can not have a registration profile
                // (#3688). Its network was cleared after the delete.
                if (!is_array($current) || null !== $current[$column]
                    || ('nsRegProfileID' === $column
                    && !NetworkScopes::hasNetwork(['network' => $current['nsNetwork']]))
                    || !self::_visible($affected['table'], $item['id'])
                ) {
                    $report['notRepointed']++;
                    continue;
                }
                $set = [$column => $row[$affected['pcolumn']]];
                foreach ($companions as $companion) {
                    if (array_key_exists($companion, (array)($item['companions'] ?? []))) {
                        $set[$companion] = $item['companions'][$companion];
                    }
                }
                self::_update($affected['table'], $set, $key, $item['id'], $column);
                $report['repointed']++;
            }
        }
        return $report;
    }

    /**
     * The columns that prove a row is the same object, as JSON text. Empty
     * when a column is missing or is not valid UTF-8.
     */
    private static function _proof(array $columns, array $row): string
    {
        $proof = array_intersect_key($row, array_flip($columns));
        ksort($proof);
        return count($proof) === count($columns) ? (string)json_encode(array_map('strval', $proof)) : '';
    }

    /**
     * Reads the proof of many rows in batches, never one query for each.
     *
     * @param string $table   the table
     * @param string $key     its key column
     * @param array  $columns the columns that prove a row
     * @param array  $ids     the keys to read
     * @param bool   $lock    whether to lock the rows
     *
     * @return array key => proof, for each row that exists
     */
    private static function _proofs($table, $key, array $columns, array $ids, $lock): array
    {
        $proofs = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            list($in, $bind) = self::_in($chunk);
            foreach (self::rows(
                'SELECT * FROM ' . self::_identifier($table) . ' WHERE ' . self::_identifier($key)
                . $in . ($lock ? ' FOR UPDATE' : ''),
                $bind
            ) as $row) {
                $proofs[(int)$row[$key]] = self::_proof($columns, $row);
            }
        }
        return $proofs;
    }

    /** An IN list of ids with its bound values. */
    private static function _in(array $ids): array
    {
        $bind = [];
        foreach ($ids as $n => $id) {
            $bind[':i' . $n] = (int)$id;
        }
        return [' IN (' . implode(',', array_keys($bind)) . ')', $bind];
    }

    /**
     * Counts the identity links of a provider, and about how many bytes
     * their JSON text needs, without reading them. JSON writes a character
     * outside ASCII as six bytes, and this counts six or more for it.
     *
     * @param string $child the link table
     * @param array  $link  its RecyclePolicy::IDENTITY_LINKS entry
     * @param int    $id    the provider's id
     *
     * @return int[] [links, bytes]
     */
    private static function _linkCopySize($child, array $link, $id): array
    {
        $from = ' FROM ' . self::_identifier($child) . ' AS `l`';
        $where = ' WHERE `l`.' . self::_identifier($link['owner']) . ' = :id';
        $first = self::rows('SELECT `l`.*' . $from . $where . ' LIMIT 1', [':id' => $id])[0] ?? null;
        if (null === $first) {
            return [0, 0];
        }
        $bytes = [];
        foreach (['l' => array_keys($first), 'u' => RecyclePolicy::ACCOUNT_PROOF] as $alias => $columns) {
            foreach ($columns as $column) {
                $value = "`$alias`." . self::_identifier($column);
                $bytes[] = strlen($column) . " + IFNULL(LENGTH($value) + 4 * (LENGTH($value) - CHAR_LENGTH($value)), 0)";
            }
        }
        $size = self::rows(
            'SELECT COUNT(*) AS `n`, SUM(' . implode(' + ', $bytes) . ') AS `bytes`' . $from
            . ' LEFT JOIN `users` AS `u` ON `u`.`uId` = `l`.' . self::_identifier($link['user']) . $where,
            [':id' => $id]
        )[0];
        return [(int)$size['n'], (int)$size['bytes']];
    }

    /**
     * The largest copy that may hold identity links. The server refuses a
     * statement larger than max_allowed_packet, which can be less. The
     * margin is for the rest of the statement.
     */
    private static function _linkCopyLimit(): int
    {
        $packet = (int)(self::rows('SELECT @@max_allowed_packet AS `size`')[0]['size'] ?? 0);
        return min(RecyclePolicy::MAX_LINK_COPY_BYTES, $packet - 65536);
    }

    /**
     * Takes the identity links out of the saved tables and says which come
     * back (RecyclePolicy::IDENTITY_LINKS). The copy is of one side of each
     * link, the user or the provider, and each link must name it. A link in
     * the copy of any other object is left out. The other side must be live, and
     * provably the same one: another account or provider can hold its id by
     * now. This locks each other side and each live link that can conflict.
     *
     * A link whose other side is still in Recently Deleted moves to that
     * entry, so it comes back whichever of the two is restored last.
     * A plugin that is gone, or its table, leaves the link out; it does not
     * refuse the restore.
     *
     * @param array $tables   the saved tables; the links are removed
     * @param array $snapshot the decoded snapshot
     * @param array $entry    the registry entry of the type
     * @param array $root     the saved root row
     *
     * @throws \RuntimeException 409 when a link is not of this object
     *
     * @return array [table => rows to insert, reason => count left out]
     */
    private static function _identityLinks(array &$tables, array $snapshot, array $entry, array $root): array
    {
        $links = [];
        $left = ['provider' => 0, 'account' => 0, 'linked' => 0, 'taken' => 0, 'moved' => 0, 'unkept' => 0];
        $id = (int)$root[$entry['key']];
        $ofUser = 'users' === $entry['table'];
        foreach (array_intersect_key(RecyclePolicy::IDENTITY_LINKS, $tables) as $child => $link) {
            $rows = (array)$tables[$child];
            unset($tables[$child]);
            list($mine, $other) = $ofUser ? [$link['user'], $link['owner']] : [$link['owner'], $link['user']];
            // A link names a user and a provider. The copy of anything else
            // has none, whatever its id is.
            if (!$ofUser && $entry['table'] !== $link['provider']) {
                $left['unkept'] += count($rows);
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row) || $id !== (int)($row[$mine] ?? 0)) {
                    throw new \RuntimeException(_('The saved copy contains an invalid assignment.'), 409);
                }
            }
            if (!self::_lockedPluginTable($child) || !self::_lockedPluginTable($link['provider'])) {
                $left[$ofUser ? 'provider' : 'unkept'] += count($rows);
                continue;
            }
            $ids = array_column($rows, $other);
            if ($ofUser) {
                $saved = (array)($snapshot['providers'][$link['provider']] ?? []);
                $live = self::_proofs($link['provider'], $link['pkey'], $link['same'], $ids, true);
            } else {
                $saved = (array)($snapshot['accounts'] ?? []);
                $live = self::_proofs('users', 'uId', RecyclePolicy::ACCOUNT_PROOF, $ids, true);
            }
            $ready = [];
            $waiting = [];
            foreach ($rows as $row) {
                $key = (int)($row[$other] ?? 0);
                $now = $live[$key] ?? '';
                if ('' === $now || $now !== ($saved[$key] ?? null)) {
                    $waiting[$key][] = $row;
                    continue;
                }
                $ready[] = $row;
            }
            if ($waiting) {
                $moved = self::_moveLinks((string)$child, $link, $ofUser, $id, $root, $waiting, $saved);
                $left['moved'] += $moved;
                $left[$ofUser ? 'provider' : 'account'] += count($rows) - count($ready) - $moved;
            }
            // One read for a provider: all its live links.
            $holders = $ofUser || !$ready ? [] : self::matching($child, [$link['owner'] => $id]);
            $linked = array_flip(array_column($holders, $link['user']));
            $held = array_flip(array_column($holders, $link['external']));
            foreach ($ready as $row) {
                $external = (string)($row[$link['external']] ?? '');
                if ($ofUser) {
                    // A table without its foreign key can still have the
                    // user's old link: it is not another account's.
                    $linked = self::matching(
                        $child,
                        [$link['owner'] => (int)$row[$link['owner']], $link['user'] => $id]
                    ) ? [$id => true] : [];
                }
                if (isset($linked[$row[$link['user']]])) {
                    $left['linked']++;
                    continue;
                }
                if ($ofUser) {
                    $held = array_flip(array_column(self::matching(
                        $child,
                        [$link['owner'] => (int)$row[$link['owner']], $link['external'] => $external]
                    ), $link['external']));
                }
                // The column compares without case; an identity does not.
                if (isset($held[$external])) {
                    $left['taken']++;
                    continue;
                }
                // A new id: nothing names it, and another link can have it.
                unset($row[$link['key']]);
                $links[$child][] = $row;
            }
        }
        return [$links, $left];
    }

    /**
     * Moves links to the Recently Deleted entries of their other side. That
     * entry must be provably of the same object, and have room.
     *
     * @param string $child   the link table
     * @param array  $link    its RecyclePolicy::IDENTITY_LINKS entry
     * @param bool   $ofUser  whether the restored object is the user
     * @param int    $id      the id of the restored object
     * @param array  $root    its saved row
     * @param array  $waiting other side's id => rows
     * @param array  $saved   other side's id => proof, from the copy
     *
     * @return int the number of links moved
     */
    private static function _moveLinks(
        $child,
        array $link,
        $ofUser,
        $id,
        array $root,
        array $waiting,
        array $saved
    ): int {
        $table = $ofUser ? $link['provider'] : 'users';
        $type = RecyclePolicy::tableEntry($table)['class'] ?? null;
        $proof = self::_proof($ofUser ? RecyclePolicy::ACCOUNT_PROOF : $link['same'], $root);
        if (null === $type || '' === $proof) {
            return 0;
        }
        $limit = self::_linkCopyLimit();
        $moved = 0;
        foreach (array_chunk(array_keys($waiting), 500) as $chunk) {
            list($in, $bind) = self::_in($chunk);
            foreach (self::rows(
                'SELECT `doID`,`doType`,`doObjectID`,`doSnapshot` FROM `deletedObjects`'
                . ' WHERE `doType` = :type AND `doObjectID`' . $in . ' FOR UPDATE',
                [':type' => $type] + $bind
            ) as $entry) {
                $key = (int)$entry['doObjectID'];
                $copy = json_decode((string)$entry['doSnapshot'], true);
                $row = $copy['root']['row'] ?? null;
                if ($type !== $entry['doType'] || !isset($waiting[$key], $saved[$key]) || !is_array($row)
                    || $table !== ($copy['root']['table'] ?? null) || '' === $saved[$key]
                    || self::_proof($ofUser ? $link['same'] : RecyclePolicy::ACCOUNT_PROOF, $row) !== $saved[$key]
                ) {
                    continue;
                }
                $copy['tables'][$child] = array_merge((array)($copy['tables'][$child] ?? []), $waiting[$key]);
                if ($ofUser) {
                    $copy['accounts'][$id] = $proof;
                } else {
                    $copy['providers'][$link['provider']][$id] = $proof;
                }
                $json = json_encode($copy, JSON_THROW_ON_ERROR);
                if (strlen($json) > $limit) {
                    continue;
                }
                self::$DB->query(
                    'UPDATE `deletedObjects` SET `doSnapshot` = :snap WHERE `doID` = :id',
                    [],
                    [':snap' => $json, ':id' => (int)$entry['doID']]
                );
                $moved += count($waiting[$key]);
                unset($waiting[$key]);
            }
        }
        return $moved;
    }

    /**
     * Inserts identity links in batches. A batch that a unique key refuses
     * goes in row by row, so one link in use leaves only itself out.
     *
     * @return int the number of links a unique key refused
     */
    private static function _insertLinks(string $table, array $rows): int
    {
        // A link that moved between copies can have other columns.
        $groups = [];
        foreach ($rows as $row) {
            $groups[implode(',', array_keys($row))][] = $row;
        }
        $refused = 0;
        foreach ($groups as $group) {
            foreach (array_chunk($group, 500) as $chunk) {
                try {
                    self::insertRows($table, $chunk);
                } catch (\RuntimeException $e) {
                    if (409 !== $e->getCode()) {
                        throw $e;
                    }
                    if (1 === count($chunk)) {
                        $refused++;
                        continue;
                    }
                    foreach ($chunk as $row) {
                        $refused += self::_insertLinks($table, [$row]);
                    }
                }
            }
        }
        return $refused;
    }

    /**
     * Refuses a snapshot whose tables, columns or links the engine would
     * not have written. The names in a stored copy are data: a forged or
     * stale entry must not choose which table a restore writes to.
     *
     * A dependent table links to a declared parent by a declared key, or
     * to the root by the root's key (a cascade map row). A cleared row
     * names a declared SET NULL key on the root.
     */
    private static function _assertShape(array $entry, array $tables, array $edges, array $affected, array $relations)
    {
        $declared = [];
        foreach ($relations as $rel) {
            $declared[$rel['child']][$rel['column']][] = [$rel['parent'], $rel['pcolumn'], $rel['action']];
        }
        $bad = static function () {
            throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
        };
        foreach ($tables as $child => $rows) {
            foreach ((array)($edges[$child] ?? []) as $column => $parent) {
                if (!is_array($parent) || 2 !== count($parent)) {
                    $bad();
                }
                $parent = array_values($parent);
                $ok = false;
                foreach ($declared[$child][$column] ?? [] as $rel) {
                    $ok = $ok || ($rel[0] === $parent[0] && $rel[1] === $parent[1]);
                }
                $ok = $ok || ($parent[0] === $entry['table'] && $parent[1] === $entry['key']
                    && (RecyclePolicy::isCoreTable((string)$child) || isset($declared[$child])));
                if (!$ok) {
                    $bad();
                }
            }
        }
        foreach ($affected as $item) {
            $ok = false;
            foreach ($declared[(string)($item['table'] ?? '')][(string)($item['column'] ?? '')] ?? [] as $rel) {
                $ok = $ok || ($rel[0] === $entry['table'] && $rel[1] === ($item['pcolumn'] ?? null)
                    && 'SET NULL' === $rel[2]);
            }
            if (!$ok) {
                $bad();
            }
        }
    }

    /** The enabled declarations, by constraint name, core and plugin. */
    private static function _relations(): array
    {
        $map = [];
        foreach (SchemaReconciler::constraints() as $relation) {
            if (!empty($relation['enabled']) && in_array($relation['action'] ?? '', ['CASCADE', 'SET NULL', 'RESTRICT'], true)) {
                $map[strtolower(SchemaReconciler::constraintName($relation))] = $relation;
            }
        }
        return $map;
    }

    /** Copies the installed CASCADE children of one row, recursively. */
    private static function _captureChildren($table, array $row, array &$state, array $path)
    {
        // An identity link has no children. A provider can have thousands,
        // so do not search the declarations for each.
        if (isset(RecyclePolicy::IDENTITY_LINKS[$table])) {
            return;
        }
        $runtime = RecyclePolicy::runtimeTables();
        foreach (self::_relations() as $rel) {
            if ($rel['parent'] !== $table || 'CASCADE' !== $rel['action'] || !isset($row[$rel['pcolumn']])
                || !self::_installed($rel, $state['installed'])
            ) {
                continue;
            }
            $child = $rel['child'];
            if (isset($state['tooMany'][$child])) {
                continue;
            }
            $rows = self::matching($child, [$rel['column'] => $row[$rel['pcolumn']]]);
            $kind = null;
            if ('work' === $rel['class'] || in_array($child, $runtime, true)
                || RecyclePolicy::leftOut($child, $table)
            ) {
                $kind = 'omitted';
            } elseif (!in_array($rel['class'], ['junction', 'satellite'], true)
                || RecyclePolicy::unresolvedPoly($child)
            ) {
                $kind = 'unrestorable';
            }
            if (null !== $kind) {
                foreach ($rows as $dependent) {
                    self::_countOnce($child, $dependent, $kind, $state);
                }
                continue;
            }
            if (isset($path[$child])) {
                throw new \RuntimeException(_('A recycle bin dependency is circular.'), 409);
            }
            foreach ($rows as $dependent) {
                if (self::_keep($child, $dependent, [$rel['column'] => [$table, $rel['pcolumn']]], $state)) {
                    self::_captureChildren($child, $dependent, $state, $path + [$child => true]);
                }
            }
        }
    }

    /** The surviving rows an installed SET NULL key will clear (D10). */
    private static function _captureAffected($table, array $row, array $installed)
    {
        $affected = [];
        foreach (self::_relations() as $rel) {
            if ($rel['parent'] !== $table || 'SET NULL' !== $rel['action'] || !isset($row[$rel['pcolumn']])
                || !self::_installed($rel, $installed)
            ) {
                continue;
            }
            $child = $rel['child'];
            $pluginKey = null;
            if (RecyclePolicy::isCoreTable($child)) {
                $key = RecyclePolicy::primaryKey($child);
            } else {
                if (!self::_pointBackInstalled($rel, $installed)) {
                    continue;
                }
                self::_lockPluginTable($child);
                $pluginKeys = RecyclePolicy::pluginKeys($child);
                if (null === $pluginKeys) {
                    // Not "no usable key": the copy would lack these links,
                    // and nobody would know (#4516).
                    throw new \PDOException('Unable to read installed plugin constraints');
                }
                $pluginKey = RecyclePolicy::pluginPointBackKey($pluginKeys);
                $key = null === $pluginKey ? [] : [$pluginKey['column']];
            }
            if (1 !== count($key)) {
                continue;
            }
            $companions = RecyclePolicy::COMPANIONS[$rel['child']][$rel['column']] ?? [];
            $items = [];
            foreach (self::matching($rel['child'], [$rel['column'] => $row[$rel['pcolumn']]]) as $survivor) {
                $id = (int)$survivor[$key[0]];
                if (null !== $pluginKey && ($id < 1 || (string)$id !== (string)$survivor[$key[0]])) {
                    // D10 uses positive ids that PHP and the scope check can represent.
                    continue;
                }
                $items[] = [
                    'id' => $id,
                    'companions' => array_intersect_key($survivor, array_flip($companions))
                ];
            }
            if ($items) {
                $item = [
                    'table' => $rel['child'],
                    'column' => $rel['column'],
                    'pcolumn' => $rel['pcolumn'],
                    'rows' => $items
                ];
                if (null !== $pluginKey) {
                    $item['key'] = $pluginKey;
                }
                $affected[] = $item;
            }
        }
        return $affected;
    }

    /** Adds a row once, by table and primary key. False when already kept. */
    private static function _keep($table, array $row, array $edge, array &$state)
    {
        $identity = self::_identity($table, $row);
        if (isset($state['seen'][$table][$identity])) {
            return false;
        }
        $state['seen'][$table][$identity] = true;
        $state['tables'][$table][] = self::_strip($table, $row);
        foreach ($edge as $column => $parent) {
            $state['edges'][$table][$column] = $parent;
        }
        return true;
    }

    /**
     * Counts a row that is not kept in `omitted` or `unrestorable`, once
     * per table and primary key.
     *
     * @param string $table the table
     * @param array  $row   the row
     * @param string $kind  omitted or unrestorable
     * @param array  $state the capture state
     *
     * @return void
     */
    private static function _countOnce($table, array $row, $kind, array &$state)
    {
        $identity = self::_identity($table, $row);
        if (isset($state['counted'][$table][$identity])) {
            return;
        }
        $state['counted'][$table][$identity] = true;
        $state[$kind][$table] = ($state[$kind][$table] ?? 0) + 1;
    }

    /** The primary key of a row, or the whole row for a table with none known. */
    private static function _identity($table, array $row)
    {
        $key = RecyclePolicy::primaryKey($table);
        if (isset(RecyclePolicy::IDENTITY_LINKS[$table])) {
            $key = [RecyclePolicy::IDENTITY_LINKS[$table]['key']];
        }
        if (!$key) {
            return serialize($row);
        }
        return serialize(array_intersect_key($row, array_flip($key)));
    }

    /** Removes the credential columns of a row. */
    private static function _strip($table, array $row)
    {
        $columns = RecyclePolicy::CREDENTIAL_COLUMNS[$table] ?? [];
        return $columns ? array_diff_key($row, array_flip($columns)) : $row;
    }

    /** The filter term whose values are the deleted ids, or null. */
    private static function _ownerField(array $where, array $ids)
    {
        sort($ids);
        foreach ($where as $field => $value) {
            $values = array_values(array_unique(array_map('intval', (array)$value)));
            sort($values);
            if ($values && $values === $ids) {
                return (string)$field;
            }
        }
        return null;
    }

    /** Whether a declaration links this child column to the table. */
    private static function _declares($child, $column, $parent)
    {
        foreach (self::_relations() as $rel) {
            if ($rel['child'] === $child && $rel['column'] === $column && $rel['parent'] === $parent) {
                return true;
            }
        }
        return false;
    }

    /**
     * The other parents a row names: each declared key and the core owner
     * resolver, less the owner edges.
     *
     * @return array list of [table, column, value, relation]
     */
    private static function _parentsOf($table, array $row, array $edgeColumns, array $relations)
    {
        $parents = [];
        foreach ($relations as $rel) {
            if ($rel['child'] !== $table || in_array($rel['column'], $edgeColumns, true)
                || !isset($row[$rel['column']])
            ) {
                continue;
            }
            $parents[] = [$rel['parent'], $rel['pcolumn'], $row[$rel['column']], $rel];
        }
        if (isset(RecyclePolicy::OWNERS[$table])) {
            list($column, $selector, $classes) = RecyclePolicy::OWNERS[$table];
            if (!in_array($column, $edgeColumns, true) && isset($row[$column])) {
                $class = $classes[(string)($row[$selector] ?? '')] ?? null;
                $vars = null === $class ? null : RouteRead::_classVars($class);
                if (null === $vars) {
                    throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
                }
                $parents[] = [
                    $vars['databaseTable'],
                    $vars['databaseFields']['id'],
                    $row[$column],
                    ['action' => 'RESTRICT', 'column' => $column]
                ];
            }
        }
        return $parents;
    }

    /** Locks a live parent once and says whether it exists. */
    private static function _probe(array $parent, array &$live)
    {
        list($table, $column, $value) = $parent;
        $key = $table . '|' . $column . '|' . $value;
        if (!isset($live[$key])) {
            $live[$key] = (bool)self::matching($table, [$column => $value]);
        }
        return $live[$key];
    }

    /** Whether the caller can see a live row of this table. */
    private static function _visible($table, $id)
    {
        $entry = RecyclePolicy::tableEntry($table);
        if (null === $entry) {
            // A table no class reads has no node to judge it by.
            return Authorization::can('*');
        }
        return RecyclePolicy::inScope($entry, (int)$id);
    }

    /**
     * Why a dependent row cannot be restored, or null when it can.
     *
     * @return array|null a report line
     */
    private static function _dependentReason($table, array $row, array $edges, array $tables, array $restored, array $relations, array &$live)
    {
        $owned = false;
        foreach ($edges as $column => $parent) {
            if (!is_array($parent) || 2 !== count($parent) || !isset($row[$column])) {
                continue;
            }
            list($ptable, $pcolumn) = $parent;
            if (self::_holds($restored[$ptable] ?? [], $pcolumn, $row[$column])) {
                $owned = true;
                break;
            }
            if (!self::_holds($tables[$ptable] ?? [], $pcolumn, $row[$column])) {
                throw new \RuntimeException(_('The saved copy contains an invalid assignment.'), 409);
            }
        }
        $self = RecyclePolicy::primaryKey($table);
        $selfID = 1 === count($self) ? (int)($row[$self[0]] ?? 0) : 0;
        if (!$owned) {
            return ['type' => self::_label($table), 'id' => $selfID, 'reason' => 'parent'];
        }
        foreach (self::_parentsOf($table, $row, array_keys($edges), $relations) as $parent) {
            list($ptable, $pcolumn, $value) = $parent;
            if (self::_holds($restored[$ptable] ?? [], $pcolumn, $value)) {
                continue;
            }
            if (self::_holds($tables[$ptable] ?? [], $pcolumn, $value)) {
                return ['type' => self::_label($table), 'id' => $selfID, 'reason' => 'parent'];
            }
            if (!self::_probe($parent, $live)) {
                return ['type' => self::_label($ptable), 'id' => (int)$value, 'reason' => 'missing'];
            }
            if (!self::_visible($ptable, $value)) {
                return ['type' => self::_label($ptable), 'id' => (int)$value, 'reason' => 'scope'];
            }
        }
        return null;
    }

    /** Whether a list of rows holds this value in this column. */
    private static function _holds(array $rows, $column, $value)
    {
        foreach ($rows as $candidate) {
            if (is_array($candidate) && isset($candidate[$column])
                && (string)$candidate[$column] === (string)$value
            ) {
                return true;
            }
        }
        return false;
    }

    /** Orders the dependent tables so a parent comes before its child. */
    private static function _order(array $tables, $root, array $relations)
    {
        sort($tables);
        $ordered = [];
        $done = [$root => true];
        while ($tables) {
            $progress = false;
            foreach ($tables as $n => $table) {
                foreach ($relations as $rel) {
                    if ($rel['child'] === $table && $rel['parent'] !== $table
                        && in_array($rel['parent'], $tables, true) && !isset($done[$rel['parent']])
                    ) {
                        continue 2;
                    }
                }
                $ordered[] = $table;
                $done[$table] = true;
                unset($tables[$n]);
                $progress = true;
            }
            if (!$progress) {
                throw new \RuntimeException(_('A recycle bin dependency is circular.'), 409);
            }
        }
        return $ordered;
    }

    /** The class name of a table for a report line, or the table name. */
    private static function _label($table)
    {
        return RecyclePolicy::tableEntry($table)['class'] ?? (string)$table;
    }

    /** The class name of a table for a refusal, which never prints a table name. */
    private static function _refusalType($table)
    {
        return RecyclePolicy::tableEntry($table)['class'] ?? _('a saved link');
    }

    /**
     * The names of columns for a refusal, which never prints a column name.
     * The field and not its value: a unique column can hold a secret.
     */
    private static function _refusalFields($table, array $columns)
    {
        $class = RecyclePolicy::tableEntry($table)['class'] ?? null;
        $fields = null === $class ? [] : array_flip(RouteRead::_classVars($class)['databaseFields']);
        $words = ['name' => _('name'), 'path' => _('path'), 'mac' => _('MAC address')];
        $names = [];
        foreach ($columns as $column) {
            $field = $fields[$column] ?? null;
            $names[] = null === $field ? _('value') : ($words[$field] ?? $field);
        }
        return implode(', ', $names);
    }

    /** Points one surviving row back while it is still clear. */
    private static function _update($table, array $set, $key, $id, $column)
    {
        $parts = [];
        $bind = [':id' => (int)$id];
        foreach ($set as $name => $value) {
            $placeholder = ':p' . count($bind);
            $parts[] = self::_identifier($name) . ' = ' . $placeholder;
            $bind[$placeholder] = $value;
        }
        $query = self::$DB->query(
            'UPDATE ' . self::_identifier($table) . ' SET ' . implode(',', $parts)
            . ' WHERE ' . self::_identifier($key) . ' = :id AND ' . self::_identifier($column) . ' IS NULL',
            [],
            $bind
        );
        if (false !== $query->error) {
            throw new \PDOException('Unable to point a row back');
        }
    }

    /** Reads rows on the transaction connection. */
    public static function rows($sql, array $bind = [])
    {
        $query = self::$DB->query($sql, [], $bind);
        if (false !== $query->error) {
            throw new \PDOException('Unable to read snapshot rows');
        }
        return (array)$query->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
    }

    /** Whether the database has this table. */
    private static function _tableExists(string $table): bool
    {
        return (bool)self::rows(
            'SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t',
            [':t' => $table]
        );
    }

    /** Keeps the plugin table definition stable for the rest of the restore transaction. */
    private static function _lockPluginTable(string $table): void
    {
        try {
            self::rows('SELECT 1 FROM ' . self::_identifier($table) . ' LIMIT 0 FOR UPDATE');
        } catch (\PDOException $e) {
            if (1146 === (int)($e->errorInfo[1] ?? 0)) {
                throw new \RuntimeException(_('A plugin table required by the saved copy is missing.'), 409);
            }
            throw $e;
        }
    }

    /** Locks a plugin table. False when it is gone; any other error is thrown. */
    private static function _lockedPluginTable(string $table): bool
    {
        try {
            self::_lockPluginTable($table);
        } catch (\RuntimeException $e) {
            if (409 !== $e->getCode()) {
                throw $e;
            }
            return false;
        }
        return true;
    }

    /**
     * Checks plugin indexes against the values that will actually be inserted.
     * Cache metadata only within this restore. The table metadata lock and
     * row locks live until the caller commits or rolls back.
     */
    private static function _insertRestored(string $table, array $row, ?array $entry, array &$pluginKeys): void
    {
        if (!RecyclePolicy::isCoreTable($table)) {
            if (!array_key_exists($table, $pluginKeys)) {
                self::_lockPluginTable($table);
                $pluginKeys[$table] = RecyclePolicy::pluginKeys($table);
            }
            $keys = $pluginKeys[$table];
            $primary = $keys['PRIMARY'] ?? [];
            if (null !== $keys && null !== $entry
                && (1 !== count($primary) || $entry['key'] !== $primary[0]['column'] || null !== $primary[0]['prefix'])
            ) {
                // Preserve the root class's id check if the SQL primary key differs.
                self::_checkPluginConflict($table, $row, $entry, [['column' => $entry['key'], 'prefix' => null]]);
            }
            foreach ($keys ?? [] as $parts) {
                self::_checkPluginConflict($table, $row, $entry, $parts);
            }
        }
        self::insert($table, $row);
    }

    /** Finds the live holder of an ordinary unique key without exposing its key values. */
    private static function _checkPluginConflict(string $table, array $row, ?array $entry, array $parts): void
    {
        $columns = [];
        $predicates = [];
        $bind = [];
        foreach ($parts as $part) {
            $column = $part['column'];
            if (null === $column || null !== $part['prefix'] || !isset($row[$column])
                || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $column)
            ) {
                // SQL UNIQUE permits NULL in any part. Let the server check
                // expression and prefix indexes and values supplied by defaults.
                return;
            }
            $columns[] = $column;
            $placeholder = ':p' . count($bind);
            $bind[$placeholder] = $row[$column];
            $predicates[] = self::_identifier($column) . ' = ' . $placeholder;
        }
        // This lock comes after the scope checks, which read without a lock.
        // On MariaDB 11.6+ a key row that changed after that plain read
        // raises error 1020: someone else took the key, so it is a conflict.
        $query = null;
        try {
            $query = self::$DB->query(
                'SELECT * FROM ' . self::_identifier($table)
                . ' WHERE ' . implode(' AND ', $predicates) . ' LIMIT 1 FOR UPDATE',
                [],
                $bind
            );
            $code = false !== $query->error ? (int)$query->errorCode : 0;
        } catch (\PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if (1020 !== $code) {
                throw $e;
            }
        }
        if (1020 === $code) {
            throw new \RuntimeException(_('A live record conflicts with this snapshot.'), 409);
        }
        if (null === $query || false !== $query->error) {
            throw new \PDOException('Unable to read snapshot rows');
        }
        $holder = ((array)$query->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get())[0] ?? null;
        if (null === $holder) {
            return;
        }
        $holderEntry = $entry ?? RecyclePolicy::tableEntry($table);
        $rawID = $holder[$holderEntry['key'] ?? ''] ?? null;
        $id = (int)$rawID;
        throw new \RuntimeException(
            $id > 0 && (string)$id === (string)$rawID
                && (null !== $entry ? RecyclePolicy::inScope($entry, $id) : self::_visible($table, $id))
                ? sprintf(
                    _('Not restored: %1$s #%2$d (%3$s) already uses the saved %4$s.'),
                    self::_refusalType($table),
                    $id,
                    (string)($holder[$holderEntry['name']] ?? ''),
                    self::_refusalFields($table, $columns)
                )
                : _('A live record conflicts with this snapshot.'),
            409
        );
    }

    /** Inserts a row without updating any existing record. */
    public static function insert($table, array $row)
    {
        self::insertRows($table, [$row]);
    }

    /** Inserts rows that all have the same columns, in one statement. */
    public static function insertRows($table, array $rows)
    {
        $columns = array_map([self::class, '_identifier'], array_keys((array)reset($rows)));
        if (!$columns) {
            throw new \RuntimeException(_('The snapshot contains an empty row.'), 409);
        }
        $values = [];
        $bind = [];
        foreach ($rows as $row) {
            $placeholders = [];
            foreach ($row as $value) {
                $placeholder = ':p' . count($bind);
                $placeholders[] = $placeholder;
                $bind[$placeholder] = $value;
            }
            $values[] = '(' . implode(',', $placeholders) . ')';
        }
        $quiet = PDODB::$quietDuplicateKey;
        PDODB::$quietDuplicateKey = true;
        try {
            $query = self::$DB->query(
                'INSERT INTO ' . self::_identifier($table)
                . ' (' . implode(',', $columns) . ') VALUES ' . implode(',', $values),
                [],
                $bind
            );
            if (false !== $query->error) {
                if (1062 === (int)$query->errorCode) {
                    throw new \RuntimeException(_('A live record conflicts with this snapshot.'), 409);
                }
                throw new \PDOException('Unable to insert snapshot row');
            }
        } catch (\PDOException $e) {
            if (1062 === (int)($e->errorInfo[1] ?? 0)) {
                throw new \RuntimeException(_('A live record conflicts with this snapshot.'), 409);
            }
            throw $e;
        } finally {
            PDODB::$quietDuplicateKey = $quiet;
        }
    }

    /** Quotes a table or column identifier, never a row value. */
    private static function _identifier($name)
    {
        if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $name)) {
            throw new \RuntimeException(_('The snapshot contains an invalid identifier.'), 409);
        }
        return chr(96) . $name . chr(96);
    }
}
