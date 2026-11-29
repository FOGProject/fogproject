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
                || 1 !== preg_match('/^[1-9][0-9]{0,9}\z/', (string)$value)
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
}
