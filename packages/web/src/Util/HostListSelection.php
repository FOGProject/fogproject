<?php

declare(strict_types=1);

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\SmbiosIdentity;
use FOG\Items\Host;

/**
 * Resolves one batch of identifiers within the host list's visibility.
 */
class HostListSelection extends FOGBase
{
    const MAX_LINES = 500;
    const MAX_BYTES = 65536;
    const INVENTORY_COLUMNS = [
        'serial' => 'iSysserial',
        'asset' => 'iCaseasset',
        'other1' => 'iOtherTag',
        'other2' => 'iOtherTag1',
    ];

    /**
     * Returns a preview row for each nonempty line, in input order.
     *
     * @throws \InvalidArgumentException If the batch is invalid.
     * @throws \RuntimeException If the lookup fails.
     */
    public static function resolve(string $type, string $input): array
    {
        if ($type !== 'name' && $type !== 'mac' && !isset(self::INVENTORY_COLUMNS[$type])) {
            throw new \InvalidArgumentException(_('Choose a valid identifier type.'));
        }
        if (strlen($input) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(_('The list must be at most 64 KiB.'));
        }
        if (!preg_match('//u', $input) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $input)) {
            throw new \InvalidArgumentException(_('The list contains invalid characters.'));
        }
        $entries = [];
        $lookups = [];
        foreach (preg_split('/\r\n|\r|\n/', $input) ?: [] as $line) {
            $value = trim($line);
            if ($value === '') {
                continue;
            }
            if (count($entries) >= self::MAX_LINES) {
                throw new \InvalidArgumentException(
                    sprintf(_('Enter at most %d identifiers.'), self::MAX_LINES)
                );
            }
            $key = self::_lookupKey($type, $value);
            $forms = $key === null ? [] : [$key];
            // Older inventory reports stored HTML-escaped serials. Keep both
            // forms so two different hosts claiming a serial produce a tie.
            if ($type === 'serial' && $key !== null) {
                $forms = (array)SmbiosIdentity::storedForms(['serial' => $key])['serial'];
            }
            foreach ($forms as $form) {
                $lookups[':' . $form] = $form;
            }
            $entries[] = [$value, $key ?? $value, $forms];
        }
        if (!$entries) {
            throw new \InvalidArgumentException(_('Enter at least one identifier.'));
        }

        $matches = $lookups ? self::_find($type, array_values($lookups)) : [];
        $seen = [];
        $selected = [];
        $results = [];
        foreach ($entries as [$value, $key, $forms]) {
            $ids = [];
            $host = null;
            foreach ($forms as $form) {
                if (!isset($matches[':' . $form])) {
                    continue;
                }
                $match = $matches[':' . $form];
                $ids[(int)$match['firstID']] = true;
                $ids[(int)$match['lastID']] = true;
                $host = $match;
            }
            $row = ['value' => $value, 'status' => 'notFound'];
            $id = (int)array_key_first($ids);
            if (isset($seen[':' . $key]) || (count($ids) === 1 && isset($selected[$id]))) {
                $row['status'] = 'duplicate';
            } elseif (count($ids) > 1) {
                $row['status'] = 'ambiguous';
            } elseif ($id > 0 && $host !== null) {
                $row += ['id' => $id, 'name' => $host['name']];
                $row['status'] = 'found';
                $selected[$id] = true;
            }
            $seen[':' . $key] = true;
            $results[] = $row;
        }
        return $results;
    }

    /**
     * Normalizes hostnames and common MAC formats. Inventory values are
     * strings, with case, internal spaces, and leading zeros preserved.
     */
    private static function _lookupKey(string $type, string $value): ?string
    {
        if ($type === 'name') {
            return strtolower($value);
        }
        if ($type === 'mac') {
            if (!preg_match('/\A(?:[0-9a-f]{12}|[0-9a-f]{2}(?:([:-])[0-9a-f]{2})(?:\1[0-9a-f]{2}){4}|[0-9a-f]{4}(?:\.[0-9a-f]{4}){2})\z/i', $value)) {
                return null;
            }
            return implode(':', str_split(strtolower(str_replace([':', '-', '.'], '', $value)), 2));
        }
        if ($type === 'serial' && !SmbiosIdentity::isUsable(SmbiosIdentity::canonicalize($value))) {
            return null;
        }
        return $value;
    }

    /**
     * Queries all values at once. The extreme host IDs suffice to detect a
     * tie, even when many records contain the same value.
     */
    private static function _find(string $type, array $values): array
    {
        $id = '`hosts`.`hostID`';
        $where = ['`hostPending` = 0'];
        foreach ([Authorization::scopedObjectWhere('host', $id), Host::regularHostWhere($id)] as $scope) {
            if ($scope !== null) {
                $where[] = '(' . $scope . ')';
            }
        }
        $from = '`hosts`';
        if ($type === 'name') {
            $lookup = 'LOWER(TRIM(`hostName`))';
        } elseif ($type === 'mac') {
            $from .= ' JOIN `hostMAC` ON `hmHostID` = ' . $id . ' AND `hmPending` = 0';
            $lookup = 'LOWER(`hmMAC`)';
        } else {
            $from .= ' JOIN `inventory` ON `iHostID` = ' . $id;
            $lookup = 'TRIM(`' . self::INVENTORY_COLUMNS[$type] . '`)';
        }
        // Binary equality keeps collation rules from folding inventory tags
        // or treating accented and unaccented characters as equivalent.
        $params = [];
        foreach ($values as $i => $value) {
            $params[':value' . $i] = $value;
        }
        $where[] = 'BINARY ' . $lookup . ' IN (' . implode(', ', array_keys($params)) . ')';
        // A plugin can deny individual objects without supplying a list
        // boundary. In that case, check each candidate before counting it.
        $checkObjects = !Authorization::isUnrestricted()
            && self::$HookManager->hasListeners('OBJECT_SCOPE_CHECK');
        $select = $checkObjects
            ? "DISTINCT BINARY $lookup AS lookupKey, $id AS firstID, $id AS lastID, `hostName` AS name"
            : "BINARY $lookup AS lookupKey, MIN($id) AS firstID, MAX($id) AS lastID, MIN(`hostName`) AS name";
        $rows = self::$DB->query(
            "SELECT $select FROM $from WHERE " . implode(' AND ', $where)
            . ($checkObjects ? '' : ' GROUP BY lookupKey'),
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            throw new \RuntimeException(_('Could not resolve the host identifiers.'));
        }
        $matches = [];
        $allowed = [];
        foreach ($rows ?: [] as $row) {
            $key = ':' . $row['lookupKey'];
            if ($checkObjects) {
                $hostID = (int)$row['firstID'];
                $allowed[$hostID] = $allowed[$hostID] ?? Authorization::objectInScope('host', $hostID);
                if (!$allowed[$hostID]) {
                    continue;
                }
                if (isset($matches[$key])) {
                    $matches[$key]['lastID'] = $hostID;
                    continue;
                }
            }
            $matches[$key] = $row;
        }
        return $matches;
    }
}
