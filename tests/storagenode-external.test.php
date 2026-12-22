<?php
/**
 * An external storage node (a NAS with no FOG software) is listed over SFTP
 * and has no disk-usage figure.
 *
 * It has no /fog/status/getfiles.php or freespace.php. StorageNode lists its
 * image and snapin directories over SFTP, in the shape getfiles.php answers,
 * and the dashboard says free space is not available. This pins the pure
 * pieces: the SFTP listing and the disk-usage payload.
 *
 * Usage: php tests/storagenode-external.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storagenode-external');

$t = new FogChecks();

/**
 * A fake SFTP connection. Return type matches FOGSSH::listDir()
 * (string[]|null). Records every directory asked about.
 */
class FakeListingFs
{
    /** @var string[]|null what listDir() answers */
    public $names = null;
    /** @var string[] every directory listDir() saw */
    public $asked = [];

    public function listDir($dir)
    {
        $this->asked[] = $dir;
        return $this->names;
    }
}

/*
 * 1. An unreadable directory is an empty list.
 */
$fs = new FakeListingFs();
$t->check(
    'a directory that cannot be read answers []',
    [] === \FOG\Items\StorageNode::sftpFileList($fs, '/mnt/nas/images')
);

/*
 * 2. Names become full paths; a trailing slash on the directory is dropped.
 */
$fs = new FakeListingFs();
$fs->names = ['win11', 'ubuntu'];
$t->check(
    'names become full paths',
    ['/mnt/nas/images/win11', '/mnt/nas/images/ubuntu']
        === \FOG\Items\StorageNode::sftpFileList($fs, '/mnt/nas/images')
);
$t->check(
    'the directory asked is the one given',
    ['/mnt/nas/images'] === $fs->asked
);
$t->check(
    'a trailing slash on the directory is handled',
    ['/mnt/nas/images/win11', '/mnt/nas/images/ubuntu']
        === \FOG\Items\StorageNode::sftpFileList($fs, '/mnt/nas/images/')
);

/*
 * 3. dev, postdownloadscripts and ssl entries are dropped, and the result
 *    is a list (no gaps), so json_encode renders an array.
 */
$fs = new FakeListingFs();
$fs->names = ['win11', 'dev', 'postdownloadscripts', 'ssl', 'ubuntu'];
$out = \FOG\Items\StorageNode::sftpFileList($fs, '/mnt/nas/images');
$t->check(
    'filtered entries are dropped',
    ['/mnt/nas/images/win11', '/mnt/nas/images/ubuntu'] === $out
);
$t->check(
    'the result is a list',
    array_keys($out) === range(0, count($out) - 1)
    && '["\/mnt\/nas\/images\/win11","\/mnt\/nas\/images\/ubuntu"]'
        === json_encode($out)
);

/*
 * 3b. SSH connects but the SFTP subsystem refuses: FOGSSH::sftp() throws.
 *     The node counts as unreachable and the session is closed.
 */
class FakeSftpRefusedSsh
{
    public $username;
    public $password;
    public $host;
    /** @var int */
    public $disconnects = 0;

    public function connect($host, $port)
    {
        return true;
    }

    public function sftp()
    {
        throw new \Exception('SFTP subsystem refused');
    }

    public function disconnect()
    {
        ++$this->disconnects;
        return true;
    }
}
$ssh = new FakeSftpRefusedSsh();
$t->check(
    'connect ok but sftp() throws: openSftp answers false',
    false === \FOG\Items\StorageNode::openSftp($ssh, 'u', 'p', '10.0.0.5', 22)
);
$t->check(
    'the failed open disconnected, and the credentials were set',
    1 === $ssh->disconnects
    && 'u' === $ssh->username
    && 'p' === $ssh->password
    && '10.0.0.5' === $ssh->host
);

/*
 * 4. The external disk usage payload.
 */
$du = \FOG\Pages\DashboardPage::externalDiskUsage();
$t->check(
    'external disk usage: free and used are 0',
    0 === $du['free'] && 0 === $du['used']
);
$t->check(
    'external disk usage: title and error text',
    'External storage' === $du['title']
    && 'Free space is not available for external storage' === $du['error']
);
$t->check(
    'external disk usage: labels',
    ['Free', 'Used'] === $du['_labels']
);

$t->finish();
