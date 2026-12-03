<?php
/**
 * Replication runs lftp as the storage account, never as root (#2366).
 *
 * The storage account owns the image and snapin trees, so it can swap a
 * folder for a symlink after the PHP checks. A root lftp follows the link and
 * uploads any file on the server. replicateItems() now starts lftp through
 * setpriv, as the account named by STORAGE_FTP_USERNAME, and refuses the
 * transfer when the account or setpriv is missing: it never falls back to
 * root. startTasking() gives the one transfer log file to the account.
 *
 * This runs the REAL replicateItems() (image, snapin and sync item) and the
 * REAL startTasking(), lifted by tests/lib/replicate-items-harness.php. The
 * account lookup and the setpriv lookup are the harness seams. Only the
 * outside world is stubbed. The real-run proof (setpriv against a root-only
 * file, and lftp against an FTP server) is in the PR body, not in this file,
 * because it needs root.
 *
 * Usage: php tests/replicate-items-run-as-account.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-run-as-account');

ReplicateItemsHarness::load(
    "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public \$deleted = [];\n"
    . "    public function delete(\$p) { \$this->deleted[] = \$p; }\n"
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    // The target holds a.txt at the wrong size, so a pass that gets as far
    // as the compare loop deletes it.
    . "    public function rawlist(\$arg) {\n"
    . "        return [\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 .',\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 ..',\n"
    . "            '-rw-r--r--    1 0        0              99 Dec 02 12:00 a.txt'\n"
    . "        ];\n"
    . "    }\n"
);
// The single-file branch asks file_exists() for the target file over ftp://.
eval(
    "namespace FOGTest;\n"
    . "function file_exists(\$p) {\n"
    . "    return 0 === strpos((string)\$p, 'ftp://') ? false : \\file_exists(\$p);\n"
    . "}\n"
);

$work = sys_get_temp_dir() . '/fog-risn-runas-' . getmypid();
foreach (['/m/snaps', '/m/ftp/drv', '/m/ftp/img'] as $d) {
    if (!is_dir($work . $d) && !mkdir($work . $d, 0777, true)) {
        fwrite(STDERR, "cannot create $work$d\n");
        exit(1);
    }
}
file_put_contents($work . '/m/snaps/setup.exe', 'x');
file_put_contents($work . '/m/ftp/drv/a.txt', 'x');
file_put_contents($work . '/m/ftp/img/a.txt', 'x');
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || $entry->isFile()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});

$mk = function ($id, $master, $ftp, $snap) {
    return (object)[
        'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
        'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
        'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
        'ftppath' => $ftp, 'snapinpath' => $snap
    ];
};
\FOGTest\Route::$nodes = [
    1 => $mk(1, true, $work . '/m/ftp', $work . '/m/snaps'),
    2 => $mk(2, false, '/images', '/opt/fog/snapins'),
];
\FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
\FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();

$items = [
    'image' => new \FOGTest\Item('Image', [
        'id' => 3, 'name' => 'img', 'path' => 'img', 'storagegroups' => [1]
    ]),
    'snapin' => new \FOGTest\Item('Snapin', [
        'id' => 2, 'name' => 'Drivers', 'file' => 'setup.exe', 'storagegroups' => [1]
    ]),
    'sync item' => new \FOGTest\Item('SyncPath', [
        'id' => 1, 'name' => 'Drivers', 'path' => 'drv', 'storagegroups' => [1]
    ]),
];

/**
 * Runs the real replicateItems() for one item.
 *
 * @return array [Svc, log lines]
 */
$run = function ($item) {
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\Svc::$FOGFTP->deleted = [];
    $svc = new \FOGTest\Svc();
    $svc->startReturn = $GLOBALS['startReturn'] ?? null;
    $isSnapin = 'Snapin' === $item->type;
    @$svc->replicateItems(1, 1, $item, false, $isSnapin);
    return [$svc, \FOGTest\Svc::$out];
};

