<?php
/** Database and signed request contract of archive moves, with synthetic node outcomes. */

use FOG\Items\User;
use FOG\Managers\ImageArchiveManager;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\NodeWrites;
use FOG\Util\ImageMoveJob;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive move report: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';
$pdo = nodeReportRigOpen('archivemoveop');
$t = new FogChecks();
NodeWrites::useForTest(null, false);
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (1, 'archive-operator', 'fixture')");
$operator = new User(1);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $operator);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$GLOBALS['currentUser'] = $operator;
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'main')");
nodeReportRigNode($pdo, 1, 1, true);
nodeReportRigNode($pdo, 2, 1, false);
nodeReportRigImage($pdo, 10, 20);
nodeReportRigImage($pdo, 20, 1);
$pdo->exec('UPDATE images SET imageOSID = 9');
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1)');
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)"
    . " VALUES (5, 1, '/archive', '/archive', 1, 'abcd-1234')");
$row = $pdo->prepare("INSERT INTO imageArchive (iaID, iaImageID, iaNodeID, iaGeneration, iaState) VALUES (?, 10, 1, ?, 'archived')");
$row->execute([10, 10]);
$row->execute([11, 11]);

$dir = tempnam(sys_get_temp_dir(), 'archive-move-report-');
if (false === $dir || !unlink($dir) || !mkdir($dir, 0700)) {
    throw new \RuntimeException('Cannot create archive move report fixture');
}
register_shutdown_function(static function () use ($dir): void {
    @unlink($dir . '/owner.key');
    @unlink($dir . '/other.key');
    @rmdir($dir);
});
$keys = [1 => nodeReportRigKey($dir, 'owner.key'), 2 => nodeReportRigKey($dir, 'other.key')];
NodeIdentity::enroll([1], $keys[1][1]);
NodeIdentity::enroll([2], $keys[2][1]);
$path = '/fog/service/nodereport.php';
$send = static function (int $node, array $op) use ($keys, $path): array {
    $now = time();
    [$headers, $body] = nodeReportRigRequest($keys[$node][0], $keys[$node][2], $path,
        ['ops' => [['op' => 'archiveMove'] + $op]], $now);
    [$code, $out] = NodeReportEndpoint::handle($headers, 'POST', $path, $body, $now);
    return 200 === $code ? $out['results'][0] : ['ok' => false];
};
$take = static function () use ($send): array {
    return $send(1, ['kind' => 'take', 'nodes' => [1]]);
};
$report = static function (array $work, string $outcome, int $node = 1) use ($send): array {
    return $send($node, ['kind' => 'report', 'id' => $work['id'], 'revision' => $work['revision'], 'outcome' => $outcome]);
};
$bindings = static function () use ($pdo): array {
    return $pdo->query('SELECT iaGeneration, iaPathID FROM imageArchive ORDER BY iaGeneration')->fetchAll(\PDO::FETCH_KEY_PAIR);
};

ImageMoveJob::request(10, 1, 5, ImageMoveJob::ARCHIVES, 0);
$t->check('another signing key cannot take the job', empty($send(2, ['kind' => 'take', 'nodes' => [1]])['ok']));
$inspect = $take()['work'];
$t->check('assignment identifies only work for the selected generation', 10 === $inspect['generation'] && 'inspect' === $inspect['step']);
$t->check('another signing key cannot report an outcome', empty($report($inspect, 'new', 2)['ok']));
$t->check('the assigned node can report observed destination state', !empty($report($inspect, 'new')['ok']));
$copy = $take()['work'];
$t->check('copy failure preserves the source and enables operator retry', !empty($report($copy, 'failed')['ok'])
    && [10 => null, 11 => null] === $bindings() && !empty(ImageMoveJob::status(10)['canRetry']));
ImageMoveJob::retry(10);
$resumed = $take()['work'];
$t->check('retry assigns the same copy at a new revision and rejects late success', 10 === $resumed['generation']
    && 'copy' === $resumed['step'] && $resumed['revision'] > $copy['revision'] && empty($report($copy, 'done')['ok']));
$copy = $resumed;
$t->check('success of one copy does not change archive bindings', !empty($report($copy, 'done')['ok']) && [10 => null, 11 => null] === $bindings());

(new ImageArchiveManager())->markTrimmed([11]);
$row->execute([12, 12]);
$inspect = $take()['work'];
$t->check('retention is skipped and a newly archived generation is assigned', 12 === $inspect['generation'] && 'inspect' === $inspect['step']);
$t->check('the new generation has its own server-assigned copy', !empty($report($inspect, 'present')['ok']));
$copy = $take()['work'];
$t->check('a late completion for an older revision cannot complete the new copy', empty($report($inspect, 'done')['ok']));
$t->check('copy outcome for the selected generation', !empty($report($copy, 'done')['ok']));

$pdo->exec("INSERT INTO imageRestore (irSourceImageID, irGeneration, irNewImageID, irState) VALUES (10, 12, 20, 'queued')");
$t->check('an open restore waits before cutover', null === $take()['work'] && [10 => null, 11 => null, 12 => null] === $bindings());
$pdo->exec('DELETE FROM imageRestore WHERE irSourceImageID = 10');
foreach ([10, 12] as $generation) {
    $verify = $take()['work'];
    $t->check("verify generation $generation before cutover", $generation === $verify['generation'] && 'verify' === $verify['step']
        && !empty($report($verify, 'done')['ok']));
}
$pdo->exec('CREATE TRIGGER archive_binding_rollback BEFORE UPDATE ON imageArchive FOR EACH ROW BEGIN'
    . " IF NEW.iaGeneration = 12 AND NEW.iaPathID = 5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rollback fixture'; END IF; END");
$t->check('a rejected second update rolls back the first archive binding', empty($take()['ok'])
    && [10 => null, 11 => null, 12 => null] === $bindings());
$pdo->exec('DROP TRIGGER archive_binding_rollback');
$t->check('cutover updates only the two still-archived rows', null === $take()['work']
    && [10 => 5, 11 => null, 12 => 5] === array_map(static function ($id): ?int { return null === $id ? null : (int)$id; }, $bindings()));
ImageMoveJob::cancel(10);
$t->check('cancel after cutover keeps the authoritative destination', 5 === (int)$bindings()[12]);
$t->finish();
