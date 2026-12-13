<?php
/**
 * The other create routes answer a duplicate unique key without overwriting (#2756).
 *
 * api-duplicate-create-409-db.test.php covers POST /{class}. This file covers
 * the three other REST paths that create a row, on both prefixes, through the
 * real router (a php-cgi child) against a real scratch database
 * (tests/lib/api-write-safety-db.php):
 *
 *  a. POST /snapin/createwithfile. `snapins` has one unique key, `sName`, and
 *     the create checks the name before it touches the node. So a non-name
 *     key cannot collide: this file shows the key list, and shows that an
 *     existing name is refused (400) before any upload. The one way to a 409
 *     is a concurrent create that lands between that check and the INSERT. The
 *     SSH connection is the outside world, so a stub stands in for it, and the
 *     stub's put() inserts the rival row. The stub also records each call, so
 *     the test asserts the 409 AND that the uploaded file was taken back off
 *     the node, unless the rival row names the same file.
 *  b. POST /{class}/import. A CSV row that hits a unique key other than the
 *     name (module short_name) answers 202 with the row in `warning`, the
 *     field name and never the value; the stored row is unchanged; the other
 *     rows import.
 *  c. POST /group/join. `groups` has only keys on the name column, and the
 *     route reuses a group it finds by name. So a non-name collision cannot
 *     happen: this file shows the key list.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-duplicate-routes-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The outside world of createwithfile: the SSH and SFTP connection to a
 * storage node. It records each call in a file. put() can insert a rival
 * snapin row through its own connection, which is what a concurrent create
 * does between the name check and the INSERT.
 */
class DupFakeSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    private $log;
    private $race;

    public function __construct($log, $race)
    {
        $this->log = $log;
        $this->race = $race;
    }

    private function note($line)
    {
        file_put_contents($this->log, $line . "\n", FILE_APPEND);
    }

    public function connect($a = '', $port = 22)
    {
        $this->note('connect');

        return true;
    }

    public function sftp()
    {
        return $this;
    }

    public function exists($path)
    {
        return false;
    }

    public function sftp_mkdir($dir)
    {
        $this->note('mkdir ' . $dir);

        return true;
    }

    public function unlinkFile($path)
    {
        $this->note('unlink ' . $path);

        return true;
    }

    public function put($src, $dest)
    {
        $this->note('put ' . $dest);
        if (is_array($this->race)) {
            wsafePdo((string)getenv('SNAP_REAL_DB'))
                ->prepare("INSERT INTO `snapins` (`sName`, `sFilePath`, `sArgs`) VALUES (?, ?, '')")
                ->execute([$this->race['name'], $this->race['file']]);
        }

        return true;
    }

    public function disconnect()
    {
        $this->note('disconnect');
    }
}

/**
 * The other outside-world call of createwithfile: the probe that asks whether
 * the storage node answers. The scratch node always does.
 */
class DupFakeUrlRequests
{
    public function isAvailable($ip, $timeout = 1, $port = 80)
    {
        return [true];
    }
}

