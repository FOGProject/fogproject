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

    public function download(string $body, callable $receive): array
    {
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
    foreach (glob($root . '/{secrets,snapins,.fog-snapin-pick-snapins}/*', GLOB_BRACE) as $file) {
        unlink($file);
    }
    @rmdir($root . '/.fog-snapin-pick-snapins');
    rmdir($root . '/snapins');
    rmdir($root . '/secrets');
    rmdir($root);
});

$pdo = efdBoot('snapinpick');
$test = new FogChecks();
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
        return $control->download($fileBody, $receive);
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
        if ($event === 'OBJECT_SCOPE_CHECK' && $args['node'] === 'storagegroup') {
            $args['allowed'] = false;
        }
        return $this;
    }
};
$oldHooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
FogTestHarness::setStatic('FOGBase', 'HookManager', $scope);
$refused('destination storage group outside the scope is refused', static fn () => $submit(2));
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
$partial = $root . '/.fog-snapin-pick-snapins/' . $stopped['id'] . '.part';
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
$test->check('temporary files were removed', [] === glob($root . '/.fog-snapin-pick-snapins/*'));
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
$test->finish();
