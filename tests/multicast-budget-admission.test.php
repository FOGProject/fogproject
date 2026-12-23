<?php
/**
 * Bandwidth admission of a new multicast session (#2471).
 *
 * A node has a bandwidth budget: its Imaging Bandwidth Budget field, or the
 * link speed status/bandwidth.php reports. With FOG_MULTICAST_BUDGET_ADMISSION
 * on, a new session starts only when the node's running sessions leave room
 * for its predicted rate. Otherwise it waits, and the next pass checks it
 * again. Pinned:
 *
 *   - fog_link_speed_mbps() against a fake sysfs tree;
 *   - every bandwidth.php answer holds `speed`;
 *   - admit() on the issue's example, its four start cases, and lowerHeld;
 *   - admissionOrder() sorts by session id;
 *   - the service loop's admission block, by source: inside the setting's
 *     branch, after the deploy policy, before $KnownTasks[] and startTask(),
 *     continue on a false answer, $heldNodes set and passed;
 *   - no new --max-bitrate anywhere;
 *   - StorageNode::imagingBudgetMbps() with a stub request object: a good
 *     answer, https then http, 401, bad JSON, no speed key, IPv6, the field,
 *     and the cache (300 s for a speed, 60 s for a 0, keyed by node and dev);
 *   - HostImagingRate::predictedRateMbps() on stubbed rate rows;
 *   - the node page: a budget below 0 is refused, 0 and 500 save (a php-cgi
 *     child, because the save path reads filter_input(INPUT_POST)), and the
 *     edit form shows the field.
 *
 * DB-free: the harness fake database answers every statement.
 *
 * Usage: php tests/multicast-budget-admission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\HostImagingRate;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Service\MulticastManager;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

$root = dirname(__DIR__);
$web = $root . '/packages/web';

// --- php-cgi child: one storagenodeGeneralPost() -----------------------------

if (isset($_GET['nodecase'])) {
    FogTestHarness::boot('mc-budget-node-child');
    FogTestHarness::fakeDb();
    $admin = (new User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    // The CSRF gate is not what is under test: send the session's token.
    $_SERVER['HTTP_X_CSRF_TOKEN'] = \FOG\Auth\CSRF::token();
    // The node "does not answer", so no SSH login is tried.
    FogTestHarness::setStatic(
        'FOGBase',
        'FOGURLRequests',
        new class {
            public function isAvailable()
            {
                return [false];
            }
        }
    );
    $node = (new StorageNode())
        ->set('id', 5)
        ->set('name', 'node1')
        ->set('imagingBudget', 77);
    $page = (new \ReflectionClass(\FOG\Pages\StorageNodeManagement::class))
        ->newInstanceWithoutConstructor();
    $prop = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $node);
    try {
        $page->storagenodeGeneralPost();
        echo "\nNODE OK " . var_export($node->get('imagingBudget'), true) . "\n";
    } catch (\Throwable $e) {
        echo "\nNODE ERR " . $e->getMessage() . "\n";
    }
    exit(0);
}

/**
 * Runs storagenodeGeneralPost() in a php-cgi child with a form body.
 *
 * @param string $body the form-encoded body
 *
 * @return string the child's NODE line, or its output when there is none
 */
function nodeChild($body)
{
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'nodecase=1',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'mba-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (0 === strpos($line, 'NODE ')) {
            return $line;
        }
    }
    return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
}

FogTestHarness::boot('mc-budget');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

// --- fog_link_speed_mbps() ---------------------------------------------------

