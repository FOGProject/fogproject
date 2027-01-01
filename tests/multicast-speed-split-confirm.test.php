<?php
/**
 * The callers of the speed split ask, and answer, in one shape (#2391
 * phase 2).
 *
 * THE RULE. Group::createImagePackage() with $speedSplit 'ask' throws
 * MulticastSpeedSplitSuggested when a storage group of a multicast deploy
 * holds hosts much slower than the rest. It creates nothing. Then:
 *
 *  - the group deploy page and the host list multi-select deploy pass 'ask'
 *    when the post has no `speedSplit`, answer the throw with 409 through
 *    FOGPageRender::multicastSpeedSplitBody(), and take `speedSplit=keep` or
 *    `speedSplit=apply` plus `slowHosts[]` on the re-post. Any other value is
 *    refused;
 *  - the REST route never passes $speedSplit, so the default 'keep' never
 *    asks (tests/multicast-speed-split.test.php drives that). The scheduler
 *    passes 'auto' for a group task, which never asks either
 *    (tests/multicast-auto-speed-split.test.php, #2466);
 *  - the browser shows the hosts with a Standard/Slow toggle, and keeps the
 *    storage group confirmation on the re-post;
 *  - the 409 body's labels.predicted holds one predicted-time line per
 *    storage group with a prediction, and the modal shows them (#2469).
 *
 * The body builder is driven. The callers need a session and a browser, so
 * their source is pinned, as tests/multicast-split-confirm.test.php does.
 *
 * Usage: php tests/multicast-speed-split-confirm.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Exception\MulticastSpeedSplitSuggested;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('multicast-speed-split-confirm');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$root = dirname(__DIR__) . '/packages/web';
$read = function ($file) use ($root) {
    return (string)file_get_contents($root . '/' . $file);
};
$group = $read('src/Pages/GroupManagement.php');
$host = $read('src/Pages/HostManagement.php');
$render = $read('src/Base/FOGPageRender.php');
$route = fogRouteSource();
$sched = $read('src/Service/TaskScheduler.php');
$common = $read('management/js/fog/fog.common.js');
$list = $read('management/js/fog/host/fog.host.list.js');

// ---- the 409 body ----------------------------------------------------------
$bucket = [
    'groupID' => 3,
    'group' => 'Building 1',
    'hosts' => [
        ['id' => 1, 'name' => 'A', 'median' => 6.0e9, 'failing' => false, 'slow' => false],
        ['id' => 3, 'name' => 'C', 'median' => 2.4e9, 'failing' => false, 'slow' => true],
        ['id' => 4, 'name' => 'D', 'median' => null, 'failing' => false, 'slow' => false],
        ['id' => 5, 'name' => 'E', 'median' => 5.8e9, 'failing' => true, 'slow' => true],
    ],
];
$m = new \ReflectionMethod(\FOG\Base\FOGPageRender::class, 'multicastSpeedSplitBody');
$m->setAccessible(true);
$e = new MulticastSpeedSplitSuggested('2 hosts image much more slowly', [$bucket]);
$body = json_decode($m->invoke(null, $e), true);
$hosts = $body['speedSplit'] ?? [];
$t->check('the body lists each host', [1, 3, 4, 5] === array_column($hosts, 'id') && ['A', 'C', 'D', 'E'] === array_column($hosts, 'name'));
$t->check('the rate is text the server formats, as the host page does', '6.00 GB/min' === ($hosts[0]['rate'] ?? '') && '2.40 GB/min' === ($hosts[1]['rate'] ?? ''));
$t->check('a host with no median reads "no history"', 'no history' === ($hosts[2]['rate'] ?? ''));
$t->check('the failing and slow flags pass through', [false, false, false, true] === array_column($hosts, 'failing') && [false, true, false, true] === array_column($hosts, 'slow'));
$t->check('each host names its storage group', ['Building 1'] === array_values(array_unique(array_column($hosts, 'group'))));
$t->check('one storage group hides the group column', false === ($body['showGroup'] ?? null));
$two = json_decode($m->invoke(null, new MulticastSpeedSplitSuggested('x', [$bucket, array_merge($bucket, ['groupID' => 4, 'group' => 'Building 2'])])), true);
$t->check('two storage groups show it, and list the hosts of both', true === ($two['showGroup'] ?? null) && 8 === count($two['speedSplit'] ?? []));
$t->check('the body carries the error text and a title', '2 hosts image much more slowly' === ($body['error'] ?? '') && '' !== ($body['title'] ?? ''));
$t->check('the body has the labels the modal reads', 11 === count(array_filter(['heading', 'detail', 'host', 'group', 'rate', 'session', 'standard', 'slow', 'failing', 'keep', 'split'], function ($k) use ($body) {
    return '' !== (string)($body['labels'][$k] ?? '');
})));
$t->check('the buttons read "Keep one session" and "Split"', 'Keep one session' === ($body['labels']['keep'] ?? '') && 'Split' === ($body['labels']['split'] ?? ''));
$t->check('the body has no `splits` or `conflicts` list, so no other modal takes it', !array_key_exists('splits', $body) && !array_key_exists('conflicts', $body));
// The predicted lines (#2469): one per bucket with a prediction, minutes
// rounded up, the storage group first when there are two or more buckets.
$t->check('a bucket with no predicted gives no line', [] === ($body['labels']['predicted'] ?? null));
$timed = array_merge($bucket, ['predicted' => ['one' => 1338, 'average' => 649, 'last' => 1338]]);
$one = json_decode($m->invoke(null, new MulticastSpeedSplitSuggested('x', [$timed])), true);
$t->check('one bucket: one predicted line, no group name', ['Predicted: hosts finish on average in 11 min instead of 23 min; the last host in 23 min.'] === ($one['labels']['predicted'] ?? null));
$both = json_decode($m->invoke(null, new MulticastSpeedSplitSuggested('x', [
    $timed,
    array_merge($bucket, ['groupID' => 4, 'group' => 'Building 2', 'predicted' => ['one' => 120, 'average' => 61, 'last' => 120]]),
    array_merge($bucket, ['groupID' => 5, 'group' => 'Building 3', 'predicted' => null]),
])), true);
$t->check('two or more buckets: a line per bucket with a prediction, each led by its group', [
    'Building 1: Predicted: hosts finish on average in 11 min instead of 23 min; the last host in 23 min.',
    'Building 2: Predicted: hosts finish on average in 2 min instead of 2 min; the last host in 2 min.',
] === ($both['labels']['predicted'] ?? null));
$t->check('the modal shows the predicted lines under the detail line, with .text()', (int)strpos($common, 'task-speed-split-detail text-muted') < (int)strpos($common, '<div class="task-speed-split-predicted"></div>') && 1 === preg_match('/labels\.predicted\) \? labels\.predicted : \[\]\)\.forEach\(\s+function\(line\) \{\s+predicted\.append\(\$\(\'<p class="mb-1">\'\)\.text\(line\)\);/', $common));

// The switch and port of each host (#2680). The gate and the row choice are
// the session page's (tests/multicast-session-topology.test.php): host.view
// or settings.view, and the primary MAC row only.
$user = new class {
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        return 'id' === $key || '' === $key ? 777 : '';
    }
};
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$linkRow = function (int $hostID, array $over) {
    return array_merge(
        [
            'hostID' => $hostID, 'speed' => null, 'protocol' => 'LLDP',
            'chassisID' => '', 'sysName' => '', 'mgmtIP' => '',
            'portID' => '', 'portDescr' => '', 'pvid' => null, 'vlans' => '',
            'autoneg' => null, 'date' => '2026-12-07 09:14:02'
        ],
        $over
    );
};
// Host 1 has a full row, host 3 has no VLAN, host 5 heard nothing, and
// host 4 has no row at all.
$hnnRows = [
    $linkRow(1, ['sysName' => 'lab-sw-3', 'portID' => 'Gi1/0/14', 'speed' => 100, 'pvid' => 20]),
    $linkRow(3, ['sysName' => 'lab-sw-3', 'portID' => 'Gi1/0/15', 'speed' => 1000]),
    $linkRow(5, ['protocol' => '']),
];
$db->responder = function ($sql, $params) use (&$hnnRows, $db) {
    $db->error = false;
    if (false !== strpos($sql, 'FROM `hostNetworkNeighbor`')) {
        return $hnnRows;
    }
    return null;
};
$withPerms = function (array $perms) use ($m, $bucket) {
    FogTestHarness::setStatic('Authorization', '_permCache', [777 => $perms]);
    return json_decode($m->invoke(null, new MulticastSpeedSplitSuggested('x', [$bucket])), true);
};
$open = $withPerms(['host.view']);
$linkKeys = ['switch', 'port', 'linkSpeed', 'vlan'];
$linkOf = function (array $body, int $id) use ($linkKeys) {
    foreach ($body['speedSplit'] ?? [] as $h) {
        if ($id === $h['id']) {
            return array_intersect_key($h, array_flip($linkKeys));
        }
    }
    return null;
};
$t->check('host.view: a host with a row has switch, port, link speed and VLAN', ['switch' => 'lab-sw-3', 'port' => 'Gi1/0/14', 'linkSpeed' => '100 Mbps', 'vlan' => '20'] === array_replace(array_flip($linkKeys), (array)$linkOf($open, 1)));
$t->check('host.view: a host with no VLAN has an empty vlan', ['switch' => 'lab-sw-3', 'port' => 'Gi1/0/15', 'linkSpeed' => '1000 Mbps', 'vlan' => ''] === array_replace(array_flip($linkKeys), (array)$linkOf($open, 3)));
$t->check('host.view: a host with no row reads "Not discovered" and three empty fields', ['switch' => 'Not discovered', 'port' => '', 'linkSpeed' => '', 'vlan' => ''] === $linkOf($open, 4));
$t->check('host.view: a host that heard no LLDP reads "No LLDP heard"', 'No LLDP heard' === ($linkOf($open, 5)['switch'] ?? null));
$t->check('host.view: the body has the four labels', ['switch' => 'Switch', 'port' => 'Port', 'linkSpeed' => 'Link speed', 'vlan' => 'VLAN'] === array_intersect_key($open['labels'] ?? [], array_flip($linkKeys)) && !array_key_exists('link', $open['labels'] ?? []));
$viaSettings = $withPerms(['settings.view']);
$t->check('settings.view opens it too', 'Switch' === ($viaSettings['labels']['switch'] ?? null) && 'lab-sw-3' === ($linkOf($viaSettings, 1)['switch'] ?? null));
$closed = $withPerms(['task.view']);
$t->check('task.view alone: no host carries a link field, and there is no link label', [] === array_filter($closed['speedSplit'] ?? [], function ($h) use ($linkKeys) {
    return [] !== array_intersect_key($h, array_flip($linkKeys));
}) && [] === array_intersect_key($closed['labels'] ?? [], array_flip($linkKeys)));
$t->check('without either permission the host list is unchanged', [1, 3, 4, 5] === array_column($closed['speedSplit'] ?? [], 'id'));
$t->check('the modal draws the four fields with .text(), and shows the columns only when the switch label is set', false !== strpos($common, '.text(h.switch || \'\')') && false !== strpos($common, '.text(h.port || \'\')') && false !== strpos($common, '.text(h.linkSpeed || \'\')') && false !== strpos($common, '.text(h.vlan || \'\')') && 1 === preg_match('/var showLink = !!labels\.switch;/', $common) && 1 === preg_match('/th\.task-speed-split-link\'\)\.toggle\(showLink\)/', $common) && 4 === substr_count($common, '.toggle(showLink)') - 1);

// The shared helper, with no gate and no database (#2680).
$t->check('linkFields(null) is "Not discovered" and three empty fields', ['switch' => 'Not discovered', 'port' => '', 'linkSpeed' => '', 'vlan' => ''] === \FOG\Items\HostNetworkNeighbor::linkFields(null));
$t->check('linkFields() of a full row gives the four label strings', ['switch' => 'lab-sw-3', 'port' => 'Gi1/0/14', 'linkSpeed' => '100 Mbps', 'vlan' => '20'] === \FOG\Items\HostNetworkNeighbor::linkFields($hnnRows[0]));
$t->check('FOGPageRender imports Task for formatRate()', 1 === preg_match('/^use FOG\\\\Items\\\\Task;$/m', $render));

// ---- reading the answer ------------------------------------------------------
$answer = (string)substr($render, (int)strpos($render, 'function speedSplitAnswer'));
$answer = (string)substr($answer, 0, (int)strpos($answer, 'function multicastSpeedSplitBody'));
$t->check('no speedSplit asks', 1 === preg_match('/if \(\'\' === \$speedSplit\) \{\s+return \[\'ask\', \[\]\];/', $answer));
$t->check('only keep and apply answer; anything else is refused', 1 === preg_match('/if \(!in_array\(\$speedSplit, \[\'keep\', \'apply\'\], true\)\) \{\s+throw new \\\\Exception\(/', $answer));
$t->check('keep reads no slow hosts', 1 === preg_match('/if \(\'keep\' === \$speedSplit\) \{\s+return \[\'keep\', \[\]\];/', $answer));
$t->check('apply reads slowHosts through requestParam and casts each id to int', 1 === preg_match('/\'apply\',\s+\/\/[^\n]*\n\s+array_map\(\s+\'intval\',/', $answer) && false !== strpos($answer, "FOGBase::requestParam('slowHosts', [])"));

// ---- the group deploy page -------------------------------------------------
$deploy = (string)substr($group, (int)strpos($group, 'function deployPost'));
$deploy = (string)substr($deploy, 0, (int)strpos($deploy, 'function getLoginHist'));
$t->check('deployPost reads the answer', false !== strpos($deploy, '[$speedSplit, $slowHostIDs] = self::speedSplitAnswer();'));
$t->check('deployPost passes it to createImagePackage, before the firmware first flag', 1 === preg_match('/\'splitByStorageGroup\'\s+\),\s+(?:\/\/[^\n]*\n\s+)*\$speedSplit,\s+\$slowHostIDs,\s+\$firmwareFirst,\s+\$archiveGeneration\s+\);/', $deploy));
$t->check('deployPost answers 409 for the speed split', 1 === preg_match('/catch \(MulticastSpeedSplitSuggested \$e\) \{[^}]*\$code = HTTPResponseCodes::HTTP_CONFLICT;[^}]*\$msg = self::multicastSpeedSplitBody\(\$e\);/s', $deploy));
$t->check('that catch comes before the generic one', (int)strpos($deploy, 'catch (MulticastSpeedSplitSuggested') < (int)strpos($deploy, 'catch (\Exception $e)'));

// ---- the host list deploy --------------------------------------------------
$multi = (string)substr($host, (int)strpos($host, 'function deployMultiPost'));
$multi = (string)substr($multi, 0, (int)strpos($multi, 'public function deploy()'));
$t->check('deployMultiPost reads the answer', false !== strpos($multi, '[$speedSplit, $slowHostIDs] = self::speedSplitAnswer();'));
$t->check('deployMultiPost passes it to createImagePackage, before firmware and image generation', 1 === preg_match('/\'splitByStorageGroup\'\s+\),\s+(?:\/\/[^\n]*\n\s+)*\$speedSplit,\s+\$slowHostIDs,\s+\$firmwareFirst,\s+\$generation\s+\);/', $multi));
$t->check('deployMultiPost answers 409 for the speed split', 1 === preg_match('/catch \(MulticastSpeedSplitSuggested \$e\) \{[^}]*\$code = HTTPResponseCodes::HTTP_CONFLICT;[^}]*\$msg = self::multicastSpeedSplitBody\(\$e\);/s', $multi));
$t->check('that catch comes before the generic one', (int)strpos($multi, 'catch (MulticastSpeedSplitSuggested') < (int)strpos($multi, 'catch (\Exception $e)'));
$t->check('both pages use the one builder and the one reader', 1 === substr_count($render, 'function multicastSpeedSplitBody') && 1 === substr_count($render, 'function speedSplitAnswer'));

// ---- the callers that never ask -----------------------------------------------
$t->check('Route.php does not pass $speedSplit', false === stripos($route, 'speedSplit'));
$t->check('TaskScheduler.php never passes ask', false === strpos($sched, "'ask'"));

// ---- the browser -----------------------------------------------------------
$t->check('the helper keys on a 409 with a speedSplit list', 1 === preg_match('/\$\.groupTaskSpeedSplit = function\(jqXHR, resubmit, onDismiss\) \{\s+if \(!jqXHR \|\| jqXHR\.status !== 409 \|\| !jqXHR\.responseJSON\s+\|\| !Array\.isArray\(jqXHR\.responseJSON\.speedSplit\)\) \{\s+return false;/', $common));
$t->check('host and group names go in with .text()', 1 === preg_match('/\$\(\'<td>\'\)\.text\(h\.name/', $common) && 1 === preg_match('/\.text\(h\.group/', $common));
$t->check('the rate is the server\'s text, and a failing host gets a note', 1 === preg_match('/rate = \$\(\'<td>\'\)\.text\(h\.rate/', $common) && 1 === preg_match('/if \(h\.failing\) \{\s+rate\.append\(/', $common));
$t->check('the toggle is preset from slow', false !== strpos($common, ".prop('checked', !h.slow)") && false !== strpos($common, ".prop('checked', !!h.slow)"));
$t->check('Keep one session is outline-secondary and floats start; Split is primary and floats end', 1 === preg_match('/id="task-speed-split-keep" \'\s+\+ \'class="btn btn-outline-secondary float-start"/', $common) && 1 === preg_match('/id="task-speed-split-apply" \'\s+\+ \'class="btn btn-primary float-end"/', $common));
$t->check('Keep reposts keep with no slow hosts', 1 === preg_match('/#task-speed-split-keep\', function\(\) \{\s+answered = true;\s+resubmit\(\'keep\', \[\]\);/', $common));
$t->check('Split reposts apply with the hosts left on Slow', 1 === preg_match('/#task-speed-split-apply\', function\(\) \{\s+var ids = \[\];\s+modal\.find\(\'input\.task-speed-slow:checked\'\)/', $common) && false !== strpos($common, "resubmit('apply', ids);"));
$t->check('a close with no answer calls onDismiss', 1 === preg_match('/if \(!answered && typeof onDismiss === \'function\'\) \{\s+onDismiss\(\);/', $common));
$t->check('the answer writes speedSplit and one slowHosts[] per id', false !== strpos($common, '$(\'<input type="hidden" name="speedSplit"/>\').val(choice)') && false !== strpos($common, '$(\'<input type="hidden" name="slowHosts[]"/>\').val(id)'));
$t->check('writing the answer removes only the old answer, so splitByStorageGroup stays', 1 === preg_match('/\$\.clearSpeedSplitAnswer = function\(form\) \{\s+\$\(\'input\[name="speedSplit"\],input\[name="slowHosts\[\]"\]\', form\)\.remove\(\);/', $common));

// The group deploy form.
$t->check('the group form asks after the storage group question', 1 === preg_match('/answer\(\'splitByStorageGroup\', \'1\'\);\s+send\(\);\s+\}, clearAnswers\)\) \{\s+return;\s+\}\s+(?:\/\/[^\n]*\n\s+)*if \(\$\.groupTaskSpeedSplit\(err, function\(choice, ids\) \{\s+\$\.setSpeedSplitAnswer\(\$\(groupDeployForm\), choice, ids\);\s+send\(\);\s+\}, clearAnswers\)\)/', $common));
$t->check('clearAnswers removes the speed answer too', 1 === preg_match('/var clearAnswers = function\(\) \{[^}]*input\[name="conflicts"\],input\[name="splitByStorageGroup"\][^}]*\.remove\(\);\s+\$\.clearSpeedSplitAnswer\(\$\(groupDeployForm\)\);/', $common));

// The host list.
$t->check('the host list asks after the storage group question', 1 === preg_match('/\}, clearSplit\)\) \{\s+return;\s+\}\s+(?:\/\/[^\n]*\n\s+)*if \(\$\.groupTaskSpeedSplit\(err, function\(choice, ids\) \{\s+\$\.setSpeedSplitAnswer\(form, choice, ids\);\s+send\(\);\s+\}, clearSplit\)\)/', $list));
$t->check('clearSplit removes the speed answer too', 1 === preg_match('/var clearSplit = function\(\) \{\s+\$\(\'input\[name="splitByStorageGroup"\]\', form\)\.remove\(\);\s+\$\.clearSpeedSplitAnswer\(form\);/', $list));

$t->finish();
