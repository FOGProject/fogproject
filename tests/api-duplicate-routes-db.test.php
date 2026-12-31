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
 *  a3. The upload routes and a file that a snapin in Recently Deleted needs
 *     (#3910): 409 request.conflict, and nothing is written.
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
 * does between the name check and the INSERT. With 'late' in the race,
 * disconnect() does it: after the check that follows the transfer.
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
        // SNAP_SSH_CONNECTS: how many connections the node takes in one
        // request. The next one is refused.
        $most = (int)getenv('SNAP_SSH_CONNECTS');

        return $most < 1 || $most >= count(preg_grep('/^connect$/', file($this->log, FILE_IGNORE_NEW_LINES)));
    }

    public function failureText(string $text): string
    {
        return $text;
    }

    public function isGone($path)
    {
        return !$this->exists($path);
    }

    public function sftp()
    {
        return $this;
    }

    /**
     * The node's files: path => bytes, kept in a JSON file the test seeds and
     * reads, because each request is a new child process.
     *
     * @return array
     */
    private function files()
    {
        $fs = (string)getenv('SNAP_SSH_FS');
        if ('' === $fs) {
            return [];
        }

        return json_decode((string)file_get_contents($fs), true) ?: [];
    }

    private function saveFiles(array $files)
    {
        $fs = (string)getenv('SNAP_SSH_FS');
        if ('' !== $fs) {
            file_put_contents($fs, json_encode($files));
        }
    }

    public function exists($path)
    {
        return $this->isFolder($path) || array_key_exists($path, $this->files());
    }

    /** A folder is there when a file has it in its path. */
    public function isFolder($path)
    {
        return [] !== preg_grep('~^' . preg_quote($path, '~') . '/~', array_keys($this->files()));
    }

    public function sftp_rename($from, $to)
    {
        $this->note('rename ' . $from . ' ' . $to);
        // SNAP_SSH_FAIL_RENAME: the move of the upload into place fails, for
        // each file (1) or for the file with this name.
        $fail = (string)getenv('SNAP_SSH_FAIL_RENAME');
        if ('' !== $fail && false !== strpos($from, ('1' === $fail ? '' : $fail) . '.fogupload-')) {
            return false;
        }
        $files = $this->files();
        // SFTP rename does not overwrite.
        if (!$this->exists($from) || $this->exists($to)) {
            return false;
        }
        if ($this->isFolder($from)) {
            $moved = [];
            foreach ($files as $path => $bytes) {
                $moved[0 === strpos($path, $from . '/') ? $to . substr($path, strlen($from)) : $path] = $bytes;
            }
            $this->saveFiles($moved);

            return true;
        }
        $files[$to] = $files[$from];
        unset($files[$from]);
        $this->saveFiles($files);

        return true;
    }

    public function sftp_mkdir($dir)
    {
        $this->note('mkdir ' . $dir);

        return true;
    }

    public function unlinkFile($path)
    {
        $this->note('unlink ' . $path);
        // SNAP_SSH_FAIL_UNLINK: the node refuses the delete, by an answer of
        // false (false) or by an exception (throw).
        $fail = (string)getenv('SNAP_SSH_FAIL_UNLINK');
        if ('throw' === $fail) {
            throw new \RuntimeException('unlink broke');
        }
        if ('false' === $fail || $this->isFolder($path)) {
            return false;
        }
        $files = $this->files();
        unset($files[$path]);
        $this->saveFiles($files);

        return true;
    }

    public function put($src, $dest)
    {
        $this->note('put ' . $dest);
        $files = $this->files();
        $files[$dest] = (string)file_get_contents($src);
        $this->saveFiles($files);
        $this->runRace(false);
        // SNAP_PUT_SQL: what another request does while the file is on its way.
        if ('' !== (string)getenv('SNAP_PUT_SQL')) {
            wsafePdo((string)getenv('SNAP_REAL_DB'))->exec((string)getenv('SNAP_PUT_SQL'));
        }

        return true;
    }

    public function disconnect()
    {
        $this->note('disconnect');
        $this->runRace(true);
    }

    /** Inserts the rival row once, at its moment. */
    private function runRace($late)
    {
        if (is_array($this->race) && $late === !empty($this->race['late'])) {
            wsafePdo((string)getenv('SNAP_REAL_DB'))
                ->prepare("INSERT INTO `snapins` (`sName`, `sFilePath`, `sArgs`) VALUES (?, ?, '')")
                ->execute([$this->race['name'], $this->race['file']]);
            $this->race = null;
        }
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
        // SNAP_NODES_OFFLINE=1: no node answers (the offline-node case).
        return ['1' === (string)getenv('SNAP_NODES_OFFLINE') ? false : true];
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
    // SNAP_HIDE_SNAPINS=<ids>: the caller is site-restricted and cannot see
    // those snapins (a site plugin's boundary).
    $hidden = array_filter(array_map('intval', explode(',', (string)getenv('SNAP_HIDE_SNAPINS'))));
    if ($hidden) {
        // A hook manager that answers API_SCOPE_WHERE for `snapin` as a site
        // plugin does: the caller sees every snapin but the hidden ones.
        FogTestHarness::setStatic(
            'FOGBase',
            'HookManager',
            new class ($hidden) extends \FOG\Base\HookManager {
                private $_hidden;

                public function __construct(array $hidden)
                {
                    parent::__construct();
                    $this->_hidden = $hidden;
                }

                public function processEvent($event, $arguments = [])
                {
                    if ('API_SCOPE_WHERE' === $event && 'snapin' === $arguments['classname']) {
                        $arguments['where'] = $arguments['idExpr'] . ' NOT IN (' . implode(',', $this->_hidden) . ')';
                        return;
                    }
                    parent::processEvent($event, $arguments);
                }
            }
        );
    }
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
$sshFs = tempnam(sys_get_temp_dir(), 'fog-dup-fs-');
// The node's files, path => bytes. Each request starts from what this holds.
$setFiles = static function (array $files) use ($sshFs) {
    file_put_contents($sshFs, json_encode($files));
};
$getFiles = static function () use ($sshFs) {
    return json_decode((string)file_get_contents($sshFs), true) ?: [];
};
$setFiles([]);
$upload = static function ($prefix, $name, $file, $race, $extra = [], $env = []) use ($req, $multipart, $sshLog, $sshFs) {
    file_put_contents($sshLog, '');
    list($type, $body) = $multipart(['snapin' => $name] + $extra, $file, 'payload-' . $file);
    $headers = ['CONTENT_TYPE' => $type, 'SNAP_SSH_LOG' => $sshLog, 'SNAP_SSH_FS' => $sshFs] + $env;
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

    // A create cannot share the file with other FOG servers (#3089).
    $r = $upload($prefix, $random('shared-'), 'new.bin', null, ['allowRemotePull' => '1']);
    $t->check("$label createwithfile: allowRemotePull is refused with 400", 400 === $r['status'] && false !== strpos($r['body'], 'in an edit'));
    $t->check("$label createwithfile: that refusal made no node call and no row", '' === (string)file_get_contents($sshLog) && $before === $dump('snapins'));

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

    // A rival row that names the same file keeps it: it needs the file. The
    // rival lands during the upload, so the pre-check cannot see it. The
    // refused create takes only its own temporary file off the node.
    $pdo->exec('DELETE FROM `snapins`');
    $rival = $random('rival-');
    $file = $random('shared-') . '.bin';
    $setFiles(['/opt/fog/snapin/' . $file => 'RIVAL-BYTES']);
    $r = $upload($prefix, $rival, $file, ['name' => $rival, 'file' => $file]);
    $t->check("$label createwithfile: a rival on the same file answers 409", 409 === $r['status']);
    $t->check(
        "$label createwithfile: a file the rival row names keeps its bytes",
        ['/opt/fog/snapin/' . $file => 'RIVAL-BYTES'] === $getFiles()
    );
    $t->check(
        "$label createwithfile: the final name is never unlinked",
        false === strpos((string)file_get_contents($sshLog), 'unlink /opt/fog/snapin/' . $file . "\n")
    );

    // The same race with another snapin name (a remote pick, #3089). During the
    // transfer, the check after it refuses (#3910). After that check the insert
    // goes through, so only the check before the move can refuse.
    foreach (['during the upload' => false, 'after the upload' => true] as $when => $late) {
        $pdo->exec('DELETE FROM `snapins`');
        $rival = $random('pick-');
        $file = $random('picked-') . '.bin';
        $setFiles(['/opt/fog/snapin/' . $file => 'PICKED-BYTES']);
        $r = $upload($prefix, $random('upload-'), $file, ['name' => $rival, 'file' => $file, 'late' => $late]);
        $body = json_decode($r['body'], true) ?: [];
        $t->check(
            "$label createwithfile: a file named $when answers 409 for the field file",
            409 === $r['status'] && ['file'] === $fieldsOf($body)
        );
        $t->check(
            "$label createwithfile: that file, named $when, keeps its bytes and the upload is gone",
            ['/opt/fog/snapin/' . $file => 'PICKED-BYTES'] === $getFiles()
        );
        $t->check(
            "$label createwithfile: only the snapin that names it $when stays",
            [$rival] === $pdo->query('SELECT `sName` FROM `snapins`')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    // Row 22: another snapin row names the same file on this group. The
    // create is refused 409 before any node call, and that snapin's file
    // keeps its bytes.
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $file = $random('owned-') . '.bin';
    $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (77, 'owner', ?, '')")->execute([$file]);
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 1, 1)');
    $setFiles(['/opt/fog/snapin/' . $file => 'OWNER-BYTES']);
    $before = $dump('snapins');
    $r = $upload($prefix, $random('newname-'), $file, null, ['storagegroup' => '1']);
    $body = json_decode($r['body'], true) ?: [];
    $t->check("$label createwithfile: a file another snapin names answers 409 resource.duplicate", 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label createwithfile: errors[] names the field file", ['file'] === $fieldsOf($body));
    $t->check("$label createwithfile: that refusal made no node call", '' === (string)file_get_contents($sshLog));
    $t->check("$label createwithfile: the other snapin's file keeps its bytes", ['/opt/fog/snapin/' . $file => 'OWNER-BYTES'] === $getFiles());
    $t->check("$label createwithfile: and no row was added", $before === $dump('snapins'));

    // The same file name on another group is not a collision.
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'other')");
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 2, 1)');
    $r = $upload($prefix, $random('newname-'), $file, null, ['storagegroup' => '1']);
    $t->check("$label createwithfile: the same file on another group is allowed", in_array($r['status'], $v1 ? [201] : [200, 201], true));
    $pdo->exec("DELETE FROM `nfsGroups` WHERE `ngID` = 2");

    // Row 22, other group, same place: group 2's master node has the same IP
    // and snapin path as group 1's, so snapin 77 on group 2 owns the bytes at
    // the path an upload to group 1 would write. 409, and the bytes stay.
    $pdo->exec('DELETE FROM `snapins` WHERE `sID` <> 77');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'other')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
        . '`ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) '
        . "VALUES ('node2', '1', 2, '/images', '/images', '/opt/fog/snapin', '1', '127.0.0.1', 'u', 'p')"
    );
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 2, 1)');
    $setFiles(['/opt/fog/snapin/' . $file => 'OWNER-BYTES']);
    $before = $dump('snapins');
    $r = $upload($prefix, $random('newname-'), $file, null, ['storagegroup' => '1']);
    $body = json_decode($r['body'], true) ?: [];
    $t->check("$label createwithfile: a file named on another group at the same place answers 409 resource.duplicate", 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label createwithfile: that 409 names the field file", ['file'] === $fieldsOf($body));
    $t->check("$label createwithfile: that snapin's bytes are unchanged", ['/opt/fog/snapin/' . $file => 'OWNER-BYTES'] === $getFiles());
    $t->check("$label createwithfile: and no row was added", $before === $dump('snapins'));

    // The same basename on a group whose node is somewhere else is allowed.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSnapinPath` = '/opt/fog/elsewhere' WHERE `ngmGroupID` = 2");
    $r = $upload($prefix, $random('newname-'), $file, null, ['storagegroup' => '1']);
    $t->check("$label createwithfile: the same file on a group at another location is allowed", in_array($r['status'], $v1 ? [201] : [200, 201], true));
    // The replay has the Location of the first answer, and v1 only has one.
    $name = $random('keyed-');
    $keyed = [];
    for ($i = 0; $i < 2; $i++) {
        $keyed[] = $upload($prefix, $name, "$name.bin", null, ['storagegroup' => '1'], ['HTTP_IDEMPOTENCY_KEY' => $name]);
    }
    $where = $keyed[0]['headers']['location'] ?? '';
    $t->check(
        "$label createwithfile: a replay has the Location of the first answer ($where)",
        'true' === ($keyed[1]['headers']['idempotent-replayed'] ?? '') && $where === ($keyed[1]['headers']['location'] ?? '')
            && ($v1 ? 1 === preg_match('#^/fog/api/v1/snapin/[0-9]+$#D', $where) : '' === $where)
    );
    $pdo->exec('DELETE FROM `snapins` WHERE `sID` <> 77');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmGroupID` = 2');
    $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 2');

    // Row 22, site-restricted caller: snapin 77 is on a site the caller
    // cannot see (a plugin boundary hides it from Route::getIds()), and it
    // names the file. The check reads every snapin, so the caller still gets
    // 409 and the bytes stay. Case 1: same group. Case 2: another group at
    // the same place. Case 3: as case 2, with no node answering a probe.
    $scoped = ['SNAP_PERMS' => 'snapin.create,snapin.view', 'SNAP_HIDE_SNAPINS' => '77'];
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'other')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
        . '`ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) '
        . "VALUES ('node2', '1', 2, '/images', '/images', '/opt/fog/snapin', '1', '127.0.0.1', 'u', 'p')"
    );
    foreach (
        [
            'same group' => [1, []],
            'another group at the same place' => [2, []],
            'another group at the same place, nodes offline' => [2, ['SNAP_NODES_OFFLINE' => '1']],
        ] as $what => $case
    ) {
        $pdo->exec('DELETE FROM `snapins`');
        $pdo->exec('DELETE FROM `snapinGroupAssoc`');
        $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (77, 'hiddenowner', ?, '')")->execute([$file]);
        $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, ' . (int)$case[0] . ', 1)');
        $setFiles(['/opt/fog/snapin/' . $file => 'OWNER-BYTES']);
        $before = $dump('snapins');
        $r = $upload($prefix, $random('scopedname-'), $file, null, ['storagegroup' => '1'], $scoped + $case[1]);
        $body = json_decode($r['body'], true) ?: [];
        $t->check("$label createwithfile: a site-restricted caller, a hidden snapin's file ($what) answers 409 resource.duplicate [" . $r['status'] . ']', 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
        $t->check("$label createwithfile: that 409 names the field file ($what)", ['file'] === $fieldsOf($body));
        $t->check("$label createwithfile: the hidden snapin's bytes are unchanged ($what)", ['/opt/fog/snapin/' . $file => 'OWNER-BYTES'] === $getFiles());
        $t->check("$label createwithfile: the hidden snapin's row is unchanged and no row was added ($what)", $before === $dump('snapins'));
    }
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmGroupID` = 2');
    $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 2');

    // Row 22, one rule per case of fileNamedAtLocation(). Each case holds
    // snapin 77, which names $file, and an upload to group 1 must answer 409
    // with the bytes and the row unchanged. A case differs from the cases
    // above in one thing only, so a change to the matching rule turns that
    // case red and no other.
    //   a. no group row: the snapin is on the lowest group id (1).
    //   b. the other group's matching node is a non-master and disabled member.
    //   c. the snapin paths differ only in leading/trailing slashes.
    //   d. the lookup fails (the association table is gone): refuse, 409.
    $nodeSql = static function ($master, $enabled, $path) {
        return 'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
            . '`ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) '
            . "VALUES ('node2', '$master', 2, '/images', '/images', '$path', '$enabled', '127.0.0.1', 'u', 'p')";
    };
    foreach (
        [
            'a snapin with no group row' => [null, null],
            'a non-master disabled node of another group' => [2, $nodeSql(0, 0, '/opt/fog/snapin')],
            'a node path that differs by slashes' => [2, $nodeSql(1, 1, '/opt/fog/snapin/')],
            'a lookup that fails' => [1, null],
        ] as $what => $case
    ) {
        $pdo->exec('DELETE FROM `snapins`');
        $pdo->exec('DELETE FROM `snapinGroupAssoc`');
        $pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'other')");
        if (null !== $case[1]) {
            $pdo->exec($case[1]);
        }
        $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (77, 'ruleowner', ?, '')")->execute([$file]);
        if (null !== $case[0]) {
            $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, ' . (int)$case[0] . ', 1)');
        }
        $setFiles(['/opt/fog/snapin/' . $file => 'OWNER-BYTES']);
        $before = $dump('snapins');
        $failing = 'a lookup that fails' === $what;
        if ($failing) {
            $pdo->exec('RENAME TABLE `snapinGroupAssoc` TO `snapinGroupAssocGone`');
        }
        $r = $upload($prefix, $random('rulename-'), $file, null, ['storagegroup' => '1']);
        if ($failing) {
            $pdo->exec('RENAME TABLE `snapinGroupAssocGone` TO `snapinGroupAssoc`');
        }
        $body = json_decode($r['body'], true) ?: [];
        $t->check("$label createwithfile: $what answers 409 resource.duplicate [" . $r['status'] . ']', 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
        $t->check("$label createwithfile: that 409 names the field file ($what)", ['file'] === $fieldsOf($body));
        // The 409 of a failed lookup says "taken", so the log must have the
        // real cause (#4501).
        $t->check(
            "$label createwithfile: " . ($failing ? 'the log has the cause' : 'no log line about the lookup') . " ($what)",
            $failing === (1 === preg_match('/Check of the snapin file .*snapinGroupAssoc/', $r['log']))
        );
        $t->check("$label createwithfile: the other snapin's bytes are unchanged ($what)", ['/opt/fog/snapin/' . $file => 'OWNER-BYTES'] === $getFiles());
        $t->check("$label createwithfile: the other snapin's row is unchanged and no row was added ($what)", $before === $dump('snapins'));
        $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmGroupID` = 2');
        $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 2');
    }
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');

    // The query must match the name exactly. '%', '*' and '_' are wildcards
    // to a LIKE and to the router's filter rewrite; a file name that holds
    // one must not 409 a different file. An upload name is cleaned to
    // [-\w.] first, so the stored name is the other way round too: a row
    // that holds '%' and '*' must not match a cleaned name.
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (78, 'dash', 'a-b-c.bin', '')")->execute();
    $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (79, 'wild', 'x%y*z.bin', '')")->execute();
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (78, 1, 1), (79, 1, 1)');
    $r = $upload($prefix, $random('wildname-'), 'a%b*c.bin', null, ['storagegroup' => '1']);
    $t->check("$label createwithfile: a file name with % and * does not 409 a different file", in_array($r['status'], $v1 ? [201] : [200, 201], true));
    $r = $upload($prefix, $random('wildname-'), 'x_y_z.bin', null, ['storagegroup' => '1']);
    $t->check("$label createwithfile: a stored name with % and * does not 409 a different file", in_array($r['status'], $v1 ? [201] : [200, 201], true));
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $setFiles([]);

    // The move into place fails after the row was saved: no row, no
    // association, no temporary file, and a file already at the final name
    // is back where it was.
    $file = $random('failmove-') . '.bin';
    $setFiles(['/opt/fog/snapin/' . $file => 'ORPHAN']);
    $r = $upload($prefix, $random('failname-'), $file, null, ['storagegroup' => '1'], ['SNAP_SSH_FAIL_RENAME' => '1']);
    $t->check("$label createwithfile: a failed move into place answers an error [" . $r['status'] . ']', $r['status'] >= 400);
    $t->check("$label createwithfile: a failed move leaves no snapin row", 0 === $count('snapins'));
    $t->check("$label createwithfile: a failed move leaves no association row", 0 === $count('snapinGroupAssoc'));
    $t->check(
        "$label createwithfile: a failed move leaves no temporary file and the old file in place",
        ['/opt/fog/snapin/' . $file => 'ORPHAN'] === $getFiles()
    );
    $setFiles([]);

    // The temporary file of a refused create stays on the node: the answer is
    // the same 409, and one log line names the node and the path (#4501).
    // Each case: the environment, and the reason in the line.
    foreach (
        [
            'it is removed' => [[], null],
            'the node refuses the delete' => [['SNAP_SSH_FAIL_UNLINK' => 'false'], 'the removal answered false'],
            'the delete throws' => [['SNAP_SSH_FAIL_UNLINK' => 'throw'], 'unlink broke'],
            'the node takes no second connection' => [['SNAP_SSH_CONNECTS' => '1'], 'the SSH connection failed'],
        ] as $what => list($env, $why)
    ) {
        $pdo->exec('DELETE FROM `snapins`');
        $setFiles([]);
        $rival = $random('stays-');
        $file = $random('stays-') . '.bin';
        $r = $upload($prefix, $rival, $file, ['name' => $rival, 'file' => 'rival.bin'], [], $env);
        $left = array_keys($getFiles());
        $lines = array_values(preg_grep('/temporary file of a snapin upload/', explode("\n", $r['log'])));
        $t->check("$label createwithfile, temporary file, $what: 409 [" . $r['status'] . ']', 409 === $r['status']);
        $t->check(
            "$label createwithfile, temporary file, $what: " . (null === $why ? 'no file and no line' : 'one line names the node, the path and the reason')
            . ' [' . implode(' | ', $lines) . ']',
            null === $why
                ? [] === $left && [] === $lines
                : 1 === count($left) && 1 === count($lines) && false !== strpos($lines[0], 'node1')
                    && false !== strpos($lines[0], $left[0]) && false !== strpos($lines[0], $why)
        );
    }
    $setFiles([]);

    // No rival: the create still works, and the upload takes the place of a
    // file no snapin row names, through a temporary name.
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $file = $random('ok-') . '.bin';
    $setFiles(['/opt/fog/snapin/' . $file => 'ORPHAN']);
    $ok = $upload($prefix, $random('fresh-'), $file, null);
    $t->check("$label createwithfile: with no rival it answers " . ($v1 ? '201' : '200 or 201'), in_array($ok['status'], $v1 ? [201] : [200, 201], true));
    $t->check("$label createwithfile: and stores the row", 1 === $count('snapins'));
    $t->check(
        "$label createwithfile: the uploaded bytes are at the final name, with no temporary file left",
        ['/opt/fog/snapin/' . $file => 'payload-' . $file] === $getFiles()
    );
    $setFiles([]);
}

// a2. storagegroup/{id}/uploadsnapinfiles (scorecard row 62) ---------------
// The upload-only route uses the rule createwithfile uses (row 22). A file
// that a snapin row names in that place is refused 409 before any node call,
// and a batch with one such file writes none. A file that no row names is
// still overwritten.
$multiFiles = static function (array $files, $field = 'snapinfiles', $brackets = '[]') {
    $boundary = '----fogup' . bin2hex(random_bytes(6));
    $body = '';
    foreach ($files as $fileName => $content) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"{$field}{$brackets}\"; filename=\"$fileName\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n$content\r\n";
    }
    $body .= "--$boundary--\r\n";

    return ['multipart/form-data; boundary=' . $boundary, $body];
};
$uploadFiles = static function ($prefix, $group, array $files, $env = []) use ($req, $multiFiles, $sshLog, $sshFs) {
    file_put_contents($sshLog, '');
    list($type, $body) = $multiFiles($files);
    $headers = ['CONTENT_TYPE' => $type, 'SNAP_SSH_LOG' => $sshLog, 'SNAP_SSH_FS' => $sshFs] + $env;

    return $req('POST', $prefix . '/storagegroup/' . (int)$group . '/uploadsnapinfiles', $body, $headers);
};
// v2 (ADR 0050): the same service, with the field in v2 spelling.
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (78, 'v2 owner', 'v2-owned.bin', '')");
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (78, 1, 1)');
$v2Upload = static function ($name, $bytes, $field = 'snapinFiles', array $env = [], $brackets = '[]') use ($req, $multiFiles, $setFiles, $sshLog, $sshFs) {
    $setFiles([]);
    file_put_contents($sshLog, '');
    list($type, $body) = $multiFiles([$name => $bytes], $field, $brackets);
    $r = $req('POST', '/fog/api/v2/storage-groups/1/snapin-files', $body, $env + [
        'CONTENT_TYPE' => $type,
        'SNAP_SSH_LOG' => $sshLog,
        'SNAP_SSH_FS' => $sshFs,
        'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'HTTPS' => 'on',
    ]);
    $r['json'] = json_decode($r['body'], true) ?: [];

    return $r;
};
$key = ['HTTP_IDEMPOTENCY_KEY' => 'v2-upload'];
$r = $v2Upload('v2-new.bin', 'V2-BYTES', 'snapinFiles', $key);
$t->check('v2 snapin-files: a file is uploaded (204) [' . $r['status'] . ' ' . $r['body'] . ']', 204 === $r['status'] && '' === $r['body']);
$t->check('v2 snapin-files: its bytes are on the node', ['/opt/fog/snapin/v2-new.bin' => 'V2-BYTES'] === $getFiles());
$r = $v2Upload('v2-new.bin', 'V2-BYTES', 'snapinFiles', $key);
$t->check('v2 snapin-files: the same key and file runs once [' . $r['status'] . ']', 204 === $r['status'] && [] === $getFiles());
$r = $v2Upload('v2-new.bin', 'OTHER-BYTES', 'snapinFiles', $key);
$t->check('v2 snapin-files: the same key and another file is refused', 422 === $r['status'] && 'idempotency.key_reused' === ($r['json']['code'] ?? ''));
$r = $v2Upload('v2-owned.bin', 'NEW');
$t->check(
    'v2 snapin-files: a file a snapin names answers 409 on snapinFiles [' . $r['status'] . ' ' . $r['body'] . ']',
    409 === $r['status'] && 'resource.duplicate' === ($r['json']['code'] ?? '') && ['snapinFiles'] === $fieldsOf($r['json']) && [] === $getFiles()
);
$r = $v2Upload('v2-new.bin', 'V2-BYTES', 'snapinfiles');
$t->check('v2 snapin-files: the v1 field is not read', 422 === $r['status'] && ['snapinFiles'] === $fieldsOf($r['json']) && [] === $getFiles());
$r = $v2Upload('v2-new.bin', 'V2-BYTES', 'snapinFiles', ['SNAP_PERMS' => 'snapin.view,storagegroup.edit']);
$t->check('v2 snapin-files: it needs snapin.create', 403 === $r['status'] && [] === $getFiles());
// One file with no [], as a client that knows only the field name sends it.
$key = ['HTTP_IDEMPOTENCY_KEY' => 'v2-upload-one'];
$r = $v2Upload('v2-one.bin', 'V2-ONE', 'snapinFiles', $key, '');
$t->check('v2 snapin-files: one file with no brackets is uploaded (204) [' . $r['status'] . ' ' . $r['body'] . ']', 204 === $r['status']);
$t->check('v2 snapin-files: and its bytes are on the node', ['/opt/fog/snapin/v2-one.bin' => 'V2-ONE'] === $getFiles());
$r = $v2Upload('v2-one.bin', 'V2-TWO', 'snapinFiles', $key, '');
$t->check('v2 snapin-files: its key and another file is refused', 422 === $r['status'] && 'idempotency.key_reused' === ($r['json']['code'] ?? ''));
$r = $v2Upload('v2-owned.bin', 'NEW', 'snapinFiles', [], '');
$t->check('v2 snapin-files: a file a snapin names answers 409 here too', 409 === $r['status'] && ['snapinFiles'] === $fieldsOf($r['json']) && [] === $getFiles());

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $owned = $random('owned-') . '.bin';
    $free = $random('free-') . '.bin';
    $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (77, 'owner', ?, '')")->execute([$owned]);
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 1, 1)');
    $start = ['/opt/fog/snapin/' . $owned => 'OWNER-BYTES', '/opt/fog/snapin/' . $free => 'OLD-FREE'];

    // A file another snapin names on this group: 409, no node call.
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$owned => 'NEW-BYTES']);
    $body = json_decode($r['body'], true) ?: [];
    $t->check("$label uploadsnapinfiles: a file a snapin names answers 409 resource.duplicate [" . $r['status'] . ']', 409 === $r['status'] && 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label uploadsnapinfiles: errors[] names the field snapinfiles", ['snapinfiles'] === $fieldsOf($body));
    $t->check("$label uploadsnapinfiles: that refusal made no node call", '' === (string)file_get_contents($sshLog));
    $t->check("$label uploadsnapinfiles: the snapin's file keeps its bytes", $start === $getFiles());

    // A batch with one such file writes none of them.
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$free => 'NEW-FREE', $owned => 'NEW-BYTES']);
    $t->check("$label uploadsnapinfiles: a batch with one owned file answers 409", 409 === $r['status']);
    $t->check("$label uploadsnapinfiles: and writes no file of the batch", $start === $getFiles() && '' === (string)file_get_contents($sshLog));

    // A file no snapin names is overwritten, as before.
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$free => 'NEW-FREE']);
    $t->check("$label uploadsnapinfiles: a file no snapin names is uploaded (204) [" . $r['status'] . ']', 204 === $r['status']);
    $t->check(
        "$label uploadsnapinfiles: it replaces the old bytes and leaves the snapin's file",
        ['/opt/fog/snapin/' . $owned => 'OWNER-BYTES', '/opt/fog/snapin/' . $free => 'NEW-FREE'] == $getFiles()
    );

    // A snapin takes the second name while the first file uploads (a remote
    // pick, #3089): 409, its file stays, and the first file is not replaced
    // (#3910).
    $picked = $random('picked-') . '.bin';
    $setFiles($start + ['/opt/fog/snapin/' . $picked => 'PICKED-BYTES']);
    $race = ['SNAP_DUP_RACE' => json_encode(['name' => $random('pick-'), 'file' => $picked])];
    $r = $uploadFiles($prefix, 1, [$free => 'NEW-FREE', $picked => 'NEW-BYTES'], $race);
    $body = json_decode($r['body'], true) ?: [];
    $t->check(
        "$label uploadsnapinfiles: a name taken during the upload answers 409 for snapinfiles [" . $r['status'] . ']',
        409 === $r['status'] && ['snapinfiles'] === $fieldsOf($body)
    );
    $files = $getFiles();
    $t->check("$label uploadsnapinfiles: the file of that name keeps its bytes", 'PICKED-BYTES' === ($files['/opt/fog/snapin/' . $picked] ?? ''));
    $t->check(
        "$label uploadsnapinfiles: the file before it keeps its bytes too, and no upload is left over " . json_encode($files),
        $start + ['/opt/fog/snapin/' . $picked => 'PICKED-BYTES'] == $files
    );
    $t->check("$label uploadsnapinfiles: no log line about a temporary file", false === strpos($r['log'], 'temporary file of a snapin upload'));

    // The same, and the node does not delete the two temporary files: one log
    // line for each one (#4501).
    foreach (['false' => 'the removal answered false', 'throw' => 'unlink broke'] as $how => $why) {
        $pdo->exec('DELETE FROM `snapins` WHERE `sID` <> 77');
        $setFiles($start);
        $race = ['SNAP_DUP_RACE' => json_encode(['name' => $random('pick-'), 'file' => $picked])];
        $r = $uploadFiles($prefix, 1, [$free => 'NEW-FREE', $picked => 'NEW-BYTES'], $race + ['SNAP_SSH_FAIL_UNLINK' => $how]);
        $left = array_keys(array_diff_key($getFiles(), $start));
        $lines = array_values(preg_grep('/temporary file of a snapin upload/', explode("\n", $r['log'])));
        $named = array_filter($left, static function ($path) use ($lines, $why) {
            return 1 === count(preg_grep('~node1: it remains at ' . preg_quote($path, '~') . ': ' . $why . '~', $lines));
        });
        $t->check(
            "$label uploadsnapinfiles: the delete of the temporary files fails ($how): 409, and one line for each [" . $r['status'] . ' ' . implode(' | ', $lines) . ']',
            409 === $r['status'] && 2 === count($left) && 2 === count($lines) && 2 === count($named)
        );
    }
    $pdo->exec('DELETE FROM `snapins` WHERE `sID` <> 77');

    // Another group at the same place (same node address and snapin path):
    // the same 409. At another place: allowed.
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'other')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
        . '`ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) '
        . "VALUES ('node2', '1', 2, '/images', '/images', '/opt/fog/snapin', '1', '127.0.0.1', 'u', 'p')"
    );
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 2, 1)');
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$owned => 'NEW-BYTES']);
    $t->check("$label uploadsnapinfiles: a file named on another group at the same place answers 409", 409 === $r['status']);
    $t->check("$label uploadsnapinfiles: and its bytes stay", $start === $getFiles());
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSnapinPath` = '/opt/fog/elsewhere' WHERE `ngmGroupID` = 2");
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$owned => 'NEW-BYTES']);
    $t->check("$label uploadsnapinfiles: the same name on a group at another place is allowed [" . $r['status'] . ']', 204 === $r['status']);

    // A site-restricted caller who cannot see the snapin is still refused.
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (77, 1, 1)');
    $setFiles($start);
    $r = $uploadFiles($prefix, 1, [$owned => 'NEW-BYTES'], ['SNAP_PERMS' => 'snapin.create,snapin.view', 'SNAP_HIDE_SNAPINS' => '77']);
    $t->check("$label uploadsnapinfiles: a hidden snapin's file still answers 409 [" . $r['status'] . ']', 409 === $r['status']);
    $t->check("$label uploadsnapinfiles: and its bytes stay (hidden)", $start === $getFiles());
    $pdo->exec('DELETE FROM `snapinGroupAssoc`');
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmGroupID` = 2');
    $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 2');
    $pdo->exec('DELETE FROM `snapins`');
}

