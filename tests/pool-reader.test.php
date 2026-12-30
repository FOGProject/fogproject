<?php
/**
 * PoolReader signs in to a node with the read key only, and turns the answer
 * of bin/fog-pool-read.sh into facts (#3995, ADR 0070).
 *
 * A stub stands in place of ssh (tests/lib/pool-ssh-stub.php). Checks that:
 *  - two folders are one sign-in, with exactly the arguments of the design, and
 *    the host keys of the node are in a file that goes again;
 *  - no key, no host key, or an address that is not an IP starts no ssh;
 *  - each failure gives its reason, no facts and no exception;
 *  - a cut answer, a missing line or a wrong line never gives half a folder;
 *  - more than 32 folders go in groups, and one odd folder stops no other;
 *  - no ssh stays behind, also one that hangs;
 *  - the text of the key is in no log, argument or file of the cache.
 *
 * Usage: php tests/pool-reader.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('pool-reader');
require_once __DIR__ . '/lib/pool-ssh-stub.php';

use FOG\Net\PoolReader;

$t = new FogChecks();
PoolSshStub::install();
$log = PoolSshStub::$dir . '/log';
ini_set('error_log', $log);
$logged = static function () use ($log): string {
    $text = (string)@file_get_contents($log);
    file_put_contents($log, '');
    return $text;
};
$node = PoolSshStub::node();
$isEmpty = static function (array $answer, array $paths): bool {
    return null === $answer['home'] && null === $answer['root'] && $paths === array_keys($answer['facts'])
        && [] === array_filter($answer['facts']);
};

// ---- one sign-in for two folders.
PoolSshStub::$hostKeys = implode("\n", [
    PoolSshStub::hostKey(), '@cert-authority * ' . PoolSshStub::hostKey('ssh-rsa'), PoolSshStub::hostKey('ssh-rsa')
]);
PoolSshStub::says(
    "Welcome!\nend\n1\trealpath\t/wrong\n" . PoolSshStub::whole(
        PoolSshStub::folder(1, '/data/images')
        . PoolSshStub::folder(2, '/my pool', [
            'realpath' => '/else', 'mount' => 'UUID="" TARGET="/a\\x22b\\xc3\\xa9 c" FSTYPE="zfs"',
            'size' => '99999999999999999999 - 5', 'owned' => 'no', 'etab' => 'unreadable',
            'poolexports' => ['/my\\040pool *(ro)', '/my\\040pool/dev *(rw)'], 'showmount' => ''
        ])
        . PoolSshStub::folder(3, '', [
            'mount' => '', 'size' => '', 'owned' => 'no', 'writable' => 'no', 'dev' => 'no', 'marks' => 'no', 'etab' => ''
        ])
    )
);
$before = time();
$got = PoolReader::read($node, ['/data/images/', '/my pool', '/none', '/data/images', '/odd;id', '/a/../b', 'rel', '/', '']);
$t->check('one sign-in for all folders', 1 === PoolSshStub::starts());
$t->check('the folders go in once, with no slash at the end, and no odd one', ['/data/images', '/my pool', '/none'] === PoolSshStub::lines('stdin.1'));
$known = PoolSshStub::lines('known');
$t->check('the exact arguments', [
    '-F', '/dev/null', '-T', '-i', PoolSshStub::$dir . '/key', '-p', '2222', '-l', 'fogproject',
    '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'IdentityAgent=none',
    '-o', 'PreferredAuthentications=publickey', '-o', 'StrictHostKeyChecking=yes', '-o', 'UpdateHostKeys=no',
    '-o', 'UserKnownHostsFile="' . $known[0] . '"', '-o', 'GlobalKnownHostsFile=/dev/null',
    '-o', 'HostKeyAlias=fog-node-5', '-o', 'ClearAllForwardings=yes', '-o', 'ConnectTimeout=5',
    '--', '192.0.2.7', 'pool-facts 1'
] === PoolSshStub::lines('argv'));
$t->check('the host keys are in the cache folder, for this user only', 0 === strpos($known[0], FOG_CACHE_DIR . '/') && '600' === $known[1]);
$t->check('...the keys of this node, and no line with a marker', [
    'fog-node-5 ' . PoolSshStub::hostKey(), 'fog-node-5 ' . PoolSshStub::hostKey('ssh-rsa')
] === array_slice($known, 2));
$t->check('...and the file goes', !file_exists($known[0]) && [] === glob(FOG_CACHE_DIR . '/fog-known-*'));
$t->check('no reason, and the time', null === $got['why'] && $got['at'] >= $before && $got['at'] <= time());
$t->check('the machine', '/home/fogproject' === $got['home']
    && ['uuid' => '9999-0000', 'target' => '/', 'type' => 'xfs'] === $got['root']);
$good = [
    'realpath' => '/data/images', 'uuid' => 'abcd-1234', 'target' => '/data', 'type' => 'ext4',
    'total' => 1000, 'used' => 300, 'free' => 700, 'owned' => true, 'writable' => true, 'dev' => true, 'marks' => true,
    'etab' => ['/data/images *(ro,fsid=2)', '/data/images/dev *(rw,fsid=3)'], 'poolexports' => [], 'showmount' => []
];
$t->check('a good folder', $good === $got['facts']['/data/images']);
$t->check('...also under the path with a slash, as asked', $good === $got['facts']['/data/images/']);
$t->check('a number that is too big is null, and a value with an escape is read', [
    'realpath' => '/else', 'uuid' => '', 'target' => "/a\"b\u{e9} c", 'type' => 'zfs',
    'total' => null, 'used' => null, 'free' => 5, 'owned' => false, 'writable' => true, 'dev' => true, 'marks' => true,
    'etab' => null, 'poolexports' => ['/my\\040pool *(ro)', '/my\\040pool/dev *(rw)'], 'showmount' => []
] === $got['facts']['/my pool']);
$t->check('a folder that is not there', '' === $got['facts']['/none']['realpath'] && null === $got['facts']['/none']['free']
    && [] === $got['facts']['/none']['etab']);
$t->check('an odd folder has no facts', array_key_exists('/odd;id', $got['facts']) && null === $got['facts']['/odd;id']
    && null === $got['facts']['/a/../b'] && null === $got['facts']['rel'] && null === $got['facts']['/'] && null === $got['facts']['']);
$t->check('nothing is logged', '' === $logged());
PoolSshStub::$hostKeys = PoolSshStub::hostKey();

// ---- groups.
$many = [];
for ($i = 1; $i <= 33; ++$i) {
    $many[] = "/p/$i";
}
// Each folder comes back with its own path.
PoolSshStub::answer('printf "fog-pool-read 1\n0\thome\t/h\n0\tmount\t\n"; i=0; while IFS= read -r p; do i=$((i + 1))'
    . '; printf "$i\t%s\n" "realpath	$p" "mount	" "size	" "owned	no" "writable	no" "dev	no" "marks	no" "etab	"'
    . '; done <"stdin.$n"; echo end');
$got = PoolReader::read($node, $many);
$t->check('33 folders are two requests', 2 === PoolSshStub::starts() && 32 === count(PoolSshStub::lines('stdin.1'))
    && ['/p/33'] === PoolSshStub::lines('stdin.2'));
$t->check('...and each has its own facts', $many === array_column($got['facts'], 'realpath') && null === $got['why']);
$t->check('no mount of / is not a failure', ['uuid' => '', 'target' => '', 'type' => ''] === $got['root']);

// ---- addresses and the port.
PoolSshStub::says(PoolSshStub::whole(PoolSshStub::folder(1, '/images')));
foreach (['[2001:db8::7]', '2001:db8::7'] as $ip) {
    PoolReader::read(PoolSshStub::node(5, $ip, 0), ['/images']);
    $argv = PoolSshStub::lines('argv');
    $t->check("$ip goes without brackets", ['--', '2001:db8::7', 'pool-facts 1'] === array_slice($argv, -3));
    $t->check('a node with no port has 22', '22' === $argv[array_search('-p', $argv, true) + 1]);
}
PoolSshStub::answer('exit 0');
foreach (['node2.example', '-oProxyCommand=id', '', '192.0.2.7 -v', 'fog@192.0.2.7'] as $ip) {
    $got = PoolReader::read(PoolSshStub::node(5, $ip), ['/images']);
    $t->check("'$ip' is no address", 'address' === $got['why'] && $isEmpty($got, ['/images']));
}
PoolSshStub::$hostKeys = null;
$t->check('no host key', 'nohostkey' === PoolReader::read($node, ['/images'])['why']);
PoolSshStub::$hostKeys = '* ' . PoolSshStub::hostKey();
$t->check('a host key that is not one', 'nohostkey' === PoolReader::read($node, ['/images'])['why']);
PoolSshStub::$hostKeys = PoolSshStub::hostKey();
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', PoolSshStub::$dir . '/no-key');
$t->check('no key', 'nokey' === PoolReader::read($node, ['/images'])['why']);
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', PoolSshStub::$dir . '/key');
$path = (string)getenv('PATH');
$logged();
putenv('PATH=' . PoolSshStub::$dir . '/none:' . FOG_CACHE_DIR);
$got = PoolReader::read($node, ['/images']);
putenv("PATH=$path");
$text = $logged();
$t->check("no ssh program: $text", 'nokey' === $got['why'] && $isEmpty($got, ['/images']) && false !== strpos($text, 'no ssh program'));
$got = PoolReader::read($node, []);
$t->check('an empty list', null === $got['why'] && [] === $got['facts']);
$got = PoolReader::read($node, ['/odd;id']);
$t->check('a list with odd folders only', null === $got['why'] && ['/odd;id' => null] === $got['facts']);
$t->check('...none of these started ssh', 0 === PoolSshStub::starts());

// ---- ssh fails. The texts are those of OpenSSH.
$logged();
$folder = PoolSshStub::folder(1, '/images');
$fails = [
    ['hostkey', 'echo "@@@ WARNING @@@" >&2; printf "Host key verification failed.\r\n" >&2; exit 255'],
    ['refused', 'printf "fogproject@192.0.2.7: Permission denied (publickey,password).\r\n" >&2; exit 255'],
    ['unreachable', 'echo "ssh: connect to host 192.0.2.7 port 2222: Connection refused" >&2; exit 255'],
    // SELinux refuses the port.
    ['unreachable', 'echo "ssh: connect to host 192.0.2.7 port 2222: Permission denied" >&2; exit 255'],
    ['unreachable', 'echo "Connection closed by 192.0.2.7 port 2222" >&2; exit 255'],
    // A ForceCommand, or no script.
    ['badanswer', 'exit 0'],
    ['badanswer', 'echo "This account is currently not available."; exit 1'],
    ['badanswer', 'echo "sh: Permission denied (x). Host key verification failed." >&2; exit 126'],
    // The answer is cut, or is of another version.
    ['badanswer', 'printf "fog-pool-read 1\n0\thome\t/h\n"; exit 255'],
    ['badanswer', 'head -c -4 text; exit 0'],
    ['badanswer', 'sed s/read.1/read\ 2/ text'],
    ['badanswer', 'sed s/^1.size/size/ text'],
    ['badanswer', 'yes | head -c 200000; cat text'],
];
file_put_contents(PoolSshStub::$dir . '/text', PoolSshStub::whole($folder));
foreach ($fails as list($why, $shell)) {
    PoolSshStub::answer($shell);
    $got = PoolReader::read($node, ['/images']);
    $t->check("$why (got {$got['why']}): $shell", $why === $got['why'] && $isEmpty($got, ['/images']));
    $t->check('...one start, no second way in', 1 === PoolSshStub::starts());
    $text = $logged();
    $t->check("...one line in the log: $text", 1 === substr_count($text, "\n") && false !== strpos($text, "FOG pool read: node 5: $why"));
}
PoolSshStub::answer('printf "a\nb\033[31mc" >&2; exit 255');
PoolReader::read($node, ['/images']);
$t->check('no control character in the log', 1 === preg_match('/a b \[31mc$/m', $logged()));

PoolSshStub::answer('printf "%02000d" 0 >&2; echo " Connection reset" >&2; exit 255');
PoolReader::read($node, ['/images']);
$text = $logged();
$t->check('a long banner does not hide the end of the text', strlen($text) < 700 && false !== strpos($text, 'Connection reset'));

// The second group fails: the first one keeps its facts.
PoolSshStub::answer('[[ $n -eq 1 ]] || exit 255; printf "fog-pool-read 1\n"; for i in {1..32}; do printf "$i\thung\tyes\n"; done; echo end');
$got = PoolReader::read($node, $many);
$t->check('a group that fails', null !== $got['facts']['/p/32'] && null === $got['facts']['/p/33'] && null !== $got['why']);

// ---- one folder.
foreach ([
    'a missing line' => ['size' => null],
    'no exports line' => ['etab' => null],
    'two lines' => ['owned' => ['yes', 'yes']],
    'no yes and no no' => ['marks' => 'maybe'],
    'a size that is no number' => ['size' => '1 2 x'],
    'a size with two numbers' => ['size' => '1 2'],
    'a mount that is no line of findmnt' => ['mount' => 'UUID="a"'],
    'text that is not UTF-8' => ['realpath' => "/\xff"],
    'an export that is not UTF-8' => ['etab' => ['/images *(ro)', "/images/dev\xff *(rw)"]],
    'an unreadable etab with no showmount' => ['etab' => 'unreadable', 'poolexports' => ''],
] as $label => $change) {
    PoolSshStub::says(PoolSshStub::whole(PoolSshStub::folder(1, '/bad', $change) . PoolSshStub::folder(2, '/images')));
    $got = PoolReader::read($node, ['/bad', '/images']);
    $t->check("$label: no facts, and the other folder has its own", null === $got['why'] && null === $got['facts']['/bad']
        && '/images' === $got['facts']['/images']['realpath']);
    $t->check("$label: the real path is there when it is one good line", ['/bad' => isset($change['realpath']) ? null : '/bad', '/images' => '/images'] === $got['real']);
}
PoolSshStub::says(PoolSshStub::whole("2\thung\tyes\n" . PoolSshStub::folder(3, '/images')));
$got = PoolReader::read($node, ['/first', '/again', '/images']);
$t->check('a folder that hangs, at the first and at a later request', ['hung' => true] === $got['facts']['/first']
    && ['hung' => true] === $got['facts']['/again'] && 700 === $got['facts']['/images']['free']);

// ---- a folder with mounts on top of each other: the answer of the real script,
// with a findmnt that gives one line for each mount.
$bin = PoolSshStub::$dir . '/bin';
@mkdir($bin);
$script = (string)file_get_contents(dirname(__DIR__) . '/bin/fog-pool-read.sh');
file_put_contents($bin . '/fog-pool-read', preg_replace('/^PATH=.*$/m', "PATH=$bin:/usr/sbin:/usr/bin:/sbin:/bin", $script, 1, $changed));
file_put_contents($bin . '/findmnt', "#!/bin/bash\ncat '$bin/mounts'\n");
chmod($bin . '/fog-pool-read', 0755);
chmod($bin . '/findmnt', 0755);
$disk = 'UUID="abcd-1234" TARGET="/data" FSTYPE="ext4"' . "\n";
foreach ([
    'one mount' => [$disk, 'abcd-1234'], 'the same disk twice' => [$disk . $disk, 'abcd-1234'], 'the same disk three times' => [$disk . $disk . $disk, 'abcd-1234'],
    'another disk on top' => [$disk . str_replace('abcd', 'ffff', $disk), null], 'no UUID on top' => [$disk . str_replace('abcd-1234', '', $disk), null],
    'no UUID, twice' => [str_repeat(str_replace('abcd-1234', '', $disk), 2), null],
    'an automount and its disk' => [str_replace(['abcd-1234', 'ext4'], ['', 'autofs'], $disk) . $disk, null]
] as $what => [$mounts, $uuid]) {
    file_put_contents($bin . '/mounts', $mounts);
    $said = (string)shell_exec("printf '/usr\\n' | SSH_ORIGINAL_COMMAND='pool-facts 1' " . escapeshellarg($bin . '/fog-pool-read'));
    PoolSshStub::says($said);
    $answer = PoolReader::read($node, ['/usr']);
    $got = $answer['facts']['/usr']['uuid'] ?? null;
    $t->check("$what: " . json_encode($got), 1 === $changed && false !== strpos($said, "\nend") && $uuid === $got);
    $t->check("$what: the real path is there", ['/usr' => '/usr'] === $answer['real']);
}

// ---- a child that stays.
file_put_contents(PoolSshStub::$dir . '/text', PoolSshStub::whole($folder));
$logged();
// A read that waits for more than the line end lets the stub reach its touch.
PoolSshStub::answer('cat text; sleep 8; touch stayed; exec sleep 300');
$got = PoolReader::read($node, ['/images']);
$t->check('the read ends at the line end', 700 === $got['facts']['/images']['free'] && !file_exists(PoolSshStub::$dir . '/stayed'));
$t->check('...in time', '' === $logged());
$t->check('...and ssh is ended', PoolSshStub::isGone());
$t->check('the limit is 15 seconds', 15 === FogTestHarness::getStatic('FOG\\Net\\PoolReader', '_seconds'));
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_seconds', 3);
PoolSshStub::answer('trap "" TERM; exec sleep 300');
$got = PoolReader::read($node, ['/images']);
$t->check('an ssh that hangs', 'unreachable' === $got['why'] && $isEmpty($got, ['/images']));
$t->check('...is in the log', false !== strpos($logged(), 'out of time'));
$t->check('...and is ended', PoolSshStub::isGone());
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_seconds', 15);
PoolSshStub::answer('exec sleep 300 >/dev/null 2>&1');
$got = PoolReader::read($node, ['/images']);
$t->check('an ssh that closes its output and stays is ended', 'badanswer' === $got['why'] && PoolSshStub::isGone());
$logged();

// ---- the cache folder cannot be written.
if (0 !== posix_geteuid()) {
    chmod(FOG_CACHE_DIR, 0500);
    PoolSshStub::answer('cat text');
    $got = PoolReader::read($node, ['/images']);
    chmod(FOG_CACHE_DIR, 0700);
    $known = PoolSshStub::lines('known');
    $t->check('a cache folder that cannot be written: it still reads', 700 === $got['facts']['/images']['free']);
    $t->check('...with a file of this user only, which goes too', '600' === $known[1] && !file_exists($known[0]));
}

// ---- the real client: a closed port.
$ssh = trim((string)shell_exec('PATH=/usr/bin:/bin command -v ssh'));
if ('' !== $ssh) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    PoolSshStub::answer('exec ' . $ssh . ' "$@"');
    $got = PoolReader::read(PoolSshStub::node(5, '127.0.0.1', $port), ['/images']);
    $text = $logged();
    $t->check("OpenSSH and a closed port: $text", 'unreachable' === $got['why'] && false !== strpos($text, 'refused'));
}

$given = implode("\n", array_merge(PoolSshStub::lines('argv'), PoolSshStub::lines('known'), PoolSshStub::lines('stdin.1')));
$t->check('no key text and no password in what ssh was given', false !== strpos($given, 'pool-facts 1')
    && false === strpos($given, 'CANARY'));
$t->finish();
