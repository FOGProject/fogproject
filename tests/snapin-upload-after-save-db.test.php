<?php
/**
 * A snapin upload touches the node only after save() succeeds (#2774).
 *
 * SnapinManagement::snapinGeneralPost() used to unlink the existing file on
 * the master node, put the new one and queue the old one for deletion BEFORE
 * editPost() called save(). A save that EditConflict refused (HTTP 409) or
 * that failed then left the node with the new file, or without the old one,
 * and the old file queued for deletion, while the row still named the old
 * file and hash.
 *
 * Now the upload goes to a temporary name first, the existing file is moved
 * aside (renamed, not deleted), and the upload is moved into place after
 * save() succeeds. This test drives the real editPost() against a real
 * database and a recording FOGSSH stand-in:
 *
 * - a new file name: put(tmp), rename(dest, aside) when dest exists,
 *   rename(tmp, dest), unlinkFile(aside); the row takes the file, hash and
 *   size; one queue row names the old file;
 * - a stale baseline with an upload: 409, put(tmp), the move-aside, then
 *   unlinkFile(tmp) and rename(aside, dest); the row and the queue unchanged;
 * - the same file name: as the first, no queue row;
 * - no upload: no SSH call at all;
 * - the post-save rename fails: 500, the row saved, the original put back,
 *   the message names tmp;
 * - the move-aside fails before the save: the request fails, nothing saved;
 * - put() throws: the request fails, tmp is unlinked, the session closed;
 * - tmp cannot be removed, in each of the three places that remove it: the
 *   log names the node and the path, the request answers the first error, and
 *   the session is closed (#4500). A tmp that is not there writes no line;
 * - the old file moved aside cannot be removed: the save is still a success,
 *   and one line names the node, the path and the cause (#4503);
 * - the old file cannot be renamed back: the request still fails, and one line
 *   names where the old file is (#4503);
 * - the move into place throws: the old file goes back when nothing is at its
 *   name; else both files stay and one line names them (#4503);
 * - the lookup or the move-aside throws before the save: tmp is removed and
 *   the session is closed (#4503);
 * - a throw after the move-aside and before the save: the old file goes back
 *   (#4503).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_snapinup_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-upload-after-save-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin upload after save DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('snapinup');
$t = new FogChecks();

/**
 * The real snapin page, stubbed as EfdPageStub says.
 */
class SupPage extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;

    /**
     * Swap the loaded snapin for one a test can break.
     *
     * @return SupBrokenSnapin
     */
    public function breakable()
    {
        return $this->obj = new SupBrokenSnapin($this->obj->get('id'));
    }
}

/** A snapin whose set() or get() throws once $breaks says so. */
class SupBrokenSnapin extends \FOG\Items\Snapin
{
    /** @var string '', 'set' or 'get' */
    public $breaks = '';

    public function set($key, $value)
    {
        if ('set' === $this->breaks && 'rerunLimit' === $key) {
            throw new \RuntimeException('set broke');
        }
        return parent::set($key, $value);
    }

    public function get($key = '')
    {
        if ('get' === $this->breaks && 'storagegroups' === $key) {
            throw new \RuntimeException('get broke');
        }
        return parent::get($key);
    }
}

/**
 * A FOGSSH stand-in that records every call and keeps a small file set, so a
 * test reads where the node's files end up. $fail names the calls that
 * answer false, and $throws the ones that throw; $putThrows makes put() throw
 * after it wrote a partial file.
 */
class SupSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    public $calls = [];
    /** @var array<int, string> */
    public $files = [];
    /** @var array<int, string> */
    public $fail = [];
    /** @var array<int, string> unlinkFile, isGone, exists, rename:<from>, landed:<from> */
    public $throws = [];
    /** @var bool Whether unlinkFile() removes the file and answers false. */
    public $lies = false;
    /** @var string 'false' or 'throw': the move aside happens, then says so. */
    public $aside = '';
    /** @var bool Whether the upload names a folder of the node. */
    public $folder = false;
    public $putThrows = false;
    /** @var callable|null What happens on the server while put() runs. */
    public $onPut;
    /** @var callable|null What happens just before the first rename. */
    public $onRename;

    public function connect($a = '', $port = 22)
    {
        $this->calls[] = ['connect'];
        return true;
    }

    public function sftp()
    {
        $this->calls[] = ['sftp'];
        return $this;
    }

    public function exists($path)
    {
        $this->calls[] = ['exists', $path];
        // Only the lookup of a file, not of the snapin folder.
        if (in_array('exists', $this->throws, true) && SUP_PATH !== $path) {
            throw new \RuntimeException('exists broke');
        }
        return in_array($path, $this->files, true);
    }

    public function isFolder($path)
    {
        return $this->folder;
    }

    public function isGone($path)
    {
        $this->calls[] = ['isGone', $path];
        if (in_array('isGone', $this->throws, true)) {
            throw new \RuntimeException('isGone broke');
        }
        return !in_array('isGone', $this->fail, true) && !in_array($path, $this->files, true);
    }

    public function sftp_mkdir($dir)
    {
        $this->calls[] = ['sftp_mkdir', $dir];
        return !in_array('sftp_mkdir', $this->fail, true);
    }

    public function put($local, $remote)
    {
        $this->calls[] = ['put', $remote];
        $this->files[] = $remote;
        if ($this->putThrows) {
            throw new \RuntimeException('transfer broke');
        }
        if ($this->onPut) {
            ($this->onPut)();
        }
        return true;
    }

    public function unlinkFile($path)
    {
        $this->calls[] = ['unlinkFile', $path];
        if (in_array('unlinkFile', $this->throws, true)) {
            throw new \RuntimeException('unlinkFile broke');
        }
        // As the real one: a file that is not there answers false too.
        if (in_array('unlinkFile', $this->fail, true) || !in_array($path, $this->files, true)) {
            return false;
        }
        $this->files = array_values(array_diff($this->files, [$path]));
        return !$this->lies;
    }

    public function sftp_rename($from, $to)
    {
        $this->calls[] = ['sftp_rename', $from, $to];
        if ($this->onRename) {
            ($this->onRename)();
            $this->onRename = null;
        }
        foreach ($this->throws as $f) {
            if (0 === strpos($f, 'rename:') && false !== strpos($from, substr($f, 7))) {
                throw new \RuntimeException('sftp_rename broke');
            }
        }
        // 'rename:<from suffix pattern>' fails a rename whose source matches.
        foreach ($this->fail as $f) {
            if (0 === strpos($f, 'rename:') && false !== strpos($from, substr($f, 7))) {
                return false;
            }
        }
        $this->files = array_values(array_diff($this->files, [$from]));
        $this->files[] = $to;
        if ('' !== $this->aside && false !== strpos($to, '.fogold-')) {
            if ('throw' === $this->aside) {
                throw new \RuntimeException('sftp_rename broke');
            }
            return false;
        }
        // The server renamed, and the answer was lost.
        foreach ($this->throws as $f) {
            if (0 === strpos($f, 'landed:') && false !== strpos($from, substr($f, 7))) {
                throw new \RuntimeException('sftp_rename broke');
            }
        }
        return true;
    }

    public function disconnect()
    {
        $this->calls[] = ['disconnect'];
        return true;
    }
}

