<?php
/**
 * One host that cannot be rendered does not cost the others their U-Boot
 * boot file (#3413).
 *
 * UbootTftpSync::reconcile() and materializeMany() stopped at the first host
 * whose render threw. The hosts after it got no file, and reconcile() also
 * skipped its cleanup of the files of ended tasks.
 *
 * Drives the real methods. The menu render is a stub that throws for the
 * hosts in $broken, because the render has its own tests, and the TFTP server
 * is an array. Pinned:
 *  - the hosts before and after a failed one get their file, in both methods;
 *  - the failed host ends with no file, also when it had an old one, and the
 *    fault log names the host and the reason;
 *  - a failed upload counts as a failed host;
 *  - reconcile() still deletes the file of an ended task;
 *  - when the task listing or a MAC listing fails, reconcile() and
 *    removeMany() delete nothing;
 *  - a boot kernel that is missing on the server costs no host the file it
 *    already has;
 *  - hold() keeps both batch methods off the TFTP server until release().
 *
 * Usage: php tests/uboot-tftp-sync-per-host.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Boot\UbootTftpSync;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('uboot-tftp-sync-per-host');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

/**
 * Stands in for UbootBootMenu: the document names the host.
 */
class PerHostMenuStub
{
    const TFTP_FILE_DIR = 'fog-uboot';

    /** @var int[] hosts whose render throws */
    public static $broken = [];

    /** @var string[] the kernel files every menu names */
    public static $kernels = [];

    public static function buildForHost($Host, $tftp = false, $renderOnly = false)
    {
        $id = (int)$Host->get('id');
        if (in_array($id, self::$broken, true)) {
            throw new \Exception('No nodes available');
        }
        return ['content' => 'boot host ' . $id, 'files' => self::$kernels];
    }
}
class_alias('PerHostMenuStub', 'FOG\Boot\UbootBootMenu');

/**
 * Stands in for FOGSSH: the files are an array.
 */
class PerHostTftp
{
    /** @var array<string, string> path => content */
    private $_files = [];

    /** @var int */
    private $_connects = 0;

    /** @var string the path whose upload fails */
    private $_refused = '';

    public function __set($name, $value)
    {
    }

    /**
     * Starts a case.
     *
     * @param array  $files   file name => content
     * @param string $refused the file name whose upload fails
     *
     * @return void
     */
    public function reset(array $files, $refused = '')
    {
        $this->_files = [];
        foreach ($files as $name => $content) {
            $this->_files['/tftpboot/pxelinux.cfg/' . $name] = $content;
        }
        $this->_refused = $refused;
        $this->_connects = 0;
    }

    /**
     * @return array file name => content, sorted by name
     */
    public function files()
    {
        $out = [];
        foreach ($this->_files as $path => $content) {
            $out[basename($path)] = $content;
        }
        ksort($out);
        return $out;
    }

    /**
     * @return int connects since reset()
     */
    public function connects()
    {
        return $this->_connects;
    }

    public function connect()
    {
        $this->_connects++;
        return $this;
    }

    public function disconnect()
    {
    }

    public function exists($path)
    {
        return in_array($path, ['/tftpboot/pxelinux.cfg', '/tftpboot/fog-uboot'], true)
            || isset($this->_files[$path]);
    }

    public function put($local, $remote)
    {
        if (basename($remote) === $this->_refused) {
            throw new \Exception('Could not send data from file');
        }
        $this->_files[$remote] = (string)file_get_contents($local);
    }

    public function sftp_chmod($path, $mode)
    {
        return true;
    }

    public function unlinkFile($path)
    {
        unset($this->_files[$path]);
    }

    public function scanFilesystem($dir)
    {
        return array_keys($this->_files);
    }
}
$tftp = new PerHostTftp();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $tftp);

/**
 * One row of a class: every column it declares, '' unless $values names it.
 *
 * @param object $obj    the object
 * @param array  $values column => value
 *
 * @return array
 */
function perHostRow($obj, array $values)
{
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    return array_merge(array_fill_keys(array_values($p->getValue($obj)), ''), $values);
}

/**
 * The U-Boot file name of a host. Host N has the MAC 02:00:00:00:00:0N.
 *
 * @param int $id the host
 *
 * @return string
 */
function perHostFile($id)
{
    return sprintf('01-02-00-00-00-00-%02x', $id);
}

// Hosts 1, 2 and 3 each have one live task: task 10 + the host id.
$GLOBALS['listFails'] = false;
$GLOBALS['macFails'] = 0;
$db->responder = function ($sql, $params) use ($db) {
    $db->error = false;
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [
            ['settingKey' => 'FOG_TFTP_HOST', 'settingValue' => 'tftp.example.test'],
            ['settingKey' => 'FOG_TFTP_FTP_USERNAME', 'settingValue' => 'u'],
            ['settingKey' => 'FOG_TFTP_FTP_PASSWORD', 'settingValue' => 'p'],
            ['settingKey' => 'FOG_TFTP_ROOT_DIR', 'settingValue' => '/tftpboot'],
        ];
    }
    $id = (int)($params[':id'] ?? $params['id'] ?? 0);
    if (preg_match('/WHERE `hostID`=:id\b/', $sql)) {
        return perHostRow(new \FOG\Items\Host(), ['hostID' => $id, 'hostName' => 'h' . $id]);
    }
    if (preg_match('/WHERE `taskID`=:id\b/', $sql)) {
        return perHostRow(new \FOG\Items\Task(), ['taskID' => $id,
            'taskHostID' => $id - 10, 'taskTypeID' => 1, 'taskStateID' => 1]);
    }
    if (false !== strpos($sql, 'SELECT `hmMAC` FROM `hostMAC`')) {
        if ($GLOBALS['macFails'] && (int)reset($params) === $GLOBALS['macFails']) {
            $db->error = 'server has gone away';
            return [];
        }
        return [['hmMAC' => sprintf('02:00:00:00:00:%02x', (int)reset($params))]];
    }
    // The tasks of one host: Host::loadTask().
    if (false !== strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
        return [['taskID' => 10 + (int)reset($params)]];
    }
    // The hosts with a live task: reconcile(), and removeMany()'s own read.
    if (preg_match('/^SELECT (DISTINCT )?`taskHostID` FROM `tasks`/', $sql)) {
        if ($GLOBALS['listFails']) {
            // A failed query: ->error is set and there are no rows.
            $db->error = 'server has gone away';
            return [];
        }
        return [['taskHostID' => 1], ['taskHostID' => 2], ['taskHostID' => 3]];
    }
    return null;
};

