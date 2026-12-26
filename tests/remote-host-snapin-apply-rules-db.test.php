<?php
/**
 * Rules of the manual Apply of host Snapin assignments that a second writer can
 * break (#3089): two source servers, the Snapin limit, a person's own edit of a
 * received row, the audit row, the plugin event, and what is locked.
 *
 * Usage: FOG_TEST_DSN=... php tests/remote-host-snapin-apply-rules-db.test.php
 */
use FOG\Service\RemoteHostSnapinApply;
use FOG\Items\SnapinAssociation;
use FOG\Items\Host;
if (!getenv('FOG_TEST_DSN')) { echo "SKIP: FOG_TEST_DSN not set\n"; exit(0); }
require __DIR__ . '/lib/edit-field-db.php';
$db = efdBoot('hostsnapinrules');
$c = new FogChecks();
$A = str_repeat('a', 32); $B = str_repeat('b', 32); $L = str_repeat('c', 32);
$db->prepare('INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,?)')->execute([$L]);
$pin = base64_encode(hash('sha256', 'k', true));
$lock = static fn (): string => $pin;
$p = $db->prepare('INSERT INTO remoteApplyPeers (rapServerID,rapRemoteID,rapPin) VALUES (?,?,?)');
$p->execute([$A, 1, $pin]); $p->execute([$B, 2, $pin]);
foreach ([9, 10, 11, 12, 13] as $h) { $db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES ($h,'h$h','local')"); }
$hash = hash('sha512', 'x');
foreach ([21,22,23,24,25] as $s) { $db->exec("INSERT INTO snapins (sID,sName,sFilePath,sHash,sEnabled) VALUES ($s,'s$s','f$s','$hash',0)"); }
$l = $db->prepare("INSERT INTO remoteSnapins (rspServerID,rspSourceID,rspLocalID,rspSourceName,rspHash,rspUserID,rspGroupID,rspState) VALUES (?,?,?,?,?,1,1,'complete')");
$l->execute([1,31,21,'s21',$hash]); $l->execute([1,32,22,'s22',$hash]); $l->execute([2,31,23,'s23',$hash]);
$cat = [1=>[31=>['name'=>'s21','sha512'=>$hash],32=>['name'=>'s22','sha512'=>$hash]], 2=>[31=>['name'=>'s23','sha512'=>$hash]]];
$take = static function (int $peer, int $host, array $as, string $rev = '', array $conf = []) use ($A,$B,$L,$cat,$lock) {
    return RemoteHostSnapinApply::take($peer, $peer === 1 ? $A : $B, 500, ['serverId'=>$L,'type'=>'host','id'=>$host], $as, $cat[$peer], $lock, $rev, $conf);
};
$go = static function (int $peer, int $host, array $as) use ($take) {
    $v = $take($peer, $host, $as);
    $need = array_keys(array_filter($v['changes'], static fn ($x) => $x['confirm']));
    $take($peer, $host, $as, $v['review'], array_map('strval', $need));
    return array_keys($v['changes']);
};
// two peers
$go(1, 9, [31]); $go(2, 9, [31]);
$seen = [];
for ($i = 0; $i < 3; $i++) { $seen[] = implode(',', $go(1, 9, [31])); $seen[] = implode(',', $go(2, 9, [31])); }
$c->check('two peers converge', implode('', $seen) === '');
// limit blocks removal
$db->exec("INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence) VALUES (10,24,1),(10,25,2)");
$go(1, 10, [31, 32]);
// getSetting() keeps a value in memory, so a write by SQL alone can go unseen.
$limit = static function (string $value) use ($db): void {
    $db->exec("DELETE FROM globalSettings WHERE settingKey='FOG_SNAPIN_LIMIT'");
    $db->exec("INSERT INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory) VALUES ('FOG_SNAPIN_LIMIT','','$value','x')");
    FogTestHarness::setStatic('FOGBase', '_settingsCache', ['FOG_SNAPIN_LIMIT' => ['value' => $value, 'ts' => time()]]);
};
$limit('2');
try { $go(1, 10, [31]); $r = 'ok'; } catch (\Throwable $e) { $r = get_class($e) . ':' . $e->getMessage(); }
$c->check('a removal is allowed when the host is over the limit', $r === 'ok');
try { $go(1, 10, [31, 32]); $r = 0; } catch (\RuntimeException $e) { $r = $e->getCode(); }
$c->check('an addition over the limit is refused', $r === 409);
$limit('0');
// mark carried by an API style edit of the row
$go(1, 11, [31]);
$id = (int)$db->query('SELECT saID FROM snapinAssoc WHERE saHostID=11')->fetchColumn();
(new SnapinAssociation($id))->set('hostID', 12)->save();
$mark = static function (int $host) use ($db) {
    return $db->query('SELECT saRemoteOrigin, saRemoteSnapin FROM snapinAssoc WHERE saSnapinID=21 AND saHostID=' . $host)->fetch(\PDO::FETCH_NUM);
};
$c->check('an assignment that a person moved to another host belongs to this server',
    ['', 0] == $mark(12) && $take(1, 12, [])['changes'] === []);
// person assigns the same snapin explicitly by create
$go(1, 13, [31]);
try { (new SnapinAssociation())->set('hostID', 13)->set('snapinID', 21)->save(); } catch (\Throwable $e) { echo 'create: ', $e->getMessage(), "\n"; }
$c->check('an assignment that a person makes again belongs to this server', ['', 0] == $mark(13));
$go(1, 11, [31]);
$id = (int)$db->query('SELECT saID FROM snapinAssoc WHERE saHostID=11')->fetchColumn();
(new SnapinAssociation($id))->set('sequence', 7)->save();
$c->check('a new place in the order alone keeps the source', [$A, 31] == $mark(11));
// event + audit
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
/** @var \ArrayObject<string,mixed> $state */
$state = new \ArrayObject(['fired' => [], 'asked' => [], 'refused' => '']);
$hooks->register('ASSOCIATION_UPDATED', static function ($a) use ($state) {
    $state['fired'][] = [$a['association'], (int)$a['owner']->get('id'), $a['item'], $a['added'], $a['removed']];
});
$go(1, 13, [32, 31]);
$c->check('plugins hear of the new assignment once', [['SnapinAssociation', 13, 'snapin', [22], []]] === $state['fired']);
$audit = $db->query("SELECT alID,alSubjectLabel FROM auditLog WHERE alType='remote.snapin.assignment' ORDER BY alID DESC LIMIT 1")->fetch(\PDO::FETCH_NUM);
$change = $db->query('SELECT acField,acOldValue,acNewValue FROM auditChange WHERE acAuditID=' . (int)$audit[0])->fetchAll(\PDO::FETCH_NUM);
$c->check('the audit row names the host and its Snapins before and after: ' . json_encode($change),
    'h13' === $audit[1] && [['snapins', '21', '21,22']] === $change);
$state['fired'] = [];
$v = $take(1, 13, [32, 31]);
$c->check('a preview tells plugins nothing', '[]' === json_encode($state['fired']));
// lock width
$code = static function (callable $f) { try { $f(); } catch (\Throwable $e) { return (int)$e->getCode(); } return 0; };
$db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (14,'h14','local')");
$v = $take(1, 14, [31]);
$db->exec('UPDATE snapins SET sEnabled=1 WHERE sID=21');
$c->check('enabled between preview and write refuses', $code(static fn () => $take(1, 14, [31], $v['review'], ['add-21'])) === 409 && !$db->query('SELECT COUNT(*) FROM snapinAssoc WHERE saHostID=14')->fetchColumn());
$db->exec('UPDATE snapins SET sEnabled=0 WHERE sID=21');
$db->exec("UPDATE snapins SET sHash=REPEAT('0',128) WHERE sID=21");
$c->check('a changed local file stays pending', $take(1, 14, [31])['pending'] === [31]);
$db->exec("UPDATE snapins SET sHash='$hash' WHERE sID=21");
$db->exec("UPDATE remoteSnapins SET rspState='running' WHERE rspSourceID=31 AND rspServerID=1");
$c->check('a running pick stays pending', $take(1, 14, [31])['pending'] === [31]);
$db->exec("UPDATE remoteSnapins SET rspState='complete'");
$db->exec("UPDATE remoteApplyPeers SET rapPin='other' WHERE rapRemoteID=1");
$c->check('another pin refuses', $code(static fn () => $take(1, 14, [31])) === 409);
$db->prepare('UPDATE remoteApplyPeers SET rapPin=? WHERE rapRemoteID=1')->execute([$pin]);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['remoteserver.edit','snapin.view']]);
$c->check('host.edit is required', $code(static fn () => $take(1, 14, [31])) === 403);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['remoteserver.edit','host.edit','snapin.view']]);
$hooks->register('OBJECT_SCOPE_CHECK', static function ($a) use ($state) {
    $state['asked'][] = $a['node'] . (int)$a['id'];
    if ($state['refused'] === $a['node'] . (int)$a['id']) {
        $a['allowed'] = false;
    }
});
$records = [500 => ['origin' => ['serverId' => $L, 'type' => 'host', 'id' => 13], 'assignments' => []],
    501 => ['origin' => ['serverId' => $L, 'type' => 'host', 'id' => 12], 'assignments' => []], 502 => null];
