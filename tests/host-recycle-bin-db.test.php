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
    $hookMode = (string)getenv('BIN_PLUGIN_HOOK');
    if ('' !== $hookMode) {
        $manager = new \ReflectionProperty(FOGBase::class, 'HookManager');
        $manager->setAccessible(true);
        $hooks = $manager->getValue();
        $hooks->register('RECYCLEBIN_CAPTURE', static function ($args) use ($hookMode) {
            if ('host' !== $args['type']) {
                return;
            }
            global $DB;
            $value = $DB->query('SELECT payload FROM syntheticSideEffect WHERE hostID = :id', [], [':id' => $args['id']])
                ->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$value) {
                return;
            }
            $args['extra']['synthetic'] = $value['payload'];
            if ('refuse-capture' === $hookMode) {
                throw new \RuntimeException('synthetic capture veto', 409);
            }
        });
        $hooks->register('DELETEMASS_API', static function ($args) {
            if ('host' !== $args['classname']) {
                return;
            }
            global $DB;
            foreach ($args['itemIDs'] as $id) {
                $DB->query('DELETE FROM syntheticSideEffect WHERE hostID = :id', [], [':id' => $id]);
            }
        });
        if ('missing' !== $hookMode) {
            $hooks->register('RECYCLEBIN_RESTORE', static function ($args) use ($hookMode) {
                if ('host' !== $args['type'] || !isset($args['extra']['synthetic'])) {
                    return;
                }
                global $DB;
                $DB->query(
                    'INSERT INTO syntheticSideEffect (hostID,payload) VALUES (:id,:payload)',
                    [],
                    [':id' => $args['id'], ':payload' => $args['extra']['synthetic']]
                );
                if ('refuse-restore' === $hookMode) {
                    throw new \RuntimeException('synthetic restore veto', 409);
                }
                $args['handled'][] = 'synthetic';
            });
        }
    }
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
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (101,'group-task'),(111,'removed group')");
$pdo->exec("INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES (101,111)");
$pdo->exec("INSERT INTO inventory (iHostID,iSysman) VALUES (101,'synthetic')");
// Agent-reported state: a declared CASCADE child outside the host policy.
// The key is installed here, as the reconciler installs it on a server.
$pdo->exec('ALTER TABLE hostFactState ADD CONSTRAINT fk_hostFactState_hfsHostID'
    . ' FOREIGN KEY (hfsHostID) REFERENCES hosts (hostID) ON DELETE CASCADE');
$pdo->exec("INSERT INTO hostFactState (hfsHostID,hfsKind,hfsHash) VALUES (101,'hardware','synthetic')");
$pdo->exec("INSERT INTO scheduledTasks (stType,stTaskTypeID,stGroupHostID,stIsGroup)"
    . " VALUES ('C',1,101,'0'),('C',1,101,'1')");
