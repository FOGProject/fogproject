<?php
/**
 * Main class for group objects.
 *
 * PHP version 7.4+
 *
 * @category Group
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Exception\DeployRefused;
use FOG\Managers\ImageArchiveManager;
use FOG\Agent\WakeRelay;
use FOG\Assign\Resolver;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Boot\SecureBootState;
use FOG\Boot\UbootTftpSync;
use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Exception\MulticastSplitRequired;
use FOG\Exception\ServerFault;
use FOG\Managers\GroupBundleAssociationManager;
use FOG\Managers\GroupModuleAssociationManager;
use FOG\Managers\GroupPrinterAssociationManager;
use FOG\Managers\GroupSnapinAssociationManager;
use FOG\Managers\GroupSoftwareAssociationManager;
use FOG\Managers\HostAutoLogoutManager;
use FOG\Managers\HostManager;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;
use FOG\Router\Route;
use FOG\TaskHandling\TaskConflicts;
use FOG\TaskHandling\TaskOrder;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareApproval;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;

/**
 * Main class for group objects.
 *
 * @category Group
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Group extends FOGController
{
    /**
     * The database table.
     *
     * @var string
     */
    protected $databaseTable = 'groups';
    /**
     * Common to db field associations.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'groupID',
        'name' => 'groupName',
        'description' => 'groupDesc',
        // ADR 0038. FOG\Assign\Resolver orders the groups a host belongs to
        // by this column before falling back to name, so it decides which
        // group wins when two grant conflicting defaults. It shipped with the
        // resolver but with nothing able to write it, which left every group
        // on the default of 0 and made the fallback the only behavior.
        'order' => 'groupOrder',
        // How many hosts the admin expects in the group (#2253). The
        // Overview tab compares the member count against it. 0 is not set.
        'expectedHosts' => 'groupExpectedHosts',
        'createdBy' => 'groupCreateBy',
        'createdTime' => 'groupDateTime',
        'building' => 'groupBuilding',
        'kernel' => 'groupKernel',
        'kernelArgs' => 'groupKernelArgs',
        'kernelDevice' => 'groupPrimaryDisk',
        'init' => 'groupInit',
        // 1: a multicast deploy of the group puts its slow hosts in their own
        // session without asking (#2466). Last, so the CSV import and export
        // order and the column indexes of the fields above do not move.
        'autoSpeedSplit' => 'groupAutoSpeedSplit'
    ];
    /**
     * Required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts'
    ];
    protected $sqlQueryStr = "SELECT `%s`,COUNT(`gmHostID`) AS `gmMembers`
        FROM `%s`
        LEFT OUTER JOIN `groupMembers`
        ON `groups`.`groupID` = `groupMembers`.`gmGroupID`
        %s
        GROUP BY (`groups`.`groupID`)
        %s
        %s";
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        %s";
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`";
    /**
     * Destroy the group object and all associations.
     *
     * @param string $field the field to scan for
     *
     * @return bool
     */
    public function destroy($field = 'id')
    {
        // Checks the raw id. deletemass() checks the ids getIds() returns,
        // which the request's group scope can narrow, so this is the check
        // that holds for the page delete whatever that scope drops.
        self::assertDeleteInScope([$this->get('id')]);
        // FOGController::destroy() deletes through Route::deletemass(), which
        // removes the group, its cascade and fires DELETEMASS_API (#3158).
        return parent::destroy($field);
    }
    /**
     * Refuses a group delete when a group holds a member outside the scope.
     *
     * Deleting a group removes the grants it carried from every member, so a
     * bounded caller must not delete a group that reaches a host outside
     * their sites (#2713). Such a delete undoes the refusals of #2384 and
     * the bundle lock. One query reads the members of all the ids; the scope is
     * compared in PHP, as hasMembersOutsideScope() does.
     *
     * @param array $ids the group ids about to be deleted
     *
     * @throws \Exception code 403 when a group has a member outside the scope
     *
     * @return void
     */
    public static function assertDeleteInScope($ids)
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return;
        }
        $scope = Authorization::scopedObjectIDs('host');
        if (null === $scope) {
            return;
        }
        $rows = self::$DB->query(
            'SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` IN ('
            . implode(',', $ids) . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        $members = [];
        foreach ((array)$rows as $row) {
            $members[] = (int)$row['gmHostID'];
        }
        $members = array_filter(array_unique($members));
        if (count(array_diff($members, array_map('intval', (array)$scope))) < 1) {
            return;
        }
        $why = _(
            'This group has hosts outside your sites. Deleting it removes '
            . 'its grants from every member, so you cannot delete this '
            . 'group. Ask an administrator.'
        );
        // The router does not mark a 403, so the request's row would read
        // allowed. A denial inside the delete transaction is saved again
        // after the rollback (#3158).
        Audit::markOutcome(Audit::DENIED, $why);
        throw new \Exception($why, \FOG\Router\HTTPResponseCodes::HTTP_FORBIDDEN);
    }
    /**
     * Saves the group elements.
     *
     * @return bool|object false when the row itself could not be written
     */
    public function save()
    {
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        return $this
            ->assocSetter('Group', 'host')
            ->load();
    }
    /**
     * The member hosts a group action may act on: the members the acting
     * user can reach (#2384).
     *
     * Membership is unchanged. get('hosts') is NOT scoped, because save()
     * syncs it to groupMembers and a scoped list would delete the hidden
     * memberships. Every action that tasks, writes to, or deletes member
     * hosts reads this list instead.
     *
     * Authorization::scopedObjectIDs('host') returns null when no boundary
     * applies (a '*' holder, no sites, a catch-all site, or the scheduler
     * and other service contexts, which have no user): every member is
     * returned. An array narrows the members to the ids in it, and an empty
     * array means the user reaches no member, so the result is [] and the
     * action must do nothing. Callers must test for an empty result: as one
     * value of a filter it matches no row, but deletemass() answers it with
     * a 404 for hosts, insertBatch() throws, and passed as the whole filter,
     * as to buildSelectBox(), it means every row.
     *
     * @return int[]
     */
    public function targetHostIDs()
    {
        $members = $this->_uniqueMemberIDs();
        $scope = Authorization::scopedObjectIDs('host');
        if (null === $scope) {
            return $members;
        }
        return array_values(
            array_intersect($members, array_map('intval', (array)$scope))
        );
    }
    /**
     * Whether the group holds a member the acting user cannot reach (#2384).
     *
     * A scheduled group task and a group grant (power schedule, printer,
     * snapin, software, module) run or apply later, with no user, on every
     * member. A site-bounded user must not create one on a group that holds
     * a member outside their sites, so the write is refused.
     *
     * Only a real boundary refuses: when
     * Authorization::scopedObjectIDs('host') is null (a '*' holder, no
     * sites, a catch-all site, the scheduler and other service contexts) no
     * member is outside the scope. A group with no members has none outside.
     *
     * @return bool
     */
    public function hasMembersOutsideScope()
    {
        $scope = Authorization::scopedObjectIDs('host');
        if (null === $scope) {
            return false;
        }
        // A set difference, not a count compare: a member listed twice
        // would let a count compare hide one that is outside.
        return count(
            array_diff(
                $this->_uniqueMemberIDs(),
                array_map('intval', (array)$scope)
            )
        ) > 0;
    }
    /**
     * Every member host id, unscoped.
     *
     * Route::rowHostIDs() judges a group scheduled task by each of these
     * hosts, so one member outside the caller's sites refuses the write.
     *
     * @return int[]
     */
    public function memberHostIDs()
    {
        return $this->_uniqueMemberIDs();
    }
    /**
     * The group's member host ids, as unique positive ints.
     *
     * addHost() appends without a dedupe, so get('hosts') can list a member
     * twice. targetHostIDs(), hasMembersOutsideScope() and memberHostIDs()
     * read this one list, so a member is never tasked twice and a repeat can
     * never hide a member outside the scope (#2384).
     *
     * @return int[]
     */
    private function _uniqueMemberIDs()
    {
        return array_values(
            array_unique(
                array_filter(
                    array_map('intval', (array)$this->get('hosts'))
                )
            )
        );
    }
    /**
     * Refuses the write when the group holds a member outside the scope.
     *
     * The code is 403, which RouteProblem::caught() sends as the HTTP status.
     * The pages show the message in their normal error JSON.
     *
     * @param string $message why the write is refused
     *
     * @throws \Exception code 403 when hasMembersOutsideScope()
     *
     * @return void
     */
    public function assertNoMembersOutsideScope($message)
    {
        if ($this->hasMembersOutsideScope()) {
            throw new \Exception(
                $message,
                \FOG\Router\HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Refuses a group grant when the group holds a member outside the scope.
     *
     * The one message for a printer, snapin, software, module or bundle
     * grant, so
     * the REST arms that act on the group before the grant call (see
     * RouteEntityWrite::_assertGroupGrantInScope()) say the same thing.
     *
     * @throws \Exception code 403 when hasMembersOutsideScope()
     *
     * @return void
     */
    public function assertGrantInScope()
    {
        $this->assertNoMembersOutsideScope($this->_grantRefusalMessage());
    }
    /**
     * Refuses a write that names this group when it is outside the user's
     * group scope (#2727).
     *
     * A hidden group is a 404, as it must not be confirmed. Group scope comes
     * from siteGroupMembers, not from the hosts, so a group can be hidden
     * while all its hosts are in the user's sites. A '*' holder and an
     * unscoped install pass.
     *
     * @throws \Exception code 404 when the group is out of scope
     *
     * @return void
     */
    public function assertVisibleInScope()
    {
        if (!Authorization::objectInScope('group', (int)$this->get('id'))) {
            throw new \Exception(
                _('A referenced object does not exist.'),
                \FOG\Router\HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
    }
    /**
     * Refuses unlinking a bundle from this group when the group is outside
     * the user's group scope or holds a member outside their sites (#2707).
     *
     * An unlink of an out-of-scope grantor would defeat the bundle lock:
     * unlink the other site, then edit the items. A group outside the
     * user's group scope is a 404, as a hidden group must not be confirmed.
     * A group in scope with a member outside their sites is a 403 with its
     * own text. A '*' holder and an unscoped install pass.
     *
     * @throws \Exception code 404 when the group is out of scope, or 403
     *                    when it holds a member outside the user's sites
     *
     * @return void
     */
    public function assertUnlinkInScope()
    {
        $this->assertVisibleInScope();
        $this->assertNoMembersOutsideScope(
            _(
                'This group has hosts outside your sites. Removing a bundle '
                . 'from it reaches every member, so you cannot remove one '
                . 'from this group. Ask an administrator.'
            )
        );
    }
    /**
     * The one refusal text for a group grant.
     *
     * @return string
     */
    private function _grantRefusalMessage()
    {
        return _(
            'This group has hosts outside your sites. A printer, snapin, '
            . 'software, module or bundle added to a group reaches every '
            . 'member, so you cannot add one to this group. Ask an '
            . 'administrator.'
        );
    }
    /**
     * Refuses a scheduled group task when the group holds a member outside
     * the scope.
     *
     * The one message for the page (deployPost) and the REST routes, so
     * both say the same thing.
     *
     * @throws \Exception code 403 when hasMembersOutsideScope()
     *
     * @return void
     */
    public function assertScheduleInScope()
    {
        $this->assertNoMembersOutsideScope($this->scheduleRefusalMessage());
    }
    /**
     * The refusal text for a scheduled task on a group with a member outside
     * the user's sites (#2384).
     *
     * @return string
     */
    public function scheduleRefusalMessage()
    {
        return _(
            'This group has hosts outside your sites. A scheduled task '
            . 'runs on every member, so you cannot schedule one for this '
            . 'group. Run the task now, or ask an administrator.'
        );
    }
    /**
     * Refuses a grant only when it adds reach: an id the group does not hold.
     *
     * Re-sending a grant the group already holds (the printer tab's "set
     * default" does) reaches nothing new, so it passes. The ids are the
     * ones the add method would insert; the insert upserts on the group and
     * item, so an id already granted is a no-op write.
     *
     * @param string $class the association class, e.g. 'groupprinterassociation'
     * @param string $field the item column, e.g. 'printerID'
     * @param array  $ids   the ids being granted
     *
     * @throws \Exception code 403 when an id is new and a member is outside
     *
     * @return void
     */
    public function assertNewGrantInScope($class, $field, $ids)
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return;
        }
        // Nothing to compare when the group reaches no outside member.
        if (!$this->hasMembersOutsideScope()) {
            return;
        }
        $held = array_map(
            'intval',
            (array)Route::getIds(
                $class,
                ['groupID' => (int)$this->get('id')],
                $field,
                'AND',
                'id'
            )
        );
        if (count(array_diff($ids, $held)) > 0) {
            $this->assertGrantInScope();
        }
    }
    /**
     * Returns the host count.
     *
     * @return int
     */
    public function getHostCount()
    {
        return Route::getCount(
            'host',
            ['id' => $this->get('hosts')]
        );
    }
    /**
     * Grants printers to this group.
     *
     * ADR 0038: the row lands on the GROUP (groupPrinterAssoc), not on each
     * member host. A host added to the group afterward gains the printer,
     * and a host removed loses it, because Assign\Resolver unions the grant
     * with the host's own printerAssoc rows at read time. Before this the
     * method wrote one printerAssoc row per host that existed at the moment
     * the button was pressed, and nothing recorded that it had happened.
     *
     * @param array $addArray the printers to grant
     *
     * @return object
     */
    public function addPrinter($addArray)
    {
        // Drop any stale/blank ids (e.g. a 0 from an empty submission) so a
        // grant can't seed a phantom gpaPrinterID=0 row. insertBatch builds
        // its statement directly and nothing else is filtering it.
        $addArray = self::positiveIntIds($addArray);
        $groupID = (int)$this->get('id');
        if ($groupID < 1 || count($addArray) < 1) {
            return $this;
        }
        // Before the write: a grant reaches every member (#2384).
        $this->assertNewGrantInScope(
            'groupprinterassociation',
            'printerID',
            $addArray
        );
        $insert_values = [];
        foreach ($addArray as $printerID) {
            $insert_values[] = [$groupID, $printerID];
        }
        // isDefault is deliberately NOT in the field list. insertBatch
        // upserts on the (gpaGroupID, gpaPrinterID) unique key and sets every
        // column it is given, so naming it would reset a default the admin
        // had already chosen every time the printer was re-sent.
        (new GroupPrinterAssociationManager())
            ->insertBatch(
                ['groupID', 'printerID'],
                $insert_values
            );

        return $this;
    }
    /**
     * Revokes printers from this group.
     *
     * @param array $removeArray The array of items to remove.
     *
     * @return object
     */
    public function removePrinter($removeArray)
    {
        Route::deletemass(
            'groupprinterassociation',
            [
                'printerID' => $removeArray,
                'groupID' => $this->get('id')
            ]
        );
        return $this;
    }
    /**
     * Sets which of the group's granted printers is the default.
     *
     * One row at a time rather than a member sweep: the group owns exactly
     * one row per printer now, so "the default" is a column on the grant.
     * A host that has set its own default still wins -- the group's answer
     * is only consulted when the host has none (Assign\Resolver).
     *
     * @param int $printerid the printer id to make default, or 0 for none
     *
     * @return object
     */
    public function updateDefault($printerid)
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $printerid = (int)$printerid;
        // Clear first, unconditionally: passing 0 is how the page says "no
        // default", and that has to be expressible.
        (new GroupPrinterAssociationManager())
            ->update(
                ['groupID' => $groupID],
                '',
                ['isDefault' => 0]
            );
        if ($printerid > 0) {
            (new GroupPrinterAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'printerID' => $printerid
                    ],
                    '',
                    ['isDefault' => 1]
                );
        }
        return $this;
    }
    /**
     * Grants snapins to this group.
     *
     * ADR 0038: one row on the group, not one row per member host. See
     * addPrinter() for the shape of the change.
     *
     * @param array $addArray the items to grant
     *
     * @return object
     */
    public function addSnapin($addArray)
    {
        // Drop any stale/blank ids (e.g. a 0 from an empty submission) so a
        // grant can't seed a phantom gsaSnapinID=0 row.
        $addArray = self::positiveIntIds($addArray);
        $groupID = (int)$this->get('id');
        if ($groupID < 1 || count($addArray) < 1) {
            return $this;
        }
        // Before the write: a grant reaches every member (#2384).
        $this->assertNewGrantInScope(
            'groupsnapinassociation',
            'snapinID',
            $addArray
        );
        $insert_values = [];
        foreach ($addArray as $snapinID) {
            $insert_values[] = [$groupID, $snapinID];
        }
        // sequence is deliberately NOT in the field list, for the same
        // reason isDefault is not in addPrinter's: insertBatch upserts on the
        // unique key and would overwrite the run order the admin set on the
        // Snapin Run Order card. New rows therefore land at the column
        // default of 0, and the sweep below numbers them.
        (new GroupSnapinAssociationManager())
            ->insertBatch(
                ['groupID', 'snapinID'],
                $insert_values
            );
        $this->appendSnapinSequence();

        return $this;
    }
    /**
     * Revokes snapins from this group.
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeSnapin($removeArray)
    {
        Route::deletemass(
            'groupsnapinassociation',
            [
                'snapinID' => $removeArray,
                'groupID' => $this->get('id')
            ]
        );
        return $this;
    }
    /**
     * Grants software to this group.
     *
     * ADR 0038: one row on the group, not one row per member host. See
     * addPrinter() for the shape of the change.
     *
     * @param array $addArray the items to grant
     *
     * @return object
     */
    public function addSoftware($addArray)
    {
        // Drop any stale/blank ids (e.g. a 0 from an empty submission) so a
        // grant can't seed a phantom gswaSoftwareID=0 row.
        $addArray = self::positiveIntIds($addArray);
        $groupID = (int)$this->get('id');
        if ($groupID < 1 || count($addArray) < 1) {
            return $this;
        }
        // Before the write: a grant reaches every member (#2384).
        $this->assertNewGrantInScope(
            'groupsoftwareassociation',
            'softwareID',
            $addArray
        );
        $insert_values = [];
        foreach ($addArray as $softwareID) {
            $insert_values[] = [$groupID, $softwareID];
        }
        // sequence is deliberately NOT in the field list, for the same
        // reason isDefault is not in addPrinter's: insertBatch upserts on the
        // unique key and would overwrite the run order the admin set on the
        // Software grid. New rows therefore land at the column
        // default of 0, and the sweep below numbers them.
        (new GroupSoftwareAssociationManager())
            ->insertBatch(
                ['groupID', 'softwareID'],
                $insert_values
            );
        $this->appendSoftwareSequence();

        return $this;
    }
    /**
     * Revokes software from this group.
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeSoftware($removeArray)
    {
        Route::deletemass(
            'groupsoftwareassociation',
            [
                'softwareID' => $removeArray,
                'groupID' => $this->get('id')
            ]
        );
        return $this;
    }
    /**
     * Grants bundles to this group (#2707).
     *
     * One row on the group, as addSoftware() writes one. A bundle reaches
     * every member, so a bundle the group does not hold yet is refused when
     * the group has a member outside the user's sites.
     *
     * @param array $addArray the bundle ids to grant
     *
     * @throws \Exception code 403 when a member is outside the scope
     *
     * @return object
     */
    public function addBundles($addArray)
    {
        $addArray = self::positiveIntIds($addArray);
        $groupID = (int)$this->get('id');
        if ($groupID < 1 || count($addArray) < 1) {
            return $this;
        }
        // Before the write: a grant reaches every member (#2384).
        $this->assertNewGrantInScope(
            'groupbundleassociation',
            'bundleID',
            $addArray
        );
        $insert_values = [];
        foreach ($addArray as $bundleID) {
            $insert_values[] = [$groupID, $bundleID];
        }
        // sequence is not in the field list: insertBatch upserts on the
        // unique key and would overwrite the order of a held grant.
        (new GroupBundleAssociationManager())
            ->insertBatch(
                ['groupID', 'bundleID'],
                $insert_values
            );
        $this->appendBundleSequence();

        return $this;
    }
    /**
     * Revokes bundles from this group.
     *
     * @param array $removeArray the bundle ids to remove
     *
     * @return object
     */
    public function removeBundles($removeArray)
    {
        // Unlinking an out-of-scope grantor defeats the bundle lock (#2707).
        // The model path judges its own unlink: deletemass() judges only a
        // bundle delete, and the REST row delete judges in Route::delete().
        $this->assertUnlinkInScope();
        Route::deletemass(
            'groupbundleassociation',
            [
                'bundleID' => $removeArray,
                'groupID' => $this->get('id')
            ]
        );
        return $this;
    }
    /**
     * Numbers any of this group's bundle grants that have no sequence yet.
     *
     * Mirrors appendSoftwareSequence() over groupBundleAssoc.
     *
     * @return object
     */
    public function appendBundleSequence()
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $associations = Route::getList(
            'groupbundleassociation',
            ['groupID' => $groupID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->bundleID;
            }
        }
        foreach ($unsequenced as $bundleID) {
            (new GroupBundleAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'bundleID' => $bundleID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
        return $this;
    }
    /**
     * Sets the run order of the bundles this group grants.
     *
     * Mirrors setSnapinOrder() below over groupBundleAssoc/gbaSequence.
     *
     * @param array $bundleIDs the ordered bundle ids (first runs first)
     *
     * @return object
     */
    public function setBundleOrder($bundleIDs)
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $sequence = 0;
        foreach ((array)$bundleIDs as $bundleID) {
            $bundleID = (int)$bundleID;
            if ($bundleID < 1) {
                continue;
            }
            ++$sequence;
            (new GroupBundleAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'bundleID' => $bundleID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Numbers any of this group's snapin grants that have no sequence yet.
     *
     * The host-side twin is Host::appendSnapinSequence() and this is the same
     * mechanism for the same reason: a row inserted without a sequence sits
     * at the column default of 0, which sorts it ahead of every deliberately
     * ordered snapin. Numbering after the insert rather than during it is
     * what lets addSnapin() leave an existing row's order alone.
     *
     * @return object
     */
    public function appendSnapinSequence()
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $associations = Route::getList(
            'groupsnapinassociation',
            ['groupID' => $groupID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->snapinID;
            }
        }
        foreach ($unsequenced as $snapinID) {
            (new GroupSnapinAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'snapinID' => $snapinID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
        return $this;
    }
    /**
     * Sets the run order of the snapins this group grants.
     *
     * The submitted ids are the group's own grants, so this writes
     * gsaSequence and touches no host. Before ADR 0038 it had to reconstruct
     * an order per member host -- "shared snapins first, host-specific ones
     * after" -- because the group owned nothing to order.
     *
     * @param array $snapinIDs the ordered snapin ids (first runs first)
     *
     * @return object
     */
    public function setSnapinOrder($snapinIDs)
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $sequence = 0;
        foreach ((array)$snapinIDs as $snapinID) {
            $snapinID = (int)$snapinID;
            if ($snapinID < 1) {
                continue;
            }
            ++$sequence;
            (new GroupSnapinAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'snapinID' => $snapinID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Numbers any of this group's software grants that have no sequence yet.
     *
     * Mirrors appendSnapinSequence() above over groupSoftwareAssoc.
     *
     * @return object
     */
    public function appendSoftwareSequence()
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $associations = Route::getList(
            'groupsoftwareassociation',
            ['groupID' => $groupID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->softwareID;
            }
        }
        foreach ($unsequenced as $softwareID) {
            (new GroupSoftwareAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
        return $this;
    }
    /**
     * Sets the run order of the software this group grants.
     *
     * Mirrors setSnapinOrder() above.
     *
     * @param array $softwareIDs the ordered software ids (first runs first)
     *
     * @return object
     */
    public function setSoftwareOrder($softwareIDs)
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        $sequence = 0;
        foreach ((array)$softwareIDs as $softwareID) {
            $softwareID = (int)$softwareID;
            if ($softwareID < 1) {
                continue;
            }
            ++$sequence;
            (new GroupSoftwareAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Sets the Present/Absent override on the software this group grants.
     *
     * '' clears the override (gswaState NULL: use the entry's own state);
     * 'present' or 'absent' sets it. Anything else is ignored. Only a grant
     * that already exists is touched.
     *
     * @param array $states softwareID => '' | 'present' | 'absent'
     *
     * @return object
     */
    public function setSoftwareStates($states)
    {
        $groupID = (int)$this->get('id');
        if ($groupID < 1) {
            return $this;
        }
        foreach ((array)$states as $softwareID => $given) {
            $softwareID = (int)$softwareID;
            if ($softwareID < 1 || !is_string($given)) {
                continue;
            }
            $state = '' === $given ? null : Software::linkState($given);
            if (null === $state && '' !== $given) {
                continue;
            }
            (new GroupSoftwareAssociationManager())
                ->update(
                    [
                        'groupID' => $groupID,
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['state' => $state]
                );
        }
        return $this;
    }
    /**
     * Grants modules to this group.
     *
     * ADR 0038: presence is the whole statement. There is no state column on
     * groupModuleAssoc because a group cannot turn a module OFF -- only a
     * host can, with a moduleStatusByHost row at msState=0, and that beats
     * every grant. The old version wrote msState=1 onto every member host,
     * which is exactly the copy that made a host's own OFF unrepresentable.
     *
     * @param array $addArray the items to grant
     *
     * @return object
     */
    public function addModule($addArray)
    {
        $addArray = self::positiveIntIds($addArray);
        $groupID = (int)$this->get('id');
        if ($groupID < 1 || count($addArray) < 1) {
            return $this;
        }
        // Before the write: a grant reaches every member (#2384).
        $this->assertNewGrantInScope(
            'groupmoduleassociation',
            'moduleID',
            $addArray
        );
        $insert_values = [];
        foreach ($addArray as $moduleID) {
            $insert_values[] = [$groupID, $moduleID];
        }
        (new GroupModuleAssociationManager())
            ->insertBatch(
                ['groupID', 'moduleID'],
                $insert_values
            );

        return $this;
    }
    /**
     * Revokes modules from this group.
     *
     * A host that had the module only through this grant loses it. A host
     * that stated the module on for itself keeps it, because its own row is
     * a separate fact.
     *
     * @param array $removeArray The items to remove
     *
     * @return object
     */
    public function removeModule($removeArray)
    {
        Route::deletemass(
            'groupmoduleassociation',
            [
                'moduleID' => $removeArray,
                'groupID' => $this->get('id')
            ]
        );

        return $this;
    }
    /**
     * Set's the auto logout time for all hosts.
     *
     * @param mixed $time the time to set to
     *
     * @return object
     */
    public function setAlo($time)
    {
        // Only the members the user can reach (#2384). An empty list ends
        // here: insertBatch() below throws when it has no rows.
        $targets = $this->targetHostIDs();
        if (count($targets) < 1) {
            return $this;
        }
        Route::deletemass(
            'hostautologout',
            ['hostID' => $targets]
        );
        $insert_fields = [
            'hostID',
            'time',
        ];
        $insert_items = [];
        foreach ($targets as &$hostID) {
            $insert_items[] = [
                $hostID,
                $time,
            ];
            unset($hostID);
        }
        (new HostAutoLogoutManager())
            ->insertBatch(
                $insert_fields,
                $insert_items
            );

        return $this;
    }
    /**
     * Add host to the group.
     *
     * @param array $addArray the host to add
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove host from the group.
     *
     * @param array $removeArray the host to remove
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Add image to all hosts.
     *
     * @param int|string|bool|null $imageID the image id to associate; a
     *                                      request body can send any value
     *
     * @throws Exception
     *
     * @return object
     */
    public function addImage($imageID)
    {
        // An empty value (null, '' or false) clears the image. Anything else
        // must be a whole number: '%' is not numeric, so it skipped the
        // check below and was written as the imageID (#2843).
        if (null !== $imageID && '' !== $imageID && false !== $imageID
            && !is_int($imageID)
            && !ctype_digit((string)$imageID)
        ) {
            throw new \Exception(_('Select a valid image'));
        }
        $Image = new Image($imageID);
        if (!$Image->isValid() && is_numeric($imageID)) {
            throw new \Exception(_('Select a valid image'));
        }
        $states = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        // Only the members the user can reach (#2384). Nothing to act on means
        // nothing to write, so the queries below are not needed.
        $targets = $this->targetHostIDs();
        if (count($targets) < 1) {
            return $this;
        }
        $TaskCount = Route::getCount(
            'task',
            [
                'hostID' => $targets,
                'stateID' => $states
            ]
        );
        if ($TaskCount > 0) {
            throw new \Exception(_('There is a host in a tasking'));
        }
        (new HostManager())
            ->update(
                ['id' => $targets],
                '',
                ['imageID' => $imageID]
            );

        return $this;
    }
    /**
     * Sorts hosts into one bucket for each storage group (#2313).
     *
     * Pure: it reads nothing. The caller resolves each host's group, and the
     * order of the buckets does not depend on the order of the hosts, so the
     * same selection always lists the groups the same way.
     *
     * @param array $groupByHost hostID => storage group id.
     *
     * @return array<int, array<int>> group id => host ids, by group id.
     */
    public static function bucketByStorageGroup(array $groupByHost)
    {
        $buckets = [];
        foreach ($groupByHost as $hostID => $groupID) {
            $buckets[(int)$groupID][] = (int)$hostID;
        }
        ksort($buckets);
        return $buckets;
    }
    /**
     * Resolves the storage group and master node of each host (#2313).
     *
     * Each host goes through Host::resolveStorageTarget(), the rule a
     * single-host task uses, so a Location plugin answers here as it does
     * there. The hosts are then bucketed by group. With no listener on
     * HOST_NEW_SETTINGS every host gets the image's group, which is one
     * answer, so it is read once and the hosts are not loaded. A host that
     * cannot be resolved refuses the whole deploy, and the message names it
     * when the user may see it. A schedule asks for every member of the
     * group, also one outside the user's scope (#4647).
     *
     * Reads and fires a hook. Writes nothing to the database. A refusal that
     * hides a name writes it to the fault log.
     *
     * @param array  $hostIDs  The hosts to task.
     * @param Image  $Image    The image.
     * @param object $TaskType The task type, as Route::getItem('tasktype')
     *                         returns it.
     * @param int|null $generation The archived generation, or null for
     *                         Current.
     * @param int    $family   The IP family: 0 Auto, 4 or 6. Read for an
     *                         archived generation only.
     *
     * @throws DeployRefused When the deploy policy refuses a host's master
     *                       node.
     * @throws \Exception    When a host's group is not valid, lacks the image
     *                       or has no master node.
     *
     * @return array One entry for each group, by group id: group
     *               (StorageGroup), node (its master StorageNode, or the
     *               node that holds the archived generation) and hostIDs.
     */
    private function _multicastBuckets(array $hostIDs, $Image, $TaskType, ?int $generation = null, int $family = 0)
    {
        // The shortcut rule: when nothing listens on HOST_NEW_SETTINGS, the
        // target depends only on the image, so one resolution serves every host.
        $listening = self::$HookManager->hasListeners('HOST_NEW_SETTINGS');
        $shared = null;
        $targets = [];
        $groupByHost = [];
        $archiveNodes = null === $generation ? []
            : (new ImageArchiveManager())->deploymentNodeIDs((int)$Image->get('id'), $generation);
        foreach ($hostIDs as $hostID) {
            // A copy for each host: the hook receives the type by reference.
            $type = $TaskType;
            if (!$listening) {
                if (null === $shared) {
                    $shared = (new Host())
                        ->resolveStorageTarget($Image, $type, true, null, null !== $generation);
                }
                $target = $shared;
            } else {
                $Host = new Host($hostID);
                try {
                    $target = $Host->resolveStorageTarget($Image, $type, true, null, null !== $generation);
                } catch (\Exception $e) {
                    $text = DeployPolicy::scopedText(
                        sprintf('%s: %s', $Host->get('name'), $e->getMessage()),
                        $e->getMessage(),
                        ['host' => $hostID]
                    );
                    $code = (int)$e->getCode();
                    // RouteTasking::task() answers this class with 400.
                    throw $e instanceof DeployRefused
                        ? new DeployRefused($text, $code)
                        : new \Exception($text, $code);
                }
            }
            if (null !== $generation) {
                $host = new Host($hostID);
                $site = MulticastSession::archiveSiteTarget($Image, $host, $target['node'], $family, $archiveNodes);
                if ($site) {
                    $target = ['group' => $site[0], 'node' => $site[1]];
                }
                if (!in_array((int)$target['node']->get('id'), $archiveNodes, true)) {
                    throw new DeployRefused(
                        DeployPolicy::scopedText(
                            sprintf(
                                _('%s: the archive generation is unavailable on the multicast sender'),
                                $host->get('name')
                            ),
                            _('Archived deployment source is unavailable on the multicast sender'),
                            ['host' => $hostID]
                        )
                    );
                }
            }
            $groupID = (int)$target['group']->get('id');
            $targets[$groupID] = $target;
            $groupByHost[$hostID] = $groupID;
        }
        $buckets = [];
        foreach (self::bucketByStorageGroup($groupByHost) as $groupID => $ids) {
            $buckets[$groupID] = [
                'group' => $targets[$groupID]['group'],
                'node' => $targets[$groupID]['node'],
                'hostIDs' => $ids
            ];
        }
        return $buckets;
    }
    /**
     * Splits the hosts of one storage group into its standard and slow
     * sessions (#2391).
     *
     * The slow hosts are the ones the admin left on Slow. A group with only
     * one of the two kinds keeps one session: every host is standard then.
     * Pure, so the plan before the cancel and the sessions after it use the
     * same rule.
     *
     * @param array $hostIDs     The hosts of the group.
     * @param array $slowHostIDs The hosts the admin left on Slow.
     *
     * @return array standard and slow, each a list of host ids.
     */
    private static function _speedParts(array $hostIDs, array $slowHostIDs)
    {
        $hostIDs = array_values($hostIDs);
        $slow = array_values(array_intersect($hostIDs, $slowHostIDs));
        $standard = array_values(array_diff($hostIDs, $slow));
        if (!$slow || !$standard) {
            return ['standard' => $hostIDs, 'slow' => []];
        }
        return ['standard' => $standard, 'slow' => $slow];
    }
    /**
     * The storage groups of a multicast deploy that hold hosts much slower
     * than the rest (#2391).
     *
     * Runs HostImagingRate::suggestSplit() on each bucket and keeps the
     * buckets whose answer is `split`. Reads only; writes nothing.
     *
     * @param array $buckets    The result of _multicastBuckets().
     * @param int   $imageBytes The image size, from _imageBytes().
     *
     * @return array storage group id => its suggestion: hosts, split and
     *               predicted.
     */
    private static function _speedSuggestions(array $buckets, int $imageBytes)
    {
        $found = [];
        foreach ($buckets as $groupID => $bucket) {
            $suggestion = HostImagingRate::suggestSplit(
                $bucket['hostIDs'],
                $imageBytes
            );
            if ($suggestion['split']) {
                $found[$groupID] = $suggestion;
            }
        }
        return $found;
    }
    /**
     * The size of an image, in bytes, as the image page sums it (#2469).
     *
     * The size column holds one size per partition, joined by colons.
     *
     * @param Image $Image The image.
     *
     * @return int 0 when the size is empty or unknown.
     */
    private static function _imageBytes(Image $Image)
    {
        return (int)array_sum(
            array_map('intval', explode(':', (string)$Image->get('size')))
        );
    }
    /**
     * The hosts the speed rule marks slow, for a deploy that applies the
     * rule without asking (#2466).
     *
     * Only the storage groups with a suggestion count: a group whose hosts
     * are all slow, or all standard, keeps one session, as 'ask' would.
     *
     * @param array $buckets    The result of _multicastBuckets().
     * @param int   $imageBytes The image size, from _imageBytes().
     *
     * @return array<int> The slow host ids.
     */
    private static function _suggestedSlowHosts(array $buckets, int $imageBytes)
    {
        $slow = [];
        foreach (self::_speedSuggestions($buckets, $imageBytes) as $suggestion) {
            foreach ($suggestion['hosts'] as $hostID => $host) {
                if ($host['slow']) {
                    $slow[] = (int)$hostID;
                }
            }
        }
        return $slow;
    }
    /**
     * How many hosts a multicast deploy tasked, and how many of them went to
     * a slow session (#2466).
     *
     * The group deploy page and the scheduler report an automatic split
     * with these counts.
     *
     * @param mixed $made The return value of createImagePackage(). Only a
     *                    multicast deploy's has `sessions`; any other counts
     *                    as no host.
     *
     * @return array slow and total, each a number of hosts.
     */
    public static function speedSplitCounts($made)
    {
        $slow = 0;
        $total = 0;
        $sessions = is_array($made) ? ($made['sessions'] ?? []) : [];
        foreach ($sessions as $session) {
            $count = count($session['hostIDs']);
            $total += $count;
            if (!empty($session['slow'])) {
                $slow += $count;
            }
        }
        return ['slow' => $slow, 'total' => $total];
    }
    /**
     * Refuses a multicast deploy whose storage group holds hosts much slower
     * than the rest, until the admin answers (#2391 phase 2).
     *
     * Runs HostImagingRate::suggestSplit() on each bucket. When any bucket
     * has a suggestion, it throws with the hosts of those buckets, by name,
     * and each bucket's predicted times (#2469). Reads only; writes nothing.
     *
     * @param array $buckets    The result of _multicastBuckets().
     * @param int   $imageBytes The image size, from _imageBytes().
     *
     * @throws MulticastSpeedSplitSuggested When a bucket has a suggestion.
     *
     * @return void
     */
    private function _assertNoSpeedSplit(array $buckets, int $imageBytes)
    {
        $found = self::_speedSuggestions($buckets, $imageBytes);
        if (!$found) {
            return;
        }
        $ids = [];
        foreach ($found as $suggestion) {
            $ids = array_merge($ids, array_keys($suggestion['hosts']));
        }
        $names = [];
        foreach (Route::getIds('host', ['id' => $ids], ['id', 'name']) as $row) {
            $names[(int)$row['id']] = (string)$row['name'];
        }
        $list = [];
        $slow = 0;
        foreach ($found as $groupID => $suggestion) {
            $entry = [
                'groupID' => (int)$groupID,
                'group' => self::_shownGroupName($buckets[$groupID]['group']),
                'hosts' => [],
                // one, average and last in seconds, or null (#2469).
                'predicted' => $suggestion['predicted']
            ];
            foreach ($suggestion['hosts'] as $hostID => $host) {
                $entry['hosts'][] = [
                    'id' => (int)$hostID,
                    'name' => $names[$hostID] ?? (string)$hostID,
                    'median' => $host['median'],
                    'failing' => $host['failing'],
                    'slow' => $host['slow']
                ];
                $slow += $host['slow'] ? 1 : 0;
            }
            $list[] = $entry;
        }
        throw new MulticastSpeedSplitSuggested(
            sprintf(
                ngettext(
                    /* translators: %d is a number of hosts */
                    '%d host images much more slowly than the others, or has '
                    . 'a failing disk. A multicast session moves at the speed '
                    . 'of its slowest host.',
                    '%d hosts image much more slowly than the others, or have '
                    . 'a failing disk. A multicast session moves at the speed '
                    . 'of its slowest host.',
                    $slow
                ),
                $slow
            ),
            $list
        );
    }
    /**
     * The name of a storage group for the user who gets a refusal (#4673).
     *
     * A user who may not see the group gets its ID, which keeps two hidden
     * groups apart. The name goes to the fault log.
     *
     * @param object $StorageGroup The storage group.
     *
     * @return string
     */
    private static function _shownGroupName($StorageGroup): string
    {
        $id = (int)$StorageGroup->get('id');
        $name = (string)$StorageGroup->get('name');
        if (Authorization::objectInScope('storagegroup', $id)) {
            return $name;
        }
        $unnamed = sprintf(_('Storage group %d'), $id);
        self::logFault("$unnamed: $name");
        return $unnamed;
    }
    /**
     * The groups and host counts of a set of buckets, as a list and as text.
     *
     * @param array $buckets The result of _multicastBuckets().
     *
     * @return array list (groupID, name, hostCount for each) and text.
     */
    private static function _bucketSummary(array $buckets)
    {
        $parts = [];
        $list = [];
        foreach ($buckets as $groupID => $bucket) {
            $name = self::_shownGroupName($bucket['group']);
            $count = count($bucket['hostIDs']);
            $list[] = [
                'groupID' => (int)$groupID,
                'name' => $name,
                'hostCount' => $count
            ];
            $parts[] = sprintf(
                ngettext(
                    /* translators: %1$s is a storage group name,
                       %2$d a number of hosts */
                    '%1$s: %2$d host',
                    '%1$s: %2$d hosts',
                    $count
                ),
                $name,
                $count
            );
        }
        return ['list' => $list, 'text' => implode(', ', $parts)];
    }
    /**
     * Refuses a scheduled multicast whose hosts use two or more storage
     * groups (#2313).
     *
     * A schedule has nobody to ask at run time, and it cannot hold a split
     * confirmation, so a spanning one would be skipped at every run. Refuse it
     * when it is saved. Location can still change after the save, so the
     * scheduler keeps its own skip as a backstop. Reads and fires a hook;
     * writes nothing.
     *
     * @param object $TaskType The task type, as Route::getItem('tasktype')
     *                         returns it.
     * @param int    $imageID  The image the schedule picked, or 0 for the
     *                         lowest image id among the hosts, as a run
     *                         chooses.
     *
     * @throws MulticastSplitRequired When the hosts use two or more groups.
     *                                Its code is 400 and it is marked
     *                                scheduled.
     *
     * @return void
     */
    public function assertScheduledMulticastUsesOneGroup($TaskType, $imageID = 0)
    {
        $hostIDs = array_values((array)$this->get('hosts'));
        if (!$TaskType->isMulticast || count($hostIDs) < 1) {
            return;
        }
        if ((int)$imageID > 0) {
            $Image = new Image((int)$imageID);
        } else {
            $Image = new Image(
                self::minId(Route::getIds('host', ['id' => $hostIDs], 'imageID'))
            );
        }
        if (!$Image->isValid()) {
            return;
        }
        $buckets = $this->_multicastBuckets($hostIDs, $Image, $TaskType);
        if (count($buckets) < 2) {
            return;
        }
        $summary = self::_bucketSummary($buckets);
        throw new MulticastSplitRequired(
            sprintf(
                _(
                    /* translators: %1$d is a number of storage groups, %2$s the
                       groups and their host counts */
                    'A scheduled multicast must use one storage group, and '
                    . 'these hosts use %1$d (%2$s). Start it now and split '
                    . 'it, or schedule the hosts of each storage group '
                    . 'separately.'
                ),
                count($buckets),
                $summary['text']
            ),
            $summary['list'],
            \FOG\Router\HTTPResponseCodes::HTTP_BAD_REQUEST,
            true
        );
    }
    /**
     * The filter for the active tasks that keep a host out of a group task.
     *
     * One definition, so createImagePackage() and getTaskConflicts() agree on
     * which hosts are skipped (#2213).
     *
     * Public and static so MulticastSession::retryHosts() leaves out the same
     * hosts a group task would skip, with no second definition to drift
     * (#2259).
     *
     * The init ids name shipped types only, so the imaging types are added
     * here, custom types included (#3809).
     *
     * @param array $hostids The host ids to check.
     * @param array $typeIDs The task type's init ids.
     *
     * @return array
     */
    public static function activeTaskFilter($hostids, $typeIDs)
    {
        return [
            'hostID' => $hostids,
            'stateID' => self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            ),
            'typeID' => array_values(
                array_unique(
                    array_merge($typeIDs, TaskType::imagingIDs())
                )
            )
        ];
    }
    /**
     * The active tasks that keep these hosts out of a group task: the one read
     * behind the skip, the conflict list and TaskConflicts.
     *
     * @param array $hostids The host ids to check.
     * @param array $typeIDs The task type's init ids.
     *
     * @return array A list of arrays: id, hostID, typeID, stateID.
     */
    public static function activeTasks($hostids, array $typeIDs): array
    {
        return (array)Route::getIds(
            'task',
            self::activeTaskFilter($hostids, $typeIDs),
            ['id', 'hostID', 'typeID', 'stateID']
        );
    }
    /**
     * The task ids a "replace" choice may cancel: the queued ones (#2213).
     *
     * @param array $conflicts The list from getTaskConflicts().
     *
     * @return array<int>
     */
    public static function replaceableTaskIDs(array $conflicts)
    {
        $ids = [];
        foreach ($conflicts as $conflict) {
            if ($conflict['cancelable']) {
                $ids[] = (int)$conflict['taskID'];
            }
        }
        return $ids;
    }
    /**
     * The member hosts that createImagePackage() would skip, and why.
     *
     * Each entry is a host holding an active task of the same type family.
     * Only a QUEUED task may be canceled: a checked-in or in-progress task
     * is running and is never cancelable (#2213).
     *
     * @param array $typeIDs The task type's init ids.
     *
     * @return array A list of arrays: taskID, hostID, hostName, typeName,
     *               stateID, stateName, cancelable.
     */
    public function getTaskConflicts(array $typeIDs)
    {
        // The same hosts createImagePackage() acts on (#2384), so a conflict
        // list never names a host the user cannot reach.
        $hostids = $this->targetHostIDs();
        if (count($hostids) < 1) {
            return [];
        }
        // One query for the tasks, then one each for the host, type and
        // state names. The names are looked up by id, not per task.
        $tasks = self::activeTasks($hostids, $typeIDs);
        if (count($tasks) < 1) {
            return [];
        }
        $names = [];
        foreach ([
            'host' => 'hostID',
            'tasktype' => 'typeID',
            'taskstate' => 'stateID'
        ] as $class => $key) {
            $ids = array_values(
                array_unique(array_column($tasks, $key))
            );
            $names[$class] = [];
            foreach (
                Route::getIds($class, ['id' => $ids], ['id', 'name'])
                as $row
            ) {
                $names[$class][(int)$row['id']] = (string)$row['name'];
            }
        }
        $queued = (int)self::getQueuedState();
        $conflicts = [];
        foreach ($tasks as $task) {
            $stateID = (int)$task['stateID'];
            $conflicts[] = [
                'taskID' => (int)$task['id'],
                'hostID' => (int)$task['hostID'],
                'hostName' => $names['host'][(int)$task['hostID']] ?? '',
                'typeName' => $names['tasktype'][(int)$task['typeID']] ?? '',
                'stateID' => $stateID,
                'stateName' => $names['taskstate'][$stateID] ?? '',
                'cancelable' => $stateID === $queued
            ];
        }
        return $conflicts;
    }
    /**
     * Refuse a group task when any host's task would be refused.
     *
     * Each task row carries the picked image, or else its own host's image,
     * and insertBatch() skips Task::save(). So every distinct pair of image
     * and host state is judged here, by the same rule a single host gets
     * (ImagingEngine::taskRefusal()). A WIM image needs a registered host,
     * so a pending member refuses a group task that would give it a WIM
     * image (#3029 U5). A scheduled group task asks the same (#3029 U5). With
     * no host, the picked image is judged for a registered host. In a unicast
     * deploy an edition is judged by the image that holds its file, so one
     * edition that cannot be deployed refuses the group (#3571).
     *
     * @param array  $hostIDs       the hosts the task rows are for
     * @param object $TaskType      the tasktype getter's object or a TaskType
     * @param int    $chosenImageID the picked image, 0 for each host's own
     * @param bool   $firmwareFirst whether the deploy updates firmware first
     *
     * @return void
     */
    public static function assertTaskImagesAllowed(
        array $hostIDs,
        $TaskType,
        int $chosenImageID,
        bool $firmwareFirst = false
    ): void {
        $typeID = (int)($TaskType instanceof TaskType
            ? $TaskType->get('id') : $TaskType->id);
        $multicast = (bool)($TaskType instanceof TaskType
            ? $TaskType->isMulticast() : $TaskType->isMulticast);
        $capture = (bool)($TaskType instanceof TaskType
            ? $TaskType->isCapture() : $TaskType->isCapture);
        $deploy = (bool)($TaskType instanceof TaskType
            ? $TaskType->isDeploy() : $TaskType->isDeploy);
        $imageOf = static function (int $imageID) use ($deploy, $multicast): Image {
            $Image = new Image($imageID);
            return $deploy && !$multicast ? WimEdition::forTask($Image)['image'] : $Image;
        };
        // The firmware-first flag is stored for a Deploy only.
        $firmwareFirst = $firmwareFirst && TaskType::DEPLOY === $typeID;
        if (count($hostIDs) < 1) {
            // No host to judge, but a picked image can be one that no host
            // may run (#3592). A host that joins later can be registered.
            if ($chosenImageID > 0) {
                ImagingEngine::assertTaskAllowed(
                    $imageOf($chosenImageID),
                    $typeID,
                    $multicast,
                    true,
                    $firmwareFirst,
                    $capture
                );
            }
            return;
        }
        $seen = [];
        $images = [];
        foreach ((array)Route::getIds(
            'host',
            ['id' => $hostIDs],
            ['id', 'imageID', 'pending', 'hardwareModelID']
        ) as $row) {
            $imageID = $chosenImageID > 0
                ? $chosenImageID : (int)($row['imageID'] ?? 0);
            $registered = !($row['pending'] ?? 0);
            if ($imageID < 1) {
                continue;
            }
            $Image = $images[$imageID] ??= $imageOf($imageID);
            $modelID = ImagingEngine::WIM === $Image->get('engine')
                ? (int)($row['hardwareModelID'] ?? 0) : 0;
            $key = $imageID . ':' . (int)$registered . ':' . $modelID;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            ImagingEngine::assertTaskAllowed(
                $Image,
                $typeID,
                $multicast,
                $registered,
                $firmwareFirst,
                $capture,
                false,
                $modelID
            );
        }
    }
    /**
     * Creates image packages for all hosts associated.
     *
     * @param object $TaskType      the tasktype getter's object, as
     *                              Route::getItem('tasktype') returns it --
     *                              not a TaskType, and never an id
     * @param string $taskName      the name of the tasking
     * @param bool   $shutdown      whether to shutdown the hosts
     * @param bool   $debug         is tasking debug
     * @param mixed  $deploySnapins All, false, or specified snapin
     * @param bool   $isGroupTask   will always be true here
     * @param string $username      username creating the task
     * @param string $passreset     which account to reset if pass reset
     * @param mixed  $sessionjoin   the multicast session to join
     * @param bool   $wol           whether to wake on lan or not
     * @param bool   $bypassbitlocker reserved to align Host/Group signatures.
     *                                Group tasking does not use this value.
     * @param bool   $snapinAbortOnFailure abort remaining snapins on failure?
     * @param int    $sessExpected    reserved to align Host/Group signatures.
     *                                Group tasking does not use this value.
     * @param int    $sessMaxwait     reserved to align Host/Group signatures.
     *                                Group tasking does not use this value.
     * @param bool   $cancelSnapins   a capture cancels the queued snapins of
     *                                the hosts it tasks instead of being
     *                                refused over them (forum 18325). A
     *                                Deploy always cancels them.
     * @param int    $family          the IP family the multicast session is
     *                                sent in: 0 Auto, 4 or 6 (#2152).
     * @param int    $imageID         the image every task row carries (#2213).
     *                                0 keeps the old choice: the lowest image
     *                                id among the member hosts.
     * @param array  $replaceTaskIDs  ids of QUEUED tasks (from
     *                                getTaskConflicts()) to cancel so their
     *                                hosts are tasked too (#2213). Imaging
     *                                types only. They are canceled only
     *                                once every check has passed, and only
     *                                if still queued. This method does not
     *                                check permissions: the caller must
     *                                hold task.task before it passes ids.
     * @param array<int>|null $leftOutHostIDs set to the ids of hosts left out because
     *                                a task to replace was no longer queued
     *                                when the cancel ran.
     *
     * @param-out array<int> $leftOutHostIDs
     *
     * @param bool   $splitByStorageGroup confirms a multicast deploy whose
     *                                hosts resolve to different storage groups
     *                                (#2313). One session has one sender, which
     *                                runs on one group's master node, so the
     *                                deploy then makes one session for each
     *                                group. Without it such a deploy creates
     *                                nothing and throws
     *                                MulticastSplitRequired. A deploy whose
     *                                hosts share one group ignores it.
     * @param string $speedSplit      what a multicast deploy does about hosts
     *                                much slower than the rest (#2391): 'ask'
     *                                runs HostImagingRate::suggestSplit() on
     *                                each storage group and, when one has a
     *                                suggestion, creates nothing and throws
     *                                MulticastSpeedSplitSuggested; 'keep'
     *                                makes one session per group, as before;
     *                                'apply' puts $slowHostIDs in a session
     *                                of their own in each group; 'auto'
     *                                (#2466) applies the suggestion without
     *                                asking when the group's autoSpeedSplit
     *                                is on, and acts as 'keep' when it is
     *                                off. It never throws
     *                                MulticastSpeedSplitSuggested. The
     *                                default never asks, so the REST route is
     *                                unchanged. The scheduler passes 'auto'
     *                                for a group task.
     * @param array  $slowHostIDs     the hosts the admin left on Slow. Read
     *                                with 'apply' only. Each must be a host
     *                                of the deploy. 'auto' ignores it and
     *                                uses the hosts the rule marks slow.
     * @param bool   $firmwareFirst   a unicast Deploy (type 1) installs the
     *                                approved firmware updates before it
     *                                images (#2457). Stored '0' for every
     *                                other type. The caller checks the
     *                                tasktype.30 permission.
     * @param int|null $archiveGeneration the archived generation a multicast
     *                                sends, or null for Current. Any other
     *                                task type refuses it.
     * @param array|null $onlyHostIDs the members to task, null for each one
     *                                the user can reach.
     * @param callable|null $guard    runs the writes of an imaging type, which
     *                                it gets as a callable, under its own
     *                                locks (TaskConflicts::admit()). It
     *                                refuses a busy host, so none is skipped.
     *                                Null: no lock, and busy hosts are skipped.
     *
     * @throws \FOG\Exception\MulticastSplitRequired When the hosts span
     *                                storage groups and the split is not
     *                                confirmed.
     * @throws \FOG\Exception\MulticastSpeedSplitSuggested With 'ask', when
     *                                a storage group holds slow and standard
     *                                hosts.
     *
     * @return array For a multicast deploy, `sessions`: one entry for each
     *               session made, with sessionID, taskIDs, storageGroupID,
     *               storageGroup (name), hostIDs and slow. For any other
     *               task the batch insert's result.
     */
    public function createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $deploySnapins = false,
        $isGroupTask = true,
        $username = '',
        $passreset = '',
        $sessionjoin = false,
        $wol = false,
        $bypassbitlocker = false,
        $snapinAbortOnFailure = false,
        $sessExpected = 0,
        $sessMaxwait = 0,
        $cancelSnapins = false,
        $family = NodeAddress::FAMILY_AUTO,
        $imageID = 0,
        array $replaceTaskIDs = [],
        &$leftOutHostIDs = null,
        $splitByStorageGroup = false,
        $speedSplit = 'keep',
        array $slowHostIDs = [],
        $firmwareFirst = false,
        ?int $archiveGeneration = null,
        ?array $onlyHostIDs = null,
        ?callable $guard = null
    ) {
        $targets = TaskConflicts::targets($this->targetHostIDs(), $onlyHostIDs);
        $leftOutHostIDs = [];
        $args = [
            $TaskType, $taskName, $shutdown, $debug, $deploySnapins, $isGroupTask, $username,
            $passreset, $sessionjoin, $wol, $bypassbitlocker, $snapinAbortOnFailure,
            $sessExpected, $sessMaxwait, $cancelSnapins, $family, $imageID, $replaceTaskIDs,
            &$leftOutHostIDs, $splitByStorageGroup, $speedSplit, $slowHostIDs, $firmwareFirst,
            $archiveGeneration, $targets, $guard
        ];
        $create = fn () => $this->_createImagePackage(...$args);
        return $TaskType->isImagingTask || $TaskType->isSnapinTasking
            ? TaskOrder::withHosts($targets, $create)
            : $create();
    }

    /**
     * Creates the native group tasks with host admission serialized.
     */
    private function _createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $deploySnapins = false,
        $isGroupTask = true,
        $username = '',
        $passreset = '',
        $sessionjoin = false,
        $wol = false,
        $bypassbitlocker = false,
        $snapinAbortOnFailure = false,
        $sessExpected = 0,
        $sessMaxwait = 0,
        $cancelSnapins = false,
        $family = NodeAddress::FAMILY_AUTO,
        $imageID = 0,
        array $replaceTaskIDs = [],
        &$leftOutHostIDs = null,
        $splitByStorageGroup = false,
        $speedSplit = 'keep',
        array $slowHostIDs = [],
        $firmwareFirst = false,
        ?int $archiveGeneration = null,
        array $targets = [],
        ?callable $guard = null
    ) {
        if (null !== $archiveGeneration && (!$TaskType->isMulticast || $archiveGeneration < 0)) {
            throw new DeployRefused(_('Select a valid archived generation for multicast'));
        }
        if (!in_array($speedSplit, ['ask', 'keep', 'apply', 'auto'], true)) {
            throw new \Exception(_('Invalid choice for the slow hosts'));
        }
        $slowHostIDs = 'apply' === $speedSplit
            ? array_values(array_unique(array_map('intval', $slowHostIDs)))
            : [];
        $leftOutHostIDs = [];
        $dropped = [];
        // Replacing a task makes sense for an imaging type only: the other
        // arms do not use $hostids.
        $replaceTaskIDs = $TaskType->isImagingTask
            ? array_map('intval', $replaceTaskIDs) : [];
        // Only a deploy (Multi-Cast included) takes a picked image: a capture
        // writes INTO its image, so a pick there would overwrite a different
        // image than the host's own.
        $chosenImageID = $TaskType->isDeploy ? (int)$imageID : 0;
        $taskName .= ' - '
            . $this->get('name')
            . ' '
            . self::niceDate()
                ->setTimezone(self::defaultDisplayTimeZone())
                ->format('Y-m-d H:i:s');
        // Only the members the user can reach are tasked (#2384). The list is
        // read once and passed on: the helpers below take it, they do not
        // read get('hosts') again.
        // Two lists on purpose. $targets is every member the user can reach:
        // the "No hosts to task" check, wake-on-LAN, and the non-imaging
        // arms. $hostids starts as the same list and shrinks to the members
        // the IMAGING arms task: busy hosts and replaced-task drops leave it.
        $hostids = $targets;
        $hostCount = count($targets);
        if ($hostCount < 1) {
            throw new DeployRefused(_('No hosts to task'));
        }
        // The admin marks slow hosts from the hosts of this deploy only. An
        // id outside it refuses the deploy before anything is written. A
        // slow id that a later step drops is ignored, as its host is.
        if (array_diff($slowHostIDs, array_map('intval', $targets))) {
            throw new \Exception(
                _('A host marked slow is not one of the hosts to task')
            );
        }
        $imagingTypes = $TaskType->isImagingTask;
        // A host is skipped when it holds an active task, unless every such
        // task is one to replace (canceled later, past the checks). Imaging
        // types only: the other arms task every member, so a Wake-Up of a
        // group whose members all hold a task must not be refused (#3583).
        if ($imagingTypes && null === $guard) {
            $busy = [];
            foreach (self::activeTasks($hostids, $TaskType->initIDs) as $active) {
                if (!in_array((int)$active['id'], $replaceTaskIDs, true)) {
                    $busy[] = $active['hostID'];
                }
            }
            $hostids = array_diff($hostids, $busy);
            if (count($hostids ?: []) < 1) {
                throw new DeployRefused(_('No hosts available to task'));
            }
        }
        // A host with a queued snapin task is not excluded above, because its
        // task type is not an init type. Refuse a capture over its snapins
        // unless the caller asked to cancel them (forum 18325). The refusal
        // writes nothing; the cancel waits until each arm below is past its
        // checks, so a refused task cancels nothing.
        $cancelFirst = $TaskType->isDeploy
            || ($TaskType->isCapture && $cancelSnapins);
        if ($imagingTypes && $TaskType->isCapture && !$cancelSnapins) {
            Host::assertNoQueuedSnapinsForCapture($hostids);
        }
        $now = $this->niceDate();
        // insertBatch() returns [insertID, affectedRows], which is what this
        // method documents itself as returning. Only one of the three
        // branches below was capturing it, so every other path fell off the
        // end reading an undefined $stat -- a warning on PHP 8, and a null
        // return where an array was promised. A wake-up task runs no batch at
        // all, so the empty array is its honest answer.
        $stat = [];
        if ($imagingTypes) {
            if ($chosenImageID > 0) {
                // The admin picked the image (#2213). The task rows carry it;
                // the hosts keep their own assigned image.
                $Image = new Image($chosenImageID);
            } else {
                $find = ['id' => $hostids];
                $lowestImageID = self::minId(
                    Route::getIds('host', $find, 'imageID')
                );
                $Image = new Image($lowestImageID);
            }
            if (!$Image->isValid()) {
                throw new DeployRefused(_('Image is not valid'));
            }
            // With no image picked, every task row gets its own host's image
            // and insertBatch() skips Task::save(), so the lowest image above
            // is not the only one the rows carry. Judge each host's image
            // now, before anything is canceled or written.
            if (null === $archiveGeneration) {
                self::assertTaskImagesAllowed(
                    $hostids,
                    $TaskType,
                    $chosenImageID,
                    (bool)$firmwareFirst
                );
            }
            // The task of an edition names the image that holds the WIM file
            // (#3571). Its storage group and its verified copies are the ones
            // that count. An archived generation is multicast only.
            $isUnicastDeploy = $TaskType->isDeploy && !$TaskType->isMulticast;
            if ($isUnicastDeploy) {
                $Image = WimEdition::forTask($Image)['image'];
            }
            if (!$Image->get('isEnabled')) {
                throw new DeployRefused(_('Image is not enabled'));
            }
            if ($TaskType->isCapture && 1 === count($hostids)) {
                // A location decides here as it does for one host, so the
                // pool that is checked is on the node of the boot (#3128).
                $type = $TaskType;
                $StorageNode = (new Host((int)reset($hostids)))
                    ->resolveStorageTarget($Image, $type, true)['node'];
            } else {
                $StorageGroup = $Image->getStorageGroup();
                if (!$StorageGroup->isValid()) {
                    throw new DeployRefused(_('The image storage group assigned is not valid'));
                }
                $StorageNode = StorageGroup::masterNodeForTask($StorageGroup);
                if (!$StorageNode->isValid()) {
                    throw new DeployRefused(_('Unable to find master Storage Node'));
                }
            }
            if ($TaskType->isMulticast) {
                // Each host goes to the storage group the single-host path
                // would pick for it (#2313), so a Location plugin decides
                // here as it does for one host. Hosts in one group make one
                // session, as before. Hosts in several cannot share one: the
                // sender runs on a single group's master. Nothing is written
                // until the admin has confirmed the split.
                $buckets = $this->_multicastBuckets(
                    array_values($hostids),
                    $Image,
                    $TaskType,
                    $archiveGeneration,
                    (int)$family
                );
                if (null === $archiveGeneration) {
                    // Before anything is canceled or written.
                    StoragePaths::assertMulticast($Image, ...array_map(static function (array $bucket): int {
                        return (int)$bucket['group']->get('id');
                    }, array_values($buckets)));
                }
                // Each host against the generation's own architecture, before
                // anything is canceled or written. Current has no such check
                // in a group deploy.
                if (null !== $archiveGeneration) {
                    foreach ($buckets as $bucket) {
                        foreach ($bucket['hostIDs'] as $hostID) {
                            $Host = new Host($hostID);
                            try {
                                $Host->assertCanRunGeneration(
                                    $Image,
                                    $archiveGeneration,
                                    (int)$bucket['node']->get('id')
                                );
                            } catch (DeployRefused $e) {
                                throw new DeployRefused(
                                    DeployPolicy::scopedText(
                                        sprintf('%s: %s', $Host->get('name'), $e->getMessage()),
                                        $e->getMessage(),
                                        ['host' => $hostID]
                                    ),
                                    (int)$e->getCode(),
                                    $e
                                );
                            }
                        }
                    }
                }
                if (count($buckets) > 1 && !$splitByStorageGroup) {
                    $summary = self::_bucketSummary($buckets);
                    throw new MulticastSplitRequired(
                        sprintf(
                            _(
                                /* translators: %1$d is a number of storage
                                   groups, %2$s the groups and their host counts */
                                'The hosts use %1$d storage groups (%2$s). '
                                . 'A multicast session streams from one '
                                . 'storage group, so each group needs its '
                                . 'own session.'
                            ),
                            count($buckets),
                            $summary['text']
                        ),
                        $summary['list']
                    );
                }
                // The speed check (#2391), within each storage group, so a
                // session never mixes groups. Only 'ask' and 'auto' read the
                // rates. 'ask' writes nothing before it throws. The rule and
                // each session's prediction use the image's size (#2469).
                $imageBytes = self::_imageBytes($Image);
                if ('ask' === $speedSplit) {
                    $this->_assertNoSpeedSplit($buckets, $imageBytes);
                }
                // 'auto' (#2466): with the group's setting on, the hosts the
                // rule marks slow are split off as 'apply' does with the
                // admin's list. With it off, no rate is read: 'keep'. The
                // list comes from the buckets, so every id is a deploy host.
                if ('auto' === $speedSplit && $this->get('autoSpeedSplit')) {
                    $slowHostIDs = self::_suggestedSlowHosts(
                        $buckets,
                        $imageBytes
                    );
                }
                // The sessions of each group. With 'apply' (or 'auto' on),
                // the group's slow hosts get a session of their own beside
                // its standard hosts.
                // A group with only one of the two kinds keeps one session.
                $planned = [];
                foreach ($buckets as $groupID => $bucket) {
                    $planned[] = $groupID . ':standard';
                    if (self::_speedParts($bucket['hostIDs'], $slowHostIDs)['slow']) {
                        $planned[] = $groupID . ':slow';
                    }
                }
                // Capacity and the ports come first, as they always did, so a
                // full server or an exhausted port pool refuses before
                // anything is canceled below. Every session's share is asked
                // for here, before the first is saved, so a split never
                // leaves the first sessions standing when a later one is
                // refused (#2313). The ports are picked together: the saved
                // sessions are all activePorts() can see, so each pick has to
                // be told the ones already taken (#2259).
                // The ports are held from the pick to the last save, under
                // the one port lock, so a site child or another session
                // cannot take one between the two.
                $remaining = [];
                $stat = ['sessions' => []];
                $createSessions = function () use (
                    $planned,
                    $buckets,
                    $TaskType,
                    $Image,
                    $replaceTaskIDs,
                    $cancelFirst,
                    $slowHostIDs,
                    $taskName,
                    $username,
                    $shutdown,
                    $debug,
                    $wol,
                    $passreset,
                    $family,
                    $imageBytes,
                    $archiveGeneration,
                    &$hostids,
                    &$dropped,
                    &$remaining,
                    &$stat
                ) {
                    MulticastSession::assertCapacity(count($planned));
                    $ports = [];
                    foreach ($planned as $key) {
                        $ports[$key] = MulticastSession::allocatePort(
                            array_values($ports)
                        );
                    }
                    // Past assertCapacity() and every other check: cancel the
                    // leftover snapins of the hosts being tasked, just before
                    // their task rows are written (forum 18325). The tasks to
                    // replace go first, in the same place (#2213).
                    //
                    // NOT ATOMIC. The replace-cancel and the snapin cancel run
                    // before any session is created, and nothing undoes them. The
                    // sessions below are created one after another, each by
                    // createForHosts() with no transaction around the set. A
                    // database failure after the first session leaves that
                    // session standing, with its tasks, and the later groups get
                    // none. Capacity and the ports are checked above so that the
                    // failures that can be expected leave nothing behind.
                    // The sites too (#3535): a failed read cancels nothing.
                    $hostSites = MulticastSession::hostSites($hostids);
                    $hostids = $this->_cancelReplaced(
                        $hostids,
                        $TaskType->initIDs,
                        $replaceTaskIDs,
                        $dropped
                    );
                    if ($cancelFirst) {
                        Host::cancelQueuedSnapins(array_values($hostids));
                    }
                    // A host the cancel above dropped is no longer tasked.
                    $remaining = array_map('intval', array_values($hostids));
                    $stat = ['sessions' => []];
                    // The session, its task rows and their association rows are
                    // one helper now, shared with Retry incomplete hosts (#2259).
                    // The session is saved after the cancels above instead of
                    // before them, so a refused cancel leaves no empty session.
                    foreach ($buckets as $groupID => $bucket) {
                        // Split again over the hosts the cancel left. A dropped
                        // host can leave one kind only: one session then, on the
                        // group's standard port.
                        $kinds = self::_speedParts(
                            array_intersect($bucket['hostIDs'], $remaining),
                            $slowHostIDs
                        );
                        // Two sessions of one deploy must differ by name.
                        $baseName = count($buckets) > 1
                            ? $taskName . ' - ' . $bucket['group']->get('name')
                            : $taskName;
                        foreach ($kinds as $kind => $bucketHosts) {
                            if (count($bucketHosts) < 1) {
                                continue;
                            }
                            $sessionName = 'slow' === $kind
                                ? $baseName . ' - slow'
                                : $baseName;
                            $made = MulticastSession::createForHosts(
                                $bucketHosts,
                                $TaskType,
                                $Image,
                                $bucket['group'],
                                $bucket['node'],
                                $sessionName,
                                $username,
                                $shutdown,
                                $debug,
                                $wol,
                                $passreset,
                                $family,
                                $ports[$groupID . ':' . $kind],
                                // Every session stores its predicted time, split
                                // or not, so field data can check the model
                                // (#2469). NULL when no host has history.
                                HostImagingRate::predictSeconds(
                                    $bucketHosts,
                                    $imageBytes
                                ),
                                MulticastSession::siteForHosts($bucketHosts, $hostSites),
                                $archiveGeneration
                            );
                            $stat['sessions'][] = [
                                'sessionID' => $made['sessionID'],
                                'taskIDs' => $made['taskIDs'],
                                'storageGroupID' => (int)$groupID,
                                'storageGroup' => (string)$bucket['group']->get('name'),
                                'hostIDs' => $bucketHosts,
                                'slow' => 'slow' === $kind
                            ];
                        }
                    }
                };
                $createSnapins = function () use ($now, $snapinAbortOnFailure, &$remaining, &$stat): void {
                    $jobsByHost = [];
                    $this->_createSnapinTasking(
                        $now,
                        -1,
                        $snapinAbortOnFailure,
                        $remaining,
                        $jobsByHost
                    );
                    foreach ($stat['sessions'] as $session) {
                        self::_linkSnapinJobs($jobsByHost, $session['taskIDs']);
                    }
                };
                if (null !== $guard) {
                    $guard(static function () use ($createSessions, $createSnapins): void {
                        $createSessions();
                        $createSnapins();
                    });
                } else {
                    MulticastSession::withPortLock(static function () use ($archiveGeneration, $createSessions, &$hostids): void {
                        if (null === $archiveGeneration) {
                            $createSessions();
                        } else {
                            self::$DB->transaction(static function () use ($createSessions, &$hostids): void {
                                Host::lockRows($hostids);
                                $createSessions();
                            });
                        }
                    });
                    $createSnapins();
                }
            } elseif ($TaskType->isDeploy || $TaskType->isCapture) {
                // Capture shares the deploy insert: the two differ only by
                // typeID, which is already a parameter. There used to be no
                // capture arm at all, so a capture arrived here, matched
                // nothing, and left without a row -- and the caller then
                // reported "Tasking created" over an empty tasks table
                // (#1677). It was reachable from the host list, whose
                // selection tasking goes through this method on an unsaved
                // Group for every task type, and from a POST /group/{id}/task.
                //
                // Capture is a one-host task type (ttIsAccess='host'):
                // several hosts writing the same image at once would corrupt
                // it. The host list refuses a bigger selection before it gets
                // here; the API does not, so refuse it here too rather than
                // silently create the race.
                //
                // ->name, not ->get('name'): both callers hand this method
                // the tasktype getter's object, not a TaskType.
                if ($TaskType->isCapture && count($hostids ?: []) > 1) {
                    throw new DeployRefused(
                        sprintf(
                            _('%s can only be run on one host at a time'),
                            $TaskType->name
                        )
                    );
                }
                // Two captures of one image write one folder (#2961). The
                // host's own capture, which this call may replace, is not a
                // conflict. Refused before the cancels below, so it changes
                // nothing.
                if ($TaskType->isCapture) {
                    $Image->assertCapturable();
                    ImageSource::assertNoOtherCapture(
                        (int)$Image->get('id'),
                        (string)$Image->get('name'),
                        (int)reset($hostids)
                    );
                }
                // The storage pool that the capture goes to, as in
                // Host::createImagePackage() (#3128).
                $capturePoolID = $TaskType->isCapture ? StoragePaths::admitCapture($Image, $StorageNode) : null;
                // Under Require Verified a deploy needs a verified copy in one
                // of the image's groups (#2429), not only its primary one: a
                // plugin routes each host to a group at PXE boot. Refused
                // here, before the cancels below, so the refusal changes
                // nothing. PXE boot picks the verified node.
                if ($TaskType->isDeploy) {
                    DeployPolicy::assertImageHasVerifiedCopy($Image);
                }
                // The image of each row, read before the cancels below: a
                // refused edition (#3571) must cancel nothing. The row loop
                // reads only these two maps.
                //
                // A picked image (#2213) goes on every row; otherwise each
                // row keeps its host's own image as before.
                $imageMap = array_fill_keys($hostids, $chosenImageID);
                if ($chosenImageID < 1) {
                    foreach (Route::getList('host', ['id' => array_values($hostids)]) as $Host) {
                        $imageMap[$Host->id] = (int)$Host->imageID;
                    }
                }
                $rowImages = [0 => ['imageID' => 0] + WimEdition::TASK_FIELDS];
                foreach (array_filter(array_unique($imageMap)) as $rowImageID) {
                    $rowImages[$rowImageID] = ['imageID' => $rowImageID] + WimEdition::TASK_FIELDS;
                    if (!$isUnicastDeploy) {
                        continue;
                    }
                    $edition = WimEdition::forTask(new Image($rowImageID));
                    if ($edition['wimIndex'] > 0) {
                        $rowImages[$rowImageID] = ['imageID' => (int)$edition['image']->get('id')] + $edition;
                    }
                }
                // insertBatch() skips Task::save(), so each image of the rows
                // is checked here, before the cancels below (#3973).
                foreach (array_filter(array_unique(array_column($rowImages, 'imageID'))) as $rowImageID) {
                    $RowImage = new Image($rowImageID);
                    ImagingEngine::assertWimMedia($RowImage);
                    if (!$TaskType->isDeploy) {
                        continue;
                    }
                    if (!self::$HookManager->hasListeners('HOST_NEW_SETTINGS')) {
                        StoragePaths::assertDeployable($RowImage);
                        continue;
                    }
                    // A location can give each host its own storage. Asked for
                    // each host only when a pool of the image is out.
                    if (!StoragePaths::isPartlyServed($RowImage)) {
                        continue;
                    }
                    foreach ($imageMap as $rowHostID => $hostImageID) {
                        if ((int)$rowImages[$hostImageID]['imageID'] === (int)$rowImageID) {
                            $type = $TaskType;
                            (new Host($rowHostID))->assertDeployTarget($RowImage, $type);
                        }
                    }
                }
                // A node that can serve the image, as the task of one host has
                // (#4373). The boot chooses again. With no better node the
                // master stays: this pick refuses nothing.
                $rowNodes = [];
                foreach ($isUnicastDeploy ? array_filter(array_unique(array_column($rowImages, 'imageID'))) : [] as $rowImageID) {
                    try {
                        $rowNodes[$rowImageID] = (new Image($rowImageID))->getStorageGroup()->getOptimalStorageNode((int)$rowImageID);
                    } catch (\Exception $e) {
                        $rowNodes[$rowImageID] = $StorageNode;
                    }
                }
                $write = function () use (
                    $TaskType,
                    $replaceTaskIDs,
                    $cancelFirst,
                    $taskName,
                    $username,
                    $shutdown,
                    $debug,
                    $wol,
                    $passreset,
                    $firmwareFirst,
                    $imageMap,
                    $rowImages,
                    $rowNodes,
                    $StorageNode,
                    $capturePoolID,
                    $now,
                    $deploySnapins,
                    $snapinAbortOnFailure,
                    &$hostids,
                    &$dropped,
                    &$stat
                ): void {
                    // Past the one-host check: cancel the leftover snapins of the
                    // hosts being tasked, just before their task rows are written
                    // (forum 18325). The tasks to replace go first, in the same
                    // place (#2213).
                    $hostids = $this->_cancelReplaced(
                        $hostids,
                        $TaskType->initIDs,
                        $replaceTaskIDs,
                        $dropped
                    );
                    if ($cancelFirst) {
                        Host::cancelQueuedSnapins(array_values($hostids));
                    }
                    $hostIDs = array_values($hostids);
                    $hostCount = count($hostIDs);
                    $batchFields = [
                        'name',
                        'createdBy',
                        'hostID',
                        'isForced',
                        'stateID',
                        'typeID',
                        'storagegroupID',
                        'storagenodeID',
                        'wol',
                        'imageID',
                        'shutdown',
                        'isDebug',
                        'passreset',
                        'NFSLastMemberID',
                        'firmwareFirst',
                        'firmwareBySetting',
                        'wimIndex',
                        'wimAppliedBytes',
                        'wimGeneration',
                        'wimEditionID'
                    ];
                    // #2457: only a type 1 Deploy keeps the flag. #3147: the
                    // global setting can add it, by image: image id => flags.
                    $fwFirst = [];
                    $batchTask = [];
                    for ($i = 0; $i < $hostCount; ++$i) {
                        $row = $rowImages[$imageMap[$hostIDs[$i]]];
                        $rowImageID = $row['imageID'];
                        $fwFirst[$rowImageID] = $fwFirst[$rowImageID]
                            ?? FirmwareApproval::flagsFor(
                                (bool)$firmwareFirst,
                                (int)$TaskType->id,
                                $rowImageID,
                                (bool)$debug
                            );
                        $rowNode = $rowNodes[$rowImageID] ?? $StorageNode;
                        $batchTask[] = [
                            $taskName,
                            $username,
                            $hostIDs[$i],
                            0,
                            self::getQueuedState(),
                            $TaskType->id,
                            $rowNode->getStorageGroup()->get('id'),
                            $rowNode->get('id'),
                            $wol,
                            $rowImageID,
                            $shutdown,
                            $debug,
                            $passreset,
                            $rowNode->get('id'),
                            $fwFirst[$rowImageID]['firmwareFirst'],
                            $fwFirst[$rowImageID]['firmwareBySetting'],
                            $row['wimIndex'],
                            $row['wimAppliedBytes'],
                            $row['wimGeneration'],
                            $row['wimEditionID']
                        ];
                    }
                    if (null !== $capturePoolID && $batchTask) {
                        // A capture has one host, so one row.
                        $batchFields[] = 'capturePathID';
                        $batchTask[0][] = $capturePoolID;
                    }
                    if (count($batchTask ?: []) > 0) {
                        $stat = (new TaskManager())
                            ->insertBatch(
                                $batchFields,
                                $batchTask
                            );
                    }
                    if ($TaskType->isSnapinTask) {
                        $jobsByHost = [];
                        $this->_createSnapinTasking(
                            $now,
                            $deploySnapins,
                            $snapinAbortOnFailure,
                            $hostIDs,
                            $jobsByHost
                        );
                        self::_linkSnapinJobs($jobsByHost, $stat['ids'] ?? []);
                    }
                };
                if (null === $guard) {
                    $write();
                } else {
                    $guard($write);
                }
            }
        } elseif ($TaskType->isSnapinTasking) {
            // $targets, not $hostids: a non-imaging task never skips a busy
            // host, the same rule the single-host path uses
            // (Host::createImagePackage).
            $jobsByHost = [];
            $hostIDs = $this->_createSnapinTasking(
                $now,
                $deploySnapins,
                $snapinAbortOnFailure,
                array_values($targets),
                $jobsByHost
            );
            $hostCount = count($hostIDs ?: []);
            $batchFields = [
                'name',
                'createdBy',
                'hostID',
                'stateID',
                'typeID',
                'wol',
                'shutdown'
            ];
            $batchTask = [];
            for ($i = 0; $i < $hostCount; ++$i) {
                $batchTask[] = [
                    $taskName,
                    $username,
                    $hostIDs[$i],
                    self::getQueuedState(),
                    $TaskType->id,
                    $wol,
                    $shutdown
                ];
            }
            if (count($batchTask ?: []) > 0) {
                $stat = (new TaskManager())
                    ->insertBatch($batchFields, $batchTask);
                self::_linkSnapinJobs($jobsByHost, $stat['ids'] ?? []);
            }
        } else {
            if ($TaskType->id != TaskType::WAKE_UP) {
                // $targets, not $hostids: a non-imaging task never skips a
                // busy host, the same rule the single-host path uses
                // (Host::createImagePackage).
                $hostIDs = array_values($targets);
                // Drop members the Secure Boot enrollment task cannot run on.
                //
                // The same refusal Host::createImagePackage() makes, at the
                // only other place it can be made: a non-imaging group task
                // never calls that method -- it batch-inserts straight over
                // the member ids -- so a check written only there covers the
                // single-host path and silently misses every group.
                //
                // FILTERS rather than throwing, which is the one way this
                // deliberately differs from the single-host case. A group is
                // a mixed bag by nature and ADR 0008 gives ttIsAccess='both'
                // precisely so a batch in the same state can be scheduled at
                // once; refusing the whole group because one member came back
                // from a firmware change with Secure Boot already on would
                // make the group path useless for the case it exists for.
                //
                // Unreported members are KEPT, matching isEnrollmentTarget():
                // nothing is known until a host PXE boots, and silently
                // dropping every not-yet-seen host would empty the group on
                // the first day this shipped.
                //
                // Only reads a value each host reported about itself, so the
                // worst a spoofed state does is add or remove that one host
                // from its own task. See ADR 0029.
                //
                // One row-load per member, matching setSnapinOrder() above
                // rather than reaching for a lighter query. Deliberate: this
                // runs only for an explicitly scheduled enrollment, which is a
                // rare and considered operation, and the batch insert that
                // follows dominates it on any group big enough to notice.
                if (TaskType::ENROLL_SECUREBOOT == $TaskType->id) {
                    $eligible = [];
                    foreach ((array)$hostIDs as $hostID) {
                        $Host = new Host($hostID);
                        if (!$Host->isValid()) {
                            continue;
                        }
                        if (SecureBootState::isEnrollmentTarget(
                            $Host->get('sbstate')
                        )) {
                            $eligible[] = $hostID;
                        }
                    }
                    if (count($eligible) < 1) {
                        throw new DeployRefused(
                            _(
                                'No host in this group can run Secure Boot '
                                . 'enrollment. Every member last reported a '
                                . 'firmware state the task cannot work on -- '
                                . 'see the Secure Boot column on the host '
                                . 'list.'
                            )
                        );
                    }
                    $hostIDs = $eligible;
                }
                // $targets is never empty here: it is refused above.
                $hostCount = count($hostIDs);
                $batchFields = [
                    'name',
                    'createdBy',
                    'hostID',
                    'stateID',
                    'typeID',
                    'wol'
                ];
                $batchTask = [];
                for ($i = 0; $i < $hostCount; ++$i) {
                    $batchTask[] = [
                        $taskName,
                        $username,
                        $hostIDs[$i],
                        self::getQueuedState(),
                        $TaskType->id,
                        $wol,
                    ];
                }
                // One row for each host, and $hostIDs holds at least one.
                $stat = (new TaskManager())
                    ->insertBatch($batchFields, $batchTask);
            }
        }
        if ($wol) {
            ignore_user_abort(true);
            set_time_limit(0);
            try {
                $this->wakeOnLAN($targets);
            } catch (\Throwable $e) {
                // A Wake-up is only the wake, so its failure is the answer.
                if (TaskType::WAKE_UP == $TaskType->id) {
                    throw $e;
                }
                // Any other task is made and stays queued (#4571). With the
                // task scheduler on, each pass wakes its hosts again.
                self::wakeFailed('The tasks were created,', $e);
            }
        }
        // Batched, not one materialize() per host: queuing this group task
        // may have just tasked 100+ hosts, and that should open one SSH
        // session here, not one inside each iteration of the branches
        // above. Re-derived from the database rather than tracked through
        // the branches -- every branch above computes its own $hostIDs
        // under a different filter (WAKE_UP tasks nothing at all, Secure
        // Boot enrollment drops ineligible members), so asking "who among
        // $hostids actually has a task now" is correct regardless of which
        // branch ran, where threading a per-branch list through would not
        // be.
        UbootTftpSync::materializeMany(
            Route::getIds(
                'task',
                [
                    'hostID' => $hostids,
                    'stateID' => self::fastmerge(
                        self::getQueuedStates(),
                        (array)self::getProgressState()
                    ),
                ],
                'hostID'
            )
        );

        $leftOutHostIDs = array_map('intval', array_keys($dropped));

        return $stat;
    }
    /**
     * Cancel the tasks to replace, just before the new task rows are written.
     *
     * Runs past every check, so a refused task cancels nothing. It re-reads
     * the hosts' active tasks: a task to replace is canceled only while it
     * is still QUEUED. A host whose task checked in meanwhile, or that got a
     * new task, is dropped and its tasks are left alone (#2213).
     *
     * @param array $hostids        The hosts about to be tasked.
     * @param array $typeIDs        The task type's init ids.
     * @param array $replaceTaskIDs The task ids to replace.
     * @param array $dropped        Set to hostID => true for each host dropped.
     *
     * @throws \Exception When no host is left, or a task to replace could not
     *                    be canceled: the new tasking is refused (#3409).
     *
     * @return array The hosts still to task.
     */
    private function _cancelReplaced($hostids, $typeIDs, array $replaceTaskIDs, &$dropped)
    {
        if (count($replaceTaskIDs) < 1) {
            return $hostids;
        }
        $queued = (int)self::getQueuedState();
        $active = self::activeTasks($hostids, $typeIDs);
        foreach ($active as $task) {
            $cancelable = in_array((int)$task['id'], $replaceTaskIDs, true)
                && (int)$task['stateID'] === $queued;
            if (!$cancelable) {
                $dropped[(int)$task['hostID']] = true;
            }
        }
        $cancelIDs = [];
        foreach ($active as $task) {
            if (!isset($dropped[(int)$task['hostID']])) {
                $cancelIDs[] = (int)$task['id'];
            }
        }
        $hostids = array_diff($hostids, array_keys($dropped));
        if (count($hostids) < 1) {
            throw new DeployRefused(_('No hosts available to task'));
        }
        if ($cancelIDs && !(new TaskManager())->cancel($cancelIDs)) {
            throw new ServerFault(_('Unable to update task'));
        }
        return $hostids;
    }
    /**
     * Perform wake on lan to the group's member hosts the user can reach
     * (#2384).
     *
     * @param array|null $hostIDs The hosts to wake, when the caller already
     *                            resolved them with targetHostIDs(). Null
     *                            resolves them here.
     *
     * @return void
     */
    public function wakeOnLAN($hostIDs = null)
    {
        $hostIDs = null === $hostIDs
            ? $this->targetHostIDs()
            : array_values((array)$hostIDs);
        // No host has no MAC to read.
        if (count($hostIDs) < 1) {
            return;
        }
        $find = [
            'hostID' => $hostIDs,
            'pending' => [0, '']
        ];
        $hostMACs = Route::getIds(
            'macaddressassociation',
            $find,
            'mac'
        );
        $hostMACs = self::parseMacList($hostMACs);
        if (count($hostMACs ?: []) > 0) {
            $macStr = implode(
                '|',
                $hostMACs
            );
            self::wakeUp($hostMACs);
        }
        // Design 0011, additional to the fan-out above. Per host rather
        // than per MAC, because a relay request names the machine being
        // woken so its result has a row to land on -- and because the
        // neighbor that can reach one host on a link is not necessarily
        // the one that can reach another.
        foreach ($hostIDs as $hostID) {
            WakeRelay::request(new Host($hostID), 'group wake');
        }
    }
    /**
     * Links group-created jobs to the actual task rows returned by insertBatch.
     *
     * @param array<int, int> $jobsByHost
     * @param int[] $taskIDs
     */
    private static function _linkSnapinJobs(array $jobsByHost, array $taskIDs): void
    {
        foreach ($taskIDs as $id) {
            $task = new Task((int)$id);
            $jobID = $jobsByHost[(int)$task->get('hostID')] ?? 0;
            if ($jobID > 0) {
                (new SnapinJobManager())->update(['id' => $jobID], '', ['taskID' => (int)$id]);
            }
        }
    }

    /**
     * Create snapin tasks for hosts.
     *
     * @param mixed $now            the current time
     * @param int   $snapin         the snapin to task (all is -1)
     * @param bool  $abortOnFailure abort the remaining snapins on failure
     * @param array $hostIDs        the hosts to task: those the caller tasks,
     *                              drawn from targetHostIDs() (#2384). Never
     *                              get('hosts'), which is not site-scoped.
     *
     * @return array The hosts that got a snapin job.
     */
    private function _createSnapinTasking(
        $now,
        $snapin,
        $abortOnFailure,
        array $hostIDs,
        array &$jobsByHost
    ) {
        if ($snapin === false) {
            return;
        }
        $hostIDs = array_values($hostIDs);
        $snapins = [];
        $snapinJobs = [];
        // ADR 0038 decision 4: the "all snapins" list is RESOLVED here, at
        // task creation, and what it resolves to is written onto the task.
        // `snapinTasks` is already the snapshot -- it carries the snapin and
        // its sequence per row -- so nothing about the task side changes.
        // What changed is only where the list comes from: the host's own
        // associations plus whatever its groups GRANT, in the one order
        // Resolver promises. A group edited while a task is in flight does
        // not change that task; re-tasking is the only way to pick a change
        // up.
        //
        // Still one pass over the whole membership, which is not incidental.
        // GH-707 was this exact code querying snapinAssoc once per member
        // host inside the loop below -- a thousand round trips for a
        // thousand-host group -- and a resolver taking one host at a time
        // would have reintroduced it here first. That is why resolveSnapins()
        // takes a set.
        $assocByHost = [];
        if ($snapin == -1) {
            $assocByHost = Resolver::resolveSnapins($hostIDs);
        }
        foreach ($hostIDs as $hostID) {
            if ($snapin == -1) {
                $assoc_snapins = $assocByHost[$hostID] ?? [];
                if (count($assoc_snapins ?: []) < 1) {
                    continue;
                }
                $snapins[$hostID] = $assoc_snapins;
            } else {
                $snapins[$hostID] = [$snapin];
            }
            // Drop 0/blank snapin ids (legacy snapinAssoc rows predating the
            // save() guard) so they never become phantom "null" snapintasks.
            // Must unset the whole host entry when nothing survives: the
            // insert loop below zips array_keys($snapins) against $snapinJobs
            // by index, so a lingering empty key would misalign job -> tasks.
            $snapins[$hostID] = self::positiveIntIds($snapins[$hostID]);
            if (count($snapins[$hostID] ?: []) < 1) {
                unset($snapins[$hostID]);
                continue;
            }
            $snapinJobs[] = [
                $hostID,
                self::getQueuedState(),
                (int)(bool)$abortOnFailure,
                $now->format('Y-m-d H:i:s')
            ];
        }
        if (count($snapinJobs ?: []) > 0) {
            // The exact id of every job, from the batch insert. Not
            // range(first, first + rows - 1): that is wrong across insert
            // chunks and when auto_increment_increment is above 1.
            $ids = (new SnapinJobManager())
                ->insertBatch(
                    [
                        'hostID',
                        'stateID',
                        'abortOnFail',
                        'createdTime',
                    ],
                    $snapinJobs
                )['ids'];
            $snapinTasks = [];
            foreach (array_keys($snapins) as $i => $hostID) {
                // Only insert against a job id we actually got back.
                //
                // $ids is positional over the batch, so if insertBatch
                // returned fewer rows than there are hosts, $ids[$i] is simply
                // absent and the task lands with a jobID of 0 -- and range()
                // makes that worse, because range(0, -1) counts DOWN and hands
                // back [0, -1]. A task is only reachable through its job, so
                // such a row can never be shown, run or canceled; it just
                // sits there, and until #895 it took the snapin task list down
                // with it. One jobID-0 row on the 1.6 lab box is what put us
                // onto this.
                //
                // Mirrors the positiveIntIds() guard the snapin id already
                // gets a few lines up in Host::_createSnapinTasking().
                $jobID = isset($ids[$i]) ? (int)$ids[$i] : 0;
                if ($jobID < 1) {
                    self::info(
                        sprintf(
                            'Skipping snapin tasking for host %s: no snapin '
                            . 'job id was returned for it.',
                            $hostID
                        )
                    );
                    continue;
                }
                $jobsByHost[(int)$hostID] = $jobID;
                $snapinCount = count($snapins[$hostID] ?: []);
                for ($j = 0; $j < $snapinCount; ++$j) {
                    $snapinTasks[] = [
                        $jobID,
                        self::getQueuedState(),
                        $snapins[$hostID][$j],
                        $j + 1,
                    ];
                }
            }
            if (count($snapinTasks ?: []) > 0) {
                (new SnapinTaskManager())
                    ->insertBatch(
                        [
                            'jobID',
                            'stateID',
                            'snapinID',
                            'sequence',
                        ],
                        $snapinTasks
                    );
            }
        }

        // Only the hosts with a job: a snapin-only task without one has
        // nothing to run and would stay queued (#3447).
        return array_keys($snapins);
    }
    /**
     * Sets all hosts AD information.
     *
     * @param int    $useAD  tells whether to enable/disable AD
     * @param string $domain the domain to associate
     * @param string $ou     the ou to associate
     * @param string $user   the user to join domain with
     * @param string $pass   the user password for domain join
     *
     * @return object
     */
    public function setAD(
        $adstate,
        $domain,
        $ou,
        $user,
        $pass
    ) {
        // No-clobber: only push fields the admin actually set. Text fields are
        // already resolved by the caller (null = leave host alone, '' = clear,
        // value = set). useAD is tri-state: '' = no change, '1'/'0' = force.
        $update = [];
        if ($adstate === '1' || $adstate === '0') {
            $update['useAD'] = (int)$adstate;
        }
        if ($domain !== null) {
            $update['ADDomain'] = $domain;
        }
        if ($ou !== null) {
            $update['ADOU'] = $ou;
        }
        if ($user !== null) {
            $update['ADUser'] = $user;
        }
        if ($pass !== null) {
            $update['ADPass'] = $pass;
        }
        // Only the members the user can reach (#2384). No target means no
        // write.
        $targets = $this->targetHostIDs();
        if (count($update) > 0 && count($targets) > 0) {
            (new HostManager())
                ->update(
                    ['id' => $targets],
                    '',
                    $update
                );
        }

        return $this;
    }
    /**
     * Checks all hosts have the same image associated.
     *
     * @return bool
     */
    public function doMembersHaveUniformImages()
    {
        $test = (new HostManager())
            ->distinct(
                'imageID',
                ['id' => $this->get('hosts')]
            );

        return $test == 1;
    }
    /**
     * Loads hosts in this group.
     *
     * A group with no id has no associations to load, and asking anyway is
     * two pointless queries: `gmGroupID = ''` against groupMembers, then a
     * COUNT of hosts filtered by an empty id list, which matches no host.
     *
     * Not a hypothetical. HostManagement::deployMulti() drives a Group that
     * is deliberately never saved -- it is the carrier for an ad-hoc host
     * selection, so that one multicast session covers the whole selection
     * the way it does for a real group -- and set('hosts', ...) reaches
     * here before the ids it is about to write land.
     *
     * @return void
     */
    protected function loadHosts()
    {
        if (!$this->get('id')) {
            $this->set('hosts', []);

            return;
        }
        $this->_loadHostIds(
            'groupassociation',
            ['groupID' => $this->get('id')],
            'hostID'
        );
        $this->getHostCount();
    }
}
