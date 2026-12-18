<?php
/**
 * FOGAgentReleaseSync on a storage-node install runs the node pass, not the
 * main server's passes (#2874, slice 5b, decision D7).
 *
 * THE RISK. A storage node connects as the database user fogstorage, which
 * has no INSERT on softwareCache. Before this change a node that mastered its
 * own group ran the main server's cache pass anyway: it downloaded the
 * installers from the CDN into its own store, failed to record them, and
 * pruned against its own manifests. Now a node install runs
 * SoftwareCache::mirror() only, and the main server is unchanged.
 *
 * WHAT THIS DRIVES. The real AgentReleaseSync::serviceRun() in two child
 * processes (DATABASE_USERNAME is a constant, so one process holds one
 * case): a main install ('fog') and a node install ('fogstorage'). A fake
 * database logs every statement. A subclass records whether
 * checkIfNodeMaster() was asked.
 *
 * Usage: php tests/agent-release-sync-node-install.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$mode = $argv[1] ?? '';
if ('main' !== $mode && 'node' !== $mode) {
    // The driver: run each case in its own process and check what it saw.
    $seen = [];
    foreach (['main', 'node'] as $case) {
        $proc = proc_open(
            [PHP_BINARY, __FILE__, $case],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $lines = array_filter(explode("\n", $out), function ($l) {
            return 0 === strpos($l, '{');
        });
        $seen[$case] = json_decode((string)end($lines), true);
    }
    $fails = [];
    foreach (['main', 'node'] as $case) {
        if (!is_array($seen[$case])) {
            $fails[] = "the $case child printed no result";
        }
    }
    if ([] === $fails) {
        $m = $seen['main'];
        $n = $seen['node'];
        if (!$m['masterAsked']) {
            $fails[] = 'main install: checkIfNodeMaster() was not asked';
        }
        if (!$m['softwareQuery']) {
            $fails[] = 'main install: the cache pass (qualifying()) did not run';
        }
        if ($m['idleLogged']) {
            $fails[] = 'main install: the node pass ran';
        }
        if ($n['masterAsked']) {
            $fails[] = 'node install: checkIfNodeMaster() was asked, so a node master would run the main passes';
        }
        if ($n['softwareQuery']) {
            $fails[] = 'node install: the main server\'s cache pass ran (qualifying() queried software)';
        }
        if (!$n['idleLogged']) {
            $fails[] = 'node install: the node pass did not run (its idle reason, which names FOG_SOFTWARECACHE_NODES, was not logged)';
        }
    }
    if ([] !== $fails) {
        fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
        foreach ($fails as $f) {
            fwrite(STDERR, "  - $f\n");
        }
        exit(1);
    }
    echo "ok: a node install runs the node pass only; a main install runs the main passes\n";
    exit(0);
}

define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
require __DIR__ . '/lib/fog-test-harness.php';
// A directory of its own, removed at shutdown.
$baseDir = (string)tempnam(sys_get_temp_dir(), 'fog-ars-node-install-');
unlink($baseDir);
mkdir($baseDir, 0700);
define('FOG_BASE_DIR', $baseDir);
register_shutdown_function(function () use ($baseDir) {
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($baseDir);
});

FogTestHarness::boot('agent-release-sync-node-install');
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'globalSettings')) {
        return [
            ['settingKey' => 'AGENTRELEASESYNCGLOBALENABLED', 'settingValue' => '1'],
            ['settingKey' => 'FOG_SOFTWARECACHE_NODES', 'settingValue' => '0'],
            ['settingKey' => 'FOG_STORAGENODE_MYSQLUSER', 'settingValue' => 'fogstorage'],
        ];
    }
    return null;
};

/**
 * Records the master check instead of reading the storage nodes.
 */
class NodeInstallProbeSync extends \FOG\Service\AgentReleaseSync
{
    /** @var bool */
    public static $asked = false;

    protected function checkIfNodeMaster()
    {
        self::$asked = true;
        return [];
    }
}

$sync = new NodeInstallProbeSync();
$sync->serviceRun();

$log = '';
foreach (glob(FOG_LOG_DIR . '/agentreleasesync/*') ?: [] as $f) {
    $log .= (string)file_get_contents($f);
}
$all = implode("\n", $db->log);
echo json_encode([
    'masterAsked' => NodeInstallProbeSync::$asked,
    'softwareQuery' => false !== strpos($all, 'FROM `software` WHERE'),
    'idleLogged' => false !== strpos($log, 'FOG_SOFTWARECACHE_NODES'),
]) . "\n";
// This child reports to the parent above, which decides pass or fail.
FogTestHarness::verdict(0);