$pdo->exec("UPDATE hosts SET hostExportOrigin='local' WHERE hostID=101");
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-02 03:04:05' WHERE iHostID=101");
$status('single UI delete', 200, $page('single', '', ['BIN_HOST' => '101']));
$id = $bin(101);
$t->check('one archive and no live host', $id > 0 && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=101'));
$t->check('host scheduling is removed and a group with the same ID is left alone',
    1 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='1'")
    && 0 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='0'"));
$encoded = (string)$scalar('SELECT doSnapshot FROM deletedObjects WHERE doID=' . $id);
$t->check('credentials were never archived',
    false === strpos($encoded, 'example-secret') && false === strpos($encoded, 'example-token'));

$pdo->exec('DELETE FROM `groups` WHERE groupID=111');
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
$t->check('the report counts agent-reported data apart from runtime work',
    false !== strpos($restored['body'], '1 row of agent-reported data was left out'));
$t->check('agent-reported data is not restored',
    0 === $count('SELECT COUNT(*) FROM hostFactState WHERE hfsHostID=101'));
$t->check('original host ID, inventory and MAC are restored without credentials or jobs',
    'restore-fixture' === $scalar("SELECT hostName FROM hosts WHERE hostID=101 AND hostADPass='' AND hostSecToken=''")
    && 'synthetic' === $scalar('SELECT iSysman FROM inventory WHERE iHostID=101')
    && 101 === $count("SELECT hmHostID FROM hostMAC WHERE hmMAC='02:00:00:00:01:01'")
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=101')
    && 0 === $count("SELECT COUNT(*) FROM scheduledTasks WHERE stGroupHostID=101 AND stIsGroup='0'")
    && $bin(101) === 0);

// #3089: a restore is no create and no report.
$t->check('the restored host keeps its origin and the time of its last hardware report',
    'local' === $scalar('SELECT hostExportOrigin FROM hosts WHERE hostID=101')
    && '2020-01-02 03:04:05' === $scalar('SELECT iObservedAt FROM inventory WHERE iHostID=101'));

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

$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Granting site'),(20,'Other site')");
$pdo->exec("INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)");
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (107,'allowed-archive'),(108,'other-archive')");
$pdo->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (10,107),(20,107),(20,108)");
$pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES (112,'out of scope group')");
$pdo->exec("INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (20,112)");
$pdo->exec("INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES (107,112)");
$status('allowed host archive fixture', 200, $api(107));
$status('out-of-scope host archive fixture', 200, $api(108));
$inScope = $bin(107);
$outOfScope = $bin(108);
$grants = ['BIN_GRANTS' => 'host.view,host.create,host.delete'];
$r = $page('list', 'type=host', $grants);
$t->check('host listing uses archived site membership',
    200 === $r['status'] && false !== strpos($r['body'], 'allowed-archive')
    && false === strpos($r['body'], 'other-archive'));
$status('host create permission is required', 403,
    $page('restore', "remitems[]=$inScope", ['BIN_GRANTS' => 'host.view']));
$status('archive outside current sites cannot be purged', 403,
    $page('purge', "remitems[]=$outOfScope", $grants));
$status('archive outside current sites cannot be restored', 403,
    $page('restore', "remitems[]=$outOfScope", $grants));
$status('archive inside current sites can be restored', 200,
    $page('restore', "remitems[]=$inScope", $grants));
$t->check('partial host restore skips out-of-scope group and site links',
    $bin(108) === $outOfScope && !$bin(107)
    && 10 === $count('SELECT SUM(shmSiteID) FROM siteHostMembers WHERE shmHostID=107')
    && 0 === $count('SELECT COUNT(*) FROM groupMembers WHERE gmHostID=107'));

// The fixture uses the actual plugin declarations with synthetic content
// and no installed plugin or plugin-specific recycle bin handler.
$pdo->exec('CREATE TABLE directoryOUs (doID INT PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE directoryOUAssoc (doaID INT PRIMARY KEY, doaOUID INT, doaHostID INT,'
    . ' CONSTRAINT fk_directoryOUAssoc_doaOUID FOREIGN KEY (doaOUID) REFERENCES directoryOUs (doID) ON DELETE CASCADE,'
    . ' CONSTRAINT fk_directoryOUAssoc_doaHostID FOREIGN KEY (doaHostID) REFERENCES hosts (hostID) ON DELETE CASCADE)'
    . ' ENGINE=InnoDB');
$pdo->exec('CREATE TABLE syntheticSideEffect (hostID INT PRIMARY KEY, payload VARCHAR(60)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (109,'plugin-root'),(110,'missing-owner')");
$pdo->exec('INSERT INTO directoryOUs (doID) VALUES (31),(32)');
$pdo->exec('INSERT INTO directoryOUAssoc VALUES (41,31,109),(42,32,110)');
$pdo->exec("INSERT INTO syntheticSideEffect VALUES (109,'synthetic payload')");
$status('capture hook can refuse the host deletion', 400,
    $page('single', '', ['BIN_HOST' => '109', 'BIN_PLUGIN_HOOK' => 'refuse-capture']));
$t->check('capture hook refusal leaves the host and side effect live',
    !$bin(109) && 1 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=109')
    && 1 === $count('SELECT COUNT(*) FROM syntheticSideEffect WHERE hostID=109'));
$status('host with declared plugin rows and shared hook data is deleted', 200,
    $page('single', '', ['BIN_HOST' => '109', 'BIN_PLUGIN_HOOK' => 'success']));
$t->check('schema removed the plugin row and the delete hook removed its side effect',
    $bin(109) > 0 && !$count('SELECT COUNT(*) FROM directoryOUAssoc WHERE doaID=41')
    && !$count('SELECT COUNT(*) FROM syntheticSideEffect WHERE hostID=109'));
$pluginArchive = $bin(109);
$status('restore fails closed when the side-effect handler is missing', 409,
    $page('restore', "remitems[]=$pluginArchive", ['BIN_PLUGIN_HOOK' => 'missing']));
$status('restore hook refusal rolls back plugin and core rows', 409,
    $page('restore', "remitems[]=$pluginArchive", ['BIN_PLUGIN_HOOK' => 'refuse-restore']));
$t->check('failed restore retains the archive and leaves every write rolled back',
    $bin(109) === $pluginArchive && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=109')
    && !$count('SELECT COUNT(*) FROM directoryOUAssoc WHERE doaID=41')
    && !$count('SELECT COUNT(*) FROM syntheticSideEffect WHERE hostID=109'));
// A failed read of the foreign keys stops the restore, and says why (#4520).
$keysFailure = [
    'SNAP_RACE_MATCH' => '/REFERENTIAL_CONSTRAINTS/',
    'SNAP_RACE_SQL' => 'SELECT * FROM fixture_missing_metadata_table'
];
$unread = ['error' => 'The database could not be read. Nothing was restored.'];
$r = $page('restore', "remitems[]=$pluginArchive", ['BIN_PLUGIN_HOOK' => 'success'] + $keysFailure);
$status('a failed read of the foreign keys refuses the host restore', 409, $r);
$t->check('the answer says that the database could not be read', $unread === json_decode($r['body'], true));
$t->check('that restore keeps the entry and writes nothing',
    $bin(109) === $pluginArchive && !$count('SELECT COUNT(*) FROM hosts WHERE hostID=109')
    && !$count('SELECT COUNT(*) FROM directoryOUAssoc WHERE doaID=41')
    && !$count('SELECT COUNT(*) FROM syntheticSideEffect WHERE hostID=109'));
// A printer takes the same way. No shipped plugin has rows of a printer, so
// the copy gets one that the restore never reaches.
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (120,'keys-printer')");
$status('printer delete', 200, wsafeRequest(__FILE__, $db, 'DELETE', '/fog/printer/120'));
$printerEntry = $count("SELECT doID FROM deletedObjects WHERE doType='printer' AND doObjectID=120");
$copy = json_decode((string)$scalar('SELECT doSnapshot FROM deletedObjects WHERE doID=' . $printerEntry), true);
$copy['pluginRows'] = [['constraint' => 'fk_none', 'row' => [], 'children' => []]];
$pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')->execute([json_encode($copy), $printerEntry]);
$r = $page('restore', "remitems[]=$printerEntry", $keysFailure);
$status('a failed read of the foreign keys refuses the printer restore', 409, $r);
$t->check('the printer answer has the same text, the entry stays and no printer is back',
    $unread === json_decode($r['body'], true) && !$count('SELECT COUNT(*) FROM printers WHERE pID=120')
    && 1 === $count('SELECT COUNT(*) FROM deletedObjects WHERE doID=' . $printerEntry));
$status('restore declared plugin row and shared hook data', 200,
    $page('restore', "remitems[]=$pluginArchive", ['BIN_PLUGIN_HOOK' => 'success']));
$t->check('restored plugin relation retains its original identity and both parents',
    !$bin(109) && 1 === $count('SELECT COUNT(*) FROM directoryOUAssoc WHERE doaID=41 AND doaOUID=31 AND doaHostID=109')
    && 'synthetic payload' === $scalar('SELECT payload FROM syntheticSideEffect WHERE hostID=109'));

$status('delete host with plugin dependency for the missing-owner case', 200, $api(110));
$pdo->exec('DELETE FROM directoryOUs WHERE doID=32');
$id = $bin(110);
$r = $page('restore', "remitems[]=$id");
$status('restore can skip a missing plugin owner', 200, $r);
$t->check('skipped plugin owner is reported without recreating the missing row',
    false !== strpos($r['body'], 'directoryOUs dependency #32') && !$bin(110)
    && !$count('SELECT COUNT(*) FROM directoryOUAssoc WHERE doaID=42'));

$t->finish();
