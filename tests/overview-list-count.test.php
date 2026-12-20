<?php
/**
 * A count on an Overview pane opens a read-only list of what it counts
 * (#3161 for the group pages, then every other pane).
 *
 * The shared pieces are FOGPage::overviewListModal() and
 * $.overviewListCount() in fog.common.js; $.groupMemberCount() is a thin
 * wrapper over it. Each pane echoes the modal once, outside the pane, and
 * fills its tiles through $.overviewListCount. The endpoints that return the
 * rows are ?node= UI subs, so Authorization maps each 'get*' sub to
 * <node>.view; the ones that name another kind of row also refuse without
 * that kind's own view permission. The queries have their own database tests
 * (overview-list-*-db.test.php).
 */
use FOG\Auth\Authorization;
use FOG\Pages\GroupManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('overview-list-count');
// resolvePagePermission() asks the hook manager, which reads the database.
FogTestHarness::fakeDb();
$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web';
$read = static function ($path) use ($web) {
    return (string)file_get_contents($web . '/' . $path);
};
$page = $read('src/Pages/GroupManagement.php');
$base = $read('src/Base/FOGPage.php');
$common = $read('management/js/fog/fog.common.js');
$edit = $read('management/js/fog/group/fog.group.edit.js');
$overview = $read('management/js/fog/group/fog.group.overview.js');
$hosts = $read('management/js/fog/host/fog.host.overview.js');

/**
 * The text of one method, brace-counted from its signature.
 */
$method = static function ($source, $signature) {
    $start = strpos($source, $signature);
    if (false === $start) {
        return '';
    }
    $open = strpos($source, '{', $start);
    $depth = 0;
    for ($i = $open, $len = strlen($source); $i < $len; $i++) {
        if ('{' === $source[$i]) {
            $depth++;
        } elseif ('}' === $source[$i] && 0 === --$depth) {
            return substr($source, $open, $i - $open + 1);
        }
    }
    return '';
};

// 1. The shared modal.
$modal = $method($base, 'public static function overviewListModal');
$t->check('both group pages render the shared dialog with the group empty text', substr_count($page, 'self::overviewListModal([\'host\'], _(\'No hosts in this group.\'))') === 2
    && false === strpos($page, '_memberModal'));
$t->check('the dialog is one id, with a title and a body the script fills', false !== strpos($modal, "'overview-list-modal'")
    && false !== strpos($modal, 'id="overview-list-title"')
    && false !== strpos($modal, 'id="overview-list-body"'));
$t->check('dialog scrolls and can be dismissed', false !== strpos($modal, 'modal-dialog-scrollable')
    && false !== strpos($modal, 'data-bs-dismiss="modal"'));
$t->check('dialog texts are whole translated phrases', false !== strpos($modal, "_('Nothing to list.')")
    && false !== strpos($modal, "_('Unable to load the list.')")
    && false !== strpos($modal, "_('Loading...')")
    && false !== strpos($modal, "_('Members')"));
$t->check('data-can names only nouns the user may view', false !== strpos($modal, "Authorization::can((string)\$noun . '.view')")
    && false !== strpos($modal, 'data-can='));

// 2. The script.
$count = $method($common, '$.overviewListCount = function');
$t->check('member list uses the scoped overview endpoint', false !== strpos($common, 'node=group&sub=getOverview&id='));
$t->check('names are sorted and inserted as text', false !== strpos($count, 'localeCompare')
    && false !== strpos($count, '.text(label(row))'));
$t->check('a row with no link is plain text in its item', false !== strpos($count, 'li.text(label(row))')
    && false !== strpos($count, 'if (href)'));
$t->check('stale requests cannot overwrite a newer list', false !== strpos($count, "modal.data('list-request') !== request"));
$t->check('a reply for a page that is gone is dropped', false !== strpos($count, 'document.body.contains(body[0])'));
$t->check('zero counts do not render a button', false !== strpos($count, 'count > 0 && allowed'));
$t->check('a count the user may not list has no button', false !== strpos($count, "list.data('can')")
    && false !== strpos($count, 'opts.perm'));
$t->check('the same count keeps its button on a redraw', false !== strpos($count, "target.text() === shown + suffix")
    && false !== strpos($count, "target.find('button').length"));
$t->check('the title is the tile label', false !== strpos($count, "target.siblings('p').first().text()")
    && false !== strpos($count, "#overview-list-title"));
$wrapper = $method($common, '$.groupMemberCount = function');
$t->check('the group counter is a wrapper over the shared one', false !== strpos($wrapper, '$.overviewListCount(')
    && false !== strpos($wrapper, 'json.hosts'));
$t->check('online and offline use the row ping state', false !== strpos($wrapper, 'row.ping === filter')
    && false !== strpos($overview, "'', 'online'") && false !== strpos($overview, "'', 'offline'"));
