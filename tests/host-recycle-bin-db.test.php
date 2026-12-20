<?php
/**
 * Host recycle-bin integration over the web, REST and model entry points.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('BIN_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('host-recycle-bin');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';
    $id = (int)getenv('BIN_HOST');
    switch ($action) {
        case 'model':
            if (!(new Host($id))->destroy()) {
                http_response_code(500);
            }
            break;
        case 'single':
        case 'bulk':
            $node = 'host';
            $page = (new \ReflectionClass(HostManagement::class))->newInstanceWithoutConstructor();
            $child = new \ReflectionProperty(FOGPage::class, 'childClass');
            $obj = new \ReflectionProperty(FOGPage::class, 'obj');
            $child->setAccessible(true);
            $obj->setAccessible(true);
            $child->setValue($page, 'Host');
            Authorization::requirePagePermission($node, 'bulk' === $action ? 'deletemulti' : 'delete');
            if ('bulk' === $action) {
                $page->deletemulti();
            } else {
                $obj->setValue($page, new Host($id));
                $page->delete();
            }
            break;
        case 'restore':
        case 'purge':
        case 'list':
            $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
            if ('restore' === $action) {
                $page->recyclebinrestorePost();
            } elseif ('purge' === $action) {
                $page->recyclebinpurgePost();
            } else {
                $page->recyclebinlistPost();
            }
            break;
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host recycle bin: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$page = static function ($action, $body = '', array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, [
        'BIN_ACTION' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more, false);
};
$api = static function ($id) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/host/' . $id);
};
$scalar = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$count = static function ($sql) use ($scalar) {
    return (int)$scalar($sql);
};
$bin = static function ($id) use ($count) {
    return $count("SELECT doID FROM deletedObjects WHERE doType='host' AND doObjectID=" . (int)$id);
};
$status = static function ($label, $wanted, array $response) use ($t) {
    $t->check("$label ({$response['status']} {$response['body']})", $response['status'] === $wanted);
};

$pdo->exec("INSERT INTO hosts (hostID,hostName,hostADPass,hostSecToken) VALUES"
    . " (101,'restore-fixture','example-secret','example-token'),(102,'model-fixture','',''),"
    . " (103,'bulk-fixture-a','',''),(104,'bulk-fixture-b','',''),"
    . " (105,'rest-fixture','',''),(106,'race-fixture','','')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (101,'02:00:00:00:01:01',1)");
$pdo->exec("INSERT INTO groups (groupID,groupName) VALUES (101,'group-task'),(111,'removed group')");
$pdo->exec("INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES (101,111)");
$pdo->exec("INSERT INTO inventory (iHostID,iSysman) VALUES (101,'synthetic')");
$pdo->exec("INSERT INTO scheduledTasks (stType,stTaskTypeID,stGroupHostID,stIsGroup)"
    . " VALUES ('C',1,101,'0'),('C',1,101,'1')");
$status('single UI delete', 200, $page('single', '', ['BIN_HOST' => '101']));
$id = $bin(101);
$t->check('one archive and no live host', $id > 0 && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=101'));
$t->check('host scheduling is removed and a group with the same ID is left alone',
    1 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='1'")
    && 0 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='0'"));
$encoded = (string)$scalar('SELECT doSnapshot FROM deletedObjects WHERE doID=' . $id);
$t->check('credentials were never archived',
    false === strpos($encoded, 'example-secret') && false === strpos($encoded, 'example-token'));

$pdo->exec('DELETE FROM groups WHERE groupID=111');
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (102,'02:00:00:00:01:01',1)");
$status('a conflicting MAC refuses the full restore', 409, $page('restore', "remitems[]=$id"));
$t->check('MAC conflict preserves the live owner and archive',
    $bin(101) === $id && 102 === $count("SELECT hmHostID FROM hostMAC WHERE hmMAC='02:00:00:00:01:01'")
    && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=101'));
$pdo->exec('DELETE FROM hostMAC WHERE hmHostID=102');

$pdo->exec("CREATE TRIGGER refuse_host_inventory BEFORE INSERT ON inventory FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic restore failure'");
$status('dependent insert failure rolls back restore', 500, $page('restore', "remitems[]=$id"));
$t->check('restoration rolls back the root and MAC insert',
    $bin(101) === $id && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=101')
    && !$count('SELECT COUNT(*) FROM hostMAC WHERE hmHostID=101'));
$pdo->exec('DROP TRIGGER refuse_host_inventory');
$restored = $page('restore', "remitems[]=$id");
$status('restore surviving configuration with an absent group', 200, $restored);
$t->check('the report includes the missing group and omitted runtime work',
    false !== strpos($restored['body'], 'Group #111')
    && false !== strpos($restored['body'], 'runtime row'));
$t->check('original host ID, inventory and MAC are restored without credentials or jobs',
    'restore-fixture' === $scalar("SELECT hostName FROM hosts WHERE hostID=101 AND hostADPass='' AND hostSecToken=''")
    && 'synthetic' === $scalar('SELECT iSysman FROM inventory WHERE iHostID=101')
    && 101 === $count("SELECT hmHostID FROM hostMAC WHERE hmMAC='02:00:00:00:01:01'")
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=101')
    && 0 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='0'")
    && $bin(101) === 0);

$status('model delete', 200, $page('model', '', ['BIN_HOST' => '102']));
$t->check('model delete moves host to the bin', $bin(102) > 0);
$pdo->exec("CREATE TRIGGER refuse_second_capture BEFORE INSERT ON deletedObjects FOR EACH ROW"
    . " BEGIN IF NEW.doObjectID=104 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic capture failure'; END IF; END");
$bulk = $page('bulk', 'remitems[]=103&remitems[]=104');
$t->check('bulk capture error leaves both roots live and neither archived',
    $bulk['status'] >= 400 && !$bin(103) && !$bin(104)
    && 2 === $count('SELECT COUNT(*) FROM hosts WHERE hostID IN (103,104)'));
$pdo->exec('DROP TRIGGER refuse_second_capture');
$status('bulk UI delete', 200, $page('bulk', 'remitems[]=103&remitems[]=104'));
$t->check('bulk UI archives each root separately', $bin(103) > 0 && $bin(104) > 0);
$status('REST DELETE', 200, $api(105));
$t->check('REST DELETE archives the host', $bin(105) > 0);

wsafeConcurrent(__FILE__, $db, [
    ['DELETE', '/fog/host/106', '', []],
    ['DELETE', '/fog/host/106', '', []]
]);
$t->check('parallel delete leaves exactly one archive',
    1 === $count("SELECT COUNT(*) FROM deletedObjects WHERE doType='host' AND doObjectID=106")
    && 0 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=106'));
$race = $bin(106);
$restoreHeaders = [
    'BIN_ACTION' => 'restore',
    'HTTP_X_CSRF_TOKEN' => 'test-token',
    'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
];
wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', "remitems[]=$race", $restoreHeaders],
    ['POST', '/fog/management/index.php', "remitems[]=$race", $restoreHeaders]
]);
$t->check('parallel restore consumes the archive once',
    !$bin(106) && 1 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=106')
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='host.restored' AND alSubjectID=106"));

$t->finish();