require_once $web . '/status/linkspeed.inc.php';
$sys = sys_get_temp_dir() . '/fog-linkspeed-' . getmypid();
foreach (['eth0' => "1000\n", 'eth1' => "-1\n", 'eth2' => "0\n", 'eth3' => null] as $dev => $speed) {
    @mkdir("$sys/$dev", 0700, true);
    if (null !== $speed) {
        file_put_contents("$sys/$dev/speed", $speed);
    }
}
register_shutdown_function(function () use ($sys) {
    foreach (glob("$sys/*/speed") ?: [] as $f) {
        unlink($f);
    }
    foreach (glob("$sys/*") ?: [] as $d) {
        rmdir($d);
    }
    @rmdir($sys);
});
$t->check('fog_link_speed_mbps(): the speed from the tree', 1000 === fog_link_speed_mbps('eth0', $sys));
$t->check('fog_link_speed_mbps(): -1 (unknown) is 0', 0 === fog_link_speed_mbps('eth1', $sys));
$t->check('fog_link_speed_mbps(): 0 is 0', 0 === fog_link_speed_mbps('eth2', $sys));
$t->check('fog_link_speed_mbps(): no speed file is 0', 0 === fog_link_speed_mbps('eth3', $sys));
$t->check('fog_link_speed_mbps(): no interface is 0', 0 === fog_link_speed_mbps('nope', $sys));
$t->check('fog_link_speed_mbps(): only the last part of $dev is used', 1000 === fog_link_speed_mbps('../../x/eth0', $sys));

// --- bandwidth.php: every answer has speed -------------------------------------

$bw = (string)file_get_contents($web . '/status/bandwidth.php');
preg_match_all('/\$ret = \[(.*?)\];/s', $bw, $rets);
$encodes = substr_count($bw, 'json_encode($ret)');
$withSpeed = count(array_filter($rets[1], function ($body) {
    return 1 === preg_match("/'speed' => /", $body);
}));
$t->check("bandwidth.php: each of the $encodes answers is an array with speed (arrays: " . count($rets[1]) . ", with speed: $withSpeed)", $encodes > 0 && count($rets[1]) === $encodes && $withSpeed === $encodes);
$t->check('bandwidth.php: the Unknown answer has speed 0', 1 === preg_match("/'dev' => 'Unknown',.*?'speed' => 0,/s", $bw));
$t->check('bandwidth.php: the normal answer has speed from fog_link_speed_mbps($dev)', false !== strpos($bw, "'speed' => fog_link_speed_mbps(\$dev)"));
$t->check('bandwidth.php: requires linkspeed.inc.php', false !== strpos($bw, "require_once __DIR__ . '/linkspeed.inc.php';"));

// --- admit() -------------------------------------------------------------------

// The issue's example: budget 1000, A runs at 528, B arrives at 440, C at 264.
$t->check('admit(): B fits beside A (528 + 440 <= 1000)', true === MulticastManager::admit(1000, 440.0, [528.0], false));
$t->check('admit(): pass 1, C waits (528 + 440 + 264 > 1000)', false === MulticastManager::admit(1000, 264.0, [528.0, 440.0], false));
$t->check('admit(): pass 2, A finished, C starts (440 + 264 <= 1000)', true === MulticastManager::admit(1000, 264.0, [440.0], false));
$t->check('admit(): an unknown budget starts', true === MulticastManager::admit(0, 900.0, [900.0], false) && true === MulticastManager::admit(-1, 900.0, [900.0], false));
$t->check('admit(): no history (demand 0) starts', true === MulticastManager::admit(1000, 0.0, [990.0], false));
$t->check('admit(): nothing running starts, even over the budget', true === MulticastManager::admit(100, 900.0, [], false));
$t->check('admit(): an exact fit starts', true === MulticastManager::admit(1000, 500.0, [500.0], false));
$t->check('admit(): a lower held session holds it, though the budget has room', false === MulticastManager::admit(1000, 10.0, [10.0], true) && false === MulticastManager::admit(0, 0.0, [], true));

// --- admissionOrder() ------------------------------------------------------------

/**
 * A task with only an id, for admissionOrder().
 *
 * @param int $id the session id
 *
 * @return object
 */