// a3. The file of a snapin in Recently Deleted (#3910) -----------------------
// Every upload route refuses it with 409 request.conflict before any node call.
// tests/snapin-upload-keeps-deleted-file-db.test.php has the web pages and the
// other cases of the rule.
$binSql = static function ($file) use ($pdo) {
    return "INSERT INTO `deletedObjects` (`doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`, `doFilePath`, `doFileGroups`)"
        . " VALUES ('snapin', 77, 'Secret', '2000-01-01 00:00:00', '{}', " . $pdo->quote($file) . ", '[1]')";
};
$create = static function ($prefix) use ($upload, $random) {
    return static function (array $files, array $env = []) use ($upload, $random, $prefix) {
        return $upload($prefix, $random('deleted-'), key($files), null, ['storagegroup' => '1'], $env);
    };
};
$batch = static function ($prefix) use ($uploadFiles) {
    return static function (array $files, array $env = []) use ($uploadFiles, $prefix) {
        return $uploadFiles($prefix, 1, $files, $env);
    };
};
$v2Batch = static function (array $files, array $env = []) use ($req, $multiFiles, $sshLog, $sshFs) {
    file_put_contents($sshLog, '');
    list($type, $body) = $multiFiles($files, 'snapinFiles');
    return $req('POST', '/fog/api/v2/storage-groups/1/snapin-files', $body, $env + [
        'CONTENT_TYPE' => $type,
        'SNAP_SSH_LOG' => $sshLog,
        'SNAP_SSH_FS' => $sshFs,
        'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'HTTPS' => 'on',
    ]);
};
$canUpload = 'snapin.create,storagegroup.edit,storagegroup.view';
foreach ([
    'unversioned createwithfile' => [$create('/fog'), [200, 201], false],
    'v1 createwithfile' => [$create('/fog/api/v1'), [201], false],
    'unversioned uploadsnapinfiles' => [$batch('/fog'), [204], true],
    'v1 uploadsnapinfiles' => [$batch('/fog/api/v1'), [204], true],
    'v2 snapin-files' => [$v2Batch, [204], true],
] as $route => list($send, $done, $isBatch)) {
    $file = 'deleted.bin';
    $at = '/opt/fog/snapin/' . $file;
    $start = [$at => 'DELETED-BYTES', '/opt/fog/snapin/first.bin' => 'OLD-FIRST'];
    $reset = static function ($binned) use ($pdo, $setFiles, $start, $binSql, $file) {
        foreach (['snapins', 'snapinGroupAssoc', 'deletedObjects'] as $table) {
            $pdo->exec('DELETE FROM `' . $table . '`');
        }
        $setFiles($start);
        if ($binned) {
            $pdo->exec($binSql($file));
        }
    };
    $refuses = static function ($what, array $r, $text) use ($t, $route, $getFiles, $start, $sshLog, $count) {
        $body = json_decode($r['body'], true) ?: [];
        $t->check(
            "$route: $what answers 409 request.conflict and says why [" . $r['status'] . ' ' . $r['body'] . ']',
            409 === $r['status'] && 'request.conflict' === ($body['code'] ?? '') && $text === ($body['detail'] ?? '')
        );
        $t->check(
            "$route: $what made no node call, changed no file and added no row",
            '' === (string)file_get_contents($sshLog) && $start === $getFiles() && 0 === $count('snapins')
        );
    };
    $needed = " in Recently Deleted still needs the file $file. Delete it there for good, or use another file name.";
    $hidden = 'A snapin' . $needed . ' If you do not see it there, ask an administrator. The file is not replaced.';

    $reset(true);
    $refuses('a file that a deleted snapin needs', $send([$file => 'NEW']), 'The snapin "Secret"' . $needed . ' The file is not replaced.');
    $r = $send([$file => 'NEW'], ['SNAP_PERMS' => $canUpload]);
    $refuses('the same for a caller who may not view snapins', $r, $hidden);
    $t->check("$route: and nothing in that answer has the name", false === strpos($r['raw'], 'Secret'));
    $refuses(
        'the same for a caller whose sites hide the snapin',
        $send([$file => 'NEW'], ['SNAP_PERMS' => $canUpload . ',snapin.view', 'SNAP_HIDE_SNAPINS' => '77']),
        $hidden
    );
    if ($isBatch) {
        $refuses('a batch with one such file', $send(['first.bin' => 'NEW-FIRST', $file => 'NEW']), 'The snapin "Secret"' . $needed . ' The file is not replaced.');
    }

    $reset(false);
    $pdo->exec('RENAME TABLE `deletedObjects` TO `deletedObjectsGone`');
    $r = $send([$file => 'NEW']);
    $pdo->exec('RENAME TABLE `deletedObjectsGone` TO `deletedObjects`');
    $refuses(
        'a failed read of Recently Deleted',
        $r,
        "FOG could not check whether a snapin in Recently Deleted needs the file $file. The FOG error log has the cause. The file is not replaced."
    );

    // A snapin with this file is deleted while the upload is on its way.
    $reset(false);
    $r = $send($isBatch ? ['first.bin' => 'NEW-FIRST', $file => 'NEW'] : [$file => 'NEW'], ['SNAP_PUT_SQL' => $binSql($file)]);
    $t->check(
        "$route: a delete during the transfer answers 409 and changes no file [" . $r['status'] . ' ' . json_encode($getFiles()) . ']',
        409 === $r['status'] && 'request.conflict' === (json_decode($r['body'], true)['code'] ?? '')
            && 0 === $count('snapins') && $start == $getFiles()
    );

    // The snapin folder of another storage group can be inside this one, and
    // the check knows only the name of the upload (#3910).
    $reset(false);
    $setFiles($start + ['/opt/fog/snapin/site2/other.bin' => 'OTHER']);
    $r = $send(($isBatch ? ['first.bin' => 'NEW-FIRST'] : []) + ['site2' => 'NEW']);
    $t->check(
        "$route: an upload with the name of a folder is refused and moves no folder [" . $r['status'] . ' ' . json_encode($getFiles()) . ']',
        ('v2 snapin-files' === $route ? 422 : 400) === $r['status'] && false !== strpos($r['body'], 'a folder with the name site2') && 0 === $count('snapins')
            && $start + ['/opt/fog/snapin/site2/other.bin' => 'OTHER'] == $getFiles()
            && false === strpos((string)file_get_contents($sshLog), 'put ')
    );

    if ($isBatch) {
        // The second move fails: that file keeps its old bytes.
        $reset(false);
        $r = $send(['first.bin' => 'NEW-FIRST', $file => 'NEW'], ['SNAP_SSH_FAIL_RENAME' => $file]);
        $t->check(
            "$route: a failed second move answers 500 and that file stays [" . $r['status'] . ' ' . json_encode($getFiles()) . ']',
            500 === $r['status'] && ['/opt/fog/snapin/first.bin' => 'NEW-FIRST'] + $start == $getFiles()
        );
        // The files wait under temporary names, so a failed move loses none.
        $reset(false);
        $r = $send(['first.bin' => 'NEW-FIRST', $file => 'NEW'], ['SNAP_SSH_FAIL_RENAME' => '1']);
        $t->check(
            "$route: a failed move answers 500, changes no file and leaves none over [" . $r['status'] . ' ' . json_encode($getFiles()) . ']',
            500 === $r['status'] && $start == $getFiles()
        );
        $reset(false);
        $r = $send(['first.bin' => 'NEW-FIRST', $file => 'NEW']);
        $t->check(
            "$route: a batch replaces every file that no snapin needs [" . $r['status'] . ' ' . json_encode($getFiles()) . ']',
            204 === $r['status'] && ['/opt/fog/snapin/first.bin' => 'NEW-FIRST', $at => 'NEW'] == $getFiles()
        );
    }

    // The entry is gone for good, and another file name is free.
    foreach (['an entry that is gone' => false, 'another file name' => true] as $what => $binned) {
        $reset($binned);
        $name = $binned ? 'first.bin' : $file;
        $r = $send([$name => 'payload-' . $name]);
        $t->check(
            "$route: $what refuses nothing [" . $r['status'] . ']',
            in_array($r['status'], $done, true) && ['/opt/fog/snapin/' . $name => 'payload-' . $name] + $start == $getFiles()
        );
    }
}
$pdo->exec('DELETE FROM `deletedObjects`');
$pdo->exec('DELETE FROM `snapins`');
$pdo->exec('DELETE FROM `snapinGroupAssoc`');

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
        // The join is one transaction (#3392): a rival on the route's own
        // connection would be rolled back with it.
        'SNAP_RACE_OWN_CONN' => '1',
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
@unlink($sshFs);
$t->finish();
