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

use FOG\Base\FOGBase;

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

    /** Reads rows on the transaction connection. */
    public static function rows($sql, array $bind = [])
    {
        $query = self::$DB->query($sql, [], $bind);
        if (false !== $query->error) {
            throw new \PDOException('Unable to read snapshot rows');
        }
        $query->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
        if (false !== $query->error) {
            throw new \PDOException('Unable to fetch snapshot rows');
        }
        return (array)$query->get();
    }

    /** Inserts a row without updating any existing record. */
    public static function insert($table, array $row)
    {
        $columns = [];
        $bind = [];
        foreach ($row as $column => $value) {
            $columns[] = self::_identifier($column);
            $bind[':p' . count($bind)] = $value;
        }
        if (!$columns) {
            throw new \RuntimeException(_('The snapshot contains an empty row.'), 409);
        }
        try {
            $query = self::$DB->query(
                'INSERT INTO ' . self::_identifier($table)
                . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_keys($bind)) . ')',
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