function fakeTask($id)
{
    return new class($id) {
        private $_id;
        public function __construct($id)
        {
            $this->_id = $id;
        }
        public function getID()
        {
            return $this->_id;
        }
    };
}
$ordered = MulticastManager::admissionOrder([fakeTask(12), fakeTask(3), fakeTask(7)]);
$t->check('admissionOrder(): ascending session id', [3, 7, 12] === array_map(function ($x) {
    return $x->getID();
}, $ordered));

// --- the service loop, by source ----------------------------------------------------

$loop = FogTestHarness::liftMethod($web . '/src/Service/MulticastManager.php', '_serviceLoop');
$t->check('_serviceLoop() was found', '' !== $loop);

/**
 * The text of the brace block that opens at $open (the offset of its '{').
 *
 * @param string $src  the source
 * @param int    $open the offset of '{'
 *
 * @return string the block, braces included; '' when it does not close
 */
function braceBlock($src, $open)
{
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; $i++) {
        if ('{' === $src[$i]) {
            $depth++;
        } elseif ('}' === $src[$i]) {
            $depth--;
            if (0 === $depth) {
                return substr($src, $open, $i - $open + 1);
            }
        }
    }
    return '';
}

$t->check('the loop reads the setting into $budgetOn', 1 === preg_match("/\\\$budgetOn = \\(int\\)self::getSetting\\(\\s*'FOG_MULTICAST_BUDGET_ADMISSION'\\s*\\) > 0;/", $loop));
$t->check('the loop calls admit() exactly once', 1 === substr_count($loop, 'self::admit('));
// A session whose image path is missing sends nothing, so no budget holds it.
$branchAt = strpos($loop, 'if ($budgetOn && !$imageGone) {');
$branch = false === $branchAt ? '' : braceBlock($loop, $branchAt + strlen('if ($budgetOn && !$imageGone) '));
$t->check('admit() is called only inside if ($budgetOn && !$imageGone) { ... }', '' !== $branch && 1 === substr_count($branch, 'self::admit('));
$policyAt = strpos($loop, '$this->_deployPolicyRefusal(');
$knownAt = strpos($loop, '$KnownTasks[] = $curTask;');
$startAt = strpos($loop, '$curTask->startTask()');
$admitAt = strpos($loop, 'self::admit(');
$t->check('order: _deployPolicyRefusal() < the budget branch < $KnownTasks[] = $curTask; < startTask()', false !== $policyAt && false !== $branchAt && false !== $knownAt && false !== $startAt && $policyAt < $branchAt && $branchAt < $admitAt && $admitAt < $knownAt && $knownAt < $startAt);
// The false arm: from "if (!self::admit(" to its block.
$falseAt = strpos($branch, 'if (!self::admit(');
$falseOpen = false === $falseAt ? false : strpos($branch, ') {', $falseAt);
$falseArm = false === $falseOpen ? '' : braceBlock($branch, $falseOpen + 2);
$t->check('a false answer sets $heldNodes[...] and ends with continue', '' !== $falseArm && 1 === preg_match('/\$heldNodes\[\$nodeID\] = true;/', $falseArm) && 1 === preg_match('/continue;\s*\}$/', $falseArm));
$t->check('a false answer is not added to $KnownTasks', '' !== $falseArm && false === strpos($falseArm, '$KnownTasks'));
$t->check('admit() gets isset($heldNodes[$nodeID]) as $lowerHeld', 1 === preg_match('/self::admit\(\s*\$budget,\s*\$demand,\s*\$running,\s*isset\(\$heldNodes\[\$nodeID\]\)\s*\)/', $branch));
$t->check('the false arm logs the waiting line once', '' !== $falseArm && false !== strpos($falseArm, 'self::_noteOnce(') && 1 === preg_match("/_\\(\\s*'Waiting for bandwidth on '\\s*\\. 'this node: budget %1\\\$d '/", $falseArm));
$t->check('a session that starts forgets its waiting note', false !== strpos($branch, "self::_forgetNote(\n                                    \$this->_budgetNoted,"));
$t->check('the budget is the node model\'s, for the sender\'s interface', 1 === preg_match('/\(new StorageNode\(\$nodeID\)\)\s*->imagingBudgetMbps\(\s*\(string\)\$curTask->getInterface\(\)\s*\)/', $branch));
$t->check('the loop walks self::admissionOrder($allTasks)', false !== strpos($loop, 'foreach (self::admissionOrder($allTasks) as $curTask) {'));
$resetAt = strpos($loop, '$heldNodes = [];');
$nodesAt = strpos($loop, 'foreach ($this->_senderNodes() as $StorageNode)');
$t->check('$heldNodes is reset on each pass, before the node loop', false !== $resetAt && false !== $nodesAt && $resetAt < $nodesAt && $resetAt > strpos($loop, 'while (true) {'));