$t->check('disk list uses the server flag, not a copy of the rule', false !== strpos($wrapper, 'row.diskIssue === true')
    && false === strpos($common, "row.disk === 'failing'")
    && false !== strpos($overview, "'', 'disk'"));
$t->check('edit count follows association updates', false !== strpos($edit, 'fog:assoccount')
    && false !== strpos($common, "trigger('fog:assoccount'"));
$t->check('group overview links nonzero member counts', false !== strpos($overview, '$.groupMemberCount('));
$t->check('host overview leaves zero counts unlinked', false !== strpos($hosts, 'href && value > 0'));

// 3. The group rows carry the disk flag from the one rule.
$t->check('member list retains the overview host scope', false !== strpos($page, "Authorization::scopedObjectWhere(\n            'host'")
    && false !== strpos($page, '$data[\'hosts\'] = self::overviewHostRows('));
$rows = GroupManagement::overviewHostRows(
    [
        ['id' => 1, 'name' => 'a', 'ip' => '', 'pingstatus' => null, 'imageID' => 0, 'deployed' => ''],
        ['id' => 2, 'name' => 'b', 'ip' => '', 'pingstatus' => null, 'imageID' => 0, 'deployed' => ''],
        ['id' => 3, 'name' => 'c', 'ip' => '', 'pingstatus' => null, 'imageID' => 0, 'deployed' => ''],
        ['id' => 4, 'name' => 'd', 'ip' => '', 'pingstatus' => null, 'imageID' => 0, 'deployed' => '']
    ],
    [],
    [],
    [],
    [],
    [],
    3,
    [],
    false,
    [1 => ['result' => 'failing'], 2 => ['result' => 'hot'], 3 => ['result' => 'passed']]
);
$t->check(
    'diskIssue is true for failing and hot, false for passed and no report',
    [true, true, false, false] === array_column($rows, 'diskIssue')
);

// 4. Every pane echoes the modal once and fills its tiles through the script.
$panes = [
    // file => [nouns the modal lists, script, [fragments the script must hold]]
    'src/Pages/HostManagement.php' => ["['host']", 'management/js/fog/host/fog.host.overview.js', [
        "listTile('online'", "listTile('offline'", "listTile('agents'",
        'getOverviewPingHosts&state=online', 'getOverviewPingHosts&state=offline', 'getOverviewAgentHosts'
    ]],
    'src/Pages/ImageManagement.php' => ["['host']", 'management/js/fog/image/fog.image.overview.js', [
        "'#image-overview-tile-hosts'", 'node=image&sub=getOverviewHosts', "perm: 'host'"
    ]],
    'src/Pages/SnapinManagement.php' => ["['host']", 'management/js/fog/snapin/fog.snapin.overview.js', [
        "'#snapin-overview-tile-hosts'", 'node=snapin&sub=getOverviewHosts', "perm: 'host'"
    ]],
    'src/Pages/SoftwareManagement.php' => ["['host']", 'management/js/fog/software/fog.software.overview.js', [
        "'#software-overview-tile-targeted'", "'#software-overview-tile-' + key",
        'node=software&sub=getOverviewHosts', 'row.bucket === key', "perm: 'host'"
    ]],
    'src/Pages/StorageGroupManagement.php' => ["['storagenode', 'image', 'snapin']", 'management/js/fog/storagegroup/fog.storagegroup.overview.js', [
        "'#storagegroup-overview-tile-nodes'", "'#storagegroup-overview-tile-' + key",
        'sub=getOverviewAssigned', 'row.enabled', "perm: 'storagenode'", 'perm: kind'
    ]],
    'src/Pages/StorageNodeManagement.php' => ["['host']", 'management/js/fog/storagenode/fog.storagenode.overview.js', [
        "'#storagenode-overview-tile-' + key", 'sub=getOverviewTasks', "used: 'active'", "queued: 'queued'", "perm: 'host'"
    ]],
    'src/Pages/SyncPathManagement.php' => ["['storagenode']", 'management/js/fog/syncpath/fog.syncpath.overview.js', [
        "perm: 'storagenode'", "'#syncpath-overview-tile-insync'", "'#syncpath-overview-tile-problems'",
        "row.state === 'insync'", "row.state === 'failed'", "row.state === 'refused'"
    ]]
];
foreach ($panes as $file => $spec) {
    $source = $read($file);
    $overviewBody = $method($source, 'public function overview()');
    $t->check(
        basename($file) . ': overview() echoes the dialog once',
        1 === substr_count(
            $overviewBody,
            'self::overviewListModal(' . ('()' === $spec[0] ? '' : $spec[0]) . ');'
        )
            && 1 === substr_count($source, 'self::overviewListModal(')
    );
    $script = $read($spec[1]);
    $missing = [];
    foreach ($spec[2] as $fragment) {
        if (false === strpos($script, $fragment)) {
            $missing[] = $fragment;
        }
    }
    $t->check(basename($spec[1]) . ' fills its counts through the shared script ' . implode(' | ', $missing), [] === $missing
        && false !== strpos($script, '$.overviewListCount('));
}
// Software has two count calls (targeted and each status): both need the gate.
$t->check(
    'every Software count call passes perm: host',
    2 === substr_count($read('management/js/fog/software/fog.software.overview.js'), "perm: 'host'")
);
$t->check(
    'host overview does not redraw a list tile with setTile',
    false === strpos($hosts, "setTile('online'") && false === strpos($hosts, "setTile('offline'")
        && false === strpos($hosts, "setTile('agents'")
);