/**
 * Called by apiRouteChild() before the request runs.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $log = (string)getenv('SNAP_SSH_LOG');
    if ('' === $log) {
        return;
    }
    $race = json_decode((string)getenv('SNAP_DUP_RACE'), true);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new DupFakeUrlRequests());
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new DupFakeSsh($log, is_array($race) ? $race : null));
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api duplicate create routes: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body, array $headers = []) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers);
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
// The unique keys of a table other than the primary key, from the server.
$uniqueKeys = static function ($table) use ($pdo, $db) {
    $s = $pdo->prepare(
        'SELECT INDEX_NAME i, COLUMN_NAME c FROM information_schema.STATISTICS '
        . "WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY' "
        . 'ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $s->execute([$db, $table]);
    $keys = [];
    foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $keys[$row['i']][] = $row['c'];
    }

    return $keys;
};
// A random value: a body, a log line or a history row that holds it is found
// by one strpos().
$random = static function ($prefix) {
    return $prefix . bin2hex(random_bytes(8));
};
$fieldsOf = static function ($body) {
    return array_column((array)($body['errors'] ?? []), 'field');
};

// a. createwithfile ----------------------------------------------------------
$t->check(
    'snapins has no unique key but the name: a non-name collision cannot reach createwithfile',
    ['sName' => ['sName']] === $uniqueKeys('snapins')
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
    . '`ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) '
    . "VALUES ('node1', '1', 1, '/images', '/images', '/opt/fog/snapin', '1', '127.0.0.1', 'u', 'p')"
);
$sshLog = tempnam(sys_get_temp_dir(), 'fog-dup-ssh-');
$multipart = static function (array $fields, $fileName, $content) {
    $boundary = '----fogdup' . bin2hex(random_bytes(6));
    $body = '';
    foreach ($fields as $name => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"snapinfile\"; filename=\"$fileName\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n$content\r\n--$boundary--\r\n";

    return ['multipart/form-data; boundary=' . $boundary, $body];
};
$upload = static function ($prefix, $name, $file, $race) use ($req, $multipart, $sshLog) {
    file_put_contents($sshLog, '');
    list($type, $body) = $multipart(['snapin' => $name], $file, 'payload-' . $file);
    $headers = ['CONTENT_TYPE' => $type, 'SNAP_SSH_LOG' => $sshLog];
    if (null !== $race) {
        $headers['SNAP_DUP_RACE'] = json_encode($race);
    }

    return $req('POST', $prefix . '/snapin/createwithfile', $body, $headers);
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');

    // The name check comes first: no upload, no 409.
    $pdo->prepare("INSERT INTO `snapins` (`sName`, `sFilePath`, `sArgs`) VALUES (?, 'old.bin', '')")->execute(['taken']);
    $before = $dump('snapins');
    $r = $upload($prefix, 'taken', 'new.bin', null);
    $t->check("$label createwithfile: an existing name is refused with 400 before any upload", 400 === $r['status']);
    $t->check("$label createwithfile: that refusal touched no node", false === strpos((string)file_get_contents($sshLog), 'put'));
    $t->check("$label createwithfile: the stored snapin is unchanged", $before === $dump('snapins'));

    // A rival create lands between the name check and the INSERT: 409, and the
    // uploaded file is taken back off the node.
    $pdo->exec('DELETE FROM `snapins`');
    $rival = $random('rival-');
    $file = $random('up-') . '.bin';
    $r = $upload($prefix, $rival, $file, ['name' => $rival, 'file' => 'rival.bin']);
    $body = json_decode($r['body'], true);
    $t->check("$label createwithfile: a rival create answers 409 resource.duplicate", 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label createwithfile: errors[] names the field name", ['name'] === $fieldsOf($body));
    $t->check("$label createwithfile: the legacy error key equals detail", isset($body['error']) && $body['error'] === ($body['detail'] ?? null));
    $t->check("$label createwithfile: the body holds no entry value", false === strpos($r['body'], $rival));
    $t->check("$label createwithfile: the log holds no entry value", false === strpos($r['log'], $rival));
    $calls = (string)file_get_contents($sshLog);
    $t->check("$label createwithfile: the file was uploaded", false !== strpos($calls, 'put /opt/fog/snapin/' . $file));
    $t->check("$label createwithfile: the uploaded file was taken back off the node", false !== strpos($calls, 'unlink /opt/fog/snapin/' . $file));
    $t->check(
        "$label createwithfile: only the rival row exists, unchanged",
        1 === $count('snapins')
            && ['rival.bin'] === $pdo->query("SELECT `sFilePath` FROM `snapins` WHERE `sName` = " . $pdo->quote($rival))->fetchAll(\PDO::FETCH_COLUMN)
    );
    $t->check("$label createwithfile: no association row was written", 0 === $count('snapinGroupAssoc'));

    // A rival row that names the same file keeps it: it needs the file.
    $pdo->exec('DELETE FROM `snapins`');
    $rival = $random('rival-');
    $file = $random('shared-') . '.bin';
    $r = $upload($prefix, $rival, $file, ['name' => $rival, 'file' => $file]);
    $t->check("$label createwithfile: a rival on the same file answers 409", 409 === $r['status']);
    $t->check(
        "$label createwithfile: a file the rival row names is not removed",
        false === strpos((string)file_get_contents($sshLog), 'unlink')
    );

    // No rival: the create still works.
    $pdo->exec('DELETE FROM `snapins`');
    $ok = $upload($prefix, $random('fresh-'), $random('ok-') . '.bin', null);
    $t->check("$label createwithfile: with no rival it answers " . ($v1 ? '201' : '200 or 201'), in_array($ok['status'], $v1 ? [201] : [200, 201], true));
    $t->check("$label createwithfile: and stores the row", 1 === $count('snapins'));
}

// b. import ------------------------------------------------------------------
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `modules`');
    $taken = $random('sn');
    $pdo->prepare("INSERT INTO `modules` (`name`, `short_name`) VALUES ('existing', ?)")->execute([$taken]);
    $stored = $dump('modules');
    $csv = "name,shortName\n"
        . 'first,' . $random('sn') . "\n"
        . 'clash,' . $taken . "\n"
        . 'third,' . $random('sn') . "\n";
    $r = $req('POST', $prefix . '/module/import', $csv, ['CONTENT_TYPE' => 'text/csv']);
    $body = json_decode($r['body'], true);
    $t->check("$label import: a non-name unique key answers 202", 202 === $r['status']);
    $warning = (string)($body['warning'] ?? '');
    $t->check("$label import: the row is listed in warning", false !== strpos($warning, '#3'));
    $t->check("$label import: warning names the field", false !== strpos($warning, 'shortName'));
    $t->check("$label import: the body holds no entry value", false === strpos($r['body'], $taken));
    $t->check("$label import: the log holds no entry value", false === strpos($r['log'], $taken));
    $t->check("$label import: the stored row is unchanged", 0 === strpos($dump('modules'), rtrim($stored, ']')));
    $t->check("$label import: the other two rows imported", 3 === $count('modules'));
    $t->check(
        "$label import: the clashing row was not stored",
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `modules` WHERE `name` = 'clash'")->fetchColumn()
    );
}

// c. group/join --------------------------------------------------------------
$groupKeys = $uniqueKeys('groups');
$onName = true;
foreach ($groupKeys as $columns) {
    $onName = $onName && ['groupName'] === $columns;
}
$t->check('groups has unique keys, and every one is on the name only', [] !== $groupKeys && $onName);
$pdo->exec('DELETE FROM `groups`');
foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $name = $random('join-');
    $r = $req('POST', $prefix . '/group/join', json_encode(['names' => [$name], 'hosts' => []]));
    $t->check("$label join: a new name creates the group", 201 === $r['status'] && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `groups` WHERE `groupName` = " . $pdo->quote($name))->fetchColumn());
    $r = $req('POST', $prefix . '/group/join', json_encode(['names' => [$name], 'hosts' => []]));
    $t->check("$label join: the same name again reuses the group, no 409, no second row", 201 === $r['status'] && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `groups` WHERE `groupName` = " . $pdo->quote($name))->fetchColumn());
    // A rival create lands between join's name lookup and its INSERT: 409
    // resource.duplicate naming `name`, and the rival row is not replaced.
    // groups has unique keys on the name only, so a race is the one way in.
    // The child's connection runs the rival INSERT just before the route's.
    $raced = $random('race-');
    $r = $req('POST', $prefix . '/group/join', json_encode(['names' => [$raced], 'hosts' => []]), [
        'SNAP_RACE_MATCH' => '/^\s*INSERT INTO `groups`/',
        'SNAP_RACE_SQL' => 'INSERT INTO `groups` (`groupName`, `groupDesc`) VALUES (' . $pdo->quote($raced) . ", 'rival')",
    ]);
    $body = json_decode($r['body'], true) ?: [];
    $t->check("$label join: a rival create answers 409 resource.duplicate", 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label join: the 409 names the field name", in_array('name', $fieldsOf($body), true));
    $t->check("$label join: the body holds no entry value", false === strpos($r['body'], $raced));
    $t->check("$label join: the log holds no entry value", false === strpos($r['log'], $raced));
    $t->check(
        "$label join: only the rival row exists, unchanged",
        ['rival'] === $pdo->query("SELECT `groupDesc` FROM `groups` WHERE `groupName` = " . $pdo->quote($raced))->fetchAll(\PDO::FETCH_COLUMN)
    );
}

@unlink($sshLog);
$t->finish();
