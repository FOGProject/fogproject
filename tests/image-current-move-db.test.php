<?php
/**
 * A move of an image to another storage pool of its node (#3128, ADR 0072):
 * the request, each row of the state tables, a stop after each write, cancel
 * and retry.
 *
 * The database is a real one, the pools are folders on the local disk, and the
 * copy is made by the real bin/fog-image-move.php. tests/fog-image-move.test.php
 * and tests/image-current-move-sftp-db.test.php cover the SSH part.
 *
 * The rule above all: no old folder is renamed or deleted unless the new one was
 * checked in that same step and is right.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-current-move-db.test.php
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP current image move: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-move-rig.php';

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Net\FOGSSH;
use FOG\Net\NetworkScopes;
use FOG\Service\NodeWrites;
use FOG\Util\ImageEngineChange;
use FOG\Util\ImageMoveJob;
use FOG\Util\StoragePaths;
use FOG\Util\StorePlaces;

// Real mounts need root in a namespace of its own. This file runs again there.
$isInside = 'inside' === ($argv[1] ?? '');
$r = new IejRig($isInside ? 'currentmovebind' : 'currentmove');
$m = new MoveRig($r);
$t = new FogChecks();

/** The process is dead: nothing after it runs, not even a statement. */
final class MoveKill extends \Error
{
}

/** Counts each write of a job, and ends the process after one of them. */
final class MoveWrites
{
    /** @var int the write to die after, 0 for none */
    public static $last = 0;
    /** @var string[] */
    public static $done = [];
    /** @var bool */
    public static $isDead = false;

    public static function live(int $last = 0): void
    {
        self::$last = $last;
        self::$done = [];
        self::$isDead = false;
    }

    /**
     * @phpstan-impure
     */
    public static function isDead(): bool
    {
        return self::$isDead;
    }

    public static function look(): void
    {
        if (self::$isDead) {
            throw new MoveKill('dead');
        }
    }

    public static function wrote(string $what): void
    {
        self::$done[] = $what;
        if (count(self::$done) === self::$last) {
            self::$isDead = true;
        }
        self::look();
    }
}

