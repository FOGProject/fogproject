<?php
/**
 * The group member shortcut uses the scoped overview data on both pages.
 */
require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('group-member-shortcut');
$t = new FogChecks();
$root = dirname(__DIR__);
$page = (string)file_get_contents($root . '/packages/web/src/Pages/GroupManagement.php');
$common = (string)file_get_contents($root . '/packages/web/management/js/fog/fog.common.js');
$edit = (string)file_get_contents($root . '/packages/web/management/js/fog/group/fog.group.edit.js');
$overview = (string)file_get_contents($root . '/packages/web/management/js/fog/group/fog.group.overview.js');
$hosts = (string)file_get_contents($root . '/packages/web/management/js/fog/host/fog.host.overview.js');

$t->check('both group pages render the member dialog', substr_count($page, '$this->_memberModal()') === 2);
$t->check('dialog scrolls and can be dismissed', strpos($page, 'modal-dialog-scrollable') !== false
    && strpos($page, 'data-bs-dismiss="modal"') !== false);
$t->check('member list uses the scoped overview endpoint', strpos($common, 'node=group&sub=getOverview&id=') !== false);
$t->check('member names are sorted and inserted as text', strpos($common, 'localeCompare') !== false
    && strpos($common, ".text(row.name)") !== false);
$t->check('member list retains the overview host scope', strpos($page, "Authorization::scopedObjectWhere(\n            'host'") !== false
    && strpos($page, '$data[\'hosts\'] = self::overviewHostRows(') !== false);
$t->check('online and offline use the row ping state', strpos($common, 'row.ping === filter') !== false
    && strpos($overview, "'', 'online'") !== false && strpos($overview, "'', 'offline'") !== false);
$t->check('disk issue list matches the health issue states', strpos($common, "row.disk === 'failing' || row.disk === 'hot'") !== false
    && strpos($overview, "'', 'disk'") !== false);
$t->check('stale requests cannot overwrite a newer member list', strpos($common, "modal.data('member-request') !== request") !== false);
$t->check('zero group counts do not render a button', strpos($common, 'if (count > 0)') !== false);
$t->check('edit count follows association updates', strpos($edit, 'fog:assoccount') !== false
    && strpos($common, "trigger('fog:assoccount'") !== false);
$t->check('group overview links nonzero member counts', strpos($overview, '$.groupMemberCount(') !== false);
$t->check('host overview leaves zero counts unlinked', strpos($hosts, 'href && value > 0') !== false);
$t->finish();