const SUP_PATH = '/opt/fog/snapins';

// The master node: the fields the upload reads, every other field set so the
// node is valid.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        $node->set('name', 'sup-node');
        $node->set('snapinpath', SUP_PATH);
        $node->set('ip', '127.0.0.1');
        $node->set('user', 'u');
        $node->set('pass', 'sup-secret-pass');
        $node->set('sshport', 22);
        // The edit page lists the node's snapin files.
        $node->set('snapinfiles', ['a.sh', 'b.sh']);
        $arguments['StorageNode'] = $node;
    }
);

/**
 * One snapin (file a.sh, in storage group 1) and an empty queue.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function supSeed(\PDO $pdo)
{
    foreach (['snapins', 'snapinGroupAssoc', 'nfsGroups', 'fileDeleteQueue', 'taskStates'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
    $pdo->exec(
        'INSERT INTO `snapins` (`sID`, `sName`, `sDesc`, `sFilePath`, `sArgs`, `sReboot`, `sRunWith`,'
        . ' `sRunWithArgs`, `snapinProtect`, `sEnabled`, `sReplicate`, `sShutdown`, `sHideLog`,'
        . ' `sTimeout`, `sPackType`, `sHash`, `sSize`, `sReturnCodes`, `sRerunLimit`,'
        . " `sBeforeSoftware`, `sOS`) VALUES (1, 'upsnapin', 'original description', 'a.sh', '', '0',"
        . " '/bin/bash', '', 0, 1, 0, 0, 0, 30, 0, 'stored-hash-abc', 4096, '0=success', 3, 0, 'windows')"
    );
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (1, 1, 1)');
    // The queued state the delete queue row names.
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`) VALUES (1, 'Queued', 'queued')");
}

/**
 * The general tab's POST as the page renders it.
 *
 * @return array
 */
function supGeneralPost()
{
    efdRequest('snapin', '', []);
    $doc = efdParse(efdRender(SupPage::class, 'snapin'));
    foreach (efdForms($doc, 'snapin') as list($tab, $form)) {
        if ('snapin-general' === $tab) {
            return efdDefaults(efdElements($form));
        }
    }
    return [];
}

/**
 * Post the general tab, with an upload when $upload names a file.
 *
 * @param array       $post   the POST fields
 * @param string|null $upload the uploaded file's name, or null for none
 * @param SupSsh      $ssh    the recording stand-in
 * @param callable    $arm    what to do with the page before the post
 *
 * @return array [status, error]
 */
function supPost(array $post, $upload, SupSsh $ssh, ?callable $arm = null)
{
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
    $local = null;
    if (null !== $upload) {
        $local = tempnam(sys_get_temp_dir(), 'supup');
        file_put_contents($local, 'new snapin body');
    }
    efdRequest('snapin', 'snapin-general', $post);
    if (null !== $local) {
        $_FILES['snapinfile'] = [
            'name' => $upload, 'type' => '', 'tmp_name' => $local, 'error' => 0,
            'size' => filesize($local)
        ];
    }
    $page = new SupPage();
    if ($arm) {
        $arm($page);
    }
    $status = 0;
    $error = '';
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    } finally {
        if (null !== $local) {
            @unlink($local);
        }
    }
    return [$status, $error];
}

/**
 * The names of the recorded calls that change the node.
 *
 * @param SupSsh $ssh the stand-in
 *
 * @return array list of [name, args...]
 */
function supWrites(SupSsh $ssh)
{
    return array_values(array_filter($ssh->calls, static function ($c) {
        return in_array($c[0], ['put', 'unlinkFile', 'sftp_rename'], true);
    }));
}

