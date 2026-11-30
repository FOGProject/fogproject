<?php
/**
 * The display order of the iPXE boot menu items.
 *
 * PHP version 7.4+
 *
 * @category PxeMenuOrder
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * The display order of the iPXE boot menu items (#2200).
 *
 * Every rule about the order lives here, so the boot menu and the order page
 * cannot disagree: the sort, the check of one Display Order value, and the
 * check of the list the order page posts. The class holds no state and reads
 * no database, so a test loads it by itself.
 *
 * The sort: order ascending, a blank (NULL) order after every number, then id
 * ascending. Two items with the same number keep their id order on purpose.
 *
 * @category PxeMenuOrder
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class PxeMenuOrder
{
    /**
     * The largest order a column of type INT holds.
     *
     * @var int
     */
    const MAX = 2147483647;
    /**
     * A menu item id as posted: a whole number from 1 up, digits only.
     *
     * @var string
     */
    private const ID_PATTERN = '/^[1-9][0-9]{0,9}\z/';
    /**
     * Sorts menu items into display order.
     *
     * Reads `order` and `id` off each row. A row with no `order` property is
     * a row with no order, so a fixture or a plugin row sorts by id.
     *
     * @param array $rows the menu item objects
     *
     * @return array the same rows, re-indexed, in display order
     */
    public static function sort(array $rows): array
    {
        $rows = array_values($rows);
        usort(
            $rows,
            function ($a, $b) {
                $oa = self::orderOf($a);
                $ob = self::orderOf($b);
                if ($oa !== $ob) {
                    if (null === $oa) {
                        return 1;
                    }
                    if (null === $ob) {
                        return -1;
                    }
                    return $oa <=> $ob;
                }
                // id breaks every tie, so the result never depends on
                // whether usort() is stable (PHP 7.4 is not).
                return (int)($a->id ?? 0) <=> (int)($b->id ?? 0);
            }
        );
        return $rows;
    }
    /**
     * The order a row holds: an int, or null for none.
     *
     * @param object $row a menu item
     *
     * @return int|null
     */
    public static function orderOf($row): ?int
    {
        $order = $row->order ?? null;
        if (null === $order || '' === $order) {
            return null;
        }
        return (int)$order;
    }
    /**
     * Checks the Display Order field of the add and edit forms.
     *
     * Blank means no order and gives null. Anything else must be a whole
     * number from 0 up, written with digits only.
     *
     * @param mixed $raw the posted value
     *
     * @return int|null
     *
     * @throws \InvalidArgumentException when the value is not a whole number
     *                                   from 0 up
     */
    public static function parseOrder($raw): ?int
    {
        if (null === $raw || false === $raw) {
            return null;
        }
        if (!is_string($raw) && !is_int($raw)) {
            throw new \InvalidArgumentException(self::_orderMessage());
        }
        $raw = trim((string)$raw);
        if ('' === $raw) {
            return null;
        }
        // Digits only: no sign, no decimal point, no exponent. A value
        // longer than ten digits cannot fit INT, and the compare below
        // refuses the rest of what does not fit.
        if (1 !== preg_match('/^[0-9]{1,10}\z/', $raw)
            || (int)$raw > self::MAX
        ) {
            throw new \InvalidArgumentException(self::_orderMessage());
        }
        return (int)$raw;
    }
    /**
     * The text of the Display Order error.
     *
     * @return string
     */
    private static function _orderMessage(): string
    {
        return sprintf(
            _('Display Order must be a whole number from 0 to %d, or blank.'),
            self::MAX
        );
    }
    /**
     * Checks the id list the order page posts, and completes it.
     *
     * Every id must be a whole number that names an existing menu item, and
     * no id may repeat. An existing item the list leaves out (an item created
     * after the page loaded) goes after the posted ones, in the order the
     * caller passed it, so no item is left holding an old number.
     *
     * @param mixed $posted   the posted ids, in visual order
     * @param array $existing the ids of every menu item, in display order
     *
     * @return int[] every existing id, in the order to save, first to last
     *
     * @throws \InvalidArgumentException when the list is empty or is not a
     *                                   list of whole numbers, repeats an id,
     *                                   or names an id that does not exist
     */
    public static function parseIds($posted, array $existing): array
    {
        if (!is_array($posted) || !count($posted)) {
            throw new \InvalidArgumentException(
                _('No menu items were sent.')
            );
        }
        $known = [];
        foreach ($existing as $id) {
            $known[(int)$id] = true;
        }
        $ids = [];
        foreach ($posted as $value) {
            if ((!is_string($value) && !is_int($value))
                || 1 !== preg_match(self::ID_PATTERN, (string)$value)
            ) {
                throw new \InvalidArgumentException(
                    _('Every menu item id must be a whole number.')
                );
            }
            $id = (int)$value;
            if (!isset($known[$id])) {
                throw new \InvalidArgumentException(
                    _('A menu item in the list does not exist.')
                );
            }
            if (isset($ids[$id])) {
                throw new \InvalidArgumentException(
                    _('A menu item appears more than once in the list.')
                );
            }
            $ids[$id] = $id;
        }
        foreach ($existing as $id) {
            $ids[(int)$id] = (int)$id;
        }
        return array_values($ids);
    }
    /**
     * Checks the parents the order page posts, and completes them (#2254).
     *
     * The page posts one parent per item, keyed by item id. A blank or 0
     * means the top level. An item the page does not mention keeps the
     * parent it has now. This checks the shape only: that the parent is a
     * submenu, and the depth, are the model's rules (PXEMenuOptions::save())
     * and run when the item is written.
     *
     * @param mixed $posted  the posted parents, item id => parent id
     * @param array $current every menu item's parent now, item id => parent
     *                       id, 0 for the top level
     *
     * @return int[] every item id => its parent id, 0 for the top level
     *
     * @throws \InvalidArgumentException when a key is not an existing item,
     *                                   or a value is not blank, 0, or the
     *                                   id of an existing item
     */
    public static function parseParents($posted, array $current): array
    {
        $parents = [];
        foreach ($current as $id => $parent) {
            $parents[(int)$id] = (int)$parent;
        }
        if (null === $posted || false === $posted) {
            return $parents;
        }
        if (!is_array($posted)) {
            throw new \InvalidArgumentException(
                _('The parent menu is not valid.')
            );
        }
        foreach ($posted as $key => $value) {
            if (1 !== preg_match(self::ID_PATTERN, (string)$key)
                || !isset($parents[(int)$key])
            ) {
                throw new \InvalidArgumentException(
                    _('A menu item in the list does not exist.')
                );
            }
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException(
                    _('The parent menu is not valid.')
                );
            }
            $value = trim((string)$value);
            if ('' === $value || '0' === $value) {
                $parents[(int)$key] = 0;
                continue;
            }
            if (1 !== preg_match(self::ID_PATTERN, $value)
                || !isset($parents[(int)$value])
            ) {
                throw new \InvalidArgumentException(
                    _('The parent menu must be an existing submenu.')
                );
            }
            $parents[(int)$key] = (int)$value;
        }
        return $parents;
    }
    /**
     * Whether a loop in the new parents has a row whose parent changes.
     *
     * Follows the loop from one of its rows. With no current parents, every
     * row counts as changed.
     *
     * @param int        $start   a row on the loop
     * @param int[]      $parents every item id => its new parent id
     * @param int[]|null $current every item id => its parent id now
     *
     * @return bool
     */
    private static function _loopIsChanged(
        int $start,
        array $parents,
        ?array $current
    ): bool {
        if (null === $current) {
            return true;
        }
        $at = $start;
        do {
            if ((int)($current[$at] ?? 0) !== (int)($parents[$at] ?? 0)) {
                return true;
            }
            $at = (int)($parents[$at] ?? 0);
        } while ($at !== $start && $at > 0);
        return false;
    }
    /**
     * The writes that save the posted tree, in the order to run them.
     *
     * Every item takes its place in `$ids` as its order, 1 to N, so the
     * items of one level keep the order they were shown in. The writes are
     * sorted by depth in the new tree, parents first: the model checks a
     * parent against the database, so a parent has to hold its new place
     * before an item moves under it. A move that needs the other order,
     * such as a submenu swapped with its own child, then passes.
     *
     * A loop is refused only when a row on it changes parent. A loop that
     * already sits in the stored data is not this save's doing and does not
     * block it (its rows stay as they are).
     *
     * @param int[]      $ids     every item id, in the order shown
     * @param int[]      $parents every item id => its parent id, 0 for the top
     * @param int[]|null $current every item id => its parent id now. Null
     *                            counts every row as changed.
     *
     * @return array[] each ['id' => int, 'order' => int, 'parent' => int]
     *
     * @throws \InvalidArgumentException when a change makes a loop
     */
    public static function plan(
        array $ids,
        array $parents,
        ?array $current = null
    ): array {
        $writes = [];
        foreach (array_values($ids) as $i => $id) {
            $depth = 0;
            $at = (int)$id;
            $seen = [];
            while (($parents[$at] ?? 0) > 0) {
                if (isset($seen[$at])) {
                    // A loop that already sits in the data is not this
                    // save's doing, and it must not block an order save.
                    if (self::_loopIsChanged($at, $parents, $current)) {
                        throw new \InvalidArgumentException(
                            _('A menu cannot be placed inside itself.')
                        );
                    }
                    break;
                }
                $seen[$at] = true;
                $at = (int)$parents[$at];
                $depth++;
            }
            $writes[] = [
                'id' => (int)$id,
                'order' => $i + 1,
                'parent' => (int)($parents[(int)$id] ?? 0),
                'depth' => $depth
            ];
        }
        // The shown position breaks a tie, so the sort needs no stability.
        usort(
            $writes,
            function ($a, $b) {
                return [$a['depth'], $a['order']] <=> [$b['depth'], $b['order']];
            }
        );
        return array_map(
            function ($w) {
                unset($w['depth']);
                return $w;
            },
            $writes
        );
    }
}
