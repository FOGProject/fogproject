<?php
/**
 * Foreign-key constraints this release declares, and the ones it declines to.
 *
 * NORMATIVE. `SchemaReconciler::planConstraints()` reads this file at runtime
 * and adds any enabled constraint the live database is missing, which is why
 * it lives beside commons/schema-expected.php rather than in bin/ -- the repo
 * root is never deployed. bin/fk-orphan-scan.php and bin/fk-lab-fixture.php
 * read it too, so the survey and the migration cannot drift apart.
 *
 * Every entry names one child column that holds an id belonging to another
 * table. `class` is the decision axis:
 *
 *   junction   an association row that exists only to link two things. Its
 *              own existence is meaningless once either end is gone.
 *   satellite  a 1:1 or 1:N row wholly owned by its parent -- inventory for a
 *              host, an auth session for a user.
 *   config     a reference to a configuration object that has a life of its
 *              own. The child is the dependant; the parent must not vanish
 *              underneath it.
 *   work       a task or job. Deleting the parent while one is live is an
 *              operational question, not a data-integrity one.
 *   audit      a record of something that happened. MUST NOT constrain the
 *              thing it recorded -- see ADR 0021 and schema.php step 341.
 *
 * `action` is the ON DELETE action for THIS relationship, not for its class.
 * The two are not the same and cannot be collapsed: tasks.taskHostID is
 * CASCADE while tasks.taskStateID is RESTRICT, and hosts.hostImage is SET
 * NULL while scheduledTasks.stImageID is RESTRICT. `none` means no
 * constraint is declared at all, which is a decision rather than an omission.
 *
 * The rule behind the actions: where Route::deletemass() already implements a
 * behavior, the constraint pins it and nothing observable changes. CASCADE
 * where it deletes; SET NULL where it zeroes, as the image cascade does for
 * hosts.hostImage. RESTRICT only where PHP does nothing today and the
 * reference silently dangles.
 *
 * `enabled` is the phasing. A constraint lands when its step lands, so the
 * reconciler ignores anything still false. Flipping a group to true IS the
 * commit that adds it, which is what makes each step reviewable on its own.
 *
 * `sentinel` names a value the column already uses to mean "no reference".
 * A foreign key accepts NULL for that and nothing else, so an entry with a
 * sentinel cannot be enabled until the column is nullable and the value
 * converted.
 *
 * `poly` marks a column whose target table is chosen by a sibling column. No
 * constraint is possible at all; recorded so the survey states why rather
 * than leaving it looking overlooked.
 *
 * Constraints are named fk_<childTable>_<childColumn> -- not
 * fk_<child>_<parent>, because tasks.taskNFSMemberID and
 * tasks.taskLastMemberID both reference nfsGroupMembers and would collide.
 *
 * Full survey, per-relationship reasoning and sequencing:
 * docs/development/foreign-keys.md and ADR 0031.
 *
 * PHP version 7.4+
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

return [
    // ---- junction: association rows -------------------------------------
    ['child' => 'groupMembers', 'column' => 'gmHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'groupMembers', 'column' => 'gmGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'hostMAC', 'column' => 'hmHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'snapinAssoc', 'column' => 'saHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'snapinAssoc', 'column' => 'saSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'snapinGroupAssoc', 'column' => 'sgaSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 3],
    ['child' => 'snapinGroupAssoc', 'column' => 'sgaStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 3],
    ['child' => 'imageGroupAssoc', 'column' => 'igaImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 3],
    ['child' => 'imageGroupAssoc', 'column' => 'igaStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 3],
    ['child' => 'printerAssoc', 'column' => 'paHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'printerAssoc', 'column' => 'paPrinterID', 'parent' => 'printers', 'pcolumn' => 'pID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'moduleStatusByHost', 'column' => 'msHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'moduleStatusByHost', 'column' => 'msModuleID', 'parent' => 'modules', 'pcolumn' => 'id', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'multicastSessionsAssoc', 'column' => 'msID', 'parent' => 'multicastSessions', 'pcolumn' => 'msID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'multicastSessionsAssoc', 'column' => 'tID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'siteHostMembers', 'column' => 'shmSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteHostMembers', 'column' => 'shmHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteGroupMembers', 'column' => 'sgmSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteGroupMembers', 'column' => 'sgmGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserMembers', 'column' => 'sumSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserMembers', 'column' => 'sumUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserGroupMembers', 'column' => 'sugmSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserGroupMembers', 'column' => 'sugmUserGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteRoleGrants', 'column' => 'srgSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteRoleGrants', 'column' => 'srgRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserGroupGrants', 'column' => 'suggSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'siteUserGroupGrants', 'column' => 'suggGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'roleUserAssoc', 'column' => 'ruaRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'roleUserAssoc', 'column' => 'ruaUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'roleUserGroupAssoc', 'column' => 'rugRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'roleUserGroupAssoc', 'column' => 'rugGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'rolePermissions', 'column' => 'rpRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'userGroupMembers', 'column' => 'ugmGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'userGroupMembers', 'column' => 'ugmUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],

    // ---- satellite: rows wholly owned by one parent ----------------------
    ['child' => 'inventory', 'column' => 'iHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'hostAutoLogOut', 'column' => 'haloHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'powerManagement', 'column' => 'pmHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 1],
    ['child' => 'apiTokens', 'column' => 'atUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    ['child' => 'userAuths', 'column' => 'uaUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 2],
    // Group 7, added with the table itself (schema 391/392). A NUMBER, not a
    // name: names are reserved for the plugin groups, whose steps live in the
    // plugin's own schema(), and tests/foreign-key-map enforces that split.
    // Unlike groups 1-6 there is nothing to migrate here -- a table created
    // empty one step earlier cannot hold an orphan -- so no sweep precedes it.
    // A preference means nothing without the user it belongs to: CASCADE, the
    // same call as apiTokens and userAuths above.
    ['child' => 'userPrefs', 'column' => 'upUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 7],

    // ---- config: references to configuration with its own life ----------
    //
    // nfsGroupMembers.ngmGroupID was classed satellite and shipped CASCADE
    // in schema step 384. Both were wrong.
    //
    // The invariant, from Tom: a storage node ALWAYS belongs to a group; a
    // group need not have any nodes. So the column stays NOT NULL and this
    // is not SET NULL either -- there is no legitimate "no group" state to
    // spell.
    //
    // RESTRICT rather than CASCADE because a node is not a satellite. It
    // carries its own hostname, credentials, root/FTP/snapin paths,
    // interface, bandwidth limit, max clients and enable flag, none of it
    // recoverable from the group. CASCADE would silently destroy all of
    // that when a group was deleted; RESTRICT refuses the delete until the
    // nodes have been moved, which keeps the invariant and destroys
    // nothing.
    //
    // A row still holding the `0` that StorageGroup::removeNode() writes is
    // a BROKEN row under this invariant, not a detached node, so the
    // sentinel conversion deliberately leaves it alone -- see schema step
    // 386. The constraint is then refused and named in the log until an
    // administrator assigns the node to a group. Only they know which one.
    ['child' => 'nfsGroupMembers', 'column' => 'ngmGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 5],
    ['child' => 'hosts', 'column' => 'hostImage', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'config', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 5],
    ['child' => 'hosts', 'column' => 'hostArchID', 'parent' => 'architectures', 'pcolumn' => 'archID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5],
    ['child' => 'images', 'column' => 'imageOSID', 'parent' => 'os', 'pcolumn' => 'osID', 'class' => 'config', 'action' => 'RESTRICT', 'sentinel' => 0, 'enabled' => true, 'group' => 5],
    ['child' => 'images', 'column' => 'imageTypeID', 'parent' => 'imageTypes', 'pcolumn' => 'imageTypeID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 5],
    ['child' => 'images', 'column' => 'imagePartitionTypeID', 'parent' => 'imagePartitionTypes', 'pcolumn' => 'imagePartitionTypeID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 5],
    ['child' => 'images', 'column' => 'imageArchID', 'parent' => 'architectures', 'pcolumn' => 'archID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5],
    ['child' => 'scheduledTasks', 'column' => 'stTaskTypeID', 'parent' => 'taskTypes', 'pcolumn' => 'ttID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 5],
    // SET NULL, not RESTRICT. FOG's house behavior for a deleted image is
    // to degrade what depends on it, not to block the delete: hosts are
    // unassigned and live tasks are canceled (Route::deletemass, case
    // 'image'). Nothing touches scheduledTasks today, so a schedule quietly
    // outlives its image and fails every time it fires. RESTRICT would
    // refuse the image delete on the strength of a schedule someone forgot
    // about; SET NULL leaves the schedule visible and editable, which is
    // where the administrator can actually fix it.
    ['child' => 'scheduledTasks', 'column' => 'stImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'config', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 5],
    // CASCADE, not RESTRICT. A multicast session is work performed BY a
    // storage group -- it carries no configuration of its own worth keeping
    // and cannot be re-pointed at another group. Under RESTRICT a single
    // completed session would pin its storage group forever, so a group
    // that had ever run a multicast could never be deleted. The imaging
    // record lives in taskLog, which takes no constraint at all (ADR 0021),
    // so nothing here is the history.
    ['child' => 'multicastSessions', 'column' => 'msNFSGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'config', 'action' => 'CASCADE', 'enabled' => true, 'group' => 5],
    // SET NULL, not RESTRICT. This records WHICH node ran the session, not
    // what the session belongs to -- that is msNFSGroupID above. A node
    // being removed should not pin it, and should not take the session with
    // it either. Nullable as of schema step 386.
    ['child' => 'multicastSessions', 'column' => 'msSenderNode', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'config', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 5],
    // SET NULL, both. msNodeID is the site node that sends the session, and
    // msParentID is the session it was split from (#2892). A removed node or
    // parent must not take the session with it: NULL sends it from the group
    // master again (node) or leaves an ordinary session (parent). Added by
    // the named step gh2892-multicast-site-node.
    ['child' => 'multicastSessions', 'column' => 'msNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5],
    ['child' => 'multicastSessions', 'column' => 'msParentID', 'parent' => 'multicastSessions', 'pcolumn' => 'msID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5],
    ['child' => 'fileDeleteQueue', 'column' => 'fdqStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 5],

    // ---- work: tasks and jobs -------------------------------------------
    ['child' => 'tasks', 'column' => 'taskHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'tasks', 'column' => 'taskImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'work', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 6],
    ['child' => 'tasks', 'column' => 'taskStateID', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 6],
    ['child' => 'tasks', 'column' => 'taskTypeID', 'parent' => 'taskTypes', 'pcolumn' => 'ttID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 6],
    // SET NULL, not RESTRICT, for all three of the storage references
    // below. They record WHICH storage served a task, not what the task
    // belongs to -- that is taskHostID. Under RESTRICT a single finished
    // task would pin its storage group or node until retention pruned the
    // task, which can be months, so emptying a storage group would not be
    // enough to let you delete it. All three are nullable as of schema step
    // 386, and a task that has lost its storage reference is still a
    // complete record of what was imaged onto which host.
    ['child' => 'tasks', 'column' => 'taskNFSGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'work', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 6],
    ['child' => 'tasks', 'column' => 'taskNFSMemberID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 6],
    ['child' => 'tasks', 'column' => 'taskLastMemberID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'SET NULL', 'sentinel' => 0, 'enabled' => true, 'group' => 6],
    ['child' => 'snapinJobs', 'column' => 'sjHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'snapinJobs', 'column' => 'sjStateID', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 6],
    ['child' => 'snapinTasks', 'column' => 'stJobID', 'parent' => 'snapinJobs', 'pcolumn' => 'sjID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'snapinTasks', 'column' => 'stSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 6],
    ['child' => 'snapinTasks', 'column' => 'stState', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 6],
    // Two more references to taskStates that do not end in ID. They were
    // missing from this file until the coverage gate in
    // tests/foreign-key-map.test.php was widened past /ID$/ -- it could not
    // see them, so nothing said they were absent. Both are RESTRICT for the
    // same reason snapinTasks.stState is: a state row someone deleted while
    // work referenced it would leave that work unreadable.
    ['child' => 'multicastSessions', 'column' => 'msState', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'work', 'action' => 'RESTRICT', 'sentinel' => 0, 'enabled' => true, 'group' => 6],
    ['child' => 'fileDeleteQueue', 'column' => 'fdqState', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 6],

    // ---- audit: records of what happened. NO constraint proposed --------
    ['child' => 'taskLog', 'column' => 'taskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'biosProfileObservations', 'column' => 'bpoTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'biosProfileTasks', 'column' => 'bptModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'taskStateID', 'parent' => 'taskStates', 'pcolumn' => 'tsID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'logHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'hosts', 'column' => 'hostMaintenanceSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'logTaskTypeID', 'parent' => 'taskTypes', 'pcolumn' => 'ttID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'logImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'logStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'taskLog', 'column' => 'logStorageNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'auditChange', 'column' => 'acAuditID', 'parent' => 'auditLog', 'pcolumn' => 'alID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'userTracking', 'column' => 'utHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'nfsFailures', 'column' => 'nfNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'nfsFailures', 'column' => 'nfTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'nfsFailures', 'column' => 'nfHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'nfsFailures', 'column' => 'nfGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'audit', 'action' => 'none'],
    // A stored answer to an Idempotency-Key request. It is kept 24 hours and
    // pruned by age, so it must not hold a deleted user's id hostage.
    ['child' => 'apiIdempotencyKeys', 'column' => 'ikUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'remoteSnapins', 'column' => 'rspUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'remoteSnapins', 'column' => 'rspGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'audit', 'action' => 'none'],
    // Who turned on "Pull all images" (#3089). 0 is nobody. The pass refuses a
    // user that is gone, and the server card says so, so the ID must stay.
    ['child' => 'remoteServers', 'column' => 'rsPullAllUser', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'audit', 'action' => 'none'],

    // ---- polymorphic: target table chosen by a sibling column -----------
    ['child' => 'scheduledTasks', 'column' => 'stGroupHostID', 'parent' => '(hosts|groups)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'auditLog', 'column' => 'alSubjectID', 'parent' => '(alSubjectType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'history', 'column' => 'hSubjectID', 'parent' => '(hSubjectType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'auditChange', 'column' => 'acSubjectID', 'parent' => '(acSubjectType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // bpTargetID names a multicast session today and another table for
    // another scope (bpScope), so no single constraint is expressible.
    ['child' => 'bootPins', 'column' => 'bpTargetID', 'parent' => '(bpScope)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // doObjectID is the id of the deleted object, and doType names its table
    // (schema 520, #2445). The object is gone by design, so no constraint.
    ['child' => 'deletedObjects', 'column' => 'doObjectID', 'parent' => '(doType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // Both IDs depend on the resource type. The source ID belongs to another
    // database, and a missing local row must leave its binding available for review.
    ['child' => 'remoteApplyObjects', 'column' => 'raoSourceID', 'parent' => '(raoServerID,raoType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'remoteApplyObjects', 'column' => 'raoLocalID', 'parent' => '(raoType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'remoteSnapins', 'column' => 'rspSourceID', 'parent' => '(rspServerID)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'remotePrinters', 'column' => 'rprSourceID', 'parent' => '(rprPeerID,rprSourceServer)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'remoteImageOffers', 'column' => 'rioRemoteImageID', 'parent' => '(rioRemoteServerID)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],

    // ---- plugin tables (fog-plugins repo) -------------------------------
    //
    // These live here rather than in the plugin repo because the map is one
    // document: a plugin's child table references core parents (hosts,
    // images, users, roles, userGroups, nfsGroups), and a reader asking
    // "what points at hosts?" has to get the whole answer from one file.
    //
    // The direction rule holds in the constraints themselves: every arrow
    // below runs plugin -> core or plugin -> plugin. Nothing in core
    // references a plugin table, so uninstalling a plugin is still just
    // dropping its tables.
    //
    // Their `group` is the plugin's own name, a string, where core's groups
    // are ints. planConstraints() compares with ===, so the two spaces
    // cannot collide, and each plugin's schema step applies exactly its own
    // relationships by passing its name. A server without the plugin has no
    // child table, and planConstraints() skips a relationship whose table is
    // missing -- which is what lets the unfiltered reconcile after every
    // core update carry these safely on an install that has none of them.
    // Directory Groups (GH-1879), the ou plugin's replacement. An OU belongs
    // to the domain it was read from and goes with it.
    ['child' => 'directoryOUs', 'column' => 'doDomainID', 'parent' => 'directoryDomains', 'pcolumn' => 'ddID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'directorygroups'],
    // Each directory group is backed by a core group, which holds its hosts
    // and its grants. The directory group goes with that core group.
    ['child' => 'directoryOUs', 'column' => 'doGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'directorygroups'],
    ['child' => 'directoryOUAssoc', 'column' => 'doaOUID', 'parent' => 'directoryOUs', 'pcolumn' => 'doID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'directorygroups'],
    ['child' => 'directoryOUAssoc', 'column' => 'doaHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'directorygroups'],
    ['child' => 'windowsKeysAssoc', 'column' => 'wkaImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'windowskey'],
    ['child' => 'windowsKeysAssoc', 'column' => 'wkaKeyID', 'parent' => 'windowsKeys', 'pcolumn' => 'wkID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'windowskey'],
    ['child' => 'LDAPGroups', 'column' => 'lgServerID', 'parent' => 'LDAPServers', 'pcolumn' => 'lsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapGroupRoleAssoc', 'column' => 'lgraGroupID', 'parent' => 'LDAPGroups', 'pcolumn' => 'lgID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapGroupRoleAssoc', 'column' => 'lgraRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapGroupUserGroupAssoc', 'column' => 'lgugGroupID', 'parent' => 'LDAPGroups', 'pcolumn' => 'lgID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapGroupUserGroupAssoc', 'column' => 'lgugUserGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapUserGrant', 'column' => 'lugUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapIdentity', 'column' => 'liServerID', 'parent' => 'LDAPServers', 'pcolumn' => 'lsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapIdentity', 'column' => 'liUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'ldapPastLink', 'column' => 'plUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'ldap'],
    ['child' => 'OIDCGroups', 'column' => 'ogProviderID', 'parent' => 'OIDCProviders', 'pcolumn' => 'opID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcIdentity', 'column' => 'oiProviderID', 'parent' => 'OIDCProviders', 'pcolumn' => 'opID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcIdentity', 'column' => 'oiUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcGroupRoleAssoc', 'column' => 'ograGroupID', 'parent' => 'OIDCGroups', 'pcolumn' => 'ogID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcGroupRoleAssoc', 'column' => 'ograRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcGroupUserGroupAssoc', 'column' => 'ogugGroupID', 'parent' => 'OIDCGroups', 'pcolumn' => 'ogID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcGroupUserGroupAssoc', 'column' => 'ogugUserGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'oidcUserGrant', 'column' => 'ougUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'oidc'],
    ['child' => 'subnetgroup', 'column' => 'sgGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'subnetgroup'],
    // Group 8: saved grid filters and who they are shared with
    // (schema 393/394/395).
    //
    // Three different actions on purpose. A PRIVATE filter is a satellite of
    // the user who owns it, so CASCADE. The CREATOR reference is provenance
    // on a row that may be GLOBAL -- owned by the install rather than by a
    // person -- so SET NULL: a shared filter must outlive the account that
    // wrote it. Every grant is a junction and dies with either end.
    //
    // The grant tables are three junctions rather than one polymorphic
    // table precisely so these can exist: a single target column pointing at
    // users, userGroups or roles could carry no foreign key at all, which is
    // why ldapUserGrant and oidcUserGrant below are class 'poly', action
    // 'none'. ADR 0031 exists to shrink that set.
    ['child' => 'savedFilters', 'column' => 'sfUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilters', 'column' => 'sfCreatorID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterUserAssoc', 'column' => 'sfuaFilterID', 'parent' => 'savedFilters', 'pcolumn' => 'sfID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterUserAssoc', 'column' => 'sfuaUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterGroupAssoc', 'column' => 'sfgaFilterID', 'parent' => 'savedFilters', 'pcolumn' => 'sfID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterGroupAssoc', 'column' => 'sfgaUserGroupID', 'parent' => 'userGroups', 'pcolumn' => 'ugID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterRoleAssoc', 'column' => 'sfraFilterID', 'parent' => 'savedFilters', 'pcolumn' => 'sfID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    ['child' => 'savedFilterRoleAssoc', 'column' => 'sfraRoleID', 'parent' => 'roles', 'pcolumn' => 'rID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 8],
    // ADR 0038 group grants. Group 9, created empty by step 403 so there is
    // nothing to sweep before the flip.
    //
    // All four CASCADE, same reasoning on each: a group grant is meaningless
    // once either end is gone. A deleted group has no grants; a deleted
    // snapin or printer cannot be granted. Leaving an orphan row would
    // silently offer a grant against an id that has since been reused, which
    // on the printer side means the resolver hands a machine somebody else's
    // printer.
    ['child' => 'groupSnapinAssoc', 'column' => 'gsaGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 9],
    ['child' => 'groupSnapinAssoc', 'column' => 'gsaSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 9],
    ['child' => 'groupPrinterAssoc', 'column' => 'gpaGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 9],
    ['child' => 'groupPrinterAssoc', 'column' => 'gpaPrinterID', 'parent' => 'printers', 'pcolumn' => 'pID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 9],
    // Group 13 -- fog-agent software (design 0003, schema 418). An
    // assignment or a status row is meaningless without both its host (or
    // group) and its software entry.
    ['child' => 'softwareAssoc', 'column' => 'swaHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'softwareAssoc', 'column' => 'swaSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'groupSoftwareAssoc', 'column' => 'gswaGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'groupSoftwareAssoc', 'column' => 'gswaSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'softwareStatus', 'column' => 'sstHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'softwareStatus', 'column' => 'sstSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'installedSoftwareMappings', 'column' => 'ismSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'storageNodePaths', 'column' => 'snpNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'imageOnNode', 'column' => 'ionImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'imageOnNode', 'column' => 'ionNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    ['child' => 'imageOnNode', 'column' => 'ionPathID', 'parent' => 'storageNodePaths', 'pcolumn' => 'snpID', 'class' => 'junction', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 13],
    // The cache row is owned by its software entry (#2236, schema 484):
    // deleting the entry deletes its cache record.
    ['child' => 'softwareCache', 'column' => 'scSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 13],
    // ADR 0038 decision 3, revised. Group 10, created empty by step 407 so
    // there is nothing to sweep before the flip.
    //
    // Both CASCADE, for the reason group 9 gives: a grant is meaningless once
    // either end is gone, and an orphan row would offer a grant against an id
    // that has since been reused -- here, a host silently gaining whichever
    // module inherited the number.
    ['child' => 'groupModuleAssoc', 'column' => 'gmaGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 10],
    ['child' => 'groupModuleAssoc', 'column' => 'gmaModuleID', 'parent' => 'modules', 'pcolumn' => 'id', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 10],
    // ADR 0038: Power Management is the fourth grant. Group 11, created
    // empty by step 410 so there is nothing to sweep before the flip.
    //
    // `satellite` rather than `junction`, and it sits with the grants
    // above rather than in the satellite block, because it is one of
    // them: the class is about SHAPE and the placement is about what the
    // row is for. A schedule references only its group -- there is no
    // second end to link to -- which is the same shape as
    // powerManagement.pmHostID one level down. CASCADE for the reason
    // group 9 gives, with a sharper edge here: an orphan schedule left
    // against a reused group id would silently start shutting down every
    // host that inherited the number.
    ['child' => 'groupPowerManagement', 'column' => 'gpmGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 11],
    // FOG Agent enrollment. Group 12, created empty by step 416 so there is
    // nothing to sweep before the flip.
    //
    // `satellite`: an enrollment row is the agent's standing with ONE host --
    // pending, issued or denied -- and means nothing once that host is gone.
    // Every row gets a host, because an unknown machine is given a pending
    // host at enrollment time, the same way iPXE registration does it.
    // CASCADE rather than RESTRICT because deleting the pending host IS how
    // an admin forgets a machine; the agent then comes back as unknown and
    // waits for a fresh decision. A denied row going with its host is the
    // same outcome, and the decision itself is in auditLog.
    ['child' => 'agentEnrollment', 'column' => 'aeHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'sentinel' => 0, 'enabled' => true, 'group' => 12],
    // The facts an agent reports about its own host (design 0006). Both are
    // satellites in the same sense inventory is: the rows describe one host
    // and mean nothing without it. CASCADE, so deleting a host takes its
    // reported software history with it -- the same call FOG already makes
    // for that host's inventory row, and the reason the fleet report reads
    // "which hosts have X" rather than "which machines ever did".
    ['child' => 'hostSoftware', 'column' => 'hsHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostUserSession', 'column' => 'husHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostFactState', 'column' => 'hfsHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Performance Test results (fos#55). A satellite of the host: CASCADE.
    // The task id is audit, like taskLog.taskID: a result records something
    // that happened and must not constrain the task row.
    ['child' => 'hostPerfTests', 'column' => 'hptHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostPerfTests', 'column' => 'hptTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    // Disk health history (schema 509, #2354). The same two decisions as
    // the Performance Test rows above.
    ['child' => 'hostDiskHealth', 'column' => 'hdhHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostDiskHealth', 'column' => 'hdhTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    // Firmware inventory (schema 522, #2457). The rows go with the host.
    ['child' => 'hostFirmware', 'column' => 'hfHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Firmware offers (schema 540, #2457). The rows go with the host.
    ['child' => 'firmwareOffer', 'column' => 'foHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Network discovery (schema 529, #2480). The rows go with the host.
    ['child' => 'hostNetworkNeighbor', 'column' => 'hnnHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Network discovery connection history (schema 536, #2477). The rows go with the host.
    ['child' => 'hostNetworkConnection', 'column' => 'hncHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostDirectory', 'column' => 'hdHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostPrinter', 'column' => 'hpHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostSpooler', 'column' => 'hspHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'hostNetwork', 'column' => 'hnHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // One agent seat per OS on a host (schema 466). A seat is the agent's
    // standing with ONE host, so it goes with the host: CASCADE, the same
    // call agentEnrollment makes above.
    ['child' => 'hostAgents', 'column' => 'haHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // A storage node's extra addresses (schema 478, #2152). An address
    // belongs to its node and means nothing without it: CASCADE.
    ['child' => 'nodeAddresses', 'column' => 'naStorageNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Both ends of a wake relay are hosts, and BOTH cascade. A deleted
    // target has nothing left to wake; a deleted sender cannot be asked.
    // Leaving either behind would leave a row naming a host id that has
    // since been reused, which is how an admin ends up reading that a
    // machine relayed a wake it has never heard of.
    ['child' => 'agentWake', 'column' => 'awTargetID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    ['child' => 'agentWake', 'column' => 'awSenderID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 14],
    // Quick Registration Profiles (schema 477, #2201). Group 15, created
    // empty by the step that adds the tables, so there is nothing to sweep.
    //
    // A membership row means nothing once either end is gone: CASCADE, the
    // same call every other junction makes. The profile's image is
    // `config`: an image has a life of its own, and a profile with no image
    // still registers hosts, so SET NULL, the call hosts.hostImage makes.
    ['child' => 'regProfileGroups', 'column' => 'rpgProfileID', 'parent' => 'regProfiles', 'pcolumn' => 'rpID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'regProfileGroups', 'column' => 'rpgGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'regProfiles', 'column' => 'rpImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The iPXE menu entry a profile owns (schema 479, #2201). The column is
    // new and NULL on every row, so there is nothing to sweep. `config`, and
    // SET NULL: a deleted entry leaves the profile, and the profile's next
    // save makes a new one.
    ['child' => 'regProfiles', 'column' => 'rpMenuID', 'parent' => 'pxeMenu', 'pcolumn' => 'pxeID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // Boot PINs (schema 480, #2213). The table is new and empty, so there is
    // nothing to sweep. A PIN is a credential issued by one administrator,
    // so it dies with that account: `satellite`, CASCADE, the call apiTokens
    // makes. bpTargetID is not constrained: it points at a session or, later,
    // an image, by bpScope.
    ['child' => 'bootPins', 'column' => 'bpCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The submenu an iPXE menu item sits in (schema 486, #2254). The column
    // is new and NULL on every row, so there is nothing to sweep. `config`,
    // and SET NULL: a deleted submenu moves its direct items to the top
    // level, so nothing is lost.
    ['child' => 'pxeMenu', 'column' => 'pxeParentID', 'parent' => 'pxeMenu', 'pcolumn' => 'pxeID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The password on an iPXE menu item (schema 487, #2254). `satellite` and
    // CASCADE: a deleted item takes its password with it. The table is new,
    // so there is nothing to sweep.
    ['child' => 'pxeMenuPasswords', 'column' => 'pmpMenuID', 'parent' => 'pxeMenu', 'pcolumn' => 'pxeID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The administrator who set it. SET NULL, NOT bootPins' CASCADE: the
    // password protects an item, so deleting the account that set it must not
    // remove the protection. The column is nullable for this.
    ['child' => 'pxeMenuPasswords', 'column' => 'pmpSetBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The administrator who asked for a network settings change (schema 489,
    // #2267). SET NULL, as pmpSetBy: the row is the record of the change, so
    // deleting the account must not delete it. The table is new, so there is
    // nothing to sweep.
    ['child' => 'networkSettingsRequests', 'column' => 'nsrRequestedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // A DHCP reservation (schema 490, #2267 phase 4b). SET NULL on both: the
    // row is the reservation, and it stays when the FOG host it matched or
    // the administrator who made it is deleted. The table is new, so there
    // is nothing to sweep.
    ['child' => 'networkReservations', 'column' => 'nrHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    ['child' => 'networkReservations', 'column' => 'nrCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // A local DNS record (schema 517, #2267). SET NULL: the row is the
    // record, and it stays when the administrator who made it is deleted. The
    // table is new, so there is nothing to sweep.
    ['child' => 'networkDnsRecords', 'column' => 'ndrCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // Image integrity (schema 519, #2429). `satellite` and CASCADE on all
    // four: a hash row belongs to its node, and a manifest row or a
    // verification belongs to its image (and the verification to its node).
    // Each means nothing once the owner is gone. The tables are new, so there
    // is nothing to sweep.
    ['child' => 'fileHashes', 'column' => 'fhNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'imageManifestFiles', 'column' => 'imfImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'imageVerifications', 'column' => 'ivImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'imageVerifications', 'column' => 'ivNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The multicast session a task was created for (schema 491, #2259).
    // `work`, and SET NULL: a session row may be deleted, and the task history
    // must survive it. The backfill only writes ids of sessions that exist, so
    // there is nothing to sweep.
    ['child' => 'tasks', 'column' => 'taskMulticastSessionID', 'parent' => 'multicastSessions', 'pcolumn' => 'msID', 'class' => 'work', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // A DHCP scope (schema 494, #2313). SET NULL: the row is the scope, and it
    // stays when the administrator who made it is deleted. The table is new,
    // so there is nothing to sweep.
    ['child' => 'networkScopes', 'column' => 'nsCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // A scope names the registration profile its clients register with
    // (#2313). SET NULL: the row is the scope, and it stays when the profile
    // is deleted, naming none.
    ['child' => 'networkScopes', 'column' => 'nsRegProfileID', 'parent' => 'regProfiles', 'pcolumn' => 'rpID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The site storage nodes of a scope (schema 513). `junction` and CASCADE
    // both ways: a row links a scope to a node, and means nothing once either
    // is gone. The table is new, so there is nothing to sweep.
    ['child' => 'networkScopeNodes', 'column' => 'nsnScopeID', 'parent' => 'networkScopes', 'pcolumn' => 'nsID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'networkScopeNodes', 'column' => 'nsnNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // What the master proved about a boot file on a site node (#2892 phase
    // 2). `junction` and CASCADE: a row means nothing once its node is gone.
    // The table is new, so there is nothing to sweep.
    ['child' => 'bootFileNodes', 'column' => 'bfnNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The key a storage node signs its reports with (#2974). `junction` and
    // CASCADE: a key means nothing once its node record is gone. The table is
    // new, so there is nothing to sweep.
    ['child' => 'nodeIdentities', 'column' => 'niNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The WinPE media a menu entry boots (gh2914-pxemenu-winpe, #2914). `config`
    // and RESTRICT: media in use cannot be deleted. SET NULL would turn the
    // entry into a plain entry, which boots FOS when it has no Parameters.
    // WinpeMedia::destroy() names the entry first. The column is new and
    // NULL, so there is nothing to sweep.
    ['child' => 'pxeMenu', 'column' => 'pxeWinpeID', 'parent' => 'winpeMedia', 'pcolumn' => 'wpmID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 15],
    // The networks a menu entry is limited to (schema 498, #2313). `junction`
    // and CASCADE both ways: a row links an entry to a scope, and means
    // nothing once either is gone. The table is new, so there is nothing to
    // sweep.
    ['child' => 'pxeMenuScopes', 'column' => 'pmsMenuID', 'parent' => 'pxeMenu', 'pcolumn' => 'pxeID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'pxeMenuScopes', 'column' => 'pmsScopeID', 'parent' => 'networkScopes', 'pcolumn' => 'nsID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    // The administrator who asked for a VLAN interface (schema 501, #2313).
    // SET NULL: the row is the interface, and it stays when the account is
    // deleted, naming none.
    ['child' => 'networkVlans', 'column' => 'nvCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The administrator who asked for a server name to be added or removed
    // (schema 503, #2313). SET NULL: the row records the request, and it
    // stays when the account is deleted, naming none.
    ['child' => 'networkNameRequests', 'column' => 'nnrRequestedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The storage groups a sync item copies between (schema 502, #2322). Same
    // shape as imageGroupAssoc: `junction` and CASCADE both ways. The tables
    // are new, so there is nothing to sweep.
    ['child' => 'syncPathGroupAssoc', 'column' => 'spgaSyncPathID', 'parent' => 'syncPaths', 'pcolumn' => 'spID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'syncPathGroupAssoc', 'column' => 'spgaStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'ldapUserGrant', 'column' => 'lugTargetID', 'parent' => '(lugTargetType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'oidcUserGrant', 'column' => 'ougTargetID', 'parent' => '(ougTargetType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // Durable Move history; it outlives the host row, so it has no foreign key.
    ['child' => 'directoryPlacementIntent', 'column' => 'dpiHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'audit', 'action' => 'none'],
    // The script history (schema 504, #2322). It outlives the storage group
    // it was written in, as an audit row does, so it has no foreign key.
    ['child' => 'storageScriptRevisions', 'column' => 'ssrStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'audit', 'action' => 'none'],
    // Recently Deleted (schema 520, #2445). The snapshot outlives the user who
    // deleted the item, so it has no foreign key.
    ['child' => 'deletedObjects', 'column' => 'doDeletedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'audit', 'action' => 'none'],
    // Imaging speed history (schema 521, #2391). The host owns its rows, so
    // they go with it. The task, its type and the session are history
    // references: a rate outlives the task row and the session row it came
    // from, so they have no foreign key.
    ['child' => 'hostImagingRates', 'column' => 'hirHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'hostImagingRates', 'column' => 'hirTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'hostImagingRates', 'column' => 'hirTaskTypeID', 'parent' => 'taskTypes', 'pcolumn' => 'ttID', 'class' => 'audit', 'action' => 'none'],
    ['child' => 'hostImagingRates', 'column' => 'hirMulticastSessionID', 'parent' => 'multicastSessions', 'pcolumn' => 'msID', 'class' => 'audit', 'action' => 'none'],
    // The Storage Sync state of an item on a target node (schema 533). A row
    // means nothing once its node is gone: `satellite` and CASCADE. The table
    // is new, so there is nothing to sweep. ssItemID is a syncPaths id or a
    // snapins id, by ssKind, so no constraint is expressible (`poly`); the
    // overview query joins the item table, so a deleted item's rows stay
    // invisible.
    ['child' => 'syncStates', 'column' => 'ssNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15],
    ['child' => 'syncStates', 'column' => 'ssItemID', 'parent' => '(ssKind)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // Bundles (schema 554, #2707). A bundle owns its items and its grants, and
    // a group or a host owns the rows that grant a bundle, so each row goes
    // with either end: `junction` and CASCADE. The tables are new, so there is
    // nothing to sweep. biItemID is a software, snapins or printers id, by
    // biType, so no constraint is expressible (`poly`); the delete path of
    // Software, Snapin and Printer removes its rows, with the type filter.
    ['child' => 'bundleItems', 'column' => 'biBundleID', 'parent' => 'bundles', 'pcolumn' => 'bID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 16],
    ['child' => 'bundleItems', 'column' => 'biItemID', 'parent' => '(biType)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    ['child' => 'groupBundleAssoc', 'column' => 'gbaGroupID', 'parent' => 'groups', 'pcolumn' => 'groupID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 16],
    ['child' => 'groupBundleAssoc', 'column' => 'gbaBundleID', 'parent' => 'bundles', 'pcolumn' => 'bID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 16],
    ['child' => 'bundleAssoc', 'column' => 'baHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 16],
    ['child' => 'bundleAssoc', 'column' => 'baBundleID', 'parent' => 'bundles', 'pcolumn' => 'bID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 16],
    // Outbound webhooks (schema 557, ADR 0051 section 6). An endpoint belongs
    // to its owner and goes with the account (`satellite`, CASCADE, the call
    // apiTokens makes). A delivery links an event to an endpoint and an
    // attempt belongs to its delivery, so each goes with either end
    // (`junction` and `satellite`, CASCADE). The tables are new, so there is
    // nothing to sweep. webhookEvents.wevTaskID has no foreign key: the event
    // outlives the task row.
    ['child' => 'webhookEndpoints', 'column' => 'wepOwnerID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'webhookDeliveries', 'column' => 'wdlEventID', 'parent' => 'webhookEvents', 'pcolumn' => 'wevID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'webhookDeliveries', 'column' => 'wdlEndpointID', 'parent' => 'webhookEndpoints', 'pcolumn' => 'wepID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'webhookAttempts', 'column' => 'watDeliveryID', 'parent' => 'webhookDeliveries', 'pcolumn' => 'wdlID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'webhookEvents', 'column' => 'wevTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'audit', 'action' => 'none'],
    // OAuth client credentials (schema 562, ADR 0054). A client is bound to
    // its user and goes with the account (`satellite`, CASCADE, the call
    // apiTokens makes). A token a client issued belongs to that client, so
    // deleting the client deletes its tokens (D6). apiTokens.atClientID is
    // nullable: NULL is a token a person minted. The tables and the column are
    // new, so there is nothing to sweep.
    ['child' => 'oauthClients', 'column' => 'ocUserID', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 18],
    ['child' => 'apiTokens', 'column' => 'atClientID', 'parent' => 'oauthClients', 'pcolumn' => 'ocID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 18],
    // The archive tier (schema 558, #2331). `satellite` and CASCADE on both,
    // as the image integrity tables above are: an archive row belongs to its
    // image and to the node that holds the archive, and means nothing once
    // either is gone. The table is new, so there is nothing to sweep.
    ['child' => 'imageArchive', 'column' => 'iaImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'imageArchive', 'column' => 'iaNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    // The snapins a software entry runs (schema 559, #2793). `config` and SET
    // NULL: the entry has a life of its own and stays when a snapin is
    // deleted, naming none. NULL is the "no snapin" sentinel, never 0. The
    // columns are new, so there is nothing to sweep.
    ['child' => 'software', 'column' => 'swInstallSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 18],
    ['child' => 'software', 'column' => 'swUninstallSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 18],
    // Transfer tokens (schema 561, ADR 0055, D4). A row means nothing once
    // its image, its serving node or the API token that minted it is gone, so
    // each goes with its parent (`satellite`, CASCADE). The table is new, so
    // there is nothing to sweep.
    ['child' => 'contentTransfers', 'column' => 'ctImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 19],
    ['child' => 'contentTransfers', 'column' => 'ctNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 19],
    ['child' => 'contentTransfers', 'column' => 'ctAPITokenID', 'parent' => 'apiTokens', 'pcolumn' => 'atID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 19],
    // Snapin transfer grants (named step gh3089-snapin-transfer, #3089), as
    // the image grants above. The table is new, so there is nothing to sweep.
    ['child' => 'snapinTransfers', 'column' => 'sptSnapinID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 34],
    ['child' => 'snapinTransfers', 'column' => 'sptNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 34],
    ['child' => 'snapinTransfers', 'column' => 'sptAPITokenID', 'parent' => 'apiTokens', 'pcolumn' => 'atID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 34],
    // A pick belongs to the confirmed pairing and, on completion, its local Snapin.
    ['child' => 'remoteSnapins', 'column' => 'rspServerID', 'parent' => 'remoteServers', 'pcolumn' => 'rsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 35],
    ['child' => 'remoteSnapins', 'column' => 'rspLocalID', 'parent' => 'snapins', 'pcolumn' => 'sID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 35],
    ['child' => 'remotePrinters', 'column' => 'rprPeerID', 'parent' => 'remoteServers', 'pcolumn' => 'rsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 44],
    ['child' => 'remotePrinters', 'column' => 'rprLocalID', 'parent' => 'printers', 'pcolumn' => 'pID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 44],
    // The puller's tables (schema 563, ADR 0055, slice 3b). A remoteImages row
    // means nothing once its server or its local image is gone, so each goes
    // with its parent (`satellite`, CASCADE). The storage group of a server is
    // `config`: deleting the group keeps the server, with no group (SET NULL),
    // and the pass skips a server with none. The tables are new, so there is
    // nothing to sweep.
    ['child' => 'remoteImages', 'column' => 'riRemoteServerID', 'parent' => 'remoteServers', 'pcolumn' => 'rsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 20],
    ['child' => 'remoteImages', 'column' => 'riLocalImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 20],
    // The source images that "Pull all images" handled (#3089) go with their
    // server. The table is new: nothing to sweep.
    ['child' => 'remoteImageOffers', 'column' => 'rioRemoteServerID', 'parent' => 'remoteServers', 'pcolumn' => 'rsID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 43],
    // The server ID and the pin a pairing recorded on its first apply (#3089).
    // The row stays without the pairing: it is what a later pairing with the
    // same server ID is compared with. The table is new: nothing to sweep.
    ['child' => 'remoteApplyPeers', 'column' => 'rapRemoteID', 'parent' => 'remoteServers', 'pcolumn' => 'rsID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 20],
    ['child' => 'remoteServers', 'column' => 'rsStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 20],
    // A restore request of the archive tier (schema 564, #2331). `satellite`
    // and CASCADE on both: a request means nothing once the image it came
    // from, or the new image it made, is gone. The table is new, so there is
    // nothing to sweep.
    ['child' => 'imageRestore', 'column' => 'irSourceImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    ['child' => 'imageRestore', 'column' => 'irNewImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 17],
    // The store statistics of the archive tier (schema 566, #2331, S6).
    // `satellite` and CASCADE, as syncStates.ssNodeID is: a row describes the
    // store of one node and means nothing once the node is gone. The table
    // is new, so there is nothing to sweep.
    ['child' => 'imageArchiveStats', 'column' => 'iasNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 21],
    // Which node holds which cached WinGet manifest (schema 569, #2874, 5b).
    // `satellite` and CASCADE, as softwareCache.scSoftwareID and
    // syncStates.ssNodeID are: a row describes one software entry on one
    // node and means nothing once either is gone. The table is new, so
    // there is nothing to sweep.
    ['child' => 'softwareCacheNodes', 'column' => 'scnSoftwareID', 'parent' => 'software', 'pcolumn' => 'swID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 22],
    ['child' => 'softwareCacheNodes', 'column' => 'scnNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 22],
    // Hardware models (named step gh2651-hardware-models, #2651, ADR 0056). An alias or a rule means
    // nothing once its manufacturer or its model is gone, so each goes with
    // its parent (`satellite`, CASCADE). A rule also names a manufacturer
    // (`config`, RESTRICT): a manufacturer a rule still names cannot be
    // deleted, and Route::deletemass() answers 409 before the database does.
    // The model of a host is `config`: a host has a life of its own and stays
    // when its model is deleted, with no model (SET NULL, the call
    // hosts.hostImage makes). The tables and the columns are new, so there is
    // nothing to sweep.
    ['child' => 'hardwareManufacturerAliases', 'column' => 'hwaManufacturerID', 'parent' => 'hardwareManufacturers', 'pcolumn' => 'hwfID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 23],
    ['child' => 'hardwareModelRules', 'column' => 'hwrModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 23],
    ['child' => 'hardwareModelRules', 'column' => 'hwrManufacturerID', 'parent' => 'hardwareManufacturers', 'pcolumn' => 'hwfID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 23],
    ['child' => 'hosts', 'column' => 'hostHardwareModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 23],
    // The site of a multicast session (#3535). It decides who may join and
    // who may act, so a deleted site's id must not pass to another.
    ['child' => 'multicastSessions', 'column' => 'msSiteID', 'parent' => 'sites', 'pcolumn' => 'siteID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 28],
    // The site scope a host is pinned to (gh2959-host-site-scope, #2959).
    // `config` and SET NULL: a host has a life of its own and stays when its
    // scope is deleted, with no pin (uses its address). The column is new and
    // NULL, so there is nothing to sweep.
    ['child' => 'hosts', 'column' => 'hostSiteScopeID', 'parent' => 'networkScopes', 'pcolumn' => 'nsID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // The storage group a site scope takes its nodes from
    // (gh2960-scope-storage-group, #2960). `config` and SET NULL: the row is
    // the scope, and it stays when the group is deleted, with no group (uses
    // its node list, or the nodes inside its network). The column is new and
    // NULL, so there is nothing to sweep.
    ['child' => 'networkScopes', 'column' => 'nsStorageGroupID', 'parent' => 'nfsGroups', 'pcolumn' => 'ngID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 15],
    // Revoking the API token clears the inbound enrollment binding while
    // keeping the peer's other Remote FOG Servers functions configured.
    ['child' => 'remoteServers', 'column' => 'rsPeerApprovalTokenID', 'parent' => 'apiTokens', 'pcolumn' => 'atID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 24],
    // A hardware model grants bundles (gh3178-model-bundle-grants, #3178). A
    // row goes with either its model or its bundle (`junction`, CASCADE). The
    // table is new, so there is nothing to sweep. hmbaOSID is the OS the
    // host's image must have, NULL for any: `config` and RESTRICT, so an OS
    // that a grant names cannot be deleted from under it (NULL is no
    // constraint, so there is no sentinel row).
    ['child' => 'hardwareModelBundleAssoc', 'column' => 'hmbaModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 25],
    ['child' => 'hardwareModelBundleAssoc', 'column' => 'hmbaBundleID', 'parent' => 'bundles', 'pcolumn' => 'bID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 25],
    ['child' => 'hardwareModelBundleAssoc', 'column' => 'hmbaOSID', 'parent' => 'os', 'pcolumn' => 'osID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 25],
    // A file delete that Recently Deleted holds (gh3158-held-file-deletes,
    // #3158). The row is work (`work`). SET NULL: a purge or the retention
    // sweep removes the entry, and that releases the row, so FOGFileDeleter
    // deletes the files then. NULL is "not held", so there is no sentinel.
    // The column is new, so there is nothing to sweep.
    ['child' => 'fileDeleteQueue', 'column' => 'fdqHoldDoID', 'parent' => 'deletedObjects', 'pcolumn' => 'doID', 'class' => 'work', 'action' => 'SET NULL', 'enabled' => true, 'group' => 26],
    // Archive deployments keep their source until cleanup or archive pruning.
    ['child' => 'imageDeploySources', 'column' => 'idsArchiveID', 'parent' => 'imageArchive', 'pcolumn' => 'iaID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 27],
    ['child' => 'imageDeploySources', 'column' => 'idsOwnerID', 'parent' => '(tasks|multicastSessions)', 'pcolumn' => '-', 'class' => 'poly', 'action' => 'none'],
    // The images of a hardware model (gh3584-hardware-model-images, #3584). A
    // row goes with either its model or its image (`junction`, CASCADE). The
    // table is new, so there is nothing to sweep.
    ['child' => 'hardwareModelImageAssoc', 'column' => 'hmiaModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 29],
    ['child' => 'hardwareModelImageAssoc', 'column' => 'hmiaImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 29],
    // The image that holds the WIM file of an edition (gh3571-wim-editions,
    // #3571). `config` and RESTRICT: an edition without its owner has no file.
    // RouteEntityDelete refuses the delete before the database does. The
    // column is new and NULL, so there is nothing to sweep.
    ['child' => 'images', 'column' => 'imageWimSourceID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 30],
    // The edition that a deploy task applies (gh3571-wim-edition-tasks,
    // #3571). `work` and SET NULL: a finished task stays when its edition is
    // deleted. taskWimIndex still says that it was a task of an edition. The
    // column is new and NULL, so there is nothing to sweep.
    ['child' => 'tasks', 'column' => 'taskWimEditionID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'work', 'action' => 'SET NULL', 'enabled' => true, 'group' => 31],
    // The job that deletes the files of an image and then changes its engine
    // (gh3643-image-engine-jobs, #3643). `satellite` and CASCADE: a job means
    // nothing once its image is gone. The table is new, so there is nothing
    // to sweep.
    ['child' => 'imageEngineJobs', 'column' => 'iejImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 33],
    // Require explicit removal before deleting a model with minimums so the
    // policy removal can be authorized and audited.
    ['child' => 'hardwareModelFirmwareMinimums', 'column' => 'hfmModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 32],
    ['child' => 'hardwareModelBiosProfiles', 'column' => 'hbpModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 48],
    ['child' => 'hardwareModelBiosProfiles', 'column' => 'hbpDefaultModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 48],
    ['child' => 'hardwareModelBiosProfileRevisions', 'column' => 'hbrProfileID', 'parent' => 'hardwareModelBiosProfiles', 'pcolumn' => 'hbpID', 'class' => 'config', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 48],
    ['child' => 'biosProfileTasks', 'column' => 'bptTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 48],
    ['child' => 'biosProfileTasks', 'column' => 'bptRevisionID', 'parent' => 'hardwareModelBiosProfileRevisions', 'pcolumn' => 'hbrID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 48],
    ['child' => 'biosProfileObservations', 'column' => 'bpoHostID', 'parent' => 'hosts', 'pcolumn' => 'hostID', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 48],
    ['child' => 'biosProfileObservations', 'column' => 'bpoModelID', 'parent' => 'hardwareModels', 'pcolumn' => 'hwmID', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true, 'group' => 48],
    // Keep an active capture's store until the capture has finished.
    ['child' => 'tasks', 'column' => 'taskCapturePathID', 'parent' => 'storageNodePaths', 'pcolumn' => 'snpID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 36],
    // The marked shares of a node, and the wish for each one
    // (gh3818-node-shares, #3818). CASCADE: the rows mean nothing without the
    // node. `work`, so Recently Deleted does not keep them: a restored node
    // must not bring back an old wish. The table is new, so there is nothing
    // to sweep.
    ['child' => 'nodeShares', 'column' => 'nshNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 37],
    // The SSH host key that FOG remembers for a node (gh3995-ssh-known-keys,
    // ADR 0070). CASCADE: the rows mean nothing without the node. `work`, so
    // Recently Deleted does not keep them. FOG\Net\SshKnownKeys alone writes a
    // key: the first contact, its copy for a second record, a refused key or a
    // first report as an offer, and a user who accepts it. The table is new, so
    // there is nothing to sweep.
    ['child' => 'nodeSshKnownKeys', 'column' => 'nskNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 41],
    // The store ID that FOG read in a folder of a node (gh4177-image-stores,
    // #4177). CASCADE: a place means nothing without its node. `work`, so
    // Recently Deleted does not keep them: FOG reads the folder again. The
    // table is new, so there is nothing to sweep.
    ['child' => 'imageStorePlaces', 'column' => 'ispNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 42],
    // The image store that this folder is proven to lead to
    // (gh4248-image-store-records, #4248). SET NULL: a folder without a store
    // record is a folder that FOG did not prove, and the next pass attaches it
    // again. The column is new and NULL, so there is nothing to sweep.
    ['child' => 'imageStorePlaces', 'column' => 'ispAttachedStoreID', 'parent' => 'imageStores', 'pcolumn' => 'istID', 'class' => 'work', 'action' => 'SET NULL', 'enabled' => true, 'group' => 46],
    // The last Sync now of a sync item on a storage node (gh3848-sync-now,
    // #3848). `work`, so Recently Deleted does not keep them: a restored item
    // or node must not start an old copy. A row with no source node does
    // nothing, so SET NULL there. The table is new, so there is nothing to
    // sweep.
    ['child' => 'syncNow', 'column' => 'snItemID', 'parent' => 'syncPaths', 'pcolumn' => 'spID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 38],
    ['child' => 'syncNow', 'column' => 'snNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 38],
    ['child' => 'syncNow', 'column' => 'snSourceID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'SET NULL', 'enabled' => true, 'group' => 38],
    // Keep an archive's historical store until the archive is removed.
    ['child' => 'imageArchive', 'column' => 'iaPathID', 'parent' => 'storageNodePaths', 'pcolumn' => 'snpID', 'class' => 'satellite', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 39],
    // Derived statistics use 0 for the legacy store and never keep a pool alive.
    ['child' => 'imageArchiveStats', 'column' => 'iasStoreID', 'parent' => 'storageNodePaths', 'pcolumn' => 'snpID', 'class' => 'audit', 'action' => 'none'],
    // Targets exist only while this queued deletion still owns work.
    ['child' => 'fileDeleteTargets', 'column' => 'fdtQueueID', 'parent' => 'fileDeleteQueue', 'pcolumn' => 'fdqID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 40],
    ['child' => 'fileDeleteTargets', 'column' => 'fdtNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 40],
    ['child' => 'fileDeleteTargets', 'column' => 'fdtPoolID', 'parent' => 'storageNodePaths', 'pcolumn' => 'snpID', 'class' => 'work', 'action' => 'RESTRICT', 'enabled' => true, 'group' => 40],
    // The newest copy of an image waits for the files of a storage node
    // (gh4190-image-copy-waits, #4190). `work`, so Recently Deleted does not
    // keep the rows: the next pass of the replicator says whether it still
    // waits. The table is new, so there is nothing to sweep.
    ['child' => 'imageCopyWaits', 'column' => 'icwImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 42],
    ['child' => 'imageCopyWaits', 'column' => 'icwNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 42],
    // The move of an image to another storage pool of a node
    // (gh3128-current-move-jobs, #3128). CASCADE: with the image or the node
    // gone there is nothing to move, and the files stay. `work`, so Recently
    // Deleted does not keep a job: a restored image must not start an old
    // move. The table is new, so there is nothing to sweep.
    ['child' => 'imageMoveJobs', 'column' => 'imjImageID', 'parent' => 'images', 'pcolumn' => 'imageID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 45],
    ['child' => 'imageMoveJobs', 'column' => 'imjNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 45],
    // The last screen that FOS sent for a task (gh4012-task-screens, #4012).
    // `work`, so Recently Deleted does not keep it. The table is new, so there
    // is nothing to sweep.
    ['child' => 'taskScreens', 'column' => 'tscTaskID', 'parent' => 'tasks', 'pcolumn' => 'taskID', 'class' => 'work', 'action' => 'CASCADE', 'enabled' => true, 'group' => 46],
];