$db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (15,'h15','imported'),(16,'h16','imported')");
$db->exec("INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)
    VALUES ('$A','host',515,15,'{}','{}'),('$A','host',516,16,'{}','{}')");
$held = [515 => null, 516 => null, 517 => null, 500 => $records[500]];
$c->check('the withheld count has the bound hosts only', 2 === RemoteHostSnapinApply::withheld($held, $A) && 0 === RemoteHostSnapinApply::withheld($held, $B));
$state['refused'] = 'host16';
$c->check('and leaves out a host outside the scope', 1 === RemoteHostSnapinApply::withheld($held, $A));
$before = count($state['asked']);
$state['refused'] = 'host12';
$c->check('the list has only hosts in scope', [['id' => 500, 'name' => 'h13']] === RemoteHostSnapinApply::hosts($records));
$c->check('and asks only about the hosts of the export', 'host12 host13' === implode(' ', array_slice($state['asked'], $before)));
$state['refused'] = 'snapin22';
$c->check('a Snapin outside the scope is not offered for removal', !isset($take(1, 13, [])['changes']['remove-22']));
$state['refused'] = '';
$other = efdConnect($db->query('SELECT DATABASE()')->fetchColumn());
$other->exec('SET innodb_lock_wait_timeout=1');
$blocked = null;
$hooks->register('OBJECT_SCOPE_CHECK', static function ($a) use ($other, &$blocked) {
    if ($a['node'] === 'host' && $blocked === null) {
        try { $other->exec("UPDATE hosts SET hostDesc='z' WHERE hostID=11"); $blocked = false; } catch (\PDOException $e) { $blocked = $e->getMessage(); }
    }
});
$take(1, 13, [31]);
$c->check('a preview does not lock another host', $blocked === false);
$c->finish();

