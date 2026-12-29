<?php
/**
 * A real sshd for the tests of the image store IDs (#4177): of the current
 * user, on a free port, with a temporary folder.
 *
 * tests/store-id.test.php and tests/store-user-db.test.php use it. Only the
 * sign-in of FOGSSH is replaced: FOG's key is at a fixed path in /etc/fog, so
 * the test signs in with a key of its own.
 *
 * Load it after FogTestHarness::boot(): the class it extends comes from the
 * autoloader.
 */

use FOG\Net\FOGSSH;

// PHP 7.4 has none, and FOGSSH::__call() uses it: a web request gets it from
// commons/base.inc.php, which the test harness does not load.
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

/**
 * The real client with the test's own key. Each address is the sshd of the
 * test, so the nodes of a test can have different ones.
 */
class StoreIdSsh extends FOGSSH
{
    public static $work = '';
    public static $user = '';
    /** @var callable|null runs once, just before the next file is opened */
    public static $before = null;
    /** @var string[] the address of each sign-in of a session of its own */
    public static $signIns = [];
    /** @var string[] each probe file that was opened (StoreId::sharedWith()) */
    public static $probes = [];
    /** @var callable|null runs once, just before the next probe file is made */
    public static $onProbe = null;
    /** @var string[] the addresses that take no session of its own */
    public static $refuse = [];
    /** @var callable|null runs once, at the next sign-in of a session of its own */
    public static $onSignIn = null;
    /** @var bool a clone is a session of its own, not the shared one */
    private $_isOwn = false;

    public function __clone()
    {
        parent::__clone();
        $this->_isOwn = true;
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        if ($this->_isOwn && in_array($this->address(), self::$refuse, true)) {
            return false;
        }
        return parent::connect('127.0.0.1', $port, $autologin, $connectmethod);
    }
    /** Forgets the sign-ins and the probe files that were counted. */
    public static function forget(): void
    {
        self::$signIns = self::$probes = [];
    }
    /** The address that the caller set. */
    public function address(): string
    {
        return (string)$this->data['host'];
    }
    public function sftpUrl($path)
    {
        if (false !== strpos($path, '/.fogstore-')) {
            self::$probes[] = $path;
            $run = self::$onProbe;
            self::$onProbe = null;
            if ($run) {
                $run();
            }
        }
        $before = self::$before;
        self::$before = null;
        if ($before) {
            $before();
        }
        return parent::sftpUrl($path);
    }
    public function login($username = null, $password = null)
    {
        if (!@$this->auth_pubkey_file(self::$user, self::$work . '/user.pub', self::$work . '/user')) {
            throw new \Exception('The test key was refused');
        }
        if ($this->_isOwn) {
            self::$signIns[] = $this->address();
            $run = self::$onSignIn;
            self::$onSignIn = null;
            if ($run) {
                $run();
            }
        }
        return $this;
    }
}

/**
 * Starts the sshd. A run without sshd or ext-ssh2 prints SKIP and ends, but in
 * CI it fails: a skip would read as a pass there.
 *
 * @param string $what the test, for the SKIP line
 *
 * @return array [string the temporary folder, int the port, string the user]
 */
function storeSshdStart(string $what): array
{
    $sshd = '';
    foreach (['/usr/sbin/sshd', '/usr/bin/sshd'] as $path) {
        if (is_executable($path)) {
            $sshd = $path;
            break;
        }
    }
    if (!extension_loaded('ssh2') || !extension_loaded('posix') || '' === $sshd
        || '' === trim((string)shell_exec('command -v ssh-keygen'))
    ) {
        echo "SKIP $what: it needs the ssh2 and posix extensions of PHP, sshd and ssh-keygen\n";
        FogTestHarness::markVerdict();
        exit(getenv('GITHUB_ACTIONS') ? 1 : 0);
    }
    $fail = static function (string $why): void {
        fwrite(STDERR, "FAIL: $why\n");
        FogTestHarness::markVerdict();
        exit(1);
    };
    $work = (string)tempnam(sys_get_temp_dir(), 'fog-storeid-');
    unlink($work);
    if (!mkdir($work, 0700)) {
        $fail('no temporary folder');
    }
    // The sshd first: it runs in the folder.
    /** @var \ArrayObject<int, resource> $started */
    $started = new \ArrayObject();
    register_shutdown_function(static function () use ($work, $started): void {
        foreach ($started as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        exec('chmod -R u+rwX ' . escapeshellarg($work) . ' && rm -rf ' . escapeshellarg($work));
    });
    foreach (['host', 'user'] as $name) {
        exec('ssh-keygen -q -t ecdsa -b 256 -m PEM -N "" -f ' . escapeshellarg("$work/$name"), $out, $status);
        if (0 !== $status) {
            $fail('ssh-keygen');
        }
    }
    $port = storeSshdFreePort();
    file_put_contents(
        "$work/sshd_config",
        "Port $port\nListenAddress 127.0.0.1\nHostKey $work/host\nAuthorizedKeysFile $work/user.pub\n"
        . "PidFile $work/sshd.pid\nStrictModes no\nUsePAM no\nPasswordAuthentication no\n"
        . "KbdInteractiveAuthentication no\nSubsystem sftp internal-sftp\n"
    );
    $server = proc_open(
        [$sshd, '-D', '-e', '-f', "$work/sshd_config"],
        [['file', '/dev/null', 'r'], ['file', "$work/sshd.log", 'a'], ['file', "$work/sshd.log", 'a']],
        $pipes
    );
    if (false === $server) {
        $fail('sshd did not start');
    }
    $started[] = $server;
    $up = false;
    for ($i = 0; $i < 100 && !$up; $i++) {
        $up = @fsockopen('127.0.0.1', $port);
        if (!$up) {
            usleep(100000);
        }
    }
    // Another process can have the port: then this sshd is gone.
    if (!$up || !proc_get_status($server)['running']) {
        $fail('sshd does not answer: ' . file_get_contents("$work/sshd.log"));
    }
    fclose($up);
    StoreIdSsh::$work = $work;
    StoreIdSsh::$user = posix_getpwuid(posix_geteuid())['name'];
    return [$work, $port, StoreIdSsh::$user];
}

/**
 * A port that nothing listens on.
 *
 * @return int
 */
function storeSshdFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}

/**
 * A port that refuses each connection until the test ends. A socket holds it
 * and does not listen, so no other test can start a server on it.
 *
 * @return int
 */
function storeSshdClosedPort(): int
{
    static $held = [];
    $held[] = $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND);
    return (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
}