// No per-session cap: the --max-bitrate count is the base's (1 in
// MulticastTask.php, the existing node bitrate; 0 in MulticastManager.php).
$t->check('no new --max-bitrate in MulticastTask.php', 1 === substr_count((string)file_get_contents($web . '/src/Service/MulticastTask.php'), 'max-bitrate'));
$t->check('no --max-bitrate in MulticastManager.php', 0 === substr_count((string)file_get_contents($web . '/src/Service/MulticastManager.php'), 'max-bitrate'));
$t->check('no --max-bitrate in StorageNode.php', 0 === substr_count((string)file_get_contents($web . '/src/Items/StorageNode.php'), 'max-bitrate'));

// --- StorageNode::imagingBudgetMbps() ------------------------------------------------

/**
 * The stub's state: the answers to give, in order, and the calls seen.
 */
class BudgetStubState
{
    /** @var array<int, string> */
    public $answers = [];
    /** @var array<int, array<string, mixed>> */
    public $calls = [];
}
$stub = new BudgetStubState();
// By name, through the harness: the test tree defines stub StorageNode
// classes, and static analysis takes one of them for the real class.
FogTestHarness::setStatic(StorageNode::class, 'urlRequestsFactory', function () use ($stub) {
    return new class($stub) {
        private $_s;
        public function __construct($s)
        {
            $this->_s = $s;
        }
        public function process($url, $method = 'GET', $data = null, $json = false, $auth = false, $cb = false, $file = false, $timeout = false)
        {
            $this->_s->calls[] = ['url' => $url, 'auth' => $auth, 'timeout' => $timeout, 'method' => $method];
            return [array_shift($this->_s->answers) ?? ''];
        }
    };
});
$clock = 1000000;
FogTestHarness::setStatic(StorageNode::class, 'now', function () use (&$clock) {
    return $clock;
});
/**
 * A node with an id and an address, built with no database read.
 *
 * @param int $id     the node id
 * @param int $budget the Imaging Bandwidth Budget
 *
 * @return mixed The real StorageNode. Not typed: static analysis takes a
 *               test tree stub of that name for it.
 */
function budgetNode($id, $budget = 0)
{
    return (new StorageNode())
        ->set('id', $id)
        ->set('ip', '10.0.0.5')
        ->set('imagingBudget', $budget);
}
$reset = function (array $answers) use ($stub) {
    $stub->answers = $answers;
    $stub->calls = [];
    FogTestHarness::setStatic(StorageNode::class, '_budgetCache', []);
};
$good = '{"dev":"eth0","rx":1,"tx":2,"speed":1000}';

