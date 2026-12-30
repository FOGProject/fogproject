<?php

/** Exercise the real pick worker, permissions and filesystem with a synthetic peer. */
use FOG\Auth\Authorization;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Service\RemoteSnapinPick;
use FOG\Util\RemoteSecret;

final class RemoteSnapinPickWire
{
    /** @var callable|null */
    public $onDownload;

    public bool $interrupted = false;

    /** The status of the catalog and grant answers; 0 is the normal one. */
    public int $status = 0;

    public int $downloads = 0;

    /** The curl options of the last download. */
    public array $options = [];

    public function download(string $body, callable $receive): array
    {
        $this->downloads++;
        if ($this->onDownload !== null) {
            ($this->onDownload)();
        }
        $accepted = $receive($this->interrupted ? substr($body, 0, 3) : $body, 200);
        return ['status' => 200, 'error' => $accepted && !$this->interrupted ? '' : 'aborted'];
    }
}

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';
$root = tempnam(sys_get_temp_dir(), 'snapin-pick-') . '.d';
unlink(substr($root, 0, -2));
mkdir($root . '/secrets', 0700, true);
mkdir($root . '/snapins', 0700);
define('FOG_PKI_DIR', $root);
file_put_contents($root . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
register_shutdown_function(static function () use ($root): void {
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                $remove($path . '/' . $name);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $remove($root);
});
$stage = $root . '/snapins/.fog-snapin-pick';
// The real child, without setpriv. $root/child.json changes what it sees:
// "free" bytes, its "uid", "swap": another file takes the staging name just
// before the link, and "upload": another file takes the final name after it.
file_put_contents($root . '/child.php', '<?php
require ' . var_export(dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php', true) . ';
$set = json_decode((string)@file_get_contents(__DIR__ . "/child.json"), true) ?: [];
$child = new ImagePullChild(STDIN, STDOUT);
if (isset($set["free"])) {
    $child->freeOf = function () use ($set) { return $set["free"]; };
}
if (isset($set["uid"])) {
    $child->uid = $set["uid"];
}
if (isset($set["swap"])) {
    $child->link = function ($from, $to) {
        unlink($from);
        file_put_contents($from, "planted");
        return link($from, $to);
    };
}
if (isset($set["upload"])) {
    $child->link = function ($from, $to) {
        $linked = link($from, $to);
        unlink($to);
        file_put_contents($to, "uploaded");
        return $linked;
    };
}
exit($child->run());
');
$childSees = static function (array $set) use ($root): void {
    file_put_contents($root . '/child.json', json_encode($set));
};

$pdo = efdBoot('snapinpick');
$test = new FogChecks();
RemoteSnapinPick::$puller = static fn (): ImagePull => new class($root . '/child.php') extends ImagePull {
    private string $childFile;

    public function __construct(string $childFile)
    {
        $this->childFile = $childFile;
        // Never used: childCommand() starts the child as the test's own user.
        $account = ['uid' => 4242, 'gid' => 4242, 'name' => 'fixture', 'dir' => '/'];
        parent::__construct($account, '/usr/bin/setpriv', [], $childFile, static function (): void {
        });
    }

    protected function childCommand(): array
    {
        return [PHP_BINARY, $this->childFile];
    }
};
$step = require __DIR__ . '/../packages/web/commons/schema-named/gh3089-remote-snapin-pick.php';
foreach ([1, 2] as $run) {
    foreach ($step['run']() as $statement) {
        $test->check('pick migration is repeatable', is_string($statement) ? false !== $pdo->exec($statement) : $statement() === true);
    }
}
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$pdo->prepare("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher) VALUES
    (1,'Source A','https://source.example.test/fog',?,?),(2,'Source B','https://source.example.test/fog',?,?)")
    ->execute([$pin, RemoteSecret::encrypt('test-pairing'), $pin, RemoteSecret::encrypt('test-pairing')]);
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (9,'Fixture storage')");
$pdo->prepare("INSERT INTO nfsGroupMembers (ngmID,ngmGroupID,ngmMemberName,ngmIsMasterNode,ngmHostname,ngmIsEnabled,ngmRootPath,ngmFTPPath,ngmUser,ngmPass,ngmSnapinPath)
    VALUES (9,9,'Fixture master',1,'192.0.2.9',1,'/images','/images','fixture','fixture',?)")->execute([$root . '/snapins']);
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (1,'Snapin operator')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'remoteserver.edit'),(1,'snapin.create'),(1,'storagenode.view')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1)');
FogTestHarness::setStatic('FOGBase', 'ips', ['192.0.2.9']);
Authorization::resetCache();
RemotePull::$resolver = static fn (): array => ['192.0.2.4'];

$bytes = 'test snapin';
$fileBody = $bytes;
$control = new RemoteSnapinPickWire();
$wire = ['id' => 17, 'name' => 'Fixture', 'size' => strlen($bytes), 'sha512' => hash('sha512', $bytes), 'hasArguments' => true];
ImagePull::$fetcher = static function ($url, $options, $receive) use (&$wire, &$fileBody, $control, $pin): array {
    if (substr($url, -16) === 'kind=peer-snapin') {
        $control->options = $options;
        return $control->download($fileBody, $receive);
    }
    if ($control->status) {
        $receive('{}', $control->status);
        return ['status' => $control->status, 'error' => 'aborted'];
    }
    $item = $wire + ['args' => 'PRIVATE_SOURCE_CANARY'];
    $grant = strpos($url, '/snapintransfer/') !== false;
    $reply = $grant
        ? ['snapin' => $item, 'url' => 'https://storage.example.test/fog/service/content.php?kind=peer-snapin',
            'pin' => $pin, 'token' => 'fogsnapin_' . str_repeat('a', 64)]
        : ['data' => [$item + ['transferable' => true]], 'next' => null];
    $status = $grant ? 201 : 200;
    return ['status' => $status, 'error' => $receive(json_encode($reply), $status) ? '' : 'aborted'];
};
$test->check('only catalog fields reach the caller', false === strpos(json_encode(RemoteSnapinPick::catalog(1, 0)), 'PRIVATE_SOURCE_CANARY'));
$input = [
    'sourceName' => $wire['name'], 'sourceHash' => $wire['sha512'],
    'name' => 'Local fixture', 'file' => 'fixture.bin', 'group' => '9',
    'run' => 'example', 'type' => '0', 'args' => 'LOCAL_ARGUMENT',
];
$submit = static fn (int $peer, array $fields = []): array => RemoteSnapinPick::queue($peer, 17, $fields + $input);
$job = $submit(1);
$test->check('an identical pending pick is returned', $job === $submit(1));
RemoteSnapinPick::runOne();
$snapin = $pdo->query("SELECT * FROM snapins WHERE sName='Local fixture'")->fetch(\PDO::FETCH_ASSOC);
$test->check('the original bytes are published', $bytes === @file_get_contents($root . '/snapins/fixture.bin'));
$test->check('the local ID is independent and execution and sharing are disabled', $snapin
    && (int)$snapin['sID'] !== 17 && !(int)$snapin['sEnabled'] && !(int)$snapin['sAllowRemotePull']
    && (int)$snapin['sReplicate'] === 1);
$test->check('the published file inherits directory ownership and has readable native permissions',
    fileowner($root . '/snapins/fixture.bin') === fileowner($root . '/snapins')
    && filegroup($root . '/snapins/fixture.bin') === filegroup($root . '/snapins')
    && (fileperms($root . '/snapins/fixture.bin') & 0777) === 0644);
$test->check('disabled picks replicate to nodes in their own group only',
    RemoteSnapinPick::disabledCopiesInGroup(9) === [(int)($snapin['sID'] ?? 0)]
    && RemoteSnapinPick::disabledCopiesInGroup(10) === []);
$pdo->exec("UPDATE snapins SET sReplicate=0 WHERE sName='Local fixture'");
$test->check('turning off native replication excludes a disabled pick', [] === RemoteSnapinPick::disabledCopiesInGroup(9));
$pdo->exec("UPDATE snapins SET sReplicate=1 WHERE sName='Local fixture'");
$test->check('only local arguments are saved and no task was created', $snapin && 'LOCAL_ARGUMENT' === $snapin['sArgs']
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM snapinTasks')->fetchColumn());
$test->check('a repeat returns the completed link', $submit(1) === ['id' => $job['id'], 'state' => 'complete']);
$refused = static function (string $label, callable $call) use ($test): void {
    try {
        $call();
        $test->check($label, false);
    } catch (\RuntimeException | \InvalidArgumentException $error) {
        $test->check($label, true);
    }
};
foreach (['remoteserver.edit', 'snapin.create'] as $permission) {
    $pdo->prepare('DELETE FROM rolePermissions WHERE rpName=?')->execute([$permission]);
    Authorization::resetCache();
    $refused('missing ' . $permission . ' refuses the request', static fn () => $submit(2));
    $pdo->prepare('INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,?)')->execute([$permission]);
}
Authorization::resetCache();
$scope = new class {
    /** The one record that is hidden, as class:ID. */
    public string $hide = '';

    public function hasListeners($event): bool
    {
        return $event === 'OBJECT_SCOPE_CHECK';
    }

    public function listenerCount($event): int
    {
        return (int)$this->hasListeners($event);
    }

    public function processEvent($event, $args = [])
    {
        if ($event === 'OBJECT_SCOPE_CHECK' && $this->hide === $args['node'] . ':' . $args['id']) {
            $args['allowed'] = false;
        }
        return $this;
    }
};
$oldHooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$answer = static function (array $fields) use ($submit): array {
    try {
        return $submit(2, $fields + ['name' => 'Hidden', 'file' => 'hidden.bin']);
    } catch (\RuntimeException $error) {
        return [$error->getCode(), $error->getMessage()];
    }
};
$test->check('the storage group is offered while nothing hides it', [9] === array_column(RemoteSnapinPick::groups(), 'id'));
FogTestHarness::setStatic('FOGBase', 'HookManager', $scope);
// A hidden group or master node reads as a missing group (#4174).
$missing = $answer(['group' => '99']);
foreach (['storagegroup:9', 'storagenode:9'] as $hide) {
    $scope->hide = $hide;
    $got = $answer([]);
    $test->check("hidden $hide: a pick has the answer of a missing group: " . json_encode([$got, $missing]), 409 === $got[0] && $got === $missing
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteSnapins WHERE rspServerID=2')->fetchColumn());
    $test->check("hidden $hide: the group is not offered", [] === RemoteSnapinPick::groups());
    // Hidden after the request: the worker writes nothing, before or after the download.
    foreach (['before' => $control->downloads, 'during' => $control->downloads + 1] as $when => $downloads) {
        $scope->hide = '';
        $answer([]);
        if ('before' === $when) {
            $scope->hide = $hide;
        } else {
            $control->onDownload = static function () use ($scope, $hide): void {
                $scope->hide = $hide;
            };
        }
        RemoteSnapinPick::runOne();
        $control->onDownload = null;
        $ended = $pdo->query('SELECT rspState,rspMessage FROM remoteSnapins WHERE rspServerID=2')->fetch(\PDO::FETCH_NUM);
        $test->check("hidden $hide $when the download: the worker writes no snapin: " . json_encode($ended), ['failed', $missing[1]] === $ended
            && $downloads === $control->downloads && !file_exists($root . '/snapins/hidden.bin')
            && 0 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='Hidden'")->fetchColumn());
        // A stored message can name the folder of the master node.
        $pdo->exec("UPDATE remoteSnapins SET rspMessage='No space on /hidden' WHERE rspServerID=2");
        $read = array_column(RemoteSnapinPick::status(2), 'rspMessage', 'rspState');
        $test->check("hidden $hide: the status has no message: " . json_encode($read), ('storagegroup:9' === $hide ? [] : ['failed' => '']) === $read);
        $scope->hide = '';
        $test->check('the status has the message while nothing hides it',
            ['failed' => 'No space on /hidden'] === array_column(RemoteSnapinPick::status(2), 'rspMessage', 'rspState'));
        $pdo->exec('DELETE FROM remoteSnapins WHERE rspServerID=2');
    }
}
FogTestHarness::setStatic('FOGBase', 'HookManager', $oldHooks);
$refused('a local name conflict is refused', static fn () => $submit(2, ['file' => 'new.bin']));
$refused('an existing file is refused', static fn () => $submit(2, ['name' => 'Another']));
$refused('the staging directory name is reserved', static fn () => $submit(2, ['name' => 'Reserved', 'file' => '.fog-snapin-pick']));
$wire['name'] = 'Changed';
$refused('a changed source name does not replace the link', static fn () => $submit(1, ['sourceName' => 'Changed']));
$wire['name'] = $input['sourceName'];
$wire['sha512'] = hash('sha512', 'changed');
$refused('a changed source hash does not replace the file', static fn () => $submit(1, ['sourceHash' => $wire['sha512']]));
$wire['sha512'] = $input['sourceHash'];
foreach (['hash' => str_repeat('X', strlen($bytes)), 'size' => 'short'] as $label => $wrong) {
    $fileBody = $wrong;
    $submit(2, ['name' => 'Rejected', 'file' => 'rejected.bin']);
    RemoteSnapinPick::runOne();
    $test->check('wrong ' . $label . ' leaves no file or local snapin',
        !file_exists($root . '/snapins/rejected.bin') && 0 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='Rejected'")->fetchColumn());
}
$fileBody = $bytes;
$control->interrupted = true;
$submit(2, ['name' => 'Interrupted', 'file' => 'interrupted.bin']);
RemoteSnapinPick::runOne();
$test->check('an interrupted transfer leaves no target', !file_exists($root . '/snapins/interrupted.bin')
    && $pdo->query('SELECT rspState FROM remoteSnapins WHERE rspServerID=2')->fetchColumn() === 'failed');
$control->interrupted = false;
$stopped = $submit(2, ['name' => 'Stopped', 'file' => 'stopped.bin']);
$partial = $stage . '/' . $stopped['id'] . '.part';
mkdir($stage, 0700);
file_put_contents($partial, 'unfinished');
$pdo->prepare("UPDATE remoteSnapins SET rspState='running' WHERE rspID=?")->execute([$stopped['id']]);
RemoteSnapinPick::runOne();
$test->check('worker recovery discards a stopped pick', !file_exists($partial) && !file_exists($root . '/snapins/stopped.bin'));
$control->onDownload = static function () use ($pdo): void {
    $pdo->exec("DELETE FROM rolePermissions WHERE rpName='snapin.create'");
};
$submit(2, ['name' => 'Revoked', 'file' => 'revoked.bin']);
RemoteSnapinPick::runOne();
$test->check('permissions lost during a download prevent publication', !file_exists($root . '/snapins/revoked.bin')
    && $pdo->query('SELECT rspState FROM remoteSnapins WHERE rspServerID=2')->fetchColumn() === 'failed');
$test->check('the empty staging folder is removed after each job', !file_exists($stage));
$test->check('arguments do not appear in audit rows', false === strpos(json_encode($pdo->query('SELECT alText FROM auditLog')->fetchAll()), 'ARGUMENT')
    && false === strpos(json_encode($pdo->query('SELECT alText FROM auditLog')->fetchAll()), 'PRIVATE_SOURCE_CANARY'));
$pdo->exec('DELETE FROM remoteServers WHERE rsID=1');
$test->check('pair deletion drops only the link', 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteSnapins WHERE rspServerID=1')->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='Local fixture'")->fetchColumn());
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'snapin.create')");
Authorization::resetCache();
$control->onDownload = null;
$refused('a new pairing does not claim an existing Snapin by name or hash', static fn () => $submit(2));
$again = $submit(2, ['name' => 'Second peer', 'file' => 'second.bin']);
RemoteSnapinPick::runOne();
$test->check('another pairing can pick the same source ID into a new local Snapin',
    1 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='Second peer'")->fetchColumn());
$pdo->prepare('DELETE FROM snapins WHERE sName=?')->execute(['Second peer']);
$test->check('local Snapin deletion removes its association', 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteSnapins WHERE rspID=' . $again['id'])->fetchColumn());

// The review of #3906. Each pick below is of server 2, with its own name.
$row = static fn (): array => $pdo->query('SELECT rspState,rspMessage FROM remoteSnapins WHERE rspServerID=2')->fetch(\PDO::FETCH_NUM) ?: [];
$snapins = static function (string $name) use ($pdo): int {
    $count = $pdo->prepare('SELECT COUNT(*) FROM snapins WHERE sName=?');
    $count->execute([$name]);
    return (int)$count->fetchColumn();
};
$pick = static function (string $name) use ($submit, $pdo): int {
    // One check that fails must not change the next.
    $pdo->exec('DELETE FROM remoteSnapins WHERE rspServerID=2');
    return $submit(2, ['name' => $name, 'file' => strtolower($name) . '.bin'])['id'];
};
$file = static fn (string $name): string => $root . '/snapins/' . strtolower($name) . '.bin';
$forget = static function (string $name) use ($pdo): void {
    $pdo->prepare('DELETE FROM snapins WHERE sName=?')->execute([$name]);
};
$refusal = static function (callable $call): string {
    try {
        $call();
    } catch (\Exception $error) {
        return $error->getMessage();
    }
    return '';
};

// 1. A changed staging folder or file is never published.
$outside = $root . '/outside';
mkdir($outside);
file_put_contents($outside . '/victim', 'outside');
$swaps = [
    'Swapdir' => static function (string $part) use ($stage, $outside): void {
        rename($stage, $outside . '/moved');
        symlink($outside, $stage);
        link($outside . '/victim', $outside . '/' . $part);
    },
    'Swaplink' => static function (string $part) use ($stage, $outside): void {
        unlink($stage . '/' . $part);
        symlink($outside . '/victim', $stage . '/' . $part);
    },
    'Swapfile' => static function (string $part) use ($stage): void {
        unlink($stage . '/' . $part);
        file_put_contents($stage . '/' . $part, 'planted');
    },
];
foreach ($swaps as $name => $swap) {
    $part = $pick($name) . '.part';
    $control->onDownload = static fn () => $swap($part);
    RemoteSnapinPick::runOne();
    $test->check("$name: nothing is published", !file_exists($file($name)) && !is_link($file($name)) && 0 === $snapins($name));
    $test->check("$name: the job says another file took its place",
        'failed' === ($row()[0] ?? '') && false !== strpos($row()[1], 'Another file was put in place'));
    if (is_link($stage)) {
        unlink($stage);
    }
}
$control->onDownload = null;
$childSees(['swap' => true]);
$pick('Swaplate');
RemoteSnapinPick::runOne();
$test->check('a swap between the check and the link: the published name is compared and removed',
    !file_exists($file('Swaplate')) && 0 === $snapins('Swaplate') && 'failed' === $row()[0]);
$childSees(['upload' => true]);
$pick('Uploaded');
RemoteSnapinPick::runOne();
$test->check('an upload that takes the name just after the link keeps its file, and the pick fails',
    'uploaded' === @file_get_contents($file('Uploaded')) && 0 === $snapins('Uploaded') && 'failed' === $row()[0]
    && false !== strpos($row()[1], 'Another file took the name'));
$childSees([]);
symlink($outside, $stage);
$part = $pick('Linkdir') . '.part';
RemoteSnapinPick::runOne();
$test->check('a symlink that waits at the staging folder is replaced, not followed',
    'complete' === $row()[0] && $bytes === @file_get_contents($file('Linkdir')) && !is_link($stage)
    && !file_exists($outside . '/' . $part) &&'outside' === file_get_contents($outside . '/victim'));
if (is_link($stage)) {
    unlink($stage);
}
$forget('Linkdir');
$part = $pick('Taken') . '.part';
$control->onDownload = static function () use ($file): void {
    file_put_contents($file('Taken'), 'uploaded meanwhile');
};
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a file that takes the name during the download keeps its bytes',
    'uploaded meanwhile' === file_get_contents($file('Taken')) && 'failed' === $row()[0]);
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/RemoteSnapinPick.php');
$test->check('the root worker opens, changes and removes no path itself',
    0 === preg_match('/(?<![\w>:$])\\\\?(chown|chmod|chgrp|lchown|lchgrp|fopen|file_put_contents|link|symlink|unlink|mkdir|rmdir|rename|copy|touch|opendir|scandir|glob)\s*\(/', $source));

// 2. What an installer run or an admin leaves of the staging folder.
@mkdir($stage);
chmod($stage, 0775);
$part = $pick('Loose') . '.part';
$mode = 0;
$control->onDownload = static function () use ($stage, &$mode): void {
    clearstatcache();
    $mode = fileperms($stage) & 07777;
};
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a staging folder of the storage account with mode 0775 is made private and used', 0700 === $mode && 'complete' === $row()[0]);
clearstatcache();
$test->check('it is removed after the job', !file_exists($stage));
$forget('Loose');
@mkdir($stage, 0700);
$childSees(['uid' => fileowner($stage) + 1]);
$pick('Foreign');
RemoteSnapinPick::runOne();
$test->check('a staging folder of another account is refused', 'failed' === $row()[0] && false !== strpos($row()[1], 'temporary folder'));
$childSees([]);

// 4. The answer to the COMMIT gets lost.
$lossy = new class extends \FOG\Db\PDODB {
    /** '' for a normal database; 'after' or 'before' the COMMIT. */
    public string $lose = '';

    /** Whether the read that follows fails too. */
    public bool $blind = false;

    private bool $lost = false;

    public function transaction(callable $work)
    {
        // Only the transaction of the pick, not the one that takes back an old
        // delete before it.
        $scope = (new \ReflectionFunction($work))->getClosureScopeClass();
        if ($this->lose === '' || $scope === null || $scope->getName() !== RemoteSnapinPick::class) {
            return parent::transaction($work);
        }
        $when = $this->lose;
        $this->lose = '';
        try {
            parent::transaction(static function () use ($work, $when): void {
                $work();
                if ($when === 'before') {
                    throw new \PDOException('server has gone away');
                }
            });
        } finally {
            $this->lost = $this->blind;
        }
        throw new \PDOException('server has gone away');
    }

    public function link()
    {
        if ($this->lost) {
            throw new \PDOException('no connection');
        }
        return parent::link();
    }

    public function restore(): void
    {
        $this->lost = $this->blind = false;
        $this->lose = '';
    }
};
$plain = FogTestHarness::getStatic('FOGBase', 'DB');
FogTestHarness::setStatic('FOGBase', 'DB', $lossy);
$pick('Lostanswer');
$lossy->lose = 'after';
RemoteSnapinPick::runOne();
$test->check('a lost COMMIT answer keeps the published file and the snapin',
    $bytes === @file_get_contents($file('Lostanswer')) && 1 === $snapins('Lostanswer') && 'complete' === $row()[0]);
$lossy->restore();
$forget('Lostanswer');
foreach (['after' => 'complete', 'before' => 'failed'] as $when => $state) {
    $name = 'Blind' . $when;
    $part = $stage . '/' . $pick($name) . '.part';
    $lossy->lose = $when;
    $lossy->blind = true;
    $threw = '' !== $refusal([RemoteSnapinPick::class, 'runOne']);
    $test->check("COMMIT lost ($when) and no read: nothing is deleted", $threw && file_exists($part) && file_exists($file($name)));
    $lossy->restore();
    // The lock of the lost pass goes with its connection.
    $pdo->query('SELECT RELEASE_ALL_LOCKS()')->fetchAll();
    RemoteSnapinPick::runOne();
    clearstatcache();
    $kept = $state === 'complete';
    $test->check("COMMIT lost ($when): the next pass ends it as $state",
        $state === $row()[0] && $kept === file_exists($file($name)) && (int)$kept === $snapins($name) && !file_exists($part));
    $forget($name);
}
FogTestHarness::setStatic('FOGBase', 'DB', $plain);

// 5. The pairing is turned off.
$pick('Offduring');
$control->onDownload = static function () use ($pdo): void {
    $pdo->exec('UPDATE remoteServers SET rsEnabled=0 WHERE rsID=2');
};
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a pairing that is turned off during the download publishes nothing',
    !file_exists($file('Offduring')) && ['failed', 'The pairing is turned off.'] === $row());
$pdo->exec('UPDATE remoteServers SET rsEnabled=1 WHERE rsID=2');
$pick('Offbefore');
$pdo->exec('UPDATE remoteServers SET rsEnabled=0 WHERE rsID=2');
$downloads = $control->downloads;
RemoteSnapinPick::runOne();
$test->check('a pairing that is off at the start downloads nothing',
    $downloads === $control->downloads && ['failed', 'The pairing is turned off.'] === $row());
$pdo->exec('UPDATE remoteServers SET rsEnabled=1 WHERE rsID=2');

// 6. A new token for the pairing (#4405) stops the picks that wait or run. The
// box of Replace token says so.
$newToken = static function (string $token) use ($pdo): void {
    $pdo->prepare('UPDATE remoteServers SET rsTokenCipher=? WHERE rsID=2')->execute([RemoteSecret::encrypt($token)]);
};
$pick('Tokenwaits');
$newToken('second-pairing');
$downloads = $control->downloads;
RemoteSnapinPick::runOne();
$test->check('a new token stops a pick that waits, before the download: ' . json_encode($row()),
    $downloads === $control->downloads && ['failed', 'The pairing or storage master changed.'] === $row() && !file_exists($file('Tokenwaits')));
$pick('Tokenruns');
$control->onDownload = static fn () => $newToken('third-pairing');
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a new token stops a pick that runs, and publishes nothing: ' . json_encode($row()),
    $downloads + 1 === $control->downloads && ['failed', 'The pairing changed during the download.'] === $row()
    && !file_exists($file('Tokenruns')) && 0 === $snapins('Tokenruns'));
$pick('Tokenagain');
RemoteSnapinPick::runOne();
$test->check('a pick that is made after the new token works', 'complete' === $row()[0] && $bytes === @file_get_contents($file('Tokenagain')));
$forget('Tokenagain');
// The next part needs the row of a failed job.
$pick('Offbefore');
$pdo->exec('UPDATE remoteServers SET rsEnabled=0 WHERE rsID=2');
RemoteSnapinPick::runOne();
$pdo->exec('UPDATE remoteServers SET rsEnabled=1 WHERE rsID=2');

// 7. What a stopped worker left of jobs that have no row.
$failed = (int)$pdo->query('SELECT rspID FROM remoteSnapins WHERE rspServerID=2')->fetchColumn();
@mkdir($stage, 0700);
foreach ([90001 => 'left.bin', 90002 => 'named.bin'] as $id => $name) {
    file_put_contents($stage . "/$id.part", "bytes $id");
    link($stage . "/$id.part", $root . '/snapins/' . $name);
}
file_put_contents($stage . '/90003.part', 'bytes');
file_put_contents($root . '/snapins/other.bin', 'bytes');
file_put_contents($stage . "/$failed.part", 'of a job with a row');
$pdo->exec("INSERT INTO snapins (sName,sFilePath,sArgs) VALUES ('Names it','named.bin','')");
RemoteSnapinPick::runOne();
clearstatcache();
$test->check('staging files without a row are removed', [$stage . "/$failed.part"] === glob($stage . '/*.part'));
$test->check('the published file of such a job is removed', !file_exists($root . '/snapins/left.bin'));
$test->check('a published file that a snapin names stays', 'bytes 90002' === @file_get_contents($root . '/snapins/named.bin'));
$test->check('a file that is not the staged one stays', 'bytes' === @file_get_contents($root . '/snapins/other.bin'));
@unlink($stage . "/$failed.part");
$part = $stage . '/' . $pick('Unpaired') . '.part';
$control->onDownload = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM remoteServers WHERE rsID=2');
};
RemoteSnapinPick::runOne();
$control->onDownload = null;
clearstatcache();
$pdo->prepare("REPLACE INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher) VALUES (2,'Source B','https://source.example.test/fog',?,?)")
    ->execute([$pin, RemoteSecret::encrypt('test-pairing')]);
$test->check('a pairing that is deleted during the download leaves nothing', !file_exists($part) && !file_exists($file('Unpaired')) && 0 === $snapins('Unpaired'));

// 8. Too little space.
$childSees(['free' => 1000]);
$pick('Nospace');
$downloads = $control->downloads;
RemoteSnapinPick::runOne();
$childSees([]);
$test->check('too little free space stops the pick before the download, with the reason in the job',
    $downloads === $control->downloads && 'failed' === $row()[0] && false !== strpos($row()[1], 'Not enough free space'));

// 9. No limit on the whole transfer; the low-speed limit stays.
$test->check('a download has a low-speed limit and no total limit',
    !isset($control->options[CURLOPT_TIMEOUT]) && ImagePull::LOW_SPEED_TIME === $control->options[CURLOPT_LOW_SPEED_TIME]);

// 10. A control character in the name.
$message = $refusal(static fn () => $submit(2, ['name' => "Bell\x07name", 'file' => 'bell.bin']));
$test->check('a name with a control character is refused at the request, with the reason', false !== strpos($message, 'control character') && false !== strpos($message, 'Bell\\ana'));

// 11. What the page needs to compare, and the three refusals of a source.
$pick('Compared');
RemoteSnapinPick::runOne();
$pdo->exec("UPDATE snapins SET sName='Renamed here' WHERE sName='Compared'");
$status = RemoteSnapinPick::status(2)[0];
$test->check('a user without snapin.view gets no name of the local snapin', '' === $status['sName']
    && false === strpos(json_encode($status), 'Renamed here') && 'complete' === $status['rspState']);
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'snapin.view')");
Authorization::resetCache();
$status = RemoteSnapinPick::status(2)[0];
$test->check('the list has the picked name, the hash and the local snapin', $wire['name'] === $status['rspSourceName']
    && $wire['sha512'] === $status['rspHash'] && 'Renamed here' === $status['sName'] && (int)$status['rspLocalID'] > 0);
$was = $wire['name'];
$wire['name'] = 'Changed there';
$message = $refusal(static fn () => $submit(2, ['sourceName' => 'Changed there', 'name' => 'Again', 'file' => 'again.bin']));
$wire['name'] = $was;
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/RemoteServerManagement.php');
$test->check('a pick of a changed source says what to do, in the words of the page',
    'Changed on the remote server. Delete the local snapin to pick it again.' === $message
    && false !== strpos($page, "'snapin-pick-changed' => _('$message')"));
$message = $refusal(static fn () => $submit(2, ['sourceName' => 'Another name', 'name' => 'Again', 'file' => 'again.bin']));
$test->check("a pick of another name says Refresh, the button of the list: $message", false !== strpos($message, 'Select Refresh'));
foreach ([401 => 'or its user is disabled. Check both on the source, or save a new token', 404 => 'too old',
    403 => 'snapintransfer.pull. To save another token here, select Replace token on this server\'s card.'] as $code => $want) {
    $control->status = $code;
    $message = $refusal(static fn () => RemoteSnapinPick::catalog(2, 0));
    $test->check("HTTP $code of the source says what is wrong: $message", false !== strpos($message, $want));
}
$control->status = 404;
$message = $refusal(static fn () => $submit(2, ['name' => 'Gone', 'file' => 'gone.bin']));
$test->check('HTTP 404 of a grant does not call the source too old', '' !== $message && false === strpos($message, 'too old'));
$control->status = 0;

// 12. A snapin in Recently Deleted needs the file name (#3910). Its file is on
// the node in the first case, as after a normal delete. Then it is gone.
$bin = static function () use ($pdo): void {
    $pdo->exec("INSERT INTO deletedObjects (doType,doObjectID,doName,doDeletedAt,doSnapshot,doFilePath,doFileGroups)
        VALUES ('snapin',777,'Secret','2000-01-01 00:00:00','{}','binned.bin','[9]')");
};
$jobs = static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM remoteSnapins WHERE rspServerID=2')->fetchColumn();
$needs = ' in Recently Deleted still needs the file binned.bin. Delete it there for good, or use another file name.';
$bin();
file_put_contents($file('Binned'), 'of the deleted snapin');
foreach (['a file' => 'of the deleted snapin', 'the name of a gone file' => false] as $what => $kept) {
    $message = $refusal(static fn () => $pick('Binned'));
    $test->check("$what that a deleted snapin needs is refused at the request, with what to do [$message]",
        'The snapin "Secret"' . $needs . ' The file is not replaced.' === $message && 0 === $jobs()
        && $kept === @file_get_contents($file('Binned')));
    @unlink($file('Binned'));
}
$pdo->exec("DELETE FROM rolePermissions WHERE rpName='snapin.view'");
Authorization::resetCache();
$message = $refusal(static fn () => $pick('Binned'));
$test->check("a user without snapin.view gets no name of it [$message]",
    0 === strpos($message, 'A snapin' . $needs) && false === strpos($message, 'Secret') && 0 === $jobs());
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'snapin.view')");
Authorization::resetCache();
$pdo->exec('DELETE FROM deletedObjects');
$pdo->exec('RENAME TABLE deletedObjects TO deletedObjectsGone');
$message = $refusal(static fn () => $pick('Binned'));
$pdo->exec('RENAME TABLE deletedObjectsGone TO deletedObjects');
$test->check("a failed read of Recently Deleted refuses [$message]",
    false !== strpos($message, 'The FOG error log has the cause') && 0 === $jobs());
$pick('Binned');
$control->onDownload = $bin;
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a delete during the download publishes nothing, and the job says why with no name of the snapin ' . json_encode($row()),
    'failed' === $row()[0] && 0 === strpos($row()[1], 'A snapin in Recently Deleted needs this file name')
    && false !== strpos($row()[1], 'the FOG error log has the cause.') && false === strpos($row()[1], 'Secret')
    && !file_exists($file('Binned')) && 0 === $snapins('Binned'));
$pdo->exec('DELETE FROM deletedObjects');
// If the check above failed, its snapin and file are there: take them away, so
// that the next check does not fail for that reason.
$forget('Binned');
@unlink($file('Binned'));
$pick('Binned');
RemoteSnapinPick::runOne();
$test->check('an entry that is gone refuses nothing', 'complete' === $row()[0] && $bytes === @file_get_contents($file('Binned')));
// An old delete of the same file name that still waits does not take the new
// file. One that runs now stops the pick.
$queued = static function (int $state) use ($pdo): void {
    $pdo->exec('DELETE FROM fileDeleteQueue');
    $pdo->exec("INSERT INTO fileDeleteQueue (fdqID,fdqPathName,fdqPathType,fdqStorageGroupID,fdqState)
        VALUES (1,'binned.bin','Snapin',9,$state)");
};
$state = static fn (): int => (int)$pdo->query('SELECT fdqState FROM fileDeleteQueue WHERE fdqID=1')->fetchColumn();
foreach ([3 => 'failed', 1 => 'complete'] as $before => $result) {
    $forget('Binned');
    @unlink($file('Binned'));
    $pick('Binned');
    $control->onDownload = static fn () => $queued($before);
    RemoteSnapinPick::runOne();
    $control->onDownload = null;
    $test->check("an old delete in state $before: the pick is $result " . json_encode([$row(), $state()]),
        $result === $row()[0] && ($before === 3 ? 3 : 5) === $state()
        && ($before === 1) === file_exists($file('Binned')));
}
$forget('Binned');
@unlink($file('Binned'));
$pick('Binned');
$control->onDownload = static function () use ($queued, $file): void {
    $queued(1);
    file_put_contents($file('Binned'), 'of a snapin deleted meanwhile');
};
RemoteSnapinPick::runOne();
$control->onDownload = null;
$test->check('a pick that is refused for a taken name leaves the old delete queued ' . json_encode([$row(), $state()]),
    'failed' === $row()[0] && 1 === $state() && 'of a snapin deleted meanwhile' === @file_get_contents($file('Binned')));
@unlink($file('Binned'));
$pdo->exec('DELETE FROM fileDeleteQueue');
// 13. The files that a stopped worker published stay for a snapin in Recently
// Deleted (#3910): a restore needs them.
$leave = static function () use ($stage, $root): void {
    // The worker removes the folder when it is empty.
    @mkdir($stage, 0700);
    foreach ([90011 => 'binned.bin', 90012 => 'unneeded.bin'] as $id => $name) {
        @unlink($root . '/snapins/' . $name);
        file_put_contents($stage . "/$id.part", "bytes $id");
        link($stage . "/$id.part", $root . '/snapins/' . $name);
    }
};
$left = static function () use ($root): array {
    clearstatcache();
    return array_map('file_exists', [$root . '/snapins/binned.bin', $root . '/snapins/unneeded.bin']);
};
// Only the deleted snapin names the file from here on.
$forget('Binned');
$leave();
$bin();
RemoteSnapinPick::runOne();
$test->check('a left file that a deleted snapin needs stays, and another one goes', [true, false] === $left());
$pdo->exec('DELETE FROM deletedObjects');
$leave();
$pdo->exec('RENAME TABLE deletedObjects TO deletedObjectsGone');
RemoteSnapinPick::runOne();
$pdo->exec('RENAME TABLE deletedObjectsGone TO deletedObjects');
$test->check('a failed read of Recently Deleted removes no left file', [true, true] === $left());
$test->check('the staged files are gone each time', [] === glob($stage . '/9001*.part'));
$test->finish();