$t = new FogChecks();
$prefix = [
    '/usr/bin/setpriv', '--reuid=4242', '--regid=4343',
    '--init-groups', '--', 'lftp'
];
foreach ($items as $kind => $item) {
    \FOGTest\Svc::$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'];
    \FOGTest\Svc::$setpriv = '/usr/bin/setpriv';
    list($svc, $out) = $run($item);
    $t->check(
        "$kind: one transfer starts",
        1 === count($svc->startedArgv)
    );
    $t->check(
        "$kind: the argv starts with setpriv as the account, then lftp",
        $prefix === array_slice($svc->startedArgv[0] ?? [], 0, 6)
    );
    $t->check(
        "$kind: startTasking is told the account, to give it the log",
        [['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct']] === $svc->startedRunAs
    );
    $t->check(
        "$kind: no output line carries the node password",
        [] === preg_grep('/,p\b/', $out)
    );
    // The control for the no-delete checks below: with an account, the
    // compare loop does delete the target's wrong-size file. A snapin is one
    // file and is compared another way.
    $deletes = 'Snapin' !== $item->type;
    if ($deletes) {
        $t->check(
            "$kind: with an account the wrong-size target file is deleted (control)",
            [] !== \FOGTest\Svc::$FOGFTP->deleted
        );
    }

    // No account: the transfer is refused, nothing starts, nothing is deleted.
    \FOGTest\Svc::$account = null;
    list($svc, $out) = $run($item);
    $t->check(
        "$kind: no account refuses the transfer and starts nothing",
        [] === $svc->startedArgv && [] === $svc->startedRunAs
    );
    $t->check(
        "$kind: no account deletes no target file",
        [] === \FOGTest\Svc::$FOGFTP->deleted
    );
    $t->check(
        "$kind: no account logs one line that names the cause",
        1 === count(preg_grep('/cannot run as the storage account, because the storage account does not exist/', $out))
    );

    // An account that is root: refused with its own line.
    \FOGTest\Svc::$account = ['uid' => 0, 'gid' => 0, 'name' => 'root', 'dir' => '/root'];
    list($svc, $out) = $run($item);
    $t->check(
        "$kind: a uid 0 account refuses the transfer, starts nothing, deletes nothing",
        [] === $svc->startedArgv && [] === \FOGTest\Svc::$FOGFTP->deleted
    );
    $t->check(
        "$kind: a uid 0 account logs one line that names the cause",
        1 === count(preg_grep('/cannot run as the storage account, because the storage account is root\./', $out))
    );
    \FOGTest\Svc::$account = ['uid' => 4242, 'gid' => 0, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'];
    list($svc, $out) = $run($item);
    $t->check(
        "$kind: a gid 0 account refuses the transfer too",
        [] === $svc->startedArgv
    );

    // No setpriv: the transfer is refused, nothing starts, no root fallback.
    \FOGTest\Svc::$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'];
    \FOGTest\Svc::$setpriv = null;
    list($svc, $out) = $run($item);
    $t->check(
        "$kind: no setpriv refuses the transfer and starts nothing",
        [] === $svc->startedArgv && [] === $svc->startedRunAs
    );
    $t->check(
        "$kind: no setpriv deletes no target file",
        [] === \FOGTest\Svc::$FOGFTP->deleted
    );
    $t->check(
        "$kind: no setpriv logs one line that names the cause",
        1 === count(preg_grep('/cannot run as the storage account, because the setpriv command is not installed/', $out))
    );

    // The log cannot be given to the account: refused and logged.
    \FOGTest\Svc::$setpriv = '/usr/bin/setpriv';
    $GLOBALS['startReturn'] = false;
    list($svc, $out) = $run($item);
    $GLOBALS['startReturn'] = null;
    $t->check(
        "$kind: a log that cannot be chowned refuses the transfer and logs it",
        [] === $svc->startedArgv
            && 1 === count(preg_grep('/cannot give the transfer log to the storage account/', $out))
    );
}

// ---------------------------------------------------------------------------
// The real startTasking(): the transfer log goes to the account. The test runs
// as itself, so it hands the log to its own uid and gid, which chown allows
// without root.
// ---------------------------------------------------------------------------
$service = dirname(__DIR__) . '/packages/web/src/Service/FOGService.php';
eval(
    "namespace FOGTest2;\n"
    . "class Task {\n"
    . "    public \$procRef = [];\n"
    . "    public \$procPipes = [];\n"
    . "    public static \$log = 'x.log';\n"
    . "    protected static function wlog(\$s, \$p) { file_put_contents(\$p, \$s, FILE_APPEND); }\n"
    . FogTestHarness::liftMethod($service, 'startTasking') . "\n"
    . FogTestHarness::liftMethod($service, '_setprivPath') . "\n"
    . "    public static function setprivFor(\$c) { return self::_setprivPath(\$c); }\n"
    . "}\n"
);
$uid = getmyuid();
// A group other than the primary one, so a chgrp that never runs is seen: a
// new file takes the primary group. As root, any other gid will do.
$gid = getmygid();
foreach (posix_getgroups() as $g) {
    if ($g !== $gid) {
        $gid = $g;
        break;
    }
}
if (getmygid() === $gid) {
    $gid = 0 === $uid ? 65534 : $gid;
}
$log = $work . '/transfer.log';
$task = new \FOGTest2\Task();
\FOGTest2\Task::$log = $work . '/service.log';
$ret = $task->startTasking(
    ['true'],
    $log,
    0,
    'node',
    'Image:img',
    ['uid' => $uid, 'gid' => $gid, 'name' => 'fakeacct', 'dir' => '/home/fakeacct']
);
$t->check(
    'startTasking: the log is created and given to the account, and the command starts',
    true === $ret && is_file($log)
        && $uid === fileowner($log) && $gid === filegroup($log)
        && isset($task->procRef['node']['Image:img'][0])
);
foreach ($task->procRef['node'] ?? [] as $byIndex) {
    foreach ($byIndex as $proc) {
        proc_close($proc);
    }
}

// A log that is a symlink is never chowned, and nothing starts.
$target = $work . '/target.log';
file_put_contents($target, 'x');
$link = $work . '/link.log';
symlink($target, $link);
$task = new \FOGTest2\Task();
$ret = $task->startTasking(
    ['true'],
    $link,
    0,
    'node',
    'Image:img',
    ['uid' => $uid, 'gid' => $gid, 'name' => 'fakeacct', 'dir' => '/home/fakeacct']
);
$t->check(
    'startTasking: a symlink as the log refuses and starts nothing',
    false === $ret && [] === $task->procRef
);

// Without an account the log is left alone (multicast and other callers).
$task = new \FOGTest2\Task();
$ret = $task->startTasking(['true'], $work . '/other.log');
$t->check(
    'startTasking: with no account it starts as before',
    true === $ret && isset($task->procRef[0])
);
foreach ($task->procRef as $proc) {
    proc_close($proc);
}

// The environment passed to proc_open. With an account the child gets only
// the five clean variables, never the daemon's own; with none it inherits.
putenv('FOG_TEST_SENTINEL=from-the-daemon');
$dump = function ($runAs, $name) use ($work) {
    $out = $work . '/' . $name . '.env';
    $task = new \FOGTest2\Task();
    $task->startTasking(
        ['/bin/sh', '-c', 'env > "$0"', $out],
        $work . '/' . $name . '.log',
        0,
        false,
        false,
        $runAs
    );
    proc_close($task->procRef[0]);
    $env = [];
    foreach ((array)@file($out, FILE_IGNORE_NEW_LINES) as $line) {
        $pos = strpos($line, '=');
        $env[substr($line, 0, $pos)] = substr($line, $pos + 1);
    }
    return $env;
};
$env = $dump(
    ['uid' => $uid, 'gid' => $gid, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'],
    'clean'
);
$t->check(
    'startTasking: with an account the child env is the clean set',
    '/home/fakeacct' === ($env['HOME'] ?? null)
        && 'fakeacct' === ($env['USER'] ?? null)
        && 'fakeacct' === ($env['LOGNAME'] ?? null)
        && '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin' === ($env['PATH'] ?? null)
        && 'C' === ($env['LANG'] ?? null)
);
$t->check(
    'startTasking: with an account the daemon environment does not reach the child',
    !isset($env['FOG_TEST_SENTINEL'])
);
$env = $dump(null, 'inherit');
$t->check(
    'startTasking: with no account the child still inherits the environment',
    'from-the-daemon' === ($env['FOG_TEST_SENTINEL'] ?? null)
);

// A busybox setpriv is skipped (Alpine's /bin/setpriv has no --init-groups).
$fake = $work . '/bin';
mkdir($fake);
file_put_contents($fake . '/busybox', "#!/bin/sh\n");
chmod($fake . '/busybox', 0755);
symlink($fake . '/busybox', $fake . '/setpriv-bb');
file_put_contents($fake . '/setpriv-real', "#!/bin/sh\n");
chmod($fake . '/setpriv-real', 0755);
$t->check(
    'setpriv lookup: a link to busybox is skipped',
    null === \FOGTest2\Task::setprivFor([$fake . '/setpriv-bb'])
);
$t->check(
    'setpriv lookup: the next candidate after a busybox one is used',
    $fake . '/setpriv-real' === \FOGTest2\Task::setprivFor([
        $fake . '/setpriv-bb', $fake . '/missing', $fake . '/setpriv-real'
    ])
);

$t->finish();