$queueRows = static function () use ($pdo) {
    return $pdo->query('SELECT `fdqPathName`, `fdqPathType` FROM `fileDeleteQueue` ORDER BY `fdqID`')
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$asideOf = static function ($tmp) {
    return str_replace('.fogupload-', '.fogold-', $tmp);
};
$sorted = static function (array $list) {
    sort($list);
    return $list;
};
$tmpName = static function ($call) {
    return 1 === preg_match('~^' . preg_quote(SUP_PATH, '~') . '/[^/]+\.fogupload-[0-9a-f]{12}$~', (string)$call[1]);
};

// One throwaway post first, so the first request's own writes are not an
// edit's (see the other edit-field tests).
supSeed($pdo);
supPost(supGeneralPost(), null, new SupSsh());

// a) A new file name.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
list($status, $error) = supPost($post, 'b.sh', $ssh);
$w = supWrites($ssh);
$row = efdRow($pdo, 'snapins', 'sID');
$t->check("a) new name: 202 [$status $error]", 202 === $status);
$t->check(
    'a) the writes are put(tmp), rename(dest, aside), rename(tmp, dest), unlinkFile(aside), in that order',
    4 === count($w)
    && 'put' === $w[0][0] && $tmpName($w[0])
    && ['sftp_rename', SUP_PATH . '/b.sh', $asideOf($w[0][1])] === $w[1]
    && ['sftp_rename', $w[0][1], SUP_PATH . '/b.sh'] === $w[2]
    && ['unlinkFile', $asideOf($w[0][1])] === $w[3]
);
$t->check(
    'a) the node ends with a.sh and the new b.sh only',
    [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'] === $sorted($ssh->files)
);
$t->check(
    'a) the old file a.sh is never unlinked',
    !in_array(['unlinkFile', SUP_PATH . '/a.sh'], $ssh->calls, true)
);
$t->check(
    'a) the row takes the new file, hash and size',
    'b.sh' === $row['sFilePath'] && hash('sha512', 'new snapin body') === $row['sHash']
    && '15' === (string)$row['sSize']
);
$t->check(
    'a) exactly one queue row, for the old file',
    [['fdqPathName' => 'a.sh', 'fdqPathType' => 'Snapin']] === $queueRows()
);
$t->check('a) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// b) A stale baseline with an upload: 409.
supSeed($pdo);
$baseline = (new \FOG\Items\Snapin(1))->editBaselineData();
$pdo->exec("UPDATE `snapins` SET `sDesc` = 'desc-by-other' WHERE `sID` = 1");
$post = supGeneralPost();
$post['description'] = 'desc-by-me';
$post['fog_base'] = json_encode(['node' => 'snapin', 'id' => 1] + $baseline);
$before = efdRow($pdo, 'snapins', 'sID');
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
list($status, $error) = supPost($post, 'b.sh', $ssh);
$w = supWrites($ssh);
$t->check("b) stale baseline: 409 [$status $error]", 409 === $status);
$t->check(
    'b) the writes are put(tmp), rename(dest, aside), unlinkFile(tmp), rename(aside, dest)',
    4 === count($w)
    && 'put' === $w[0][0] && $tmpName($w[0])
    && ['sftp_rename', SUP_PATH . '/b.sh', $asideOf($w[0][1])] === $w[1]
    && ['unlinkFile', $w[0][1]] === $w[2]
    && ['sftp_rename', $asideOf($w[0][1]), SUP_PATH . '/b.sh'] === $w[3]
);
$t->check(
    'b) the node ends with the original files, no temp or aside file',
    [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'] === $sorted($ssh->files)
);
$t->check('b) the snapin row is unchanged', $before === efdRow($pdo, 'snapins', 'sID'));
$t->check('b) the delete queue is unchanged', [] === $queueRows());
$t->check('b) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// c) The same file name.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh'];
list($status, $error) = supPost($post, 'a.sh', $ssh);
$w = supWrites($ssh);
$row = efdRow($pdo, 'snapins', 'sID');
$t->check("c) same name: 202 [$status $error]", 202 === $status);
$t->check(
    'c) the writes are put(tmp), rename(dest, aside), rename(tmp, dest), unlinkFile(aside), in that order',
    4 === count($w)
    && 'put' === $w[0][0] && $tmpName($w[0])
    && ['sftp_rename', SUP_PATH . '/a.sh', $asideOf($w[0][1])] === $w[1]
    && ['sftp_rename', $w[0][1], SUP_PATH . '/a.sh'] === $w[2]
    && ['unlinkFile', $asideOf($w[0][1])] === $w[3]
);
$t->check('c) no queue row', [] === $queueRows());
$t->check(
    'c) the row takes the new hash and size',
    'a.sh' === $row['sFilePath'] && hash('sha512', 'new snapin body') === $row['sHash']
    && '15' === (string)$row['sSize']
);

// d) No upload.
supSeed($pdo);
$post = supGeneralPost();
$post['description'] = 'changed description';
$ssh = new SupSsh();
list($status, $error) = supPost($post, null, $ssh);
$t->check("d) no upload: 202 [$status $error]", 202 === $status);
$t->check('d) no SSH call at all', [] === $ssh->calls);
$t->check(
    'd) the save works',
    'changed description' === efdRow($pdo, 'snapins', 'sID')['sDesc']
);
$t->check('d) no queue row', [] === $queueRows());

// e) The rename of tmp to dest fails after the save: 500, the row is saved,
// the original is put back, and the message names the temporary file.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh'];
$ssh->fail = ['rename:.fogupload-'];
list($status, $error) = supPost($post, 'a.sh', $ssh);
$w = supWrites($ssh);
$row = efdRow($pdo, 'snapins', 'sID');
$t->check("e) the post-save rename fails: 500 [$status $error]", 500 === $status);
$t->check(
    'e) the row is saved',
    hash('sha512', 'new snapin body') === $row['sHash'] && '15' === (string)$row['sSize']
);
$t->check(
    'e) the aside is renamed back to dest',
    isset($w[3]) && ['sftp_rename', $asideOf($w[0][1]), SUP_PATH . '/a.sh'] === $w[3]
    && in_array(SUP_PATH . '/a.sh', $ssh->files, true)
    && !in_array($asideOf($w[0][1]), $ssh->files, true)
);
$t->check(
    'e) the message names the temporary file',
    isset($w[0][1]) && false !== strpos($error, $w[0][1])
);
$t->check('e) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// e2) The post-save rename fails AND putting the original back fails: the
// 500 names both files, so an admin can find each one.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh'];
$ssh->fail = ['rename:.fogupload-', 'rename:.fogold-'];
list($status, $error) = supPost($post, 'a.sh', $ssh);
$w = supWrites($ssh);
$t->check("e2) both renames fail: 500 [$status]", 500 === $status);
$t->check(
    'e2) the message names the temporary file and the original',
    isset($w[0][1])
    && false !== strpos($error, $w[0][1])
    && false !== strpos($error, $asideOf($w[0][1]))
);
$t->check('e2) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// f) The move-aside fails before the save: the request fails, the row is
// unchanged, tmp is unlinked, no queue row.
supSeed($pdo);
$post = supGeneralPost();
$post['description'] = 'desc-should-not-save';
$before = efdRow($pdo, 'snapins', 'sID');
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/b.sh'];
$ssh->fail = ['rename:/b.sh'];
list($status, $error) = supPost($post, 'b.sh', $ssh);
$w = supWrites($ssh);
$t->check("f) the move-aside fails: the request fails [$status $error]", $status >= 400);
$t->check(
    'f) the writes are put(tmp), rename(dest, aside), unlinkFile(tmp)',
    3 === count($w) && 'put' === $w[0][0] && $tmpName($w[0])
    && ['sftp_rename', SUP_PATH . '/b.sh', $asideOf($w[0][1])] === $w[1]
    && ['unlinkFile', $w[0][1]] === $w[2]
);
$t->check('f) the snapin row is unchanged', $before === efdRow($pdo, 'snapins', 'sID'));
$t->check('f) the node holds only the original b.sh', [SUP_PATH . '/b.sh'] === $sorted($ssh->files));
$t->check('f) no queue row', [] === $queueRows());
$t->check('f) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// g) put() throws mid-transfer: the request fails, the row is unchanged, tmp
// is unlinked, the session is disconnected.
supSeed($pdo);
$post = supGeneralPost();
$post['description'] = 'desc-should-not-save';
$before = efdRow($pdo, 'snapins', 'sID');
$ssh = new SupSsh();
$ssh->putThrows = true;
list($status, $error) = supPost($post, 'b.sh', $ssh);
$w = supWrites($ssh);
$t->check("g) put throws: the request fails [$status $error]", $status >= 400);
$t->check(
    'g) tmp is unlinked and nothing is left on the node',
    2 === count($w) && 'put' === $w[0][0] && ['unlinkFile', $w[0][1]] === $w[1] && [] === $ssh->files
);
$t->check('g) the snapin row is unchanged', $before === efdRow($pdo, 'snapins', 'sID'));
$t->check('g) no queue row', [] === $queueRows());
$t->check('g) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// b2) A refused save whose rename back also fails: still a 409, and the PHP
// error log (written whatever FOG_LOG_ERROR says) names where the original
// now sits and where it belongs.
supSeed($pdo);
$baseline = (new \FOG\Items\Snapin(1))->editBaselineData();
$pdo->exec("UPDATE `snapins` SET `sDesc` = 'desc-by-other' WHERE `sID` = 1");
$post = supGeneralPost();
$post['description'] = 'desc-by-me';
$post['fog_base'] = json_encode(['node' => 'snapin', 'id' => 1] + $baseline);
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/b.sh'];
$ssh->fail = ['rename:.fogold-'];
$logFile = tempnam(sys_get_temp_dir(), 'sup-log-');
$oldLog = ini_set('error_log', $logFile);
list($status, $error) = supPost($post, 'b.sh', $ssh);
ini_set('error_log', (string)$oldLog);
$logged = (string)file_get_contents($logFile);
unlink($logFile);
$w = supWrites($ssh);
$t->check("b2) still a 409 [$status]", 409 === $status);
$t->check(
    'b2) the log names the aside path and the destination',
    isset($w[0][1])
    && false !== strpos($logged, $asideOf($w[0][1]))
    && false !== strpos($logged, SUP_PATH . '/b.sh')
);
$t->check('b2) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);
$t->check(
    'b2) the line names the node and the cause [' . trim($logged) . ']',
    false !== strpos($logged, 'sup-node') && false !== strpos($logged, 'the rename answered false')
    && false === strpos($logged, 'sup-secret-pass')
);

// b3) The same, and the rename back throws: still the 409, and one line with
// the cause.
supSeed($pdo);
$baseline = (new \FOG\Items\Snapin(1))->editBaselineData();
$pdo->exec("UPDATE `snapins` SET `sDesc` = 'desc-by-other' WHERE `sID` = 1");
$post = supGeneralPost();
$post['description'] = 'desc-by-me';
$post['fog_base'] = json_encode(['node' => 'snapin', 'id' => 1] + $baseline);
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/b.sh'];
$ssh->throws = ['rename:.fogold-'];
$lines = FogTestHarness::errorLogOf(static function () use ($post, $ssh, &$status) {
    list($status) = supPost($post, 'b.sh', $ssh);
});
$lines = array_values(preg_grep('/replaced snapin file/', $lines));
$t->check("b3) still a 409 [$status]", 409 === $status);
$t->check(
    'b3) one line names the node and the cause [' . implode(' | ', $lines) . ']',
    1 === count($lines) && false !== strpos($lines[0], 'sup-node') && false !== strpos($lines[0], 'sftp_rename broke')
);

// m) The snapin directory cannot be created: the request fails before any
// write, and the session is disconnected.
supSeed($pdo);
$post = supGeneralPost();
$before = efdRow($pdo, 'snapins', 'sID');
$ssh = new SupSsh();
$ssh->fail = ['sftp_mkdir'];
list($status, $error) = supPost($post, 'b.sh', $ssh);
$t->check("m) mkdir fails: the request fails [$status]", $status >= 400);
$t->check('m) nothing is put on the node', [] === supWrites($ssh));
$t->check('m) the snapin row is unchanged', $before === efdRow($pdo, 'snapins', 'sID'));
$t->check('m) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// h) Scorecard row 62, the edit page: another snapin names the uploaded file
// in the same storage group. The edit is refused 409 before any node call,
// the node's file and the row stay as they were. (Case c is the other half:
// a snapin that re-uploads its own file name is not refused.)
supSeed($pdo);
$pdo->exec(
    "INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (2, 'othersnapin', 'b.sh', '')"
);
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (2, 1, 1)');
$post = supGeneralPost();
$before = efdRow($pdo, 'snapins', 'sID');
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
list($status, $error) = supPost($post, 'b.sh', $ssh);
$t->check("h) another snapin's file: 409 [$status $error]", 409 === $status);
$t->check('h) no SSH call at all', [] === $ssh->calls);
$t->check(
    'h) the node still holds the two files',
    [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'] === $sorted($ssh->files)
);
$t->check('h) the edited snapin row is unchanged', $before === efdRow($pdo, 'snapins', 'sID'));
$t->check('h) no queue row', [] === $queueRows());

// i) The same, but the other snapin takes the name while the file uploads (a
// remote pick, #3089): the second check refuses, with the same answer. The
// upload goes, and the other snapin's file never moves.
$wantError = $error;
$rival = static function () use ($pdo) {
    $pdo->exec(
        "INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`) VALUES (2, 'othersnapin', 'b.sh', '')"
    );
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (2, 1, 1)');
};
// The check cannot read its rows: refused too.
$noRead = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `nfsGroupMembers` TO `nfsGroupMembersGone`');
};
foreach (['i) taken during the upload' => $rival, 'j) a failed second check' => $noRead] as $case => $during) {
    supSeed($pdo);
    $post = supGeneralPost();
    $post['description'] = 'desc-should-not-save';
    $before = efdRow($pdo, 'snapins', 'sID');
    $ssh = new SupSsh();
    $ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
    $ssh->onPut = $during;
    list($status, $error) = supPost($post, 'b.sh', $ssh);
    if ($during === $noRead) {
        $pdo->exec('RENAME TABLE `nfsGroupMembersGone` TO `nfsGroupMembers`');
    }
    $w = supWrites($ssh);
    $t->check("$case: 409 with the text of the first check [$status $error]", 409 === $status && $wantError === $error);
    $t->check(
        "$case: only the upload is removed",
        2 === count($w) && 'put' === $w[0][0] && $tmpName($w[0]) && ['unlinkFile', $w[0][1]] === $w[1]
        && [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'] === $sorted($ssh->files)
    );
    $t->check("$case: the edited row is unchanged", $before === efdRow($pdo, 'snapins', 'sID'));
    $t->check("$case: no queue row", [] === $queueRows());
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}

// k) The other snapin takes the name after the second check, so its file is
// the one that moved aside. It goes back, and it is not deleted.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
$ssh->onRename = $rival;
list($status, $error) = supPost($post, 'b.sh', $ssh);
$w = supWrites($ssh);
$t->check(
    "k) taken after the second check: 500 that names the uploaded file [$status $error]",
    500 === $status && isset($w[0][1]) && false !== strpos($error, $w[0][1])
);
$t->check(
    'k) the file moved aside goes back and nothing is deleted',
    3 === count($w) && ['sftp_rename', $asideOf($w[0][1]), SUP_PATH . '/b.sh'] === $w[2]
    && in_array(SUP_PATH . '/b.sh', $ssh->files, true)
);
$t->check('k) the session is disconnected', 'disconnect' === end($ssh->calls)[0]);

// l) The temporary file cannot be removed (#4500). Each place that removes it
// answers as it does when the removal works.
$places = [
    'put() throws' => static function (SupSsh $ssh) {
        $ssh->putThrows = true;
        return supGeneralPost();
    },
    'the move-aside fails' => static function (SupSsh $ssh) {
        $ssh->fail[] = 'rename:/b.sh';
        return supGeneralPost();
    },
    'the save is refused' => static function (SupSsh $ssh) use ($pdo) {
        $baseline = (new \FOG\Items\Snapin(1))->editBaselineData();
        $pdo->exec("UPDATE `snapins` SET `sDesc` = 'desc-by-other' WHERE `sID` = 1");
        $post = supGeneralPost();
        $post['description'] = 'desc-by-me';
        $post['fog_base'] = json_encode(['node' => 'snapin', 'id' => 1] + $baseline);
        return $post;
    },
];
// The calls that answer false, the calls that throw, and whether a line is due.
$removals = [
    'unlinkFile() works' => [[], [], false],
    'unlinkFile() answers false' => [['unlinkFile'], [], true],
    'unlinkFile() throws' => [[], ['unlinkFile'], true],
    'unlinkFile() answers false and isGone() throws' => [['unlinkFile'], ['isGone'], true],
    'unlinkFile() and isGone() throw' => [[], ['unlinkFile', 'isGone'], true],
];
/**
 * Post an upload of b.sh, and read what it logs about a temporary file.
 *
 * @param array  $post the POST fields
 * @param SupSsh $ssh  the stand-in
 *
 * @return array [status, error, log lines]
 */
$logged = static function (array $post, SupSsh $ssh) {
    $answer = [];
    $lines = FogTestHarness::errorLogOf(static function () use ($post, $ssh, &$answer) {
        $answer = supPost($post, 'b.sh', $ssh);
    });
    return [$answer[0], $answer[1], array_values(array_filter($lines, static function ($line) {
        return false !== strpos($line, 'temporary file');
    }))];
};
foreach ($places as $place => $arm) {
    $first = null;
    foreach ($removals as $removal => list($fail, $throws, $isLogged)) {
        $case = "l) $place, $removal";
        supSeed($pdo);
        $ssh = new SupSsh();
        $ssh->files = [SUP_PATH . '/a.sh', SUP_PATH . '/b.sh'];
        $ssh->fail = $fail;
        $ssh->throws = $throws;
        $post = $arm($ssh);
        list($status, $error, $lines) = $logged($post, $ssh);
        $first = $first ?? [$status, $error];
        $t->check("$case: the first error [$status $error]", $status >= 400 && $first === [$status, $error]);
        $w = supWrites($ssh);
        $t->check(
            "$case: " . ($isLogged ? 'one line names the node and the path' : 'no line') . ' [' . implode(' | ', $lines) . ']',
            $isLogged
                ? 1 === count($lines) && false !== strpos($lines[0], 'sup-node') && false !== strpos($lines[0], $w[0][1])
                : [] === $lines
        );
        $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
        $t->check("$case: b.sh is in its place", in_array(SUP_PATH . '/b.sh', $ssh->files, true));
    }
}

// l2) The upload stops before put() makes the file: there is nothing to
// remove, so no line, also when unlinkFile() throws.
foreach (['answers false' => [], 'throws' => ['unlinkFile']] as $how => $throws) {
    supSeed($pdo);
    $post = supGeneralPost();
    $ssh = new SupSsh();
    $ssh->folder = true;
    $ssh->throws = $throws;
    list($status, $error, $lines) = $logged($post, $ssh);
    $t->check(
        "l2) no temporary file, unlinkFile() $how: the folder is refused [$status $error]",
        400 === $status && false !== strpos($error, 'b.sh')
    );
    $t->check("l2) no temporary file, unlinkFile() $how: no line", [] === $lines);
    $t->check("l2) no temporary file, unlinkFile() $how: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}

// The lines about the old file that was moved aside (#4503).
$replaced = static function (callable $work) {
    return array_values(array_filter(FogTestHarness::errorLogOf($work), static function ($line) {
        return false !== strpos($line, 'replaced snapin file');
    }));
};
// One line with the node, each path and the cause, and no credential.
$oneLine = static function (array $lines, array $paths, $cause) {
    if (1 !== count($lines)) {
        return false;
    }
    foreach (array_merge(['sup-node', $cause], $paths) as $part) {
        if (false === strpos($lines[0], $part)) {
            return false;
        }
    }
    return false === strpos($lines[0], 'sup-secret-pass') && false === strpos($lines[0], '://');
};
// The calls that answer false, the calls that throw, whether unlinkFile()
// lies, and the cause in the line, null when no line is due.
$asideRemovals = [
    'unlinkFile() works' => [[], [], false, null],
    'unlinkFile() answers false' => [['unlinkFile'], [], false, 'the removal answered false'],
    'unlinkFile() throws' => [[], ['unlinkFile'], false, 'unlinkFile broke'],
    'unlinkFile() answers false and isGone() throws' => [['unlinkFile'], ['isGone'], false, 'the removal answered false'],
    'unlinkFile() answers false for a file it removed' => [[], [], true, null],
];
$dest = SUP_PATH . '/b.sh';

// n) The old file cannot be removed after the save (#4503): still a success.
foreach ($asideRemovals as $removal => list($fail, $throws, $lies, $cause)) {
    $case = "n) edit page, $removal";
    supSeed($pdo);
    $post = supGeneralPost();
    $ssh = new SupSsh();
    $ssh->files = [SUP_PATH . '/a.sh', $dest];
    $ssh->fail = $fail;
    $ssh->throws = $throws;
    $ssh->lies = $lies;
    $answer = [];
    $lines = $replaced(static function () use ($post, $ssh, &$answer) {
        $answer = supPost($post, 'b.sh', $ssh);
    });
    $w = supWrites($ssh);
    $t->check("$case: 202 [{$answer[0]} {$answer[1]}]", 202 === $answer[0]);
    $t->check(
        "$case: " . (null === $cause ? 'no line' : 'one line names the node, the path and the cause') . ' [' . implode(' | ', $lines) . ']',
        null === $cause ? [] === $lines : $oneLine($lines, [$asideOf($w[0][1])], $cause)
    );
    $t->check("$case: b.sh is in its place", in_array($dest, $ssh->files, true));
    $t->check(
        "$case: the old name is still queued",
        [['fdqPathName' => 'a.sh', 'fdqPathType' => 'Snapin']] === $queueRows()
    );
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}

// o) The move into place fails after the save, and the old file cannot go
// back (#4503): still an error, and one line says where the old file is.
// The calls that answer false, the calls that throw, the cause.
$restores = [
    'the rename back answers false' => [['rename:.fogupload-', 'rename:.fogold-'], [], 'the rename answered false'],
    'the rename back throws' => [['rename:.fogupload-'], ['rename:.fogold-'], 'sftp_rename broke'],
];
foreach ($restores as $how => list($fail, $throws, $cause)) {
    $case = "o) edit page, $how";
    supSeed($pdo);
    $post = supGeneralPost();
    $ssh = new SupSsh();
    $ssh->files = [$dest];
    $ssh->fail = $fail;
    $ssh->throws = $throws;
    $answer = [];
    $lines = $replaced(static function () use ($post, $ssh, &$answer) {
        $answer = supPost($post, 'b.sh', $ssh);
    });
    $w = supWrites($ssh);
    $t->check("$case: 500 [{$answer[0]} {$answer[1]}]", 500 === $answer[0]);
    $t->check(
        "$case: one line names the node, both paths and the cause [" . implode(' | ', $lines) . ']',
        $oneLine($lines, [$asideOf($w[0][1]), $dest], $cause)
    );
    $t->check("$case: the old file is kept", in_array($asideOf($w[0][1]), $ssh->files, true));
    // FOG's own answer, also when the rename back throws.
    $t->check(
        "$case: the message names both files [{$answer[1]}]",
        false !== strpos($answer[1], $w[0][1]) && false !== strpos($answer[1], $asideOf($w[0][1]))
    );
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}

// p) The same two for the create and the upload route (_replaceFile()).
$move = new \ReflectionMethod(\FOG\Items\Snapin::class, '_moveIntoPlace');
$move->setAccessible(true);
$node = null;
FogTestHarness::getStatic('FOGBase', 'HookManager')->processEvent('MASTER_STORAGE_NODE', ['StorageNode' => &$node]);
$tmp = $dest . '.fogupload-0123456789ab';
$moveIt = static function (SupSsh $ssh) use ($move, $node, $tmp, $dest, $replaced) {
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
    $ssh->files = [$dest, $tmp];
    $error = null;
    $lines = $replaced(static function () use ($move, $node, $tmp, $dest, &$error) {
        try {
            $move->invoke(null, $node, $tmp, $dest);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
    });
    return [$error, $lines];
};
foreach ($asideRemovals as $removal => list($fail, $throws, $lies, $cause)) {
    $case = "p) create and upload, $removal";
    $ssh = new SupSsh();
    $ssh->fail = $fail;
    $ssh->throws = $throws;
    $ssh->lies = $lies;
    list($error, $lines) = $moveIt($ssh);
    $w = supWrites($ssh);
    $t->check("$case: no error [$error]", null === $error);
    $t->check(
        "$case: " . (null === $cause ? 'no line' : 'one line names the node, the path and the cause') . ' [' . implode(' | ', $lines) . ']',
        null === $cause ? [] === $lines : $oneLine($lines, [$w[0][2]], $cause)
    );
    $t->check("$case: the new file is in its place", in_array($dest, $ssh->files, true));
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}
foreach ($restores as $how => list($fail, $throws, $cause)) {
    $case = "p) create and upload, $how";
    $ssh = new SupSsh();
    $ssh->fail = $fail;
    $ssh->throws = $throws;
    list($error, $lines) = $moveIt($ssh);
    $w = supWrites($ssh);
    $t->check("$case: still an error [$error]", false !== strpos((string)$error, 'Failed to move the uploaded'));
    $t->check(
        "$case: one line names the node, both paths and the cause [" . implode(' | ', $lines) . ']',
        $oneLine($lines, [$w[0][2], $dest], $cause)
    );
    $t->check("$case: the old file is kept", in_array($w[0][2], $ssh->files, true));
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
}

// q) The lookup of the current file, or its move aside, throws before the save
// (#4503): the upload goes, the session is closed and nothing is saved.
foreach (['the lookup throws' => 'exists', 'the move-aside throws' => 'rename:/b.sh'] as $how => $throw) {
    $case = "q) $how";
    supSeed($pdo);
    $post = supGeneralPost();
    $post['description'] = 'desc-should-not-save';
    $before = efdRow($pdo, 'snapins', 'sID');
    $ssh = new SupSsh();
    $ssh->files = [$dest];
    $ssh->throws = [$throw];
    list($status, $error) = supPost($post, 'b.sh', $ssh);
    $t->check("$case: the request fails [$status $error]", $status >= 400);
    $t->check("$case: the upload is removed [" . implode(' ', $ssh->files) . ']', [$dest] === $sorted($ssh->files));
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
    $t->check("$case: the snapin row is unchanged", $before === efdRow($pdo, 'snapins', 'sID'));
}

// r) The move into place throws after the old file moved aside (#4503). The
// old file goes back only when nothing is at its name. Each case: the calls
// that answer false, the calls that throw, where the old file ends ('back' or
// 'aside'), whether the new file landed, and the cause in the line, null when
// no line is due.
/** @var array<string, array{0: string[], 1: string[], 2: string, 3: bool, 4: ?string}> $thrown */
$thrown = [
    'the old file goes back' => [[], ['rename:.fogupload-'], 'back', false, null],
    'the rename back answers false too' => [['rename:.fogold-'], ['rename:.fogupload-'], 'aside', false, 'the rename answered false'],
    'the rename back throws too' => [[], ['rename:.fogupload-', 'rename:.fogold-'], 'aside', false, 'sftp_rename broke'],
    'the new file did land' => [[], ['landed:.fogupload-'], 'aside', true, 'a file is there'],
    'isGone() throws' => [[], ['rename:.fogupload-', 'isGone'], 'aside', false, 'FOG cannot tell'],
    'nothing can be confirmed' => [['isGone'], ['rename:.fogupload-'], 'aside', false, 'FOG cannot tell'],
];
foreach ($thrown as $how => list($fail, $throws, $old, $landed, $cause)) {
    foreach (['edit page', 'create and upload'] as $path) {
        $case = "r) $path, the move into place throws, $how";
        $ssh = new SupSsh();
        $ssh->fail = $fail;
        $ssh->throws = $throws;
        if ('edit page' === $path) {
            supSeed($pdo);
            $post = supGeneralPost();
            $ssh->files = [$dest];
            $answer = [];
            $lines = $replaced(static function () use ($post, $ssh, &$answer) {
                $answer = supPost($post, 'b.sh', $ssh);
            });
            $first = 500 === $answer[0] && 'sftp_rename broke' === $answer[1];
        } else {
            list($error, $lines) = $moveIt($ssh);
            $first = 'sftp_rename broke' === $error;
        }
        $w = supWrites($ssh);
        $aside = $w['edit page' === $path ? 1 : 0][2];
        $t->check("$case: the first error reaches the user", $first);
        $t->check(
            "$case: the old file is " . $old,
            ('back' === $old) === !in_array($aside, $ssh->files, true)
            && ('back' === $old ? in_array($dest, $ssh->files, true) : $landed === in_array($dest, $ssh->files, true))
        );
        $backs = array_filter($w, static function ($c) use ($aside) {
            return 'sftp_rename' === $c[0] && $aside === $c[1];
        });
        if ($landed || false !== strpos((string)$cause, 'cannot tell')) {
            $t->check("$case: no rename back", [] === $backs);
        }
        $t->check(
            "$case: " . (null === $cause ? 'no line' : 'one line names the node, both paths and the cause') . ' [' . implode(' | ', $lines) . ']',
            null === $cause ? [] === $lines : $oneLine($lines, [$aside, $dest], $cause)
        );
        $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
    }
}

// s) A throw after the move-aside and before the save (#4503): the old file
// goes back, the upload goes and the session is closed.
foreach (['set', 'get'] as $breaks) {
    $case = "s) $breaks() throws after the move-aside";
    supSeed($pdo);
    $post = supGeneralPost();
    $post['description'] = 'desc-by-me';
    $before = efdRow($pdo, 'snapins', 'sID');
    $ssh = new SupSsh();
    $ssh->files = [$dest];
    list($status, $error) = supPost($post, 'b.sh', $ssh, static function ($page) use ($ssh, $breaks) {
        $obj = $page->breakable();
        $ssh->onRename = static function () use ($obj, $breaks) {
            $obj->breaks = $breaks;
        };
    });
    $t->check(
        "$case: no file is left aside or temporary [$status $error " . implode(' ', $ssh->files) . ']',
        [$dest] === $sorted($ssh->files)
    );
    $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
    // get() is read before the move now, so only set() still throws here.
    if ('set' === $breaks) {
        $t->check("$case: the request fails [$status]", $status >= 400 && 'set broke' === $error);
        $t->check("$case: the snapin row is unchanged", $before === efdRow($pdo, 'snapins', 'sID'));
    }
}

// u) The move aside happens, and then answers false or throws (#4503). The row
// names a file that is only at the aside name, so it goes back. Each case: the
// answer, the calls that answer false, where the old file ends, and the cause
// in the line, null when no line is due.
$asides = [
    'it landed and answers false' => ['false', [], 'back', null],
    'it landed and throws' => ['throw', [], 'back', null],
    'it landed, the rename back answers false' => ['false', ['rename:.fogold-'], 'aside', 'the rename answered false'],
    'nothing moved, nothing can be confirmed' => ['', ['rename:/b.sh', 'isGone'], 'never moved', 'a file is there'],
];
foreach ($asides as $how => list($answerAs, $fail, $old, $cause)) {
    foreach (['edit page', 'create and upload'] as $path) {
        $case = "u) $path, the move aside: $how";
        $ssh = new SupSsh();
        $ssh->aside = $answerAs;
        $ssh->fail = $fail;
        if ('edit page' === $path) {
            supSeed($pdo);
            $post = supGeneralPost();
            $ssh->files = [$dest];
            $answer = [];
            $lines = $replaced(static function () use ($post, $ssh, &$answer) {
                $answer = supPost($post, 'b.sh', $ssh);
            });
            $failed = $answer[0] >= 400;
        } else {
            list($error, $lines) = $moveIt($ssh);
            $failed = null !== $error;
        }
        $aside = '';
        foreach (supWrites($ssh) as $call) {
            if ('sftp_rename' === $call[0] && $dest === $call[1]) {
                $aside = $call[2];
            }
        }
        $t->check("$case: an error", $failed);
        $t->check(
            "$case: the old file is $old [" . implode(' ', $ssh->files) . ']',
            ('aside' === $old) === in_array($aside, $ssh->files, true)
            && ('aside' !== $old) === in_array($dest, $ssh->files, true)
        );
        $t->check(
            "$case: " . (null === $cause ? 'no line' : 'one line names the node, both paths and the cause') . ' [' . implode(' | ', $lines) . ']',
            null === $cause ? [] === $lines : $oneLine($lines, [$aside, $dest], $cause)
        );
        $t->check("$case: the session is disconnected", 'disconnect' === end($ssh->calls)[0]);
    }
}

// v) The move into place fails on the edit page: the upload stays on the node,
// and one line names it (#4503). Each case: the calls that answer false, the
// calls that throw, whether another snapin takes the name, and the cause, null
// when the upload is gone.
/** @var array<string, array{0: string[], 1: string[], 2: bool, 3: ?string}> $uploads */
$uploads = [
    'the rename answers false' => [['rename:.fogupload-'], [], false, 'the rename answered false'],
    'the rename throws' => [[], ['rename:.fogupload-'], false, 'sftp_rename broke'],
    'another snapin names the file' => [[], [], true, 'another snapin names the file'],
    'the rename lands and throws' => [[], ['landed:.fogupload-'], false, null],
];
foreach ($uploads as $how => list($fail, $throws, $taken, $cause)) {
    $case = "v) $how";
    supSeed($pdo);
    $post = supGeneralPost();
    $ssh = new SupSsh();
    $ssh->files = [$dest];
    $ssh->fail = $fail;
    $ssh->throws = $throws;
    $ssh->onRename = $taken ? $rival : null;
    $lines = FogTestHarness::errorLogOf(static function () use ($post, $ssh) {
        supPost($post, 'b.sh', $ssh);
    });
    $lines = array_values(preg_grep('/uploaded snapin file/', $lines));
    $tmp = supWrites($ssh)[0][1];
    $t->check(
        "$case: " . (null === $cause ? 'no upload left, no line' : 'the upload is kept and one line names it') . ' [' . implode(' | ', $lines) . ']',
        null === $cause
            ? [] === $lines && !in_array($tmp, $ssh->files, true)
            : $oneLine($lines, [$tmp], $cause) && in_array($tmp, $ssh->files, true)
    );
}

// w) A line says "remains" only when the node shows the file, else "can
// remain" (#4503). Unconfirmed: the file is not listed and isGone() cannot say.
$aside = $dest . '.fogold-0123456789ab';
$tmp = $dest . '.fogupload-0123456789ab';
// $node is the page's global by now, so the storage node has its own name.
$supNode = new \FOG\Items\StorageNode();
$supNode->set('name', 'sup-node');
$statics = [
    'the temporary file' => [$tmp, static function () use ($supNode, $tmp) {
        \FOG\Items\Snapin::removeUploadTemp($supNode, $tmp);
    }],
    'the replaced file' => [$aside, static function () use ($supNode, $aside) {
        \FOG\Items\Snapin::removeReplacedFile($supNode, $aside);
    }],
    'the kept upload' => [$tmp, static function () use ($supNode, $tmp) {
        \FOG\Items\Snapin::logKeptUpload($supNode, $tmp, 'why');
    }],
    'the file not put back' => [$aside, static function () use ($supNode, $aside, $dest) {
        \FOG\Items\Snapin::restoreReplacedFile($supNode, $aside, $dest);
    }],
];
foreach ($statics as $which => list($path, $call)) {
    foreach (['it remains at ' => true, 'it can remain at ' => false] as $words => $there) {
        $ssh = new SupSsh();
        $ssh->files = $there ? [$path] : [];
        $ssh->fail = ['unlinkFile', 'isGone', 'rename:.fogold-'];
        FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
        $lines = FogTestHarness::errorLogOf($call);
        $t->check(
            "w) $which: '" . trim($words) . "' [" . implode(' | ', $lines) . ']',
            1 === count($lines) && false !== strpos($lines[0], $words . $path)
        );
    }
}

// x) FOG cannot check who names the file after the save: the line does not say
// that another snapin does.
supSeed($pdo);
$post = supGeneralPost();
$ssh = new SupSsh();
$ssh->files = [$dest];
$ssh->onRename = $noRead;
$lines = FogTestHarness::errorLogOf(static function () use ($post, $ssh) {
    supPost($post, 'b.sh', $ssh);
});
$pdo->exec('RENAME TABLE `nfsGroupMembersGone` TO `nfsGroupMembers`');
$lines = array_values(preg_grep('/uploaded snapin file/', $lines));
$t->check(
    'x) a failed check: the line says that FOG could not check [' . implode(' | ', $lines) . ']',
    1 === count($lines) && false !== strpos($lines[0], 'another snapin names the file, or FOG could not check')
);

$t->finish();
