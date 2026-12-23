<?php
/**
 * FOGFTP::exists() finds a file whose name contains a space.
 *
 * exists() split each LIST line on whitespace with no limit and took field
 * 8 as the name. "7450 AIO-WIN11-A10-YHP57.CAB" became "7450", so the file
 * never existed on the storage node. rawsize() then reported 0, and the
 * image replicator deleted and copied the file again on every cycle
 * (forum 18313).
 *
 * This runs exists() from the shipped class against a LIST reply in the
 * shape vsftpd sends, with the FTP call replaced.
 *
 * Usage: php tests/ftp-exists-name-with-spaces.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require dirname(__DIR__) . '/packages/web/src/Net/FOGFTP.php';

// Replaces only the FTP call. exists() is the shipped method.
class FtpListingStub extends \FOG\Net\FOGFTP
{
    public $listing = [];
    public function rawlist($path)
    {
        return $this->listing;
    }
}

$ftp = new FtpListingStub();
$ftp->listing = [
    'drwxrwxrwx    2 fogproject administrator      4096 Nov 10 20:02 .',
    'drwxrwxrwx    3 fogproject administrator      4096 Nov 10 18:31 ..',
    '-rwxrwxrwx    1 fogproject administrator 718000218 Nov 10 20:04 7450 AIO-WIN11-A10-YHP57.CAB',
    '-rwxrwxrwx    1 fogproject administrator 434290695 Nov 30  2022 Video.zip',
    'lrwxrwxrwx    1 fogproject administrator         9 Nov 10 20:04 latest pack -> Video.zip',
];

$dir = '/images/Drivers/OptiPlex7450AIO/win11';
$cases = [
    "$dir/7450 AIO-WIN11-A10-YHP57.CAB" => true,
    "$dir/Video.zip" => true,
    "$dir/7450" => false,
    // A symlink is listed as "name -> target"; only the name exists.
    "$dir/latest pack" => true,
    "$dir/latest pack -> Video.zip" => false,
    "$dir/missing.zip" => false,
];

$fail = false;
foreach ($cases as $path => $want) {
    $got = $ftp->exists($path);
    if ($got !== $want) {
        fwrite(
            STDERR,
            sprintf(
                "FAIL: exists('%s') is %s, expected %s\n",
                $path,
                var_export($got, true),
                var_export($want, true)
            )
        );
        $fail = true;
    }
}

// An owner and a group name can have a space too (#3475).
$ftp->listing = ['-rwxrwxrwx    1 domain admins domain users 434290695 Nov 30  2022 7450 AIO.CAB'];
if (!$ftp->exists("$dir/7450 AIO.CAB") || (float)434290695 !== $ftp->rawsize("$dir/7450 AIO.CAB")) {
    fwrite(STDERR, "FAIL: a group name with a space hides the file or its size\n");
    $fail = true;
}
// The size of one file, by its exact name. vsftpd reads the last part of a
// path as a pattern, so for one name it can list several files, or none.
$sizes = ['a.img' => 1, 'a?.img' => 20, 'ax.img' => 300, 'd[1]+.img' => 4000, '1' => 50000, '01' => 600000, ' lead' => 7];
$ftp->listing = [];
foreach ($sizes as $name => $size) {
    $ftp->listing[] = sprintf('-rw-r--r--    1 0        0        %8d Dec 23 12:34 %s', $size, $name);
}
$ftp->listing[] = 'lrwxrwxrwx    1 0        0               9 Dec 23 12:34 link -> a.img';
eval(
    <<<'PHP'
namespace FOG\Net;
function ftp_rawlist($link, $path) {
    $all = $GLOBALS['ftp']->listing;
    if ($path === $GLOBALS['dir']) { return $all; }
    return array_values(array_filter($all, function ($line) use ($path) {
        return fnmatch(basename($path), explode(' -> ', substr($line, strpos($line, ':34 ') + 4))[0]);
    }));
}
PHP
);
if (!$ftp->exists("$dir/ lead") || $ftp->exists("$dir/lead")) {
    fwrite(STDERR, "FAIL: exists() does not keep the leading space of a name\n");
    $fail = true;
}
foreach ($sizes + ['lead' => 0, 'link' => 9, 'img' => 0] as $name => $want) {
    $got = $ftp->rawsize("$dir/$name");
    if ((float)$want !== (float)$got || false === $got) {
        fwrite(STDERR, sprintf("FAIL: rawsize() of '%s' is %s, expected %s\n", $name, var_export($got, true), $want));
        $fail = true;
    }
}
// A newline in a name makes two lines, and the first can name another file.
$ftp->listing = ['-rw-r--r--    1 0        0               5 Dec 23 12:34 a', '-rw-r--r--    1 0        0               1 Dec 23 12:34 a', 'x'];
if (false !== $ftp->rawsize("$dir/a")) {
    fwrite(STDERR, "FAIL: rawsize() of a name with two lines is a number\n");
    $fail = true;
}
// A listing that failed is not a file of 0 bytes.
$ftp->listing = false;
if (false !== $ftp->rawsize("$dir/Video.zip")) {
    fwrite(STDERR, "FAIL: rawsize() of a listing that failed is a number\n");
    $fail = true;
}

if ($fail) {
    exit(1);
}
echo "PASS: exists() keeps the spaces in a listed file name\n";
