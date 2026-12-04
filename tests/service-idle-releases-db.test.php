<?php
/**
 * A FOG daemon holds no database connection while it waits for its next
 * pass (forum topic 18345).
 *
 * Every FOG server, storage nodes included, runs eleven daemons, and each
 * one connects to the main server's database. They used to keep that
 * connection for their whole life. A main server with twenty storage nodes
 * then held several hundred idle connections, past MariaDB's default
 * max_connections of 151, and the web UI and the agents were locked out.
 *
 * This drives the real FOGService::run() loop. The database is the
 * harness fake; its link() stands in for a connect by setting
 * PDODB::$_link, which is what the real PDODB::disconnect() clears.
 *
 * Usage: php tests/service-idle-releases-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('service-idle-releases-db');

use FOG\Service\FOGService;

$t = new FogChecks();

// A fake whose link() is a connect: it opens PDODB's own link.
class IdleProbeDb extends FogFakeDb
{
    public $connects = 0;
    public function link()
    {
        if (!FogTestHarness::getStatic('PDODB', '_link')) {
            $this->connects++;
            FogTestHarness::setStatic('PDODB', '_link', $this->pdo);
        }
        return $this->pdo;
    }
}

class IdleProbeStop extends \Exception
{
}

// One-second passes. serviceRun() and waitUntilDue() record whether a link
// is open; the loop itself, waitDbReady() and the release are the real ones.
class IdleProbe extends FOGService
{
    public static $sleeptime = 'FOG_IDLE_PROBE_SLEEP';
    public static $sleepdefault = 1;
    public static $zzz = 1;
    public static $log = '';
    public $atPass = [];
    public $whileIdle = [];
    public $keepTransfer = false;
    public function serviceRun()
    {
        $this->atPass[] = (bool)FogTestHarness::getStatic('PDODB', '_link');
        if (count($this->atPass) > 3) {
            throw new IdleProbeStop();
        }
        // A replicator's live transfer, which waitUntilDue() reaps.
        $this->procRef = $this->keepTransfer ? ['transfer'] : [];
    }
    protected function waitUntilDue($nextrun)
    {
        $this->whileIdle[] = (bool)FogTestHarness::getStatic('PDODB', '_link');
        usleep(200000);
    }
    public function getBanner()
    {
    }
    public function waitInterfaceReady()
    {
    }
}

$run = function ($keepTransfer) {
    $db = new IdleProbeDb();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    FogTestHarness::setStatic('PDODB', '_link', null);
    IdleProbe::$log = sys_get_temp_dir() . '/fog-idle-probe-' . getmypid() . '.log';
    $probe = new IdleProbe();
    $probe->keepTransfer = $keepTransfer;
    try {
        $probe->run();
    } catch (IdleProbeStop $e) {
        // four passes ran
    }
    @unlink(IdleProbe::$log);
    return [$probe, $db];
};

list($probe, $db) = $run(false);
$t->check('four passes ran', 4 === count($probe->atPass));
$t->check(
    'every pass starts with an open database link',
    [true, true, true, true] === $probe->atPass
);
$t->check(
    'the daemon waited between passes',
    count($probe->whileIdle) >= 3
);
$t->check(
    'no link is held while the daemon waits',
    !in_array(true, $probe->whileIdle, true)
);
$t->check('it reconnects once per pass', 4 === $db->connects);

// A live transfer is reaped from the wait, and the reaping can query, so
// the link stays.
list($probe) = $run(true);
$t->check(
    'the link is kept while a transfer is live',
    $probe->whileIdle && !in_array(false, $probe->whileIdle, true)
);

// The transfer ends during the wait: the real waitUntilDue() reaps it, and
// the link goes then, not at the end of the next pass.
class ReapProbe extends FOGService
{
    public static $sleeptime = 'FOG_IDLE_PROBE_SLEEP';
    public static $sleepdefault = 1;
    public static $zzz = 1;
    public static $log = '';
    public $connectsAtPass = [];
    public function serviceRun()
    {
        $this->connectsAtPass[] = self::$DB->connects;
        if (count($this->connectsAtPass) > 1) {
            throw new IdleProbeStop();
        }
        $this->procRef = ['transfer'];
    }
    public function doHousekeeping()
    {
        // The transfer finished and was reaped.
        $this->procRef = [];
    }
    public function getBanner()
    {
    }
    public function waitInterfaceReady()
    {
    }
}
$db = new IdleProbeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
FogTestHarness::setStatic('PDODB', '_link', null);
ReapProbe::$log = sys_get_temp_dir() . '/fog-reap-probe-' . getmypid() . '.log';
$reap = new ReapProbe();
try {
    $reap->run();
} catch (IdleProbeStop $e) {
    // two passes ran
}
@unlink(ReapProbe::$log);
$t->check(
    'the link is released once the last transfer is reaped',
    [1, 2] === $reap->connectsAtPass
);

$t->finish();
