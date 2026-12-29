<?php
/**
 * "Pull all images" and a manual pick of the same source image, at the same
 * time, on two database connections (#3089).
 *
 * THE RISK. The pull pass and Pick on the Remote FOG Servers page can both add
 * one source image. Each looks for a link first, and then creates an image and
 * its link. With no lock between them, both find no link.
 *
 * Two child processes share the scratch database: one runs the REAL pass, one
 * the REAL pickPost(). Both ask the source for a grant, so both have found no
 * link. Then the first one goes on, and a trigger on `images` stops it inside
 * its transaction, where it holds the row of the server. Then the second one
 * goes on. The parent lets the first one end when the database says that the
 * second one waits for a row lock. Each child is the first one once.
 *
 * FOG_TEST_SERIAL: two processes wait for a row lock and for a server-wide
 * named lock (GET_LOCK); CPU load from neighbors skews the timing.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13503' php tests/remote-pull-pick-race-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote pull pick race DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$prrRole = (string)getenv('PRR_ROLE');
// Before boot, so that init.php's own default does not take the name.
$prrKeyRoot = (string)getenv('PRR_KEY_ROOT');
if ('' === $prrRole) {
    $prrKeyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-prr-key-');
    unlink($prrKeyRoot);
    mkdir($prrKeyRoot . '/secrets', 0700, true);
    file_put_contents($prrKeyRoot . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
    register_shutdown_function(static function () use ($prrKeyRoot) {
        @unlink($prrKeyRoot . '/secrets/remote.key');
        @rmdir($prrKeyRoot . '/secrets');
        @rmdir($prrKeyRoot);
    });
}
define('FOG_PKI_DIR', $prrKeyRoot);

require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

const PRR_MARKER = 'PRR-RESULT:';
const PRR_PIN = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

if ('' !== $prrRole) {
    FogTestHarness::boot('remote-pull-pick-race-child');
    $database = (string)getenv('PRR_DB');
    $pdo = efdConnect($database);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $database);
    require_once __DIR__ . '/lib/remote-pull-classes.php';
    require_once __DIR__ . '/lib/remote-server-page-classes.php';
    FogTestHarness::setStatic('FOGBase', 'ips', ['10.254.254.1']);
    // A running server knows the name of each hook event. On an empty database
    // both children write these names at the same time, and MariaDB 11.8
    // refuses that inside a transaction (error 1020, #4379).
    FogTestHarness::setStatic('HookManager', 'knownEvents', new class implements \ArrayAccess {
        #[\ReturnTypeWillChange]
        public function offsetExists($offset)
        {
            return true;
        }
        #[\ReturnTypeWillChange]
        public function offsetGet($offset)
        {
            return true;
        }
        #[\ReturnTypeWillChange]
        public function offsetSet($offset, $value)
        {
        }
        #[\ReturnTypeWillChange]
        public function offsetUnset($offset)
        {
        }
    });
    $world = new RpfWorld();
    $world->files = ['A.img' => str_repeat('a', 80)];
    $world->imageRow = [
        'name' => 'win11', 'description' => '', 'osID' => 'Linux', 'imageTypeID' => 'Single Disk',
        'imagePartitionTypeID' => 'Everything', 'format' => '0', 'compress' => '6', 'isEnabled' => '1', 'engine' => 'partclone',
    ];
    // The answer to a grant request waits for the parent.
    $mine = getenv('PRR_BARRIER') . '/' . $prrRole;
    $world->onRequest = static function (string $kind) use ($mine): void {
        if ('grant' === $kind) {
            touch($mine . '-asked');
            $end = microtime(true) + 60;
            while (!file_exists($mine . '-go') && microtime(true) < $end) {
                usleep(20000);
                clearstatcache();
            }
        }
    };
    ImagePull::$fetcher = [$world, 'handle'];
    RemotePull::$resolver = static function ($host) {
        return 'src.example.test' === $host ? ['198.51.100.7'] : [];
    };
    if ('pick' === $prrRole) {
        efdRequest('remoteserver', '', ['id' => 1, 'remoteid' => 41, 'name' => 'picked', 'path' => 'picked', 'auto' => 1]);
        try {
            (new RspPage())->pickPost();
        } catch (RspSent $sent) {
            echo PRR_MARKER . json_encode([$sent->status, $sent->body['error'] ?? '']) . "\n";
        }
        exit(0);
    }
    RpfRemote::$master = (object)['id' => 7, 'name' => 'master', 'ip' => '127.0.0.1', 'ftppath' => (string)getenv('PRR_ROOT'), 'storagegroupID' => 1];
    RpfPull::$script = dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php';
    $log = '';
    rpfPuller($log)->run([]);
    echo PRR_MARKER . json_encode([0, $log]) . "\n";
    exit(0);
}

$ctx = rpfBoot('pickrace');
$t = new FogChecks();
$pdo = $ctx['pdo'];
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$lock = 'fog_pickrace_' . getmypid();

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
    . "`ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`) VALUES ('master1', '1', 1, ?, ?, '10.254.254.1', '1', 'u', 'p')"
)->execute([$ctx['root'], $ctx['root']]);
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (5, 'All')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (5, '*')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (5, 1)');
$pdo->prepare(
    'INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsPin`, `rsTokenCipher`, `rsStorageGroupID`, `rsEnabled`, `rsPullAll`, `rsPullAllUser`) '
    . "VALUES (1, 'src', 'https://src.example.test/fog', ?, ?, 1, 1, 1, 1)"
)->execute([PRR_PIN, RemoteSecret::encrypt(RPF_API_TOKEN)]);
// Each new image waits here until the parent gives the named lock back.
$pdo->exec(
    'CREATE TRIGGER `prrWait` BEFORE INSERT ON `images` FOR EACH ROW BEGIN '
    . "DO GET_LOCK('$lock', 60); DO RELEASE_LOCK('$lock'); END"
);

/** Starts a child; answers its process, its stdout and its stderr file. */
$start = static function (string $role, string $barrier) use ($ctx, $database, $prrKeyRoot): array {
    $errors = (string)tempnam(sys_get_temp_dir(), 'fog-prr-err-');
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
        $pipes,
        dirname(__DIR__),
        [
            'PRR_ROLE' => $role, 'PRR_DB' => $database, 'PRR_ROOT' => $ctx['root'],
            'PRR_KEY_ROOT' => $prrKeyRoot, 'PRR_BARRIER' => $barrier
        ] + getenv()
    );
    return [$process, $pipes[1], $errors];
};
/** Waits for a child; answers its result, or its output when it gave none. */
$finish = static function (array $child): array {
    [$process, $out, $errors] = $child;
    $text = (string)stream_get_contents($out);
    fclose($out);
    proc_close($process);
    $text .= (string)file_get_contents($errors);
    unlink($errors);
    return 1 === preg_match('/^' . PRR_MARKER . '(.*)$/m', $text, $m) ? (array)json_decode($m[1], true) : [-1, $text];
};
/** Asks until the answer is yes, for 20 seconds at the most. */
$until = static function (callable $isTrue): bool {
    $end = microtime(true) + 20;
    while (!$isTrue()) {
        if (microtime(true) > $end) {
            return false;
        }
        // INNODB_TRX answers old rows to a client that asks more often than
        // each 100 ms.
        usleep(200000);
    }
    return true;
};
$finds = static function (string $sql) use ($pdo): callable {
    return static function () use ($pdo, $sql): bool {
        return [] !== $pdo->query($sql)->fetchAll();
    };
};
$inTrigger = "SELECT 1 FROM information_schema.PROCESSLIST WHERE DB = '$database' AND STATE = 'User lock'";
$waitsForRow = 'SELECT 1 FROM information_schema.INNODB_TRX JOIN information_schema.PROCESSLIST ON ID = trx_mysql_thread_id '
    . "WHERE DB = '$database' AND trx_state = 'LOCK WAIT' AND trx_query LIKE '%remoteServers%FOR UPDATE%'";