$reset([$good]);
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check("a good answer gives its speed (got $got)", 1000 === $got);
$t->check('one fetch, https first, of bandwidth.php?dev=eth0', 1 === count($stub->calls) && 'https://10.0.0.5/fog/status/bandwidth.php?dev=eth0' === $stub->calls[0]['url']);
$t->check('the fetch is a GET with a 5 second timeout and no credentials', 'GET' === ($stub->calls[0]['method'] ?? null) && 5 === ($stub->calls[0]['timeout'] ?? null) && false === ($stub->calls[0]['auth'] ?? null));
// The cache outlives the model: a second instance with the same id.
$clock += 299;
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check('another instance of node 7 within 300 s reads the cache', 1000 === $got && 1 === count($stub->calls));
$stub->answers = ['{"speed":2500}'];
$got = budgetNode(8)->imagingBudgetMbps('eth0');
$t->check('another node id is its own key', 2500 === $got && 2 === count($stub->calls));
$stub->answers = ['{"speed":100}'];
$got = budgetNode(7)->imagingBudgetMbps('eth1');
$t->check('another dev is its own key', 100 === $got && 3 === count($stub->calls) && false !== strpos($stub->calls[2]['url'], 'dev=eth1'));
$clock += 2;
$stub->answers = ['{"speed":10000}'];
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check('after 300 s the speed is fetched again', 10000 === $got && 4 === count($stub->calls));

$clock = 2000000;
$reset(['', $good]);
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check('a failed https fetch retries over http', 1000 === $got && 2 === count($stub->calls) && 0 === strpos($stub->calls[1]['url'], 'http://10.0.0.5/fog/status/bandwidth.php?dev=eth0'));

$reset(['Unauthorized', 'Unauthorized']);
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check("a 401 body gives 0 (got $got)", 0 === $got && 2 === count($stub->calls));
// A 0 is cached for 60 s.
$clock += 59;
$stub->answers = [$good];
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check('a 0 is cached for 60 s', 0 === $got && 2 === count($stub->calls));
$clock += 2;
$got = budgetNode(7)->imagingBudgetMbps('eth0');
$t->check('after 60 s a 0 is fetched again', 1000 === $got && 3 === count($stub->calls));

$reset(['{not json', '{"speed":']);
$t->check('bad JSON gives 0', 0 === budgetNode(7)->imagingBudgetMbps('eth0'));
$reset(['{"dev":"eth0","rx":0,"tx":0}', '{"dev":"eth0","rx":0,"tx":0}']);
$t->check('an old node with no speed key gives 0', 0 === budgetNode(7)->imagingBudgetMbps('eth0'));
$reset(['{"dev":"Unknown","rx":0,"tx":0,"speed":0}']);
$t->check('speed 0 gives 0, with no retry', 0 === budgetNode(7)->imagingBudgetMbps('eth0') && 1 === count($stub->calls));

$reset([$good]);
$t->check('an IPv6 $dev gives 0 with no fetch', 0 === budgetNode(7)->imagingBudgetMbps('fd00::5') && 0 === count($stub->calls));
FogTestHarness::setStatic(StorageNode::class, '_budgetCache', ['7|fd00::5' => ['speed' => 999, 'until' => PHP_INT_MAX]]);
$t->check('an IPv6 $dev never reads the cache', 0 === budgetNode(7)->imagingBudgetMbps('fd00::5'));
$reset([$good]);
$t->check('an IPv4 address as $dev is not a plain name', 0 === budgetNode(7)->imagingBudgetMbps('10.0.0.5/24') && 0 === count($stub->calls));
$reset([$good]);
$t->check('a budget field above 0 wins, with no fetch', 500 === budgetNode(7, 500)->imagingBudgetMbps('eth0') && 0 === count($stub->calls));
FogTestHarness::setStatic(StorageNode::class, 'urlRequestsFactory', null);
FogTestHarness::setStatic(StorageNode::class, 'now', null);

// --- HostImagingRate::predictedRateMbps() ---------------------------------------------

