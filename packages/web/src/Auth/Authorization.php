<?php
/**
 * Authorization service — native role-based permission checks.
 *
 * PHP version 7.4+
 *
 * @category Authorization
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Auth;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\APIToken;
use FOG\Items\User;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Router\RouteProblem;

/**
 * Authorization service — native role-based permission checks.
 *
 * Permissions are strings of the form '<node>.<action>' (e.g. 'host.edit'),
 * a node wildcard ('host.*'), or the global wildcard '*'. A user's
 * permissions are the union across all roles assigned to them.
 *
 * Access is deny-by-default: a user holds exactly what their roles grant,
 * and an account with no role can do nothing. Earlier 1.6 betas treated
 * "no role" as an implicit administrator so that adopting RBAC could not
 * lock an install out; schema step 316 converted those accounts to
 * explicit roles and the fallback was removed.
 *
 * @category Authorization
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Authorization extends FOGBase
{
    /**
     * Page nodes that are never permission-checked (pre-auth surfaces,
     * client/service endpoints, the dashboard, and the schema updater
     * which carries its own install-token gate).
     *
     * @var array
     */
    const EXEMPT_NODES = [
        'home',
        'client',
        'schema',
        'hwinfo',
        'logout',
        'login',
        // Impersonation carries its own gate, the same way `schema` does.
        //
        // Two reasons it cannot be an ordinary registry node. LEAVING must
        // never be permission-checked at all: impersonate a user holding no
        // roles and a gated exit path traps the administrator as them, with
        // no way back short of clearing a cookie. And ENTERING is not
        // answered by a role -- Identity::mayImpersonate() runs two subset
        // tests that a permission string cannot express. The page checks
        // Identity::PERMISSION itself before starting, so the capability is
        // still grantable and withholdable; it is the exit that is
        // structurally unreachable by a check.
        'impersonate'
    ];
    /**
     * Page node => registry node aliases.
     *
     * @var array
     */
    const NODE_ALIASES = [
        'about' => 'settings',
        // The API reference lays out every class and field the API exposes,
        // which is the same class of server information the settings pages
        // carry, so it takes the same gate rather than a node of its own.
        'apidocs' => 'settings',
        // The log viewer moved out of the About page into its own node so it
        // could sit under Logging with Activity and the Audit Log. It maps
        // onto the SAME gate `about` does, deliberately: relocating a page in
        // the sidebar must not change who can open it, and a node of its own
        // would have been a widening or a narrowing depending on who holds
        // what. Compare `audit`, which DOES have its own node -- that was a
        // deliberate access decision (ADR 0021), and this is not one.
        'logviewer' => 'settings',
        // The Network pages (services, DHCP leases, settings) moved out of
        // the About page into their own node. Same reasoning as the log
        // viewer: they map onto the SAME gate `about` does, so relocating
        // pages in the sidebar changes nobody's access. A permission node of
        // its own would be a new grantable permission, which is an access
        // decision and not part of a move.
        'network' => 'settings',
        // The license page moved from the About page into the sidebar's
        // Resources section. Same reasoning as the log viewer: it maps onto
        // the SAME gate `about` does, so the move changes nobody's access.
        'license' => 'settings',
        // API Tokens and Webhooks moved out of the About page into nodes of
        // their own, in the sidebar's API group. They map onto the
        // permission nodes their old URLs resolved to through
        // GLOBAL_SUB_OVERRIDES. The page nodes are plural so that FOGPage's
        // ucfirst(node).'Manager' never finds APITokenManager.
        'apitokens' => 'apitoken',
        'webhooks' => 'webhook',
        // Kernels & Inits and Secure Boot moved out of the About page into
        // nodes of their own, in the sidebar's Imaging section. Same
        // reasoning as the log viewer: they map onto the SAME gate `about`
        // does, so the move changes nobody's access. The node-scoped
        // SUB_OVERRIDES['settings'] entries for the bootfile* subs follow
        // the alias.
        'kernels' => 'settings',
        'secureboot' => 'settings',
        // Manufacturers moved out of the Hardware Models page into a node of
        // their own, so the grid, the edit page and the aliases follow the
        // shared list and edit pages. It maps onto the SAME gate the old
        // `manufacturers` subs resolved to, so the move changes nobody's
        // access: no permission node of its own, and
        // SUB_OVERRIDES['hardwaremodel'] decides every sub of both nodes.
        'hardwaremanufacturer' => 'hardwaremodel',
        // Boot PINs moved out of the About page into a node of its own. The
        // page node is plural so that FOGPage's ucfirst(node).'Manager' never
        // finds BootPinManager. The permission node is `bootpin`, whose
        // default page has no permission of its own: SUB_OVERRIDES['bootpin']
        // keeps it on task.task, which is what the old bootpins sub
        // resolved to through GLOBAL_SUB_OVERRIDES.
        'bootpins' => 'bootpin',
        // The image stores are what the storage nodes lead to, so they have no
        // permission of their own (ADR 0076).
        'imagestores' => 'storagenode'
    ];
    /**
     * Report class => registry node (or full permission), for reports whose
     * data is not "a report" in the permission sense.
     *
     * Every report is one page node (`report`) selected by a base64 `f`
     * parameter, so without this they necessarily share one gate -- which
     * is how a helpdesk grant for an imaging report also handed over a
     * movement log for every named employee (ADR 0023).
     *
     * Keys are the decoded report name, lowercased and underscored, which
     * is what FOGPageManager::loadPageClasses() turns `f` into. A report
     * absent from here keeps the `report` node, so an uploaded custom
     * report behaves exactly as it always has.
     *
     * A value is a registry node, and the request's sub then picks the
     * action (view, for every report screen). A value may instead be a
     * full permission ('host.edit') when the report's data needs more than
     * view on its node. That permission is required as written.
     *
     * @var array
     */
    const REPORT_NODES = [
        'hosts_and_users' => 'usertracking',
        // Run History reads the five work-item tables through
        // ActivityWindow (ADR 0022 decision 4). It is task activity, and
        // Task Management's own log pane is gated on task.view, so a
        // report.view grant reading the same rows through a different
        // screen is the defect ADR 0023 opens with. Narrows against the
        // default `report` node; nothing anyone holds gets wider.
        'run_history' => 'task',
        // Imaging Report reads `taskLog` -- the same rows Task Management's
        // log pane shows -- so it lands on the same node as Run History for
        // the same reason (ADR 0030 decision 4).
        'imaging_report' => 'task',
        // Snapin Report reads `snapinTasks`, which Snapin Management gates
        // on snapin.view. Same reasoning as the two above (ADR 0030
        // decision 4).
        'snapin_report' => 'snapin',
        // Software Report reads `softwareStatus`, which Software Management
        // gates on software.view. Same reasoning.
        'software_report' => 'software',
        // Fleet Report reads `hosts` and `inventory`, both gated on
        // host.view everywhere else. Same reasoning (ADR 0030 decision 4).
        'fleet_report' => 'host',
        // Hardware Report reads `inventory`, and Authorization already maps
        // the `inventory` node onto `host`. Same reasoning (ADR 0030
        // decision 4).
        'hardware_report' => 'host',
        // Installed Software reads `hostSoftware` (design 0006), which is
        // host data -- the same table the host's own Installed Software tab
        // reads, gated on host.view. Same reasoning.
        'installed_software' => 'host',
        'directory_membership' => 'host',
        // Disk Health reads `hostDiskHealth`, the table behind the host's
        // own Disk Health tab, gated on host.view (#2354). Same reasoning.
        'disk_health' => 'host',
        // Performance Report reads `hostPerfTests`, the table behind the
        // host's own Performance tab, gated on host.view (#4090). Same
        // reasoning.
        'performance_report' => 'host',
        // Image Integrity reads `imageVerifications`, the table behind the
        // image's own Integrity tab, gated on image.view (#2429). Same
        // reasoning.
        'image_integrity' => 'image',
        'printer_deployment' => 'host',
        'user_sessions' => 'host',
        // Client Authentication Failures reads the `hosts` row: names,
        // failure state and the address each failure came from. Same
        // reasoning (ADR 0030 decision 4).
        'client_authentication' => 'host',
        // Storage Report reads `images`, `imageGroupAssoc`, `nfsGroups` and
        // `nfsGroupMembers`. Group and node names are the part not already
        // reachable from a narrower screen, so it lands on storagenode.
        // Same reasoning (ADR 0030 decision 4).
        'storage_report' => 'storagenode',
        // Audit Report reads `auditLog`. Not a narrowing of convenience:
        // an audit row necessarily discloses attempted usernames, which is
        // why ADR 0021 gave audit.view its own permission. Serving the same
        // rows under report.view would hand that to every report holder.
        'audit_report' => 'audit',
        // Product Keys reads every host's productKey. Its JSON feed and a
        // server-side export carry the full key; the grid and its CSV button
        // show the mask. A key is a secret the API never returns
        // (GHSA-q38j-qx5x-w25v), and host.view is held by the read-only
        // Legacy Restricted role. host.edit is the permission that can
        // already set a key, so it is the one that may read them.
        'product_keys' => 'host.edit'
    ];
    /**
     * Exact sub overrides that the naming conventions would misresolve.
     * Shape: node => [sub => permission]. A permission is either a full
     * permission string or ['GET' => perm, 'POST' => perm] when the same
     * sub reads on GET but mutates (task cancel) on POST.
     *
     * @var array
     */
    const SUB_OVERRIDES = [
        'task' => [
            'active' => ['GET' => 'task.view', 'POST' => 'task.task'],
            'activemulticast' => ['GET' => 'task.view', 'POST' => 'task.task'],
            // The screen of FOS for one task (#4012): it shows, no more.
            'fosscreen' => 'task.view',
            // The session page under Active Multicast Tasks (#2253). Without
            // this, the "multicast" prefix maps it to task.task, and a user
            // who may view the grid is refused the page its own link opens.
            'multicastsession' => ['GET' => 'task.view', 'POST' => 'task.task'],
            'activesnapins' => ['GET' => 'task.view', 'POST' => 'task.task'],
            'activescheduled' => ['GET' => 'task.view', 'POST' => 'task.task'],
            'activescheduleddels' => ['GET' => 'task.view', 'POST' => 'task.task'],
            // Request a boot PIN for a multicast session (#2213). The
            // handler is POST only; a GET refusal is anchored on the base
            // method. task.task on both verbs: a GET resolving to task.view
            // would let a viewer reach a method that does nothing for them.
            'requestpin' => 'task.task',
            // Start Now for a waiting multicast session (#2258). POST only,
            // anchored on the base method like requestpin. task.task on both
            // verbs: it cancels the hosts that have not joined, which is the
            // same power as the Cancel button beside it.
            'startnow' => 'task.task',
            // Force start for a queued unicast deploy or capture (1.5's
            // "Force task to start"). POST only, anchored on the base
            // method like startnow. task.task on both verbs: it lets a
            // task skip the wait for a free slot on its storage node,
            // which is the same power as the Cancel button beside it.
            'forcestart' => 'task.task',
            // Retry the hosts of a session that failed or were canceled
            // (#2259). POST only, anchored on the base method like startnow.
            // task.task on both verbs: it creates new tasks, the same power
            // as tasking a group. The task type is checked in the handler.
            'retryhosts' => 'task.task',
            // Change Shutdown after deploy while a session runs (#2286).
            // POST only, anchored on the base method like startnow.
            // task.task on both verbs: it changes what the hosts do when
            // they finish, which is the same power as the Cancel button.
            'sessionshutdown' => 'task.task',
            // The same change for selected unicast tasks (#2286).
            'taskshutdown' => 'task.task'
        ],
        // The Firmware page (#2457, phase 3). Every sub is listed: without an
        // entry, _subToAction() maps a sub to firmware.view or firmware.edit,
        // which no role can hold. Reading the page and its grids takes
        // host.view, as the Firmware tab does. approve, exclude and clear
        // take firmware.approve on both verbs, as requestpin maps to
        // task.task on both: one approval flashes the whole fleet.
        'firmware' => [
            '' => 'host.view',
            'list' => 'host.view',
            'getfirmwarelist' => 'host.view',
            'gethostdevicelist' => 'host.view',
            'gethostfirmwarelist' => 'host.view',
            'approve' => 'firmware.approve',
            'exclude' => 'firmware.approve',
            'clear' => 'firmware.approve',
            'fetchapproved' => 'firmware.approve'
        ],
        // The Remote FOG Servers page (ADR 0055, slice 3b). Every sub is
        // listed, so the sub map and not the naming convention decides. Edit
        // covers the pin confirm, the token and the image actions. Pick also
        // creates an image, so it needs image.create too: that check is in
        // the handler, because one route holds one permission. Pull group
        // (slice 3c) imports a group and hosts, so it also needs group.create
        // and host.create, checked in its handler the same way.
        'remoteserver' => [
            '' => 'remoteserver.view',
            'list' => 'remoteserver.view',
            'getremoteserverlist' => 'remoteserver.view',
            'getversioninformation' => 'remoteserver.view',
            'comparesharedsettings' => 'remoteserver.view',
            'applysharedsettings' => 'settings.edit',
            'getremoteimages' => 'remoteserver.view',
            'getremotesnapins' => 'remoteserver.edit',
            'picksnapin' => 'remoteserver.edit',
            'getremoteprinters' => 'remoteserver.edit',
            'mapremoteprinter' => 'remoteserver.edit',
            'unlinkremoteprinter' => 'remoteserver.edit',
            'getremotegroups' => 'remoteserver.view',
            // Test reads only, as the lists do: same node.
            'testserver' => 'remoteserver.view',
            'pullgroup' => 'remoteserver.edit',
            'applyexport' => 'remoteserver.edit',
            'applyhostsnapins' => 'remoteserver.edit',
            'applyhostprinters' => 'remoteserver.edit',
            'saveapplyschedule' => 'remoteserver.edit',
            'bindexistinghost' => 'remoteserver.edit',
            'releaseboundhost' => 'remoteserver.edit',
            'addserver' => 'remoteserver.create',
            'confirmpin' => 'remoteserver.edit',
            'settoken' => 'remoteserver.edit',
            'editserver' => 'remoteserver.edit',
            'pullnow' => 'remoteserver.edit',
            'pullfirmware' => 'remoteserver.edit',
            'setauto' => 'remoteserver.edit',
            'accept' => 'remoteserver.edit',
            'unlink' => 'remoteserver.edit',
            'pick' => 'remoteserver.edit',
            // The Test Fix buttons (#3043). Each handler also refuses
            // without the permission of its own write: settings.edit or
            // storagenode.edit.
            'fixreplication' => 'remoteserver.edit',
            'fixservehttps' => 'remoteserver.edit',
            'fixchunkindex' => 'remoteserver.edit',
            // The replication token card (#3043). The page needs
            // remoteserver.view. The handler also refuses without
            // user.create, imagetransfer.pull, group.view and host.view.
            'replicationtoken' => 'remoteserver.view',
            'deleteserver' => 'remoteserver.delete'
        ],
        // The Hardware Models page (#2651, ADR 0056 D9). Every sub the page
        // adds is listed, so the sub map decides. The subs it inherits from
        // FOGPage (export, import, deletemulti, ...) resolve by the naming
        // convention. A write to a
        // rule, a manufacturer or an alias takes the verb the REST class of
        // the same row takes (resolveApiPermission), so the page is never
        // looser than the API: adding a rule is a create, changing one is an
        // edit and removing one is a delete. Apply rules now writes the model
        // of hosts, so the handler also needs host.edit
        // (HardwareModelManagement::canApply()).
        'hardwaremodel' => [
            '' => 'hardwaremodel.view',
            'list' => 'hardwaremodel.view',
            'getmodellist' => 'hardwaremodel.view',
            'getrulelist' => 'hardwaremodel.view',
            // The firmware minimums on the General tab (#4208).
            'getminimumlist' => 'hardwaremodel.view',
            'getmodelhosts' => 'hardwaremodel.view',
            // The Bundles tab (#3178). Each write sub also calls
            // HardwareModelBundleAssociation::assertChangeable().
            'getbundlelist' => 'hardwaremodel.view',
            'addbundle' => 'hardwaremodel.edit',
            'deletebundle' => 'hardwaremodel.edit',
            // The Images tab (#3584). Each write sub also calls
            // HardwareModelImageAssociation::assertChangeable().
            'getimagelist' => 'hardwaremodel.view',
            'addimage' => 'hardwaremodel.edit',
            'deleteimage' => 'hardwaremodel.edit',
            // The old Manufacturers page, now a redirect to the
            // hardwaremanufacturer node (the keys below are shared by it).
            'manufacturers' => 'hardwaremodel.view',
            // The list grid of the hardwaremanufacturer page, and the aliases
            // tab of one manufacturer. The naming convention gave both the
            // view verb on this node before (a get* sub). They are listed
            // because the node is shared now and the gate test requires
            // every public sub to be listed.
            'getlist' => 'hardwaremodel.view',
            'getaliaslist' => 'hardwaremodel.view',
            'unassigned' => 'hardwaremodel.view',
            'getunassignedlist' => 'hardwaremodel.view',
            'add' => 'hardwaremodel.create',
            // The create form of the hardwaremanufacturer list page. The
            // naming convention gave an add* sub the create verb on this
            // node before. It is listed because the node is shared now and
            // the gate test requires every public sub to be listed.
            'addmodal' => 'hardwaremodel.create',
            'addrule' => 'hardwaremodel.create',
            'editrule' => 'hardwaremodel.edit',
            // The list of all rules in the order FOG tries them (#3829).
            // Saving it also calls HardwareModelImageAssociation::
            // assertMatchWidenable() for each model that a new order favors.
            'ruleorder' => 'hardwaremodel.view',
            'saveruleorder' => 'hardwaremodel.edit',
            // The alias tab posts here and to deletealias, never to the edit
            // POST, so adding an alias stays a create and removing one
            // stays a delete.
            'addalias' => 'hardwaremodel.create',
            // Renaming a manufacturer is the edit POST of its General tab.
            'edit' => [
                'GET' => 'hardwaremodel.view',
                'POST' => 'hardwaremodel.edit'
            ],
            'applyrules' => 'hardwaremodel.edit',
            'delete' => 'hardwaremodel.delete',
            // The bulk delete of the hardwaremanufacturer list page. The
            // naming convention gave a delete* sub the delete verb on this
            // node before. It is listed because the node is shared now and
            // the gate test requires every public sub to be listed.
            'deletemulti' => 'hardwaremodel.delete',
            'deleterule' => 'hardwaremodel.delete',
            'deletealias' => 'hardwaremodel.delete'
        ],
        // The Shares tab of a storage node (#3818). Without this the POST
        // resolves to storagenode.edit. The handler also asks for
        // storagenode.view. The same permission on both verbs: a GET does
        // nothing.
        'storagenode' => [
            'switchshare' => 'nodeshare.switch',
            // The save of the Image Stores page, whose node is an alias of this
            // one.
            'rename' => 'storagenode.edit'
        ],
        // The WinPE Boot Media page (#2914). Uploading a file is create (a
        // new set) or edit (a replaced file), so the subs that write take
        // the same verb a REST class would. Every sub the page adds is
        // listed, so the sub map decides.
        'winpe' => [
            '' => 'winpe.view',
            'list' => 'winpe.view',
            'getwinpelist' => 'winpe.view',
            // The Overview page (#3842).
            'overview' => 'winpe.view',
            'overviewpane' => 'winpe.view',
            'getoverview' => 'winpe.view',
            'getoverviewmedia' => 'winpe.view',
            'add' => 'winpe.create',
            'addmodal' => 'winpe.create',
            'edit' => [
                'GET' => 'winpe.view',
                'POST' => 'winpe.edit'
            ],
            'delete' => 'winpe.delete',
            'deletemulti' => 'winpe.delete',
            // The box WIM imaging readiness and its button (#3670). The
            // button is POST only, anchored on the base method, and
            // wimturnonPost() also asks for storagenode.edit.
            'getwimreadiness' => 'winpe.view',
            'wimturnon' => 'winpe.edit'
        ],
        'host' => [
            // Bulk group membership from the host list. group.EDIT, not
            // group.create: adding existing hosts to existing groups is an
            // edit to a group, and requiring the permission to mint groups
            // for it means an operator who may label hosts must also be able
            // to create them -- which is backwards once a group is the
            // labeling primitive (ADR 0038 decisions 16 and 16a.6).
            //
            // The route-level permission is the FLOOR, i.e. what every call
            // needs. The privileged case -- groups_new[] naming a group that
            // does not exist yet -- is checked inside the handler against
            // group.create, because "am I creating a group" is a property of
            // the request body rather than of the route. Same reasoning, and
            // the same shape, as savedfilters' global case below.
            'savegroup' => 'group.edit',
            // The Login History tab. _subToAction() reads the 'get' prefix
            // and answers host.view, which is the grant nearly every
            // operator holds -- so per-host login records for named people
            // sat behind it. The tab itself is hidden to match.
            'getloginhist' => 'usertracking.view'
        ],
        'group' => [
            'getloginhist' => 'usertracking.view'
        ],
        // Uploading a plugin archive introduces new executable code to the
        // server; activating one that is already on disk does not. Without
        // these both would land on plugin.edit, because _subToAction() has no
        // reason to know the difference -- 'install' matches none of its
        // prefixes and a POST falls through to 'edit'. A role that may switch
        // plugins on must not thereby be able to add one (ADR 0009).
        'plugin' => [
            'installarchive' => 'plugin.install',
            'installarchivecommit' => 'plugin.install'
        ],
        // The boot menu order page exists only to change the order, so its
        // view takes the permission its save does. Without this the GET
        // would resolve to ipxe.view (the sub is no verb prefix, and a GET
        // falls through to view) and a view-only role would see the page.
        'ipxe' => [
            'order' => 'ipxe.edit',
            // Clone makes a new menu item, so it takes the permission the
            // add page takes. Left to the default, a POST would resolve to
            // ipxe.edit and an editor who may not create could still make
            // items (#2254).
            'clonemenu' => 'ipxe.create',
            // The script editor checks the params as they are typed (#2260).
            // The check writes nothing and returns only the labels and lines
            // a viewer of the menu can already read, and the add page uses it
            // too. Left to the default, the POST would resolve to ipxe.edit
            // and a role that may create but not edit would lose the check.
            'checkscript' => 'ipxe.view'
        ],
        // The post-download script editor checks the script as it is typed
        // (#2322). The check writes nothing. Left to the default, the POST
        // would resolve to postdownload.edit and a viewer would lose it.
        'postdownload' => [
            'checkscript' => 'postdownload.view'
        ],
        'image' => [
            'sessioncreate' => 'image.task',
            'sessioncancel' => 'image.task',
            'sessioncreatemodal' => 'image.task',
            // Request a boot PIN for one image (#2213). task.task on both
            // verbs, as the multicast session's: a PIN deploys the image to
            // any host that types it, so the gate is the permission to task.
            'requestpin' => 'task.task',
            // Verify Image on the Integrity tab (#2429). POST only, anchored
            // on the base method like requestpin. image.edit on both verbs:
            // it makes every storage node rehash the image's files, which is
            // an action on the image and not a read.
            'verifyimage' => 'image.edit',
            // The WIM File tab (#3574). POST only, anchored on the base
            // method. image.edit for the read too: it opens an SSH session to
            // the storage node.
            'readwim' => 'image.edit',
            'importwim' => 'image.edit',
            // #3571. It makes a new image. createwimeditionPost() also asks
            // for image.edit: it reads the file of the owner.
            'createwimedition' => 'image.create',
            // Change the imaging engine (#3690). POST only, anchored on the
            // base method. image.edit for the preview too, as for readwim.
            'enginepreview' => 'image.edit',
            'changeengine' => 'image.edit',
            // The same for an image with data (#3643). A start and a retry
            // delete its files, so both also ask for the other permission:
            // changeenginePost() for image.delete, retryenginePost() for
            // image.edit.
            'retryengine' => 'image.delete',
            'cancelengine' => 'image.edit',
            'enginestatus' => 'image.view',
            // A move to another storage pool of a node (#3128). POST only.
            'movecurrent' => 'image.edit',
            'cancelmove' => 'image.edit',
            'retrymove' => 'image.edit',
            'currentmovestatus' => 'image.view',
            // The archive tier (#2331, S3). POST only, each anchored on the
            // base method like verifyimage. Listing is reading the image;
            // restoring makes a new image; deleting removes history.
            'generations' => 'image.view',
            'restoregeneration' => 'image.create',
            'deletegeneration' => 'image.delete',
            // Protect or label a generation (S5): editing the image's history.
            'updategeneration' => 'image.edit',
            // Settle a landing that never confirmed (#2961). POST only,
            // anchored on the base method. image.edit, as the image save:
            // it decides which copy of the image replication keeps.
            'confirmnewestcopy' => 'image.edit',
            'useprimarycopy' => 'image.edit',
            // As on the winpe node (#3670).
            'getwimreadiness' => 'image.view',
            'wimturnon' => 'image.edit'
        ],
        // The Bearer token card on the user's API tab. Gated on apitoken.*
        // rather than the user.edit that reaches the page, for the same
        // reason the central pane is: "can edit users" and "can revoke every
        // credential this account holds" are different powers. Without
        // these, _subToAction() reads the sub's prefix and lands them on
        // user.view/user.edit, so anyone who could open the page could
        // revoke the tokens on it.
        // Keyed by the ALIASED node, so these are the FOG Configuration page's
        // subs -- `about` resolves to `settings` above.
        'settings' => [
            // Reading the certificate hierarchy is reading server
            // configuration, so the GET stays where the rest of the page is.
            // The POST is not: it imports a root CA into this host's trust
            // store and writes preferences into a file root SOURCES AS SHELL
            // on the next installer run. "May change a setting" is not
            // self-evidently "may decide what this server trusts", and SIX
            // page nodes already map onto settings.edit (GH-1121).
            'certificates' => ['GET' => 'settings.view', 'POST' => 'system.pki'],
            // Network -> VLANs (#2313). Adding or removing an interface is
            // not a setting, so neither the page nor its writes resolve to
            // settings.view or settings.edit: both verbs take network.vlan.
            'netvlans' => ['GET' => 'network.vlan', 'POST' => 'network.vlan'],
            // Network -> DNS Names (#2313). Reading the names stays with the
            // rest of the page, on settings.view. Adding or removing a name
            // issues the web certificate again and rewrites the vhost, as
            // root, so the POST is not a setting: it takes network.dns.
            'netdns' => ['GET' => 'settings.view', 'POST' => 'network.dns'],
            // Network -> DNS Records (#2267). The same power as DNS Names: a
            // record is a line of the dnsmasq configuration that root writes,
            // so the POST takes network.dns, and reading stays settings.view.
            'netdnsrecords' => ['GET' => 'settings.view', 'POST' => 'network.dns'],
            // The update log download on the version page (#3667). It only
            // reads, so both verbs take what the page itself takes.
            'updatelog' => 'settings.view',
            /**
             * The Local files tab's actions. Viewing the tab is reading
             * server configuration and stays on settings.view through
             * _subToAction(); acting on a file is not, so each says so.
             *
             * Node-scoped, NOT in GLOBAL_SUB_OVERRIDES. The download subs
             * are global only because the download JS requests them with no
             * node at all and they dispatch under the exempt 'home' node --
             * a shape worth not repeating, so these post with node=kernels
             * (an alias of settings) and resolve here.
             *
             * Three subs rather than one endpoint taking an action
             * parameter, for the reason the API token grid gives: separate
             * subs CAN each carry their own permission later. Deleting a
             * bootable kernel and pointing a default at one are not
             * self-evidently the same power, even though both need
             * settings.edit today.
             */
            'bootfilekeep' => 'settings.edit',
            'bootfiledefault' => 'settings.edit',
            'bootfiledelete' => 'settings.edit'
        ],
        // Boot PINs: the `bootpins` page node aliases onto `bootpin`, whose
        // registry entry has only the reveal action, so the default page
        // would resolve to bootpin.view, which nobody can be granted. '' is
        // what the sidebar asks for; 'list' is what FOGPage's constructor
        // turns an empty sub into. Both stay on the permission the old
        // about&sub=bootpins page used.
        'bootpin' => [
            '' => 'task.task',
            'list' => 'task.task'
        ],
        // Client Settings saves from its main view: indexPost() and
        // listPost() both call editPost(), and the page's forms post to
        // sub=list (FOGPage turns an empty sub into 'list'). By convention
        // '' and 'list' are view on a POST too, so a service.view holder
        // could save every module's settings. A POST needs service.edit.
        'service' => [
            '' => ['GET' => 'service.view', 'POST' => 'service.edit'],
            'list' => ['GET' => 'service.view', 'POST' => 'service.edit']
        ],
        'user' => [
            'userapitokenlist' => 'apitoken.view',
            'userapitokenenable' => 'apitoken.edit',
            'userapitokendelete' => 'apitoken.delete',
            'issueapitoken' => 'apitoken.create',
            // The OAuth clients card on the same tab (ADR 0054 D6). Gated on
            // oauthclient.*, for the reason the Bearer card is gated on
            // apitoken.*: "can edit users" is not "can mint a machine
            // credential for them". Each action is its own sub, so one POST
            // endpoint never decides internally which grant it needs.
            'useroauthclientlist' => 'oauthclient.view',
            'useroauthclientcreate' => 'oauthclient.create',
            'useroauthclientenable' => 'oauthclient.edit',
            'useroauthclientrotate' => 'oauthclient.edit',
            'useroauthclientdelete' => 'oauthclient.delete'
        ]
    ];
    /**
     * Node-independent sub overrides, checked before the exempt-node
     * bail-out: kernelfetch/initrdfetch live on the FOGPage base class and
     * the download JS requests them with no node at all, so they dispatch
     * under the exempt 'home' node and node-scoped overrides never fire.
     *
     * @var array
     */
    const GLOBAL_SUB_OVERRIDES = [
        'kernelfetch' => 'settings.edit',
        'initrdfetch' => 'settings.edit',
        // The release lists on the Kernels & Inits pages. Their JS requests
        // them with no node, so they dispatch under the exempt 'home' node
        // and nothing gated them. They list the downloadable releases the
        // update pages offer, so they need what those pages need.
        'getkernels' => 'settings.view',
        'getinitrds' => 'settings.view',
        // The API token pane is gated on apitoken.*, not on the permission of
        // the About node it used to sit under (it is now the `apitokens`
        // node; the old about&sub= URL redirects to it). The override stays
        // because the sub names are what the old about&sub= redirect and the
        // grid's action subs resolve through. Without it they would fall to
        // settings.*, which would let settings.edit decide who can read a
        // census of every credential on the server -- and SIX page nodes
        // already map onto that one permission.
        //
        // apitokens resolves to view for BOTH verbs; a global override
        // cannot vary by method. The grid's own actions are separate subs
        // precisely so each CAN carry its own permission, rather than one
        // POST endpoint deciding internally which of three grants it needs.
        'apitokens' => 'apitoken.view',
        'apitokenlist' => 'apitoken.view',
        'apitokenenable' => 'apitoken.edit',
        'apitokendelete' => 'apitoken.delete',
        'issueapitokenfor' => 'apitoken.create',
        // The Webhooks pane (now the `webhooks` node, formerly under the
        // About page) is gated on webhook.*, not on settings. Each sub is
        // its own permission so one POST endpoint never decides internally
        // which grant it needs.
        // Rotate, test and redeliver change or use the signing secret or
        // send a request from the server, so they need edit.
        'webhooks' => 'webhook.view',
        'webhooklist' => 'webhook.view',
        'webhookdeliveries' => 'webhook.view',
        'webhookcreate' => 'webhook.create',
        'webhookedit' => 'webhook.edit',
        'webhookrotate' => 'webhook.edit',
        'webhooktest' => 'webhook.edit',
        'webhookredeliver' => 'webhook.edit',
        'webhookdelete' => 'webhook.delete',
        // The Boot PINs list (now the `bootpins` node, formerly under FOG
        // Configuration) is gated on what requesting a PIN needs, not on
        // settings, the same as the API token pane above: it names who
        // requested a PIN for which session, and Revoke ends one. task.task
        // is what requesting one needs.
        'bootpins' => 'task.task',
        'bootpinlist' => 'task.task',
        'bootpinrevoke' => 'task.task',
        // Reveal PIN: its own permission, not task.task. The row's site
        // scope is checked in the handler (BootPinManager::canSee()).
        'bootpinreveal' => 'bootpin.reveal',
        // Deleted Menu Items (#2445, sub=recentlydeleted of the ipxe node;
        // formerly under FOG Configuration) holds deleted iPXE menu items,
        // so it follows the ipxe.* permissions. Restore creates an item, so
        // it needs ipxe.create. No new permission key.
        'recentlydeleted' => 'ipxe.view',
        'recentlydeletedlist' => 'ipxe.view',
        'recentlydeletedrestore' => 'ipxe.create',
        'recentlydeletedpurge' => 'ipxe.delete',
        // Inherited FOGPage subs that change HOSTS (#2627). Every page node
        // inherits them as ?sub=, so without an entry here they resolve to
        // the requesting node's permission: a role holding only printer.edit
        // could reset a host's client key with node=printer&sub=clearAES.
        // clearAES resets the key of a host or of a group's members, and
        // clearPMTasks deletes a group's members' power management tasks.
        // Both verbs, because a global override cannot vary by method.
        'clearaes' => 'host.edit',
        'clearpmtasks' => 'host.task',
        // Public static on FOGBase, so ?sub= reached it: it TRUNCATEs the
        // OUI table. The MAC list page that offers the reset is
        // node=about&sub=maclist, which resolves to settings.edit on POST.
        'clearmaclookuptable' => 'settings.edit'
    ];
    /**
     * API route name => permission action, for the class-parameterized
     * routes (Route::$validClasses expansions). The route names already
     * encode the HTTP method, so no method split is needed here.
     *
     * @var array
     */
    const API_ROUTE_ACTIONS = [
        'list' => 'view',
        'indiv' => 'view',
        'search' => 'view',
        'count' => 'view',
        'names' => 'view',
        'ids' => 'view',
        'active' => 'view',
        // Export and import of a class's rows (#2279). The same actions the
        // pages map: _subToAction() sends export* to view and import* to
        // create. Named classexport and classimport because 'export' is the
        // SQL dump route, which has its own permission.
        'classexport' => 'view',
        'classimport' => 'create',
        'create' => 'create',
        // POST /{class}/join makes net-new groups; PUT /{class}/join edits
        // existing objects in bulk, so it is an edit, not a create (GH-1950).
        'join' => 'create',
        'joinupdate' => 'edit',
        'update' => 'edit',
        'delete' => 'delete',
        'task' => 'task',
        'cancel' => 'task'
    ];
    /**
     * Fixed (non class-parameterized) API route name => full permission.
     * null = no check beyond the authentication the Route constructor
     * already enforces (or none at all for the unauthenticated routes:
     * status, bandwidth). whoami only echoes .fogsettings server facts.
     *
     * @var array
     */
    const API_ROUTE_PERMISSIONS = [
        'status' => null,
        'bandwidth' => null,
        'whoami' => null,
        'unisearch' => null,
        // A user's own preferences. null is "authenticated is enough", the
        // same as whoami above, and for the same reason: neither route can
        // address anything but the caller. The user id comes from the
        // session and the path has no place to put a different one, so there
        // is no object here for an object permission to be about.
        'userprefs' => null,
        'userpref' => null,
        // Saved grid filters. null for the same reason as userpref: the
        // acting user comes from the session and the path has no place to put
        // a different one, so every read and write is already scoped to the
        // caller by the manager.
        //
        // The privileged case -- saving a filter for EVERYONE -- is checked
        // inside the handler against savedfilter.*, because "global" is a
        // property of the request body rather than of the route. A single
        // route-level permission would have to be the strictest of the two
        // cases, which would take private filters away from everybody.
        'savedfilters' => null,
        'savedfilter' => null,
        // Gated per section inside the handler against user.view,
        // usergroup.view and role.view, so it can disclose nothing the caller
        // could not already list.
        'savedfiltertargets' => null,
        // The API description, and its swagger.json alias. The router
        // requires a login for both: the document names this server's
        // installed plugins, its build and its address. Once signed in, any
        // caller may read it. It carries no data, and every API client needs
        // it. Declared here rather than left to the unknown-route fallback
        // so the intent is recorded.
        'openapi' => null,
        'openapiForUi' => null,
        'openapiSwaggerAlias' => null,
        // fog-agent enrollment: public by construction (the caller is asking
        // for its credential), and it decides nothing an admin did not
        // approve -- see FOG\Agent\Enrollment. The admin side reads and
        // edits hosts, so it carries the host permissions.
        // The OAuth token endpoint (ADR 0054): public, because the caller is
        // asking for its credential. It authenticates the client itself
        // (OAuthClient::authenticate()) and issues nothing a client was not
        // given. Public on /api/v1 only: see Route::__construct().
        'oauthtoken' => null,
        'agentenroll' => null,
        'agentfeatures' => null,             // public, read-only enrollment feature probe
        'agentidentitycheck' => null,        // existing /agent/v1/ client-certificate gate
        'agentrejoinstart' => null,          // same gate; per-host one-shot authorization is in DirectoryRejoin
        'agentpoll' => null,                 // fog-agent: gated by the client certificate in Route, not by a token
        'agentrenew' => null,                // fog-agent: same gate
        'agentresult' => null,               // fog-agent: same gate
        'agentpayload' => null,              // fog-agent: same gate
        // FOS imaging progress: public in the router, gated by the report
        // token of the host's task in the handler (#2549).
        'fostaskprogress' => null,
        // The screen of FOS (#4012): the same gate, in the handler.
        'fostaskscreen' => null,
        'agentenrollments' => 'host.view',
        'agentenrollmentdecide' => 'host.edit',
        'agentseatremove' => 'host.edit',
        // Tokens approve machines the admin has not seen, which creates
        // hosts; minting one is host.create and pulling one is host.delete.
        'agenttokens' => 'host.view',
        'agenttokenmint' => 'host.create',
        'agenttokenrevoke' => 'host.delete',
        // Boot PINs (#2213). A PIN is a multicast join without a password, so
        // requesting or revoking one needs task.task, the permission the
        // username and password join checks. The task type is checked inside
        // BootPin::issueForSession(). The image scope is the same: the
        // Deploy task type is checked inside BootPin::issueForImage().
        'multicastsessionpin' => 'task.task',
        'imagepin' => 'task.task',
        'bootpinrevoke' => 'task.task',
        // An independent server's pull (ADR 0055, D3). Both routes need the
        // new imagetransfer.pull node, and both answer 404 off /api/v1.
        'imagetransferlist' => 'imagetransfer.pull',
        'imagetransfergrant' => 'imagetransfer.pull',
        'snapintransferlist' => 'snapintransfer.pull',
        'snapintransfergrant' => 'snapintransfer.pull',
        'printercataloglist' => 'printercatalog.export',
        'peerversioninformation' => 'imagetransfer.pull',
        'peerfirmwarecache' => 'imagetransfer.pull',
        'peersharedsettings' => 'imagetransfer.pull',
        'agentpeerapproval' => 'agentpeer.read',
        // Image integrity (#2429). Reading the per-node results is reading
        // the image; asking the nodes to verify it is editing it.
        'imageintegrity' => 'image.view',
        'imageverify' => 'image.edit',
        // A WIM file in the image's folder (#3574). The read opens an SSH
        // session to the storage node, so it needs the edit permission too.
        'imagewim' => 'image.edit',
        'imagewimimport' => 'image.edit',
        // #3571. RouteImages::imageWimEdition() also asks for image.edit.
        'imagewimedition' => 'image.create',
        // Change the imaging engine (#3691). image.edit for the preview too:
        // it opens an SSH session to each storage node.
        'imageengine' => 'image.edit',
        'imageenginechange' => 'image.edit',
        // An image with data (#3643). RouteImages also asks for the other of
        // the two permissions, for a change with deleteData and for a retry.
        'imageengineretry' => 'image.delete',
        'imageenginecancel' => 'image.edit',
        // The storage pools of an image (#3128). ImageMoveJob shows and moves
        // only what the user can see: isPlaceSeen().
        'imagepools' => 'image.view',
        'imagepoolmove' => 'image.edit',
        'imagepoolretry' => 'image.edit',
        'imagepoolcancel' => 'image.edit',
        // The archive tier (#2331, S3): list, restore as a new image, delete.
        'imagegenerations' => 'image.view',
        'imagerestore' => 'image.create',
        'imagegenerationdelete' => 'image.delete',
        // Protect or label a generation (S5).
        'imagegenerationupdate' => 'image.edit',
        // Storage pools (#4095). The state signs in to the node, so it needs
        // the edit permission. StoragePools also asks for full access to add
        // and to remove a pool.
        'storagepools' => 'storagenode.view',
        'storagepoolstate' => 'storagenode.edit',
        'storagepoolcreate' => 'storagenode.edit',
        'storagepoolupdate' => 'storagenode.edit',
        'storagepooldelete' => 'storagenode.edit',
        // The image stores (#4248). ImageStores also asks for storagenode.view
        // in a rename.
        'imagestores' => 'storagenode.view',
        'imagestore' => 'storagenode.view',
        'imagestorerename' => 'storagenode.edit',
        // Leases an external DHCP server pushes (forum 18347). Its own narrow
        // permission, so the account of a script on that server needs
        // nothing broader.
        'networkleaseimport' => 'network.leaseimport',
        // Outbound webhooks (ADR 0051 section 6). A fixed route set, not the
        // generic CRUD: create and rotate hand back a signing secret once.
        // Reading is view. Rotating, testing and redelivering change the
        // secret or make the server send a request, so they are edit. The
        // names are the ones the Webhooks page subs use above, and so are
        // the permissions. Who may see which endpoint is the owner rule in
        // FOG\Webhook\Endpoints, not a permission.
        'webhooklist' => 'webhook.view',
        'webhookget' => 'webhook.view',
        'webhookdeliveries' => 'webhook.view',
        'webhookcreate' => 'webhook.create',
        'webhookupdate' => 'webhook.edit',
        'webhookrotate' => 'webhook.edit',
        'webhooktest' => 'webhook.edit',
        'webhookredeliver' => 'webhook.edit',
        'webhookdelete' => 'webhook.delete',
        'export' => 'system.export',
        // The Prometheus metrics (ADR 0067). The handler also needs a Bearer
        // token whose own scope list names this permission.
        'metrics' => 'system.metrics.view',
        'kernelUpdate' => 'settings.view',
        'initrdUpdate' => 'settings.view',
        'logfiles' => 'settings.view',
        'pendingmacs' => 'host.view',
        'snapinCreateWithFile' => 'snapin.create',
        'uploadSnapinFiles' => 'snapin.create',
        // The node the web Install button checks, rather than plugin.edit:
        // installing runs a plugin's schema migrations, which is a
        // different authority from editing its row.
        'pluginInstall' => 'plugin.install',
        'settingsCacheView' => 'settings.view',
        'settingsCacheFlush' => 'settings.edit',
        'settingsCacheRefresh' => 'settings.edit'
    ];
    /**
     * API route name => the explicit token scope the route also needs when
     * the request came in on a scoped or client token (ADR 0052 D10).
     *
     * The route permission above is checked first and unchanged. This map
     * adds a second test that only a bound, scoped token faces: its scope
     * list has to NAME this scope or 'agent.*'. A scope of '*' or 'host.*'
     * does not satisfy it. A session, basic auth, a fog-api-token header
     * and a NULL-scope Bearer token never reach it.
     *
     * @var array
     */
    const API_ROUTE_TOKEN_SCOPES = [
        'agenttokenmint' => 'agent.enroll',
        'agentenrollmentdecide' => 'agent.approve',
        'agenttokenrevoke' => 'agent.revoke',
        'agentseatremove' => 'agent.revoke'
    ];
    /**
     * The permission prefix of a plugin REST class that declared itself
     * admin-only (API_CLASS_POLICY). No registry node has this name, so
     * assertCanGrant() refuses it and no role holds it: only a holder of '*'
     * passes. Do not register a node by this name.
     *
     * @var string
     */
    const ADMIN_ONLY_PREFIX = 'adminonly.';
    /**
     * The permission prefix of the unmapped fallback ('unmapped.<node>',
     * 'unmapped.route.<name>'). Like ADMIN_ONLY_PREFIX, no role may hold it.
     *
     * @var string
     */
    const UNMAPPED_PREFIX = 'unmapped.';
    /**
     * The permission nodes a machine client may never hold or exercise
     * (ADR 0054 D3): the API token and OAuth client nodes, and the nodes that
     * decide who holds which permission (a user group grants roles, so
     * usergroup is here). Two readers keep one list. APIToken::
     * checkClientScopes() refuses a scope under any of them when a client is
     * created, and can() refuses a write on any of them to a token an OAuth
     * client issued, whatever its stored scopes say. '*' is refused by the
     * first reader on its own account.
     *
     * @var array
     */
    const CLIENT_EXCLUDED_NODES = [
        'apitoken',
        'oauthclient',
        'user',
        'usergroup',
        'role'
    ];
    /**
     * Whether a permission name is in a reserved namespace that no role may
     * hold: 'adminonly' or 'unmapped', bare or as a prefix, any case.
     *
     * @param string $name the permission or registry node name
     *
     * @return bool
     */
    private static function _isReservedName($name)
    {
        $name = strtolower((string)$name);
        foreach ([self::ADMIN_ONLY_PREFIX, self::UNMAPPED_PREFIX] as $prefix) {
            if ($name === rtrim($prefix, '.')
                || 0 === strpos($name, $prefix)
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * API model class => registry node. Sub-entities check their parent
     * entity's permission (a host's power management schedule is host
     * data, an imaging log is report data, ...). An action absent from
     * the registry node (e.g. task.delete for lookup-table writes) is
     * still a valid permission string but only the global '*' grants it,
     * which deliberately reserves those writes for full administrators.
     *
     * @var array
     */
    const API_CLASS_ENTITIES = [
        // Architectures sit under Image Management, alongside the other two
        // image lookup tables (imagetype, imagepartitiontype) and os, and are
        // reached through the same Architectures page -- so they are governed
        // by the same node rather than by one of their own. A node exists to
        // be granted separately; nobody grants "may edit the list of CPU
        // architectures" without also granting image management.
        'architecture' => 'image',
        'filedeletequeue' => 'task',
        'group' => 'group',
        'groupassociation' => 'group',
        // Hardware models (#2651, ADR 0056). All four classes share the one
        // `hardwaremodel` node, as the software classes share `software`.
        // The registry declares it with no default grant, so only a holder of
        // '*' has hardwaremodel.* until an administrator grants it.
        'hardwaremanufacturer' => 'hardwaremodel',
        'hardwaremanufactureralias' => 'hardwaremodel',
        'hardwaremodel' => 'hardwaremodel',
        'hardwaremodelrule' => 'hardwaremodel',
        'history' => 'report',
        // WinPE boot media (#2914). Not a routed class: the upload page is
        // the only writer. The line keeps the class on its own node if a
        // route ever names it.
        'winpemedia' => 'winpe',
        'hookevent' => 'settings',
        'host' => 'host',
        'hostautologout' => 'host',
        'image' => 'image',
        'imageassociation' => 'image',
        'imagepartitiontype' => 'image',
        'imagetype' => 'image',
        'inventory' => 'host',
        'ipxe' => 'ipxe',
        'keysequence' => 'ipxe',
        'macaddressassociation' => 'host',
        'module' => 'module',
        'moduleassociation' => 'module',
        'multicastsession' => 'task',
        'multicastsessionassociation' => 'task',
        'nodefailure' => 'task',
        'notifyevent' => 'settings',
        'os' => 'image',
        'oui' => 'settings',
        'plugin' => 'plugin',
        'powermanagement' => 'host',
        'printer' => 'printer',
        'printerassociation' => 'printer',
        'pxemenuoptions' => 'ipxe',
        'regprofile' => 'regprofile',
        'regprofilegroup' => 'regprofile',
        'role' => 'role',
        'rolepermission' => 'role',
        'roleuserassociation' => 'role',
        'scheduledtask' => 'task',
        'setting' => 'settings',
        'site' => 'site',
        'snapin' => 'snapin',
        'snapinassociation' => 'snapin',
        'snapingroupassociation' => 'snapin',
        'snapinjob' => 'task',
        'snapintask' => 'task',
        // The agent's reported facts about one host, gated by the host node
        // they belong to -- the same call as 'inventory' above, and for the
        // same reason: they are host detail, not a feature of their own.
        'hostsoftware' => 'host',
        'hostdirectory' => 'host',
        'hostprinter' => 'host',
        'hostspooler' => 'host',
        'hostnetwork' => 'host',
        'hostusersession' => 'host',
        // A wake relay names two hosts and belongs to neither more than
        // the other. Gated on the host node all the same: seeing that a
        // machine was asked to wake another is seeing host detail, and
        // ordering the wake goes through the host's own page.
        'agentwake' => 'host',
        'hostfactstate' => 'host',
        'software' => 'software',
        'softwareassociation' => 'software',
        'groupsoftwareassociation' => 'software',
        'softwarestatus' => 'software',
        // The CA certificates for the computers (#4440, ADR 0073).
        'certificate' => 'certificate',
        'certificateassociation' => 'certificate',
        'groupcertificateassociation' => 'certificate',
        // What the agents reported. Read only (Route::$readOnlyClasses).
        'certificatestatus' => 'certificate',
        // Bundles (#2707): the four classes share the one `bundle` node, as
        // the software classes share `software`. A grant row is gated on
        // bundle.* only, as groupsoftwareassociation is gated on software.*;
        // the group or host it names is held to its own scope by
        // Route::REFERENCE_SCOPE_FIELDS and the bundle grant checks.
        'bundle' => 'bundle',
        'bundleitem' => 'bundle',
        'groupbundleassociation' => 'bundle',
        'bundleassociation' => 'bundle',
        // A hardware model's grant (#3178): gated on bundle.*, and every
        // write also needs hardwaremodel.edit and an unbounded caller
        // (HardwareModelBundleAssociation::assertChangeable()).
        'hardwaremodelbundleassociation' => 'bundle',
        // A hardware model's image (#3584): gated on image.*, and every
        // write also needs hardwaremodel.edit and an unbounded caller
        // (HardwareModelImageAssociation::assertChangeable()).
        'hardwaremodelimageassociation' => 'image',
        'storagegroup' => 'storagegroup',
        'storagenode' => 'storagenode',
        // Sync paths (#2322). Both classes map to the node `syncpath`. The
        // registry declares it with no default grant, so
        // only a holder of '*' has syncpath.* until an administrator grants
        // it.
        'syncpath' => 'syncpath',
        'syncpathassociation' => 'syncpath',
        'task' => 'task',
        'tasklog' => 'task',
        'taskstate' => 'task',
        'tasktype' => 'task',
        'user' => 'user',
        'usergroup' => 'usergroup',
        'usergroupmember' => 'usergroup',
        'roleusergroupassociation' => 'usergroup',
        'usertracking' => 'usertracking'
    ];
    /**
     * Per-user permission cache for this request.
     * userID => array of permission strings.
     *
     * @var array
     */
    private static $_permCache = [];
    /**
     * Users whose permissions could not be read, as keys.
     *
     * @var array
     */
    private static $_unreadablePerms = [];
    /**
     * True while a directory sign-in stores roles; see asSignIn().
     *
     * @var bool
     */
    private static $_signIn = false;
    /**
     * Per-node [table, idColumn] cache for the plugin object-scope check.
     * node => [table, idCol], or node => null when the node has no model.
     *
     * @var array
     */
    private static $_scopeClassVars = [];
    /**
     * Reentrancy guard for the plugin object-scope events. True while one
     * is being dispatched; see _pluginScopeApplies().
     *
     * @var bool
     */
    private static $_inPluginScope = false;
    /**
     * True when the last adminExistsGiven() call could not read the
     * uAuthSource, uAPIOnly or uType column. The assert guards read it to tell
     * "no such admin exists" from "the column cannot be read" (#2659).
     *
     * @var bool
     */
    private static $_adminColumnUnreadable = false;
    /**
     * True when the last adminExistsGiven() call could not read
     * users.uDisabled. Set with $_adminColumnUnreadable, so the asserts
     * refuse, and read on its own so the refusal names the column that
     * failed (#3158 U5a).
     *
     * @var bool
     */
    private static $_disabledUnreadable = false;
    /**
     * The classes whose delete assertAdminRemainsAfterDelete() judges. A
     * top-level delete of one holds ADMIN_GUARD_LOCK across the guard and
     * the DELETE (#3346).
     */
    const ADMIN_GUARD_CLASSES = [
        'user',
        'role',
        'usergroup',
        'rolepermission',
        'roleuserassociation',
        'roleusergroupassociation',
        'usergroupmember',
    ];
    /**
     * The classes of ADMIN_GUARD_CLASSES whose row links an owner to a value:
     * class => [the key of adminExistsGiven(), table, id column, owner
     * column, value column].
     */
    const ADMIN_GUARD_LINKS = [
        'rolepermission' => ['rolePermissions', 'rolePermissions', 'rpID', 'rpRoleID', 'rpName'],
        'roleuserassociation' => ['userRoles', 'roleUserAssoc', 'ruaID', 'ruaUserID', 'ruaRoleID'],
        'roleusergroupassociation' => ['groupRoles', 'roleUserGroupAssoc', 'rugID', 'rugGroupID', 'rugRoleID'],
        'usergroupmember' => ['userGroups', 'userGroupMembers', 'ugmID', 'ugmUserID', 'ugmGroupID'],
    ];
    /**
     * The SQL expression of the MySQL named lock around the
     * last-administrator guard and the change it judges. Without it, two
     * deletes of the last two administrators' rows each saw the other
     * administrator, and both landed (#3346).
     *
     * A named lock is server-wide, so the name carries the database: two
     * FOG installs on one server never wait on each other. MD5 keeps it at
     * 48 characters, inside MySQL's 64-character limit.
     */
    const ADMIN_GUARD_LOCK = "CONCAT('fog_admin_guard_', MD5(DATABASE()))";
    /**
     * Seconds GET_LOCK() waits for ADMIN_GUARD_LOCK.
     */
    const ADMIN_GUARD_LOCK_SECONDS = 10;
    /**
     * How many lockAdminGuard() calls this process holds. The lock is taken
     * on the first and released on the last, so a destroy() inside a delete
     * that holds it does not take it again.
     *
     * @var int
     */
    private static $_adminLockDepth = 0;
    /**
     * Memoized permission registry.
     *
     * @var array|null
     */
    private static $_registry = null;
    /**
     * Whether $_registry was built while the task types could not be read, so
     * its 'tasktype' entry is empty for the wrong reason (#4504).
     *
     * @var bool
     */
    private static $_registryLacksTypes = false;
    /**
     * Memoized task types, ttID => ttName, or null before the first read.
     *
     * @var array|null
     */
    private static $_taskTypes = null;
    /**
     * When the last read of the task types failed, as hrtime(true), or null.
     *
     * @var int|null
     */
    private static $_taskTypesFailed = null;
    /**
     * The seconds after a failed read of the task types without a new one.
     *
     * @var int
     */
    private static $_taskTypesRetry = 5;
    /**
     * Page nodes already reported as unregistered this request, so the
     * diagnostic in resolvePagePermission() is logged once per node rather
     * than once per call. buildMainMenuItems() resolves a permission for
     * every menu entry on every page load, so an unbounded log line there
     * would fill the error log with duplicates of a single misconfiguration.
     *
     * @var array
     */
    private static $_unmappedLogged = [];
    /**
     * Permissions declared by plugin-contributed routes, name => permission.
     *
     * A null value means "no permission check", and Route only ever passes
     * null for a route it also declared public -- an unauthenticated caller
     * has no permissions to check, so demanding one would deny every request
     * including the ones the route exists to serve.
     *
     * Populated in Route::defineRoutes(), which is the one place a route and
     * its permission are decided together. A route absent from here reaches
     * the unmapped branch of resolveApiPermission() and is denied.
     *
     * @var array
     */
    private static $_declaredRoutePermissions = [];
    /**
     * Exempt nodes after the plugin hook, or null before it has fired.
     *
     * @var array|null
     */
    private static $_exemptNodes = null;
    /**
     * Display names for registry nodes: the role editor's matrix rows and
     * the Custom grid of an API token or OAuth client.
     *
     * Every core node has one. A plugin node has none: it reads as the title
     * of its menu entry (FOGPage::menuTitles()), else as ucfirst() of its
     * name. permNodeHelp() says what a node grants when the name does not.
     *
     * @return array registry node => label
     */
    public static function permNodeLabels()
    {
        return [
            'host' => _('Hosts'),
            'group' => _('Groups'),
            'image' => _('Images'),
            'snapin' => _('Snapins'),
            'software' => _('Software'),
            'bundle' => _('Bundles'),
            'certificate' => _('Client Certificates'),
            'regprofile' => _('Quick Registration Profiles'),
            'hardwaremodel' => _('Hardware Models'),
            'winpe' => _('WinPE Boot Media'),
            'printer' => _('Printers'),
            'module' => _('Modules'),
            'user' => _('Users'),
            'usergroup' => _('User Groups'),
            'role' => _('Roles'),
            'apitoken' => _('API Tokens'),
            'storagenode' => _('Storage Nodes'),
            'nodeshare' => _('Shares of Storage Nodes'),
            'storagegroup' => _('Storage Groups'),
            'syncpath' => _('Storage Sync'),
            'ipxe' => _('iPXE Menu'),
            'postdownload' => _('Post-download Scripts'),
            'fossecret' => _('FOS Secrets'),
            'remoteserver' => _('Remote FOG Servers'),
            'imagetransfer' => _('Image Transfer'),
            'snapintransfer' => _('Snapin Transfer'),
            'printercatalog' => _('Remote Printer Catalog'),
            'agentpeer' => _('Agent enrollment checks for an explicitly paired FOG server'),
            'firmware' => _('Firmware'),
            'bootpin' => _('Image Boot PINs'),
            'task' => _('Tasks'),
            'service' => _('Client Settings'),
            'settings' => _('FOG Settings'),
            'report' => _('Reports'),
            'plugin' => _('Plugins'),
            'webhook' => _('Webhooks'),
            'oauthclient' => _('OAuth Clients'),
            'savedfilter' => _('Global Saved Filters'),
            'site' => _('Sites'),
            'usertracking' => _('User Tracking'),
            'activity' => _('Activity'),
            'audit' => _('Audit Log'),
            'agentactivity' => _('Agent Activity'),
            'logviewer' => _('Log Viewer'),
            'network' => _('Network'),
            'impersonate' => _('Impersonation'),
            'agent' => _('Agent Credentials'),
            'system' => _('System')
        ];
    }
    /**
     * What a registry node grants, for a node whose name does not say it.
     * Shown small below the name.
     *
     * @return array registry node => text
     */
    public static function permNodeHelp()
    {
        return [
            'bundle' => _('named lists of software, snapins and printers'),
            'certificate' => _('make computers trust a certificate authority (CA), which can then read their encrypted traffic'),
            'regprofile' => _('decide how a host that registers at boot is named, imaged and grouped'),
            'hardwaremodel' => _('name the kinds of machine, and the rules that give a host its model from its inventory'),
            'winpe' => _('upload the files a WinPE boot menu entry loads, and delete them'),
            'apitoken' => _('issue, disable and delete the API credentials of users'),
            'nodeshare' => _('turn on or off a share that was marked for the web page on the node'),
            'syncpath' => _('decides which folders are copied to every node, and which storage groups receive the root-run scripts'),
            'postdownload' => _('runs as root on every deploy'),
            'fossecret' => _('values reach FOS for the root-run scripts'),
            'remoteserver' => _('pull image bytes from another FOG server'),
            'imagetransfer' => _('pull image bytes to an independent FOG server'),
            'snapintransfer' => _('pull snapin bytes to an independent FOG server'),
            'printercatalog' => _('list printer names and types for an independent FOG server'),
            'firmware' => _('one approval flashes the whole fleet'),
            'bootpin' => _('read an issued PIN again'),
            'plugin' => _('uploading a plugin needs full access'),
            'savedfilter' => _('appear in every user\'s filter picker'),
            'audit' => _('shows attempted usernames; Manage sets how long it is kept'),
            'network' => _('VLAN interfaces, DNS and lease import on this server'),
            'impersonate' => _('act as another user'),
            'agent' => _('token scopes only; changes no session check'),
            'system' => _('database export with every stored secret; trusted certificate authorities')
        ];
    }
    /**
     * Display labels for registry actions: the matrix columns.
     *
     * @return array action => label
     */
    public static function permActionLabels()
    {
        return [
            'view' => _('View'),
            'create' => _('Create'),
            'edit' => _('Edit'),
            'delete' => _('Delete'),
            'task' => _('Task'),
            'export' => _('Export'),
            // The network node's own actions; ucfirst() reads "Vlan",
            // "Dns" and "Leaseimport" (forum 18347).
            'vlan' => _('VLAN'),
            'dns' => _('DNS'),
            'leaseimport' => _('Lease import'),
            'enroll' => _('Enroll'),
            'approve' => _('Approve'),
            'revoke' => _('Revoke'),
            'reveal' => _('Reveal'),
            'pull' => _('Pull'),
            'manage' => _('Manage'),
            'install' => _('Install'),
            'pki' => _('PKI'),
            // ADR 0067 D4: the counts are not narrowed to a site.
            'metrics.view' => _('View metrics (reads the totals of all sites)'),
            'switch' => _('Turn on and off'),
            'start' => _('Start')
        ];
    }
    /**
     * The permission registry: registry node => list of valid actions.
     *
     * Plugins can add their own nodes/actions through the
     * PERMISSION_REGISTRY_DATA hook event; registered entries appear in
     * the role edit permission matrix. A page node absent from the
     * registry is not permission-checked at all (compatibility stance for
     * plugin pages that predate this system).
     *
     * @return array
     */
    public static function registry()
    {
        // Build it again once the task types can be read: a daemon would
        // otherwise deny every task type until it restarts (#4504).
        if (self::$_registryLacksTypes && null !== self::readTaskTypes()) {
            self::$_registry = null;
            self::$_registryLacksTypes = false;
        }
        if (null !== self::$_registry) {
            return self::$_registry;
        }
        $registry = self::coreRegistry();
        // The task type actions are the ttIDs on this server, so they are
        // read here and not written into coreRegistry()'s literal. See the
        // 'tasktype' entry there.
        $types = self::readTaskTypes();
        $registry['tasktype'] = array_map('strval', array_keys($types ?? []));
        // Memoized with the CORE registry BEFORE the event fires, and again
        // with the plugin-augmented one after. can() now consults this on
        // every call, and processEvent() reaches Route::getIds('hookevent'),
        // so firing the event can re-enter anything that asks a permission
        // question -- which without the pre-set would arrive here with
        // $_registry still null and fire the event again, forever. Same
        // construction, and the same reasoning, as
        // Route::sensitiveFieldMap(). A re-entrant caller sees the core
        // registry, never a smaller one, so it can only miss a PLUGIN node
        // for the duration of that one nested call -- and a node missing
        // from the registry is left alone by can()'s check rather than
        // denied.
        self::$_registry = $registry;
        try {
            self::$HookManager->processEvent(
                'PERMISSION_REGISTRY_DATA',
                ['registry' => &$registry]
            );
        } catch (\Throwable $e) {
            // As in Route::sensitiveFieldMap(): the core registry must not
            // stay as the answer.
            self::$_registry = null;
            throw $e;
        }
        // No plugin may register the admin-only prefix as a node: that
        // would make 'adminonly.<class>' grantable to a role. The same holds
        // for 'unmapped': resolvePagePermission() and resolveApiPermission()
        // answer 'unmapped.<node>' and 'unmapped.route.<name>' on purpose
        // because no role can hold them, and a plugin that registered the
        // node would make each of them grantable.
        // Every spelling is dropped: 'unmapped.*' or 'adminonly.x' would be
        // grantable as a node of that name, and 'UNMAPPED' as a case variant.
        foreach (array_keys($registry) as $node) {
            if (self::_isReservedName($node)) {
                unset($registry[$node]);
            }
        }
        self::$_registryLacksTypes = null === $types;
        return self::$_registry = $registry;
    }
    /**
     * The nodes core itself owns, before any plugin has contributed.
     *
     * Split out of registry() so purgePermissions() has something to test
     * against that a plugin cannot influence. Deliberately NOT the
     * post-hook result: a plugin that registered a node must not thereby
     * be able to make that node unpurgeable, which is exactly backwards.
     *
     * @return array node => list of valid actions
     */
    public static function coreRegistry()
    {
        return [
            'host' => ['view', 'create', 'edit', 'delete', 'task'],
            // Agent credential actions (ADR 0052 D10). In a role, agent.*
            // only allows putting the scope on a token. It changes no
            // session check: a session still needs host.create, host.edit
            // or host.delete for these routes. Schema step 567 seeds it
            // from those host permissions.
            'agent' => ['enroll', 'approve', 'revoke'],
            'group' => ['view', 'create', 'edit', 'delete', 'task'],
            'image' => ['view', 'create', 'edit', 'delete', 'task'],
            'snapin' => ['view', 'create', 'edit', 'delete'],
            'software' => ['view', 'create', 'edit', 'delete'],
            // Bundles (#2707): named lists of software, snapins and
            // printers. No schema step seeds it, as for `software`: only a
            // holder of '*' has it until an administrator grants it.
            'bundle' => ['view', 'create', 'edit', 'delete'],
            // CA certificates (#4440, ADR 0073). A computer that trusts a CA
            // accepts each site that the CA signs, so the owner of a CA can
            // read its encrypted traffic. No schema step seeds it: only a
            // holder of '*' has it until an administrator grants it.
            'certificate' => ['view', 'create', 'edit', 'delete'],
            // Quick Registration Profiles (#2201). A profile decides how a
            // machine that boots with `regprofile=<slug>` is named, imaged
            // and grouped. No schema step seeds it, as for `software`: only a
            // holder of '*' has it until an administrator grants it.
            'regprofile' => ['view', 'create', 'edit', 'delete'],
            // Hardware models (#2651, ADR 0056). The catalog decides which
            // model inventory gives a host, and a later release lets a model
            // carry policy. No schema step seeds it, as for `software`: only
            // a holder of '*' has it until an administrator grants it. Setting
            // the model of one host needs host.edit, not this node.
            'hardwaremodel' => ['view', 'create', 'edit', 'delete'],
            // WinPE boot media (#2914). A holder uploads files that a client
            // boots without a login. No schema step seeds it, as for
            // `software`: only a holder of '*' has it until an administrator
            // grants it. No role gains it on upgrade.
            'winpe' => ['view', 'create', 'edit', 'delete'],
            'printer' => ['view', 'create', 'edit', 'delete'],
            'module' => ['view', 'create', 'edit', 'delete'],
            // `export` is the password-hash column of the user export
            // (GH-1987), not the export itself: the plain CSV carries nothing
            // user.view cannot already read, so it stays on view. The hashes
            // are offline-crackable, and "may list the users" is not "may
            // take every password away to crack". Deny by default, as
            // system.export arrived: no schema step seeds it, so only a
            // holder of '*' has it until an administrator grants it.
            'user' => ['view', 'create', 'edit', 'delete', 'export'],
            // API tokens are their own node rather than an extension of
            // user.*, because "can edit users" and "can inventory every API
            // credential on this server" are different powers and only one
            // of them is a credential census.
            //
            // The four actions are deliberately separate, and delete is the
            // one to hand out narrowly: DISABLE IS REVERSIBLE AND DELETE IS
            // NOT. A mass-disable is downtime somebody undoes with one
            // click; a mass-delete means every integration on the estate
            // needs a fresh token minted and redeployed to wherever it is
            // configured, and nothing can bring the old ones back. Same
            // grant for both would price them the same.
            //
            // create is issuing on behalf of another user -- see
            // ApiTokenManagement::index(), which hands the plaintext
            // to the issuer rather than the owner, which is why it is not
            // folded into edit.
            'apitoken' => ['view', 'create', 'edit', 'delete'],
            // OAuth clients (ADR 0054). A machine client is bound to one
            // API-only user and trades a secret for a short-lived token.
            // Its own node for the reason apitoken is: "can edit users" is
            // not "can mint a credential". No schema step seeds it: only a
            // holder of '*' has it until an administrator grants it. A client
            // can never hold it (CLIENT_EXCLUDED_NODES).
            'oauthclient' => ['view', 'create', 'edit', 'delete'],
            // Outbound webhooks (ADR 0051 section 6). An endpoint is a URL
            // that FOG sends task outcomes to, signed with a secret. No
            // schema step seeds it, as for `software`: only a holder of '*'
            // has it until an administrator grants it to a role.
            'webhook' => ['view', 'create', 'edit', 'delete'],
            // Reveal PIN (#2213): read an image boot PIN again. Requesting,
            // listing and revoking stay on task.task; showing a credential
            // that was already issued is a different power, so it has its
            // own grant. No schema step seeds it, as for `software`: a
            // holder of '*' (administrators) has it until a role is given it.
            'bootpin' => ['reveal'],
            // Pull images to an independent FOG server (ADR 0055, D2). The
            // token holds the bytes of every image its owner may see in
            // scope, so it is its own node, not image.*: a role that holds
            // image.* must not gain them on upgrade. No schema step seeds
            // it, as for `software`: only a holder of '*' has it until an
            // administrator grants it.
            'imagetransfer' => ['pull'],
            'snapintransfer' => ['pull'],
            'printercatalog' => ['export'],
            'agentpeer' => ['read'],
            // Approve, exclude or clear a firmware release (#2457, phase 3).
            // One approval flashes the whole fleet, so it is its own grant.
            // No schema step seeds it: only a holder of '*' has it until an
            // administrator grants it.
            'firmware' => ['approve'],
            'usergroup' => ['view', 'create', 'edit', 'delete'],
            // GLOBAL saved grid filters only.
            //
            // The node governs the shared namespace, not filters in general.
            // Anybody signed in may create, rename, delete and SHARE their
            // own filters without holding anything here: those reach only the
            // people they name, the route derives the owner from the session,
            // and requiring a grant would silently remove the feature from
            // everyone on upgrade until roles were edited.
            //
            // A global filter is different in kind: it appears in every
            // user's picker on that grid, so somebody has to be trusted with
            // it. Split three ways for the same reason apitoken is --
            // removing a filter the whole site has built a habit around is a
            // bigger act than adding one, and 'view' is absent because
            // everyone can already see a global filter by definition.
            'savedfilter' => ['create', 'edit', 'delete'],
            'role' => ['view', 'create', 'edit', 'delete'],
            // Sites came in from the site plugin. The node keeps the name
            // the plugin registered so grants written against it survive
            // the move -- a rename here would silently drop every existing
            // site.* permission on upgrade.
            'site' => ['view', 'create', 'edit', 'delete'],
            'storagenode' => ['view', 'create', 'edit', 'delete'],
            // Turn a share that root marked on a node on or off (#3818, ADR
            // 0068). "on" opens a folder to the network, so it is its own
            // node, not an action of storagenode: a role that holds
            // storagenode.* must not gain it on upgrade. No schema step seeds
            // it: only a holder of '*' has it until an administrator grants it.
            'nodeshare' => ['switch'],
            'storagegroup' => ['view', 'create', 'edit', 'delete'],
            'ipxe' => ['view', 'create', 'edit', 'delete'],
            // The post-download and post-init script editor (#2322). A script
            // runs as root in FOS on every host that deploys, so
            // postdownload.edit equals admin. No schema step seeds it, so
            // only '*' holders get it until an administrator grants it.
            'postdownload' => ['view', 'edit'],
            // The FOS secret store (#2607). A secret reaches FOS for the
            // root-run scripts, and the value is write-only: view lists the
            // names, create adds a name, edit replaces a value, delete
            // removes a name, and none of them reads a value back. No schema
            // step seeds it, so only '*' holders get it until an
            // administrator grants it.
            'fossecret' => ['view', 'create', 'edit', 'delete'],
            // Remote FOG Servers (ADR 0055, slice 3b). A row holds the API
            // token of another FOG server, and a pick pulls that server's
            // image bytes onto this one. No schema step seeds it, so only
            // '*' holders get it until an administrator grants it. Pick also
            // needs image.create (see SUB_OVERRIDES).
            'remoteserver' => ['view', 'create', 'edit', 'delete'],
            // Storage Sync (#2322). syncpath.edit decides which storage
            // group's root-run scripts replace which other groups', so it
            // equals admin. No schema step seeds it, so only '*' holders get
            // it until an administrator grants it. create and delete add and
            // remove the items an administrator owns (#2336). They equal
            // admin too: an item names a folder that is copied to every
            // node. The built-in items are never deleted.
            'syncpath' => ['view', 'create', 'edit', 'delete'],
            // create/edit/delete are here because they are REACHABLE, not
            // because anything new was opened up. Eleven classes map onto
            // this node -- task, tasklog, taskstate, tasktype, snapinjob,
            // snapintask, scheduledtask, multicastsession and friends -- and
            // the generic CRUD routes have always answered for all of them.
            // Undeclared, they could be performed only by a holder of '*'
            // and granted to nobody, because assertCanGrant() refuses a
            // permission the registry cannot name. Declaring them takes
            // nothing away and makes them delegable.
            'task' => ['view', 'create', 'edit', 'delete', 'task'],
            // Which task types a role may start (GH-1878). host.task,
            // group.task and image.task say a user may task the object;
            // this says WHICH task. Without it, a role that may deploy may
            // also capture and wipe.
            //
            // One action per task type, keyed by ttID: 'tasktype.1' is
            // Deploy. The ID and not the name, because the TaskType plugin
            // lets an administrator rename a type, and a rename must not
            // drop every grant of it. Each place that shows a grant to a
            // person reads the current name from taskTypeNames().
            //
            // Empty here and filled by registry(), because the types are
            // rows: plugins and the TaskType plugin add them. This method
            // stays DB-free. A type added later is denied to a role that
            // lists types one by one, and granted to a role that holds
            // 'tasktype.*'. Schema step 441 gave 'tasktype.*' to every role
            // that could start a task before this node existed.
            'tasktype' => [],
            'service' => ['view', 'edit'],
            // Same reason: hookevent, notifyevent, oui and setting all map
            // here and all four take create/join/delete.
            'settings' => ['view', 'create', 'edit', 'delete'],
            // history is the one report-entity class that is also a
            // writable table.
            'report' => ['view', 'create', 'edit', 'delete'],
            // User tracking is a movement log for named people, not a
            // report about equipment, and it is split out of `report` for
            // that reason alone (ADR 0023). Everything that reads it -- the
            // Hosts And Users report, the Login History tabs on host and
            // group, the REST class -- resolves here. No `create`: rows come
            // from the fog-client's own endpoint, which is node `client` and
            // permission-exempt, so nothing legitimate POSTs one.
            'usertracking' => ['view'],
            // The activity viewer. A node of its own rather than an alias
            // onto 'report': aliasing would hand every existing report.view
            // holder the log viewer as a side effect of an upgrade, which is
            // a widening nobody asked for. New node, nobody holds it, only
            // '*' works until an administrator grants it -- deny by default,
            // the same stance the rest of this registry takes.
            'activity' => ['view'],
            // The audit trail. `manage` is separate from `view` because the
            // two are different powers: reading who did what, and changing
            // how long that record is kept. ADR 0021 Decision 9 rejected
            // gating retention on `settings.edit` -- SIX page nodes map onto
            // that one permission (about, apidocs, hookevent, notifyevent,
            // oui, setting), so "may shorten the audit window" and "may edit
            // the OUI table" would have been the same grant. Grant `view`
            // narrowly: an audit row necessarily discloses attempted
            // usernames.
            'audit' => ['view', 'manage'],
            // The agent's half of that trail, read by host. Its OWN node
            // rather than an alias onto `audit`: ADR 0021 made audit.view
            // narrow because the audit log discloses attempted usernames and
            // refusals, and agent rows are enrollments, inventories and task
            // results a machine reported -- a different disclosure with a
            // different audience. Aliasing would force anyone who may see
            // what an agent did to also see every failed sign-in.
            //
            // `view` only. Nothing here writes: auditlog has no create,
            // update or delete route anywhere in FOG (ADR 0021 Decision 8).
            'agentactivity' => ['view'],
            // The log viewer. Third sibling under Logging, and the one that
            // shipped without an entry here when it moved to its own node
            // (#1507) -- so it fell into "a node absent from the registry is
            // left alone" above, and a '*' holder saw "Create New Logviewer"
            // and "List All Logviewers" in the sidebar for a page that only
            // ever implements index(). No `manage`: unlike audit, there is no
            // retention window or other setting to gate separately from
            // reading it.
            'logviewer' => ['view'],
            // `install` is uploading an archive -- new executable code on
            // the server, deliberately its own permission (ADR 0009).
            // create/delete are the plugin ROW, which is how one is switched
            // on and off; they were routable and undeclared, which had the
            // effect of making the lesser power the harder one to grant.
            'plugin' => ['view', 'create', 'edit', 'delete', 'install'],
            // The whole-database dump, split out of settings.edit (GH-1410).
            // It is not a settings read: the dump is every row of all 70
            // tables, so it hands over users.uPass and uAPIToken,
            // apiTokens.atHash, userAuths' hashes, every host's
            // hostSecToken and hostADPass, nfsGroupMembers' credentials and
            // every globalSettings value -- FOG_NODE_API_KEY and the LDAP
            // bind password included. It is the one route that bypasses the
            // API's own data protection: unfilterableFields() refuses
            // token/password filters, maskSensitiveSetting() strips values
            // by name, and Route::$sensitiveSettings says of
            // FOG_NODE_API_KEY that "it is a shared HMAC secret, so it must
            // not be readable over REST". This returns it in the clear.
            //
            // So it is a credential multiplier rather than a data read:
            // compromise of one token yields every credential in the
            // deployment, plus persistence that survives rotating the token
            // that got in. "May change a setting" is not self-evidently
            // "may take a copy of every secret in the estate", and SIX page
            // nodes already map onto settings.edit.
            //
            // Deny by default, exactly as `activity` and `audit.manage`
            // were introduced: no schema step seeds it, so only a holder of
            // '*' has it until an administrator grants it. A role holding
            // settings.edit and nothing else LOSES the export on upgrade,
            // which is the point of the change.
            //
            // It also fixes the audit trail as a side effect: _auditGate()
            // records the permission string, so the row now says the whole
            // database left the server instead of saying settings.edit.
            //
            // `pki` joins it for the same reason and arrives the same way.
            // It decides what certificate authorities this host trusts --
            // an imported root reaches the OS trust store, so every
            // server-side HTTPS call on the box accepts anything it signs --
            // and it writes the three install preferences that decide
            // whether FOG re-issues the admin's web certificate. Deny by
            // default: no schema step seeds it, so until an administrator
            // grants it only a holder of '*' has it, and a role holding
            // settings.edit and nothing else LOSES nothing it ever had,
            // because the page could not do any of this before.
            // `metrics.view` (ADR 0067) reads the Prometheus metrics, which
            // count the whole server and not one site. The action holds a
            // dot, so a permission is split at the FIRST one. Deny by default
            // as well: no schema step seeds it.
            'system' => ['export', 'pki', 'metrics.view'],
            // Making and removing a VLAN interface on this server (#2313).
            // It changes the server's own network, so it is not a settings
            // grant: "may edit a setting" is not "may add an interface that
            // the daemon applies as root", and SIX page nodes already map
            // onto settings.edit. One action, held for both the page's read
            // and its writes, because the page lists the interfaces and the
            // addresses of the host. Deny by default, as `system.pki` was:
            // no schema step seeds it, so only a holder of '*' has it until
            // an administrator grants it.
            // `dns` joins it (#2313): adding or removing a server name issues
            // the web certificate again and rewrites the vhost. The page read
            // stays on settings.view; only the write takes it. Deny by default
            // in the same way: no schema step seeds it.
            // `leaseimport` (forum 18347) is the one permission of the route
            // that takes the leases of an external DHCP server. It reads
            // nothing and reaches no other route. Deny by default as well.
            'network' => ['vlan', 'dns', 'leaseimport'],
            // Impersonation (ADR 0033). ONE action, and it is `start` --
            // there is deliberately no `impersonate.end`, because ending is
            // never checked against anything. A user holding no roles is a
            // legitimate target, and a gated exit would trap the
            // administrator inside them.
            //
            // Deny by default, the same way `system.export` and
            // `audit.manage` arrived: no schema step seeds it, so until an
            // administrator grants it only a holder of '*' can impersonate
            // anybody. Being able to administer users is NOT the same power
            // as being able to become one, and an install that never wants
            // this gets it by doing nothing.
            //
            // Holding it is necessary and nowhere near sufficient:
            // Identity::refusalReason() still requires the target's
            // permissions AND their sites to nest inside the holder's.
            'impersonate' => ['start']
        ];
    }
    /**
     * Is this registry node owned by core rather than by a plugin?
     *
     * @param string $node the registry node (e.g. 'host')
     *
     * @return bool
     */
    public static function isCoreOwnedNode($node)
    {
        $node = strtolower(trim((string)$node));
        if ('' === $node) {
            return false;
        }
        return array_key_exists($node, self::coreRegistry());
    }
    /**
     * Get the union of a user's permissions across all assigned roles.
     *
     * @param int $userID the user id (defaults to the current user)
     *
     * When the request authenticated with an API token that carries a scope
     * list (ADR 0052), the owner's permissions are narrowed to that list.
     * The narrowing happens here, after the cache is read and written, so
     * $_permCache holds the owner's UNNARROWED list. It applies only to the
     * token's owner; a question about any other user is not narrowed.
     *
     * @return array permission strings; empty = no access.
     */
    public static function getPermissions($userID = null)
    {
        if (null === $userID) {
            $userID = (
                self::$FOGUser && self::$FOGUser->isValid() ?
                (int)self::$FOGUser->get('id') :
                0
            );
        }
        $userID = (int)$userID;
        $perms = self::ownerPermissions($userID);
        $scopes = TokenScope::scopesFor($userID);
        return null === $scopes ? $perms : self::narrow($perms, $scopes);
    }
    /**
     * Narrows an owner's permission list to a token's scope list.
     *
     * Pure. A scope never grants what the owner does not hold, so a role
     * change that removes a permission narrows the token too, and one that
     * adds a permission never widens it.
     *
     * @param array $owner  the owner's permission strings
     * @param array $scopes the token's scope strings; [] denies everything
     *
     * @return array permission strings
     */
    public static function narrow(array $owner, array $scopes)
    {
        $out = [];
        $ownerAll = in_array('*', $owner, true);
        foreach ($scopes as $scope) {
            $scope = (string)$scope;
            // Scope '*': the token may do whatever the owner may, so it
            // keeps the owner's list whole, wildcards included.
            if ('*' === $scope) {
                foreach ($owner as $p) {
                    $out[] = $p;
                }
                continue;
            }
            $parts = self::splitPermission($scope);
            // Not 'node.action' and not '*': it grants nothing.
            if (null === $parts) {
                continue;
            }
            list($node, $action) = $parts;
            if ('*' === $action) {
                // 'node.*' is kept whole when the owner holds '*' or
                // 'node.*': the token then follows the owner's own grant,
                // including an action added to the node later.
                if ($ownerAll || in_array($scope, $owner, true)) {
                    $out[] = $scope;
                    continue;
                }
                // The owner holds only some actions on the node, so the
                // token gets exactly those and never the wildcard.
                foreach ($owner as $p) {
                    $held = self::splitPermission((string)$p);
                    if (null !== $held && $held[0] === $node) {
                        $out[] = $p;
                    }
                }
                continue;
            }
            // 'node.action': kept only when the owner holds it, by '*',
            // by 'node.*' or by name. A scope never adds to the owner.
            if ($ownerAll
                || in_array("{$node}.*", $owner, true)
                || in_array($scope, $owner, true)
            ) {
                $out[] = $scope;
            }
        }
        return array_values(array_unique($out));
    }
    /**
     * Splits a 'node.action' permission string.
     *
     * @param string $perm the permission string
     *
     * @return array|null [node, action], or null when there is no '.'
     */
    public static function splitPermission($perm)
    {
        $perm = (string)$perm;
        $node = strstr($perm, '.', true);
        if (false === $node) {
            return null;
        }
        return [$node, substr($perm, strlen($node) + 1)];
    }
    /**
     * Does a permission list hold a permission?
     *
     * The same grammar as can()'s match: '*' covers everything, an exact
     * string covers itself, 'node.*' covers 'node.action'. A 'node.*' query
     * is covered by '*' or 'node.*'; a '*' query only by '*'.
     *
     * @param array  $perms the permission strings held
     * @param string $perm  the permission asked about
     *
     * @return bool
     */
    public static function covers(array $perms, $perm)
    {
        $perm = (string)$perm;
        if (in_array('*', $perms, true)) {
            return true;
        }
        if ('*' === $perm) {
            return false;
        }
        if (in_array($perm, $perms, true)) {
            return true;
        }
        $parts = self::splitPermission($perm);
        return null !== $parts
            && '*' !== $parts[1]
            && in_array("{$parts[0]}.*", $perms, true);
    }
    /**
     * The owner's permissions, never narrowed by an API token's scope list.
     *
     * @param int $userID the user id
     *
     * @return array permission strings; empty = no access.
     */
    public static function ownerPermissions($userID)
    {
        $userID = (int)$userID;
        if ($userID < 1) {
            // No identity: grant nothing. Authentication gates should have
            // already rejected the request before any permission check.
            return [];
        }
        if (array_key_exists($userID, self::$_permCache)) {
            return self::$_permCache[$userID];
        }
        // Effective permissions are the union of roles assigned directly to
        // the user and roles assigned to any group the user belongs to. The
        // LEFT JOIN on rolePermissions keeps a row for a role that grants
        // nothing (rpName NULL) rather than dropping the assignment; the
        // group arm's inner JOIN yields a row only once a role actually
        // reaches the user through a group, so a role-less group confers
        // nothing. Either way an empty result means no access.
        $sql = 'SELECT `rpName` '
            . 'FROM `roleUserAssoc` '
            . 'LEFT JOIN `rolePermissions` ON `rpRoleID` = `ruaRoleID` '
            . 'WHERE `ruaUserID` = :userid '
            . 'UNION '
            . 'SELECT `rpName` '
            . 'FROM `userGroupMembers` '
            . 'JOIN `roleUserGroupAssoc` ON `rugGroupID` = `ugmGroupID` '
            . 'LEFT JOIN `rolePermissions` ON `rpRoleID` = `rugRoleID` '
            . 'WHERE `ugmUserID` = :usergroupid';
        $res = self::$DB->query(
            $sql,
            [],
            ['userid' => $userID, 'usergroupid' => $userID]
        );
        $rows = empty($res->error)
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : [];
        // A failed read grants nothing, but it is not "holds nothing". The
        // answer is not cached: the next read may succeed. A failed fetch
        // sets the error too.
        if (!empty($res->error)) {
            self::$_unreadablePerms[$userID] = true;
            return [];
        }
        unset(self::$_unreadablePerms[$userID]);
        if (!is_array($rows) || count($rows) < 1) {
            // Zero role assignments, direct or group-sourced, grants
            // nothing. This used to mean "implicit administrator" so that
            // adopting RBAC could not lock an install out before any role
            // was assigned; schema step 316 turned every account that
            // relied on that into an explicit role, so the fallback has
            // done its job and is gone.
            //
            // Deny is what makes the rest of the system trustworthy: while
            // the fallback existed, removing a user's last role promoted
            // them instead of restricting them, and every guard against
            // that had to be remembered by each caller rather than being a
            // property of the resolver.
            return self::$_permCache[$userID] = [];
        }
        $perms = [];
        foreach ($rows as $row) {
            $name = trim((string)($row['rpName'] ?? ''));
            // A reserved name (unmapped / adminonly) is never honored, even
            // if a row already holds one: it came from a direct DB write or
            // from a plugin on a release that did not refuse it. Only '*'
            // satisfies the sentinels, so "no role holds them" is a property
            // of the resolver, not only of the writers.
            if ('' !== $name && !self::_isReservedName($name)) {
                $perms[] = $name;
            }
        }
        return self::$_permCache[$userID] = array_values(
            array_unique($perms)
        );
    }
    /**
     * Does the user hold the given permission?
     *
     * @param string|null $perm   permission string ('host.edit'); null or
     *                            empty = nothing required (allowed)
     * @param int|null    $userID the user id (defaults to current user)
     *
     * @return bool
     */
    public static function can($perm, $userID = null)
    {
        if (null === $perm || '' === $perm) {
            return true;
        }
        $node = strstr($perm, '.', true);
        // A permission naming an action its node does not declare is not a
        // permission. It used to be answered TRUE for a holder of '*', which
        // is how "Create New Audit" reached the sidebar: audit declares
        // ['view', 'manage'], the menu builder asked can('audit.create'),
        // and an administrator was waved through to a sub the page does not
        // implement. Nobody else could ever have satisfied it -- the string
        // is ungrantable, because assertCanGrant() checks this same registry
        // -- so the old answer made '*' mean "yes" rather than "holds every
        // permission there is".
        //
        // Checked BEFORE '*' deliberately, and it is the only check that
        // runs ahead of it.
        //
        // A node absent from the registry is left alone rather than denied.
        // That is not laxity: resolvePagePermission() and
        // resolveApiPermission() already answer 'unmapped.<node>' for
        // anything unclaimed, which is ungrantable by construction and
        // therefore already administrator-only. Denying here as well would
        // lock a plugin page out of its own author's hands.
        //
        // tests/permission-actions-declared.test.php holds the other end:
        // every routable operation must resolve to a declared action, so a
        // new class or route cannot quietly become administrator-only again.
        if (false !== $node) {
            $registry = self::registry();
            if (isset($registry[$node])
                && !in_array(
                    substr($perm, strlen($node) + 1),
                    (array)$registry[$node],
                    true
                )
            ) {
                return false;
            }
        }
        // ADR 0054 D3: a token an OAuth client issued never writes to the
        // credential-management nodes, whatever its scope list says. Checked
        // before '*' on purpose, so a hand-edited scope of '*' or 'user.*'
        // cannot reach it. Reads stay with the scope list, which the create
        // rule already keeps off these nodes. The flag is request-scoped
        // (TokenScope), and a question about another user is not this
        // request's token.
        if (false !== $node
            && in_array($node, self::CLIENT_EXCLUDED_NODES, true)
            && 'view' !== substr($perm, strlen($node) + 1)
            && TokenScope::isClientToken($userID)
        ) {
            return false;
        }
        $perms = self::getPermissions($userID);
        if (in_array('*', $perms, true)
            || in_array($perm, $perms, true)
        ) {
            return true;
        }
        return false !== $node
            && in_array("{$node}.*", $perms, true);
    }
    /**
     * Refuse the request unless the current user holds a permission.
     *
     * For a check inside a handler, after the route gate has passed: "may
     * this user also do X". Those used to be can(), then a throw, and wrote
     * no audit row, so an administrator could not see in the audit log that
     * somebody tried (#2559). The refusal is recorded through _auditGate(),
     * the same writer the route gates use, with the type `access.inline`.
     * An allowed check writes nothing: the route gate already recorded the
     * request.
     *
     * Throws with code 403, which RouteProblem::caught() sends as is and the
     * page handlers report as the error, the same as assertTaskType().
     *
     * @param string $perm    the permission ('host.delete')
     * @param string $message the refusal the user reads; '' for the
     *                        generic one
     *
     * @throws \Exception when the user does not hold the permission
     *
     * @return void
     */
    public static function assertPermission($perm, $message = '')
    {
        if (self::refuses($perm)) {
            $text = '' !== (string)$message
                ? (string)$message
                : _('You do not have permission to perform this action.');
            self::_throwForbidden($text, $perm);
        }
    }
    /**
     * assertPermission() for a rule that a model's save() enforces.
     *
     * A daemon, the installer or a machine request saves the same models with
     * no signed-in user, so there is nobody to refuse. The same exception as
     * assertCanAssignRoles().
     *
     * @param string $perm    the permission ('host.delete')
     * @param string $message the refusal the user reads
     *
     * @throws \Exception code 403 when a signed-in user lacks the permission
     *
     * @return void
     */
    public static function assertActorPermission($perm, $message)
    {
        if (self::_hasActor()) {
            self::assertPermission($perm, $message);
        }
    }
    /**
     * Throws the 403 for a refused permission (scorecard row 75).
     *
     * The scope rides on the exception when a token's scope list is the
     * reason, so a later, unrelated 403 cannot pick it up.
     * ScopeMissException is an \Exception, so every existing catch still
     * matches; the message and code are the same either way.
     *
     * @param string   $text   the refusal the user reads
     * @param string   $perm   the permission that was refused
     * @param int|null $userID the user the check was about; null is the
     *                         acting user
     *
     * @throws \Exception always
     *
     * @return void
     */
    private static function _throwForbidden($text, $perm, $userID = null)
    {
        $scope = self::scopeMissFor($perm, $userID);
        if (null !== $scope) {
            throw new ScopeMissException(
                $text,
                HTTPResponseCodes::HTTP_FORBIDDEN,
                $scope
            );
        }
        throw new \Exception($text, HTTPResponseCodes::HTTP_FORBIDDEN);
    }
    /**
     * Does the current user lack a permission? Records the refusal if so.
     *
     * For an inline refusal that answers with its own body (a JSON error, a
     * warning box, a code-0 throw) rather than the 403 exception that
     * assertPermission() throws. The caller keeps its own answer and writes
     * `if (Authorization::refuses('x')) { ... }`. It writes the `inline`
     * DENIED row (#2559) through recordInlineDenied(), the one writer of
     * that row, and assertPermission() uses it.
     * Unlike a try around assertPermission(), a failure inside can() is not
     * caught here, so a database fault is never turned into a refusal.
     *
     * @param string $perm the permission ('host.delete')
     *
     * @return bool true when the user lacks it, and a DENIED row was written
     */
    public static function refuses($perm)
    {
        if (self::can($perm)) {
            return false;
        }
        $node = strstr((string)$perm, '.', true);
        self::recordInlineDenied(
            $perm,
            false !== $node ? $node : (string)$perm
        );
        return true;
    }
    /**
     * Write the `access.inline` DENIED audit row (#2559).
     *
     * The one writer of that row. refuses() uses it for a permission check,
     * and a handler that refuses on its own rule (a client the actor may not
     * hand over) calls it with the permission, the subject type and the
     * subject id, so the row has one shape.
     *
     * @param string $perm    the permission the refusal is recorded under
     * @param string $subject the subject type ('host', 'oauthclient')
     * @param int    $id      the subject id, 0 when there is none
     *
     * @return void
     */
    public static function recordInlineDenied($perm, $subject, $id = 0)
    {
        self::_auditGate($perm, Audit::DENIED, 'inline', $subject, $id);
    }
    /**
     * Resolve a management page request to a required permission.
     *
     * Resolution order: node-independent sub override; exempt node ->
     * null; node alias; a report's REPORT_NODES entry (a full permission
     * there is returned as written); unregistered node ->
     * 'unmapped.<node>' (deny to all but '*'); explicit sub override;
     * naming convention on the base sub; fallback GET -> view, POST ->
     * edit (a convention miss can never let a view-only user write).
     * A write on the Task Type Edit page resolves to 'tasktype.*' for a user
     * who may not start every task type.
     *
     * @param string    $node   the page node (base value, e.g. 'host')
     * @param string    $sub    the base sub (without Ajax/Post suffix)
     * @param bool|null $isPost is this a state-changing POST request
     *                          (defaults to the actual request method)
     *
     * @return string|null the required permission, or null = no check
     */
    public static function resolvePagePermission($node, $sub, $isPost = null)
    {
        if (null === $isPost) {
            $isPost = 'POST' === strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
        }
        // Kept before the lowercasing below: the report selector is base64
        // and base64 is case-sensitive.
        $rawSub = (string)$sub;
        $node = strtolower(trim((string)$node));
        $sub = strtolower(trim((string)$sub));
        // A request can name the handler itself (sub=approvePost). It needs
        // the permission of the sub it handles (approve), not the default
        // answer for a name that the maps below do not hold.
        $sub = (string)preg_replace('/(?<=.)(?:ajax|post)+$/', '', $sub);
        // The shared grid can be opened with a supported view grant.
        if ('recyclebin' === $node && in_array($sub, ['', 'index', 'list', 'recyclebinlist'], true)) {
            foreach (\FOG\Items\RecycleBin::types() as $type) {
                $permission = $type['node'] . '.view';
                if (self::can($permission)) {
                    return $permission;
                }
            }
            return 'ipxe.view';
        }
        if ('recyclebin' === $node
            && in_array($sub, ['recyclebinrestore', 'recyclebinpurge'], true)
        ) {
            return self::_recycleBinPermission('recyclebinrestore' === $sub);
        }
        $globals = self::GLOBAL_SUB_OVERRIDES;
        if (isset($globals[$sub])) {
            return $globals[$sub];
        }
        if ('' === $node || in_array($node, self::exemptNodes(), true)) {
            return null;
        }
        $aliases = self::NODE_ALIASES;
        if (isset($aliases[$node])) {
            $node = $aliases[$node];
        }
        if ('report' === $node) {
            $node = self::_reportNode($rawSub);
            // A full permission in REPORT_NODES is the answer as written;
            // the sub-to-action mapping below would turn it back into view.
            if (false !== strpos($node, '.')) {
                return $node;
            }
        }
        $registry = self::registry();
        if (!isset($registry[$node])) {
            // A page node nothing claims. This used to return null, which
            // means "no check", so a plugin page whose author never fired
            // PERMISSION_REGISTRY_DATA was reachable by every authenticated
            // user at every verb -- view, edit and delete alike -- while the
            // plugin's REST classes covering the same data were already
            // denied. resolveApiPermission() closed that hole on the API
            // side; this is the page side of the same stance.
            //
            // Deny by requiring a permission no role can be granted: the
            // registry has no 'unmapped' node, so assertCanGrant() refuses
            // to issue it and only a holder of '*' satisfies it. An
            // administrator keeps working, a restricted role loses the free
            // pass, and the log line names the node so the plugin author
            // knows exactly what to register.
            //
            // Nothing on a stock install lands here: every core page node is
            // in the registry, EXEMPT_NODES or NODE_ALIASES, and all 14
            // shipped plugins register their node.
            //
            // The menu build resolves a permission per entry per page load,
            // so the diagnostic is emitted once per node per request.
            if (!isset(self::$_unmappedLogged[$node])) {
                self::$_unmappedLogged[$node] = true;
                error_log(
                    sprintf(
                        '%s: %s. %s',
                        _('Page node is not registered as a permission node'),
                        $node,
                        _('Only administrators may use it until the plugin '
                            . 'registers a matching permission node.')
                    )
                );
            }
            return 'unmapped.' . $node;
        }
        $overrides = self::SUB_OVERRIDES;
        if (isset($overrides[$node][$sub])) {
            $override = $overrides[$node][$sub];
            if (is_array($override)) {
                return $override[$isPost ? 'POST' : 'GET'];
            }
            return $override;
        }
        $perm = "{$node}." . self::_subToAction($sub, $isPost);
        // The page of the Task Type Edit plugin follows the rule of the API
        // (#4216): a task type decides what its tasks do on a computer, so a
        // write of one also needs the right to start every type. can()
        // refuses this string to everyone, and only a user without that
        // right gets it here, so the caller refuses, hides the menu entry
        // and writes the audit row.
        if ('tasktypeedit' === $node
            && '.view' !== substr($perm, -5)
            && !self::canEveryTaskType()
        ) {
            return 'tasktype.*';
        }
        return $perm;
    }
    /**
     * Which registry node gates the report this request selected.
     *
     * `f` arrives two ways and both have to work: in the query string for a
     * real request (`?node=report&sub=file&f=...`, and the report grids
     * append it to their AJAX URL too), and folded into the sub itself for
     * the sidebar, which builds keys of the form `file&f=<base64>` and asks
     * for a permission per entry so it can hide the ones the user lacks.
     *
     * @param string $rawSub the sub exactly as passed, before lowercasing
     *
     * @return string the registry node, or a full permission when the
     *                REPORT_NODES entry is one; 'report' when nothing maps
     */
    private static function _reportNode($rawSub)
    {
        $f = '';
        if (preg_match('#(?:^|[?&])f=([A-Za-z0-9+/=]+)#', $rawSub, $m)) {
            $f = $m[1];
        }
        if ('' === $f) {
            $f = (string)filter_input(INPUT_GET, 'f');
        }
        if ('' === $f) {
            return 'report';
        }
        // Strict decode: a value that is not base64 at all selects no
        // report, and must not be allowed to resolve to one by accident.
        $name = base64_decode($f, true);
        if (false === $name) {
            return 'report';
        }
        $name = str_replace(' ', '_', strtolower(trim($name)));
        $map = self::REPORT_NODES;

        return $map[$name] ?? 'report';
    }
    /**
     * The permission a Recently Deleted restore or purge needs, from the
     * type of the selected deletedObjects row.
     *
     * Restore creates an object, so it needs `<type>.create`. A purge needs
     * `<type>.delete`. The type comes from the row itself, never from the
     * request, and only a type in RecycleBin::types() resolves. A missing
     * row, a bad ID or an unknown type resolves to a permission no role can
     * hold, as an unregistered page node does.
     *
     * @param bool $restore true for a restore, false for a purge
     *
     * @return string
     */
    private static function _recycleBinPermission($restore)
    {
        $deny = 'unmapped.recyclebin';
        $ids = filter_input(
            INPUT_POST,
            'remitems',
            FILTER_VALIDATE_INT,
            FILTER_REQUIRE_ARRAY
        );
        if (!is_array($ids) || 1 !== count($ids) || (int)reset($ids) < 1) {
            return $deny;
        }
        try {
            $res = self::$DB->query(
                'SELECT `doType` FROM `deletedObjects` WHERE `doID` = :id',
                [],
                [':id' => (int)reset($ids)]
            );
            $row = false === $res->error
                ? $res->fetch(\PDO::FETCH_ASSOC)->get()
                : null;
        } catch (\Exception $e) {
            return $deny;
        }
        $type = is_array($row) ? (string)($row['doType'] ?? '') : '';
        $types = \FOG\Items\RecycleBin::types();
        if (!isset($types[$type])) {
            return $deny;
        }
        return $types[$type]['node'] . ($restore ? '.create' : '.delete');
    }
    /**
     * Map a base sub name to an action by naming convention.
     *
     * @param string $sub    the lowercased base sub
     * @param bool   $isPost is this a state-changing POST request
     *
     * @return string one of view|create|edit|delete|task
     */
    private static function _subToAction($sub, $isPost)
    {
        foreach (['add', 'import', 'create', 'upload'] as $prefix) {
            if (0 === strpos($sub, $prefix)) {
                return 'create';
            }
        }
        if (0 === strpos($sub, 'delete')) {
            return 'delete';
        }
        foreach (['deploy', 'multicast', 'task'] as $prefix) {
            if (0 === strpos($sub, $prefix)) {
                return 'task';
            }
        }
        if ('wakeemup' === $sub) {
            return 'task';
        }
        if ('' === $sub
            || in_array($sub, ['list', 'search', 'membership'], true)
            || 0 === strpos($sub, 'export')
            || 0 === strpos($sub, 'get')
        ) {
            return 'view';
        }
        return $isPost ? 'edit' : 'view';
    }
    /**
     * Records a guard refusing an operation.
     *
     * The three assert* guards below are not permission checks -- they are
     * the standing invariants that stop FOG being locked out of itself and
     * stop a role granting a permission that does not exist. A refusal
     * throws, the caller turns it into an error message, and until now
     * nothing anywhere recorded that somebody tried.
     *
     * These are the rows most worth having (ADR 0021 merge 5): an attempt to
     * delete the last administrator is either a mistake worth knowing about
     * or an attack, and neither leaves any other trace.
     *
     * The reason IS recorded here, unlike a failed login. There is no
     * enumeration risk in "this would leave no administrator" -- the caller
     * is already authenticated and is being told the reason on screen.
     * Untranslated, because alText is machine detail; the sentence a person
     * reads is the exception's, built in their own locale.
     *
     * @param string $type    the event type
     * @param string $why     untranslated machine detail
     * @param string $subject the class involved, if any
     * @param array  $ids     the rows involved, if any
     *
     * @return void
     */
    private static function _auditRefusal(
        $type,
        $why,
        $subject = '',
        $ids = []
    ) {
        Audit::record(
            [
                'type' => $type,
                'outcome' => Audit::DENIED,
                'subjectType' => $subject,
                // One id means one subject; several mean the count is the
                // fact, and the ids belong in the change rows a refused
                // operation never gets to write.
                'subjectID' => 1 === count((array)$ids)
                    ? (int)reset($ids)
                    : 0,
                'affectedCount' => count((array)$ids),
                'text' => (string)$why,
                'renderable' => 1
            ]
        );
    }
    /**
     * Writes the audit header for one authorization decision.
     *
     * THIS is the audit seam, and the reason it is not FOGController::save()
     * is worth keeping next to the code (ADR 0021 Decision 2). save() audits
     * by side effect rather than by intent: a denial never reaches it,
     * because the save never happens; one UI action is a dozen save() calls
     * across associations, so "the admin edited a host" becomes fourteen
     * rows with no way to tell they were one operation; and forty call sites
     * use FOGManagerController::update(), which writes bulk SQL and never
     * builds an object at all.
     *
     * WHAT IS NOT RECORDED, and why each is deliberate:
     *
     * - An ALLOWED read. Decision 12 keeps read auditing out of scope: it is
     *   a different feature with a different volume profile, and it is what
     *   turned `history` into the firehose that UNIQUE (hText, hTime) was
     *   invented to survive. A DENIED read IS recorded -- somebody being
     *   turned away from something is the row most worth having.
     * - A node with no permission at all ($perm null: home, client, schema,
     *   login). There was no decision to record.
     *
     * @param string $perm    the resolved permission, or null
     * @param string $outcome Audit::ALLOWED or Audit::DENIED
     * @param string $surface 'page', 'api', 'task' (assertTaskType()) or
     *                        'inline' (assertPermission())
     * @param string $subject the node or class the request addressed
     * @param int    $id      the object id, when the route carries one
     *
     * @return void
     */
    private static function _auditGate(
        $perm,
        $outcome,
        $surface,
        $subject,
        $id = 0
    ) {
        if (null === $perm || '' === (string)$perm) {
            return;
        }
        $action = (string)substr((string)$perm, (int)strrpos((string)$perm, '.') + 1);
        if (Audit::ALLOWED === $outcome && 'view' === $action) {
            return;
        }
        Audit::record(
            [
                'type' => 'access.' . $surface,
                'outcome' => $outcome,
                'permission' => (string)$perm,
                'subjectType' => strtolower((string)$subject),
                'subjectID' => (int)$id,
                'renderable' => 1
            ]
        );
    }
    /**
     * Enforce the permission for a management page request. Returns
     * silently when allowed; otherwise responds 403 JSON (AJAX) or
     * queues a flash message and redirects home (full page), and exits.
     *
     * @param string $node the page node (base value)
     * @param string $sub  the base sub (without Ajax/Post suffix)
     *
     * @return void
     */
    /**
     * Page nodes reachable while impersonating even though they resolve to
     * no permission at all.
     *
     * All four are EXEMPT_NODES, so `can()` waves them through and the
     * read-only gate below would otherwise refuse them for having no
     * `.view` to check. Each is here for a stated reason:
     *
     *   home       the dashboard, and the place a denial redirects TO --
     *              refusing it would loop.
     *   logout     the way out. Never gated, for the same reason `end` is
     *              not.
     *   impersonate ending, and starting the next one.
     *   hwinfo     a read-only hardware page any signed-in user can open.
     *              Refusing it would answer the question impersonation was
     *              asked -- "what does this person see" -- wrongly.
     *
     * `schema` and `client` are EXEMPT_NODES and deliberately absent.
     * A schema deploy rewrites the whole database and must never run behind
     * a mask; `client` is a fog-client endpoint no browser session wants.
     *
     * @var array
     */
    const IMPERSONATION_ALLOWED_PAGE_NODES = [
        'home',
        'logout',
        'impersonate',
        'hwinfo'
    ];
    /**
     * API routes reachable while impersonating, by HTTP method.
     *
     * Every route here resolves to a null permission (see
     * API_ROUTE_PERMISSIONS), so the `.view` rule cannot speak for them and
     * they have to be named. The METHOD is part of the entry rather than the
     * route alone, and that is the whole of the difference between reading a
     * saved grid layout and writing one:
     *
     *   userpref     read AND write, because the impersonated user's own
     *                preferences are the one thing a span is FOR. The
     *                handler takes its user id from the session, which is
     *                the mask, so a write lands on the target -- which is
     *                the point, and is why nothing here has to pass an id.
     *   savedfilters GET only. A saved filter can be shared with named
     *                people or made global, which is an outward act rather
     *                than a view preference.
     *   unisearch    POST, because the sidebar search posts. It reads.
     *
     * @var array
     */
    const IMPERSONATION_ALLOWED_API_ROUTES = [
        'userprefs' => ['GET'],
        'userpref' => ['GET', 'POST', 'PUT', 'DELETE'],
        'savedfilters' => ['GET'],
        'savedfilter' => ['GET'],
        'savedfiltertargets' => ['GET'],
        'whoami' => ['GET'],
        'status' => ['GET'],
        'bandwidth' => ['GET'],
        'unisearch' => ['GET', 'POST'],
        'openapi' => ['GET'],
        'openapiForUi' => ['GET'],
        'openapiSwaggerAlias' => ['GET']
    ];
    /**
     * Refuse anything a span is not allowed to do.
     *
     * AN ALLOWLIST, NOT A LIST OF FORBIDDEN OPERATIONS, and that is the
     * design decision most worth defending here. The obvious shape is to
     * refuse the dangerous four -- password change, API token creation, role
     * assignment, auth source change -- because each turns a temporary view
     * into permanent account takeover. But this repository already has the
     * cautionary tale on file: ADR 0021 records `storagenode.pass` leaking
     * because the secrets registry enumerated fields per route, and the
     * commit message names the lesson exactly -- "naming them per route is
     * what hid this". A refusal list has to be re-audited every time
     * somebody adds a route; an allowlist does not.
     *
     * It also closes something a refusal list leaves open and cannot see:
     * FOGController::save() auto-fills `createdBy` from self::$FOGUser,
     * which IS the mask, so an ordinary create performed while impersonating
     * would stamp the target's name onto the row itself. That is a second
     * attribution forgery, in a column no audit change repairs, and no list
     * of four credential operations would ever have caught it.
     *
     * The rule is therefore: a resolved `.view`, or a named entry. Everything
     * else is refused, including the null-permission exempt nodes that
     * `can()` waves through -- which is how `schema` is kept out.
     *
     * Answers the DECISION only; it does not ask whether a span is open, so
     * a caller must check Identity::isImpersonating() first. Public so the
     * gate test can drive every arm of it directly rather than inferring it
     * from a whole request.
     *
     * @param string|null $perm    the resolved permission, null when exempt
     * @param string      $surface 'page' or 'api'
     * @param string      $context the page node, or the matched route name
     * @param string      $method  the HTTP method, for the API allowlist
     *
     * @return bool
     */
    public static function impersonationPermits(
        $perm,
        $surface,
        $context,
        $method = ''
    ) {
        $perm = (string)$perm;
        if ('page' === $surface) {
            $node = strtolower(trim((string)$context));
            if (in_array($node, self::IMPERSONATION_ALLOWED_PAGE_NODES, true)) {
                return true;
            }
        } else {
            $allowed = self::IMPERSONATION_ALLOWED_API_ROUTES;
            $route = (string)$context;
            $method = strtoupper(trim((string)$method)) ?: 'GET';
            if (isset($allowed[$route])
                && in_array($method, $allowed[$route], true)
            ) {
                return true;
            }
        }
        // '.view' and nothing else. Checked on the SUFFIX rather than by
        // splitting, so a plugin node with a dot in it cannot slip past.
        return '' !== $perm && '.view' === substr($perm, -5);
    }
    /**
     * The refusal half of impersonationPermits().
     *
     * Split from the decision deliberately: everything below this line
     * either exits or redirects, so a gate fused to its own response can
     * only be tested by driving a whole request. The decision is the part
     * that has to be provably right, so it is the part that is callable.
     *
     * @param string|null $perm    the resolved permission, null when exempt
     * @param string      $surface 'page' or 'api'
     * @param string      $context the page node, or the matched route name
     * @param string      $method  the HTTP method, for the API allowlist
     *
     * @return void
     */
    private static function _assertImpersonationPermits(
        $perm,
        $surface,
        $context,
        $method = ''
    ) {
        if (!Identity::isImpersonating()) {
            return;
        }
        if (self::impersonationPermits($perm, $surface, $context, $method)) {
            return;
        }
        $perm = (string)$perm;
        self::_auditGate(
            $perm,
            Audit::DENIED,
            $surface,
            $context,
            0
        );
        $message = _('Impersonation is read-only. End it to do this as '
            . 'yourself.');
        if ('api' === $surface) {
            Route::sendResponse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    ['error' => $message, 'code' => 'auth.forbidden']
                )
            );

            return;
        }
        if (self::$ajax) {
            http_response_code(HTTPResponseCodes::HTTP_FORBIDDEN);
            header('Content-Type: application/json');
            echo json_encode(['error' => $message]);
            exit;
        }
        self::setMessage($message, _('Impersonating'), 'warning');
        self::_redirectHomeAndEnd();
    }
    /**
     * The full-page arm of every page refusal: send the browser home, and
     * end the request whatever redirect() did.
     *
     * redirect() returns without exiting for a service request
     * (FOGBase::$service), so a refusal that relied on it to stop the
     * request handed control back to the dispatcher, which then ran the
     * handler it had just refused (GHSA-vxpq-fhqw-cff2). The 403 is only
     * ever sent on that path; a browser request has already left in
     * redirect().
     *
     * @return never
     */
    private static function _redirectHomeAndEnd()
    {
        self::redirect('?node=home');
        http_response_code(HTTPResponseCodes::HTTP_FORBIDDEN);
        exit;
    }
    public static function requirePagePermission($node, $sub)
    {
        $perm = self::resolvePagePermission($node, $sub);
        // BEFORE can(), because the mask's own permissions are not the
        // question: a span is read-only whatever the impersonated user is
        // allowed to do, and running this first means a refusal is recorded
        // as an impersonation refusal rather than as a permission one.
        self::_assertImpersonationPermits($perm, 'page', $node);
        // The API arm below has always passed the id its route carried; this
        // one passed nothing, so every page-surface header recorded
        // subjectID 0 -- "somebody exercised host.delete", with no way to
        // tell which host, on the one surface most page mutations use.
        // Scalar only: a mass operation posts id[] and (int) on an array is
        // 1, which would name an object that was never touched. A bulk
        // action is left at 0, which is at least honest.
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT)
            ?: filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if (self::can($perm)) {
            self::_auditGate($perm, Audit::ALLOWED, 'page', $node, (int)$id);
            return;
        }
        // BEFORE the response below, all three arms of which exit.
        self::_auditGate($perm, Audit::DENIED, 'page', $node, (int)$id);
        if (self::$ajax) {
            http_response_code(HTTPResponseCodes::HTTP_FORBIDDEN);
            header('Content-Type: application/json');
            echo json_encode(
                ['error' => _('You do not have permission to perform this action.')]
            );
            exit;
        }
        self::setMessage(
            sprintf(
                _('You do not have permission to access this page (%s required).'),
                $perm
            ),
            _('Permission denied'),
            'warning'
        );
        self::_redirectHomeAndEnd();
    }
    /**
     * Resolve an API request to a required permission string.
     *
     * @param string $routeName the matched route name
     * @param string $class     the model class url parameter, if any
     *
     * @return string|null the required permission, null = no check
     */
    /**
     * Page nodes that are never permission-checked, core's plus any a plugin
     * has contributed.
     *
     * Closes ADR 0009's second gap. EXEMPT_NODES is a const, so a plugin
     * could not append to it, and every page a plugin adds is therefore
     * permission-checked -- correct for a settings page, impossible for the
     * one page an authentication provider needs: the surface a visitor
     * reaches BEFORE they have a session.
     *
     * The const stays exactly as it was, so "what does core exempt" is still
     * answerable by reading one array. Plugin entries are merged on top here.
     *
     * A plugin may only exempt a node nothing else owns. Exempting a node
     * that is in the permission registry -- core's or another plugin's --
     * is refused, because the two are contradictory instructions about the
     * same node and the permissive one would win. That check is what stops
     * this being a way to turn the gate off on 'host'.
     *
     * @return array
     */
    public static function exemptNodes()
    {
        if (null !== self::$_exemptNodes) {
            return self::$_exemptNodes;
        }
        $nodes = self::EXEMPT_NODES;
        $extra = [];
        if (self::$HookManager) {
            self::$HookManager->processEvent(
                'PAGE_EXEMPT_NODES',
                ['nodes' => &$extra]
            );
        }
        $registry = self::registry();
        foreach ((array)$extra as $node) {
            $node = strtolower(trim((string)$node));
            if ('' === $node || in_array($node, $nodes, true)) {
                continue;
            }
            if (isset($registry[$node]) || isset(self::NODE_ALIASES[$node])) {
                error_log(
                    sprintf(
                        'FOG exempt node: refusing "%s" -- it is a registered '
                        . 'permission node, so exempting it would silently '
                        . 'turn off a check something else asked for. Use a '
                        . 'node of its own for the pre-authentication page.',
                        $node
                    )
                );
                continue;
            }
            $nodes[] = $node;
        }
        return self::$_exemptNodes = array_values(array_unique($nodes));
    }
    /**
     * Record the permission a plugin-contributed route requires.
     *
     * Called by Route::defineRoutes() for each validated plugin route. A
     * route that declared nothing is simply never registered here, which is
     * what makes "declares nothing" mean "denied" rather than "allowed".
     *
     * @param string      $routeName  The prefixed route name Route registered.
     * @param string|null $permission The permission, or null for a public route.
     *
     * @return void
     */
    public static function declareRoutePermission($routeName, $permission)
    {
        $routeName = (string)$routeName;
        if ('' === $routeName
            || array_key_exists($routeName, self::API_ROUTE_PERMISSIONS)
            || isset(self::API_ROUTE_ACTIONS[$routeName])
        ) {
            // Never let a declaration land on a core route's name.
            return;
        }
        if (null !== $permission
            && (!is_string($permission) || '' === $permission)
        ) {
            return;
        }
        self::$_declaredRoutePermissions[$routeName] = $permission;
    }
    public static function resolveApiPermission($routeName, $class = '')
    {
        $routeName = (string)$routeName;
        if (array_key_exists($routeName, self::API_ROUTE_PERMISSIONS)) {
            return self::API_ROUTE_PERMISSIONS[$routeName];
        }
        // Core's table is consulted first on purpose: a plugin cannot
        // redeclare the permission of a core route even if it manages to
        // register a route under the same name. Route stamps its own prefix
        // on plugin names so that should be impossible, and this makes it
        // impossible twice.
        if (array_key_exists($routeName, self::$_declaredRoutePermissions)) {
            return self::$_declaredRoutePermissions[$routeName];
        }
        if (!isset(self::API_ROUTE_ACTIONS[$routeName])) {
            // A route name nothing claims. This used to return null, which
            // means "no check", on the grounds that it matched the
            // unregistered-page compatibility stance -- but that stance was
            // tightened below and in resolvePagePermission(), leaving this
            // the last allow-by-default in the file.
            //
            // It was very nearly harmless while it lasted, because nothing
            // could add a route: defineRoutes() is core-only and all 29 of
            // its route names are listed in API_ROUTE_ACTIONS or
            // API_ROUTE_PERMISSIONS, so this branch was unreachable on a
            // stock install. The plugin route seam is what makes it
            // reachable, and an "open unless declared" default is exactly
            // the wrong way round for a seam whose whole job is letting
            // third-party code answer a URL.
            //
            // Deny the same way the class branch below does: require a
            // permission no role can be granted, so an administrator keeps
            // working and a restricted role does not get a free pass. A
            // plugin route declares its permission when it registers (see
            // Route::pluginRoutes), and that declaration is what lands in
            // API_ROUTE_PERMISSIONS' plugin-supplied counterpart, so a
            // route reaching here declared nothing.
            if (!isset(self::$_unmappedLogged['route:' . $routeName])) {
                self::$_unmappedLogged['route:' . $routeName] = true;
                error_log(
                    sprintf(
                        '%s: %s. %s',
                        _('API route is not mapped to a permission'),
                        $routeName,
                        _('Only administrators may use it until the plugin '
                            . 'declares a permission for the route.')
                    )
                );
            }
            return 'unmapped.route.' . $routeName;
        }
        $class = strtolower(trim((string)$class));
        // A plugin class that declared itself admin-only through
        // API_CLASS_POLICY. Same ungrantable-permission rule as the
        // unmapped branch below, with two differences: the prefix is its
        // own, so the audit row reads as a decision and not a gap, and
        // nothing is logged, because the plugin made the choice on purpose.
        // Route::apiClassPolicy() ignores a core class, so this cannot turn
        // a core route admin-only. The registry has no 'adminonly' node, so
        // assertCanGrant() refuses to issue the permission and only a
        // holder of '*' satisfies it.
        if ('' !== $class
            && !isset(self::API_CLASS_ENTITIES[$class])
            && Route::apiClassPolicy($class)['adminOnly']
        ) {
            return self::ADMIN_ONLY_PREFIX . $class;
        }
        $entity = self::API_CLASS_ENTITIES[$class] ?? self::_pluginEntity($class);
        if ('' === $entity) {
            // A class nothing claims. Previously this returned null, which
            // meant allow, so every plugin-added REST class was reachable
            // by any authenticated user regardless of role -- a role
            // granting nothing could still create and delete Site and
            // Location objects.
            //
            // Deny by requiring a permission no role can be granted: the
            // registry has no 'unmapped' node, so assertCanGrant() will not
            // issue it and only a holder of '*' satisfies it. That keeps a
            // third-party plugin working for administrators instead of
            // breaking it outright, while restricted roles lose the free
            // pass. The log line names the class so the fix is obvious.
            error_log(
                sprintf(
                    '%s: %s. %s',
                    _('API class is not mapped to a permission node'),
                    $class,
                    _('Only administrators may use it until the plugin '
                        . 'registers a matching permission node.')
                )
            );
            return 'unmapped.' . $class;
        }
        return $entity
            . '.'
            . self::API_ROUTE_ACTIONS[$routeName];
    }
    /**
     * The permission node owning a plugin-added API class, '' if none.
     *
     * Plugins already declare their node in PERMISSION_REGISTRY_DATA and
     * name their API classes after it -- either the node itself ('site') or
     * the node followed by an association suffix ('sitehostassociation'),
     * exactly as core does for 'groupassociation' => 'group'. Deriving the
     * mapping from what plugins already register means no plugin has to be
     * edited and no second registration can drift out of step with the
     * first.
     *
     * Longest match wins, so a node cannot shadow a more specific one, and
     * the association suffix is required rather than accepting any prefix
     * -- without it a node like 'site' would claim any class merely
     * starting with those letters.
     *
     * @param string $class the lowercased API class name
     *
     * @return string
     */
    private static function _pluginEntity($class)
    {
        $best = '';
        foreach (array_keys((array)self::registry()) as $node) {
            $node = strtolower((string)$node);
            if ('' === $node || strlen($node) <= strlen($best)) {
                continue;
            }
            if ($class === $node
                || (0 === strpos($class, $node)
                    && 'association' === substr($class, -11))
            ) {
                $best = $node;
            }
        }
        return $best;
    }
    /**
     * Enforce a permission for an API request. Returns silently when
     * allowed; otherwise sends 403 and exits.
     *
     * @param string|null $perm the required permission (null = allowed)
     *
     * @return void
     */
    public static function requireApiPermission(
        $perm,
        $class = '',
        $id = 0,
        $routeName = ''
    ) {
        // The route NAME, not just the permission: the routes a span may
        // still write -- the impersonated user's own preferences -- resolve
        // to a null permission, so there is nothing in $perm to tell them
        // apart from the exempt nodes that must be refused. Defaulted so
        // third-party callers keep working; core passes it.
        self::_assertImpersonationPermits(
            $perm,
            'api',
            $routeName,
            (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
        );
        if (self::can($perm)) {
            // ADR 0052 D10: a scoped or client token also needs an explicit
            // agent.* scope on the agent credential routes. The route
            // permission above is unchanged, so every other caller passes
            // here exactly as before.
            $need = self::tokenScopeFor($routeName);
            if (null !== $need && !self::_boundTokenHoldsScope($need)) {
                self::_auditGate($need, Audit::DENIED, 'api', $class, $id);
                // Scorecard row 75: a scope miss when the owner holds $need
                // and the token's scope list does not name it. An owner
                // without it is not: a wider token would not help.
                self::_sendForbidden(
                    self::covers(self::ownerPermissions(TokenScope::boundOwner()), $need)
                        ? $need
                        : null
                );
                return;
            }
            // #4216: a task type decides what its tasks do on a computer, so
            // a write of one also needs the right to start every type.
            if ('tasktype' === strtolower((string)$class)
                && '.view' !== substr((string)$perm, -5)
                && !self::canEveryTaskType()
            ) {
                self::_auditGate('tasktype.*', Audit::DENIED, 'api', $class, $id);
                self::_sendForbidden(
                    TokenScope::bound()
                    && self::covers(self::ownerPermissions(TokenScope::boundOwner()), 'tasktype.*')
                        ? 'tasktype.*'
                        : null
                );
                return;
            }
            self::_auditGate($perm, Audit::ALLOWED, 'api', $class, $id);
            return;
        }
        self::_auditGate($perm, Audit::DENIED, 'api', $class, $id);
        self::_sendForbidden(
            self::_deniedByScopeList($perm) ? (string)$perm : null
        );
    }
    /**
     * Was a permission refused only because of the token's scope list?
     *
     * Scorecard row 75. The question is asked again with the same token
     * bound and no scope list: the OAuth client rule (ADR 0054 D3) and the
     * action registry still apply, so the answer is yes only when the scope
     * list is what refused it. An owner who does not hold the permission
     * is not a scope miss: a wider token would not help. A session, a
     * legacy header or Basic auth binds no token, so the answer is no.
     *
     * @param string|null $perm the permission refused
     *
     * @return bool
     */
    private static function _deniedByScopeList($perm)
    {
        $scopes = TokenScope::boundScopes();
        if (!TokenScope::bound() || null === $scopes || null === $perm || '' === $perm) {
            return false;
        }
        $owner = TokenScope::boundOwner();
        $client = TokenScope::isClientToken();
        TokenScope::bind($owner, null, $client);
        try {
            return self::can($perm, $owner);
        } finally {
            TokenScope::bind($owner, $scopes, $client);
        }
    }
    /**
     * The explicit token scope a route needs from a scoped token.
     *
     * @param string $routeName the matched route name
     *
     * @return string|null the scope, or null when the route needs none
     */
    public static function tokenScopeFor($routeName)
    {
        $routeName = (string)$routeName;
        return self::API_ROUTE_TOKEN_SCOPES[$routeName] ?? null;
    }
    /**
     * The effective permissions of the scoped token this request came in on.
     *
     * @return array|null Null when no scoped token is bound (no token, or a
     *                    full-access one), so nothing narrows.
     */
    public static function boundTokenPermissions()
    {
        if (!TokenScope::bound() || null === TokenScope::boundScopes()) {
            return null;
        }
        return self::narrow(
            self::ownerPermissions(TokenScope::boundOwner()),
            TokenScope::boundScopes()
        );
    }
    /**
     * Does the bound token pass the explicit scope rule?
     *
     * True when no scoped token is bound. Otherwise the scope list has to
     * name the scope or its node wildcard ('*' and 'host.*' do not count),
     * and the owner has to hold it too, so a token never exceeds its owner.
     *
     * @param string $need the scope ('agent.enroll')
     *
     * @return bool
     */
    private static function _boundTokenHoldsScope($need)
    {
        $held = self::boundTokenPermissions();
        if (null === $held) {
            return true;
        }
        $parts = self::splitPermission($need);
        $named = in_array($need, TokenScope::boundScopes(), true)
            || (null !== $parts
                && in_array("{$parts[0]}.*", TokenScope::boundScopes(), true));
        return $named && self::covers($held, $need);
    }
    /**
     * Could a token be issued with this scope? (Scorecard row 75.)
     *
     * The header names a scope a client can ask for, so it is left out for
     * one no token can hold: a permission the scope grammar refuses (an
     * unmapped or admin-only route), one an OAuth client token is never
     * given (ADR 0054 D3, reads included), or one with a character a
     * scope-token may not carry (RFC 6750 section 3).
     *
     * @param string $scope the permission
     *
     * @return bool
     */
    private static function _scopeIsGrantable($scope)
    {
        if (1 !== preg_match('/^[A-Za-z0-9._*:-]+$/', $scope)
            || !APIToken::scopeParses($scope)
        ) {
            return false;
        }

        return !(TokenScope::isClientToken() && APIToken::isScopeExcluded($scope));
    }
    /**
     * The scope a refusal of $perm missed, or null when it is not a scope miss.
     *
     * It is a scope miss only when the current request is refused the
     * permission AND the token's scope list is the reason (see
     * _deniedByScopeList()). The scope rides on the exception
     * assertPermission() and assertTaskType() throw, so RouteProblem::caught()
     * reads it from the exception it caught and never from earlier state.
     *
     * @param string   $perm   the permission refused
     * @param int|null $userID the user the check was for (default: current)
     *
     * @return string|null
     */
    public static function scopeMissFor($perm, $userID = null)
    {
        // The scope list is bound to one owner: a check for another user is
        // not about the token.
        if (null !== $userID
            && (int)$userID !== (int)TokenScope::boundOwner()
        ) {
            return null;
        }
        if (self::can($perm) || !self::_deniedByScopeList($perm)) {
            return null;
        }

        return (string)$perm;
    }
    /**
     * Names a missed scope (RFC 6750 section 3.1, scorecard row 75).
     *
     * Sends WWW-Authenticate: Bearer error="insufficient_scope" with the
     * scope, when there is one a token could be issued with. Nothing else
     * about the response changes.
     *
     * @param string|null $scope the scope, or null for none
     *
     * @return void
     */
    public static function sendScopeHeader($scope)
    {
        if (null === $scope || headers_sent() || !self::_scopeIsGrantable((string)$scope)) {
            return;
        }
        header(
            sprintf(
                'WWW-Authenticate: Bearer error="insufficient_scope", scope="%s"',
                $scope
            )
        );
    }
    /**
     * Sends the 403 every API permission denial answers, and ends.
     *
     * A scope miss also names the scope it needed (RFC 6750 section 3.1,
     * scorecard row 75). The status and the body do not change.
     *
     * @param string|null $scope the permission the token's scope list is
     *                           missing, or null when it is not a scope miss
     *
     * @return void
     */
    private static function _sendForbidden($scope = null)
    {
        self::sendScopeHeader($scope);
        Route::sendResponse(
            HTTPResponseCodes::HTTP_FORBIDDEN,
            json_encode(
                [
                    'error' => _('You do not have permission to perform'
                        . ' this action.'),
                    'code' => 'auth.forbidden'
                ]
            )
        );
    }
    /**
     * Is the user unrestricted by object scope? Holders of the global '*'
     * see every object; object boundaries never apply to them.
     *
     * @param int|null $userID the user id (defaults to current user)
     *
     * @return bool
     */
    private static function _isUnrestricted($userID = null)
    {
        return in_array('*', self::getPermissions($userID), true);
    }
    /**
     * Is this a declared machine request that carries no principal?
     *
     * Site scope answers "which objects may THIS USER see". On an entry
     * point that has no user and cannot acquire one, deny-all is not a
     * conservative reading of that question -- it is a confident answer to
     * a different one, and it is what broke every machine path when the
     * boundary moved into the query (46fc53a20, "Enforce the site boundary
     * in the query, not on the rows"). A PXE client's boot script lost its
     * host identity AND its task on any server with a site configured: no
     * `set hostname`, no `set imageID`, a menu banner reading "Host is
     * registered as" with nothing after it, and a scheduled task that
     * simply never ran. The FOS progress and hostinfo endpoints, and the
     * task scheduler's expired-checkin sweep, went the same way.
     *
     * Three conditions, and the first is the one that matters.
     *
     * FOG_MACHINE_REQUEST is DECLARED by the entry point, one line at the
     * top of each of the files under service/, in status/hostgetkey.php
     * (FOS asks it for its host key), and once in
     * packages/service/lib/service_lib.php for the ten daemons, exactly
     * like FOG_WANTS_SESSION in management/index.php. It is deliberately
     * not inferred from "no principal is bound", because those two are not
     * the same statement: a machine entry point HAS no user, while a route
     * that merely failed to authenticate one is a bug. Keying on absence
     * would hand that bug the exemption as well, so a route that ever lost
     * its 401 would silently lose site scoping in the same stroke --
     * tests/route-read-path-guards.test.php section (j) exists to catch
     * exactly that, and it still does. A new file under service/ that
     * forgets the declaration fails the safe way: deny-all, visibly
     * broken, rather than quietly unbounded.
     *
     * Nothing outside those files can reach this. The UI binds $FOGUser
     * from the session (LoadGlobals) and every REST arm binds it from the
     * token it accepted (Route::_apiAuth and the fog-user-token path), and
     * neither declares the constant.
     *
     * The remaining two conditions keep an authenticated caller bounded
     * even on a machine entry point -- fog-client endpoints can carry a
     * user -- and keep a caller that named a user id explicitly bounded,
     * because it is asking about THAT user.
     *
     * @param int|null $userID the user id the caller supplied, if any
     *
     * @return bool
     */
    private static function _hasNoPrincipal($userID = null)
    {
        return defined('FOG_MACHINE_REQUEST')
            && null === $userID
            && !(self::$FOGUser && self::$FOGUser->isValid());
    }
    /**
     * Public view of _isUnrestricted for scope-enforcing plugins (Site) that
     * must let global '*' holders bypass list filtering.
     *
     * @param int|null $userID the user id (defaults to current user)
     *
     * @return bool
     */
    public static function isUnrestricted($userID = null)
    {
        return self::_isUnrestricted($userID);
    }
    /**
     * Can objectInScope() refuse this user an object of the node?
     *
     * scopedObjectIDs() is null for a plugin that answers OBJECT_SCOPE_CHECK
     * alone: it lists no ids, but it can still refuse one object.
     *
     * @param string   $node   the node of the object
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return bool
     */
    public static function mayRefuseObject($node, $userID = null)
    {
        if (self::_isUnrestricted($userID) || self::_hasNoPrincipal($userID)) {
            return false;
        }
        return self::$pluginsUnread
            || null !== self::scopedObjectIDs($node, $userID)
            || self::$HookManager->hasListeners('OBJECT_SCOPE_CHECK');
    }
    /**
     * Is a specific object within the acting user's object scope?
     *
     * Object scope is a boundary layered on top of the verb permission:
     * the permission says what you may do, this says which objects you may
     * do it to. Core owns it, and SiteScope answers it -- sites moved out
     * of the site plugin and into core, so this is no longer inert on a
     * stock install.
     *
     * It still stays out of the way on an install that has not configured
     * sites. SiteScope allows everything when no sites exist, so a server
     * that has never used them, or one running new code against a schema
     * that has not been deployed yet, behaves exactly as before.
     *
     * OBJECT_SCOPE_CHECK is still fired, and still first. Third-party
     * listeners keep the contract they were written against: flip
     * 'allowed' to false to deny an object core would have allowed. What
     * changed is that the core site decision is combined with AND
     * afterward, so a listener can deny past core but cannot GRANT past
     * it -- for a security boundary the composition has to be deny-wins,
     * or a plugin could hand out another site's hosts by setting a flag.
     *
     * Unrestricted users (global '*' holders) and requests with
     * no concrete single-object id (id < 1 — list, create, mass op) always
     * pass; scope is only meaningful for one existing object. The '*'
     * short circuit is deliberately ahead of everything else: a full
     * administrator is never subject to a site boundary, and that is
     * structural here rather than a rule SiteScope has to remember.
     *
     * @param string   $node   the page/api node (e.g. 'host')
     * @param int      $id     the target object id
     * @param int|null $userID acting user (defaults to current user)
     *
     * @return bool
     */
    public static function objectInScope($node, $id, $userID = null)
    {
        $id = (int)$id;
        if ($id < 1) {
            return true;
        }
        if (self::_isUnrestricted($userID)) {
            return true;
        }
        // No user to bound -- see _hasNoPrincipal(). Stated here as well as
        // in _boundedUserID() because the single-object and list paths have
        // to give the same answer: an object hidden from every list but
        // still served through GET /<class>/<id>, or the reverse, is two
        // statements of who may see what.
        if (self::_hasNoPrincipal($userID)) {
            return true;
        }
        // A listener that would deny may be missing, so nothing is allowed.
        // Requests that need a sign-in ended before this. A boot PIN and a
        // content transfer name a user without one, and ask about one object.
        // The list methods do not test this: no such request lists.
        if (self::$pluginsUnread) {
            return false;
        }
        if (null === $userID) {
            $userID = (
                self::$FOGUser && self::$FOGUser->isValid() ?
                (int)self::$FOGUser->get('id') :
                0
            );
        }
        $node = strtolower(trim((string)$node));
        $allowed = self::_scopeHookAllows($node, $id, (int)$userID);
        // Core's site boundary, applied after the event and combined with
        // AND. Skipped when a listener has already denied -- deny is deny,
        // and there is no reason to spend the query.
        if ($allowed && !SiteScope::inScope($node, $id, (int)$userID)) {
            $allowed = false;
        }
        // The boundary the LIST routes carry, asked about this one object.
        // A plugin that narrows lists through API_SCOPE_WHERE/API_SCOPE_IDS
        // would otherwise hide an object from every list and still serve it
        // through GET /<class>/<id> -- two statements of who may see what,
        // and the one nobody looks at is the one that stays wrong.
        if ($allowed
            && !self::_objectPassesPluginScope($node, $id, (int)$userID)
        ) {
            $allowed = false;
        }
        return (bool)$allowed;
    }
    /**
     * Applies an archived object's saved site membership before it has a
     * live row (#3158).
     *
     * The snapshot is the only evidence: a live row that reuses the archived
     * ID is an unrelated object and cannot stand in for it. A node with a
     * site membership table is judged by the sites saved with the object.
     * A plugin WHERE predicate or id list needs a live object, so any plugin
     * boundary on the node refuses. A node with no membership table passes
     * the site rule, as objectInScope() passes it.
     *
     * @param string $node  the permission node of the archived object
     * @param int    $id    the archived object ID
     * @param array  $sites site IDs saved with the object
     *
     * @return bool
     */
    public static function archivedObjectInScope($node, $id, array $sites)
    {
        if (self::_isUnrestricted()) {
            return true;
        }
        if (self::_hasNoPrincipal()) {
            return false;
        }
        $node = strtolower(trim((string)$node));
        $userID = (int)self::$FOGUser->get('id');
        $sites = array_map('intval', $sites);
        if (null !== SiteScope::membership($node)
            && ($sites || SiteScope::sitesInUse()) && !SiteScope::isUnscoped($userID)
            && !array_intersect($sites, SiteScope::userSiteIDs($userID))
        ) {
            return false;
        }
        $vars = self::_scopeClassVars($node);
        $idExpr = null === $vars ? '0' : sprintf('`%s`.`%s`', $vars[0], $vars[1]);
        return self::_scopeHookAllows($node, (int)$id, $userID)
            && null === self::_pluginScopeWhere($node, $idExpr, $userID)
            && null === self::_pluginScopeIDs($node, $userID);
    }

    /** Asks the object scope hook for a decision. */
    private static function _scopeHookAllows($node, $id, $userID)
    {
        $allowed = true;
        self::$HookManager->processEvent(
            'OBJECT_SCOPE_CHECK',
            [
                'node' => $node,
                'id' => $id,
                'userID' => (int)$userID,
                'allowed' => &$allowed
            ]
        );
        return (bool)$allowed;
    }

    /**
     * The object ids a user may see for a listed node, or null when the
     * list needs no narrowing at all.
     *
     * The list counterpart of objectInScope(), and the distinction the
     * return type carries is the whole point: null means "no boundary
     * applies -- leave the list alone", while an ARRAY narrows the list,
     * and an EMPTY array is a real answer meaning the user may see
     * nothing. Collapsing those two onto "empty" is the mistake that
     * silently shows every host to a user with no site.
     *
     * null is returned for an unrestricted '*' holder, a node that is not
     * site-scoped, an install with no sites configured, and a member of a
     * catch-all site -- the same short circuits objectInScope() applies,
     * so single objects and lists cannot disagree about who is scoped.
     *
     * A plugin's own boundary is composed in afterward, by INTERSECTION:
     * either side may narrow, neither may widen. See _pluginBoundaryIDs().
     *
     * @param string   $node   the node being listed
     * @param int|null $userID acting user (defaults to current user)
     *
     * @return array|null ids to narrow to, or null for no restriction
     */
    public static function scopedObjectIDs($node, $userID = null)
    {
        // Core's own answer. _boundedUserID() returns null for every reason
        // CORE has not to narrow -- '*' holder, unscoped node, no sites,
        // catch-all member -- and all but the first of those are statements
        // about SITES, so none of them may suppress a plugin's boundary on
        // some other dimension. The '*' exemption is shared, and lives in
        // _pluginScopeApplies() so both sides state it once.
        $bounded = self::_boundedUserID($node, $userID);
        $coreIDs = (
            null === $bounded ?
            null :
            SiteScope::allInScopeIDs($node, $bounded)
        );
        return self::_composeScopeIDs(
            $coreIDs,
            self::_pluginBoundaryIDs($node, $userID)
        );
    }
    /**
     * A plugin's boundary as ids, whichever of the two events it answers.
     *
     * The twin of the fallback in scopedObjectWhere(). The plugin guide
     * prefers API_SCOPE_WHERE and calls the id list optional, so a caller
     * that needs ids has to ask for the fragment too. Without it, a plugin
     * that answers only the fragment did not bound these callers: an edit of
     * a group's hosts removed the hosts its user could not see.
     *
     * The fragment wins, as for a list. A query that cannot run answers no
     * ids and not null: a boundary that cannot be read must not read as no
     * boundary.
     *
     * @param string   $node   the node being listed
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return array|null ids to narrow to, or null for no boundary
     */
    private static function _pluginBoundaryIDs($node, $userID = null)
    {
        $vars = self::_scopeClassVars($node);
        $where = null === $vars
            ? null
            : self::_pluginScopeWhere($node, sprintf('`%s`.`%s`', $vars[0], $vars[1]), $userID);
        if (null === $where) {
            return self::_pluginScopeIDs($node, $userID);
        }
        try {
            $res = self::$DB->query(
                sprintf(
                    'SELECT `%1$s`.`%2$s` AS `oid` FROM `%1$s` WHERE (%3$s)',
                    $vars[0],
                    $vars[1],
                    $where
                )
            );
            if (false !== $res->error) {
                return [];
            }
            $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        } catch (\Exception $e) {
            return [];
        }

        return array_map('intval', array_column(is_array($rows) ? $rows : [], 'oid'));
    }
    /**
     * The same boundary as scopedObjectIDs(), as a SQL WHERE fragment.
     *
     * For callers that can push the boundary into the query instead of
     * filtering rows the database has already chosen. A paginated list must:
     * the LIMIT is applied before any post-filter runs, so filtering
     * afterward empties pages while later pages still hold rows the user may
     * see, and leaves the counts describing objects they may not.
     *
     * Tri-state, and the falsy value is the permissive one on purpose. `null`
     * -- the only falsy return -- means no boundary applies. A user who
     * reaches nothing gets '1=0', which is truthy, so the natural
     * `if (!$where) { skip }` skips only when skipping is right. See
     * SiteScope::inScopeWhere().
     *
     * The decision of WHETHER a boundary applies is shared with
     * scopedObjectIDs() rather than restated here, and the membership rule
     * itself is shared inside SiteScope. Neither can drift from the other.
     *
     * A plugin's own boundary is composed in afterward with AND: either
     * side may narrow, neither may widen. See _pluginScopeWhere().
     *
     * @param string   $node   the node being listed
     * @param string   $idExpr the object-id column, quoted and qualified
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    public static function scopedObjectWhere($node, $idExpr, $userID = null)
    {
        // See scopedObjectIDs() for why core's short circuits are not the
        // plugin's.
        $bounded = self::_boundedUserID($node, $userID);
        $coreWhere = (
            null === $bounded ?
            null :
            SiteScope::inScopeWhere($node, $idExpr, $bounded)
        );
        $pluginWhere = self::_pluginScopeWhere($node, $idExpr, $userID);
        if (null === $pluginWhere) {
            // A listener that knows only API_SCOPE_IDS still bounds this
            // QUERY. The ids are turned into an IN () here rather than
            // handed back for the caller to filter rows with, because a
            // boundary applied to rows the database has already LIMITed
            // empties pages while later pages still hold rows the caller
            // may see, and leaves the counts describing objects they may
            // not -- ADR 0019, and the defect that ADR was written for.
            //
            // Safe to interpolate: _pluginScopeIDs() has already put every
            // element through intval.
            $pluginIDs = self::_pluginScopeIDs($node, $userID);
            if (null !== $pluginIDs) {
                $pluginWhere = (
                    count($pluginIDs) ?
                    sprintf(
                        '%s IN (%s)',
                        $idExpr,
                        implode(',', $pluginIDs)
                    ) :
                    // Deny-all as SQL, never ''. An empty fragment reads as
                    // silence one level up and would show every row on the
                    // server -- the tri-state trap SiteScope documents.
                    '1=0'
                );
            }
        }
        return self::_andScopeFragment($coreWhere, $pluginWhere);
    }
    /**
     * The sites a user may see, as a SQL WHERE fragment.
     *
     * A site is not a scoped node: it has no membership of its own. The user
     * sees the sites they reach. Tri-state, as scopedObjectWhere().
     *
     * @param string   $idExpr the site id column, quoted and qualified
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    public static function scopedSiteWhere($idExpr, $userID = null)
    {
        $bounded = self::_boundedUserID('host', $userID);
        if (null === $bounded) {
            return null;
        }
        $ids = SiteScope::userSiteIDs($bounded);
        return count($ids)
            ? sprintf('%s IN (%s)', $idExpr, implode(',', $ids))
            : '1=0';
    }
    /**
     * Does a site boundary apply, and to whom?
     *
     * The shared front half of scopedObjectIDs() and scopedObjectWhere() --
     * everything up to the membership lookup itself. Two copies of this
     * ladder would be two chances to answer "is this user bounded?"
     * differently, in the one place where the two answers must agree.
     *
     * @param string   $node   the node being listed
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return int|null the acting user id when a boundary applies, null when
     *                  none does
     */
    private static function _boundedUserID($node, $userID = null)
    {
        if (self::_isUnrestricted($userID)) {
            return null;
        }
        // No user to bound -- see _hasNoPrincipal().
        if (self::_hasNoPrincipal($userID)) {
            return null;
        }
        if (null === $userID) {
            $userID = (
                self::$FOGUser && self::$FOGUser->isValid() ?
                (int)self::$FOGUser->get('id') :
                0
            );
        }
        $userID = (int)$userID;
        $node = strtolower(trim((string)$node));
        if (!SiteScope::isScopedNode($node)) {
            return null;
        }
        // Same two short circuits as the single-object path: a server with
        // no sites behaves as it always did, and a catch-all member is not
        // narrowed to an enumerated list (which would stop covering
        // objects created after the catch-all was made).
        if (!SiteScope::sitesInUse() || SiteScope::isUnscoped($userID)) {
            return null;
        }
        return $userID;
    }
    /**
     * Does a PLUGIN-supplied object boundary apply to this caller at all?
     *
     * One rule, and it is the one objectInScope() already makes structural
     * for core's own boundary: a global '*' holder is never narrowed.
     * Stated here rather than left to each listener because the
     * single-object and list paths have to agree -- an administrator who
     * reached an object through GET /host/5 but could not see it in the
     * list would be looking at two different statements of who may see
     * what.
     *
     * Every OTHER reason core declines to narrow -- the node is not
     * site-scoped, no sites exist, the user is in a catch-all site -- is a
     * fact about SITES and says nothing about whatever dimension a plugin
     * scopes on, so none of them appears here.
     *
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return bool
     */
    private static function _pluginScopeApplies($userID = null)
    {
        // No hook manager, no listeners, and nothing to ask. LoadGlobals
        // builds it, so this is null on the paths that run before or
        // without a full boot -- the schema updater and the CLI harnesses.
        // objectInScope() has always dereferenced it unguarded; these two
        // are reached from listem() and from ~90 getIds()/getNames() call
        // sites, so they cannot.
        if (!self::$HookManager) {
            return false;
        }
        // Asking a plugin for a boundary must not recurse into asking a
        // plugin for a boundary. Two ways in, and neither is theoretical:
        //
        //   - HookManager::processEvent() primes its known-event cache with
        //     Route::getIds('hookevent'), which is a scoped read, which
        //     arrives back here. The cache is assigned AFTER that call
        //     returns, so on re-entry the guard is still null and the
        //     recursion has no floor -- it exhausts memory rather than
        //     erroring, which is why it looks like a hung request.
        //   - A listener that computes its own boundary by reading through
        //     getIds()/getNames() -- the obvious way to write one -- does
        //     the same thing one level further out.
        //
        // The nested read is answered with CORE's boundary alone. That is
        // the safe direction: the outer call still applies the plugin's,
        // and a boundary is only ever a narrowing, so the inner read is
        // wider than the caller's answer and never wider than core allows.
        if (self::$_inPluginScope) {
            return false;
        }
        return !self::_isUnrestricted($userID);
    }
    /**
     * A plugin's object boundary for a list, as a SQL fragment, or null.
     *
     * The list-side counterpart of OBJECT_SCOPE_CHECK, and the reason it
     * exists: OBJECT_SCOPE_CHECK is only ever consulted about ONE object,
     * so a plugin can veto `GET /host/5` and has no way at all to bound
     * `GET /host/list`. On 1.5 the same plugin could, through this event
     * and API_SCOPE_IDS. Firing them here means a plugin written against
     * 1.5 keeps bounding lists after the upgrade instead of silently
     * ceasing to -- and silently ceasing to would fail OPEN, which is the
     * direction that matters.
     *
     * The name keeps its API_ prefix even though this now fires for page
     * routes as well. It is a compatibility contract: a 1.5 plugin
     * registers THIS string, and a tidier name would leave every one of
     * them inert, which is the whole failure being fixed.
     *
     * THE RETURN IS A TRI-STATE, and it is not the id list's:
     *
     *   null      nobody answered -- fall through to API_SCOPE_IDS
     *   '<sql>'   narrow with this expression
     *   '1=0'     a real answer meaning "you may see nothing"
     *
     * There is deliberately no empty-string state. An empty fragment is
     * indistinguishable from silence, so it is READ as silence: a listener
     * meaning "nothing" must say so in SQL. Treating '' as deny-all would
     * make an accidental '' deny; treating it as a boundary would emit
     * `WHERE ()`, a syntax error. Reading it as no-answer is the only
     * option that fails toward the id-list path rather than toward
     * either a broken query or a silent policy change.
     *
     * $idExpr is the caller's own id column, already quoted and qualified,
     * so a listener can write `EXISTS (... WHERE assoc.hostID = <idExpr>)`
     * without knowing the table name or guessing at ambiguity in a join.
     *
     * Inert with no listener registered, which is every stock install.
     *
     * @param string   $node   the node being listed
     * @param string   $idExpr the object-id column, quoted and qualified
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return string|null the fragment, or null for no answer
     */
    private static function _pluginScopeWhere($node, $idExpr, $userID = null)
    {
        if (!self::_pluginScopeApplies($userID)) {
            return null;
        }
        // 'classname' and not 'node': the payload key is part of the
        // contract a 1.5 plugin was written against.
        $classname = strtolower(trim((string)$node));
        $where = null;
        self::$_inPluginScope = true;
        try {
            self::$HookManager->processEvent(
                'API_SCOPE_WHERE',
                [
                    'classname' => &$classname,
                    'idExpr' => &$idExpr,
                    'where' => &$where
                ]
            );
        } finally {
            // finally, not a trailing assignment: a listener that throws
            // would otherwise leave the guard set for the rest of the
            // request and silently disable every plugin boundary after it.
            self::$_inPluginScope = false;
        }
        if (!is_string($where)) {
            return null;
        }
        $where = trim($where);
        return '' === $where ? null : $where;
    }
    /**
     * A plugin's object boundary for a list, as ids, or null.
     *
     * Consulted only when nothing answered API_SCOPE_WHERE. A fragment
     * costs one expression whatever the fleet size; an id list costs a
     * lookup of every object the caller may see, materialised into PHP, on
     * every request. Both are supported because a plugin written before
     * the fragment event existed knows only this one.
     *
     * THE RETURN IS A TRI-STATE and it is NOT the fragment's:
     *
     *   null        no boundary -- leave the list alone
     *   array(...)  narrow to exactly these ids
     *   array()     a real answer meaning "nothing"
     *
     * null is the ONLY value meaning unbounded. `if (!$ids)` is true for
     * both null and array(), so a caller written that way shows every
     * object to the one caller entitled to none. Test `null ===`.
     *
     * Every element is put through intval here, once, so the callers may
     * interpolate the result into SQL.
     *
     * @param string   $node   the node being listed
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return array|null ids to narrow to, or null for no boundary
     */
    private static function _pluginScopeIDs($node, $userID = null)
    {
        if (!self::_pluginScopeApplies($userID)) {
            return null;
        }
        $classname = strtolower(trim((string)$node));
        $ids = null;
        self::$_inPluginScope = true;
        try {
            self::$HookManager->processEvent(
                'API_SCOPE_IDS',
                [
                    'classname' => &$classname,
                    'ids' => &$ids
                ]
            );
        } finally {
            self::$_inPluginScope = false;
        }
        return (
            is_array($ids) ?
            array_values(array_map('intval', $ids)) :
            null
        );
    }
    /**
     * ANDs core's boundary fragment together with a plugin's.
     *
     * Deny-wins by construction: each side can only ever remove rows the
     * other allowed. Both are parenthesised because a fragment is written
     * by someone else and may contain OR -- `a OR b AND c` would bind the
     * boundary to one arm and leave the rest matching server-wide, which is
     * the same mistake unisearch() carries a comment about.
     *
     * @param string|null $core   core's fragment, or null
     * @param string|null $plugin the plugin's fragment, or null
     *
     * @return string|null the combined fragment, or null when neither
     *                     side answered
     */
    private static function _andScopeFragment($core, $plugin)
    {
        if (null === $core) {
            return $plugin;
        }
        if (null === $plugin) {
            return $core;
        }
        return sprintf('(%s) AND (%s)', $core, $plugin);
    }
    /**
     * Intersects core's id boundary with a plugin's.
     *
     * The id-list twin of _andScopeFragment(), with the same property: an
     * intersection can only shrink. An empty result is passed on as an
     * empty ARRAY and not as null -- that is a real deny-all, and the two
     * are the trap this file documents in three other places.
     *
     * @param array|null $core   core's ids, or null for no boundary
     * @param array|null $plugin the plugin's ids, or null
     *
     * @return array|null the combined ids, or null when neither answered
     */
    private static function _composeScopeIDs($core, $plugin)
    {
        if (null === $core) {
            return $plugin;
        }
        if (null === $plugin) {
            return $core;
        }
        return array_values(
            array_intersect(array_map('intval', $core), $plugin)
        );
    }
    /**
     * Does ONE object satisfy the plugin boundary the lists are narrowed
     * with?
     *
     * Keeps `GET /<class>/<id>` and `GET /<class>/list` telling the same
     * story. The fragment is preferred and evaluated as a bounded existence
     * check -- one row at most, the id bound as a parameter, and the
     * plugin's id list never materialised.
     *
     * Allows when there is nothing to evaluate. A node with no model class,
     * or a model with no table, is not something a query can be built
     * against; a plugin that wants to deny such an object still has
     * OBJECT_SCOPE_CHECK, which is the event written for exactly that
     * decision and is fired first.
     *
     * @param string   $node   the node being checked
     * @param int      $id     the target object id
     * @param int|null $userID the acting user (defaults to current)
     *
     * @return bool
     */
    private static function _objectPassesPluginScope($node, $id, $userID = null)
    {
        if (!self::_pluginScopeApplies($userID)) {
            return true;
        }
        $vars = self::_scopeClassVars($node);
        if (null === $vars) {
            return true;
        }
        list($table, $idCol) = $vars;
        $frag = self::_pluginScopeWhere(
            $node,
            sprintf('`%s`.`%s`', $table, $idCol),
            $userID
        );
        if (null !== $frag) {
            return self::_objectSatisfies($table, $idCol, $id, $frag);
        }
        $ids = self::_pluginScopeIDs($node, $userID);
        if (null === $ids) {
            return true;
        }
        return in_array((int)$id, $ids, true);
    }
    /**
     * The table and id column behind a node, or null when there is none.
     *
     * Memoised per node. objectInScope() is called once per id on a mass
     * operation, and reflecting a class' default properties for each of
     * several hundred ids is the shape the grid query-storm bugs had.
     *
     * @param string $node the node
     *
     * @return array|null [table, idColumn], or null
     */
    private static function _scopeClassVars($node)
    {
        $node = strtolower(trim((string)$node));
        if (array_key_exists($node, self::$_scopeClassVars)) {
            return self::$_scopeClassVars[$node];
        }
        $vars = null;
        // Resolved through qualify(), which is the same lookup getClass()
        // performs on the next line, so the guard and the call cannot disagree
        // about which class a node names.
        //
        // Two wrong spellings have already been here. __NAMESPACE__ . '\\'
        // . $node builds FOG\Auth\host, which nothing declares. The BARE
        // $node worked only while every model re-exported itself globally --
        // once those aliases went (ADR 0013 §2) it stopped resolving too.
        //
        // Both fail the same way, and it is the dangerous way: class_exists()
        // is simply false, $vars stays null, and objectInScope() then has no
        // table to test against. Nothing is logged and nothing errors. Access
        // control that cannot find its own model must never look like access
        // control that ran.
        $qualified = self::qualify($node);
        if (class_exists($qualified, true)) {
            $props = self::getClass($node, '', true);
            if (!empty($props['databaseTable'])
                && !empty($props['databaseFields']['id'])
            ) {
                $vars = [
                    $props['databaseTable'],
                    $props['databaseFields']['id']
                ];
            }
        }
        self::$_scopeClassVars[$node] = $vars;
        return $vars;
    }
    /**
     * Is there a row with this id that also satisfies the fragment?
     *
     * A query that cannot run answers NO, and that is the safe direction
     * here: this decides whether to serve a single object, so refusing one
     * the caller was entitled to is a visible, reportable failure, where
     * serving one they were not is silent.
     *
     * @param string $table the model's table
     * @param string $idCol the model's id column
     * @param int    $id    the target object id
     * @param string $frag  the boundary fragment
     *
     * @return bool
     */
    private static function _objectSatisfies($table, $idCol, $id, $frag)
    {
        $sql = sprintf(
            'SELECT COUNT(*) AS `cnt` FROM `%s` '
            . 'WHERE `%s`.`%s` = :oid AND (%s)',
            $table,
            $table,
            $idCol,
            $frag
        );
        try {
            $res = self::$DB->query($sql, [], ['oid' => (int)$id]);
            if (false !== $res->error) {
                return false;
            }
            $row = $res->fetch(\PDO::FETCH_ASSOC)->get();
        } catch (\Exception $e) {
            return false;
        }
        return is_array($row) && isset($row['cnt']) && (int)$row['cnt'] > 0;
    }
    /**
     * Enforce object scope for a management page request. Allowed →
     * returns silently. Denied → 403 JSON (AJAX) or a flash message plus
     * redirect home (full page), then exits. Mirrors the denial UX of
     * requirePagePermission.
     *
     * @param string $node the page node
     * @param int    $id   the target object id (0/none = skipped)
     *
     * @return void
     */
    public static function requirePageObjectScope($node, $id)
    {
        if (self::objectInScope($node, $id)) {
            return;
        }
        if (self::$ajax) {
            http_response_code(HTTPResponseCodes::HTTP_FORBIDDEN);
            header('Content-Type: application/json');
            echo json_encode(
                ['error' => _('You do not have permission to perform this action.')]
            );
            exit;
        }
        self::setMessage(
            _('You do not have permission to access this item.'),
            _('Permission denied'),
            'warning'
        );
        self::_redirectHomeAndEnd();
    }
    /**
     * Enforce object scope across a batch of ids (mass op). Airtight
     * stance: if ANY id is out of scope the whole request is denied — no
     * silent drop of the offending ids. The first out-of-scope id denies
     * and exits via requirePageObjectScope.
     *
     * @param string $node the page node
     * @param array  $ids  the target object ids
     *
     * @return void
     */
    public static function requirePageObjectScopeMass($node, $ids)
    {
        foreach ((array)$ids as $id) {
            self::requirePageObjectScope($node, $id);
        }
    }
    /**
     * Enforce object scope for an API request. Allowed → returns
     * silently. Denied → 403 and exit.
     *
     * @param string $class the model class url parameter
     * @param int    $id    the target object id (0/none = skipped)
     *
     * @return void
     */
    public static function requireApiObjectScope($class, $id)
    {
        try {
            self::assertApiObjectScope($class, $id);
        } catch (RouteProblem $e) {
            Route::sendResponse($e->getCode(), $e->body());
        }
    }
    /**
     * requireApiObjectScope() for a router service, which throws a refusal
     * and leaves the response to its handler (ADR 0066).
     *
     * @param string $class the model class url parameter
     * @param int    $id    the target object id (0/none = skipped)
     *
     * @throws RouteProblem 403 when the object is out of scope.
     *
     * @return void
     */
    public static function assertApiObjectScope($class, $id)
    {
        if (self::objectInScope($class, $id)) {
            return;
        }
        // `auth.out_of_scope` lets the emitter answer a 404 with the body of
        // a real miss on the versioned prefix (ADR 0049 rule 7). The class is
        // recorded because a fixed route has no :class segment to read it
        // from, and the miss body names the class.
        Problem::outOfScope($class);
        throw RouteProblem::coded(
            HTTPResponseCodes::HTTP_FORBIDDEN,
            'auth.out_of_scope',
            _('You do not have permission to perform'
                . ' this action.')
        );
    }
    /**
     * The ids of every role granting exactly this permission string.
     *
     * Reads the table directly rather than going through Route::getIds().
     * Permission strings are the one kind of value that collides with the
     * query builder's caller-facing wildcard syntax: '*' and '+' are what
     * the RBAC grammar uses for "everything" and what the builder used to
     * rewrite into a SQL '%'. Route::expandSearchWildcards() now confines
     * that rewrite to request-supplied filters, but a permission lookup
     * should not depend on that distinction holding -- it is the query
     * whose wrong answer unlocks the install, so it owns its own SQL.
     *
     * Matches the exact string only. 'host.*' and '*' are DIFFERENT
     * permissions here; wildcard semantics are applied when a permission is
     * CHECKED (see can()), not when roles holding one are listed.
     *
     * @param string $permission the permission string, e.g. '*'
     *
     * @throws \Exception when the read fails
     *
     * @return array role ids
     */
    public static function rolesHolding($permission)
    {
        $rows = self::_guardRows(
            'rolePermissions',
            'SELECT DISTINCT `rpRoleID` FROM `rolePermissions` '
            . 'WHERE `rpName` = :perm',
            ['perm' => (string)$permission]
        );
        $roleIDs = [];
        foreach ($rows as $row) {
            $roleIDs[] = (int)$row['rpRoleID'];
        }
        return $roleIDs;
    }
    /**
     * Is there at least one effective administrator besides the excluded
     * users? An effective administrator is a user holding the global '*'
     * permission through any role, directly or via a group. Used by the
     * lockout guards in role/user management and by the delete guard.
     *
     * @param array $excludeUserIDs user ids to pretend do not exist
     *
     * @return bool
     */
    public static function effectiveAdminExists($excludeUserIDs = [])
    {
        return self::adminExistsGiven(['excludeUsers' => $excludeUserIDs]);
    }
    /**
     * Would at least one effective administrator remain after applying the
     * proposed changes? Simulates the change against current membership
     * and star-role state without touching the database, so every lockout
     * guard (role delete, permission edit, membership edit, user delete)
     * asks the same question the same way.
     *
     * Recognized keys in $changes (all optional):
     * - 'excludeUsers'     => [userID, ...] users to pretend do not exist
     *                         (user deletion).
     * - 'roleUsers'        => [roleID => [userID, ...]] proposed FULL
     *                         membership of specific roles.
     * - 'userRoles'        => [userID => [roleID, ...]] proposed FULL role
     *                         list of specific users.
     * - 'rolePermissions'  => [roleID => [perm, ...]] proposed FULL
     *                         permission list of specific roles
     *                         (memberships unchanged).
     * - 'removeRoles'      => [roleID, ...] roles about to be deleted —
     *                         their assocs vanish, so members lose whatever
     *                         those roles granted them.
     * - 'groupUsers'       => [groupID => [userID, ...]] proposed FULL
     *                         membership of specific groups.
     * - 'userGroups'       => [userID => [groupID, ...]] proposed FULL
     *                         group list of specific users.
     * - 'groupRoles'       => [groupID => [roleID, ...]] proposed FULL role
     *                         list of specific groups.
     * - 'removeGroups'     => [groupID, ...] groups about to be deleted —
     *                         their memberships and role assignments vanish.
     * - 'localOnly'        => true count only administrators who can
     *                         authenticate without an external identity
     *                         provider (see below).
     * - 'authSources'      => [userID => 'source'] proposed users.uAuthSource
     *                         values, '' meaning local. Only consulted under
     *                         'localOnly'.
     * - 'disabled'         => [userID => bool] proposed users.uDisabled
     *                         values. Consulted unless 'countDisabled'.
     * - 'countDisabled'    => true count disabled administrators too. For
     *                         the PRESERVES guards only.
     * - 'interactiveOnly'  => true count only administrators who can sign in
     *                         to the web interface.
     * - 'apiOnly'          => [userID => bool] proposed users.uAPIOnly
     *                         values. Only consulted under 'interactiveOnly'.
     * - 'types'            => [userID => type] proposed users.uType values.
     *                         Only consulted under 'interactiveOnly'.
     *
     * A user is an effective administrator when they hold '*', counting
     * roles reached both directly and through any group they belong to, and
     * their account is not disabled.
     *
     * Under 'localOnly' they must also carry an empty users.uAuthSource.
     * That column makes an account unable to log in with a local password
     * (see User::passwordValidate()), so an install whose every
     * administrator carries one has no way in at all while its directory is
     * unreachable. The break-glass guards ask this together with
     * 'interactiveOnly' (see localAdminExists()).
     *
     * A fog-user-token deliberately does NOT count. It reaches the API and
     * not the UI, and it is a bearer secret that can be rotated, revoked or
     * simply lost -- an install whose only remaining way in is a token
     * somebody may no longer have is not one this guard should call safe.
     *
     * @param array $changes the proposed changes (see above)
     *
     * @throws \Exception when a read fails: "none" would let a change
     *                    through a guard that only preserves (#3719)
     *
     * @return bool
     */
    public static function adminExistsGiven($changes = [])
    {
        self::$_adminColumnUnreadable = false;
        self::$_disabledUnreadable = false;
        $types = [];
        self::$HookManager->processEvent(
            'USER_TYPES_FILTER',
            ['types' => &$types]
        );
        // Read the users table directly rather than through Route::getIds(),
        // for the reason rolesHolding() and _externalUsers() do and for one
        // more that is specific to this read: ids() carries the CALLER'S
        // object scope when it is serving a request, and `user` is a scoped
        // node. A request with no signed-in user is bounded to nothing at
        // all -- scopedObjectWhere() answers '1=0' -- so this read came back
        // EMPTY, and a guard that can see no users concludes no
        // administrator would remain and refuses.
        //
        // That is not hypothetical: the OIDC callback applies the provider's
        // groups before the session exists, so any sign-in whose group
        // mapping removed a role or a group membership refused itself with
        // "This would leave no account able to administer FOG." A
        // site-scoped administrator hit the same thing from the other
        // direction -- they see only their own sites' users, which is right
        // for a list and wrong for this question.
        //
        // A lockout guard asks about the WHOLE install, so it must never be
        // answered through one caller's view of it.
        $allUsers = self::_userIDs();
        $special = (count($types) ? self::_userIDs($types) : []);
        $exclude = array_map(
            'intval',
            (array)($changes['excludeUsers'] ?? [])
        );
        $users = array_diff($allUsers, $special, $exclude);
        /*
         * A disabled administrator cannot administer anything (#3158 U5a):
         * no way in accepts the account. So every guard counts enabled
         * administrators only, whichever question it asks. A guard that
         * cannot read the flag cannot tell which administrators count, so
         * it refuses: closed, not open (#2659).
         *
         * 'countDisabled' skips this, for the two PRESERVES guards only.
         * They ask with the disabled administrators and without them, and
         * refuse a change that takes the last one away in either count. So
         * the last one is protected while disabled too: the account can be
         * enabled again. See _onlyDisabledBefore().
         */
        if (empty($changes['countDisabled'])) {
            $disabled = self::_disabledUsers($changes);
            if (null === $disabled) {
                self::$_adminColumnUnreadable = true;
                self::$_disabledUnreadable = true;
                return false;
            }
            $users = array_diff($users, $disabled);
        }
        if (!empty($changes['localOnly'])) {
            $external = self::_externalUsers($changes);
            if (null === $external) {
                // A guard that cannot read the column cannot tell local
                // admins from external ones, so it refuses: closed, not
                // open (#2659).
                self::$_adminColumnUnreadable = true;
                return false;
            }
            $users = array_diff($users, $external);
        }
        /*
         * Independent of localOnly, and deliberately so. They answer
         * different questions: localOnly asks who can get in without the
         * directory, this asks who can reach the UI at all. A
         * directory-sourced account that can sign in interactively is an
         * interactive one. localAdminExists() asks both, because an
         * API-only account with a local password is no way in (#3747).
         */
        if (!empty($changes['interactiveOnly'])) {
            $apiOnly = self::_apiOnlyUsers($changes);
            if (null === $apiOnly) {
                // A guard that cannot read the column cannot tell
                // interactive admins from API-only ones, so it refuses:
                // closed, not open (#2659).
                self::$_adminColumnUnreadable = true;
                return false;
            }
            $users = array_diff($users, $apiOnly);
            $blocked = self::_typeBlockedUsers($changes);
            if (null === $blocked) {
                self::$_adminColumnUnreadable = true;
                return false;
            }
            $users = array_diff($users, $blocked);
        }
        // Direct membership as roleID => [userIDs].
        $membership = [];
        $rows = self::_guardRows(
            'roleUserAssoc',
            'SELECT `ruaRoleID`, `ruaUserID` FROM `roleUserAssoc`'
        );
        foreach ($rows as $row) {
            $membership[(int)$row['ruaRoleID']][] = (int)$row['ruaUserID'];
        }
        // Group membership as groupID => [userIDs].
        $groupMembers = [];
        $rows = self::_guardRows(
            'userGroupMembers',
            'SELECT `ugmGroupID`, `ugmUserID` FROM `userGroupMembers`'
        );
        foreach ($rows as $row) {
            $groupMembers[(int)$row['ugmGroupID']][] = (int)$row['ugmUserID'];
        }
        // Group role assignments as groupID => [roleIDs].
        $groupRoles = [];
        $rows = self::_guardRows(
            'roleUserGroupAssoc',
            'SELECT `rugGroupID`, `rugRoleID` FROM `roleUserGroupAssoc`'
        );
        foreach ($rows as $row) {
            $groupRoles[(int)$row['rugGroupID']][] = (int)$row['rugRoleID'];
        }
        $starRoles = self::rolesHolding('*');
        // Apply direct role<->user deltas.
        foreach ((array)($changes['roleUsers'] ?? []) as $rid => $uids) {
            $membership[(int)$rid] = array_map('intval', (array)$uids);
        }
        foreach ((array)($changes['userRoles'] ?? []) as $uid => $rids) {
            $uid = (int)$uid;
            foreach ($membership as $rid => &$uids2) {
                $uids2 = array_values(array_diff($uids2, [$uid]));
            }
            unset($uids2);
            foreach ((array)$rids as $rid) {
                $membership[(int)$rid][] = $uid;
            }
        }
        // Apply group<->user membership deltas.
        foreach ((array)($changes['groupUsers'] ?? []) as $gid => $uids) {
            $groupMembers[(int)$gid] = array_map('intval', (array)$uids);
        }
        foreach ((array)($changes['userGroups'] ?? []) as $uid => $gids) {
            $uid = (int)$uid;
            foreach ($groupMembers as $gid => &$uids2) {
                $uids2 = array_values(array_diff($uids2, [$uid]));
            }
            unset($uids2);
            foreach ((array)$gids as $gid) {
                $groupMembers[(int)$gid][] = $uid;
            }
        }
        // Apply group<->role deltas.
        foreach ((array)($changes['groupRoles'] ?? []) as $gid => $rids) {
            $groupRoles[(int)$gid] = array_map('intval', (array)$rids);
        }
        foreach ((array)($changes['rolePermissions'] ?? []) as $rid => $perms) {
            $rid = (int)$rid;
            $starRoles = array_values(array_diff($starRoles, [$rid]));
            if (in_array('*', (array)$perms, true)) {
                $starRoles[] = $rid;
            }
        }
        foreach ((array)($changes['removeRoles'] ?? []) as $rid) {
            $rid = (int)$rid;
            unset($membership[$rid]);
            $starRoles = array_values(array_diff($starRoles, [$rid]));
            // A deleted role also vanishes from every group that held it.
            foreach ($groupRoles as $gid => &$rids2) {
                $rids2 = array_values(array_diff($rids2, [$rid]));
            }
            unset($rids2);
        }
        foreach ((array)($changes['removeGroups'] ?? []) as $gid) {
            $gid = (int)$gid;
            unset($groupMembers[$gid], $groupRoles[$gid]);
        }
        // Fold group-sourced roles into effective membership: every member
        // of a group inherits that group's roles.
        foreach ($groupRoles as $gid => $rids) {
            $members = $groupMembers[$gid] ?? [];
            if (!count($members) || !count($rids)) {
                continue;
            }
            foreach ($rids as $rid) {
                $membership[$rid] = array_merge(
                    $membership[$rid] ?? [],
                    $members
                );
            }
        }
        // A role-less user used to count as an implicit administrator here.
        // With the fallback gone they have no access at all, so treating
        // them as proof that someone can still administer FOG would make
        // this guard answer "yes" precisely when an install has locked
        // itself out. Only a real holder of '*' counts now.
        foreach ($starRoles as $rid) {
            if (count(array_intersect($membership[$rid] ?? [], $users))) {
                return true;
            }
        }
        return false;
    }
    /**
     * Reads the rows of a role, group or permission table for
     * adminExistsGiven(), or refuses.
     *
     * @param string $table  the table read, for the refusal
     * @param string $sql    the SELECT
     * @param array  $params its parameters
     *
     * @throws \Exception when the read fails
     *
     * @return array the rows
     */
    private static function _guardRows($table, $sql, array $params = [])
    {
        $db = self::$DB->query(self::guardSql($sql), [], $params);
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // After the fetch, so that one check covers both halves of the read.
        if ($db->error) {
            self::refuseGuardUnreadable($table);
        }
        // (array)false is [false], which made a phantom row with ID 0 (#2658).
        return $rows ?: [];
    }
    /**
     * Every user id, or only those of the given uType values.
     *
     * Owns its SQL for the reason given at the head of adminExistsGiven():
     * the routed read is scoped to whoever is asking, and this question is
     * about the install rather than about the caller.
     *
     * @param array $types uType values to restrict to; all users when empty
     *
     * @return array user ids
     */
    private static function _userIDs(array $types = [])
    {
        $sql = 'SELECT `uID` FROM `users`';
        $params = [];
        if (count($types)) {
            $names = [];
            foreach (array_values($types) as $index => $type) {
                $name = sprintf('type%d', $index);
                $names[] = ':' . $name;
                $params[$name] = (int)$type;
            }
            $sql .= ' WHERE `uType` IN (' . implode(',', $names) . ')';
        }
        // A failed read of the special user types counted them as
        // administrators (#3351), and a read that broke at the fetch counted
        // as no users at all, so nobody was left to protect. _guardRows()
        // looks after the fetch and refuses both.
        $rows = self::_guardRows('users', $sql, $params);
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row['uID'];
        }
        return $ids;
    }
    /**
     * The user ids whose identity is owned by an external provider, after
     * applying any proposed users.uAuthSource changes.
     *
     * Reads the column directly rather than going through Route::getIds()
     * for the reason rolesHolding() does: an auth source is an opaque
     * plugin-chosen string, and the query builder rewrites '*' and '+' in a
     * scalar filter value into a SQL LIKE wildcard. This is a query whose
     * wrong answer unlocks -- or bricks -- the install, so it owns its SQL.
     *
     * @param array $changes the proposed changes; 'authSources' is honored
     *
     * @return array|null user ids, or null when the column could not be read
     */
    private static function _externalUsers($changes = [])
    {
        $db = self::$DB->query(
            self::guardSql('SELECT `uID`, `uAuthSource` FROM `users`')
        );
        // fetch_all on a refused statement can still answer [] (#3351).
        if ($db->error) {
            self::refuseGuardUnreadable('users');
        }
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false === $rows) {
            return null;
        }
        $stored = [];
        // A failed read returns null above (#2659); an empty result is no rows.
        foreach ($rows ?: [] as $row) {
            $stored[(int)$row['uID']] = (string)$row['uAuthSource'];
        }
        return self::externalUsersGiven(
            $stored,
            (array)($changes['authSources'] ?? [])
        );
    }
    /**
     * Which of these accounts an external provider would own.
     *
     * The decision half of _externalUsers(), split out because it is the
     * part with rules in it and the only part testable without a database:
     * a proposed source REPLACES the stored one rather than adding to it,
     * and an empty (or whitespace) source means local. Getting either
     * backwards would make the break-glass guards answer confidently and
     * wrongly, in the direction that locks an install out.
     *
     * @param array $stored   userID => stored users.uAuthSource
     * @param array $proposed userID => proposed users.uAuthSource
     *
     * @return array user ids
     */
    public static function externalUsersGiven(array $stored, array $proposed)
    {
        foreach ($proposed as $uid => $source) {
            $stored[(int)$uid] = (string)$source;
        }
        $external = [];
        foreach ($stored as $uid => $source) {
            if ('' !== trim((string)$source)) {
                $external[] = (int)$uid;
            }
        }
        return $external;
    }
    /**
     * The user ids barred from interactive sign-in, after applying any
     * proposed users.uAPIOnly changes.
     *
     * Reads the column directly for the reason _externalUsers() does: this
     * is a query whose wrong answer either bricks the install or lets it be
     * bricked, so it owns its SQL rather than inheriting the query
     * builder's wildcard handling.
     *
     * @param array $changes the proposed changes; 'apiOnly' is honored
     *
     * @return array|null user ids, or null when the column could not be read
     */
    private static function _apiOnlyUsers($changes = [])
    {
        $db = self::$DB->query(
            self::guardSql('SELECT `uID`, `uAPIOnly` FROM `users`')
        );
        // fetch_all on a refused statement can still answer [] (#3351).
        if ($db->error) {
            self::refuseGuardUnreadable('users');
        }
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false === $rows) {
            return null;
        }
        $stored = [];
        // A failed read returns null above (#2659); an empty result is no rows.
        foreach ($rows ?: [] as $row) {
            $stored[(int)$row['uID']] = (string)$row['uAPIOnly'];
        }
        return self::apiOnlyUsersGiven(
            $stored,
            (array)($changes['apiOnly'] ?? [])
        );
    }
    /**
     * Which of these accounts would be barred from signing in.
     *
     * The decision half of _apiOnlyUsers(), split out for the same reason
     * externalUsersGiven() is: it is the part with rules in it and the only
     * part testable without a database. A proposed value REPLACES the
     * stored one. Every stored number that is not zero is API-only, as for
     * User::isAPIOnly(): the guard and the sign-in must give one answer.
     *
     * @param array $stored   userID => stored users.uAPIOnly
     * @param array $proposed userID => proposed users.uAPIOnly
     *
     * @return array user ids
     */
    public static function apiOnlyUsersGiven(array $stored, array $proposed)
    {
        foreach ($proposed as $uid => $flag) {
            $stored[(int)$uid] = $flag ? '1' : '0';
        }
        $apiOnly = [];
        foreach ($stored as $uid => $flag) {
            if (0 !== (int)$flag) {
                $apiOnly[] = (int)$uid;
            }
        }
        return $apiOnly;
    }
    /**
     * The user ids whose account is disabled, after applying any proposed
     * users.uDisabled changes (#3158 U5a).
     *
     * Owns its SQL for the reason _externalUsers() does. A database that has
     * not yet run gh3158-user-disabled has no column, and nobody on it is
     * disabled, so that read answers no ids: an upgrade must not refuse
     * every guard before its schema step runs. Any other failed read answers
     * null, and the guard refuses.
     *
     * @param array $changes the proposed changes; 'disabled' is honored
     *
     * @return array|null user ids, or null when the column could not be read
     */
    private static function _disabledUsers($changes = [])
    {
        $db = self::$DB->query(
            self::guardSql('SELECT `uID`, `uDisabled` FROM `users`')
        );
        // fetch_all on a refused statement can still answer [] (#3351).
        $rows = $db->error
            ? false
            : $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false === $rows) {
            // tableColumns() answers [] when it cannot read either, and []
            // is "do not know", which refuses.
            $columns = DatabaseManager::tableColumns('users');
            if (!count($columns) || in_array('udisabled', $columns, true)) {
                return null;
            }
            $rows = [];
        }
        $stored = [];
        foreach ($rows ?: [] as $row) {
            $stored[(int)$row['uID']] = $row['uDisabled'] ?? 0;
        }
        return self::disabledUsersGiven(
            $stored,
            (array)($changes['disabled'] ?? [])
        );
    }
    /**
     * Which of these accounts would be disabled.
     *
     * The decision half of _disabledUsers(), testable without a database. A
     * proposed value REPLACES the stored one. A non-zero number is
     * disabled; a NULL, an empty string and 0 are enabled, the reading
     * User::isDisabled() uses.
     *
     * @param array $stored   userID => stored users.uDisabled
     * @param array $proposed userID => proposed disabled (bool)
     *
     * @return array user ids
     */
    public static function disabledUsersGiven(array $stored, array $proposed)
    {
        foreach ($proposed as $uid => $flag) {
            $stored[(int)$uid] = $flag ? 1 : 0;
        }
        $disabled = [];
        foreach ($stored as $uid => $flag) {
            if (0 !== (int)$flag) {
                $disabled[] = (int)$uid;
            }
        }
        return $disabled;
    }
    /**
     * The user ids whose account type the password sign-in refuses, after
     * applying any proposed users.uType changes (#3791).
     *
     * User::typeSignsIn() decides, as for the password sign-in. It is asked once for each type.
     *
     * @param array $changes the proposed changes; 'types' is honored
     *
     * @return array|null user ids, or null when the column could not be read
     */
    private static function _typeBlockedUsers($changes = [])
    {
        $db = self::$DB->query(
            self::guardSql('SELECT `uID`, `uType` FROM `users`')
        );
        if ($db->error) {
            self::refuseGuardUnreadable('users');
        }
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false === $rows) {
            return null;
        }
        $types = [];
        foreach ($rows ?: [] as $row) {
            $types[(int)$row['uID']] = (int)$row['uType'];
        }
        foreach ((array)($changes['types'] ?? []) as $uid => $type) {
            $types[(int)$uid] = (int)$type;
        }
        $signsIn = [];
        $blocked = [];
        foreach ($types as $uid => $type) {
            if (!isset($signsIn[$type])) {
                // The hook may rewrite its copy.
                $asked = $type;
                $signsIn[$type] = User::typeSignsIn($asked);
            }
            if (!$signsIn[$type]) {
                $blocked[] = $uid;
            }
        }
        return $blocked;
    }
    /**
     * Is there an administrator who can actually sign in to the UI?
     *
     * @param array $changes the proposed changes (see adminExistsGiven())
     *
     * @return bool
     */
    public static function interactiveAdminExists($changes = [])
    {
        $changes['interactiveOnly'] = true;
        return self::adminExistsGiven($changes);
    }
    /**
     * Refuses a change that would leave nobody able to sign in and
     * administer FOG.
     *
     * An API-only administrator is not locked out -- it can still work over
     * REST -- so this is a weaker property than the other two guards and
     * has to be, or marking a service account API-only on an install that
     * has no interactive administrator would be refused for no reason. What
     * it protects against is the plausible accident: marking the account
     * you are signed in as, or the last one anybody signs in as, and
     * discovering that the only way back is a token that may not exist yet.
     * A brand-new API-only account has no token until somebody issues one,
     * and issuing one takes a UI session.
     *
     * PRESERVES rather than REQUIRES, exactly like
     * assertLocalAdminRemains(): an install that already has no interactive
     * administrator has nothing here to protect, and refusing its
     * operations would brick it to defend a property it already gave up.
     *
     * When the uAPIOnly or uType column cannot be read, it refuses: it cannot tell
     * whether an interactive administrator exists (#2659).
     *
     * @param array  $changes the proposed changes (see adminExistsGiven())
     * @param string $subject the class being changed, for the audit row
     * @param array  $ids     the rows being changed, for the audit row
     *
     * @throws Exception when the last interactive administrator would be
     *                   lost, or when one of the two columns cannot be read
     * @return void
     */
    public static function assertInteractiveAdminRemains(
        $changes = [],
        $subject = '',
        $ids = []
    ) {
        // A disabled administrator counts here (see 'countDisabled').
        if (!self::interactiveAdminExists(['countDisabled' => true])) {
            // "No interactive admin" lets the change through. An unreadable
            // column also answers false, so tell the two apart from
            // this same read, and refuse on the second (#2659).
            if (self::$_adminColumnUnreadable) {
                self::_auditRefusal(
                    'guard.lastinteractiveadmin',
                    'the account sign-in settings could not be read',
                    $subject,
                    $ids
                );
                throw new \Exception(
                    _(
                        'The account sign-in settings could not be read, so this '
                        . 'change is refused.'
                    )
                );
            }
            return;
        }
        if (self::interactiveAdminExists($changes)
            || self::_onlyDisabledBefore(['interactiveOnly' => true], $changes)
        ) {
            return;
        }
        self::_auditRefusal(
            'guard.lastinteractiveadmin',
            'no account would be able to sign in and administer FOG',
            $subject,
            $ids
        );
        throw new \Exception(
            _(
                'This would leave no account able to sign in and administer '
                . 'FOG.'
            )
        );
    }
    /**
     * Were the administrators of one kind all disabled already, and does the
     * change leave one of them? (#3719)
     *
     * The two PRESERVES guards ask this when no enabled administrator would
     * remain. They refuse when the answer goes from yes to no for one of the
     * two ways to count, with the disabled accounts or without them. Here it
     * goes from yes to no for neither, so the change took nothing away: it
     * is, for example, the delete of an unrelated user.
     *
     * @param array  $kind    the flags of adminExistsGiven() that name the kind
     * @param array  $changes the proposed changes (see adminExistsGiven())
     *
     * @throws \Exception when the disabled flags cannot be read
     * @return bool false too when a flag cannot be read, so the guard refuses
     */
    private static function _onlyDisabledBefore(array $kind, array $changes)
    {
        // The read of the change itself failed: that is not "none remains".
        self::_refuseDisabledUnreadable();
        if (self::$_adminColumnUnreadable) {
            return false;
        }
        $now = self::adminExistsGiven($kind);
        self::_refuseDisabledUnreadable();
        if ($now || self::$_adminColumnUnreadable) {
            return false;
        }
        return self::adminExistsGiven(
            $kind + ['countDisabled' => true] + $changes
        );
    }
    /**
     * Is there an administrator who can sign in without a directory?
     *
     * An API-only account is not one: it cannot sign in at all (#3747).
     *
     * @param array $changes the proposed changes (see adminExistsGiven())
     *
     * @return bool
     */
    public static function localAdminExists($changes = [])
    {
        $changes['localOnly'] = true;
        $changes['interactiveOnly'] = true;
        return self::adminExistsGiven($changes);
    }
    /**
     * Refuses a change that would leave nobody able to administer FOG
     * without its directory.
     *
     * PRESERVES rather than REQUIRES, and the difference matters: it only
     * refuses when an administrator who can sign in with a local password
     * exists right now.
     * An install that has deliberately moved every administrator to a
     * directory has nothing left for this to protect, and refusing its
     * operations would brick it to defend a property it already gave up.
     *
     * So the rule is "do not be the operation that removes the last one",
     * which is the same standing property assertAdminRemainsAfterDelete()
     * holds for administrators in general.
     *
     * When the uAuthSource, uAPIOnly or uType column cannot be read, it refuses: it
     * cannot tell whether such an administrator exists (#2659).
     *
     * @param array $changes the proposed changes (see adminExistsGiven())
     *
     * @throws Exception when the last local administrator would be lost, or
     *                   when one of the three columns cannot be read
     * @return void
     */
    public static function assertLocalAdminRemains($changes = [])
    {
        // A disabled administrator counts here (see 'countDisabled').
        if (!self::localAdminExists(['countDisabled' => true])) {
            // "No local admin" lets the change through. An unreadable
            // column also answers false, so tell the two apart from this
            // same read, and refuse on the second (#2659).
            if (self::$_adminColumnUnreadable) {
                self::_auditRefusal(
                    'guard.lastlocaladmin',
                    'the account sign-in settings could not be read'
                );
                throw new \Exception(
                    _(
                        'The account sign-in settings could not be read, so '
                        . 'this change is refused.'
                    )
                );
            }
            return;
        }
        if (self::localAdminExists($changes)
            || self::_onlyDisabledBefore(['localOnly' => true, 'interactiveOnly' => true], $changes)
        ) {
            return;
        }
        self::_auditRefusal(
            'guard.lastlocaladmin',
            'no account would be able to administer FOG without its '
            . 'identity provider'
        );
        throw new \Exception(
            _(
                'This would leave no account able to administer FOG without '
                . 'its identity provider.'
            )
        );
    }
    /**
     * Takes ADMIN_GUARD_LOCK, or refuses (#3346).
     *
     * Also taken around the delete of a site, for the last-site check
     * (Route::deletemass()), around a User::save() that can take a sign-in
     * away, and around an edit of a link row (writeAdminLink(), #3719).
     *
     * Call it before the guard reads, and call unlockAdminGuard() in a
     * finally after the write. A second change then waits, and its guard
     * reads the rows the first one left. The lock belongs to the database
     * connection, so an exit() that skips the finally frees it when the
     * connection closes.
     *
     * Fails closed: a lock that is busy for ADMIN_GUARD_LOCK_SECONDS, or a
     * database that cannot lock, refuses the change.
     *
     * @throws \Exception 409 when the lock is not obtained
     * @return void
     */
    public static function lockAdminGuard()
    {
        if (self::$_adminLockDepth > 0) {
            self::$_adminLockDepth++;
            return;
        }
        $got = null;
        try {
            $statement = self::$DB->link()->prepare(
                'SELECT GET_LOCK(' . self::ADMIN_GUARD_LOCK . ', :wait)'
            );
            $statement->execute(
                [':wait' => self::ADMIN_GUARD_LOCK_SECONDS]
            );
            $got = $statement->fetchColumn();
            $statement->closeCursor();
        } catch (\Throwable $e) {
            Problem::logInternal($e, 'admin guard lock');
        }
        if ('1' !== (string)$got) {
            // 0 is a timeout, NULL (or a thrown error) is a database that
            // cannot lock.
            self::_auditRefusal(
                'guard.lastadmin',
                'the administrator check lock was not obtained'
            );
            throw new \Exception(
                _(
                    'Another change to administrator access or to the sites is '
                    . 'in progress, so this change is refused. Try again.'
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        self::$_adminLockDepth = 1;
    }
    /**
     * Releases ADMIN_GUARD_LOCK when the last lockAdminGuard() is done.
     *
     * @return void
     */
    public static function unlockAdminGuard()
    {
        if (self::$_adminLockDepth < 1) {
            return;
        }
        self::$_adminLockDepth--;
        if (self::$_adminLockDepth > 0) {
            return;
        }
        $release = function () {
            try {
                $statement = self::$DB->link()->prepare(
                    'SELECT RELEASE_LOCK(' . self::ADMIN_GUARD_LOCK . ')'
                );
                $statement->execute();
                $statement->closeCursor();
            } catch (\Throwable $e) {
                Problem::logInternal($e, 'admin guard unlock');
            }
        };
        // Inside an outer transaction (a join PUT saves every row in one),
        // the DELETE is not committed yet. Hold the lock until it is, or a
        // second request reads the old rows and passes the guard too.
        if (!PDODB::afterTransaction($release)) {
            $release();
        }
    }
    /**
     * Builds the adminExistsGiven() change map for deleting rows of an
     * RBAC-relevant class, then refuses the delete if it would leave the
     * install with no effective administrator, or with none who can sign in.
     *
     * The guards used to live only in the three management pages, so every
     * path that was not those pages -- the REST API, assocSetter()'s
     * cascade, a plugin calling the ORM -- walked straight past them. Both
     * delete paths in this codebase issue raw SQL (Route::deletemass() and
     * FOGController::destroy() each build their own DELETE), so the guard
     * has to sit on the operations rather than on a model method, which is
     * what makes it a standing property rather than a UI courtesy.
     *
     * It also asks whether the caller may take that much access away
     * (_assertCanTakeAway(), #3767), because every top-level delete by id
     * passes here.
     *
     * Unrecognized classes are not RBAC-relevant and pass through
     * untouched.
     *
     * @param string $classname the model class being deleted from
     * @param array  $ids       the ids of the rows being removed
     *
     * @throws Exception when no administrator would remain, 403 when the
     *                   rows hold more access than the caller
     * @return void
     */
    public static function assertAdminRemainsAfterDelete($classname, $ids)
    {
        $ids = array_values(
            array_filter(array_map('intval', (array)$ids))
        );
        if (count($ids) < 1) {
            return;
        }
        self::_assertCanTakeAway(strtolower((string)$classname), $ids);
        $changes = [];
        switch (strtolower((string)$classname)) {
            case 'user':
                $changes = ['excludeUsers' => $ids];
                break;
            case 'role':
                $changes = ['removeRoles' => $ids];
                break;
            case 'usergroup':
                $changes = ['removeGroups' => $ids];
                break;
            case 'rolepermission':
            case 'roleuserassociation':
            case 'roleusergroupassociation':
            case 'usergroupmember':
                $changes = self::_remaining(
                    strtolower((string)$classname),
                    $ids
                );
                break;
            default:
                return;
        }
        self::assertAdminRemains(
            $changes,
            strtolower((string)$classname),
            $ids
        );
        if (isset($changes['excludeUsers'])) {
            // Deleting an administrator can also be what takes away the last
            // account able to sign in without the directory. The check above
            // does not notice: an install left with nothing but directory
            // administrators passes it, one outage away from locked out.
            self::assertLocalAdminRemains($changes);
        }
    }
    /**
     * Refuses a disable that would lock someone out (#3158 U5a).
     *
     * User::save() calls this for every write that turns an account off, so
     * the edit page, the REST API, the CSV import and a plugin all meet it.
     *
     * A user may not disable their own account: the acting user, or the
     * real administrator behind an impersonation mask. The account they are
     * signed in as is the one they would lose. Then the change must leave an
     * enabled administrator, one who can reach the UI, and one who can sign
     * in without the directory, the same three questions a user delete
     * asks. The plain question goes first, because its message is the one
     * that describes this change.
     *
     * @param int $userID the account to disable
     *
     * @throws \Exception when the disable is refused
     * @return void
     */
    public static function assertMayDisable($userID)
    {
        $userID = (int)$userID;
        $acting = self::$FOGUser instanceof User
            ? (int)self::$FOGUser->get('id')
            : 0;
        if ($userID > 0
            && in_array($userID, [$acting, Identity::realUserID()], true)
        ) {
            self::_auditRefusal(
                'guard.selfdisable',
                'a user cannot disable their own account',
                'user',
                [$userID]
            );
            throw new \Exception(
                _('You cannot disable your own account.')
            );
        }
        $changes = ['disabled' => [$userID => true]];
        if (!self::adminExistsGiven($changes)) {
            self::_refuseNoAdmin('user', [$userID]);
        }
        self::assertInteractiveAdminRemains($changes, 'user', [$userID]);
        self::assertLocalAdminRemains($changes);
    }
    /**
     * Refuses a change that would leave no enabled administrator.
     *
     * Call it after adminExistsGiven() answered false. That answer is also
     * the one an unreadable users.uDisabled gives, and the refusal then
     * names the column instead.
     *
     * @param string $subject the type of the rows changed
     * @param array  $ids     their ids
     *
     * @throws \Exception always
     * @return void
     */
    private static function _refuseNoAdmin($subject, array $ids)
    {
        self::_refuseDisabledUnreadable();
        self::_auditRefusal(
            'guard.lastadmin',
            'no account would be able to administer FOG',
            $subject,
            $ids
        );
        throw new \Exception(
            _('This would leave no account able to administer FOG.')
        );
    }
    /**
     * Refuses a change that would leave no administrator, or none who can
     * sign in to the web interface (#3719).
     *
     * The plain question is first, so its message is the one shown when
     * nobody is left at all. The second PRESERVES: see
     * assertInteractiveAdminRemains().
     *
     * The pages ask this before a save, to refuse early. The change itself
     * asks again under ADMIN_GUARD_LOCK.
     *
     * @param array  $changes the proposed changes (see adminExistsGiven())
     * @param string $subject the class being changed, for the audit row
     * @param array  $ids     the rows being changed, for the audit row
     *
     * @throws \Exception when no such administrator would remain
     * @return void
     */
    public static function assertAdminRemains(
        array $changes,
        $subject = '',
        $ids = []
    ) {
        if (!self::adminExistsGiven($changes)) {
            self::_refuseNoAdmin($subject, $ids);
        }
        self::assertInteractiveAdminRemains($changes, $subject, $ids);
    }
    /**
     * Writes one row of an ADMIN_GUARD_LINKS class. An edit of a stored row
     * is judged like its delete, on the state it leaves (#3719).
     *
     * An edit can take the last administrator away as a delete can: it moves
     * the row to another owner, or changes the value the owner holds. So it
     * runs under ADMIN_GUARD_LOCK too. A new row, and a save that changes
     * neither end, take nothing away: no question and no lock.
     *
     * @param string   $classname the class of the row, lowercase
     * @param mixed    $id        the id of the row
     * @param mixed    $owner     the owner the row will have
     * @param mixed    $value     the value the row will give the owner
     * @param callable $write     does the write; its return value is returned
     *
     * @throws \Exception when no such administrator would remain, 409 when
     *                    the lock is not obtained
     * @return mixed
     */
    public static function writeAdminLink(
        $classname,
        $id,
        $owner,
        $value,
        callable $write
    ) {
        $id = (int)$id;
        $owner = (int)$owner;
        $value = trim((string)$value);
        // A plain read: a row locked here, before the named lock, could make
        // the edit that holds that lock wait for this one.
        if ($id < 1
            || !self::_linkChanges($classname, $id, $owner, $value, false)
        ) {
            return $write();
        }
        self::lockAdminGuard();
        try {
            if (self::_linkChanges($classname, $id, $owner, $value)) {
                // The edit takes the old link away.
                self::_assertCanTakeAway($classname, [$id]);
                self::assertAdminRemains(
                    self::_remaining($classname, [$id], [$owner => $value]),
                    $classname,
                    [$id]
                );
            }
            return $write();
        } finally {
            self::unlockAdminGuard();
        }
    }
    /**
     * Does the stored row have another owner or another value than these?
     *
     * @param string $classname the class of the row
     * @param int    $id        the id of the row
     * @param int    $owner     the owner the row will have
     * @param string $value     the value the row will have
     * @param bool   $latest    as for _guardRead()
     *
     * @throws \Exception when the read fails
     * @return bool false when no such row is stored
     */
    private static function _linkChanges($classname, $id, $owner, $value, $latest = true)
    {
        list(, $table, $idCol, $ownerCol, $valueCol) = self::ADMIN_GUARD_LINKS[$classname];
        $rows = self::_guardRead(
            $table,
            sprintf('SELECT `%s`, `%s` FROM `%s`', $ownerCol, $valueCol, $table),
            $idCol,
            [$id],
            $latest
        );
        return count($rows) > 0
            && ((int)$rows[0][$ownerCol] !== $owner
            || (string)$rows[0][$valueCol] !== $value);
    }
    /**
     * Refuses, when the last adminExistsGiven() could not read
     * users.uDisabled.
     *
     * @throws \Exception when the flags could not be read
     * @return void
     */
    private static function _refuseDisabledUnreadable()
    {
        if (!self::$_disabledUnreadable) {
            return;
        }
        self::_auditRefusal(
            'guard.lastadmin',
            'the account disabled flags could not be read'
        );
        throw new \Exception(
            _(
                'The account disabled flags could not be read, so this '
                . 'change is refused.'
            )
        );
    }
    /**
     * The state an association/permission table would be left in.
     *
     * adminExistsGiven() takes proposed FULL lists, not deltas, so for the
     * rows being deleted we look up every owner they touch and return what
     * that owner would still hold afterward. Owners not named here are
     * left alone by the simulation, which is why only the affected ones
     * need computing. An edited row is a deleted one plus $added.
     *
     * Reads the table directly, not through Route::getIds(), for two
     * reasons (#3346). getIds() turns a rejected query into [], and an
     * empty owner list let the delete through: open, not closed. And it
     * carries the caller's object scope; this guard asks about the whole
     * install, as adminExistsGiven() does.
     *
     * @param string $class the association class
     * @param array  $ids   the row ids being deleted
     * @param array  $added ownerID => the value the edited row will give it
     *
     * @throws \Exception when a read fails
     * @return array the changes for adminExistsGiven():
     *               [key => [ownerID => [remaining values]]]
     */
    private static function _remaining($class, $ids, array $added = [])
    {
        list($key, $table, $idCol, $ownerCol, $valueCol) = self::ADMIN_GUARD_LINKS[$class];
        $owners = array_values(
            array_unique(
                array_map(
                    'intval',
                    array_merge(
                        array_column(
                            self::_guardRead(
                                $table,
                                sprintf('SELECT `%s` FROM `%s`', $ownerCol, $table),
                                $idCol,
                                $ids
                            ),
                            $ownerCol
                        ),
                        array_keys($added)
                    )
                )
            )
        );
        $remaining = [];
        if (!$owners) {
            return [$key => $remaining];
        }
        foreach ($owners as $owner) {
            $remaining[$owner] = [];
        }
        $rows = self::_guardRead(
            $table,
            sprintf(
                'SELECT `%s`, `%s`, `%s` FROM `%s`',
                $idCol,
                $ownerCol,
                $valueCol,
                $table
            ),
            $ownerCol,
            $owners
        );
        foreach ($rows as $row) {
            if (in_array((int)$row[$idCol], $ids, true)) {
                continue;
            }
            $remaining[(int)$row[$ownerCol]][] = $row[$valueCol];
        }
        foreach ($added as $owner => $value) {
            $remaining[(int)$owner][] = $value;
        }
        return [$key => $remaining];
    }
    /**
     * Runs one read of the last-administrator guard, or refuses (#3346).
     *
     * @param string $table  the table read, for the refusal
     * @param string $select the SELECT ... FROM part
     * @param string $column the column the WHERE ... IN names
     * @param int[]  $values the values it matches
     * @param bool   $latest read the latest committed rows inside a
     *                       transaction (see guardSql())
     *
     * @throws \Exception when the query fails
     * @return array the rows
     */
    private static function _guardRead($table, $select, $column, array $values, $latest = true)
    {
        $params = [];
        foreach (array_values($values) as $i => $value) {
            $params[':v' . $i] = (int)$value;
        }
        $sql = sprintf(
            '%s WHERE `%s` IN (%s)',
            $select,
            $column,
            implode(',', array_keys($params))
        );
        $db = self::$DB->query(
            $latest ? self::guardSql($sql) : $sql,
            [],
            $params
        );
        // A refused statement sets ->error, and fetch_all on it can still
        // hand back an empty array: check the query, not only the rows.
        if ($db->error) {
            self::refuseGuardUnreadable($table);
        }
        $rows = $db->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows)) {
            self::refuseGuardUnreadable($table);
        }
        return $rows;
    }
    /**
     * One last-administrator guard read, as a locking read inside an open
     * transaction (#3351).
     *
     * In a transaction, a plain SELECT reads the snapshot that the
     * transaction's first read fixed (REPEATABLE READ). A change another
     * request committed while this one waited on ADMIN_GUARD_LOCK is not in
     * that snapshot, so the guard could count an administrator who is gone.
     * LOCK IN SHARE MODE reads the latest committed rows. Outside a
     * transaction a plain read already does, so it stays plain. Public so the
     * delete's own guard read (RouteEntityDelete::_adminRowIds) locks too.
     *
     * @param string $sql the SELECT
     *
     * @return string
     */
    public static function guardSql($sql)
    {
        if (self::$DB instanceof PDODB && self::$DB->hasActiveTransaction()) {
            return $sql . ' LOCK IN SHARE MODE';
        }
        return $sql;
    }
    /**
     * Refuses a change whose last-administrator check could not read a
     * table (#3346): closed, not open.
     *
     * @param string $table the table that could not be read
     *
     * @throws \Exception always
     * @return never
     */
    public static function refuseGuardUnreadable($table)
    {
        self::_auditRefusal(
            'guard.lastadmin',
            'the administrator check could not read ' . $table
        );
        throw new \Exception(
            sprintf(
                _(
                    'The administrator check could not read %s, so this '
                    . 'change is refused.'
                ),
                $table
            )
        );
    }
    /**
     * Refuses a permission grant that would be an escalation.
     *
     * A role permission row is a free-text string, so any caller able to
     * create one could invent '*' and promote itself -- the role management
     * page validated names against the registry, but the REST API reached
     * the same table without passing through it.
     *
     * Two rules: the name has to be one the registry actually knows, and
     * the caller has to hold it. The second is what stops a role.edit
     * holder adding 'user.*', or '*', to a role they already hold. A
     * permission the role covers already is not a new grant: unticking one
     * action of 'host.*' stores the other actions as rows of their own.
     *
     * With no signed-in user there is nobody to compare with. The name is
     * still checked, and '*' is still refused.
     *
     * @param string $permName the permission string being granted
     * @param array  $have     the permissions the role holds already
     *
     * @throws Exception when the grant is invalid or an escalation
     * @return void
     */
    public static function assertCanGrant($permName, array $have = [])
    {
        $permName = trim((string)$permName);
        if ('' === $permName) {
            throw new \Exception(_('A permission name is required.'));
        }
        if ('*' === $permName) {
            if (!self::can('*')) {
                self::_auditRefusal(
                    'guard.grant',
                    'only an administrator may grant full access',
                    'rolepermission'
                );
                throw new \Exception(
                    _('Only an administrator may grant full access.')
                );
            }
            return;
        }
        // Refused whatever the registry holds: no role may hold a name in
        // the adminonly or unmapped namespace.
        if (self::_isReservedName($permName)) {
            self::_auditRefusal(
                'guard.grant',
                'reserved permission: ' . $permName,
                'rolepermission'
            );
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    _('Unknown permission'),
                    $permName
                )
            );
        }
        $valid = ['*'];
        foreach ((array)self::registry() as $node => $actions) {
            $valid[] = $node;
            $valid[] = $node . '.*';
            foreach ((array)$actions as $action) {
                $valid[] = $node . '.' . $action;
            }
        }
        if (!in_array($permName, $valid, true)) {
            self::_auditRefusal(
                'guard.grant',
                'unknown permission: ' . $permName,
                'rolepermission'
            );
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    _('Unknown permission'),
                    $permName
                )
            );
        }
        if (self::mayGrant($permName, $have)) {
            return;
        }
        self::_auditRefusal(
            'guard.grant',
            'the caller does not hold: ' . $permName,
            'rolepermission'
        );
        self::_throwForbidden(
            sprintf(
                _('You cannot grant a permission you do not hold: %s'),
                $permName
            ),
            $permName
        );
    }
    /**
     * Is this permission the caller's to give, or the role's already?
     *
     * @param string $perm the permission string
     * @param array  $have the permissions the role holds already
     *
     * @return bool true when there is no signed-in user to compare with
     */
    public static function mayGrant($perm, array $have = [])
    {
        return !self::_hasActor()
            || self::_holds($have, $perm)
            || self::_holds(self::getPermissions(), $perm);
    }
    /**
     * Is there a signed-in user whose own permissions limit a grant?
     *
     * @return bool
     */
    private static function _hasActor()
    {
        return self::$FOGUser && self::$FOGUser->isValid();
    }
    /**
     * covers(), and a bare node name ('host') is held by 'host.*'. A grant
     * of a bare name is accepted by assertCanGrant() and gives no action.
     *
     * @param array  $held the permission strings held
     * @param string $perm the permission asked about
     *
     * @return bool
     */
    private static function _holds(array $held, $perm)
    {
        return self::covers($held, $perm)
            || (null === self::splitPermission($perm)
            && '*' !== $perm
            && self::covers($held, $perm . '.*'));
    }
    /**
     * Did the last permission read for this user fail?
     *
     * A check that asks whether a user holds MORE than another must refuse
     * then, because the empty list fits inside every other list.
     *
     * @param int $userID the user id
     *
     * @return bool
     */
    public static function permissionsUnreadable($userID)
    {
        return isset(self::$_unreadablePerms[(int)$userID]);
    }
    /**
     * Runs work that a sign-in does, not the signed-in user.
     *
     * A sign-in through a directory (LDAP, OIDC) stores the roles that the
     * directory grants. Another account can still hold the browser session at
     * that moment, and its permissions say nothing about that grant. The checks
     * of a role given or taken away, of the sign-in fields and of an account
     * delete are off for the call only.
     *
     * @param callable $work the work to run
     *
     * @return mixed what the work returns
     */
    public static function asSignIn(callable $work)
    {
        $before = self::$_signIn;
        self::$_signIn = true;
        try {
            return $work();
        } finally {
            self::$_signIn = $before;
        }
    }
    /**
     * Refuses to assign a role that grants more than the caller holds.
     *
     * assertCanGrant() guards the permissions of a role. Without this check,
     * a caller who can only edit users or user groups gave themselves the
     * administrator role. The caller's own list is the one the request runs
     * with, so an API token cannot assign more than its scopes.
     *
     * With no signed-in user (the installer, a daemon) there is nobody to
     * compare with, and the check does not apply. asSignIn() turns it off.
     *
     * A role can also grant sites, which are no permission, so they are
     * checked after the permissions (_assertCanGiveSites()).
     *
     * @param array $roleIDs  the roles that a user is about to gain, or lose
     * @param bool  $removing true when the user loses them (#3767)
     *
     * @throws \Exception code 403 when a role grants more than the caller
     *                    holds, 500 when the grants cannot be read
     * @return void
     */
    public static function assertCanAssignRoles(array $roleIDs, $removing = false)
    {
        $roleIDs = array_values(array_unique(self::positiveIntIds($roleIDs)));
        if (!count($roleIDs)
            || self::$_signIn
            || !self::_hasActor()
        ) {
            return;
        }
        $held = self::getPermissions();
        if (in_array('*', $held, true)) {
            return;
        }
        // Read directly, not through Route::getIds(): that read can be
        // narrowed by a scope, and a hidden row would pass the check.
        $grants = self::_grantRows(
            'SELECT `rpRoleID` AS `id`, `rpName` AS `value` FROM `rolePermissions` WHERE `rpRoleID` IN (%s)',
            $roleIDs
        );
        foreach ($grants as $grant) {
            $perm = trim((string)$grant['value']);
            // A reserved name grants nothing (ownerPermissions()).
            if ('' === $perm
                || self::_isReservedName($perm)
                || self::_holds($held, $perm)
            ) {
                continue;
            }
            self::_auditRefusal(
                'guard.assign',
                'the role grants a permission the caller does not hold: ' . $perm,
                'role',
                [(int)$grant['id']]
            );
            self::_throwForbidden(
                $removing
                    ? _('You cannot take away a role that grants a permission you do not hold.')
                    : _('You cannot assign a role that grants a permission you do not hold.'),
                $perm
            );
        }
        self::_assertCanGiveSites(
            'SELECT `srgRoleID` AS `id`, `srgSiteID` AS `value` FROM `siteRoleGrants` WHERE `srgRoleID` IN (%s)',
            $roleIDs,
            'role',
            $removing
                ? _('You cannot take away a role that grants a site you do not belong to.')
                : _('You cannot assign a role that grants a site you do not belong to.')
        );
    }
    /**
     * The same check for user groups: a new member gains the group's roles
     * and the sites granted to the group.
     *
     * @param array $groupIDs the user groups that a user is about to join, or leave
     * @param bool  $removing true when the user leaves them (#3767)
     *
     * @throws \Exception code 403 when a group, or a role of a group, grants
     *                    more than the caller holds
     * @return void
     */
    public static function assertCanJoinUserGroups(array $groupIDs, $removing = false)
    {
        $groupIDs = array_values(array_unique(self::positiveIntIds($groupIDs)));
        if (!count($groupIDs)) {
            return;
        }
        $rows = self::_grantRows(
            'SELECT `rugGroupID` AS `id`, `rugRoleID` AS `value` FROM `roleUserGroupAssoc` WHERE `rugGroupID` IN (%s)',
            $groupIDs
        );
        self::assertCanAssignRoles(array_column($rows, 'value'), $removing);
        self::_assertCanGiveSites(
            'SELECT `suggGroupID` AS `id`, `suggSiteID` AS `value` FROM `siteUserGroupGrants` WHERE `suggGroupID` IN (%s)',
            $groupIDs,
            'usergroup',
            $removing
                ? _('You cannot take a user out of a user group that grants a site you do not belong to.')
                : _('You cannot add a user to a user group that grants a site you do not belong to.')
        );
    }
    /**
     * Refuses to give a user a site that the caller is not in, or to take
     * away what gives one.
     *
     * Not limited: a sign-in, a run with no signed-in user, full access, a
     * member of the catch-all site, and a server that uses no site. A read
     * that fails refuses: sitesInUse() then answers true, isUnscoped() false,
     * userSiteIDs() an empty list, and _grantRows() throws.
     *
     * @param string $sql     as for _grantRows()
     * @param array  $ids     the roles or user groups, positive integers
     * @param string $subject what the ids are, for the audit row
     * @param string $message the refusal the user reads
     *
     * @throws \Exception code 403 when one grants a site the caller is not in
     * @return void
     */
    private static function _assertCanGiveSites($sql, array $ids, $subject, $message)
    {
        if (self::$_signIn
            || !self::_hasActor()
            || self::isUnrestricted()
            || !SiteScope::sitesInUse()
        ) {
            return;
        }
        $userID = (int)self::$FOGUser->get('id');
        if (SiteScope::isUnscoped($userID)) {
            return;
        }
        $own = SiteScope::userSiteIDs($userID);
        foreach (self::_grantRows($sql, $ids) as $grant) {
            if (in_array((int)$grant['value'], $own, true)) {
                continue;
            }
            self::_auditRefusal(
                'guard.assign',
                'the ' . $subject . ' grants a site the caller is not in: ' . (int)$grant['value'],
                $subject,
                [(int)$grant['id']]
            );
            throw new \Exception($message, HTTPResponseCodes::HTTP_FORBIDDEN);
        }
    }
    /**
     * Refuses to change how an account signs in, unless the caller holds
     * everything the account holds.
     *
     * Whoever sets a password can sign in with it, so the change hands over
     * the account. The rule is the one for issuing a token to another user
     * (Identity::subsetRefusal()): permissions and sites both count. An
     * account may change its own fields, but a token with a scope list
     * changes them only when the list covers the whole account.
     *
     * No check at a sign-in, or with no signed-in user, as in
     * assertCanAssignRoles().
     *
     * Turning an account on or off is such a change too: its password and
     * its tokens work again, or stop.
     *
     * @param int  $userID          the account, 0 for a new one
     * @param bool $needsFullAccess the change decides which directory person
     *                              gets the account
     *
     * @throws \Exception code 403 when the caller may not make the change
     *
     * @return void
     */
    public static function assertCanChangeSignIn($userID, $needsFullAccess = false)
    {
        if (self::$_signIn || !self::_hasActor()) {
            return;
        }
        $userID = (int)$userID;
        $missing = '*';
        if ($needsFullAccess) {
            $why = self::can('*') ? '' : 'only an administrator may change the sign-in source';
            $text = _('Only a user with full access can change the sign-in source of an account, or rename an account that has one.');
        } else {
            list($why, $missing) = self::_uncovered($userID);
            $text = $userID === (int)self::$FOGUser->get('id')
                ? _('This token cannot change how its account signs in, because the account holds more than the token.')
                : _('You cannot change how an account signs in when it has access that you do not have.');
        }
        if ('' === $why) {
            return;
        }
        self::_auditRefusal('guard.signin', $why, 'user', [$userID]);
        self::_throwForbidden($text, $missing);
    }
    /**
     * Whether the caller holds all the access that the account has.
     *
     * The rule of assertCanChangeSignIn(), as an answer and not a refusal: for
     * a save that is allowed, but may not record a decision of the caller.
     *
     * @param int $userID the account
     *
     * @return bool
     */
    public static function coversAccount($userID): bool
    {
        return self::$_signIn || !self::_hasActor() || '' === self::_uncovered((int)$userID)[0];
    }
    /**
     * What the account holds that the caller does not.
     *
     * For another account that is Identity::subsetRefusal(): permissions and
     * sites. For the caller's own account it is what a token with a scope
     * list leaves out. A read that fails is an answer too, never "nothing".
     *
     * @param int $userID the account
     *
     * @return array the reason for the audit row, '' when the caller covers
     *               the account, and the permission a token would need
     */
    private static function _uncovered($userID)
    {
        $callerID = (int)self::$FOGUser->get('id');
        if ($userID !== $callerID) {
            return [Identity::subsetRefusal($callerID, $userID), '*'];
        }
        $held = self::getPermissions();
        $lost = array_filter(
            self::ownerPermissions($userID),
            static function ($perm) use ($held) {
                return !self::_holds($held, $perm);
            }
        );
        $missing = (string)reset($lost);
        if (self::permissionsUnreadable($userID)) {
            return ['the permissions of the account could not be read', $missing];
        }
        return [count($lost) ? 'the token does not cover the account: ' . $missing : '', $missing];
    }
    /**
     * Refuses to take away more access than the caller holds (#3767).
     *
     * An account: the caller holds everything it holds. A link that gives a
     * user or a user group a role, or a user a group: the caller holds what
     * it gives, as for making the link. Without the second rule a caller
     * takes the role off an account first, and then covers the account.
     *
     * A role, a user group and a permission row are not judged: role.* and
     * usergroup.* are given to the people who decide what those hold.
     *
     * No check at a sign-in, or with no signed-in user, as in
     * assertCanAssignRoles().
     *
     * @param string $classname the class of the rows, lowercase
     * @param array  $ids       the rows that go away, positive integers
     *
     * @throws \Exception code 403 when the caller may not, 500 when a link
     *                    cannot be read
     * @return void
     */
    private static function _assertCanTakeAway($classname, array $ids)
    {
        if (self::$_signIn || !self::_hasActor()) {
            return;
        }
        if ('user' === $classname) {
            foreach ($ids as $userID) {
                list($why, $missing) = self::_uncovered($userID);
                if ('' === $why) {
                    continue;
                }
                self::_auditRefusal('guard.account', $why, 'user', [$userID]);
                self::_throwForbidden(
                    _('You cannot delete an account that has access that you do not have.'),
                    $missing
                );
            }
            return;
        }
        if ('rolepermission' === $classname || !isset(self::ADMIN_GUARD_LINKS[$classname])) {
            return;
        }
        list(, $table, $idCol, , $valueCol) = self::ADMIN_GUARD_LINKS[$classname];
        // The latest row, not a snapshot from before the lock (#3351).
        $given = array_column(
            self::_guardRead($table, "SELECT `$valueCol` FROM `$table`", $idCol, $ids),
            $valueCol
        );
        if ('usergroupmember' === $classname) {
            self::assertCanJoinUserGroups($given, true);
            return;
        }
        self::assertCanAssignRoles($given, true);
    }
    /**
     * Rows for the checks of a link given or taken away. A read that fails
     * throws, because an empty answer would let the change through. In a
     * transaction it reads the latest rows, as the guard does (#3351).
     *
     * @param string $sql the statement, with %s where the id list goes
     * @param array  $ids positive integers
     *
     * @throws \Exception when the read fails
     * @return array rows of id and value
     */
    private static function _grantRows($sql, array $ids)
    {
        $res = self::$DB->query(self::guardSql(sprintf($sql, implode(',', array_map('intval', $ids)))));
        $rows = false === $res->error
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : null;
        if (!is_array($rows)) {
            throw new \Exception(
                _('What the role or the user group grants could not be read.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        return $rows;
    }
    /**
     * Reset the per-request caches (used after role/permission writes so
     * subsequent checks in the same request see the new state).
     *
     * @return void
     */
    public static function resetCache()
    {
        self::$_permCache = [];
        self::$_unreadablePerms = [];
        // The allowed-networks union is per-request state of the same kind.
        User::resetNetworkCache();
        self::$_registry = null;
        self::$_registryLacksTypes = false;
        self::$_taskTypes = null;
        self::$_taskTypesFailed = null;
    }
    /**
     * The task types on this server, ttID => current ttName.
     *
     * An unreadable table answers [], which denies every task type to every
     * role, '*' included -- closed, not open. A caller that decides from the
     * list what to store uses readTaskTypes() (#4504).
     *
     * @return array int ttID => string ttName, ordered by ttID
     */
    public static function taskTypeNames()
    {
        return self::readTaskTypes() ?? [];
    }
    /**
     * The task types, or null when they cannot be read.
     *
     * One call gives the list and says whether it is one. Do not ask twice: a
     * second read can work where the first one failed.
     *
     * Read directly rather than through Route: registry() calls this, and
     * Route reaches code that asks permission questions. A read that worked
     * is kept for the request. A read that failed is not tried again for
     * $_taskTypesRetry seconds: every permission check comes here, and each
     * would otherwise wait for the same slow or locked table.
     *
     * @return array|null int ttID => string ttName
     */
    public static function readTaskTypes()
    {
        if (null !== self::$_taskTypes) {
            return self::$_taskTypes;
        }
        if (null !== self::$_taskTypesFailed
            && hrtime(true) - self::$_taskTypesFailed < self::$_taskTypesRetry * 1e9
        ) {
            return null;
        }
        self::$_taskTypesFailed = null;
        try {
            $query = self::$DB
                ->query(
                    'SELECT `ttID`, `ttName` FROM `taskTypes` ORDER BY `ttID`'
                )
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
            $rows = $query->get();
        } catch (\Throwable $e) {
            // Null is "not read". query() has logged a database fault.
            self::$_taskTypesFailed = hrtime(true);
            return null;
        }
        // query() and fetch() record an error and do not throw.
        if (false !== $query->error || !is_array($rows)) {
            self::$_taskTypesFailed = hrtime(true);
            return null;
        }
        $names = [];
        foreach ($rows as $row) {
            $names[(int)$row['ttID']] = (string)$row['ttName'];
        }
        return self::$_taskTypes = $names;
    }
    /**
     * May the user start a task of this type?
     *
     * Only the type. The caller still needs the object's own task
     * permission (host.task, group.task, image.task) and its site scope.
     *
     * @param int      $typeID the ttID
     * @param int|null $userID the user id (defaults to current user)
     *
     * @return bool
     */
    public static function canTaskType($typeID, $userID = null)
    {
        return self::can('tasktype.' . (int)$typeID, $userID);
    }
    /**
     * May the user start every task type, also one that is added later?
     *
     * Not can('tasktype.*'): the registry lists the type IDs only, so can()
     * refuses that string to everyone.
     *
     * @param int|null $userID the user id (defaults to current user)
     *
     * @return bool
     */
    public static function canEveryTaskType($userID = null)
    {
        return self::covers(self::getPermissions($userID), 'tasktype.*');
    }
    /**
     * Refuse a task type the user may not start.
     *
     * Throws with code 403, which RouteProblem::caught() sends as is and
     * the page handlers report as the error. The refusal is audited; an
     * allowed type is not, because the object's own task permission has
     * already recorded the request.
     *
     * @param int      $typeID  the ttID
     * @param string   $subject the node or class tasked, for the audit row
     * @param int      $id      the object id, for the audit row
     * @param int|null $userID  the user id (defaults to current user)
     *
     * @throws \Exception when the type is not permitted
     *
     * @return void
     */
    public static function assertTaskType(
        $typeID,
        $subject = '',
        $id = 0,
        $userID = null
    ) {
        $typeID = (int)$typeID;
        if (self::canTaskType($typeID, $userID)) {
            return;
        }
        self::_auditGate(
            'tasktype.' . $typeID,
            Audit::DENIED,
            'task',
            $subject,
            (int)$id
        );
        $names = self::taskTypeNames();
        $text = sprintf(
            _('You do not have permission to start %s tasks.'),
            $names[$typeID] ?? sprintf(_('task type %d'), $typeID)
        );
        // Row 75: the scope only for the token's own owner (see
        // scopeMissFor()).
        self::_throwForbidden($text, 'tasktype.' . $typeID, $userID);
    }
    /**
     * Remove every rolePermissions row belonging to a node namespace.
     *
     * Called when a plugin is uninstalled so its permission strings do
     * not linger in roles (and reappear as orphaned entries in the role
     * permission matrix) after the node is gone from the registry.
     * Matches the bare node, its wildcard and every scoped action:
     * 'site', 'site.*', 'site.view', ... but never a sibling like
     * 'siteother' (the dot boundary is required).
     *
     * A node core owns is never purged, whatever plugin name was passed.
     * The two callers derive the prefix from `plugins.pName`, so a plugin
     * sharing its name with a core node -- which is precisely what happens
     * while a capability is being moved out of a plugin and into core --
     * would otherwise delete live grants belonging to core on uninstall.
     * The grants outlive the plugin on purpose in that case; the node has
     * not left the registry, it changed owner.
     *
     * @param string $nodePrefix the registry node (e.g. 'site')
     *
     * @return void
     */
    public static function purgePermissions($nodePrefix)
    {
        $nodePrefix = strtolower(trim((string)$nodePrefix));
        if ('' === $nodePrefix) {
            return;
        }
        if (self::isCoreOwnedNode($nodePrefix)) {
            return;
        }
        $names = array_values(
            array_unique(
                array_filter(
                    (array)Route::getIds('rolepermission', [], 'name')
                )
            )
        );
        $match = [];
        foreach ($names as $name) {
            if ($name === $nodePrefix
                || 0 === strpos($name, $nodePrefix . '.')
            ) {
                $match[] = $name;
            }
        }
        if (count($match)) {
            Route::deletemass('rolepermission', ['name' => $match]);
        }
        self::resetCache();
    }
}
