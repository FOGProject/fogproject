<?php
/**
 * A bundle: a named list of software entries, snapins and printers that a
 * group or a host grants as one unit (#2707).
 *
 * PHP version 7.4+
 *
 * @category Bundle
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Managers\BundleItemManager;
use FOG\Router\Route;

/**
 * A bundle: a named list of software entries, snapins and printers that a
 * group or a host grants as one unit (#2707).
 *
 * @category Bundle
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Bundle extends FOGController
{
    /**
     * The bundles table.
     *
     * @var string
     */
    protected $databaseTable = 'bundles';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'bID',
        'name' => 'bName',
        'description' => 'bDescription',
        'createdBy' => 'bCreatedBy',
        'createdTime' => 'bCreatedTime'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Refuses a NEW item when a grantor of this bundle is outside the scope.
     *
     * A bundle item reaches every host of every group that grants the
     * bundle, and every host that grants it, so a site-bounded user must not
     * add one when a grantor holds a host outside their sites. The same
     * rule Group::assertNewGrantInScope() applies to a group grant (#2384).
     *
     * The item key is (bundleID, type, itemID), never the row id. A key the
     * bundle already holds reaches nothing new and passes, so a state or
     * sequence change on a held item is allowed.
     *
     * Only Authorization answers who is bounded. A '*' holder, an install
     * with no sites and a service context get a null scope, so no group
     * member is outside it, and objectInScope() passes a '*' holder. Both
     * apply plugin scope boundaries. SiteScope is never asked directly.
     *
     * @param string $type   one of BundleItem::TYPES
     * @param int    $itemID the item id in that table
     *
     * @throws \Exception code 403 when a grantor is outside the scope
     *
     * @return void
     */
    public function assertNewItemInScope($type, $itemID)
    {
        self::assertWholeIds([$itemID]);
        $bundleID = (int)$this->get('id');
        $itemID = (int)$itemID;
        $type = (string)$type;
        // Not a key this method can judge: save() refuses a bad type, and a
        // bundle that does not exist has no grantor.
        if ($bundleID < 1
            || $itemID < 1
            || !in_array($type, BundleItem::TYPES, true)
        ) {
            return;
        }
        $held = Route::getIds(
            'bundleitem',
            [
                'bundleID' => $bundleID,
                'type' => $type,
                'itemID' => $itemID
            ],
            'id',
            'AND',
            'id'
        );
        if (count((array)$held) > 0) {
            return;
        }
        $this->assertItemsChangeable();
    }
    /**
     * Refuses ANY change to the bundle's item list, and a delete of the
     * bundle, when a grantor is outside the user's sites (#2707).
     *
     * A removed item, a changed state (absent uninstalls), a changed order
     * and a deleted bundle all reach every host of every grantor, as an add
     * does. Called before any write by every path: the page posts, the
     * bundleitem and bundle REST routes, removeItems() and destroy(). A '*'
     * holder, a site-less install and a bundle with only in-scope grantors
     * pass. A name or description edit and a grant link never call it.
     *
     * @throws \Exception code 403 when a grantor is outside the scope
     *
     * @return void
     */
    public function assertItemsChangeable()
    {
        if ($this->hasGrantorsOutsideScope()) {
            throw new \Exception(
                _(
                    'A group or host that grants this bundle is outside your '
                    . 'sites. A change to a bundle\'s items reaches every one '
                    . 'that grants it, so you cannot change this bundle\'s '
                    . 'items or delete it. Ask an administrator.'
                ),
                \FOG\Router\HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Refuses an id that is not a whole number, for a bounded caller.
     *
     * The checks here cast to int, and MySQL rounds a value such as 5.6 to 6
     * when it stores it, so the id checked would not be the id stored. The
     * same rule as RouteEntityWrite::_assertReferencesInScope(): an int, or a string of
     * digits. A caller with no bound (scopedObjectIDs() null: a '*' holder,
     * a site-less install) keeps the old behavior. An empty value is "no
     * reference" and passes.
     *
     * @param array $ids the raw ids
     *
     * @throws \Exception code 400 for a value that is not a whole number
     *
     * @return void
     */
    public static function assertWholeIds(array $ids)
    {
        if (null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        foreach ($ids as $id) {
            if (null === $id || '' === $id) {
                continue;
            }
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new \Exception(
                    _('A referenced id must be a whole number.'),
                    \FOG\Router\HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
    }
    /**
     * Whether the current user is bounded and a group or host that grants
     * the bundle is outside their sites.
     *
     * True when any granting group is outside the user's group scope or has
     * a member outside their sites, or any granting host is outside them, or
     * (for a user bounded to sites) any hardware model grants the bundle.
     * assertNewItemInScope() uses it, so a page that warns and the write
     * that refuses cannot disagree. One query per grant table: the group
     * members are read for every granting group at once, then compared with
     * the scope as one set difference, as Group::hasMembersOutsideScope()
     * does for one group.
     *
     * @return bool
     */
    public function hasGrantorsOutsideScope()
    {
        $bundleID = (int)$this->get('id');
        if ($bundleID < 1) {
            return false;
        }
        $scope = Authorization::scopedObjectIDs('host');
        $groupScope = Authorization::scopedObjectIDs('group');
        // A hardware model grant reaches every host of the model, in every
        // site (#3178), so a bounded caller never holds such a bundle.
        if (null !== $scope
            && HardwareModelBundleAssociation::bundleHasGrants($bundleID)
        ) {
            return true;
        }
        if (null !== $scope || null !== $groupScope) {
            $groupIDs = self::positiveIntIds(
                Route::getIds(
                    'groupbundleassociation',
                    ['bundleID' => $bundleID],
                    'groupID',
                    'AND',
                    'id'
                )
            );
            // A granting group outside the user's group scope counts even
            // when it has no members, as the Granted-to tab hides it.
            if (null !== $groupScope
                && count(
                    array_diff(
                        $groupIDs,
                        array_map('intval', (array)$groupScope)
                    )
                ) > 0
            ) {
                return true;
            }
            if (null !== $scope && count($groupIDs) > 0) {
                $members = self::positiveIntIds(
                    Route::getIds(
                        'groupassociation',
                        ['groupID' => $groupIDs],
                        'hostID',
                        'AND',
                        'id'
                    )
                );
                if (count(
                    array_diff(
                        array_unique($members),
                        array_map('intval', (array)$scope)
                    )
                ) > 0
                ) {
                    return true;
                }
            }
        }
        $hostIDs = self::positiveIntIds(
            Route::getIds(
                'bundleassociation',
                ['bundleID' => $bundleID],
                'hostID',
                'AND',
                'id'
            )
        );
        foreach ($hostIDs as $hostID) {
            if (!Authorization::objectInScope('host', $hostID)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Adds items of one type to the bundle.
     *
     * Every key the bundle does not hold is scope-checked before ANY row is
     * written, so a refusal leaves the bundle unchanged. The insert names no
     * sequence or state, so a held item keeps its order and its state; the
     * sweep after it numbers only the new rows.
     *
     * @param string $type    one of BundleItem::TYPES
     * @param array  $itemIDs the item ids
     *
     * @throws \Exception code 403 when a grantor is outside the scope
     *
     * @return object
     */
    public function addItems($type, array $itemIDs)
    {
        $bundleID = (int)$this->get('id');
        // Before positiveIntIds() casts: a bounded caller's 5.6 is refused,
        // not stored as 5 or 6.
        self::assertWholeIds($itemIDs);
        $itemIDs = array_values(array_unique(self::positiveIntIds($itemIDs)));
        if ($bundleID < 1
            || count($itemIDs) < 1
            || !in_array((string)$type, BundleItem::TYPES, true)
        ) {
            return $this;
        }
        $save = function () use ($bundleID, $type, $itemIDs) {
            $insert_values = [];
            foreach ($itemIDs as $itemID) {
                $this->assertNewItemInScope($type, $itemID);
                $insert_values[] = [$bundleID, (string)$type, $itemID];
            }
            // An existing item's order and state survive insertBatch's upsert.
            (new BundleItemManager())->insertBatch(['bundleID', 'type', 'itemID'], $insert_values);
            return $this->_appendItemSequence();
        };
        if (in_array($type, [BundleItem::TYPE_PRINTER, BundleItem::TYPE_CERTIFICATE], true)) {
            return self::$DB->transaction(static function () use ($type, $itemIDs, $save) {
                sort($itemIDs, SORT_NUMERIC);
                foreach ($itemIDs as $itemID) {
                    if (BundleItem::TYPE_PRINTER === $type) {
                        Printer::lockForBundleAssignment($itemID);
                    } else {
                        Certificate::lockForBundleAssignment($itemID);
                    }
                }
                return $save();
            });
        }
        return $save();
    }
    /**
     * Removes items of one type from the bundle.
     *
     * Refused for a bounded caller when a grantor is outside their sites:
     * a removed item reaches every grantor's hosts (absent uninstalls).
     *
     * @param string $type    one of BundleItem::TYPES
     * @param array  $itemIDs the item ids
     *
     * @throws \Exception code 403 when a grantor is outside the scope
     *
     * @return object
     */
    public function removeItems($type, array $itemIDs)
    {
        // The model path judges its own item change: deletemass() judges
        // only a bundle delete, and the REST row delete judges in
        // Route::delete().
        $this->assertItemsChangeable();
        Route::deletemass(
            'bundleitem',
            [
                'bundleID' => $this->get('id'),
                'type' => (string)$type,
                'itemID' => $itemIDs
            ]
        );
        return $this;
    }
    /**
     * Numbers the bundle's items that have no sequence yet.
     *
     * Mirrors Group::appendSoftwareSequence(): a row inserted without a
     * sequence sits at 0, ahead of every deliberately ordered item.
     *
     * @return object
     */
    private function _appendItemSequence()
    {
        $bundleID = (int)$this->get('id');
        $items = Route::getList(
            'bundleitem',
            ['bundleID' => $bundleID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($items as $item) {
            $sequence = (int)$item->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $item;
            }
        }
        foreach ($unsequenced as $item) {
            (new BundleItemManager())
                ->update(
                    [
                        'bundleID' => $bundleID,
                        'type' => $item->type,
                        'itemID' => $item->itemID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
        return $this;
    }
    /**
     * Removes the bundle and everything that hangs off it.
     *
     * @param string $key the key to match on
     *
     * @return object
     */
    public function destroy($key = 'id')
    {
        // Repeats deletemass()'s check on purpose: destroy() with a key
        // other than 'id' skips deletemass, and is still refused.
        $this->assertItemsChangeable();
        // FOGController::destroy() deletes through Route::deletemass(), whose
        // bundle case removes the items and every kind of grant (#3158).
        return parent::destroy($key);
    }
}
