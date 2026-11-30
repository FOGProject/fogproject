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

use FOG\Router\Route;

/**
 * The label and goto check for an iPXE menu item script (#2254)
 *
 * The boot menu pastes an item's params into one big script. A label that two
 * places define, or a goto that names no label, fails on the client at boot
 * time with no message the administrator can read. This class finds both when
 * the item is saved.
 *
 * check() reads text only, so a test loads it by itself. builderLabels() is
 * the one method that reads the database.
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
     * One list for builderLabels() and the tests, so a label added to the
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
     * Every label the builder writes on some screen. A menu item may not be
     * named so that its label is one of these: its block would be emitted
     * first and take over every goto to that label.
     *
     * @return string[]
     */
    public static function reservedLabels(): array
    {
        return array_merge(self::BUILDER_LABELS, self::SUBMENU_LABELS);
    }
    /**
     * Checks the labels and gotos of one item script.
     *
     * A duplicate label is an error, because iPXE jumps to the first one and
     * the second is dead code the author did not mean. A goto with no label
     * is a warning, because the boot menu builder defines labels around the
     * item (see builderLabels()) that this text cannot show. A label that is
     * one of the known labels is a warning: it is defined twice on the menu
     * screen, by the builder or by another item.
     *
     * A goto target with a ${...} in it is a runtime value and is not
     * checked. `choose` targets are not checked.
     *
     * @param string   $script      The item's params.
     * @param string[] $knownLabels Labels defined outside the script.
     *
     * @return array ['errors' => [], 'warnings' => []], each entry
     *               ['line' => int, 'message' => string].
     */
    public static function check(string $script, array $knownLabels = []): array
    {
        $errors = [];
        $warnings = [];
        $lines = explode(
            "\n",
            str_replace("\r\n", "\n", $script)
        );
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
                    'message' => sprintf(
                        _('Line %d: goto %s has no matching label in this item. It works only if the boot menu defines %s.'),
                        $number,
                        $target,
                        $target
                    ),
                ];
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }
    /**
     * The labels the boot menu builder defines around an item.
     *
     * BUILDER_LABELS, plus SUBMENU_LABELS on a submenu, plus one per menu item on the same menu
     * screen. The item label is the name with each run of whitespace replaced
     * by an underscore, the same as IpxeBootMenu::_menuOpt() writes it.
     *
     * Only items with the same parent count. A submenu screen holds its own
     * items and not the top menu's, and the top menu holds no submenu's
     * items, so a goto to an item on another screen fails at boot (#2254).
     * The labels the other items' params define on that screen count too:
     * the screen is one script, so a goto may reach them, and defining one
     * again collides.
     *
     * @param int $parentID the submenu the item sits in, 0 for the top menu
     * @param int $exceptID the item being saved: its stored params are about
     *                      to be replaced, so their labels do not count
     *
     * @return string[]
     */
    public static function builderLabels($parentID = 0, $exceptID = 0): array
    {
        return self::labelsOnScreen(
            (array)Route::getList('pxemenuoptions'),
            $parentID,
            $exceptID
        );
    }
    /**
     * builderLabels() without the database, so a test can drive it.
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
        $labels = (int)$parentID > 0
            ? self::reservedLabels()
            : self::BUILDER_LABELS;
        foreach ($items as $option) {
            $option = (object)$option;
            if ((int)($option->parent ?? 0) !== (int)$parentID) {
                continue;
            }
            $labels[] = self::menuLabel($option->name ?? '');
            if ((int)($option->id ?? 0) === (int)$exceptID) {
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
     * builderLabels() both call this, so the label the builder writes and the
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