/** The statements of the job. A lock goes with its connection. */
class MoveStatement extends \PDOStatement
{
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $isLock = false !== strpos($this->queryString, '_LOCK(');
        $isLock || MoveWrites::look();
        $done = parent::execute($params);
        if (!$isLock && preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\s+\S*\s*`?(\w+)/i', $this->queryString, $match)) {
            MoveWrites::wrote($match[1] . ' ' . $match[2]);
        }
        return $done;
    }
}

/** SFTP against folders. The program is the real one, run on this machine. */
class CurrentMoveTestSsh extends IejSsh
{
    /** @var bool */
    public static $hasProgram = true;
    /** @var string|null what `status` says. Null: the real answer */
    public static $status;
    /** @var bool `status` gives no answer */
    public static $isSilent = false;
    /** @var bool a start does nothing: the copy was stopped at once */
    public static $isStopped = false;
    /** @var string a path whose filesystem is another one */
    public static $otherDisk = '';
    /** @var bool */
    public static $hasMount = false;
    /** @var string refused, or lost for a rename with no answer */
    public static $rename = '';
    /** @var callable|null runs once after a rename */
    public static $onRename;
    /** @var callable|null runs once at the look for mounts, the last one before a rename */
    public static $onMounts;
    /** @var callable|null runs once before a rename */
    public static $beforeRename;
    /** @var callable|null runs once before a start of the program */
    public static $beforeStart;
    /** @var callable|null runs once before a sync */
    public static $beforeSync;
    /** @var string[]|null the mount points of the node besides /. Null: the real ones */
    public static $mounts = [];
    /** @var string[] an SFTP path that is a mount of its own, so no link leads to another one */
    public static $ownPaths = [];
    /** @var string same: two folders are one; silent: no answer */
    public static $same = '';
    /** @var string fails, or leaves: it also leaves its folder */
    public static $probe = '';
    /** @var string an SFTP call that fails: lstat or mkdir */
    public static $sftp = '';
    /** @var int the writes that were tried on the new disk */
    public static $probes = 0;
    /** @var bool */
    public static $isSyncLost = false;
    /** @var string[] the renames that were done */
    public static $renames = [];
    /** @var string[] the calls of the program */
    public static $calls = [];
    /** @var int */
    private static $_tries = 0;

    /** The renames that were asked for, also the refused ones.
     *
     * @phpstan-impure
     */
    public static function tries(): int
    {
        return self::$_tries;
    }

    public static function fresh(): void
    {
        self::reset();
        self::$hasProgram = true;
        self::$status = self::$onRename = self::$onMounts = self::$beforeRename = self::$beforeStart = self::$beforeSync = null;
        self::$isSilent = self::$isStopped = self::$hasMount = self::$isSyncLost = false;
        self::$otherDisk = self::$rename = self::$same = self::$probe = self::$sftp = '';
        self::$renames = self::$calls = self::$mounts = self::$ownPaths = [];
        self::$probes = 0;
        WidSsh::$fail = '';
    }

    /**
     * @phpstan-impure
     */
    public static function probes(): int
    {
        return self::$probes;
    }

    /**
     * Runs a function of a test once.
     *
     * @param-out null $run
     */
    private static function _once(?callable &$run): void
    {
        [$now, $run] = [$run, null];
        null === $now || $now();
    }

    /**
     * The paths that were deleted.
     *
     * @phpstan-impure
     */
    public static function deleted(): array
    {
        return self::$deletes;
    }

    private function _run(string $verb, string $token = ''): string
    {
        self::$calls[] = $verb;
        $home = dirname(self::$home) . '/home';
        exec('HOME=' . escapeshellarg($home) . ' ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(dirname(__DIR__) . '/bin/fog-image-move.php') . " $verb $token 2>&1", $out);
        return implode("\n", $out);
    }

    /** @var string a folder beside home */
    public static $home = '';

    public function hasMoveProgram(): bool
    {
        return self::$hasProgram && false !== strpos($this->_run('version'), 'fog-image-move 1');
    }

    public function startMove(string $token): void
    {
        self::_once(self::$beforeStart);
        if (!self::$isStopped) {
            $this->_run('run', $token);
        } else {
            self::$calls[] = 'run';
        }
        MoveWrites::wrote('start');
    }

    public function moveStatus(string $token): ?string
    {
        MoveWrites::look();
        if (self::$isSilent) {
            return null;
        }
        return self::$status ?? (preg_match('/^fog-image-move 1 (\w+)$/m', $this->_run('status', $token), $match) ? $match[1] : null);
    }

    public function stopMove(string $token): void
    {
        $this->_run('stop', $token);
    }

    public function readSmallFile(string $path, int $maxBytes): ?string
    {
        MoveWrites::look();
        return is_file($path) && filesize($path) <= $maxBytes ? (string)file_get_contents($path) : null;
    }

    public function currentMoveFilesystem(string $one, string $other): bool
    {
        return is_dir($one) && is_dir($other) && !in_array(self::$otherDisk, [$one, $other], true);
    }

    public function assertCurrentMoveMounts(string $root, string $folder): void
    {
        self::_once(self::$onMounts);
        if (self::$hasMount) {
            throw new \RuntimeException('a mount');
        }
        parent::assertCurrentMoveMounts($root, $folder);
    }

    public function isSameFolder(string $one, string $other): bool
    {
        MoveWrites::look();
        if ('silent' === self::$same) {
            throw new \RuntimeException('no answer about the folders');
        }
        clearstatcache();
        return 'same' === self::$same || fileinode($one) === fileinode($other);
    }

    public function assertCurrentMoveWrites(string $folder): void
    {
        MoveWrites::look();
        ++self::$probes;
        if ('' !== self::$probe) {
            // A try that was killed can leave its folder.
            'leaves' === self::$probe && mkdir($folder);
            throw new \RuntimeException('no write');
        }
        if ((!is_dir($folder) && !mkdir($folder)) || !rmdir($folder)) {
            throw new \RuntimeException("no probe at $folder");
        }
        MoveWrites::wrote('probe');
    }

    public function syncCurrentMove(string ...$folders): void
    {
        MoveWrites::look();
        self::_once(self::$beforeSync);
        clearstatcache();
        foreach ($folders as $folder) {
            if (!is_dir($folder)) {
                throw new \RuntimeException("no folder to sync: $folder");
            }
        }
        if (self::$isSyncLost) {
            throw new \RuntimeException('no answer to the sync');
        }
    }

    public function __call($func, $args)
    {
        MoveWrites::look();
        if ('sftp_' . self::$sftp === $func) {
            return false;
        }
        if ('sftp_realpath' === $func) {
            return '.' === $args[0] ? dirname(self::$home) . '/home'
                : (in_array($args[0], self::$ownPaths, true) ? $args[0] : realpath($args[0]));
        }
        if ('sftp_rename' === $func) {
            ++self::$_tries;
            self::_once(self::$beforeRename);
            if ('refused' === self::$rename) {
                return false;
            }
            if ('lost' === self::$rename) {
                self::$fault['lstat'] = self::$fault['list'] = [$args[0], dirname($args[0])];
                return false;
            }
        }
        $done = parent::__call($func, $args);
        if ('sftp_rename' === $func && $done) {
            self::$renames[] = basename($args[0]) . ' > ' . basename($args[1]);
            self::_once(self::$onRename);
        }
        if ($done && in_array($func, ['sftp_rename', 'sftp_mkdir', 'sftp_rmdir'], true)) {
            MoveWrites::wrote($func);
        }
        return $done;
    }

    public function sftpUrl($path)
    {
        MoveWrites::look();
        if ('/proc/self/mountinfo' === $path && null !== self::$mounts) {
            $table = dirname(self::$home) . '/mountinfo';
            $lines = array_map(static function (string $mount): string {
                return '1 0 0:1 / ' . strtr($mount, [' ' => '\040']) . " rw - ext4 /dev/x rw\n";
            }, array_merge(['/'], self::$mounts));
            file_put_contents($table, implode('', $lines));
            return $table;
        }
        return parent::sftpUrl($path);
    }

    public function delete($path)
    {
        MoveWrites::look();
        $done = parent::delete($path);
        MoveWrites::wrote('delete');
        return $done;
    }
}
CurrentMoveTestSsh::$home = $r->root . '/x';

/** A new world, with a job in a state. '' for no job. */
$at = static function (string $state, string $path = 'win11') use ($m): void {
    MoveWrites::live();
    CurrentMoveTestSsh::fresh();
    IejProbe::$silent = [];
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CurrentMoveTestSsh());
    '' === $state ? $m->seed($path) : $m->at($state);
    CurrentMoveTestSsh::$renames = CurrentMoveTestSsh::$calls = CurrentMoveTestSsh::$deletes = [];
};
/** The four answers about the new folder. */
$make = [
    'right' => static function (): void {
    },
    'changed' => static function () use ($m): void {
        is_dir($m->to . '/win11') || mkdir($m->to . '/win11');
        file_put_contents($m->to . '/win11/d1p1.img', 'A newer capture');
    },
    'missing' => static function () use ($m): void {
        widRemove($m->to . '/win11');
    },
    'empty' => static function () use ($m): void {
        widRemove($m->to . '/win11');
        mkdir($m->to . '/win11');
    },
    'a link' => static function () use ($m): void {
        if (is_dir($m->to . '/win11')) {
            rename($m->to . '/win11', $m->to . '/away');
        } else {
            mkdir($m->to . '/away');
        }
        symlink($m->to . '/away', $m->to . '/win11');
    },
    'unmounted' => static function () use ($m): void {
        $m->mounted(['to' => ['marks' => 'no']]);
    },
    'silent' => static function () use ($m): void {
        $m->mounted(null);
    },
    'no session' => static function (): void {
        CurrentMoveTestSsh::$fault['login'] = ['10.0.0.1'];
    }
];
$ask = static function (callable $call): string {
    try {
        $call();
        return '';
    } catch (\Exception $error) {
        return $error->getCode() . ' ' . $error->getMessage();
    }
};
$request = static function (): void {
    ImageMoveJob::request(1, 1, MoveRig::TO);
};
$old = $m->from . '/win11';
$new = $m->to . '/win11';

// ==== The only copy, seen twice through a mount.
if ($isInside) {
    foreach ([0, 1] as $isStarted) {
        $at('retiring');
        $r->sql("UPDATE imageMoveJobs SET imjDeleting = $isStarted");
        CurrentMoveTestSsh::$mounts = null;
        $aside = $m->aside('old');
        widRemove($new);
        mkdir($new);
        exec('mount --bind ' . escapeshellarg($aside) . ' ' . escapeshellarg($new) . ' 2>&1', $lines, $code);
        $isMade = 0 === $code && MoveRig::isWhole($new);
        $m->pass();
        $t->check("retiring, delete started $isStarted: a bind mount of the old files at the image path keeps them: " . $m->reason(), $isMade
            && 'retiring' === $m->state() && MoveRig::isWhole($aside) && [] === CurrentMoveTestSsh::$deletes
            && false !== strpos($m->reason(), $new) && false !== strpos($m->reason(), "$aside can be the only copy. Do not delete it."));
        exec('umount ' . escapeshellarg($new));
    }
    $t->finish();
    exit(0);
}
exec('unshare -rm true 2>&1', $lines, $code);
if (0 === $code) {
    $lines = [];
    exec('unshare -rm ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' inside 2>&1', $lines, $code);
    $t->check('with real mounts: ' . implode(' / ', $lines), 0 === $code);
} else {
    echo 'SKIP a real bind mount: no namespace here (', implode(' ', $lines), ")\n";
    $t->check('CI allows unshare', 'true' !== getenv('CI'));
}

// ==== Who may ask, and what a request refuses.
$at('');
NodeWrites::useForTest(null, true);
$t->check('a storage node cannot make a database job', false !== strpos($ask($request), 'main server'));
NodeWrites::useForTest(null, false);
foreach (['image.view', 'storagenode.view'] as $permission) {
    $r->may($permission);
    $t->check("$permission alone cannot start a move", '' !== $ask($request) && '' === $m->state());
}
$r->may('*');
$sql = $r->step('sql');
$refusals = [
    'the current pool' => [static function (): void {
    }, 'Choose a pool other than', static function (): void {
        ImageMoveJob::request(1, 1, MoveRig::FROM);
    }],
    'a pool that is not there' => [static function (): void {
    }, 'does not have the storage pool', static function (): void {
        ImageMoveJob::request(1, 1, 999);
    }],
    'an external node' => [$sql("UPDATE nfsGroupMembers SET ngmIsExternal = '1' WHERE ngmID = 1"), 'external storage node'],
    'a sync item in the image folder' => [$sql("INSERT INTO syncPaths (spName, spPath) VALUES ('Drivers', 'win11/drivers')"), 'overlaps the sync item Drivers'],
    'a node of another group' => [static function (): void {
    }, 'does not use this storage node', static function (): void {
        ImageMoveJob::request(1, 5, MoveRig::TO);
    }],
    'no UUID of the new pool' => [$sql('UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = 52'), 'Run the FOG installer on this storage node first.'],
    'no UUID of the old pool' => [$sql('UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = 51'), 'Run the FOG installer on this storage node first.'],
    'a new pool that is not mounted' => [$make['unmounted'], 'is not ready'],
    'a new pool that is off' => [$sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 52'), 'is not ready'],
    'an old pool that is not mounted' => [static function () use ($m): void {
        $m->mounted(['from' => ['marks' => 'no']]);
    }, '.mntcheck'],
    'an old pool with another disk' => [static function () use ($m): void {
        $m->mounted(['from' => ['mount' => 'UUID="cccc" TARGET="/" FSTYPE="xfs"']]);
    }, 'another disk'],
    'a node that says nothing' => [$make['silent'], 'is not ready'],
    'a node with no session' => [$make['no session'], 'could not be reached'],
    'a queued task on another node' => [$sql("INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSMemberID) VALUES ('t', 1, 1, 1, 1, 3)"), 'active task'],
    'too little space' => [static function () use ($m): void {
        $m->mounted(['to' => ['size' => '9000000000 1000 1073741824']]);
    }, 'enough free space'],
    'the minimum of the pool' => [$sql('UPDATE storageNodePaths SET snpMinFree = 7500000000 WHERE snpID = 52'), 'enough free space'],
    'an unknown space' => [static function () use ($m): void {
        $m->mounted(['to' => ['size' => null]]);
    }, ''],
    'no program on the node' => [static function (): void {
        CurrentMoveTestSsh::$hasProgram = false;
    }, 'Run the FOG installer on this storage node first.'],
    'no old folder' => [static function () use ($old): void {
        widRemove($old);
    }, 'has no files'],
    'an old folder with no file' => [static function () use ($old): void {
        widRemove($old);
        mkdir("$old/empty", 0755, true);
    }, 'has no files'],
    'an old folder that cannot be read' => [static function () use ($old): void {
        CurrentMoveTestSsh::$fault['list'] = ["$old/metadata"];
    }, 'cannot be read'],
    'a link in the old folder' => [static function () use ($old): void {
        symlink('/etc/passwd', "$old/d1p2.img");
    }, 'a name that FOG cannot move'],
    'a name with a new line' => [static function () use ($old): void {
        touch("$old/a\nb");
    }, 'a name that FOG cannot move'],
    'a name that is not UTF-8' => [static function () use ($old): void {
        touch("$old/r\xe9\xff");
    }, 'a name that FOG cannot move'],
    'a folder at the target' => [static function () use ($new): void {
        mkdir($new);
    }, "Something is at $new"],
    'a link at the target' => [static function () use ($new): void {
        symlink('/nowhere', $new);
    }, "Something is at $new"],
    'no ID of this server' => [static function () use ($r): void {
        $r->setting(['FOG_UUID' => '']);
    }, 'has no ID'],
    'a file in place of .chunks' => [static function () use ($m): void {
        touch($m->to . '/.chunks');
    }, 'is a link or is not a folder'],
    'a link in place of .chunks' => [static function () use ($m): void {
        mkdir($m->from . '/other');
        symlink($m->from . '/other', $m->from . '/.chunks');
    }, 'is a link or is not a folder'],
    'an image folder on another filesystem' => [static function () use ($old): void {
        CurrentMoveTestSsh::$otherDisk = $old;
    }, 'not on one filesystem'],
    'a move folder on another filesystem' => [static function () use ($m): void {
        CurrentMoveTestSsh::$otherDisk = $m->to . '/.chunks/fog-one-1/move';
    }, 'not on one filesystem'],
    'a mount in the folder' => [static function (): void {
        CurrentMoveTestSsh::$hasMount = true;
    }, 'a mount'],
    'an image folder that another image uses' => [$sql("UPDATE images SET imagePath = 'win11/in' WHERE imageID = 2"), 'Another image uses the folder']
];
foreach (['queued', 'copying', 'staged'] as $state) {
    $refusals["another image that is $state on this node"] = [
        $sql("INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjState, imjStateAt, imjPlan, imjCreated, imjUpdated)"
            . " VALUES (2, 1, '$state', NOW(), '{}', NOW(), NOW())"),
        'moves another image now'
    ];
}
foreach ($refusals as $what => $case) {
    $at('');
    $case[0]();
    $before = MoveRig::tree($old);
    $said = $ask($case[2] ?? $request);
    $t->check("refused with 409, no fence and no row: $what: $said", 0 === strpos($said, '409 ')
        && ('' === $case[1] || false !== strpos($said, $case[1])) && '' === $m->state() && !$m->isFenced()
        && $before === MoveRig::tree($old) && [] === CurrentMoveTestSsh::$renames && [] === CurrentMoveTestSsh::$deletes
        && '' === $m->audit());
}
$at('');
$r->sql("INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjState, imjStateAt, imjPlan, imjCreated, imjUpdated)"
    . " VALUES (2, 1, 'switched', NOW(), '{}', NOW(), NOW())");
$t->check('another image after its switch does not refuse', '' === $ask($request) && 'queued' === $m->state());
$at('');
$r->sql("CREATE TRIGGER no_audit BEFORE INSERT ON auditLog FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'");
$ask($request);
$t->check('a request with no audit row leaves no fence and no row', '' === $m->state() && !$m->isFenced());
$r->sql('DROP TRIGGER no_audit');

// ==== A whole move, and what is refused in each state.
$at('');
$r->sql("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaPathID, iaState, iaProtected) VALUES (1, 3, 1, 51, 'archived', 1)");
$r->sql('INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpDefault)'
    . " VALUES (53, 2, '{$r->root}/n2', '{$r->root}/n2', 'dddd-4444', 1)");
$r->sql('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 2, 53)');
$request();
$served = static function (int $nodeID = 1): string {
    try {
        return (string)StoragePaths::placement(new Image(1), new StorageNode($nodeID))['ftppath'];
    } catch (\RuntimeException $error) {
        return '';
    }
};
$t->check('the request fences this node only', 'queued' === $m->state() && $m->isFenced() && '' === $served() && '' !== $served(2));
$guards = static function (string $state) use ($t, $ask, $request): void {
    $image = new Image(1);
    $path = $ask(static function () use ($image): void {
        $image->set('path', 'elsewhere')->save();
    });
    $codes = array_column(ImageEngineChange::databaseRefusals(new Image(1)), 'code');
    $t->check("$state: a delete, a new path, an engine change and a second move are refused", MoveRig::isDeleteRefused()
        && 'win11' === (new Image(1))->get('path') && in_array('moving', $codes, true) && 0 === strpos($ask($request), '409'));
    foreach ([MoveRig::FROM, MoveRig::TO] as $pool) {
        $said = $ask(static function () use ($pool): void {
            StoragePaths::changePool(1, $pool, ['enabled' => false]);
        });
        $t->check("$state: pool $pool cannot be turned off: $said", 0 === strpos($said, '409') && false !== strpos($said, 'image move'));
        $said = $ask(static function () use ($pool): void {
            ImageMoveJob::assertPoolNotMoving(1, $pool, true);
        });
        $t->check("$state: pool $pool cannot be removed", 0 === strpos($said, '409'));
    }
};
$guards('queued');
$t->check('a new job waits for earlier writes', 'queued' === $m->pass(false));
$t->check('then it is stored as copying before the first start', 'copying' === $m->pass() && !in_array('run', CurrentMoveTestSsh::$calls, true));
$m->pass();
$t->check('one look starts the copy once', 1 === array_count_values(CurrentMoveTestSsh::$calls)['run'] && 'copying' === $m->state()
    && '1' === (string)$r->one('SELECT imjStarts FROM imageMoveJobs'));
$copy = $m->aside('new');
$t->check('the copy is in the private folder, with the times of its files', MoveRig::isWhole($copy) && 1700000000 === filemtime("$copy/d1p1.img")
    && !file_exists($new));
$t->check('the next look stores staged', 'staged' === $m->pass());
$guards('staged');
$t->check('the switch', 'switched' === $m->pass() && ['win11' => true] === [basename($new) => MoveRig::isWhole($new)] && MoveRig::isWhole($old)
    && 52 === $m->pool() && !$m->isFenced() && $m->to === $served());
$t->check('a copy that matches every hash stays Verified', 'verified' === $r->one('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1'));
$guards('switched');
$t->check('the old folder stays for two minutes', 'switched' === $m->pass(false) && MoveRig::isWhole($old));
$t->check('then it gets its private name: ' . $m->reason(), 'retiring' === $m->pass() && !file_exists($old) && MoveRig::isWhole($m->aside('old')));
$guards('retiring');
$aside = $m->aside('old');
$t->check('the next look deletes it, and the job is gone', '' === $m->pass() && !file_exists($aside) && MoveRig::isWhole($new));
$t->check('the private folders and the job folder are gone', !file_exists(dirname($aside)) && !file_exists($m->to . '/.chunks/fog-one-1/move')
    && [] === glob($r->root . '/home/.fog-image-move/*'));
$t->check('only the private folder was deleted: ' . implode(', ', CurrentMoveTestSsh::$deletes), $aside === CurrentMoveTestSsh::$deletes[0]
    && 2 === count(CurrentMoveTestSsh::$deletes));
$t->check('one audit row for the request and one for the end', ['image.move.requested', 'image.move.completed']
    === $r->db->query("SELECT alType FROM auditLog WHERE alType LIKE 'image.move.%' ORDER BY alID")->fetchAll(\PDO::FETCH_COLUMN));
$t->check('the archived generation and the other node keep their pools', 51 === (int)$r->one('SELECT iaPathID FROM imageArchive')
    && 53 === StoragePaths::assignedPool(1, 2));
$t->check('after the move everything is free again', !MoveRig::isDeleteRefused() && '' === $ask(static function (): void {
    ImageMoveJob::assertPoolNotMoving(1, MoveRig::FROM, true);
}));

// ==== The check state after the switch.
foreach ([
    'extra' => [static function () use ($old): void {
        file_put_contents("$old/extra", 'x');
    }, 'pending'],
    'none' => [$sql('DELETE FROM imageManifestFiles WHERE imfImageID = 1'), 'pending'],
    'full, not verified before' => [$sql("UPDATE imageVerifications SET ivState = 'corrupt'"), 'pending'],
    'extra with Image Verify off' => [static function () use ($r, $old): void {
        file_put_contents("$old/extra", 'x');
        $r->setting(['IMAGEVERIFYGLOBALENABLED' => '0']);
    }, 'notverified'],
    'extra with the image off' => [static function () use ($r, $old): void {
        file_put_contents("$old/extra", 'x');
        $r->sql('UPDATE images SET imageEnabled = 0 WHERE imageID = 1');
    }, 'notverified']
] as $what => $case) {
    $at('');
    $case[0]();
    $request();
    $m->until('switched');
    $got = (string)$r->one('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1');
    $t->check("the check state with $what: $got", 'switched' === $m->state() && $case[1] === $got);
}

// ==== queued
$at('queued');
file_put_contents("$old/late", 'written after the request');
$t->check('queued: a late file is in the new list', $m->until('switched') && is_file("$new/late"));
foreach (['unmounted', 'silent', 'no session'] as $answer) {
    $at('queued');
    $make[$answer]();
    $t->check("queued: $answer waits", 'queued' === $m->pass() && '' !== $m->reason());
}
$at('queued');
$r->sql('UPDATE images SET imageGeneration = 5 WHERE imageID = 1');
$t->check('queued: a new generation fails', 'failed' === $m->pass() && false !== strpos($m->reason(), 'A new capture came in. Retry the move.') && !$m->isFenced());

// ==== copying
$at('copying');
CurrentMoveTestSsh::$isSilent = true;
$t->check('copying: no answer waits', 'copying' === $m->pass() && !in_array('run', CurrentMoveTestSsh::$calls, true) && $m->isFenced());
CurrentMoveTestSsh::$isSilent = false;
CurrentMoveTestSsh::$status = 'running';
$t->check('copying: a copy that runs waits, with no second start', 'copying' === $m->pass() && !in_array('run', CurrentMoveTestSsh::$calls, true));
CurrentMoveTestSsh::$status = null;
CurrentMoveTestSsh::$isStopped = true;
for ($i = 0; $i < 3; ++$i) {
    $m->pass();
}
$t->check('copying: three starts that are stopped still wait', 'copying' === $m->state() && 3 === array_count_values(CurrentMoveTestSsh::$calls)['run']);
$t->check('copying: ...and the next look fails: ' . $m->reason(), 'failed' === $m->pass() && !$m->isFenced()
    && 'The copy was stopped three times before it ended.' === $m->reason() && 51 === $m->pool() && MoveRig::isWhole($old));
$results = [
    'failed' => ['state' => 'failed', 'reason' => 'read'],
    'failed at the second read' => ['state' => 'failed', 'reason' => 'reread'],
    'mismatch' => ['manifest' => 'mismatch'],
    'of another token' => ['token' => str_repeat('a', 32)],
    'with an unknown state' => ['state' => "x' OR 1"],
    'with an unknown word' => ['manifest' => '<b>full</b>'],
    'with an unknown reason' => ['state' => 'failed', 'reason' => '<script>'],
    'above 4096 bytes' => ['more' => str_repeat('x', 4096)],
    'that is no JSON' => null
];
foreach ($results as $what => $change) {
    $at('copying');
    $m->pass();
    $token = substr(basename($m->aside('new')), 0, 32);
    $file = $r->root . "/home/.fog-image-move/$token/result.json";
    file_put_contents($file, null === $change ? '{' : json_encode($change + json_decode((string)file_get_contents($file), true)));
    $m->pass();
    $t->check("copying: a result $what fails, and no value of it is shown: " . $m->reason(), 'failed' === $m->state() && !$m->isFenced()
        && false === strpos($m->reason(), '<') && MoveRig::isWhole($old)
        && ('mismatch' !== $what || 'The files do not match the check that Image Verify recorded. Run Verify Image.' === $m->reason())
        && ('failed' !== $what || false !== strpos($m->reason(), 'the disk of the old storage pool'))
        && ('failed at the second read' !== $what || 'The storage node could not read the copy again. Check the disk of the new storage pool.' === $m->reason()));
    $short = json_decode((string)$r->one('SELECT imjPlan FROM imageMoveJobs'), true)['short'];
    $t->check("copying: a result $what: only a text about a disk is short for others: $short", (0 === strpos($what, 'failed') ? 'The storage pool cannot be used now.' : $m->reason()) === $short);
}

// ==== staged
$rows = [
    'a new generation' => [$sql('UPDATE images SET imageGeneration = 5 WHERE imageID = 1'), 'failed', 'A new capture came in. Retry the move.'],
    'a new path' => [$sql("UPDATE images SET imagePath = 'x' WHERE imageID = 1"), 'failed', ''],
    'another engine' => [$sql("UPDATE images SET imageEngine = 'wim' WHERE imageID = 1"), 'failed', ''],
    'a changed pool path' => [$sql("UPDATE storageNodePaths SET snpFtpPath = '/x' WHERE snpID = 52"), 'failed', ''],
    'a deploy on this node' => [$sql("INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSMemberID) VALUES ('t', 1, 3, 1, 1, 1)"), 'staged', 'FOG waits until it ends'],
    'a deploy on another node' => [$sql("INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSMemberID) VALUES ('t', 1, 3, 1, 1, 2)"), 'switched', ''],
    'a multicast that this node sends' => [$sql("INSERT INTO multicastSessions (msName, msImage, msState, msSenderNode) VALUES ('m', 1, 3, 1)"), 'staged', 'FOG waits until it ends'],
    'a changed old folder' => [static function () use ($old): void {
        file_put_contents("$old/d1.mbr", 'other');
    }, 'failed', 'changed during the copy'],
    'a copy with another time' => [static function () use ($m): void {
        touch($m->aside('new') . '/d1.mbr', 5);
    }, 'failed', 'does not have the same files'],
    'a missing copy' => [static function () use ($m): void {
        widRemove($m->aside('new'));
    }, 'failed', 'The copy is not there'],
    'a folder at the target' => [static function () use ($new): void {
        mkdir($new);
    }, 'failed', $new],
    'a refused rename' => [static function (): void {
        CurrentMoveTestSsh::$rename = 'refused';
    }, 'failed', 'refused'],
    'a rename with no answer' => [static function (): void {
        CurrentMoveTestSsh::$rename = 'lost';
    }, 'staged', ''],
    'a sync with no answer' => [static function (): void {
        CurrentMoveTestSsh::$isSyncLost = true;
    }, 'staged', ''],
    'a mount in the folder' => [static function (): void {
        CurrentMoveTestSsh::$hasMount = true;
    }, 'staged', 'a mount'],
    'a new pool that is not mounted' => [$make['unmounted'], 'staged', '.mntcheck'],
    'a node that says nothing' => [$make['silent'], 'staged', 'gives no answer'],
    'a node with no session' => [$make['no session'], 'staged', 'could not be reached'],
    'a copy that runs again' => [static function (): void {
        CurrentMoveTestSsh::$status = 'running';
    }, 'staged', 'still runs'],
    'a node that does not say whether the copy runs' => [static function (): void {
        CurrentMoveTestSsh::$isSilent = true;
    }, 'staged', 'does not say whether it runs'],
    'a job folder that is gone' => [static function () use ($r): void {
        widRemove($r->root . '/home/.fog-image-move');
    }, 'switched', '']
];
foreach ($rows as $what => list($do, $state, $text)) {
    $at('staged');
    $do();
    $before = MoveRig::tree($old);
    $m->pass();
    $isFailed = 'failed' === $state;
    $t->check("staged: $what gives $state: " . $m->state() . ' ' . $m->reason(), $state === $m->state() && $before === MoveRig::tree($old)
        && ('switched' === $state || 51 === $m->pool()) && ('staged' === $state) === $m->isFenced()
        && ('' === $text || false !== strpos($m->reason(), $text)) && [] === CurrentMoveTestSsh::$deletes
        && $isFailed === (0 === strpos($m->audit(), 'image.move.failed')));
}
$at('staged');
CurrentMoveTestSsh::$onRename = static function () use ($new): void {
    file_put_contents("$new/d1.mbr", 'bad');
};
$m->pass();
$t->check('staged: a copy that changes at the rename does not switch', 'failed' === $m->state() && 51 === $m->pool() && MoveRig::isWhole($old)
    && false !== strpos($m->reason(), "$new. FOG does not use this folder. Delete it by hand before you retry the move."));
// Case 1 of Placix: a lasting failure after the rename and before the commit.
$at('staged');
CurrentMoveTestSsh::$onRename = static function () use ($r): void {
    $r->sql('UPDATE images SET imageGeneration = 5 WHERE imageID = 1');
};
$m->pass();
$t->check('case 1: a lasting failure after the rename ends in failed, and the old copy is in use: ' . $m->reason(), 'failed' === $m->state()
    && 51 === $m->pool() && $m->from === $served() && MoveRig::isWhole($old) && false !== strpos($m->reason(), $new));
$m->pass();
$t->check('case 1: ...and FOG never deletes the folder at the image path of the new pool', MoveRig::isWhole($new));
$at('staged');
$r->sql("CREATE TRIGGER no_switch BEFORE UPDATE ON imageMoveJobs FOR EACH ROW
    BEGIN IF NEW.imjState = 'switched' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF; END");
$m->pass();
$t->check('staged: a switch that cannot be stored rolls back the pool and the check state', 'staged' === $m->state() && 51 === $m->pool() && $m->isFenced()
    && 'verified' === $r->one('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1'));
$r->sql('DROP TRIGGER no_switch');
$t->check('staged: ...and the next look finds the done rename', 'switched' === $m->pass() && 1 === count(CurrentMoveTestSsh::$renames));

// ==== No old folder goes while the new one is not right: each state with each answer.
$isOldKept = static function () use ($m, $old): bool {
    return MoveRig::isWhole($old) || MoveRig::isWhole($m->from . '/kept') || [] !== array_filter(
        glob($m->from . '/.chunks/fog-one-1/move/*-old') ?: [],
        [MoveRig::class, 'isWhole']
    );
};
foreach (['queued', 'copying', 'staged', 'failed', 'switched', 'retiring'] as $state) {
    foreach ($make as $answer => $do) {
        $at($state);
        $do();
        $isAside = 'retiring' === $state;
        for ($i = 0; $i < 3; ++$i) {
            $before = $m->state();
            $m->pass();
            if ('right' === $answer && in_array($m->state(), ['switched', 'retiring', ''], true)) {
                break;
            }
        }
        $isDeleted = !$isOldKept();
        $t->check("$state, the new folder is $answer: the old files " . ($isDeleted ? 'went' : 'stay') . ', now ' . $m->state(), 'right' === $answer
            ? $isAside === $isDeleted
            // Before the switch a missing folder is the usual thing: the move goes on.
            : ('missing' === $answer && !in_array($state, ['switched', 'retiring'], true) && (!$isDeleted || $m->isRecordedWhole()))
                || (!$isDeleted && (in_array($state, ['switched', 'retiring'], true)
                    // Changed ends the job, all others wait.
                    ? ('changed' === $answer ? '' === $m->state() && 0 === strpos($m->audit(), 'image.move.kept') && false !== strpos($m->audit(), $isAside ? '-old' : $old)
                        : $state === $m->state() && '' !== $m->reason())
                    : 52 !== $m->pool())));
        // Before the switch the old copy is the recorded one. After it, an old
        // copy goes only when the new one is right, so then that one is whole.
        $t->check("$state, the new folder is $answer: a whole copy is there", 52 !== $m->pool()
            ? MoveRig::isWhole($old) && $m->isRecordedWhole()
            : $isOldKept() || $m->isRecordedWhole());
        if (in_array($answer, ['unmounted', 'silent', 'no session'], true)) {
            $t->check("$state: no answer ($answer) never makes a job failed", $state === $m->state()
                || ('copying' === $state && 'staged' === $m->state()));
        }
        if (in_array($state, ['switched', 'retiring'], true) && in_array($answer, ['missing', 'empty', 'a link'], true)) {
            $t->check("$state, $answer: the text says that the old folder can be the only copy", false !== strpos($m->reason(), 'can be the only copy. Do not delete it.')
                && false !== strpos($m->reason(), $isAside ? $m->aside('old') : $old));
        }
    }
}
// The look for a user of the old folder takes minutes. A change in that time.
$late = $make + ['an old folder with a new file' => static function () use ($old): void {
    file_put_contents("$old/late", 'x');
}];
foreach (array_diff_key($late, ['right' => 1, 'silent' => 1, 'no session' => 1]) as $answer => $do) {
    $at('switched');
    CurrentMoveTestSsh::$onMounts = $do;
    $m->pass();
    $t->check("switched, and during the check the new folder is $answer: no rename: " . $m->reason(), null === CurrentMoveTestSsh::$onMounts
        && ($isOldKept() || is_file("$old/late")) && [] === CurrentMoveTestSsh::$renames && 'switched' === $m->state());
}
// The new folder changes in the last moment before the old one goes.
$at('retiring');
IejStatement::arm($r->link, 'SELECT *, TIMESTAMPDIFF', 1, static function () use ($make): void {
    $make['missing']();
});
$m->pass();
$t->check('retiring: a new folder that goes away before the look keeps the old one', IejStatement::disarm() && $isOldKept() && 'retiring' === $m->state());
$r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);

// ==== switched: who else can need the old folder.
$kept = [
    'a changed old folder' => [static function () use ($old): void {
        file_put_contents("$old/late", 'x');
    }, true, 'The old files changed'],
    'an old folder with a new folder in it' => [static function () use ($old): void {
        mkdir("$old/late");
    }, true, 'The old files changed'],
    'an old folder with a new link in it' => [static function () use ($old): void {
        symlink('/srv/snapins', "$old/late");
    }, true, 'The old files changed'],
    'an old folder that is a link' => [static function () use ($old, $m): void {
        rename($old, $m->from . '/kept');
        symlink($m->from . '/kept', $old);
    }, true, 'The old files changed'],
    'the folder of another FOG server' => [static function () use ($m): void {
        mkdir($m->from . '/.chunks/fog-two');
    }, true, 'Another FOG server'],
    'an owner on another machine' => [static function () use ($m): void {
        file_put_contents($m->from . '/.chunks/fog-one-1/owner', "one-1 other-machine host2\n");
    }, true, 'Another FOG server'],
    'a refused rename' => [static function (): void {
        CurrentMoveTestSsh::$rename = 'refused';
    }, false, null],
    'a second node record with this folder' => [static function () use ($r, $m): void {
        $r->db->prepare("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.1', ngmRootPath = ?, ngmFTPPath = ? WHERE ngmID = 2")->execute([$m->from, $m->from]);
        $r->sql('DELETE FROM imageStorePlaces WHERE ispNodeID = 2');
        StorePlaces::store(2, $m->from, md5($m->from));
    }, false, 'or FOG cannot tell'],
    'a node with no store on record' => [$sql('DELETE FROM imageStorePlaces WHERE ispNodeID = 2'), false, 'or FOG cannot tell'],
    'another image with this folder' => [$sql("UPDATE images SET imagePath = 'win11' WHERE imageID = 2"), false, "Another image uses the folder $old"],
    'the old pool on record again' => [$sql('UPDATE imageOnNode SET ionPathID = 51 WHERE ionImageID = 1 AND ionNodeID = 1'), false, 'changed after the move'],
    'something at the private name' => [static function () use ($m): void {
        mkdir($m->aside('old'));
    }, false, 'Something is at'],
    'a mount in the folder' => [static function (): void {
        CurrentMoveTestSsh::$hasMount = true;
    }, false, 'a mount'],
    'an old pool that is not mounted' => [static function () use ($m): void {
        $m->mounted(['from' => ['marks' => 'no']]);
    }, false, '.mntcheck'],
    'an old pool with another disk' => [static function () use ($m): void {
        $m->mounted(['from' => ['mount' => 'UUID="cccc" TARGET="/" FSTYPE="xfs"']]);
    }, false, 'another disk'],
    'a rename with no answer' => [static function (): void {
        CurrentMoveTestSsh::$rename = 'lost';
    }, false, null]
];
foreach ($kept as $what => list($do, $isEnd, $text)) {
    $at('switched');
    $do();
    $before = MoveRig::tree($old);
    $m->pass();
    $said = $isEnd ? $m->audit() : $m->reason();
    $t->check("switched: $what keeps the old files, and " . ($isEnd ? 'ends' : 'waits') . ": $said", $before === MoveRig::tree($old) && MoveRig::isWhole($new)
        && [] === CurrentMoveTestSsh::$renames && [] === array_filter(CurrentMoveTestSsh::$deletes)
        && ($isEnd ? '' === $m->state() && 0 === strpos($said, 'image.move.kept') && false !== strpos($said, $old)
            : (null === $text ? 'retiring' : 'switched') === $m->state() && '' !== $said)
        && (null === $text || false !== strpos($said, $text)));
}
$at('switched');
$r->sql("UPDATE images SET imagePath = 'win11' WHERE imageID = 2");
$m->pass();
$m->pass();
$t->check('switched: the reason names no other image, and the log of the service names it once', false === strpos($m->reason(), 'secret-image')
    && 1 === substr_count((string)file_get_contents($r->log), 'secret-image'));
// The texts of the look name other images, folders and nodes.
$general = "Another image uses the folder $old, or FOG cannot tell whether it does.";
foreach ([
    'a store that cannot be read' => [static function () use ($r): void {
        $r->sql("UPDATE images SET imagePath = 'secretdept/win11' WHERE imageID = 2", 'DELETE FROM imageStorePlaces WHERE ispNodeID = 2');
        mkdir($r->root . '/n2/secretdept/win11', 0755, true);
        CurrentMoveTestSsh::$fault['login'] = ['10.0.0.2'];
    }, 'storage node'],
    'an entry of Recently Deleted that cannot be read' => [static function () use ($r): void {
        $r->sql("INSERT INTO deletedObjects (doType, doObjectID, doName, doDeletedAt, doSnapshot) VALUES ('image', 77, 'secretdept', NOW(), 'x')");
    }, 'The copy of secretdept in Recently Deleted cannot be read']
] as $what => list($do, $logged)) {
    $at('switched');
    file_put_contents($r->log, '');
    $do();
    $m->pass();
    $m->pass();
    $log = (string)file_get_contents($r->log);
    $t->check("switched: $what: the page has the general text: " . $m->reason(), $general === $m->reason() && 'switched' === $m->state() && MoveRig::isWhole($old));
    $t->check("switched: $what: the log has the text itself, once: $log", 1 === substr_count($log, 'Move of image 1') - substr_count($log, 'The move waits')
        && false !== strpos($log, $logged));
    $r->sql('DELETE FROM deletedObjects');
}
$at('switched');
CurrentMoveTestSsh::$onMounts = static function (): void {
    throw new \Exception('a text about secretdept');
};
$m->pass();
$t->check('switched: an exception that is not of the move is for the log only: ' . $m->reason(), false === strpos($m->reason(), 'secretdept')
    && false !== strpos($m->reason(), 'FOGFileDeleter') && false !== strpos((string)file_get_contents($r->log), 'a text about secretdept'));

// ==== switched: a refused rename waits. Five in a row keep the old files.
/** Looks until the node refused the rename once more, or the job is gone. */
$refuse = static function () use ($m): void {
    $tries = CurrentMoveTestSsh::tries();
    for ($i = 0; $i < 4 && $tries === CurrentMoveTestSsh::tries() && '' !== $m->state(); ++$i) {
        $m->pass();
    }
};
$at('switched');
CurrentMoveTestSsh::$rename = 'refused';
$tries = CurrentMoveTestSsh::tries();
for ($i = 1; $i < 5; ++$i) {
    $refuse();
    $t->check("refused rename $i: the move waits: " . $m->reason(), 'retiring' === $m->state() && 'The storage node refused to put the old folder aside.' === $m->reason()
        && $i === CurrentMoveTestSsh::tries() - $tries && MoveRig::isWhole($old) && MoveRig::isWhole($new));
}
$refuse();
$t->check('refused rename 5: the old files stay, and the job ends: ' . $m->audit(), '' === $m->state() && 5 === CurrentMoveTestSsh::tries() - $tries
    && 0 === strpos($m->audit(), 'image.move.kept') && false !== strpos($m->audit(), "refused to put the old folder aside. The old files stay in $old")
    && MoveRig::isWhole($old) && MoveRig::isWhole($new) && !array_filter(CurrentMoveTestSsh::deleted()));
$at('switched');
CurrentMoveTestSsh::$rename = 'refused';
for ($i = 1; $i < 5; ++$i) {
    $refuse();
}
CurrentMoveTestSsh::$rename = '';
$t->check('four refused renames, then a good one: the move ends', $m->until('') && 0 === strpos($m->audit(), 'image.move.completed') && MoveRig::isWhole($new) && !file_exists($old));
$at('switched');
CurrentMoveTestSsh::$rename = 'refused';
$refuse();
CurrentMoveTestSsh::$rename = '';
$make['changed']();
$m->pass();
$m->pass();
$t->check('after a refused rename, each check of the new folder runs again: ' . $m->audit(), '' === $m->state() && 0 === strpos($m->audit(), 'image.move.kept') && MoveRig::isWhole($old));

$at('switched');
widRemove($old);
$t->check('switched: an old folder that is gone ends the job', '' === $m->pass() && 0 === strpos($m->audit(), 'image.move.completed') && MoveRig::isWhole($new));

// ==== retiring
$at('retiring');
rename($m->aside('old'), $old);
$t->check('retiring: a stop before the rename goes back to switched', 'switched' === $m->pass() && MoveRig::isWhole($old));
$at('retiring');
widRemove($m->aside('old'));
$t->check('retiring: both are gone, and the new folder is right: done', '' === $m->pass() && 0 === strpos($m->audit(), 'image.move.completed'));
$at('retiring');
widRemove($m->aside('old'));
$make['missing']();
$t->check('retiring: both are gone, and the new folder is missing: ' . $m->reason(), 'retiring' === $m->pass()
    && 0 === strpos($m->reason(), 'The new files and the old files are missing.'));
foreach (['', 'an old folder'] as $late) {
    $at('retiring');
    if ('' !== $late) {
        mkdir($old);
        file_put_contents("$old/late", 'x');
    }
    $folder = $m->aside('old');
    CurrentMoveTestSsh::$fault['delete'] = [$folder];
    $m->pass();
    $t->check("retiring: a delete that leaves something waits, and says so ($late): " . $m->reason(), 'retiring' === $m->state()
        && false !== strpos($m->reason(), 'This folder can be incomplete.') && '1' === (string)$r->one('SELECT imjDeleting FROM imageMoveJobs'));
    widRemove($folder);
    $t->check("retiring: after \"delete started\" a private folder that is gone ends the job ($late)", '' === $m->pass()
        && 0 === strpos($m->audit(), 'image.move.completed') && ('' === $late || is_file("$old/late")));
    $t->check("retiring: ...and the log names a late folder ($late)", ('' !== $late) === (false !== strpos((string)file_get_contents($r->log), "$old. FOG did not make it")));
}
// Case 2 of Placix: a stop after the private name and before the end of the delete.
$at('retiring');
unlink($m->aside('old') . '/d1p1.img');
$r->sql('UPDATE imageMoveJobs SET imjDeleting = 1');
$t->check('case 2: a delete that was cut off goes on', '' === $m->pass() && 0 === strpos($m->audit(), 'image.move.completed')
    && [] === (glob($m->from . '/.chunks/fog-one-1/move/*') ?: []) && MoveRig::isWhole($new));
$at('retiring');
unlink($m->aside('old') . '/d1p1.img');
$r->sql('UPDATE imageMoveJobs SET imjDeleting = 1');
$make['missing']();
$m->pass();
$t->check('case 2: ...but not when the new folder is gone: ' . $m->reason(), 'retiring' === $m->state() && is_dir($m->aside('old'))
    && false !== strpos($m->reason(), 'This folder can be incomplete.'));

// ==== The old files can be the only copy, and every look says that all is right.
$only = 'can be the only copy. Do not delete it.';
foreach ([0, 1] as $isStarted) {
    foreach ([
        'a mount at the image path' => static function () use ($new): string {
            return CurrentMoveTestSsh::$mounts[] = $new;
        },
        'a mount in the image path' => static function () use ($new): string {
            return CurrentMoveTestSsh::$mounts[] = "$new/metadata";
        },
        'a mount in the private old folder' => static function () use ($m): string {
            return CurrentMoveTestSsh::$mounts[] = $m->aside('old') . '/metadata';
        },
        'a mount that only the SFTP path shows' => static function () use ($m, $r): string {
            $alias = $r->root . '/alias';
            symlink($m->from, $alias);
            CurrentMoveTestSsh::$ownPaths = [$alias];
            $r->db->prepare('UPDATE storageNodePaths SET snpFtpPath = ? WHERE snpID = 51')->execute([$alias]);
            $plan = json_decode((string)$r->one('SELECT imjPlan FROM imageMoveJobs'), true);
            $plan['from']['ftppath'] = $alias;
            $r->db->prepare('UPDATE imageMoveJobs SET imjPlan = ?')->execute([json_encode($plan)]);
            return CurrentMoveTestSsh::$mounts[] = str_replace($m->from, $alias, $m->aside('old')) . '/metadata';
        },
        'the same folder twice, with no mount' => static function (): string {
            CurrentMoveTestSsh::$same = 'same';
            return '';
        },
        'no answer about the two folders' => static function (): string {
            CurrentMoveTestSsh::$same = 'silent';
            return '';
        },
        'a new disk that takes no write' => static function (): string {
            CurrentMoveTestSsh::$probe = 'fails';
            return '';
        }
    ] as $what => $do) {
        $at('retiring');
        $r->sql("UPDATE imageMoveJobs SET imjDeleting = $isStarted");
        $aside = $m->aside('old');
        $mount = $do();
        $m->pass();
        $t->check("retiring, delete started $isStarted: $what keeps the old files, and says so: " . $m->reason(), 'retiring' === $m->state()
            && MoveRig::isWhole($aside) && [] === CurrentMoveTestSsh::$deletes && (string)$isStarted === (string)$r->one('SELECT imjDeleting FROM imageMoveJobs')
            && ('' === $mount || false !== strpos($m->reason(), $mount)) && false !== strpos($m->reason(), "$aside $only"));
    }
}
$alias = $r->root . '/alias';
foreach ([['staged', 'the SFTP path', "$alias/win11"], ['switched', 'the SFTP path', "$alias/win11"], ['switched', 'the path on the disk', $new]] as [$state, $which, $mount]) {
    $at($state);
    symlink($m->to, $alias);
    CurrentMoveTestSsh::$ownPaths = [$alias];
    CurrentMoveTestSsh::$mounts = [$mount];
    $r->db->prepare('UPDATE storageNodePaths SET snpFtpPath = ? WHERE snpID = 52')->execute([$alias]);
    $plan = json_decode((string)$r->one('SELECT imjPlan FROM imageMoveJobs'), true);
    $plan['to']['ftppath'] = $alias;
    $r->db->prepare('UPDATE imageMoveJobs SET imjPlan = ?')->execute([json_encode($plan)]);
    $m->pass();
    $t->check("$state: a mount that only $which shows stops the rename: " . $m->reason(), $state === $m->state() && MoveRig::isWhole($old)
        && [] === CurrentMoveTestSsh::$renames && false !== strpos($m->reason(), $mount)
        && ('staged' === $state || false !== strpos($m->reason(), "$old $only")));
}
foreach (['fails', 'leaves'] as $probe) {
    $at('switched');
    CurrentMoveTestSsh::$probe = $probe;
    $m->pass();
    $t->check("switched: a new disk that takes no write ($probe) stops the rename: " . $m->reason(), 'switched' === $m->state() && MoveRig::isWhole($old)
        && [] === CurrentMoveTestSsh::$renames && false !== strpos($m->reason(), "$old $only"));
    CurrentMoveTestSsh::$probe = '';
    CurrentMoveTestSsh::$probes = 0;
    $t->check("...and when it takes one again, the move ends, with a write before the rename and before the delete ($probe)", 'retiring' === $m->pass()
        && 1 === CurrentMoveTestSsh::probes() && '' === $m->pass() && 2 === CurrentMoveTestSsh::probes() &&MoveRig::isWhole($new)
        && !file_exists($m->to . '/.chunks/fog-one-1/move'));
}
$at('switched');
CurrentMoveTestSsh::$probe = 'leaves';
$m->pass();
widRemove($old);
$t->check('switched: the old folder was deleted by hand, and the end removes the folder of the test write', '' === $m->pass()
    && !file_exists($m->to . '/.chunks/fog-one-1/move'));
$at('retiring');
$aside = $m->aside('old');
file_put_contents("$aside/late.img", 'only here');
$m->pass();
$t->check('retiring: a file that came into the private old folder after the last look keeps it: ' . $m->audit(), '' === $m->state() && is_file("$aside/late.img")
    && MoveRig::FILES['d1p1.img'] === file_get_contents("$aside/d1p1.img") && [] === array_filter(CurrentMoveTestSsh::deleted(), static function (string $path) use ($aside): bool {
        return $path === $aside;
    }) && 0 === strpos($m->audit(), 'image.move.kept') && false !== strpos($m->audit(), $aside));
$at('switched');
CurrentMoveTestSsh::$rename = 'lost';
$m->pass();
$aside = $m->aside('old');
CurrentMoveTestSsh::$rename = '';
CurrentMoveTestSsh::$fault = [];
$isBack = 'switched' === $m->pass();
rename($old, $aside);
$t->check('switched: a rename that lands late is retiring, not the end', $isBack && 'retiring' === $m->pass() && MoveRig::isWhole($aside));
$t->check('...and then the old files go', '' === $m->pass() && !file_exists($aside) && MoveRig::isWhole($new));

// ==== Two moves on one node: the end of one removes the empty folders of the moves.
$secondFiles = ['d1p1.img' => 'Office bytes', 'metadata/x' => 'y'];
$second = static function () use ($r, $m): void {
    $r->sql('DELETE FROM imageManifestFiles WHERE imfImageID = 2');
    mkdir($m->from . '/office/metadata', 0755, true);
    file_put_contents($m->from . '/office/d1p1.img', 'Office bytes');
    file_put_contents($m->from . '/office/metadata/x', 'y');
    ImageMoveJob::request(2, 1, MoveRig::TO);
};
$other = static function () use ($r): string {
    return (string)$r->one('SELECT imjState FROM imageMoveJobs WHERE imjImageID = 2');
};
/** Did the move of image 2 end right, and was it never stopped? */
$isOtherDone = static function () use ($r, $m, $other, $secondFiles): bool {
    for ($i = 0; $i < 12 && !in_array($other(), ['', 'failed'], true); ++$i) {
        $m->pass();
    }
    return '' === $other() && $secondFiles === MoveRig::tree($m->to . '/office') && !file_exists($m->from . '/office')
        && ['image.move.requested', 'image.move.completed'] === $r->db->query(
            "SELECT alType FROM auditLog WHERE alType LIKE 'image.move.%' AND alSubjectID = 2 ORDER BY alID"
        )->fetchAll(\PDO::FETCH_COLUMN);
};
foreach (['switched', 'retiring', 'failed'] as $first) {
    $at($first);
    $said = $ask($second);
    $isDone = $isOtherDone();
    $t->check("a second move that starts while the first is $first ends right: $said " . $r->one('SELECT imjReason FROM imageMoveJobs WHERE imjImageID = 2'), '' === $said && $isDone);
}
foreach (['retiring', 'failed'] as $first) {
    foreach (['queued', 'copying', 'staged', 'switched', 'retiring'] as $state) {
        $at($first);
        // The delete of the first one waits until the second has its state.
        CurrentMoveTestSsh::$fault['delete'] = [$m->aside('failed' === $first ? 'new' : 'old')];
        $second();
        for ($i = 0; $i < 12 && $other() !== $state; ++$i) {
            $m->pass();
        }
        $isThere = $state === $other() && $first === $m->state();
        CurrentMoveTestSsh::$fault = [];
        $isDone = $isOtherDone();
        $t->check("the $first move ends while the second is $state: " . $r->one('SELECT imjReason FROM imageMoveJobs WHERE imjImageID = 2'), $isThere && $isDone
            && ('failed' === $first ? '1' === (string)$r->one('SELECT imjNewGone FROM imageMoveJobs WHERE imjImageID = 1') : '' === $m->state()));
    }
}
$moves = ['from' => $m->from . '/.chunks/fog-one-1/move', 'to' => $m->to . '/.chunks/fog-one-1/move'];
$at('copying');
rmdir($moves['to']);
CurrentMoveTestSsh::$isStopped = true;
$m->pass();
$t->check('copying: the folder of the moves is there again before the program starts: ' . $m->reason(), is_dir($moves['to']));
$at('copying');
rmdir($moves['to']);
$make['unmounted']();
$m->pass();
$t->check('copying: ...but not on a pool that is not mounted: ' . $m->reason(), !file_exists($moves['to']) && 'copying' === $m->state() && '' !== $m->reason());
foreach ([
    'copying, at the start of the copy' => ['copying', 'beforeStart', 'to', 'copying'],
    'staged, at the sync' => ['staged', 'beforeSync', 'to', 'staged'],
    'switched, at the rename' => ['switched', 'beforeRename', 'from', 'retiring']
] as $what => list($state, $hook, $side, $next)) {
    $at($state);
    $isRemoved = false;
    CurrentMoveTestSsh::${$hook} = static function () use ($moves, $side, &$isRemoved): void {
        $isRemoved = rmdir($moves[$side]);
    };
    $m->pass();
    $now = $m->state();
    $t->check("$what: the folder of the moves goes away, and the move waits: $now " . $m->reason(), $isRemoved && $next === $now && $m->until('')
        && 0 === strpos($m->audit(), 'image.move.completed') && MoveRig::isWhole($new) && !file_exists($old));
}
// Another service process ends the first move just before the rename of the second.
$at('retiring');
CurrentMoveTestSsh::$fault['delete'] = [$m->aside('old')];
$second();
for ($i = 0; $i < 12 && 'switched' !== $other(); ++$i) {
    $m->pass();
}
$process = efdConnect($r->database);
$process->exec("SET SESSION sql_mode = ''");
$firstState = '';
CurrentMoveTestSsh::$beforeRename = static function () use ($r, $m, $process, &$firstState): void {
    CurrentMoveTestSsh::$fault = [];
    FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $process);
    ImageMoveJob::runAll();
    FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $r->link);
    $firstState = 'now ' . $m->state();
};
$m->pass();
$t->check('two service processes: one ends the first move while the other renames for the second: ' . $other(), 'now ' === $firstState && 'retiring' === $other()
    && $secondFiles === MoveRig::tree($m->from . '/office') && $isOtherDone());
$process = null;
// The retry of another move takes the folder of the moves away and makes it
// again. The rename of this one comes between the two.
$at('');
$second();
for ($i = 0; $i < 12 && 'staged' !== $other(); ++$i) {
    $m->pass();
}
$r->sql('UPDATE images SET imageGeneration = 5 WHERE imageID = 2');
$token = json_decode((string)$r->one('SELECT imjPlan FROM imageMoveJobs WHERE imjImageID = 2'), true)['token'];
CurrentMoveTestSsh::$fault['delete'] = ["$moves[to]/$token-new"];
$m->pass();
$request();
$m->until('switched');
$isReady = 'failed' === $other() && 'switched' === $m->state();
$isRemade = false;
$said = '';
CurrentMoveTestSsh::$beforeRename = static function () use ($ask, $moves, &$isRemade, &$said): void {
    CurrentMoveTestSsh::$fault = [];
    touch($moves['from'], 1);
    $said = $ask(static function (): void {
        ImageMoveJob::retry(2);
    });
    clearstatcache();
    $isRemade = is_dir($moves['from']) && 1 !== filemtime($moves['from']);
    CurrentMoveTestSsh::$rename = 'refused';
};
$m->pass();
CurrentMoveTestSsh::$rename = '';
$t->check("a retry of another move takes the folder away at the rename, and the move waits: $said " . $m->reason(), $isReady && $isRemade && '' === $said
    && 'retiring' === $m->state() && MoveRig::isWhole($old));
$t->check('...and ends: ' . $m->reason(), $m->until('') && 0 === strpos((string)$r->one("SELECT alType FROM auditLog WHERE alSubjectID = 1 AND alType LIKE 'image.move.%'"
    . ' ORDER BY alID DESC LIMIT 1'), 'image.move.completed') && MoveRig::isWhole($new) && !file_exists($old));

// ==== failed
$at('failed');
$copy = $m->aside('new');
$make['unmounted']();
$why = $m->reason();
$m->pass();
$t->check('failed: with the pool not mounted FOG deletes nothing, and the reason of the failure stays: ' . $m->reason(), is_dir($copy) && [] === CurrentMoveTestSsh::$deletes
    && '0' === (string)$r->one('SELECT imjNewGone FROM imageMoveJobs') && 0 === strpos($m->reason(), $why) && false !== strpos($m->reason(), '.mntcheck'));
$m->pass();
$m->pass();
$t->check('failed: ...and three looks write one line in the log', 1 === substr_count((string)file_get_contents($r->log), '.mntcheck'));
$make['silent']();
$m->pass();
$t->check('failed: another reason takes the place of the first one: ' . $m->reason(), 0 === strpos($m->reason(), $why)
    && false === strpos($m->reason(), '.mntcheck') && false !== strpos($m->reason(), 'gives no answer'));
$m->mounted();
CurrentMoveTestSsh::$status = 'running';
$m->pass();
$t->check('failed: ...nor while the copy runs', is_dir($copy));
CurrentMoveTestSsh::$status = null;
$m->pass();
$t->check('failed: then it deletes the copy, once', !file_exists($copy) && '1' === (string)$r->one('SELECT imjNewGone FROM imageMoveJobs') && MoveRig::isWhole($old)
    && $why === $m->reason());
CurrentMoveTestSsh::$deletes = [];
$m->pass();
$t->check('failed: ...and then it stops', [] === CurrentMoveTestSsh::deleted() &&'failed' === $m->state());
$t->check('failed: the image and the pool are free, but the pool cannot be removed', !MoveRig::isDeleteRefused() && $m->from === $served()
    && '' === $ask(static function (): void {
        ImageMoveJob::assertPoolNotMoving(1, MoveRig::TO);
    }) && 0 === strpos($ask(static function (): void {
        ImageMoveJob::assertPoolNotMoving(1, MoveRig::TO, true);
    }), '409'));

// ==== Cancel, also with the node off.
$incomplete = 'This folder can be incomplete.';
foreach (['queued', 'copying', 'staged', 'failed', 'switched', 'retiring', 'delete started', 'failed and gone'] as $case) {
    foreach (['on', 'off'] as $power) {
        $state = ['delete started' => 'retiring', 'failed and gone' => 'failed'][$case] ?? $case;
        $at($state);
        'delete started' === $case && $r->sql('UPDATE imageMoveJobs SET imjDeleting = 1');
        'failed and gone' === $case && $r->sql('UPDATE imageMoveJobs SET imjNewGone = 1');
        $names = ['new' => $m->aside('new'), 'target' => $new, 'old' => $old, 'aside' => $m->aside('old')];
        $want = [
            'queued' => [], 'copying' => ['new'], 'staged' => ['new', 'target'], 'failed' => ['new', 'target'], 'failed and gone' => ['target'],
            'switched' => ['old'], 'retiring' => ['old', 'aside'], 'delete started' => ['aside']
        ][$case];
        $pools = [MoveRig::tree($m->from), MoveRig::tree($m->to), $m->pool()];
        if ('off' === $power) {
            $make['no session']();
            $m->mounted(null);
        }
        $promised = ImageMoveJob::status(1)['folders'];
        ['text' => $said, 'folders' => $left] = ImageMoveJob::cancel(1);
        $t->check("cancel in $case, node $power: the folders are a list too, and the read had the same ones: " . json_encode($left), $left === $promised
            && $left === array_map(static function (string $name) use ($names, $case): array {
                return ['path' => $names[$name], 'incomplete' => 'delete started' === $case];
            }, $want));
        $isNamed = array_keys(array_filter($names, static function (string $name) use ($said): bool {
            return 1 === preg_match('~' . preg_quote($name, '~') . '[,. ]~', $said);
        }));
        $t->check("cancel in $case, node $power: no file changes, and it names " . implode(' and ', $want) . ": $said", $want === $isNamed
            && $pools === [MoveRig::tree($m->from), MoveRig::tree($m->to), $m->pool()] && '' === $m->state() && !$m->isFenced()
            && 0 === strpos($m->audit(), 'image.move.canceled') && ('' === $said || false !== strpos($m->audit(), $said))
            && ('delete started' === $case) === (false !== strpos($said, $incomplete))
            && ('on' === $power && in_array($case, ['switched', 'retiring', 'delete started'], true)) === (false !== strpos($said, 1 === count($want)
                ? 'Check that the image deploys and that no other image uses the folder. Then delete the folder by hand.'
                : 'Check that the image deploys and that no other image uses these folders. Then delete each of these folders by hand if it is there.'))
            && ('copying' === $case && 'on' === $power) === in_array('stop', CurrentMoveTestSsh::$calls, true));
    }
}
$at('staged');
$other = efdConnect($r->database);
$hold = static function (int $image) use ($other, $r): bool {
    $row = $r->link->query('SELECT DATABASE()');
    $database = (string)$row->fetchColumn();
    $row->closeCursor();
    $lock = $other->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute(['fog_landing_' . md5("$database|image|$image")]);
    return 1 === (int)$lock->fetchColumn();
};
if ($t->check('the test holds the lock of the image', $hold(1))) {
    foreach (['cancel', 'retry'] as $verb) {
        $said = $ask(static function () use ($verb): void {
            ImageMoveJob::$verb(1);
        });
        $t->check("$verb with a busy lock says so: $said", 0 === strpos($said, '409') && false !== strpos($said, 'Try again'));
    }
    $t->check('...and the service waits', 'staged' === $m->pass());
}
$hold = $other = null;
// A person must look when the new files are missing, and not when a node is off.
foreach (['switched', 'retiring'] as $state) {
    $at($state);
    $asked = [ImageMoveJob::status(1)['needsHelp']];
    $m->mounted(null);
    $m->pass();
    $asked[] = ImageMoveJob::status(1)['needsHelp'];
    $m->mounted();
    rename($new, "$m->to/away");
    $m->pass();
    $asked[] = ImageMoveJob::status(1)['needsHelp'];
    $said = $m->reason();
    $m->pass();
    $asked[] = ImageMoveJob::status(1)['needsHelp'];
    $m->mounted(null);
    $m->pass();
    $asked[] = ImageMoveJob::status(1)['needsHelp'];
    $t->check("$state: needsHelp at the start, node off, new files missing twice, node off: " . json_encode($asked) . " $said", [false, false, true, true, false] === $asked
        && false !== strpos($said, 'missing') && $state === $m->state());
    $m->mounted();
    rename("$m->to/away", $new);
    $t->check("$state: the files are back, and the move ends", $m->until('') && MoveRig::isWhole($new));
}

// ==== Who sees the job.
$at('');
$none = ImageMoveJob::status(1);
$noJob = [];
foreach (['cancel', 'retry'] as $verb) {
    $noJob[$verb] = $ask(static function () use ($verb): void {
        ImageMoveJob::$verb(1);
    });
    $t->check("no job: $verb says so: $noJob[$verb]", 0 === strpos($noJob[$verb], '409') && false !== strpos($noJob[$verb], 'This image has no move.'));
}
// As the plugin of a site does it.
$hidden = '';
/** @var array $hiddenRow the class and the ID of one record */
$hiddenRow = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$hidden, &$hiddenRow) {
        if ($hidden === $arguments['node'] || $hiddenRow === [$arguments['node'], (int)$arguments['id']]) {
            $arguments['allowed'] = false;
        }
    }
);
foreach (['switched', 'failed'] as $state) {
    $at($state);
    $r->sql("UPDATE imageMoveJobs SET imjReason = 'Something is at $old', imjPlan = JSON_REMOVE(imjPlan, '$.short')");
    // Whoever can start a move needs no more to see it.
    $r->may('image.edit', 'image.view');
    foreach (['storagegroup' => 'a storage group of the image', 'storagenode' => 'its storage node'] as $hidden => $what) {
        $t->check("$state: a user from whom a site hides $what gets no job", $none === ImageMoveJob::status(1));
        foreach (['cancel', 'retry'] as $verb) {
            $said = $ask(static function () use ($verb): void {
                ImageMoveJob::$verb(1);
            });
            $t->check("$state, a hidden $hidden: ...and $verb answers as with no job: $said", $noJob[$verb] === $said && $state === $m->state());
        }
    }
    $hidden = '';
    $status = ImageMoveJob::status(1);
    $t->check("$state: a user with image.edit and image.view sees the job, and no reason that has no short text: " . json_encode($status), false === strpos($status['message'], $old)
        && 'The storage pool cannot be used now.' === substr($status['message'], -36)
        && $status['canCancel'] && ('failed' === $state) === $status['canRetry']);
    foreach ('failed' === $state ? ['retry' => 'queued', 'cancel' => ''] : ['cancel' => ''] as $verb => $next) {
        $said = $ask(static function () use ($verb): void {
            ImageMoveJob::$verb(1);
        });
        $t->check("$state: ...and can $verb it: $said", '' === $said && $next === $m->state());
    }
}
/** The real image page. Only the answer is caught. */
class MovePage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }

    public function show(Image $image): self
    {
        $this->obj = $image;
        return $this;
    }
}
/** The destinations that the image page offers to this user. */
$offer = static function (): string {
    $page = (new MovePage())->show(new Image(1));
    $show = new \ReflectionMethod(\FOG\Pages\ImageManagement::class, '_imageCurrentMove');
    PHP_VERSION_ID < 80100 && $show->setAccessible(true);
    ob_start();
    $show->invoke($page);
    preg_match_all('/<option value="([^"]+)"/', (string)ob_get_clean(), $found);
    return implode(' ', $found[1]);
};
$at('');
$r->may('image.edit', 'image.view');
foreach (['storagegroup', 'storagenode'] as $hidden) {
    $said = $ask($request);
    $t->check("a hidden $hidden: no offer, and no start: $said", '' === $offer() && 0 === strpos($said, '404') && '' === $m->state() && !$m->isFenced());
}
// The image is in the groups 1 and 2, and node 1 is in group 1.
$hidden = '';
$hiddenRow = ['storagegroup', 2];
$said = $ask($request);
$t->check("another group of the image is hidden: no offer and no start: '" . $offer() . "' $said", '' === $offer() && 0 === strpos($said, '404') && '' === $m->state());
$hiddenRow = [];
$t->check("a user with image.edit and image.view has the offer and starts the move: '" . $offer() . "'", '1:' . MoveRig::TO === $offer() && '' === $ask($request)
    && 'queued' === $m->state() && $none !== ImageMoveJob::status(1));
// Node 1 alone is hidden, and it is not the master node of its group.
$r->sql("UPDATE nfsGroupMembers SET ngmIsMasterNode = '0' WHERE ngmID = 1", "UPDATE nfsGroupMembers SET ngmIsMasterNode = '1' WHERE ngmID = 2");
$hiddenRow = ['storagenode', 1];
$said = $ask($request);
$t->check("the node alone is hidden: no offer, no start and no job: '" . $offer() . "' $said", '' === $offer() && 0 === strpos($said, '404') && $none === ImageMoveJob::status(1));
$hiddenRow = [];

// ==== A start beside a move that the user may not see.
// logFault() never creates its directory; the installer does.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
$at('queued');
$r->sql("UPDATE nfsGroupMembers SET ngmIsMasterNode = '0' WHERE ngmID = 1", "UPDATE nfsGroupMembers SET ngmIsMasterNode = '1' WHERE ngmID = 2");
$r->may('image.edit', 'image.view');
$beside = static function (): void {
    ImageMoveJob::request(1, 2, MoveRig::TO);
};
$said = $ask($beside);
$t->check("the job is there to see, and the start says why: $said", 0 === strpos($said, '409') && false === strpos($said, 'cannot be moved now'));
$hiddenRow = ['storagenode', 1];
@unlink($faultLog);
$said = $ask($beside);
$hiddenRow = [];
$log = (string)@file_get_contents($faultLog);
$t->check("the job is hidden: the start tells nothing of it, and the log has the reason: $said $log", '409 This image cannot be moved now.' === $said
    && false !== strpos($log, 'Image 1 has a move on storage node 1 already') && 'queued' === $m->state());

$waits = 'FOG tries again in a minute. ';
/** @return string[] what a user who may see the node reads, one without storagenode.view, and a computer */
$readers = static function () use ($r): array {
    $message = static function (): string {
        return (string)(ImageMoveJob::status(1)['message'] ?? '');
    };
    $r->may('image.view', 'storagenode.view');
    $said = [$message()];
    $r->may('image.view');
    $said[] = $message();
    $user = FogTestHarness::getStatic('FOGBase', 'FOGUser');
    $r->may('image.view', 'storagenode.view');
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User());
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $said[] = $message();
    unset($_SERVER['REQUEST_METHOD']);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    $r->may('*');
    return $said;
};

// ==== Snapins in the folder of the image. The move would take them along.
$snapins = static function (int $nodeID, string $column, string $path) use ($r): void {
    $r->db->prepare("UPDATE nfsGroupMembers SET $column = ? WHERE ngmID = ?")->execute([$path, $nodeID]);
    if (1 !== $nodeID) {
        // Another record of the same machine.
        $r->db->prepare("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.1' WHERE ngmID = ?")->execute([$nodeID]);
    }
};
$has = 'The folder of the image also has the snapins of a storage node. FOG does not move it.';
$stays = 'FOG does not delete the old folder, because it also has the snapins of a storage node. Move them to another folder and change the snapin path of that storage node.';
$bad = [
    'the image folder' => [1, 'ngmSnapinPath', $old], 'a folder in it, with a slash' => [1, 'ngmSnapinPath', "$old/snapins/"],
    'the SSL folder in it' => [1, 'ngmSSLPath', "$old/ssl"], 'another record of the machine' => [2, 'ngmSnapinPath', "$old/snapins"],
    'a record that has a name with no address' => [3, 'ngmSnapinPath', "$old/snapins"]
];
foreach ($bad as $what => [$nodeID, $column, $path]) {
    $set = static function () use ($snapins, $nodeID, $column, $path, $r): void {
        $snapins($nodeID, $column, $path);
        3 === $nodeID && $r->sql("UPDATE nfsGroupMembers SET ngmHostname = 'no-such-host.invalid' WHERE ngmID = 3");
    };
    $at('');
    $set();
    $before = MoveRig::tree($old);
    $r->may('image.edit', 'image.view', 'storagenode.view');
    $said = [$ask($request)];
    $r->may('image.edit', 'image.view');
    $said[] = $ask($request);
    $r->may('*');
    $t->check("snapins, $what: no start: " . json_encode($said), ["409 $has", '409 This image cannot be moved now.'] === $said && '' === $m->state() && !$m->isFenced());
    foreach (['queued', 'staged'] as $state) {
        $at($state);
        $set();
        $m->pass();
        [$sees, $other] = $readers();
        $t->check("snapins, $what: $state fails, and the image stays: $sees $other", 'failed' === $m->state() && !$m->isFenced() && 51 === $m->pool()
            && $before === MoveRig::tree($old) && 0 === strpos($sees, $has) && 0 === strpos($other, 'This image cannot be moved now.') && false === strpos($other, 'snapins'));
    }
    $at('switched');
    $set();
    $m->pass();
    $t->check("snapins, $what: switched waits with the old folder in its place: " . json_encode($readers()), 'switched' === $m->state()
        && $before === MoveRig::tree($old) && [] === CurrentMoveTestSsh::$renames && array_fill(0, 3, "$waits$stays") === $readers());
    $at('retiring');
    $set();
    $m->pass();
    $t->check("snapins, $what: retiring deletes nothing: " . $m->reason(), 'retiring' === $m->state() && $stays === $m->reason() && MoveRig::isWhole($m->aside('old')));
}
// The two paths differ as text, and only the node can tell that they are one.
$links = [
    'the pool is behind a link' => ['/data/images/win11/snapins', ['from' => ['realpath' => '/data/images']], []],
    'the snapin folder is behind a link' => ['/srv/snapins', [], ['/srv/snapins' => ['realpath' => "$old/snapins"]]]
];
$noAnswer = 'The storage node gives no answer about the snapin folder /srv/snapins, so FOG cannot tell whether it is in the folder of the image.';
foreach ($links + ['the snapin folder does not answer' => ['/srv/snapins', [], ['/srv/snapins' => ['hung' => true]]]] as $what => [$path, $pools, $more]) {
    $isHung = !isset($links[$what]);
    $set = static function () use ($snapins, $m, $path, $pools, $more): void {
        $snapins(1, 'ngmSnapinPath', $path);
        $m->mounted($pools, $more);
    };
    $at('');
    $set();
    $said = $ask($request);
    $t->check("snapins, $what: no start: $said", '409 ' . ($isHung ? $noAnswer : $has) === $said && '' === $m->state());
    foreach (['queued', 'staged', 'switched', 'retiring'] as $state) {
        $at($state);
        $set();
        $m->pass();
        $isNew = in_array($state, ['switched', 'retiring'], true);
        $t->check("snapins, $what: $state: " . $m->reason(), ($isNew || $isHung ? $state : 'failed') === $m->state()
            && 0 === strpos($m->reason(), $isHung ? $noAnswer : ($isNew ? $stays : $has)) && MoveRig::isWhole('retiring' === $state ? $m->aside('old') : $old)
            && [] === CurrentMoveTestSsh::$renames);
    }
}
$at('');
$snapins(1, 'ngmSnapinPath', '/srv/snapins');
$m->mounted([], ['/srv/snapins' => ['realpath' => '']]);
$t->check('snapins, a snapin folder that is not there: the move runs to its end', '' === $ask($request) && $m->until('') && !file_exists($old));

// ==== The end of a move whose old folder has snapins.
$byHand = 'Check that the image deploys and that no other image uses the folder. Then delete the folder by hand.';
$one = "The folder %s also has the snapins of a storage node. Do not delete it. Move the snapins to another folder first, and change the snapin path of that storage node.";
$unseen = 'FOG could not see whether the folder %s also has the snapins of a storage node. Do not delete it before you looked.';
$at('switched');
$snapins(1, 'ngmSnapinPath', "$old/snapins");
mkdir("$old/snapins");
file_put_contents("$old/snapins/setup.exe", 'x');
$m->pass();
$t->check('a snapin that is new in the old folder: the reason names the snapins, and the job waits: ' . $m->reason(), 'switched' === $m->state() && $stays === $m->reason());
foreach (['switched', 'retiring'] as $state) {
    foreach (['has snapins', 'does not answer'] as $case) {
        $at($state);
        $folder = 'switched' === $state ? $old : $m->aside('old');
        $snapins(1, 'ngmSnapinPath', 'has snapins' === $case ? "$old/snapins" : '/srv/snapins');
        $m->mounted([], ['/srv/snapins' => ['hung' => true]]);
        'retiring' === $state && $r->sql('UPDATE imageMoveJobs SET imjDeleting = 1');
        $make['changed']();
        $m->pass();
        $said = $m->audit();
        $text = sprintf('has snapins' === $case ? $one : $unseen, $folder);
        $t->check("$state, the new files changed, and the old folder $case: $said", '' === $m->state() && 0 === strpos($said, 'image.move.kept')
            && false !== strpos($said, $text) && false === strpos($said, 'by hand')
            && MoveRig::isWhole($folder));
        $kept = ImageMoveJob::lastKept(1)['text'] ?? '';
        $t->check("$state, the new files changed, and the old folder $case: the page can say it later: $kept", '' !== $kept
            && 'image.move.kept Node 1, pool 51 to 52. ' . $kept === $said);
        $t->check("$state, the new files changed, and the old folder $case: the service log has it", false !== strpos((string)file_get_contents($r->log), $text));
    }
}
$several = 'One of these folders also has the snapins of a storage node. Do not delete them. Move the snapins to another folder first, and change the snapin path of that storage node.';
$severalUnseen = 'FOG could not see whether one of these folders also has the snapins of a storage node. Do not delete them before you looked.';
$normal = static function () use ($snapins): void {
    $snapins(1, 'ngmSnapinPath', '/srv/snapins');
};
// What is so at the start of the move, what changes after the switch, and
// whether the look fails then.
$cancels = [
    'the path as text' => [null, static function () use ($snapins, $old): void {
        $snapins(1, 'ngmSnapinPath', "$old/snapins");
    }],
    'a new snapin path that is a link' => [null, static function () use ($snapins, $m, $old): void {
        $snapins(1, 'ngmSnapinPath', '/srv/new-link');
        $m->mounted([], ['/srv/new-link' => ['realpath' => "$old/snapins"]]);
    }],
    'the same snapin path, and its link leads there now' => [$normal, static function () use ($m, $old): void {
        $m->mounted([], ['/srv/snapins' => ['realpath' => "$old/snapins"]]);
    }],
    'the same snapin path hangs now' => [$normal, static function () use ($m): void {
        $m->mounted([], ['/srv/snapins' => ['hung' => true]]);
    }, true],
    'the node is off' => [$normal, static function () use ($m): void {
        $m->mounted(null);
    }, true],
    'the node has another address' => [$normal, static function () use ($r): void {
        $r->sql("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.77' WHERE ngmID = 1");
    }, true],
];
$sees = ['image.edit', 'image.view', 'storagenode.view'];
foreach ($cancels as $what => $case) {
    [$before, $set] = $case;
    $isUnseen = isset($case[2]);
    foreach (['switched', 'retiring'] as $state) {
        // Before a look of the service, and after one, also while the move waits.
        foreach (['no' => [true], 'a' => [true, false], 'an early' => 'switched' === $state ? [true] : []] as $look => $whoReads) {
            foreach ($whoReads as $isSeen) {
                $m->seed();
                $before && $before();
                ImageMoveJob::request(1, 1, MoveRig::TO);
                $isThere = $m->until($state);
                $may = $isSeen ? $sees : ['image.edit', 'image.view'];
                $r->may(...$may);
                $shown = ImageMoveJob::status(1)['shown'];
                $r->may('*');
                $set();
                $r->sql('UPDATE imageMoveJobs SET imjStateAt = NOW()');
                'no' === $look || $m->pass('a' === $look);
                $r->may(...$may);
                [$asks, $isThere] = [$m->asks(), $isThere && $state === $m->state()];
                NetworkScopes::forgetAddresses();
                $status = ImageMoveJob::status(1);
                $names = FogTestHarness::getStatic(NetworkScopes::class, '_resolved');
                $isQuiet = [] === $names && $asks === $m->asks();
                $said = ImageMoveJob::cancel(1, $shown)['text'];
                $r->may('*');
                $single = $isUnseen ? $unseen : $one;
                $full = 'retiring' === $state ? ($isUnseen ? $severalUnseen : $several) : sprintf($single, $old);
                $want = 'switched' === $state && !$isSeen ? str_replace('he folder %s', 'he old folder', $single) : $full;
                $label = "$what, $state, $look look, " . ($isSeen ? 'sees' : 'does not see') . ' the node';
                $t->check("$label: the page reads the last look, and asks no node and no name server: $status[snapins]", $isThere && $isQuiet
                    && ('no' === $look ? '' : $want) === $status['snapins']);
                $t->check("$label: it is the same move for a click", $shown === $status['shown']);
                $t->check("$label: the answer of the cancel is right: $said", $want === substr($said, -strlen($want)) && false === strpos($said, 'by hand')
                    && false !== strpos($m->audit(), $full) && false === strpos($m->audit(), 'by hand'));
            }
        }
    }
}
$at('switched');
$snapins(1, 'ngmSnapinPath', "$old/snapins");
$m->pass();
$snapins(1, 'ngmSnapinPath', '/srv/new-normal');
$said = [ImageMoveJob::status(1)['snapins'], ImageMoveJob::cancel(1)['text']];
$t->check('the snapins are elsewhere since the last look: the cancel says so: ' . json_encode($said), sprintf($one, $old) === $said[0] && false !== strpos($said[1], $byHand));
$at('switched');
$snapins(1, 'ngmSnapinPath', "$old/snapins");
$m->pass();
$snapins(1, 'ngmSnapinPath', '/srv/new-normal');
$t->check('...and so does the next look, and the move ends', $m->until('') && 0 === strpos($m->audit(), 'image.move.completed') && !file_exists($old));

// An automount and its disk: findmnt gives a line for each, and the script joins them.
$auto = ['mount' => 'UUID="" TARGET="/srv" FSTYPE="autofs"UUID="cccc-3333" TARGET="/srv" FSTYPE="ext4"'];
$at('');
$normal();
$m->mounted([], ['/srv/snapins' => $auto]);
$said = $ask($request);
$t->check("snapins on an automount: the move runs to its end: $said " . $m->reason(), '' === $said && $m->until('') && MoveRig::isWhole($new) && !file_exists($old));
$at('');
$normal();
$m->mounted([], ['/srv/snapins' => $auto + ['realpath' => "$old/snapins"]]);
$t->check('snapins on an automount in the folder of the image: no start: ' . ($said = $ask($request)), "409 $has" === $said);
$at('');
$m->mounted(['from' => $auto]);
$t->check('a pool on an automount: no start, as before: ' . ($said = $ask($request)), 0 === strpos($said, '409 ') && false !== strpos($said, 'gives no answer'));

// ==== What can take long comes before the lock of the image files.
/** At each lock: has the name an answer, how often was a node asked, and is the session open? */
final class MoveLockLook extends \PDOStatement
{
    /** @var callable|null */
    public static $look;
    /** @var array[] */
    public static $seen = [];

    /**
     * What was so at the first lock.
     *
     * @phpstan-impure
     */
    public static function first(): ?array
    {
        return self::$seen[0] ?? null;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (false !== strpos($this->queryString, 'GET_LOCK(') && self::$look) {
            self::$seen[] = (self::$look)();
        }
        return parent::execute($params);
    }
}
foreach (['service', 'cancel'] as $who) {
    $at('switched');
    $r->sql("UPDATE nfsGroupMembers SET ngmHostname = 'localhost' WHERE ngmID = 3");
    NetworkScopes::forgetAddresses();
    $asks = $m->asks();
    MoveLockLook::$look = static function () use ($m, $asks): array {
        return [isset(FogTestHarness::getStatic(NetworkScopes::class, '_resolved')['localhost']), $m->asks() > $asks, PHP_SESSION_ACTIVE === session_status()];
    };
    MoveLockLook::$seen = [];
    $isOpen = session_start(['use_cookies' => '0', 'cache_limiter' => '', 'save_path' => sys_get_temp_dir()]);
    $r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [MoveLockLook::class]);
    'service' === $who ? $m->pass() : ImageMoveJob::cancel(1);
    $r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
    PHP_SESSION_ACTIVE === session_status() && session_destroy();
    $t->check("$who: the names are known before the lock, and a cancel has asked the node and closed the session: " . json_encode(MoveLockLook::$seen),
        $isOpen && [true, 'cancel' === $who, 'cancel' !== $who] === MoveLockLook::first());
}
NetworkScopes::forgetAddresses();

// ==== A name of a storage node is looked up again at each look for work.
foreach (['queued', 'staged'] as $state) {
    $at($state);
    // Record 3 is another machine. Its name did not resolve once.
    $r->sql("UPDATE nfsGroupMembers SET ngmHostname = 'localhost' WHERE ngmID = 3");
    $snapins(1, 'ngmSnapinPath', '/opt/fog/snapins');
    $r->db->prepare('UPDATE nfsGroupMembers SET ngmSnapinPath = ? WHERE ngmID = 3')->execute(["$old/snapins"]);
    NetworkScopes::forgetAddresses();
    NetworkScopes::addressesByNode([['address' => 'localhost']], static function (): array {
        return [];
    });
    $m->pass();
    $t->check("$state: one failed look for a name is over at the next look: " . $m->reason(), !in_array($m->state(), ['failed', $state], true));
}
NetworkScopes::forgetAddresses();
foreach ([
    'the usual folder' => '/opt/fog/snapins', 'beside the image' => $m->from . '/snapins', 'a name that starts the same' => $old . '-snapins',
    'the pool, above the image' => $m->from, 'no folder' => ''
] as $what => $path) {
    $at('');
    $snapins(1, 'ngmSnapinPath', $path);
    $snapins(1, 'ngmSSLPath', '' === $path ? '' : "$path/ssl");
    $said = $ask($request);
    $t->check("snapins, $what: the move runs to its end: $said " . $m->reason(), '' === $said && $m->until('') && MoveRig::isWhole($new) && !file_exists($old));
}
$at('');
$r->db->prepare('UPDATE nfsGroupMembers SET ngmSnapinPath = ? WHERE ngmID = 3')->execute(["$old/snapins"]);
$t->check('snapins, the same path on another machine: the move starts', '' === $ask($request));

// ==== Who reads the reason of a job. The step stores two texts.
$cannot = 'The storage pool cannot be used now.';
$noDisk = static function () use ($make): void {
    $make['unmounted']();
};
foreach ([
    'a pool that is not mounted' => ['copying', static function () use ($make, $r): void {
        $r->sql('UPDATE imageMoveJobs SET imjStarts = 0');
        $make['unmounted']();
    }, '.mntcheck', $cannot],
    'a pool that is not mounted, before the switch' => ['staged', $noDisk, '.mntcheck', $cannot],
    'a node with no answer' => ['switched', $make['silent'], 'gives no answer', $cannot],
    'a mount, and the old folder can be the only copy' => ['switched', static function (): void {
        CurrentMoveTestSsh::$hasMount = true;
    }, 'a mount', "$cannot The folder $old can be the only copy. Do not delete it."],
    'a folder at the private name' => ['switched', static function () use ($m): void {
        mkdir($m->aside('old'), 0755, true);
    }, 'Something is at ', null]
] as $what => [$state, $change, $has, $short]) {
    $at($state);
    $change();
    $m->pass();
    $full = $m->reason();
    [$sees, $other, $computer] = $readers();
    $t->check("$state, $what: a user who may see the node reads all of it: $sees", $state === $m->state() && false !== strpos($full, $has) && $waits . $full === $sees);
    $t->check("$state, $what: all others read the short text: $other", $waits . ($short ?? $full) === $other && $other === $computer);
    $t->check("$state, $what: the service log has all of it", false !== strpos((string)file_get_contents($r->log), $full));
}
// A failed move: why it failed, and why FOG cannot delete the copy.
$at('failed');
$why = 'A new capture came in. Retry the move.';
$t->check('failed, no fact of a pool: all read the same: ' . json_encode($readers()), 1 === count(array_unique($readers())) && 0 === strpos($readers()[0], $why));
$first = $m->reason();
$make['unmounted']();
$m->pass();
[$sees, $other, $computer] = $readers();
$t->check("failed, and the copy cannot be deleted: $sees", $m->reason() === $sees && false !== strpos($sees, '.mntcheck'));
$t->check("...and others read no fact: $other", "$first FOG cannot delete the copy yet: $cannot" === $other && $other === $computer);
$r->may('image.edit', 'image.view');
$said = $ask(static function (): void {
    ImageMoveJob::retry(1);
});
$t->check("...also in the refusal of a retry: $said", 0 === strpos($said, '409') && $cannot === substr($said, -strlen($cannot)) && false === strpos($said, '.mntcheck'));
$r->may('*');
$m->mounted();
$m->pass();
$t->check('...and when the copy is gone, the first text is back for all: ' . json_encode($readers()), [$first, $first, $first] === $readers()
    && '1' === (string)$r->one('SELECT imjNewGone FROM imageMoveJobs'));

// ==== Who reads the facts of a pool in a refused start (#4423).
$noPool = 'The storage pool cannot be used now.';
$poolFacts = [
    'a new pool that is not mounted' => $noPool, 'a new pool that is off' => $noPool, 'an old pool that is not mounted' => $noPool,
    'an old pool with another disk' => $noPool, 'no UUID of the new pool' => $noPool, 'an image folder on another filesystem' => $noPool,
    'a mount in the folder' => $noPool, 'a node with no session' => 'The storage node could not be reached for the move.',
    'too little space' => 'The storage pool has too little free space for this image.',
    'the minimum of the pool' => 'The storage pool has too little free space for this image.',
    'a folder at the target' => 'The new storage pool already has something at the place of this image.',
    'a link at the target' => 'The new storage pool already has something at the place of this image.',
    'a file in place of .chunks' => 'The folder of the image cannot be moved.',
    'a link in place of .chunks' => 'The folder of the image cannot be moved.',
    'a move folder that cannot be made' => 'The folder of the image cannot be moved.',
    'no answer about a folder' => 'The folder of the image cannot be moved.'
];
$refusals['a move folder that cannot be made'] = [static function (): void {
    CurrentMoveTestSsh::$sftp = 'mkdir';
}, 'could not be made'];
$refusals['no answer about a folder'] = [static function (): void {
    CurrentMoveTestSsh::$sftp = 'lstat';
}, 'did not say whether'];
foreach ($poolFacts as $what => $short) {
    $at('');
    $refusals[$what][0]();
    $r->may('image.edit', 'image.view', 'storagenode.view');
    $full = $ask($request);
    @unlink($faultLog);
    $r->may('image.edit', 'image.view');
    $said = $ask($request);
    $log = (string)@file_get_contents($faultLog);
    $t->check("$what: a user who may see the node reads the whole text: $full", 0 === strpos($full, '409 ') && false !== strpos($full, $refusals[$what][1]));
    $t->check("$what: all others read the short one, and the log has the whole one: $said $log", "409 $short" === $said && false !== strpos($log, substr($full, 4)));
}
$r->may('*');

// ==== The page. $.apiCall() shows an answer with no title and msg as "Bad Response".
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'move-token';
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['' => ['movecurrentPost', 202], 'copying' => ['cancelmovePost', 200], 'failed' => ['retrymovePost', 202]] as $state => [$method, $code]) {
    $at($state);
    $_POST = $GLOBALS['filter_input_fixture'][INPUT_POST] = ['imageid' => '1', 'nodeid' => '1', 'poolid' => (string)MoveRig::TO, 'shown' => ImageMoveJob::status(1)['shown'] ?? ''];
    $sent = null;
    try {
        (new MovePage())->{$method}();
    } catch (EfdSent $sent) {
    }
    $t->check("$method answers $code with a title and a message: " . json_encode($sent ? $sent->body : null), $sent && $code === $sent->status
        && '' !== ($sent->body['title'] ?? '') && '' !== ($sent->body['msg'] ?? '') && isset($sent->body['step']));
}

// ==== Retry
foreach (['queued', 'copying', 'staged', 'switched', 'retiring'] as $state) {
    $at($state);
    $t->check("retry in $state is refused", 0 === strpos($ask(static function (): void {
        ImageMoveJob::retry(1);
    }), '409') && $state === $m->state());
}
$at('failed');
$copy = $m->aside('new');
$make['unmounted']();
$said = $ask(static function (): void {
    ImageMoveJob::retry(1);
});
$t->check("retry with a copy that cannot be deleted is refused, and names it: $said", 0 === strpos($said, '409') && false !== strpos($said, $copy)
    && is_dir($copy) && 'failed' === $m->state());
$m->mounted();
$plan = (string)$r->one('SELECT imjPlan FROM imageMoveJobs');
$r->sql('UPDATE imageMoveJobs SET imjStarts = 3');
$t->check('retry deletes the copy and starts a new job with a new token', '' === $ask(static function (): void {
    ImageMoveJob::retry(1);
}) && !file_exists($copy) && 'queued' === $m->state() && $m->isFenced() && '0' === (string)$r->one('SELECT imjStarts FROM imageMoveJobs')
    && $copy !== $m->aside('new') && 5 === json_decode((string)$r->one('SELECT imjPlan FROM imageMoveJobs'), true)['generation']);
$t->check('...which ends right', $m->until('') && MoveRig::isWhole($new) && !file_exists($old));
$at('failed');
mkdir($new);
$said = $ask(static function (): void {
    ImageMoveJob::retry(1);
});
$t->check("retry does every check of a request, and a refusal leaves the failed job: $said", 0 === strpos($said, '409') && false !== strpos($said, $new)
    && 'failed' === $m->state() && !$m->isFenced());

// ==== The node goes, or a newer capture comes.
$at('staged');
$r->sql('DELETE FROM imageMoveJobs');
$m->pass();
$t->check('a job that is gone with its node touches no file', MoveRig::isWhole($old) && [] === CurrentMoveTestSsh::$renames);
$at('staged');
IejStatement::arm($r->link, "UPDATE imageMoveJobs SET imjState", 0, static function () use ($r): void {
    $r->sql('DELETE FROM imageMoveJobs');
});
$m->pass();
$t->check('a job that goes at the switch keeps the old pool', IejStatement::disarm() && 51 === $m->pool() && MoveRig::isWhole($old));
$at('staged');
IejStatement::arm($r->link, 'SELECT imjID FROM imageMoveJobs WHERE imjImageID', 1, static function () use ($r): void {
    $r->sql("UPDATE imageMoveJobs SET imjState = 'switched'");
});
$said = $ask(static function (): void {
    ImageMoveJob::cancel(1);
});
$t->check("a cancel that waited for the switch holds the lock of the wrong pool, and refuses: $said", IejStatement::disarm() && 0 === strpos($said, '409')
    && 'switched' === $m->state());
$at('switched');
IejStatement::arm($r->link, "UPDATE imageMoveJobs SET imjState", 0, static function () use ($r): void {
    $r->sql('DELETE FROM imageMoveJobs');
});
$m->pass();
$t->check('a job that goes before the rename touches no file', IejStatement::disarm() && MoveRig::isWhole($old) && [] === CurrentMoveTestSsh::$renames);
$at('retiring');
IejStatement::arm($r->link, 'UPDATE imageMoveJobs SET imjState', 0, static function () use ($r): void {
    $r->sql('DELETE FROM imageMoveJobs');
});
$m->pass();
$t->check('a job that goes before the delete touches no file', IejStatement::disarm() && $isOldKept() && [] === CurrentMoveTestSsh::deleted());
$at('switched');
IejStatement::arm($r->link, "UPDATE imageMoveJobs SET imjState", 0, static function () use ($r): void {
    // The framework connects again by itself, and the locks are gone.
    FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', efdConnect($r->database));
});
$m->pass();
FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $r->link);
$t->check('a lost database connection stops the rename', IejStatement::disarm() && MoveRig::isWhole($old) && [] === CurrentMoveTestSsh::$renames);
$r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);

// ==== A kill after each write of a whole move.
$at('');
$writes = 0;
$r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [MoveStatement::class]);
MoveWrites::live();
$request();
$m->until('');
$writes = count(MoveWrites::$done);
$list = MoveWrites::$done;
$t->check("a whole move has its writes: $writes", $writes > 20 && MoveRig::isWhole($new) && in_array('sftp_rename', $list, true) && in_array('delete', $list, true));
for ($last = 1; $last <= $writes; ++$last) {
    $r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
    $at('');
    $r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [MoveStatement::class]);
    MoveWrites::live($last);
    for ($i = 0; $i < 12 && !MoveWrites::isDead(); ++$i) {
        try {
            '' === $m->state() ? $request() : $m->pass();
        } catch (\Throwable $dead) {
            // The dead process: also the framework that cannot connect again.
            if (!MoveWrites::isDead()) {
                throw $dead;
            }
        }
    }
    $isDead = MoveWrites::isDead();
    MoveWrites::live();
    // The end of the process rolls the transaction back. PDO::inTransaction() of
    // PHP 7.4 does not see one that a statement opened.
    $r->link->exec('ROLLBACK');
    FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $r->link);
    $isWhole = $m->isRecordedWhole();
    $where = $m->state();
    if ('' === $where && 51 === $m->pool()) {
        $ask($request);
    }
    $isDone = $m->until('');
    $t->check("a kill after write $last ({$list[$last - 1]}, then '$where') leaves a whole recorded copy, and the move ends", $isDead && $isWhole && $isDone
        && 52 === $m->pool() && MoveRig::isWhole($new) && !file_exists($old) && !$m->isFenced());
}
$r->link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);

// ---- the page ----
// With no method of the plain name, a call opens the list of the images instead.
foreach (['movecurrent' => 'image.edit', 'cancelmove' => 'image.edit', 'retrymove' => 'image.edit', 'currentmovestatus' => 'image.view'] as $sub => $permission) {
    $t->check(
        "the page answers $sub, for $permission",
        method_exists(\FOG\Pages\ImageManagement::class, $sub) && method_exists(\FOG\Pages\ImageManagement::class, $sub . 'Post')
            && $permission === \FOG\Auth\Authorization::resolvePagePermission('image', $sub, true)
    );
}
$t->finish();
