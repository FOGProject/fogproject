<?php
/**
 * Deletes: single, mass and recycle-bin removal, the cascade, and the destroy events around them.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Assign\CertificateGrants;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\ConstraintViolation;
use FOG\Db\PDODB;
use FOG\Items\BootPin;
use FOG\Items\Bundle;
use FOG\Items\BundleItem;
use FOG\Items\Certificate;
use FOG\Items\Group;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareModel;
use FOG\Items\HardwareModelBundleAssociation;
use FOG\Items\HardwareModelImageAssociation;
use FOG\Items\HardwareModelRule;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\PXEMenuOptions;
use FOG\Items\RecycleBin;
use FOG\Items\RecyclePolicy;
use FOG\Items\RowSnapshot;
use FOG\Items\Setting;
use FOG\Items\Site;
use FOG\Items\SyncPath;
use FOG\Items\TaskState;
use FOG\Managers\HostManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\TaskManager;
use FOG\Util\DebugSshKeys;
use FOG\Util\FirmwareCompliance;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\WebLogo;
use FOG\Util\WimEdition;
use FOG\Webhook\EntityEvents;

/**
 * Deletes: single, mass and recycle-bin removal, the cascade, and the destroy events around them.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteEntityDelete extends FOGBase
{
    /**
     * The membership and permission row classes the last-administrator
     * guard judges (#3346). Their guard reads the ids with
     * _adminRowIds(), which refuses a failed query.
     */
    const ADMIN_ROW_CLASSES = [
        'rolepermission',
        'roleuserassociation',
        'roleusergroupassociation',
        'usergroupmember',
    ];
    /**
     * Recursion depth of deletemass(), so the lockout guard runs once per
     * operation rather than once per cascaded table.
     *
     * @var int
     */
    private static $_deleteDepth = 0;
    /**
     * Set by withFileDelete(): the image or snapin delete it runs also
     * queues the files, held by the Recently Deleted entry (#3158).
     *
     * @var bool
     */
    private static $_queueFiles = false;
    /**
     * Runs an image or snapin delete that also deletes the files (the
     * "remove files" box of the delete). The delete queues them in its own
     * transaction, held by the Recently Deleted entry: they go when the
     * entry is purged or ages out, and a restore keeps them (#3158).
     *
     * @param callable $delete the delete, such as a destroy() call
     *
     * @return mixed what the delete returns
     */
    public static function withFileDelete(callable $delete)
    {
        $before = self::$_queueFiles;
        self::$_queueFiles = true;
        try {
            return $delete();
        } finally {
            self::$_queueFiles = $before;
        }
    }
    /**
     * Refuse deleting a bundle, bundle items, or a bundle grant when that
     * would shed or use the lock on a bundle shared outside the user's
     * sites (#2707).
     *
     * Runs before any write: from the outermost deletemass() for a bundle,
     * and from delete() for the REST delete of a bundle item or a grant.
     * deletemass() does not judge those row classes, because a software or
     * snapin delete removes its bundle items through the cascade map, for a
     * caller whose own delete permission governs. A cascade (depth above 0)
     * never reaches it.
     *
     * A bundle or bundleitem delete is refused when a grantor of the bundle
     * is outside the user's sites. A grant delete is judged by the STORED
     * owner: unlinking an out-of-scope grantor would defeat that lock. A
     * grant on a host or group out of the user's scope is a 404, so the
     * answer does not confirm it exists; a grant on a group in scope with a
     * member outside their sites is a 403 with the unlink refusal.
     *
     * The rows are chosen by the same filter deletemass() deletes by: a
     * mass delete carries its filter in the body, not in $whereItems.
     *
     * @param string $classname  the lowercased class name
     * @param array  $whereItems the filter the rows are chosen by
     * @param string $operator   AND or OR between the filter terms
     *
     * @throws \Exception code 403 or 404, as above
     *
     * @return void
     */
    private static function _assertBundleDeleteInScope(
        $classname,
        $whereItems,
        $operator
    ) {
        if (!in_array(
            $classname,
            [
                'bundle',
                'bundleitem',
                'groupbundleassociation',
                'bundleassociation',
                'hardwaremodelbundleassociation'
            ],
            true
        )) {
            return;
        }
        // A model grant reaches every host of the model, so deleting one is
        // refused to a bounded caller and to one without both edit rights
        // (#3178). The rows are not judged one by one.
        if ('hardwaremodelbundleassociation' === $classname) {
            HardwareModelBundleAssociation::assertChangeable();
            return;
        }
        if (count($whereItems ?: []) < 1) {
            $whereItems = RouteListing::getsearchbody($classname);
        }
        if ('groupbundleassociation' === $classname
            || 'bundleassociation' === $classname
        ) {
            $isGroup = 'groupbundleassociation' === $classname;
            $ownerIDs = (array)Route::getIds(
                $classname,
                $whereItems,
                $isGroup ? 'groupID' : 'hostID',
                $operator,
                'id'
            );
            foreach (array_unique(array_map('intval', $ownerIDs)) as $ownerID) {
                if ($isGroup) {
                    (new Group($ownerID))->assertUnlinkInScope();
                } else {
                    (new Host($ownerID))->assertUnlinkInScope();
                }
            }
            return;
        }
        $bundleIDs = (array)Route::getIds(
            $classname,
            $whereItems,
            'bundle' === $classname ? 'id' : 'bundleID',
            $operator,
            'id'
        );
        foreach (array_unique(array_map('intval', $bundleIDs)) as $bundleID) {
            (new Bundle($bundleID))->assertItemsChangeable();
        }
    }
    /**
     * Refuses a REST delete of a row that references a host or group outside
     * the caller's scope (#2708).
     *
     * A delete is a change, so it follows the edit rules: a row whose stored
     * host (or, one hop away, the host of its job or task) is out of scope
     * gives 404, and a group grant row whose stored group has a member
     * outside the caller's sites gives 403. Called only from delete(), the
     * REST entry, before anything is written. deletemass() does not call it:
     * the in-process callers (the legacy client, a model's destroy(), a
     * group's remove methods) run with no bound user and must not be judged.
     * The row is loaded by its own id and its stored fields are read, with no
     * site-scope fragment. A group scheduled task counts through every member
     * of its group, and a multicast session through every task host in it
     * (_rowHosts()). The host or group object itself is not judged here: its
     * own node is already scope-gated. A caller with no bound is not changed.
     *
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $row       the loaded row the delete takes
     *
     * @throws \Exception 404 for an out-of-scope host or group (#2727), 403
     *                    for a mixed group
     *
     * @return void
     */
    private static function _assertDeleteRowInScope(
        $classname,
        $classVars,
        $row
    ) {
        RouteEntityWrite::_assertReferencesInScope(
            'host',
            RouteTasking::_rowHosts($classname, $classVars, $row)
        );
        // The delete takes the image out of its storage group.
        if ('imageassociation' === $classname) {
            RouteEntityWrite::_assertReferencesInScope('image', [$row->get('imageID')]);
        }
        if (RouteEntityWrite::_isGroupGrantClass($classname)) {
            $groupID = (int)$row->get(Route::GRANT_CLASS_FIELDS[$classname][1]);
            if ($groupID > 0) {
                // A hidden stored group is a 404 before the 403 (#2727).
                $stored = new Group($groupID);
                $stored->assertVisibleInScope();
                $stored->assertGrantInScope();
            }
        }
    }
    /**
     * Deletes an element.
     *
     * @param string $class   The class to work with.
     * @param int    $id      The id of class to remove.
     * @param bool   $isAsked Whether the request asks for this row. False for
     *                        a row that goes with the write of another object
     *                        (V2Members): If-Match then names that object, and
     *                        its own write checked it.
     *
     * @return object|null whatever deletemass() gave back; it is this
     *                     method's own return statement, not a side effect
     */
    public static function delete($class, $id, $isAsked = true)
    {
        $lock = null;
        try {
            $classname = strtolower($class);
            $classVars = RouteRead::_classVars($class);
            $vars = RouteRequest::_requestBody();
            $whereItems = ['id' => $id];
            // If-Match: hold the object lock from before the existence test
            // until the delete is done (see ETag). The finally below frees it.
            $ifMatch = $isAsked ? RouteEntityWrite::_ifMatch() : '';
            if ('' !== $ifMatch) {
                $lock = ETag::lock($classVars['databaseTable'], $id);
            }
            $count = Route::getCount($classname, $whereItems);
            if (!$count) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound($classname)
                );
            }
            if ('' !== $ifMatch) {
                RouteEntityWrite::_requirePrecondition(
                    RouteRead::_newEntity($class, $id),
                    $classname,
                    $ifMatch
                );
            }
            // A delete is a change: the row's stored host or group (#2708).
            // Here and not in deletemass(), which in-process callers reach.
            $entity = RouteRead::_newEntity($class, $id);
            self::_assertDeleteRowInScope(
                $classname,
                $classVars,
                $entity
            );
            // The bundle lock on a bundle item or grant row (#2707). Not the
            // same check as the one above: that one hides another site's
            // stored host or group; this one refuses a change to a bundle a
            // grantor outside the caller's sites holds. Also not in
            // deletemass(), for the same reason.
            if (in_array(
                $classname,
                [
                    'bundleitem',
                    'groupbundleassociation',
                    'bundleassociation',
                    'hardwaremodelbundleassociation'
                ],
                true
            )) {
                self::_assertBundleDeleteInScope($classname, $whereItems, 'AND');
            }
            // A model's image deploys to every machine of the model (#3584),
            // so removing one is refused as adding one is.
            if ('hardwaremodelimageassociation' === $classname) {
                HardwareModelImageAssociation::assertChangeable();
            }
            // Funnel REST single-delete through the shared cascade authority so it
            // runs the same removeItems map and fires DELETEMASS_API for plugins,
            // instead of a bare row delete that orphaned every association.
            if (!$isAsked
                || !in_array($classname, ['imageassociation', 'snapingroupassociation'], true)
                || !StoragePools::canHidePlace()
            ) {
                return self::deletemass($class, $whereItems);
            }
            // An image or a snapin that loses its last storage group goes to
            // the default one (#4165).
            return self::$DB->retryTransaction(static function () use ($class, $classname, $whereItems, $entity) {
                $before = RouteEntityWrite::_places($classname, RouteEntityWrite::_placedItems($entity, $classname));
                $deleted = self::deletemass($class, $whereItems);
                RouteEntityWrite::_assertPlacesSeen($classname, $before);
                return $deleted;
            });
        } catch (\Exception $e) {
            RouteEntityWrite::_rethrowRestart($e);
            // A 404 answers the class's own not-found body, so a row the
            // caller cannot see reads the same as a row that is missing.
            throw RouteProblem::caughtFor($e, $classname);
        } finally {
            ETag::unlock($lock);
        }
    }
    /**
     * Announces each object about to be destroyed.
     *
     * Fired here rather than from Host::destroy()/Image::destroy(), which
     * is where these two events used to live: Route::delete() funnels the
     * REST single-delete straight into deletemass() and deliberately never
     * builds the object, so the override -- and with it the event -- never
     * ran, and a plugin watching for a host being removed simply did not
     * hear about it when the host went out over the API.
     *
     * Called BEFORE the cascade so a listener still sees the row and its
     * associations intact, which is the order destroy() used.
     *
     * Building an object per id is the whole cost of doing this, and
     * deletemass() is the mass path, so it is only paid when a hook is
     * actually registered. With nothing listening the event name is still
     * announced -- that is what records it in the hook catalog, and is
     * unchanged -- just without a payload nobody would read.
     *
     * Refs https://github.com/FOGProject/fogproject/issues/895
     *
     * @param string $classname The lowercased class name.
     * @param array  $itemIDs   The ids about to be deleted.
     *
     * @return void
     */
    private static function _fireDestroyEvents($classname, $itemIDs)
    {
        // Per-object destroy events.
        //
        // DESTROY_HOST and DESTROY_IMAGE used to be fired by
        // Host::destroy()/Image::destroy(), which meant they only ever
        // reached a listener on the UI path: Route::delete() funnels the
        // REST single-delete straight into here and deliberately never
        // builds the object, so the override -- and with it the event --
        // never ran. A plugin watching for a host being removed simply
        // did not hear about it when the host went out over the API.
        //
        // Firing here instead puts the announcement on the one path every
        // delete already shares, so it happens exactly once per object no
        // matter which door the delete came in. It is fired BEFORE the
        // switch below so a listener still sees the row and its
        // associations intact, which is the order destroy() used.
        //
        // Building an object per id is the whole cost of doing this, and
        // deletemass() is the mass path, so it is only paid when a hook is
        // actually registered. With nothing listening the event name is
        // still announced -- that is what records it in the hook catalog,
        // and is unchanged -- just without a payload nobody would read.
        //
        // Refs https://github.com/FOGProject/fogproject/issues/895
        $destroyEvents = [
            'host' => ['DESTROY_HOST', 'Host'],
            'image' => ['DESTROY_IMAGE', 'Image']
        ];
        if (isset($destroyEvents[$classname])) {
            list($destroyEvent, $destroyKey) = $destroyEvents[$classname];
            if (count($itemIDs ?: [])
                && self::$HookManager->hasListeners($destroyEvent)
            ) {
                foreach ((array) $itemIDs as $destroyID) {
                    $destroyObj = self::getClass($classname, $destroyID);
                    self::$HookManager->processEvent(
                        $destroyEvent,
                        [$destroyKey => &$destroyObj]
                    );
                    unset($destroyObj);
                }
            } else {
                self::$HookManager->processEvent($destroyEvent);
            }
        }
    }
    /**
     * The cascade: what else has to go when these ids do.
     *
     * Returns a table => where map that deletemass() re-enters itself with,
     * one entry per dependent table. A class with nothing depending on it
     * returns an empty map, which is the `default:` arm.
     *
     * Pure: it reads, and it changes nothing (#3158). What deleting an image
     * or a snapin does to OTHER rows is _preDeleteEffectsFor(), which the
     * delete runs after Recently Deleted has its copy.
     *
     * ADR 0031 is gradually moving this into the schema as declared foreign
     * keys. Until every group in that series lands, this map is still what
     * does it.
     *
     * @param string $classname The lowercased class name.
     * @param array  $itemIDs   The ids about to be deleted.
     *
     * @return array table => where map
     */
    private static function _cascadeMapFor($classname, $itemIDs)
    {
        switch ($classname) {
            case 'macaddressassociation':
            case 'sitehostmember':
                if ($itemIDs) {
                    \FOG\Items\Host::assertRegularAssignments(
                        Route::getIds($classname, ['id' => $itemIDs], 'hostID')
                    );
                }
                return [];
            case 'host':
                \FOG\Items\Host::assertRegularAssignments((array)$itemIDs);
                $snapinjobIDs = ['jobID' => Route::getIds('snapinjob', ['hostID' => $itemIDs])];
                $findWhere = ['hostID' => $itemIDs];
                $removeItems = [
                    'nodefailure' => $findWhere,
                    'snapintask' => $snapinjobIDs,
                    'snapinjob' => $findWhere,
                    'task' => $findWhere,
                    // stGroupHostID holds a group ID when stIsGroup is 1,
                    // so match host schedules only. Without the filter,
                    // deleting host N deleted group N's schedules (#3206).
                    'scheduledtask' => $findWhere + ['isGroupTask' => 0],
                    'hostautologout' => $findWhere,
                    'groupassociation' => $findWhere,
                    'snapinassociation' => $findWhere,
                    'printerassociation' => $findWhere,
                    'moduleassociation' => $findWhere,
                    'inventory' => $findWhere,
                    'macaddressassociation' => $findWhere,
                    'powermanagement' => $findWhere,
                    // Network Discovery rows (#2546). Neither table has a
                    // foreign key in effect, so they outlived the host.
                    'hostnetworkneighbor' => $findWhere,
                    'hostnetworkconnection' => $findWhere,
                    // The bundles the host grants (#2707).
                    'bundleassociation' => $findWhere,
                    // The client certificates it grants (#4440).
                    'certificateassociation' => $findWhere,
                    'certificatestatus' => $findWhere
                ];
                break;
            case 'group':
                $findWhere = ['groupID' => $itemIDs];
                $removeItems = [
                    'groupassociation' => $findWhere,
                    // The bundles the group grants (#2707).
                    'groupbundleassociation' => $findWhere,
                    // The client certificates the group grants (#4440).
                    'groupcertificateassociation' => $findWhere,
                    // The group's own schedules. stGroupHostID holds a host
                    // ID when stIsGroup is 0, so match group schedules only,
                    // or deleting group N would delete host N's (#3208).
                    'scheduledtask' => ['hostID' => $itemIDs, 'isGroupTask' => 1]
                ];
                break;
            case 'image':
                $removeItems = [
                    'imageassociation' => ['imageID' => $itemIDs],
                    // The hardware models that deploy it (#3584).
                    'hardwaremodelimageassociation' => ['imageID' => $itemIDs]
                ];
                break;
            case 'certificate':
                // A certificate's grants and its items in bundles (#4440).
                $findWhere = ['certificateID' => $itemIDs];
                $removeItems = [
                    'certificateassociation' => $findWhere,
                    'groupcertificateassociation' => $findWhere,
                    // What hosts reported for it.
                    'certificatestatus' => $findWhere,
                    'bundleitem' =>['itemID' => $itemIDs, 'type' => BundleItem::TYPE_CERTIFICATE]
                ];
                break;
            case 'module':
                $findWhere = ['moduleID' => $itemIDs];
                $removeItems = [
                    'moduleassociation' => $findWhere
                ];
                break;
            case 'printer':
                $findWhere = ['printerID' => $itemIDs];
                $removeItems = [
                    'printerassociation' => $findWhere,
                    'groupprinterassociation' => $findWhere,
                    // Its items in bundles (#2707). The type filter keeps
                    // software 5 and snapin 5 apart: biItemID has no FK.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_PRINTER]
                ];
                break;
            case 'software':
                // Design 0003: an entry's assignments, grants and the
                // status rows hosts reported for it go with it. No tasks
                // to cancel; software is state, not a job.
                $findWhere = ['softwareID' => $itemIDs];
                $removeItems = [
                    'softwareassociation' => $findWhere,
                    'groupsoftwareassociation' => $findWhere,
                    'softwarestatus' => $findWhere,
                    // Its items in bundles (#2707), by type: see printer.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_SOFTWARE]
                ];
                break;
                // hardwaremodel and hardwaremanufacturer (#2651) have no case
                // here. Their rules and aliases go with them through the
                // foreign keys (ON DELETE CASCADE), in the same statement as
                // the parent row; deletemass() sweeps any left over after the
                // delete lands, for a server without those keys. A separate
                // delete first would leave them gone when the parent delete
                // then fails.
            case 'bundle':
                // A bundle's items and every grant of it (#2707).
                $findWhere = ['bundleID' => $itemIDs];
                $removeItems = [
                    'bundleitem' => $findWhere,
                    'groupbundleassociation' => $findWhere,
                    'bundleassociation' => $findWhere,
                    // The hardware models that grant it (#3178).
                    'hardwaremodelbundleassociation' => $findWhere
                ];
                break;
            case 'regprofile':
                // The menu entry a profile owns goes with it (#2201), on
                // every delete path: the REST delete and the model
                // destroy() both reach deletemass(). Only the ids the
                // profiles hold in rpMenuID; with none there is no entry to
                // delete.
                $menuIDs = array_values(
                    array_filter(
                        (array)Route::getIds(
                            'regprofile',
                            ['id' => $itemIDs],
                            'menuID'
                        )
                    )
                );
                $removeItems = (
                    count($menuIDs) ?
                    ['pxemenuoptions' => ['id' => $menuIDs]] :
                    []
                );
                break;
            case 'snapin':
                // Its snapintask rows are not here: _preDeleteEffectsFor()
                // deletes them before this map runs, and cancels the jobs
                // they leave empty.
                $findWhere = ['snapinID' => $itemIDs];
                $removeItems = [
                    'snapinassociation' => $findWhere,
                    'snapingroupassociation' => $findWhere,
                    // Its items in bundles (#2707), by type: see printer.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_SNAPIN]
                ];
                break;
            case 'syncpath':
                // Its storage group links (#3158). The foreign key cascades
                // them too; the entry keeps a server without that key clean,
                // which SyncPath::destroy() used to do for the UI path only.
                $removeItems = [
                    'syncpathassociation' => ['syncpathID' => $itemIDs]
                ];
                break;
            case 'user':
                $findWhere = ['userID' => $itemIDs];
                $removeItems = [
                    'roleuserassociation' => $findWhere,
                    'usergroupmember' => $findWhere,
                    // A token outlives its owner as a WORKING credential
                    // if this is missed, which is why it is in this map:
                    // the REST delete and the model destroy() both reach
                    // deletemass(). That split is what left orphans before
                    // (the snapintask case of #885), and an orphaned API
                    // token is a live way in belonging to an account that
                    // no longer exists.
                    //
                    // APIToken::lookup() also refuses a token whose
                    // owner will not load, so a future miss here fails
                    // closed rather than authenticating as nobody. Both,
                    // deliberately: this is the fix and that is the net.
                    'apitoken' => $findWhere,
                    // ADR 0054 D6: a client is bound to this user and goes
                    // with the account. The tokens it issued go with it
                    // (apiTokens.atClientID, ON DELETE CASCADE), and
                    // APIToken::lookup() refuses one whose client is gone.
                    'oauthclient' => $findWhere
                ];
                break;
            case 'role':
                $findWhere = ['roleID' => $itemIDs];
                $removeItems = [
                    'rolepermission' => $findWhere,
                    'roleuserassociation' => $findWhere,
                    'roleusergroupassociation' => $findWhere
                ];
                break;
            case 'usergroup':
                $findWhere = ['usergroupID' => $itemIDs];
                $removeItems = [
                    'usergroupmember' => $findWhere,
                    'roleusergroupassociation' => $findWhere
                ];
                break;
            case 'site':
                \FOG\Items\Host::assertSitesWithoutMaintenance((array)$itemIDs);
                // Deleting a site clears its four membership lists.
                // The CATCH-ALL site may be deleted, but only by an
                // unrestricted user: deleting it clears the flag, and
                // deletemass() refuses the call for anyone else
                // (Site::assertCatchAllDeletable()). What it costs is
                // real -- every user who relied on it for blanket
                // access falls back to their own sites, and a user
                // with none then sees nothing. It is audited.
                $findWhere = ['siteID' => $itemIDs];
                $removeItems = [
                    'sitehostmember' => $findWhere,
                    'siteusermember' => $findWhere,
                    'sitegroupmember' => $findWhere,
                    'siteusergroupmember' => $findWhere,
                    // ...and the two grant lists. A grant naming a
                    // site that no longer exists would keep putting
                    // its holders "in scope" for an id that resolves
                    // to nothing, which reads as deny-all.
                    'siterolegrant' => $findWhere,
                    'siteusergroupgrant' => $findWhere
                ];
                break;
            case 'storagegroup':
                // The records of file deletions that ended (#3727). One that
                // must still run stays, and its RESTRICT key refuses the
                // delete: the files are on the nodes of this group.
                $removeItems = [
                    'filedeletequeue' => [
                        'storagegroupID' => $itemIDs,
                        'stateID' => TaskState::getTerminalStates()
                    ]
                ];
                break;
            default:
                $removeItems = [];
        }

        return $removeItems;
    }
    /**
     * What deleting an image or a snapin does to rows that are NOT deleted
     * with it (#3158).
     *
     * Split from the cascade map so the map is a pure description. The
     * delete runs this after Recently Deleted has its copy and before the
     * dependent rows go: the copy sees the rows as they were, and the
     * snapin's job counts below see the tasks already removed.
     *
     * @param string $classname The lowercased class name.
     * @param array  $itemIDs   The ids about to be deleted.
     *
     * @return void
     */
    private static function _preDeleteEffectsFor($classname, $itemIDs)
    {
        switch ($classname) {
            case 'image':
                $findWhere = ['imageID' => $itemIDs];
                (new HostManager())->update(
                    $findWhere,
                    '',
                    // NULL, not 0 -- see schema step 386.
                    ['imageID' => null]
                );
                // Cancel the tasks that were still going to use it.
                //
                // A queued or in-progress task pointing at an image that
                // no longer exists can never finish: TaskingElement
                // cannot build the Image, so the host is turned away at
                // check-in and the task sits in Active Tasks forever.
                // Worse, it is unreadable while it sits there -- the
                // list renders from buildQuery()'s LEFT OUTER JOINs, so
                // the dead imageID yields NULL for every image column
                // and the row shows "() -" with no name to act on.
                // Reported as "null tasks" in forum topics 18228/18230.
                //
                // Canceled rather than added to the cascade map, which
                // is where the host case puts its tasks. Deleting a host
                // takes its history with it because the subject of that
                // history is gone; deleting an image does not -- the
                // HOSTS survive, and their finished tasks are still
                // their imaging record. Only the live ones are stuck.
                //
                // TaskManager::cancel() rather than a state update: it
                // is what already reissues the host token, unwinds any
                // multicast session behind the task and records the
                // state change in the task log.
                //
                // The task of an edition (#3571) names the edition in
                // wimEditionID, and the image that holds the file in imageID.
                $activeStates = self::fastmerge(
                    (array)self::getQueuedStates(),
                    (array)self::getProgressState()
                );
                $activeImageTaskIDs = array_values(array_unique(self::fastmerge(
                    Route::getIds('task', ['imageID' => $itemIDs, 'stateID' => $activeStates]),
                    Route::getIds('task', ['wimEditionID' => $itemIDs, 'stateID' => $activeStates])
                )));
                if (count($activeImageTaskIDs ?: [])) {
                    if (self::$DB->hasActiveTransaction()) {
                        Host::lockRows(Route::getIds('task', ['id' => $activeImageTaskIDs], 'hostID'));
                    }
                    (new TaskManager())
                        ->cancel($activeImageTaskIDs);
                }
                // Boot PINs for the image (#2213): revoked here, while the
                // image row still exists for the audit label. Redemption
                // refuses a deleted image anyway; this keeps the PIN from
                // looking active and from opening a reused image id.
                BootPin::revokeForImages((array)$itemIDs);
                break;
            case 'snapin':
                $findWhere = ['snapinID' => $itemIDs];
                $snapinjobIDs = Route::getIds(
                    'snapintask',
                    $findWhere,
                    'jobID'
                );
                // Drop this snapin's tasks HERE, before the cascade map runs,
                // and not by adding 'snapintask' to that map.
                //
                // Two things depend on it, and both were broken:
                //
                //  - a snapin deleted over the REST path left its
                //    snapintask rows behind pointing at a snapin that no
                //    longer exists, while the UI path deleted them in
                //    Snapin::destroy(). Both paths reach this now.
                //  - The loop below cancels any queued job this snapin was
                //    the last remaining task of, which it decides by
                //    counting the tasks still on each job. With those tasks
                //    still present every count came back non-zero, every
                //    job hit the `continue`, and the cancel was unreachable
                //    -- the job stayed queued forever against a deleted
                //    snapin. Deleting first is what makes the count mean
                //    "anything OTHER than what we just removed", which is
                //    the order Snapin::destroy() already used.
                //
                // Refs https://github.com/FOGProject/fogproject/issues/885
                self::deletemass('snapintask', $findWhere);
                $queuedStates = self::getQueuedStates();
                $queuedStates[] = self::getProgressState();
                $snapinjobIDs = Route::getIds(
                    'snapinjob',
                    [
                        'id' => $snapinjobIDs,
                        'stateID' => $queuedStates
                    ]
                );
                $sjIDs = [];
                foreach ((array)$snapinjobIDs as &$sjID) {
                    $jobCount = Route::getCount(
                        'snapintask',
                        ['jobID' => $sjID]
                    );
                    if ($jobCount) {
                        continue;
                    }
                    $sjIDs[] = $sjID;
                    unset($sjID);
                }
                if (count($sjIDs ?: [])) {
                    (new SnapinJobManager())->cancel($sjIDs);
                }
                break;
        }
    }
    /**
     * Adds the site membership and grant rows these ids leave behind.
     *
     * Appended to the cascade map rather than repeated across six of its
     * arms, and before DELETEMASS_API so a listener still sees the full map.
     *
     * @param array  $removeItems The cascade map so far.
     * @param string $classname   The lowercased class name.
     * @param array  $itemIDs     The ids about to be deleted.
     *
     * @return array the map, with the site cleanup in it
     */
    private static function _withSiteCleanup($removeItems, $classname, $itemIDs)
    {
        // Core site membership cleanup. Added after the switch rather
        // than repeated across four of its cases, and before
        // DELETEMASS_API so a listener still sees the full map.
        //
        // A leftover membership row is not merely untidy: if the id it
        // names is ever handed to a different object, the row silently
        // puts that object into a site nobody put it in.
        //
        // The mechanism this comment used to name -- "InnoDB recomputes
        // AUTO_INCREMENT as MAX(id)+1 on restart" -- is NOT true of the
        // servers FOG runs on today, and was measured rather than
        // reasoned about while surveying for ADR 0031: MariaDB 10.5.29
        // and 11.8.8 both keep the counter across a clean restart and a
        // SIGKILL. MariaDB has persisted it since 10.2.4 and MySQL since
        // 8.0. The hazard is real anyway and does not depend on that
        // path: MySQL 5.7 and older do recompute, and a table rebuilt
        // from a dump takes its counter from the rows it was given, so
        // ids above the surviving maximum come back after a restore.
        // The row is wrong the moment its object is gone, whichever
        // server is underneath.
        //
        // ADR 0031 makes this cleanup a property of the schema instead
        // of a thing this function has to remember -- but the site
        // tables are group 2 of that series and are not constrained
        // yet, so this code is still what does it.
        $siteMemberTables = [
            'host' => 'sitehostmember',
            'user' => 'siteusermember',
            'group' => 'sitegroupmember',
            'usergroup' => 'siteusergroupmember'
        ];
        if (isset($siteMemberTables[$classname])) {
            $removeItems[$siteMemberTables[$classname]] = [
                $classname . 'ID' => $itemIDs
            ];
        }

        // The grant side of the same cleanup, and the same id-reuse
        // hazard with a sharper edge: a grant row left behind by a
        // deleted role can later put every holder of an unrelated NEW
        // role into the site the old one granted. Membership leaks one
        // object into a site; a stale grant leaks a whole population.
        //
        // Its own map rather than an entry in the one above because
        // that one derives the column as "{$classname}ID", and these
        // columns are grantroleID and grantusergroupID -- the "grant"
        // prefix being what keeps them distinct from the membership
        // sense of the same two ids.
        $siteGrantTables = [
            'role' => ['siterolegrant', 'grantroleID'],
            'usergroup' => ['siteusergroupgrant', 'grantusergroupID']
        ];
        if (isset($siteGrantTables[$classname])) {
            list($grantTable, $grantCol) = $siteGrantTables[$classname];
            $removeItems[$grantTable] = [$grantCol => $itemIDs];
        }

        return $removeItems;
    }
    /**
     * The 409 text for an image or storage node delete that an open deploy
     * source refuses (#3129).
     *
     * The text names the task or multicast session only when the caller
     * can see every host it runs on. The hosts come from
     * RouteTasking::rowHostIDs(), the resolver a write on a task or a
     * session uses: a task names its host, and a session names the host of
     * every task in it. The scope is Authorization::scopedObjectIDs('host'),
     * as Group::assertDeleteInScope() reads it (#2713). A caller with no
     * bound (null) sees the ID. A bounded caller sees the generic text when
     * a host is outside their sites, and also when no host can be shown:
     * a task with no host, or a session with no task host
     * (Route::UNPROVABLE_HOST). The delete is refused in every case.
     *
     * @param array  $owner     the open source: idsOwnerType, idsOwnerID
     * @param string $classname image or storagenode
     *
     * @return string
     */
    private static function _openDeploymentMessage(array $owner, $classname)
    {
        $isSession = 'session' === $owner['idsOwnerType'];
        $ownerID = (int)$owner['idsOwnerID'];
        $scope = Authorization::scopedObjectIDs('host');
        if (null !== $scope) {
            $hosts = RouteTasking::rowHostIDs(
                $isSession ? 'multicastsession' : 'task',
                [$ownerID]
            );
            if (count($hosts) < 1
                || count(array_diff($hosts, array_map('intval', (array)$scope))) > 0
            ) {
                return 'storagenode' === $classname
                    ? _('A deployment outside your sites uses this storage node.')
                    : _('A deployment outside your sites uses this image.');
            }
        }
        $message = $isSession
            ? _('Multicast session %d is using an archived generation.')
            : _('Task %d is using an archived generation.');
        return sprintf($message, $ownerID);
    }
    /**
     * The 409 for a foreign key refusal of a DELETE: the sentence that
     * names what still refers to the record.
     *
     * @param string $error the server's refusal text
     * @param string $table the table of the deleted rows
     *
     * @return \Exception
     */
    private static function _refusal($error, $table)
    {
        $explained = ConstraintViolation::explain($error, ConstraintViolation::label($table));
        if (null === $explained) {
            // A constraint of a plugin, or one made by hand. The text of
            // the driver names the tables, so it goes to the log.
            Problem::logInternal(self::stripQueryDebug($error), 'delete refused');
            $explained = _('Cannot delete this record because another record still refers to it. Reassign or remove it first.');
        }
        return new \Exception($explained, HTTPResponseCodes::HTTP_CONFLICT);
    }
    /**
     * Issues the DELETE itself, and turns a refusal into a 409.
     *
     * @param array  $classVars  The class's reflected variables.
     * @param array  $whereItems The filter the rows are chosen by.
     * @param string $operator   AND or OR between the filter terms.
     * @param string $orderby    The order the filter is applied in.
     * @param array  $preRead    What _eventPreRead() or _eventPreReadIds()
     *                           answered before the cascade.
     *
     * @return object the query result
     */
    private static function _deleteRows(
        $classVars,
        $whereItems,
        $operator,
        $orderby,
        array $preRead
    ) {
        // #3216: a host, an image or a snapin sends `*.deleted`. This raw
        // DELETE is the one place every route to it passes (Host::destroy(),
        // Image::destroy(), Snapin::destroy(), the REST delete and the
        // archive arm). Each caller reads the ids and the audience before
        // its cascade, because the cascade removes the site membership the
        // audience depends on.
        list($eventKey, $eventIDs, $audience) = $preRead;
        $sql = 'DELETE FROM `'
            . $classVars['databaseTable']
            . '`';

        $sqlResult = RouteQuery::_buildSql(
            $sql,
            $classVars,
            $whereItems,
            false,
            $operator,
            $orderby
        );

        try {
            $result = self::$DB->query(
                $sqlResult['sql'],
                [],
                $sqlResult['params']
            );
        } catch (\PDOException $e) {
            // Inside a transaction (the archive arm) PDODB throws instead.
            // A foreign key refusal is the same 409 as below, not an
            // internal error: a storage group that still has a node (#3158).
            if (!ConstraintViolation::isRefusal($e->getMessage())) {
                throw $e;
            }
            throw self::_refusal($e->getMessage(), $classVars['databaseTable']);
        }
        // A rejected DELETE is swallowed by PDODB -- it records the
        // failure on ->error and returns ITSELF, which is truthy. This
        // arm used to `return` that object directly, so a delete the
        // server refused answered 200 with the row still there, and the
        // UI drew a success toast over it. Unreachable until ADR 0031
        // gave the database something to refuse with; reachable now.
        //
        // 409, not the default 406: the request was well formed and the
        // caller may legitimately retry it once whatever is referring to
        // the record is gone. RouteProblem::caught() honors a 4xx/5xx code on
        // the exception and falls back to 406 otherwise.
        //
        // The status keys off isRefusal(), NOT off whether explain()
        // found words for it -- those are separate questions. A refusal
        // naming a constraint the map does not describe is still a
        // conflict and still retryable; only its wording degrades. Any
        // OTHER error here (a lock timeout, a lost connection) is not a
        // conflict and correctly falls through to 406.
        if (self::$DB->error) {
            $error = (string)self::$DB->error;
            // ADR 0049 rule 5: anything that is not a refusal is the
            // database failing, not the client's request. Its driver text
            // never reaches the body. RouteProblem::caught() logs a PDOException with
            // the request id and answers the generic sentence.
            if (!ConstraintViolation::isRefusal($error)) {
                throw new \PDOException(self::stripQueryDebug($error));
            }
            throw self::_refusal($error, $classVars['databaseTable']);
        }

        if (null !== $eventKey && [] !== $eventIDs) {
            EntityEvents::deleted($eventKey, $eventIDs, $audience);
        }

        // The query result, not self::$DB -- they are the same object,
        // PDODB::query() returning $this, but returning what the call
        // gave back keeps this arm's value identical to what it was
        // before the check above was added.
        return $result;
    }
    /**
     * Refuses to delete a host whose directory operation may have changed the
     * computer or its account, or whose state is unreadable. An operator
     * clears it first on the host's Active Directory tab.
     *
     * @param string $classname lower-case class being deleted
     * @param array  $itemIDs   ids being deleted
     *
     * @throws \Exception 409 when a host is protected
     *
     * @return void
     */
    private static function _assertNoDirectoryReview($classname, array $itemIDs)
    {
        if (!in_array($classname, ['host', 'hostdirectory'], true) || !$itemIDs) {
            return;
        }
        $hostIDs = array_map('intval', $itemIDs);
        if ('hostdirectory' === $classname) {
            $marks = implode(',', array_fill(0, count($hostIDs), '?'));
            $q = self::$DB->link()->prepare(
                'SELECT hdHostID FROM hostDirectory WHERE hdID IN (' . $marks . ')'
            );
            $q->execute($hostIDs);
            $hostIDs = array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN));
            $q->closeCursor();
        }
        $protected = \FOG\Agent\DirectoryRejoin::protectedHosts($hostIDs);
        if (!$protected) {
            return;
        }
        $q = self::$DB->link()->prepare(
            'SELECT hostName FROM hosts WHERE hostID = ?'
        );
        $q->execute([(int)$protected[0]]);
        $name = (string)$q->fetchColumn();
        $q->closeCursor();
        throw new \Exception(
            sprintf(
                _('Host %s has a directory operation in progress or awaiting review. Clear it on the Active Directory tab before deleting.'),
                $name
            ),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * The ids a membership or permission row delete removes, for the
     * last-administrator guard (#3346).
     *
     * The same filter as the DELETE in _deleteRows(), with no caller
     * scope, so the guard judges the rows the DELETE takes. A query that
     * fails refuses the delete; a query that matches nothing answers [].
     *
     * @param array  $classVars  The class's variables.
     * @param array  $whereItems The filter the DELETE uses.
     * @param string $operator   The operator for the SQL.
     *
     * @throws \Exception When the query fails.
     *
     * @return int[]
     */
    private static function _adminRowIds($classVars, $whereItems, $operator)
    {
        $table = $classVars['databaseTable'];
        $key = $classVars['databaseFields']['id'];
        $selection = RouteQuery::_buildSql(
            'SELECT `' . $key . '` FROM `' . $table . '`',
            $classVars,
            $whereItems,
            false,
            $operator,
            'id'
        );
        // Inside an outer transaction a plain read sees its snapshot, and
        // would miss a row another request committed meanwhile (#3351).
        $db = self::$DB->query(
            Authorization::guardSql($selection['sql']),
            [],
            $selection['params']
        );
        // A refused statement sets ->error, and fetch_all on it can still
        // hand back an empty array: check the query, not only the rows.
        if ($db->error) {
            Authorization::refuseGuardUnreadable($table);
        }
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows)) {
            Authorization::refuseGuardUnreadable($table);
        }
        return array_map('intval', array_column($rows, $key));
    }
    /**
     * The guards that judge the ids a top-level delete removes (#3158).
     *
     * Both arms of deletemass() call this: the plain arm with the ids it
     * resolved, the archive arm with the ids it locked. A model destroy()
     * reaches deletemass() too, so a guard here holds on every path.
     *
     * Fails closed: a guarded class with a filter that names something,
     * and no id to judge, is refused. An empty list would pass every guard
     * below, and the DELETE that follows matches by the filter.
     *
     * @param string $classname The lowercased class name.
     * @param array  $ids       The ids the delete removes.
     * @param bool   $filtered  Whether the delete has a filter.
     *
     * @throws \Exception When a guard refuses the delete.
     *
     * @return void
     */
    private static function _assertDeleteGuards($classname, array $ids, $filtered)
    {
        // Lockout guard. Before the list below, because it also judges a role
        // membership, a group membership and a permission row, and those have
        // no entry there: a delete that matches none of them is not an error
        // (#3346). It ignores every class it has no rule for.
        Authorization::assertAdminRemainsAfterDelete($classname, $ids);
        if ('storagegroup' === $classname) {
            StoragePools::assertGroupsDeletable($ids);
        }
        // One list: a class whose delete is refused when it matches nothing,
        // and the guard of its own, if it has one.
        $guards = [
            'user' => null,
            'role' => null,
            'usergroup' => null,
            // A bounded caller cannot delete a model that grants bundles
            // (#3178) or holds images (#3584): both go with it.
            'hardwaremodel' => static function (array $ids) {
                HardwareModelBundleAssociation::assertModelsDeletable($ids);
                HardwareModelImageAssociation::assertModelsDeletable($ids);
                FirmwareCompliance::assertModelsDeletable($ids);
            },
            // A rule that still names the manufacturer refuses the delete
            // with a 409 that counts them (#2651). The foreign key is
            // RESTRICT, so it would refuse too, with no count.
            'hardwaremanufacturer' => [HardwareManufacturer::class, 'assertNoRulesLeft'],
            'syncpath' => [SyncPath::class, 'assertNoneBuiltIn'],
            // A bounded caller cannot delete a group that reaches a host
            // outside their sites (#2713). The archive arm judges the ids it
            // locked, so a member added after the request was read counts.
            'group' => [Group::class, 'assertDeleteInScope'],
            // A bounded caller cannot delete a certificate that a host or a
            // group outside their sites gets, as for a printer (#4440).
            'certificate' => [Certificate::class, 'assertDeleteInScope'],
            'image' => static function (array $ids) {
                // An image that FOG changes to the other engine stays (#3643).
                Image::assertNoneChanging($ids);
                // So does an image that FOG moves to another pool (#3128).
                Image::assertNoneMoving($ids);
                self::assertNoneProtected('image', $ids);
                // An image that holds the WIM file of others stays (#3571),
                // unless this delete removes those too (#3730). The foreign
                // key refuses it too, with no count.
                WimEdition::assertNoEditions($ids);
                // A bounded caller cannot delete an image that a host
                // outside their sites uses (#3299): the cascade clears
                // hostImage on every host and cancels its tasks and boot
                // PINs. On the ids the delete removes, as for the group.
                Image::assertDeleteInScope($ids);
            },
            'snapin' => static function (array $ids) {
                self::assertNoneProtected('snapin', $ids);
            },
        ];
        // The four membership and permission row classes have the lockout
        // guard and no entry here (#3346). A filter that matches none of
        // their rows deletes nothing, so it cannot remove an administrator,
        // and it keeps its success.
        $listed = array_key_exists($classname, $guards);
        if (!$listed
            && !in_array($classname, Authorization::ADMIN_GUARD_CLASSES, true)
        ) {
            return;
        }
        $ids = array_values(
            array_unique(array_filter(array_map('intval', $ids)))
        );
        if ($listed && $filtered && !$ids) {
            throw new \Exception(
                _('Nothing you can delete matches the request.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        if ($listed && null !== $guards[$classname]) {
            call_user_func($guards[$classname], $ids);
        }
    }
    /**
     * Refuses to delete a protected image or snapin.
     *
     * deletemass() calls it for every delete of either class, and the list
     * delete calls it before it queues the files, so a refused delete never
     * leaves its files queued.
     *
     * @param string $classname The lowercased class name.
     * @param array  $ids       The ids about to be deleted.
     *
     * @throws \Exception 409 when one of them is protected.
     *
     * @return void
     */
    public static function assertNoneProtected($classname, array $ids)
    {
        $classname = strtolower((string)$classname);
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !in_array($classname, ['image', 'snapin'], true)) {
            return;
        }
        // Not getIds(): it is narrowed to the caller's scope, and the
        // DELETE is not.
        $vars = RouteRead::_classVars($classname);
        $selection = RouteQuery::_buildSql(
            'SELECT * FROM `' . $vars['databaseTable'] . '`',
            $vars,
            ['id' => $ids, 'protected' => 1],
            false,
            'AND',
            'id'
        );
        $rows = RowSnapshot::rows($selection['sql'], $selection['params']);
        if (!$rows) {
            return;
        }
        throw new \Exception(
            _('Unable to remove protected items') . ': '
            . (string)($rows[0][$vars['databaseFields']['name']] ?? ''),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * The hosts a hardware model delete releases (#2651), read while the
     * model id is still on them.
     *
     * The pinned hosts go back to automatic. #3216: every host that holds
     * the model gets its host.updated after the foreign key clears it.
     *
     * @param string $classname The lowercased class name.
     * @param array  $ids       The ids about to be deleted.
     *
     * @return array [pinned host ids, model host ids]
     */
    private static function _modelHostsBefore($classname, array $ids)
    {
        if ('hardwaremodel' !== $classname || !$ids) {
            return [[], []];
        }
        return [
            HardwareModel::pinnedHostIDs($ids),
            HardwareModel::modelHostIDs($ids)
        ];
    }
    /**
     * What a top-level delete does once its DELETE has landed.
     *
     * _deleteRows() throws when the DELETE fails, so none of this runs for
     * a delete that did not happen.
     *
     * @param string     $classname       The lowercased class name.
     * @param array      $heldHosts       What _modelHostsBefore() read.
     * @param array|null $catchAllDeleted The catch-all site this delete
     *                                    removed, or null.
     * @param array      $ids             The ids the delete removed.
     *
     * @return void
     */
    private static function _afterDelete($classname, array $heldHosts, $catchAllDeleted, array $ids)
    {
        list($pinnedHosts, $modelHosts) = $heldHosts;
        if (count($pinnedHosts) || count($modelHosts)) {
            HardwareModel::releaseHosts($pinnedHosts, $modelHosts);
        }
        // The rules and aliases left behind on a server without the
        // cascade keys (#2651); with the keys there is nothing to sweep.
        if ('hardwaremodel' === $classname) {
            HardwareModel::dropOrphanRules($ids);
        } elseif ('hardwaremanufacturer' === $classname) {
            HardwareManufacturer::dropOrphanAliases($ids);
        }
        // Both take rules out of the list (#3829).
        if (in_array($classname, ['hardwaremodel', 'hardwaremodelrule'], true)) {
            HardwareModelRule::settleOrder();
        }
        if (null !== $catchAllDeleted) {
            Site::auditCatchAllDeleted($catchAllDeleted);
        }
    }
    /**
     * Delete items in mass.
     *
     * Four phases, in order: announce what is going, work out what else has
     * to go with it, hand that map to a plugin, then delete. The cascade
     * re-enters this function once per dependent table, which is what
     * $_deleteDepth is counting.
     *
     * @param string $class      The class we're to remove items.
     * @param array  $whereItems The items we're removing.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    The order the filter is applied in.
     *
     * @param bool   $archiveTopLevel false only for internal rollback cleanup.
     *
     * @throws RouteProblem when the delete is refused or fails.
     *
     * @return object|null the query result
     */
    public static function deletemass(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name',
        $archiveTopLevel = true
    ) {
        // Set when this call deletes the catch-all site, so the ALLOWED
        // audit row is written only once the delete has landed.
        $catchAllDeleted = null;
        // The printers a failed archive delete was about, for its History row.
        $failedPrinters = [];
        // The certificate grants that this delete removes (#4440).
        $certificateGrants = [];
        $entered = false;
        // Set when this call holds the last-administrator guard lock. A site
        // delete holds it too: Site::assertCatchAllDeletable() counts the
        // sites that remain, so two deletes must not count each other's.
        $adminLocked = false;
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            if (empty($orderby)) {
                $orderby = 'name';
            }
            $data = [];
            $classname = strtolower($class);
            $classVars = RouteRead::_classVars($class);
            // #3346: the lockout guard and the DELETE it judges run under one
            // named lock, on both arms, so two deletes of the last two
            // administrators cannot each see the other one. Taken before the
            // ids are read, and before the archive transaction opens;
            // released in the finally below. A site at every depth, as for
            // the last-site check below; a nested lock only counts.
            if ('site' === $classname
                || (self::$_deleteDepth < 1
                && in_array($classname, Authorization::ADMIN_GUARD_CLASSES, true))
            ) {
                Authorization::lockAdminGuard();
                $adminLocked = true;
            }
            // The archive is for top-level object deletions. A dependent
            // cleanup joins its caller's work and does not create its own entry.
            $archive = $archiveTopLevel && self::$_deleteDepth === 0 && isset(RecycleBin::types()[$classname]);
            if ('site' === $classname && !$archive && !self::$DB->hasActiveTransaction()) {
                // #3377: the catch-all check and the DELETE see the same
                // locked rows. The archive arm has its own transaction; this
                // is a cascade of a class that is not archived.
                return self::$DB->transaction(
                    static function () use ($class, $whereItems, $operator, $orderby, $archiveTopLevel) {
                        return self::deletemass($class, $whereItems, $operator, $orderby, $archiveTopLevel);
                    }
                );
            }
            $archivePrinters = $archive && 'printer' === $classname;
            // Only the top-level delete of a type that holds files queues
            // them; the cascade below never does.
            $holdFiles = $archive && self::$_queueFiles && isset(RecyclePolicy::HELD_FILES[$classname]);
            $vars = RouteRequest::_requestBody();

            // getIds(), not ids()+getData(): the payload carries a `data`
            // envelope now, and decoding it whole leaves $itemIDs holding
            // the envelope rather than the ids -- which every cascade below
            // then uses as a WHERE value.
            if ('setting' === $classname) {
                // Match the filter and operator that the DELETE will use.
                $whereItems = $whereItems ?: RouteListing::getsearchbody($classname);
                $itemIDs = Route::getIds($classname, $whereItems, 'id', $operator, $orderby);
            } else {
                $itemIDs = $archive ? [] : Route::getIds($classname, $whereItems);
            }
            // Lockout guard. Only at the outermost call: the cascade below
            // re-enters deletemass() for each dependent table, and those
            // intermediate states are part of one operation that has
            // already been judged as a whole -- checking them individually
            // would refuse deletes that are actually fine.
            if (self::$_deleteDepth < 1) {
                // The archive arm has no ids yet. It runs these guards in its
                // transaction, on the ids it locks (#3158).
                if (!$archive) {
                    $guardIDs = (array)$itemIDs;
                    // #3346: a membership or permission row class has no
                    // 404 for a filter that matches nothing, so the guard
                    // must not read a failed query as "nothing". getIds()
                    // turns one into []; this read refuses it.
                    if (in_array($classname, self::ADMIN_ROW_CLASSES, true)) {
                        $guardIDs = self::_adminRowIds(
                            $classVars,
                            $whereItems ?: RouteListing::getsearchbody($classname),
                            $operator
                        );
                    }
                    self::_assertDeleteGuards(
                        $classname,
                        $guardIDs,
                        count($whereItems ?: []) > 0
                    );
                }
                self::_assertNoDirectoryReview($classname, (array)$itemIDs);
                // #4440: to remove a certificate grant, or a bundle grant
                // that gives one, needs certificate.edit. Only here, at the
                // outermost call: the cascade of a deleted host, group,
                // bundle, model or certificate needs only its own right.
                // The ids are not narrowed to the caller's scope, as the
                // DELETE is not.
                if (!$archive && CertificateGrants::applies($classVars['databaseTable'])) {
                    $certificateGrants = CertificateGrants::beforeDelete(
                        $classVars['databaseTable'],
                        self::_adminRowIds(
                            $classVars,
                            $whereItems ?: RouteListing::getsearchbody($classname),
                            $operator
                        )
                    );
                }
                if ('nodeaddress' === $classname) {
                    // At the outermost call only: the delete of a node takes
                    // its addresses with it.
                    NodeAddress::assertMayChange();
                }
                // Only a bundle delete is judged here. The row classes
                // (bundleitem and the two grants) are deleted in the cascade
                // of a software or snapin delete, which a scoped caller may
                // run on an item in a shared bundle; their REST
                // delete is judged in delete(), and the model paths
                // (Bundle::removeItems(), Group::removeBundles(),
                // Host::removeBundles()) judge their own.
                if ('bundle' === $classname) {
                    self::_assertBundleDeleteInScope(
                        $classname,
                        $whereItems,
                        $operator
                    );
                }
            }
            if ('site' === $classname && !$archive) {
                // Deleting the catch-all site clears the flag, so only an
                // unrestricted user may. The whole call is refused when its
                // ids include it, before any write. At every depth, not only
                // the outermost: a plugin's DELETEMASS_API listener can add
                // 'site' to removeItems, and that cascade deletes sites too.
                // Every site delete funnels here: REST DELETE, the UI single
                // and mass delete, and Site::destroy(). The ids come from the
                // same filter the delete itself uses, as the group case does.
                // The archive arm runs this check in its transaction, on the
                // ids it locks (#3308).
                $siteWhere = count($whereItems ?: []) < 1
                    ? RouteListing::getsearchbody($classname)
                    : $whereItems;
                // A transaction is open here, so this read locks the rows, and
                // a read that fails refuses (#3377).
                $catchAllDeleted = Site::assertCatchAllDeletable(
                    self::_adminRowIds($classVars, $siteWhere, $operator)
                );
            }
            self::$_deleteDepth++;
            $entered = true;
            if ($archive) {
                $filters = $whereItems ?: RouteListing::getsearchbody($classname);
                $firedIDs = [];
                $fired = [];
                if ($archivePrinters) {
                    // Preserve the established printer hook contract.
                    $firedIDs = Route::getIds($classname, $filters, 'id', $operator, $orderby);
                    $failedPrinters = $firedIDs;
                    RecycleBin::assertPrintersDeletable((array)$firedIDs);
                    $fired = self::_fireDeleteMassHook(
                        $classname,
                        $firedIDs,
                        self::_cascadeMapFor($classname, $firedIDs)
                    );
                }
                return self::$DB->transaction(
                    static function () use ($classVars, $classname, $filters, $operator, $orderby, $archivePrinters, $firedIDs, $fired, $holdFiles) {
                        $catchAllDeleted = null;
                        $table = $classVars['databaseTable'];
                        $key = $classVars['databaseFields']['id'];
                        $name = $classVars['databaseFields']['name'];
                        $selection = RouteQuery::_buildSql(
                            'SELECT * FROM `' . $table . '`',
                            $classVars,
                            $filters,
                            false,
                            $operator,
                            'id'
                        );
                        $rows = RowSnapshot::rows($selection['sql'] . ' FOR UPDATE', $selection['params']);
                        $ids = array_map('intval', array_column($rows, $key));
                        // #3279: a filter that locks no row deletes nothing.
                        // A concurrent delete took the rows after the
                        // caller's existence test. Refuse as the other arm
                        // does, not with a success for an empty DELETE.
                        if (!$ids && count($filters ?: []) > 0) {
                            throw new \Exception(
                                _('Nothing you can delete matches the request.'),
                                HTTPResponseCodes::HTTP_NOT_FOUND
                            );
                        }
                        if (in_array($classname, ['image', 'storagenode'], true)) {
                            $owner = (new ImageArchiveManager())->openDeploymentForDelete($ids, 'storagenode' === $classname);
                            if (null !== $owner) {
                                throw new \RuntimeException(
                                    self::_openDeploymentMessage($owner, $classname),
                                    409
                                );
                            }
                        }
                        // The pin of a finished capture would keep its pool,
                        // and so its node, for ever (#3128).
                        if ('storagenode' === $classname) {
                            StoragePaths::releaseNodePools($ids);
                        }
                        // A submenu's own items are not rows its copy locks,
                        // so this read may come first.
                        if ('pxemenuoptions' === $classname) {
                            PXEMenuOptions::assertNoItemsLeftBehind($ids, true);
                        }
                        // The copy of the root and its declared children
                        // locks before the plain reads of the guards. On
                        // MariaDB 11.6+ a locking read of a row that changed
                        // after a plain read in the same transaction raises
                        // error 1020. A row locked here cannot change before
                        // the guards read it. captureDependents() locks the
                        // cascade map rows later; most are rows locked here.
                        // A 1020 there refuses the whole delete: it fails
                        // closed. A RECYCLEBIN_CAPTURE listener now runs for
                        // a delete a guard then refuses; the rollback undoes
                        // its work (docs/recycle-bin-plugins.md).
                        foreach ($rows as $row) {
                            RecycleBin::capture($classname, $row);
                        }
                        self::_assertNoDirectoryReview($classname, $ids);
                        // #3158: the guards judge the ids this transaction
                        // locked, which are the ids the DELETE below names.
                        self::_assertDeleteGuards(
                            $classname,
                            $ids,
                            count($filters ?: []) > 0
                        );
                        // #3308: the catch-all check reads the locked rows.
                        // A site made the catch-all after the request read
                        // its ids is the catch-all here, so a restricted
                        // caller is refused.
                        if ('site' === $classname) {
                            $catchAllDeleted = Site::assertCatchAllDeletable($ids);
                        }
                        $heldHosts = self::_modelHostsBefore($classname, $ids);
                        // #3216: before the cascade removes the site
                        // membership. The ids are the ones locked above.
                        $preRead = RouteRead::_eventPreReadIds($table, $ids);
                        if ($ids && !$archivePrinters) {
                            self::_fireDestroyEvents($classname, $ids);
                            self::_preDeleteEffectsFor($classname, $ids);
                            $removeItems = self::_fireDeleteMassHook(
                                $classname,
                                $ids,
                                self::_withSiteCleanup(self::_cascadeMapFor($classname, $ids), $classname, $ids)
                            );
                            // #3158: the copy keeps the rows of the map a
                            // listener left, before they go.
                            RecycleBin::captureDependents($classname, $ids, $removeItems);
                            // #3158: the file deletes, held by the entries
                            // just stored, while the storage group links
                            // still name the groups. They commit with the
                            // delete or not at all.
                            if ($holdFiles) {
                                RecycleBin::holdFiles($classname, $rows);
                            }
                            self::_removeDependents($removeItems);
                        } elseif ($ids) {
                            self::_preDeleteEffectsFor($classname, $ids);
                            $same = array_map('intval', (array)$firedIDs);
                            if (array_intersect($ids, $same)) {
                                self::_removeDependents($fired);
                            }
                            $late = array_values(array_diff($ids, $same));
                            if ($late) {
                                self::_removeDependents(self::_cascadeMapFor($classname, $late));
                            }
                        }
                        // #3730: the foreign key refuses an image that holds
                        // a WIM file while another image uses it, also when
                        // one DELETE names both. The event of all of them is
                        // sent by the DELETE after this one.
                        $editions = 'image' === $classname ? WimEdition::editionRows($rows) : [];
                        if ($editions) {
                            self::_deleteRows($classVars, ['id' => $editions], 'AND', $orderby, [null, [], []]);
                        }
                        $deleted = self::_deleteRows(
                            $classVars,
                            ['id' => $ids],
                            'AND',
                            $orderby,
                            $preRead
                        );
                        self::_afterDelete($classname, $heldHosts, $catchAllDeleted, $ids);
                        foreach ($rows as $row) {
                            RecycleBin::recordCapturedDelete($classname, (int)$row[$key], (string)$row[$name], $row);
                        }
                        if (count($ids) === 1 && 'pxemenuoptions' !== $classname) {
                            Audit::identify($classname, $ids[0], (string)$rows[0][$name]);
                        }
                        return $deleted;
                    }
                );
            }

            if ('setting' === $classname
                && array_intersect((array)$itemIDs, Route::getIds('setting', ['name' => WebLogo::SETTING], 'id'))
            ) {
                throw new \InvalidArgumentException(_('Remove the organization logo in FOG Configuration.'), 400);
            }

            // Deleting the FOG_DEBUG_SSH_KEYS row removes every debug SSH key,
            // and _deleteRows() is a raw DELETE that never reaches
            // Setting::save(). Read the keys now, while the row exists, so the
            // audit row below can name the fingerprints that were removed.
            $debugKeys = 'setting' === $classname
                ? Setting::storedDebugSshKeys((array)$itemIDs)
                : null;

            // A submenu's items, when the entry goes in a cascade: a
            // registration profile's entry (#2201). The archive arm checks a
            // direct delete; RegProfile::destroy() used to check this one.
            if ('pxemenuoptions' === $classname) {
                PXEMenuOptions::assertNoItemsLeftBehind((array)$itemIDs);
            }
            $heldHosts = self::_modelHostsBefore($classname, (array)$itemIDs);
            self::_fireDestroyEvents($classname, $itemIDs);
            self::_preDeleteEffectsFor($classname, $itemIDs);
            $removeItems = self::_cascadeMapFor($classname, $itemIDs);

            if (count($whereItems ?: []) < 1) {
                $whereItems = RouteListing::getsearchbody($classname);
            }

            // #3216: the ids and the audience of a host, an image or a
            // snapin, read before the cascade removes its site membership.
            $preRead = RouteRead::_eventPreRead(
                $classVars,
                $whereItems,
                $operator,
                $orderby
            );

            $removeItems = self::_withSiteCleanup(
                $removeItems,
                $classname,
                $itemIDs
            );

            self::_runDeleteCascade($classname, $itemIDs, $removeItems);

            $deleted = self::_deleteRows(
                $classVars,
                $whereItems,
                $operator,
                $orderby,
                $preRead
            );
            self::_afterDelete($classname, $heldHosts, $catchAllDeleted, (array)$itemIDs);
            CertificateGrants::record($certificateGrants);
            // A deleted setting must not linger in other processes' cache
            // (#2684): the same flush Setting::save() does after a write.
            if ('setting' === $classname) {
                FOGBase::clearSettingsCache();
            }
            if (null !== $debugKeys) {
                DebugSshKeys::recordChange($debugKeys, '', 'settings.delete');
            }
            return $deleted;
        } catch (\Throwable $e) {
            // A nested delete must unwind the caller's transaction before
            // the request handler can turn the exception into a response.
            if (self::$_deleteDepth > ($entered ? 1 : 0)) {
                throw $e;
            }
            // A refusal is not a failed archive delete. Below a result wrapper
            // the two were always one exception, and both are logged.
            if (!($e instanceof RouteProblem) || Route::$_rethrowDepth > 0) {
                RecycleBin::logPrinterDeleteFailed($failedPrinters, $e->getMessage());
            }
            // #3437: an edit deletes links in its own transaction, which is
            // gone. retryTransaction() runs that edit again.
            RouteEntityWrite::_rethrowRestart($e);
            throw RouteProblem::caught($e);
        } finally {
            if ($entered) {
                self::$_deleteDepth--;
            }
            if ($adminLocked) {
                Authorization::unlockAdminGuard();
            }
        }
    }
    /**
     * The rest of deletemass() for a host whose row is gone already (#4508).
     *
     * Host::removeHalfMade() deletes the row under a lock. Then this sends
     * host.deleted, because the save of the host sent host.created. It fires
     * the events of a host delete, and deletes what a server without the
     * foreign keys still has of the host. The DESTROY_HOST listener gets the
     * object with the fields it holds; its rows are gone.
     *
     * Nothing goes to Recently Deleted: the nested deletes never archive.
     *
     * A host whose row is still there, or cannot be read, keeps everything.
     *
     * @param Host  $Host     The host, with its id.
     * @param array $audience EntityEvents::audienceBefore() of the host.
     *
     * @throws \Exception when a delete fails or a listener throws
     *
     * @return void
     */
    public static function hostRemoved(Host $Host, array $audience = [])
    {
        $itemIDs = [(int)$Host->get('id')];
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `hosts` WHERE `hostID` = :id',
            [],
            [':id' => $itemIDs[0]]
        )->fetch()->get('n');
        if (!is_numeric($rows) || (int)$rows > 0) {
            self::logFault(
                sprintf('Host %d is not deleted, so its rows stay', $itemIDs[0])
            );
            return;
        }
        EntityEvents::deleted('host', $itemIDs, $audience);
        Route::asValue(static function () use ($itemIDs, &$Host) {
            self::$_deleteDepth++;
            try {
                self::$HookManager->processEvent('DESTROY_HOST', ['Host' => &$Host]);
                self::_runDeleteCascade(
                    'host',
                    $itemIDs,
                    self::_withSiteCleanup(self::_cascadeMapFor('host', $itemIDs), 'host', $itemIDs)
                );
            } finally {
                self::$_deleteDepth--;
            }
        });
    }
    /**
     * Lets listeners extend the association cleanup, then deletes those rows.
     *
     * @param string $classname  the parent class
     * @param array  $itemIDs    the parent IDs
     * @param array  $removeItems the filters by dependent class
     *
     * @return void
     */
    private static function _runDeleteCascade($classname, $itemIDs, $removeItems)
    {
        $removeItems = self::_fireDeleteMassHook($classname, $itemIDs, $removeItems);
        self::_removeDependents($removeItems);
    }
    /**
     * Fires DELETEMASS_API and returns the map the listeners left.
     *
     * @param string $classname   the parent class
     * @param array  $itemIDs     the parent IDs
     * @param array  $removeItems the filters by dependent class
     *
     * @return array
     */
    private static function _fireDeleteMassHook($classname, $itemIDs, $removeItems)
    {
        self::$HookManager->processEvent(
            'DELETEMASS_API',
            [
                'classname' => &$classname,
                'itemIDs' => &$itemIDs,
                'removeItems' => &$removeItems
            ]
        );
        return (array)$removeItems;
    }
    /**
     * Deletes the dependent rows a cascade map names.
     *
     * @param array $removeItems the filters by dependent class
     *
     * @return void
     */
    private static function _removeDependents($removeItems)
    {
        foreach ((array)$removeItems as $item => &$vals) {
            self::deletemass(
                $item,
                $vals
            );
            unset($vals);
        }
    }
}
