<?php
/**
 * A call without contentup=1 marks the task and ends no upload token (#4130).
 *
 * TaskQueue::_moveUpload() takes the NFS folder of a task with an upload token
 * hash only when the PC asked again. A USB boot, an http:// boot and a boot
 * with no fogpin= capture over NFS and ask hostinfo.php for no token. A
 * post-init script that calls fetchHostInfo sends the same request during an
 * HTTPS capture, so the token must stay.
 *
 * Any computer that knows the MAC of a host can make the same request. So only
 * the address that the token was sent to can set the mark. This runs the real
 * UploadToken::forTask() on a real database, because the rule is in the WHERE
 * of one UPDATE.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/upload-token-new-boot-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP upload token of an earlier boot: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

use FOG\Base\FOGBase;
use FOG\Net\ContentToken;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\Net\UploadToken;

FogTestHarness::boot('upload-token-new-boot-db');
$pdo = namedDbOpen();
$t = new FogChecks();

/**
 * A model stand-in: get() and set() over an array.
 */
class NewBootFakeModel
{
    /** @var array */
    public $f;

    public function __construct(array $f)
    {
        $this->f = $f;
    }

    public function get($k)
    {
        return $this->f[$k] ?? null;
    }

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }

    public function getHost()
    {
        return new self(['name' => 'lab-4']);
    }
}

