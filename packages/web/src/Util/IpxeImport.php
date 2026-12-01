<?php
/**
 * The plan for an iPXE menu import.
 *
 * PHP version 7.4+
 *
 * @category IpxeImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Boot\IpxeScriptCheck;
use FOG\Items\PXEMenuOptions;

/**
 * Checks an iPXE menu import file and plans the writes (#2272).
 *
 * The class holds no state. plan() reads no database: the page gives it the rows
 * of the file and a snapshot of the items on the server, and it answers with
 * every error, the skipped names, the warnings, and the items to create in an
 * order where every submenu comes before the items inside it. The page writes
 * nothing when the answer holds an error, so a bad row cannot leave half a
 * menu behind. inTransaction() is the one method that touches the database:
 * it wraps the writes the page makes in one transaction.
 *
 * @category IpxeImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class IpxeImport
{
    /**
     * The columns the export writes, lowercase. A column outside the list is
     * ignored with a warning. haspassword is a flag and not a field: the
     * password never travels in the file.
     *
     * @var string[]
     */
    const COLUMNS = [
        'name', 'description', 'params', 'default', 'regmenu', 'args',
        'hotkey', 'keysequence', 'order', 'parent', 'submenu', 'haspassword'
    ];
    /**
     * The longest name the pxeName column holds.
     *
     * @var int
     */
    const NAME_MAX = 100;
    /**
     * Checks the rows of a file against the items on the server.
     *
     * @param array[] $rows         Row number => column => text. The column
     *                              is lowercase. A JSON row may lack a column.
     * @param string[] $header      The column names of the file, lowercase.
     * @param array[] $existing     Server item name => ['id' => int,
     *                              'submenu' => int, 'depth' => int]. The
     *                              depth is how many submenus the item sits
     *                              in, as PXEMenuOptions::ancestors() counts.
     * @param bool    $serverHasDefault Whether a server item is the default.
     * @param string[] $rowErrors   Row number => a message for a row that
     *                              could not be read.
     *
     * @return array ['errors' => string[], 'skipped' => string[],
     *               'warnings' => string[], 'plan' => array[]]. A plan step
     *               is ['row', 'name', 'fields', 'parentID', 'parentRow']:
     *               parentRow is the file row whose new id is the parent, or
     *               0 and then parentID is the server item, or 0 for the top.
     */
    public static function plan(
        array $rows,
        array $header,
        array $existing,
        bool $serverHasDefault,
        array $rowErrors = []
    ): array {
        $errs = [];
        $warnings = [];
        $skipped = [];
        $known = [];
        foreach ($existing as $name => $item) {
            $known[self::_key((string)$name)] = $item;
        }
        $unknown = array_values(array_diff($header, self::COLUMNS));
        if (count($unknown) > 0) {
            $warnings[] = sprintf(
                _('Ignored unknown columns: %s'),
                implode(', ', $unknown)
            );
        }
        foreach ($rowErrors as $n => $message) {
            $errs[(int)$n][] = (string)$message;
        }
        // Pass one: the name of every row. A name on the server is skipped.
        $seen = [];
        $inFile = [];
        ksort($rows);
        foreach ($rows as $n => $row) {
            $n = (int)$n;
            if (isset($rowErrors[$n])) {
                continue;
            }
            $name = trim(self::_val($row, 'name'));
            if ('' === $name) {
                $errs[$n][] = _('The name is blank.');
                continue;
            }
            if (mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
                $errs[$n][] = sprintf(
                    _('The name %s is longer than %d characters.'),
                    $name,
                    self::NAME_MAX
                );
                continue;
            }
            $key = self::_key($name);
            if (isset($seen[$key])) {
                $errs[$n][] = sprintf(
                    _('The name %s is already in row #%d of the file.'),
                    $name,
                    $seen[$key]
                );
                continue;
            }
            $seen[$key] = $n;
            if (isset($known[$key])) {
                $skipped[] = $name;
                continue;
            }
            $inFile[$key] = $n;
        }
        // Pass two: the fields, the parent and the warnings of each new row.
        $steps = [];
        $defaultTaken = $serverHasDefault;
        foreach ($inFile as $key => $n) {
            $row = $rows[$n];
            $name = trim(self::_val($row, 'name'));
            $fields = self::_fields($row, $n, $errs);
            if (null === $fields) {
                continue;
            }
            if (in_array(
                IpxeScriptCheck::menuLabel($name),
                IpxeScriptCheck::reservedLabels(),
                true
            )) {
                $errs[$n][] = sprintf(
                    _('The name %s is used by the boot menu itself.'),
                    $name
                );
            }
            // The same check the edit form runs: an error refuses.
            $check = IpxeScriptCheck::check($fields['params']);
            foreach ($check['errors'] as $error) {
                $errs[$n][] = $error['message'];
            }
            $parentRaw = trim(self::_val($row, 'parent'));
            $parentID = 0;
            $parentRow = 0;
            if ('' !== $parentRaw && '0' !== $parentRaw) {
                $pkey = self::_key($parentRaw);
                // A name on the server is a skipped row, so it means the
                // server item.
                if (isset($known[$pkey])) {
                    if ((int)$known[$pkey]['submenu'] === 1) {
                        $parentID = (int)$known[$pkey]['id'];
                    }
                } elseif (isset($inFile[$pkey])
                    && 1 === self::_flag(self::_val($rows[$inFile[$pkey]], 'submenu'))
                ) {
                    $parentRow = $inFile[$pkey];
                }
                if (0 === $parentID && 0 === $parentRow) {
                    $errs[$n][] = sprintf(
                        _('The parent %s is not a submenu in the file or on this server.'),
                        $parentRaw
                    );
                }
            }
            if ($fields['default']) {
                if ($fields['submenu']) {
                    $errs[$n][] = _('A submenu cannot be the default item.');
                } elseif ('' !== $parentRaw && '0' !== $parentRaw) {
                    $errs[$n][] = _('The default item must be on the top menu.');
                } elseif ($defaultTaken) {
                    // Never take the default from an item on the server.
                    $fields['default'] = 0;
                    $warnings[] = sprintf(
                        _('Row #%d: %s was the default item on the source server. This menu already has a default item, so it was imported as not the default.'),
                        $n,
                        $name
                    );
                } else {
                    $defaultTaken = true;
                }
            }
            if (1 === self::_hintFlag(self::_val($row, 'haspassword'))) {
                $warnings[] = sprintf(
                    _('Row #%d: %s had a password on the source server. Set one here; it was imported without one.'),
                    $n,
                    $name
                );
            }
            $addresses = self::_addresses($fields['params']);
            if (count($addresses) > 0) {
                $warnings[] = sprintf(
                    _('Row #%d: %s holds an address (%s) that may point at the source server.'),
                    $n,
                    $name,
                    implode(', ', $addresses)
                );
            }
            $steps[$n] = [
                'row' => $n,
                'name' => $name,
                'fields' => $fields,
                'parentID' => $parentID,
                'parentRow' => $parentRow,
            ];
        }
        // Pass three: a submenu before the rows inside it.
        $plan = self::_order($steps);
        foreach (array_diff_key($steps, array_flip(array_column($plan, 'row'))) as $n => $step) {
            $errs[$n][] = sprintf(
                _('%s is inside a loop of submenus, or below one.'),
                $step['name']
            );
        }
        // Pass four: the depth save() allows, before any write. An item's
        // ancestors are its parent's ancestors plus the parent, and the
        // model refuses an item whose parent already has MAX_DEPTH - 1.
        $depthByID = [];
        foreach ($known as $item) {
            $depthByID[(int)$item['id']] = (int)($item['depth'] ?? 0);
        }
        // Read from each row's own parent column, not from the plan: a row
        // with an error of its own is not in the plan, and its children
        // must still be counted below it. A loop counts as 0; it is already
        // an error.
        $ancestors = [];
        $depthOf = function ($n, array $path) use (
            &$depthOf,
            &$ancestors,
            $rows,
            $known,
            $inFile,
            $depthByID
        ) {
            if (isset($ancestors[$n])) {
                return $ancestors[$n];
            }
            if (isset($path[$n])) {
                return 0;
            }
            $path[$n] = true;
            $raw = trim(self::_val($rows[$n], 'parent'));
            $depth = 0;
            if ('' !== $raw && '0' !== $raw) {
                $pkey = self::_key($raw);
                if (isset($known[$pkey])) {
                    $depth = ($depthByID[(int)$known[$pkey]['id']] ?? 0) + 1;
                } elseif (isset($inFile[$pkey])) {
                    $depth = $depthOf($inFile[$pkey], $path) + 1;
                }
            }
            return $ancestors[$n] = $depth;
        };
        foreach ($steps as $n => $step) {
            if ($depthOf($n, []) >= PXEMenuOptions::MAX_DEPTH) {
                $errs[$n][] = sprintf(
                    _('Submenus can be at most %d levels deep.'),
                    PXEMenuOptions::MAX_DEPTH - 1
                );
            }
        }
        ksort($errs);
        $errors = [];
        foreach ($errs as $n => $messages) {
            foreach ($messages as $message) {
                $errors[] = sprintf(_('Row #%d: %s'), $n, $message);
            }
        }
        return [
            'errors' => $errors,
            'skipped' => $skipped,
            'warnings' => $warnings,
            'plan' => $plan,
            // A skipped name is a warning too: the item in the file was not
            // imported, and the result must say so.
            'warned' => count($warnings) > 0 || count($skipped) > 0,
        ];
    }
    /**
     * Runs the writes in one transaction.
     *
     * Commits when $work returns. When $work throws, it rolls back and throws
     * the same exception again. A rollBack() that throws a PDOException means
     * the server already ended the transaction, which is the same end state,
     * so it never hides the first exception.
     *
     * @param object   $link The database handle: beginTransaction(),
     *                       commit() and rollBack().
     * @param callable $work The writes.
     *
     * @throws \Throwable What $work throws.
     *
     * @return mixed What $work returns.
     */
    public static function inTransaction($link, callable $work)
    {
        $link->beginTransaction();
        try {
            $result = $work();
            $link->commit();
            return $result;
        } catch (\Throwable $e) {
            try {
                $link->rollBack();
            } catch (\PDOException $ignored) {
                // No transaction left to roll back.
            }
            throw $e;
        }
    }
    /**
     * Puts each submenu before the rows inside it, file order otherwise.
     *
     * A row in a loop never becomes free, so it is missing from the answer.
     *
     * @param array[] $steps Row number => plan step.
     *
     * @return array[]
     */
    private static function _order(array $steps): array
    {
        $children = [];
        $queue = [];
        foreach ($steps as $n => $step) {
            if ($step['parentRow'] > 0 && isset($steps[$step['parentRow']])) {
                $children[$step['parentRow']][] = $n;
            } else {
                // The top, a server parent, or a parent row that has its
                // own error: the page writes nothing then.
                $queue[] = $n;
            }
        }
        $out = [];
        for ($i = 0; $i < count($queue); $i++) {
            $out[] = $steps[$queue[$i]];
            foreach ($children[$queue[$i]] ?? [] as $child) {
                $queue[] = $child;
            }
        }
        return $out;
    }
    /**
     * The fields of one row, or null when one is refused.
     *
     * @param array   $row  The row.
     * @param int     $n    The row number.
     * @param array[] $errs The errors by row, added to.
     *
     * @return array|null
     */
    private static function _fields(array $row, int $n, array &$errs): ?array
    {
        $bad = false;
        $flags = [];
        foreach (['default', 'hotkey', 'submenu'] as $col) {
            $flag = self::_flag(self::_val($row, $col));
            if (null === $flag) {
                $errs[$n][] = sprintf(_('%s must be a whole number.'), $col);
                $bad = true;
            }
            $flags[$col] = (int)$flag;
        }
        $reg = trim(self::_val($row, 'regmenu'));
        if ('' !== $reg && !ctype_digit($reg)) {
            $errs[$n][] = _('regMenu must be a whole number.');
            $bad = true;
        }
        $order = null;
        try {
            $order = PxeMenuOrder::parseOrder(self::_val($row, 'order'));
        } catch (\InvalidArgumentException $e) {
            $errs[$n][] = $e->getMessage();
            $bad = true;
        }
        if ($bad) {
            return null;
        }
        return [
            'description' => trim(self::_val($row, 'description')),
            'params' => trim(self::_val($row, 'params')),
            'default' => $flags['default'],
            'regMenu' => (int)$reg,
            'args' => trim(self::_val($row, 'args')),
            'hotkey' => $flags['hotkey'],
            'keysequence' => trim(self::_val($row, 'keysequence')),
            'order' => $order,
            'submenu' => $flags['submenu'],
        ];
    }
    /**
     * The IPv4 addresses and http(s) URLs in a script, each once.
     *
     * @param string $params The script.
     *
     * @return string[]
     */
    private static function _addresses(string $params): array
    {
        $found = [];
        if (preg_match_all('#https?://[^\s\'"]+#i', $params, $m)) {
            $found = $m[0];
            $params = str_replace($m[0], ' ', $params);
        }
        $octet = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
        if (preg_match_all(
            '#(?<![0-9.])' . $octet . '(?:\.' . $octet . '){3}(?![0-9.])#',
            $params,
            $m
        )) {
            $found = array_merge($found, $m[0]);
        }
        return array_values(array_unique($found));
    }
    /**
     * One column of a row, as text.
     *
     * @param array  $row The row.
     * @param string $col The lowercase column.
     *
     * @return string
     */
    private static function _val(array $row, string $col): string
    {
        return isset($row[$col]) ? (string)$row[$col] : '';
    }
    /**
     * A 0/1 flag: blank and 0 are 0, any other whole number is 1, and a
     * value that is not a whole number is null. The edit form and save()
     * treat a non-zero value as on.
     *
     * @param string $value The cell.
     *
     * @return int|null
     */
    private static function _flag(string $value): ?int
    {
        $value = trim($value);
        if ('' === $value) {
            return 0;
        }
        if (1 !== preg_match('/^[+-]?[0-9]+\z/', $value)) {
            return null;
        }
        return '' === ltrim($value, '+-0') ? 0 : 1;
    }
    /**
     * A flag that is only a hint: anything but blank and 0 is on.
     *
     * @param string $value The cell.
     *
     * @return int
     */
    private static function _hintFlag(string $value): int
    {
        $value = trim($value);
        return ('' === $value || '0' === $value) ? 0 : 1;
    }
    /**
     * The key a name compares by: the server collation ignores case.
     *
     * @param string $name The name.
     *
     * @return string
     */
    private static function _key(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }
}
