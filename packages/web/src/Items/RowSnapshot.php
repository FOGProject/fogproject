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

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\SchemaReconciler;

/**
 * Stores a root and its dependent rows. Callers supply table policies and own
 * the transaction. The database supplies the final uniqueness and FK checks.
 */
class RowSnapshot extends FOGBase
{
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
        if (self::$HookManager->hasListeners('RECYCLEBIN_CAPTURE')) {
            $extra = [];
            self::$HookManager->processEvent('RECYCLEBIN_CAPTURE', [
                'type' => $type, 'id' => $id, 'extra' => &$extra
            ]);
            $snapshot['extra'] = $extra;
        }
        return json_encode($snapshot, JSON_THROW_ON_ERROR);
    }

    /** Restores declared children, then gives the plugin its side-effect data. */
    public static function restoreExtensions($type, $id, array $snapshot, array &$report)
    {
        if (!empty($snapshot['pluginRows'])) {
            $root = $snapshot['root'];
            $map = self::_pluginConstraints();
            $installed = SchemaReconciler::constraintSnapshot();
            if (null === $installed) {
                throw new \PDOException('Unable to read installed plugin constraints');
            }
            self::_restoreCascades($root['table'], $root['row'], $snapshot['pluginRows'], $map, $installed, $report);
        }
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
                continue;
            }
            self::insert($rel['child'], $row);
            self::_restoreCascades($rel['child'], $row, $entry['children'], $map, $installed, $report);
        }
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

    /** Reads rows on the transaction connection. */
    public static function rows($sql, array $bind = [])
    {
        $query = self::$DB->query($sql, [], $bind);
        if (false !== $query->error) {
            throw new \PDOException('Unable to read snapshot rows');
        }
        return (array)$query->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
    }

    /** Inserts a row without updating any existing record. */
    public static function insert($table, array $row)
    {
        $columns = [];
        $placeholders = [];
        $bind = [];
        foreach ($row as $column => $value) {
            $columns[] = self::_identifier($column);
            $placeholder = ':p' . count($bind);
            $placeholders[] = $placeholder;
            $bind[$placeholder] = $value;
        }
        if (!$columns) {
            throw new \RuntimeException(_('The snapshot contains an empty row.'), 409);
        }
        try {
            $query = self::$DB->query(
                'INSERT INTO ' . self::_identifier($table)
                . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', $placeholders) . ')',
                [],
                $bind
            );
            if (false !== $query->error) {
                throw new \PDOException('Unable to insert snapshot row');
            }
        } catch (\PDOException $e) {
            if (1062 === (int)($e->errorInfo[1] ?? 0)) {
                throw new \RuntimeException(_('A live record conflicts with this snapshot.'), 409);
            }
            throw $e;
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