$pdo->exec(
    'CREATE TABLE `tasks` (`taskID` int PRIMARY KEY, '
    . "`taskUploadTokenHash` char(64) NOT NULL DEFAULT '', "
    . "`taskUploadIP` varchar(45) NOT NULL DEFAULT '')"
);
$stored = function (int $id, string $column = 'taskUploadTokenHash') use ($pdo): string {
    return (string)$pdo->query("SELECT `$column` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
class NewBootLog
{
    /** @var string[] */
    private $lines = [];

    public function add(string $line): void
    {
        $this->lines[] = $line;
    }

    /**
     * The lines since the last call.
     *
     * @return string[]
     */
    public function take(): array
    {
        $lines = $this->lines;
        $this->lines = [];
        return $lines;
    }
}
class NewBootFakeType
{
    /** @var bool */
    private $capture;

    public function __construct(bool $capture)
    {
        $this->capture = $capture;
    }

    public function isCapture()
    {
        return $this->capture;
    }

    public function isMulticast()
    {
        return false;
    }

    public function isImagingTask()
    {
        return true;
    }

    public function isDeploy()
    {
        return !$this->capture;
    }
}
$type = new NewBootFakeType(true);
$log = new NewBootLog();
$node = new NewBootFakeModel([
    'id' => 7, 'ip' => '10.0.0.5', 'webroot' => 'fog', 'path' => '/images',
    'ftppath' => '/images', 'serveHttps' => 1, 'acceptUpload' => 1,
    'tlsPin' => base64_encode(hash('sha256', 'node key', true)),
]);
// One hostinfo.php request: it loads the task, then calls forTask(). The
// statements and the address of the requester are the real ones.
$request = function (int $id, string $ip, bool $asked, ?string $loaded = null, bool $offer = true, $as = null) use ($stored, $type, $node, $log): array {
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', $ip);
    $task = new NewBootFakeModel([
        'id' => $id, 'hostID' => 4, 'storagenodeID' => 7,
        'uploadTokenHash' => $loaded ?? $stored($id),
    ]);
    return UploadToken::forTask($task, $as ?? $type, $node, $asked, [
        'log' => [$log, 'add'],
        'mac' => function () {
            return '00:11:22:33:44:55';
        },
        'isLocal' => function () {
            return false;
        },
        'prepare' => function () use ($offer) {
            return $offer;
        },
    ]);
};
$pc = '10.0.0.50';
$other = '10.0.0.66';
$empty = array_fill_keys(UploadToken::NAMES, '');
$pdo->exec('INSERT INTO `tasks` (`taskID`) VALUES (1), (2), (3), (4), (5), (6)');

// The PC that got the token asks again without contentup=1.
$first = $request(1, $pc, true);
$firstHash = hash('sha256', $first['fogcontentuptoken']);
$t->check('the first boot gets a token', '' !== $first['fogcontentuptoken'] && $firstHash === $stored(1));
$t->check('a task that only got a token has no mark', !UploadToken::askedAgain(1));
$request(2, $pc, true);
$none = $request(1, $pc, false);
$t->check('a later call of the PC ends no token', $firstHash === $stored(1));
$t->check('it marks the task', UploadToken::askedAgain(1));
$t->check('that call gets no upload values', $empty === $none);
$t->check('another task gets no mark', !UploadToken::askedAgain(2));
$request(1, $pc, false);
$t->check('a repeat of that call changes nothing', $firstHash === $stored(1) && UploadToken::askedAgain(1));
$t->check('none of these calls writes a log line', [] === $log->take());

// The same request from another computer.
$held = $request(3, $pc, true);
$heldHash = hash('sha256', $held['fogcontentuptoken']);
$request(3, $other, false);
$t->check(
    'another computer cannot end a running capture and cannot mark it',
    $heldHash === $stored(3) && !UploadToken::askedAgain(3)
);
$lines = $log->take();
$line = implode("\n", $lines);
$t->check(
    "one log line names the task, the host and both addresses (got: $line)",
    1 === count($lines) && false !== strpos($line, 'lab-4') && false !== strpos($line, 'task 3')
        && false !== strpos($line, $other) && false !== strpos($line, $pc)
);
$t->check(
    'the log line holds no hash and no token',
    false === strpos($line, $heldHash) && false === strpos($line, $held['fogcontentuptoken'])
);
$request(3, '', false);
$t->check('a request with no address cannot mark it', !UploadToken::askedAgain(3));

// The address belongs to the newest token.
$request(3, '2001:db8::50', true);
$request(3, $pc, false);
$t->check('the address of an earlier token cannot mark a newer one', !UploadToken::askedAgain(3));
$request(3, '2001:db8::50', false);
$t->check('the address of the newest token marks it', UploadToken::askedAgain(3));
$again = $request(3, $pc, true);
$t->check(
    'a new token takes the mark away',
    !UploadToken::askedAgain(3) && $pc === $stored(3, 'taskUploadIP')
        && hash('sha256', $again['fogcontentuptoken']) === $stored(3)
);

// A request that loaded the task before a new token was stored.
$old = hash('sha256', $request(4, $pc, true)['fogcontentuptoken']);
$request(4, $pc, true);
$log->take();
$request(4, $pc, false, $old);
$t->check('a request that read an older token does not mark the new one', !UploadToken::askedAgain(4));
$t->check('and logs nothing', [] === $log->take());

// A token from before this column existed has no address.
$pdo->exec("UPDATE `tasks` SET `taskUploadTokenHash` = '$old' WHERE `taskID` = 5");
$request(5, $pc, false);
$request(5, '', false);
$t->check('a token with no stored address stays and gets no mark', $old === $stored(5) && !UploadToken::askedAgain(5));
$lines = $log->take();
$t->check('and the log says so', 1 === count($lines) && false !== strpos($lines[0], 'the token has no address'));

// NFS from the start, a deploy, and a server that has no offer.
$request(6, $pc, false);
$t->check('a capture over NFS from the start stores nothing', '' === $stored(6) && '' === $stored(6, 'taskUploadIP'));
$request(6, $pc, true);
$request(6, $pc, false, null, true, new NewBootFakeType(false));
$t->check('a deploy that does not ask sets no mark', !UploadToken::askedAgain(6));
$request(6, $pc, true, null, false);
$t->check('a boot that asks and gets no offer clears the token, as before', '' === $stored(6));

// The write fails. PDODB answers its object also then, so only its error says
// so. The statements and the exec seams are the real ones.
$request(6, $pc, true);
$kept = $stored(6);
$pdo->exec('ALTER TABLE `tasks` DROP COLUMN `taskUploadIP`');
$log->take();
$t->check(
    'a mark that cannot be stored changes no answer and no token',
    $empty === $request(6, $pc, false) && $kept === $stored(6)
);
$lines = $log->take();
$t->check('and the log says so', 1 === count($lines) && false !== strpos($lines[0], 'the write failed'));
$t->check('a mark that cannot be read is no mark', !UploadToken::askedAgain(1));
$got = $request(6, $pc, true);
$t->check(
    'a token that cannot be stored is not given out, and the old one is cleared',
    $empty === $got && '' === $stored(6)
);
$pdo->exec('ALTER TABLE `tasks` DROP COLUMN `taskUploadTokenHash`');
$t->check(
    'a clear that fails changes no answer',
    $empty === $request(6, $pc, true, $kept, false) && $empty === $request(6, $pc, true, $kept)
);

// The other token classes have the same seam.
$Task = new NewBootFakeModel(['id' => 6, 'reportTokenHash' => '']);
$t->check('a report token that cannot be stored is not given out', '' === ReportToken::forTask($Task, true));
$t->check(
    'a read token that cannot be stored is not saved on the task',
    false === ContentToken::storeTaskHash($Task, 'readTokenHash', $kept, ContentToken::defaultIo())
        && '' === (string)$Task->get('readTokenHash')
);
$io = TaskBootArm::defaultIo();
$t->check('the secrets release sees a failed write', -1 === $io['exec']('UPDATE `tasks` SET `taskBootIP` = :ip', [':ip' => $pc]));

$t->finish();