// 5. The endpoints. A get* sub is the view permission of its node, and a sub
// that names another kind of row asks for that kind as well, before it reads.
$subs = [
    ['host', 'getOverviewPingHosts', 'host.view'],
    ['image', 'getOverviewHosts', 'image.view'],
    ['snapin', 'getOverviewHosts', 'snapin.view'],
    ['software', 'getOverviewHosts', 'software.view'],
    ['storagegroup', 'getOverviewAssigned', 'storagegroup.view'],
    ['storagenode', 'getOverviewTasks', 'storagenode.view']
];
foreach ($subs as list($node, $sub, $perm)) {
    $t->check("$node/$sub resolves to $perm", $perm === Authorization::resolvePagePermission($node, $sub, false));
}
$gates = [
    ['src/Pages/ImageManagement.php', 'public function getOverviewHosts()', "Authorization::refuses('host.view')"],
    ['src/Pages/SnapinManagement.php', 'public function getOverviewHosts()', "Authorization::refuses('host.view')"],
    ['src/Pages/StorageNodeManagement.php', 'public function getOverviewTasks()', "Authorization::refuses('host.view')"],
    ['src/Pages/SoftwareManagement.php', 'public function getOverviewHosts()', "Authorization::refuses('host.view')"],
    ['src/Pages/StorageGroupManagement.php', 'public function getOverviewAssigned()', "Authorization::refuses(\$kind . '.view')"]
];
foreach ($gates as list($file, $signature, $gate)) {
    $body = $method($read($file), $signature);
    $at = strpos($body, $gate);
    $forbidden = strpos($body, 'HTTP_FORBIDDEN');
    $query = strpos($body, 'self::overview');
    $t->check(
        basename($file) . ' ' . $signature . ' refuses with a 403 before it reads',
        false !== $at && false !== $forbidden && false !== $query && $at < $forbidden && $forbidden < $query
    );
}
$t->check(
    'the 400s: a bad state or kind is refused before any read',
    false !== strpos($method($read('src/Pages/HostManagement.php'), 'public function getOverviewPingHosts()'), "['online', 'offline']")
    && false !== strpos($method($read('src/Pages/StorageNodeManagement.php'), 'public function getOverviewTasks()'), "['active', 'queued']")
    && false !== strpos($method($read('src/Pages/StorageGroupManagement.php'), 'public function getOverviewAssigned()'), "['image', 'snapin']")
);
$t->check(
    'every endpoint reads the host scope or the kind scope',
    false !== strpos($method($read('src/Pages/HostManagement.php'), 'public function getOverviewPingHosts()'), "scopedObjectWhere('host'")
    && false !== strpos($method($read('src/Pages/ImageManagement.php'), 'public function getOverviewHosts()'), "scopedObjectWhere('host'")
    && false !== strpos($method($read('src/Pages/SnapinManagement.php'), 'public function getOverviewHosts()'), "scopedObjectWhere('host'")
    && false !== strpos($method($read('src/Pages/SoftwareManagement.php'), 'public function getOverviewHosts()'), "scopedObjectWhere('host'")
    && false !== strpos($method($read('src/Pages/StorageNodeManagement.php'), 'public function getOverviewTasks()'), "scopedObjectWhere('host'")
    && false !== strpos($method($read('src/Pages/StorageGroupManagement.php'), 'public function getOverviewAssigned()'), 'scopedObjectWhere(')
);
$t->check(
    'no endpoint caps its list',
    1 !== preg_match('/LIMIT|array_slice/', $method($read('src/Pages/StorageNodeManagement.php'), 'public static function overviewSlotRows'))
    && 1 !== preg_match('/LIMIT/', $method($read('src/Pages/HostManagement.php'), 'public static function overviewPingHosts'))
    && 1 !== preg_match('/LIMIT/', $method($read('src/Pages/ImageManagement.php'), 'public static function overviewAssignedHosts'))
    && 1 !== preg_match('/LIMIT/', $method($read('src/Pages/SnapinManagement.php'), 'public static function overviewAssignedHosts'))
    && 1 !== preg_match('/LIMIT|array_slice/', $method($read('src/Pages/SoftwareManagement.php'), 'public static function overviewTargetHosts'))
    && 1 !== preg_match('/LIMIT/', $method($read('src/Pages/StorageGroupManagement.php'), 'public static function overviewAssignedItems'))
);
$t->finish();
