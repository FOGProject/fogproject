<?php
/**
 * The label and goto check for an iPXE menu item script
 *
 * PHP version 7.4+
 *
 * @category IpxeScriptCheck
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

/**
 * The label and goto check for an iPXE menu item script (#2254)
 *
 * The boot menu pastes an item's params into one big script. A label that two
 * places define, or a goto that names no label, fails on the client at boot
 * time with no message the administrator can read. This class finds both when
 * the item is saved.
 *
 * Every method reads the values it is given and nothing else, so a test
 * loads the class by itself. The caller reads the menu items.
 *
 * @category IpxeScriptCheck
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class IpxeScriptCheck
{
    /**
     * The labels the menu builder always writes, whatever the items are.
     *
     * One list for labelsOnScreen() and the tests, so a label added to the
     * builder cannot leave the seed-data test checking an old list.
     *
     * @var string[]
     */
    const BUILDER_LABELS = [
        'MENU',
        'bootme',
        'console_set',
        'alt_console',
        'get_console'
    ];
    /**
     * The labels the menu builder writes only on a submenu screen.
     *
     * The top menu has no Back, so a goto fog.back there fails at boot.
     *
     * @var string[]
     */
    const SUBMENU_LABELS = ['fog.back'];
    /**
     * The labels inside the scripts the builder writes for built-in items:
     * memtest (_memtestChoice()) and Secure Boot key enrollment. They are on
     * a screen only when that item is, so they are reserved, not known.
     *
     * @var string[]
     */
    const ITEM_SCRIPT_LABELS = ['fog.memtest.efi', 'sbenrollfail'];
    /**
     * The variable every FOG menu sets to its own scheme, host and webroot.
     *
     * @var string
     */
    const BOOT_URL = '${boot-url}';
    /**
     * The line FOG itself writes to return to the main menu
     * (IpxeBootMenu). It keeps the scheme the menu came over (#2445).
     *
     * @var string
     */
    const RETURN_COMMAND = 'chain -ar ${boot-url}/service/ipxe/boot.php';
    /**
     * Every label the builder writes on some screen. A menu item may not be
     * named so that its label is one of these: its block would be emitted
     * first and take over every goto to that label.
     *
     * @return string[]
     */
    public static function reservedLabels(): array
    {
        return array_merge(
            self::BUILDER_LABELS,
            self::SUBMENU_LABELS,
            self::ITEM_SCRIPT_LABELS
        );
    }
    /**
     * A script's lines, as every line number in this class counts them.
     *
     * Public so a caller that maps a reported line back to its text splits
     * the script the same way (#2260).
     *
     * @param string $script The script.
     *
     * @return string[] The lines, untrimmed; index 0 is line 1.
     */
    public static function lines(string $script): array
    {
        return explode("\n", str_replace("\r\n", "\n", $script));
    }
    /**
     * Checks the labels and gotos of one item script.
     *
     * A duplicate label is an error, because iPXE jumps to the first one and
     * the second is dead code the author did not mean. A goto with no label
     * is a warning, because the boot menu builder defines labels around the
     * item (see labelsOnScreen()) that this text cannot show. A label that is
     * one of the known labels is a warning: it is defined twice on the menu
     * screen, by the builder or by another item.
     *
     * A goto target with a ${...} in it is a runtime value and is not
     * checked. `choose` targets are not checked.
     *
     * A chain, imgfetch, imgexec or kernel that loads FOG's own
     * /service/ipxe/ over a fixed http:// URL is a warning (#2445): on an
     * HTTPS boot it moves the whole menu to HTTP, and protected items are
     * then refused. It is never an error, because a site may boot over HTTP.
     *
     * @param string   $script      The item's params.
     * @param string[] $knownLabels Labels defined outside the script.
     *
     * @return array ['errors' => [], 'warnings' => []], each entry
     *               ['line' => int, 'message' => string]; a duplicate
     *               label error also has 'first', the line of the first
     *               definition; a warning also has 'kind', 'goto', 'label' or 'http'.
     */
    public static function check(string $script, array $knownLabels = []): array
    {
        $errors = [];
        $warnings = [];
        $lines = self::lines($script);
        // First pass: every label, so a goto may point forward.
        $defined = [];
        foreach ($lines as $index => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] !== ':') {
                continue;
            }
            $label = self::_labelOf($line);
            if ($label === '') {
                continue;
            }
            $number = $index + 1;
            // The boot menu pastes every item on a screen into one script,
            // so a label the menu or another item there already defines is
            // defined twice, and iPXE jumps to the first one (#2254).
            if (!isset($defined[$label])
                && in_array($label, $knownLabels, true)
            ) {
                $warnings[] = [
                    'line' => $number,
                    'kind' => 'label',
                    'label' => $label,
                    'message' => sprintf(
                        _('Line %d: label :%s is already defined on this menu, by the boot menu or another item. A goto %s jumps to the first one.'),
                        $number,
                        $label,
                        $label
                    ),
                ];
            }
            if (isset($defined[$label])) {
                $errors[] = [
                    'line' => $number,
                    // The line of the first definition. The script editor
                    // marks both lines (#2260).
                    'first' => $defined[$label],
                    'message' => sprintf(
                        _('Line %d: label :%s is already defined on line %d.'),
                        $number,
                        $label,
                        $defined[$label]
                    ),
                ];
                continue;
            }
            $defined[$label] = $number;
        }
        // Second pass: every goto.
        foreach ($lines as $index => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $count = count($tokens);
            for ($i = 0; $i < $count - 1; $i++) {
                if ($tokens[$i] !== 'goto') {
                    continue;
                }
                $target = $tokens[$i + 1];
                // A runtime value. Plain string search: ${ is iPXE syntax.
                if (strpos($target, '${') !== false) {
                    continue;
                }
                if (isset($defined[$target])
                    || in_array($target, $knownLabels, true)
                ) {
                    continue;
                }
                $number = $index + 1;
                $warnings[] = [
                    'line' => $number,
                    'kind' => 'goto',
                    'message' => sprintf(
                        _('Line %d: goto %s has no matching label in this item. It works only if the boot menu defines %s.'),
                        $number,
                        $target,
                        $target
                    ),
                ];
            }
        }
        // Third pass: a command that returns to FOG over plain HTTP (#2445).
        // FOG builds each menu with the scheme of the request, so on an
        // HTTPS boot one http:// chain to FOG's own endpoint moves the menu
        // to HTTP. Only a URL on /service/ipxe/ is FOG's own: an http://
        // ISO or installer elsewhere is meant. A warning, never an error.
        foreach ($lines as $index => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] === '#' || $line[0] === ':') {
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $count = count($tokens);
            $found = false;
            $command = '';
            $address = '';
            // A command starts the line or follows && or ||. Its operands
            // run to the next && or ||. iPXE command names are lowercase.
            for ($i = 0; $i < $count && !$found; $i++) {
                if ($i > 0 && !in_array($tokens[$i - 1], ['&&', '||'], true)) {
                    continue;
                }
                if (!in_array(
                    $tokens[$i],
                    ['chain', 'imgfetch', 'imgexec', 'kernel'],
                    true
                )) {
                    continue;
                }
                for ($j = $i + 1; $j < $count; $j++) {
                    if (in_array($tokens[$j], ['&&', '||'], true)) {
                        break;
                    }
                    // The scheme is case-insensitive; a quote may wrap the URL.
                    if (preg_match(
                        '#^(["\']?)(?i:http)://\S*?/service/ipxe/(\S*)$#',
                        $tokens[$j],
                        $match
                    )) {
                        $found = true;
                        $command = $tokens[$i];
                        // The same address over ${boot-url}: its path, query
                        // and quotes stay as they were.
                        $address = $match[1] . self::BOOT_URL . '/service/ipxe/' . $match[2];
                        break;
                    }
                }
            }
            if ($found) {
                $number = $index + 1;
                // Two fixes, each copyable in the editor (#2445). A chain to
                // boot.php is a return to the menu: the whole line FOG itself
                // writes replaces it. Any line can keep its own arguments, ||
                // handler and query, and change only the address.
                $fixes = [];
                if ($command === 'chain'
                    && preg_match('#^["\']?' . preg_quote(self::BOOT_URL, '#') . '/service/ipxe/boot\.php([?"\']|$)#', $address)
                ) {
                    $fixes[] = ['kind' => 'line', 'text' => self::RETURN_COMMAND];
                    $brief = sprintf(
                        _('Line %d: This command returns to FOG over plain HTTP. On an HTTPS boot it moves the menu to HTTP, and password-protected items are then refused.'),
                        $number
                    );
                    $message = sprintf(
                        _('Line %d: This command returns to FOG over plain HTTP. On an HTTPS boot it moves the menu to HTTP, and password-protected items are then refused. To return to the FOG menu, replace the line with: %s. To keep this line\'s own arguments and handlers, change only the address to: %s'),
                        $number,
                        self::RETURN_COMMAND,
                        $address
                    );
                } else {
                    $brief = sprintf(
                        _('Line %d: This command loads from FOG over plain HTTP. On an HTTPS boot it moves the menu to HTTP, and password-protected items are then refused.'),
                        $number
                    );
                    $message = sprintf(
                        _('Line %d: This command loads from FOG over plain HTTP. On an HTTPS boot it moves the menu to HTTP, and password-protected items are then refused. Change only the address to: %s'),
                        $number,
                        $address
                    );
                }
                $fixes[] = ['kind' => 'address', 'text' => $address];
                $warnings[] = [
                    'line' => $number,
                    'kind' => 'http',
                    'message' => $message,
                    // The editor shows this, with the fixes under it; the
                    // save shows the message, which names them in words.
                    'brief' => $brief,
                    'fixes' => $fixes,
                ];
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }
    /**
     * The warnings a change to the menu adds (#2254).
     *
     * $before is every item as stored; $after is every item as it will be
     * once the change is saved. The changed item gets every warning its
     * script has, label collisions included. Every other item gets only the
     * warnings it did not have before, named by the item: a goto the change
     * broke, or a label of its own that now collides, as when a moved item's
     * name, or a moved submenu's, is a label it defines. A collision is
     * reported once, by the first item that reports its label. A move, a
     * rename or a new label can break another item that the save never
     * touched.
     *
     * With one changed item, its own warnings are not named: the page shows
     * that item. With a list (a tree save moves several), every warning is.
     *
     * @param iterable   $before the items now, each with an id, a name, a
     *                           parent, params and the submenu flag
     * @param iterable   $after  the items after the change
     * @param int|int[]  $ownID  the changed item, or the ids of the changed
     *                           items; 0 for a new one
     *
     * @return string[]
     */
    public static function changeWarnings($before, $after, $ownID = 0): array
    {
        $own = array_map('intval', (array)$ownID);
        $nameOwn = is_array($ownID);
        $was = self::_warningsByItem($before);
        $now = self::_warningsByItem($after);
        $out = [];
        $reported = [];
        foreach ($now as $id => $item) {
            if (!in_array($id, $own, true)) {
                continue;
            }
            foreach ($item['messages'] as $message) {
                $out[] = $nameOwn
                    ? sprintf(_('Item %s: %s'), $item['name'], $message)
                    : $message;
            }
            $reported += $item['collisions'];
        }
        foreach ($now as $id => $item) {
            if (in_array($id, $own, true)) {
                continue;
            }
            $new = array_diff(
                $item['gotos'],
                $was[$id]['gotos'] ?? []
            );
            $collisions = array_diff_key(
                $item['collisions'],
                $was[$id]['collisions'] ?? [],
                $reported
            );
            $reported += $collisions;
            foreach (array_merge($new, array_values($collisions)) as $message) {
                $out[] = sprintf(_('Item %s: %s'), $item['name'], $message);
            }
        }
        return $out;
    }
    /**
     * Each item's label check warnings, against the labels on its screen.
     *
     * A submenu is skipped: its params are never emitted.
     *
     * @param iterable $items the items, as changeWarnings() takes them
     *
     * @return array [id => ['name' => string, 'messages' => string[],
     *               'gotos' => string[], 'collisions' => [label => string]]],
     *               gotos the goto warnings, collisions the label ones
     */
    private static function _warningsByItem($items): array
    {
        $list = [];
        foreach ($items as $item) {
            $list[] = (object)$item;
        }
        $byID = [];
        foreach ($list as $item) {
            if ((int)($item->submenu ?? 0)) {
                continue;
            }
            $result = self::check(
                (string)($item->params ?? ''),
                self::labelsOnScreen(
                    $list,
                    (int)($item->parent ?? 0),
                    (int)($item->id ?? 0)
                )
            );
            $byID[(int)($item->id ?? 0)] = [
                'name' => (string)($item->name ?? ''),
                'messages' => array_column($result['warnings'], 'message'),
                'gotos' => array_column(
                    array_filter(
                        $result['warnings'],
                        function ($warning) {
                            return 'goto' === $warning['kind'];
                        }
                    ),
                    'message'
                ),
                'collisions' => array_column(
                    array_filter(
                        $result['warnings'],
                        function ($warning) {
                            return 'label' === $warning['kind'];
                        }
                    ),
                    'message',
                    'label'
                ),
            ];
        }
        return $byID;
    }
    /**
     * The labels on one menu screen: what a goto there can reach.
     *
     * BUILDER_LABELS, plus fog.back on a submenu, plus one per menu item on
     * the same screen. The item label is the name with each run of
     * whitespace replaced by an underscore, as IpxeBootMenu::_menuOpt()
     * writes it.
     *
     * Only items with the same parent count. A submenu screen holds its own
     * items and not the top menu's, and the top menu holds no submenu's
     * items, so a goto to an item on another screen fails at boot (#2254).
     * The labels the other items' params define on that screen count too:
     * the screen is one script, so a goto may reach them, and defining one
     * again collides.
     *
     * @param iterable $items    menu items, each with an id, a name, a
     *                           parent and params
     * @param int      $parentID the submenu, 0 for the top menu
     * @param int      $exceptID the item being saved, whose params skip
     *
     * @return string[]
     */
    public static function labelsOnScreen(
        $items,
        $parentID = 0,
        $exceptID = 0
    ): array {
        $labels = array_merge(
            self::BUILDER_LABELS,
            (int)$parentID > 0 ? self::SUBMENU_LABELS : []
        );
        foreach ($items as $option) {
            $option = (object)$option;
            if ((int)($option->parent ?? 0) !== (int)$parentID) {
                continue;
            }
            $labels[] = self::menuLabel($option->name ?? '');
            // A submenu is drawn as a stub that opens it; its params are
            // never emitted, so they define no label here.
            if ((int)($option->id ?? 0) === (int)$exceptID
                || (int)($option->submenu ?? 0)
            ) {
                continue;
            }
            foreach (explode("\n", (string)($option->params ?? '')) as $raw) {
                $line = trim($raw);
                if ($line !== '' && $line[0] === ':') {
                    $labels[] = self::_labelOf($line);
                }
            }
        }
        return array_values(array_unique($labels));
    }
    /**
     * The boot menu label for a menu item name.
     *
     * Each run of whitespace becomes one underscore. The menu builder and
     * labelsOnScreen() both call this, so the label the builder writes and the
     * label the check expects cannot differ.
     *
     * @param mixed $name The menu item name.
     *
     * @return string
     */
    public static function menuLabel($name): string
    {
        return (string)preg_replace('#[\s]+#', '_', (string)$name);
    }
    /**
     * The lines of a script that check a password themselves (#2260).
     *
     * Before the native menu password (#2270), a script asked for a password
     * with `login` and compared it with `iseq ${password} <value>`. With the
     * native password on, the technician is asked twice, and the compared
     * value may sit in the script as plain text. The caller asks this only
     * when the native password is on.
     *
     * Each finding is a warning, never an error: a script may ask on
     * purpose. The message names the line and the command, never the line's
     * text, because the text can hold the old password.
     *
     * @param string $script The item's params.
     *
     * @return array[] Each ['line' => int, 'kind' => 'password',
     *                 'message' => string], in line order.
     */
    public static function legacyPassword(string $script): array
    {
        $found = [];
        $lines = self::lines($script);
        foreach ($lines as $index => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] === '#' || $line[0] === ':') {
                continue;
            }
            $tokens = preg_split('/\s+/', $line);
            $count = count($tokens);
            $login = false;
            $compare = false;
            // A command starts the line or follows && or ||.
            for ($i = 0; $i < $count; $i++) {
                if ($i > 0 && !in_array($tokens[$i - 1], ['&&', '||'], true)) {
                    continue;
                }
                if ($tokens[$i] === 'login') {
                    $login = true;
                }
                if ($tokens[$i] === 'iseq') {
                    $operands = implode(' ', array_slice($tokens, $i + 1, 2));
                    // Plain string search: ${ is iPXE syntax. Matches
                    // ${password} and a typed ${password:string}.
                    if (strpos($operands, '${password}') !== false
                        || strpos($operands, '${password:') !== false
                    ) {
                        $compare = true;
                    }
                }
            }
            $number = $index + 1;
            if ($login) {
                $found[] = [
                    'line' => $number,
                    'kind' => 'password',
                    'message' => sprintf(
                        _('Line %d: login asks for a password in the script. The menu password is on, so the technician is asked twice.'),
                        $number
                    ),
                ];
            }
            if ($compare) {
                $found[] = [
                    'line' => $number,
                    'kind' => 'password',
                    'message' => sprintf(
                        _('Line %d: iseq checks a password in the script. The menu password replaces this check, and the value it compares with can be read as plain text.'),
                        $number
                    ),
                ];
            }
        }
        return $found;
    }
    /**
     * The label a ":label" line defines.
     *
     * @param string $line A trimmed line that starts with a colon.
     *
     * @return string The text after the colon up to the first whitespace.
     */
    private static function _labelOf(string $line): string
    {
        $parts = preg_split('/\s+/', substr($line, 1), 2);
        return (string)$parts[0];
    }
}