$faultDir = rtrim(FOG_LOG_DIR, '/') . '/faults';
@mkdir($faultDir, 0777, true);
$faults = function () use ($faultDir) {
    $text = '';
    foreach ((array)glob($faultDir . '/*.log') as $file) {
        $text .= (string)file_get_contents((string)$file);
    }
    return $text;
};

$t = new FogChecks();
$t->check(
    'fixture: a host has its MAC and a live task',
    ['02:00:00:00:00:02'] === (new \FOG\Items\Host(2))->getMyMacs()
    && (new \FOG\Items\Host(2))->get('task')->isValid()
);
$others = [perHostFile(1) => 'boot host 1', perHostFile(3) => 'boot host 3'];
// Host 2 has the file of an ended task. Host 9 has no live task.
$old = [perHostFile(2) => 'old 2', perHostFile(9) => 'old 9', 'default' => 'not ours'];

foreach (['materializeMany', 'reconcile'] as $method) {
    $run = function () use ($method) {
        'reconcile' === $method
            ? UbootTftpSync::reconcile()
            : UbootTftpSync::materializeMany([1, 2, 3]);
    };
    // Only reconcile() looks at a host it was not given.
    $kept = 'reconcile' === $method
        ? ['default' => 'not ours']
        : [perHostFile(9) => 'old 9', 'default' => 'not ours'];
    $expect = $others + $kept;
    ksort($expect);

    PerHostMenuStub::$broken = [2];
    $tftp->reset($old);
    $run();
    $t->check(
        "$method(): the hosts around a failed one get their file, and it has none",
        $expect === $tftp->files()
    );
    $t->check(
        "$method(): the fault log names the host and the reason",
        false !== strpos($faults(), "UbootTftpSync::$method: host 2: No nodes available")
    );

    PerHostMenuStub::$broken = [];
    $tftp->reset($old, perHostFile(2));
    $run();
    $t->check(
        "$method(): a failed upload leaves that host no file, and the others theirs",
        $expect === $tftp->files()
    );
}

$tftp->reset($old);
$GLOBALS['listFails'] = true;
UbootTftpSync::reconcile();
$GLOBALS['listFails'] = false;
$sorted = $old;
ksort($sorted);
$t->check(
    'reconcile(): a failed task listing deletes nothing',
    $sorted === $tftp->files()
);
$t->check(
    'and says so in the fault log',
    false !== strpos($faults(), 'UbootTftpSync::reconcile: Unable to list the active tasks')
);
// removeMany() reads the same list. The failure must come before a delete.
$GLOBALS['listFails'] = true;
UbootTftpSync::removeMany([2, 9]);
$GLOBALS['listFails'] = false;
$t->check('removeMany(): a failed task listing deletes nothing', $sorted === $tftp->files());

$GLOBALS['macFails'] = 2;
UbootTftpSync::reconcile();
$t->check(
    'reconcile(): a failed MAC listing deletes nothing',
    isset($tftp->files()[perHostFile(2)], $tftp->files()[perHostFile(9)])
);
$tftp->reset($old);
UbootTftpSync::removeMany([9, 2]);
$t->check('removeMany(): a failed MAC listing deletes nothing', $sorted === $tftp->files());
$GLOBALS['macFails'] = 0;

PerHostMenuStub::$kernels = ['arm_Image_that_is_not_here'];
$tftp->reset($old);
UbootTftpSync::reconcile();
PerHostMenuStub::$kernels = [];
$expect = [perHostFile(2) => 'old 2', 'default' => 'not ours'];
ksort($expect);
$t->check(
    'reconcile(): a missing kernel keeps the file of a live host, and still removes an old one',
    $expect === $tftp->files()
);

$tftp->reset($old);
UbootTftpSync::hold();
UbootTftpSync::materializeMany([1]);
UbootTftpSync::removeMany([2, 3, 9]);
$t->check(
    'hold(): no batch method reaches the TFTP server',
    0 === $tftp->connects() && $sorted === $tftp->files()
);
UbootTftpSync::release();
$expect = $others + [perHostFile(2) => 'boot host 2', 'default' => 'not ours'];
ksort($expect);
$t->check(
    'release(): one connection; a host with a live task has a new file, the other none',
    1 === $tftp->connects() && $expect === $tftp->files()
);
UbootTftpSync::materializeMany([1]);
$t->check('after release() the work is not held', 2 === $tftp->connects());

$t->finish();