foreach (['pass' => 'pick', 'pick' => 'pass'] as $first => $second) {
    foreach (['images', 'imageGroupAssoc', 'remoteImages', 'remoteImageOffers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // In the scratch folder, which the fixture removes.
    $barrier = $ctx['work'] . "/$first-first";
    mkdir($barrier);
    $pdo->query("SELECT GET_LOCK('$lock', 0)")->fetchAll();
    $children = [$first => $start($first, $barrier), $second => $start($second, $barrier)];
    $t->check("$first first: both ask the source for a grant", $until(static function () use ($barrier): bool {
        clearstatcache();
        return file_exists("$barrier/pass-asked") && file_exists("$barrier/pick-asked");
    }));
    touch("$barrier/$first-go");
    $t->check("$first first: it stops in its transaction", $until($finds($inTrigger)));
    touch("$barrier/$second-go");
    $t->check("$first first: the $second waits for the row of the server", $until($finds($waitsForRow)));
    $pdo->query("SELECT RELEASE_LOCK('$lock')")->fetchAll();
    $results = array_map($finish, $children);
    $said = json_encode($results);
    $names = $pdo->query('SELECT `imageName` FROM `images`')->fetchAll(\PDO::FETCH_COLUMN);
    $links = $pdo->query(
        'SELECT `riRemoteImageID`, `imageName` FROM `remoteImages` JOIN `images` ON `imageID` = `riLocalImageID`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    $name = 'pass' === $first ? 'win11' : 'picked';
    $t->check("$first first: one image and one link, of the $first: " . json_encode([$names, $links]) . " $said", [$name] === $names
        && [41 => $name] == $links && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `remoteImages`')->fetchColumn());
    $t->check("$first first: the image counts as handled", [41 => ''] == $pdo->query(
        'SELECT `rioRemoteImageID`, `rioReason` FROM `remoteImageOffers`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR));
    $t->check("$first first: the answer to the pick: $said", 'pass' === $first
        ? [409, 'This image is picked already.'] === $results['pick']
        : 202 === $results['pick'][0]);
    $t->check("$first first: the pass ends: $said", 0 === $results['pass'][0]);
}

$t->finish();