// host => [unicast rates in bytes/min, link Mb/s]. 1 is link-bound on a 1000
// link (6 GB/min = 800 Mbit/s >= 0.7 * 1000); 2 is disk-bound on a 10000 link
// (800 Mbit/s < 7000); 3 has no row.
$rateRows = [
    1 => [[6e9, 6e9, 6e9], 1000],
    2 => [[6e9], 10000],
];
$db->responder = function ($sql, $params) use (&$rateRows) {
    if (false === strpos($sql, '`hostImagingRates`')) {
        return null;
    }
    preg_match('/IN \(([0-9,]+)\)/', $sql, $m);
    $want = array_map('intval', explode(',', $m[1] ?? ''));
    $rows = [];
    $id = 1;
    foreach ($rateRows as $host => $spec) {
        if (!in_array($host, $want, true)) {
            continue;
        }
        foreach ($spec[0] as $rate) {
            $rows[] = [
                'hirHostID' => $host, 'hirTaskID' => $id, 'hirRateBytes' => $rate,
                'hirLinkMbps' => $spec[1], 'hirTaskTypeID' => 1,
                'hirMulticastSessionID' => null, 'hirRecordedAt' => '2026-12-01 00:00:0' . $id++,
            ];
        }
    }
    return $rows;
};
$linkBound = 6e9 * 8 / 60 / 1e6 * HostImagingRate::MULTICAST_EFFICIENCY;
$diskBound = 6e9 * 8 / 60 / 1e6 * HostImagingRate::DISK_BOUND_EFFICIENCY;
$near = function ($a, $b) {
    return abs($a - $b) < 1e-6;
};
$got = HostImagingRate::predictedRateMbps([1]);
$t->check("link-bound: median * 8 / 60 / 1e6 * MULTICAST_EFFICIENCY (got $got, want $linkBound)", $near($got, $linkBound));
$got = HostImagingRate::predictedRateMbps([2]);
$t->check("disk-bound: times DISK_BOUND_EFFICIENCY (got $got, want $diskBound)", $near($got, $diskBound));
$got = HostImagingRate::predictedRateMbps([1, 2, 3]);
$t->check("the minimum over the hosts with history (got $got)", $near($got, $diskBound));
$t->check('no history is 0.0', 0.0 === HostImagingRate::predictedRateMbps([3]) && 0.0 === HostImagingRate::predictedRateMbps([]));
// The rate in bytes per second is Mbit/s * 1e6 / 8.
$t->check('predictSeconds() agrees: 60 + S / rate', HostImagingRate::predictSeconds([1], 1073741824) === (int)round(60 + 1073741824 / ($linkBound * 1e6 / 8)));
$db->responder = null;

// --- the node page ---------------------------------------------------------------------

$form = FogTestHarness::liftMethod($web . '/src/Pages/StorageNodeManagement.php', 'storagenodeGeneral');
$add = FogTestHarness::liftMethod($web . '/src/Pages/StorageNodeManagement.php', '_addFields');
foreach (['edit' => $form, 'create' => $add] as $which => $src) {
    $src = (string)$src;
    $bwAt = strpos($src, "_('Replication Bandwidth')");
    $budgetAt = strpos($src, "_('Imaging Bandwidth Budget (Mbit/s)')");
    $t->check("$which page shows the budget after Replication Bandwidth", false !== $bwAt && false !== $budgetAt && $bwAt < $budgetAt && false !== strpos($src, "'imagingBudget',\n                \$imagingBudget,"));
}

$bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if ('' === $bin) {
    FogTestHarness::failIfCiLacksCgi('storagenodeGeneralPost() cannot be driven');
    echo "SKIP: no php-cgi binary; the node save path is not driven\n";
} else {
    $base = 'storagenode=node1&ip=10.0.0.5&user=fog&pass=x&path=%2Fimages%2F';
    $line = nodeChild($base . '&imagingBudget=-1');
    $t->check("a budget below 0 is refused (got: $line)", 'NODE ERR Imaging bandwidth budget must be 0 or more' === $line);
    $line = nodeChild($base . '&imagingBudget=0');
    $t->check("a budget of 0 saves (got: $line)", 'NODE OK 0' === $line);
    $line = nodeChild($base . '&imagingBudget=500');
    $t->check("a budget of 500 saves (got: $line)", 'NODE OK 500' === $line);
    $line = nodeChild($base . '&imagingBudget=abc');
    $t->check("a budget that is not a number is refused (got: $line)", 'NODE ERR Imaging bandwidth budget must be 0 or more' === $line);
}

$t->finish();
