<?php
/**
 * A real sshd for the tests of the image store IDs (#4177): of the current
 * user, on a free port, with a temporary folder.
 *
 * Only the sign-in of FOGSSH is replaced: FOG's key is at a fixed path in
 * /etc/fog, so the test signs in with a key of its own.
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
    /** @var string[] the address of each try to open a session of its own */
    public static $connects = [];
    /** @var string[] the address of each plain connection (greets()) */
    public static $greetings = [];
    /** @var string[] each file that was opened */
    public static $opened = [];
    /** @var string[] each probe file that was opened (StoreId::sharedWith()) */
    public static $probes = [];
    /** @var callable|null runs once, just before the next probe file is made */
    public static $onProbe = null;
    /** @var string[] the addresses that take no session of its own */
    public static $refuse = [];
    /** @var callable|null runs once, at the next sign-in of a session of its own */
    public static $onSignIn = null;
    /** @var callable|null runs with the path, just before each lookup of a file */
    public static $onStat = null;
    /** @var int seconds that a call of a limited session can take. A test with a node that hangs sets fewer */
    public static $limit = 60;
    /** @var bool true for an ext-ssh2 with no ssh2_set_timeout() */
    public static $isOld = false;
    /** @var array<string, int> a port of the sshd for each command that it forces */
    public static $ports = [];
    /** @var int seconds that a TCP connection can take */
    public static $timeout = 30;
    /** @var callable|null runs once, after the handshake of the next session of its own */
    public static $onLogin = null;
    /**
     * @var callable|null gets the address and the path of each call of a session
     *                    of its own, and gives a fault: 'hangs' for a call that
     *                    reached the limit, with no real wait, or 'closed' for a
     *                    session that is gone. Null for none
     */
    public static $onCall = null;
    /** @var bool a clone is a session of its own, not the shared one */
    private $_isOwn = false;
    /** @var bool $onCall closed it */
    private $_isClosed = false;

    public function __clone()
    {
        parent::__clone();
        $this->_isOwn = true;
        $this->_isClosed = false;
    }
    public function within(callable $call, $failed, string $path = '')
    {
        if (null !== self::$onCall && $this->_isOwn && !$this->_isClosed && !$this->isStuck()) {
            $fault = (self::$onCall)($this->address(), $path);
            if ('hangs' === $fault) {
                $stuck = new \ReflectionProperty(FOGSSH::class, '_stuckAt');
                if (PHP_VERSION_ID < 80100) {
                    $stuck->setAccessible(true);
                }
                $stuck->setValue($this, $path);
            }
            $this->_isClosed = 'closed' === $fault;
        }
        return $this->_isClosed ? $failed : parent::within($call, $failed, $path);
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        if ($this->_isOwn) {
            self::$connects[] = $this->address();
        }
        if ($this->_isOwn && in_array($this->address(), self::$refuse, true)) {
            return false;
        }
        if ($this->data['limit'] > 0) {
            $this->data['limit'] = min($this->data['limit'], self::$limit);
        }
        $this->data['timeout'] = self::$timeout;
        return parent::connect('127.0.0.1', $port, $autologin, $connectmethod);
    }
    public function greets(int $port): ?bool
    {
        self::$greetings[] = $this->address();
        $fault = null === self::$onCall ? null : (self::$onCall)($this->address(), '');
        if (null !== $fault) {
            return 'hangs' === $fault ? null : false;
        }
        $this->data['host'] = '127.0.0.1';
        $this->data['limit'] = min($this->data['limit'], self::$limit);
        return parent::greets($port);
    }
    protected function canLimit(): bool
    {
        return !self::$isOld && parent::canLimit();
    }
    public function __call($func, $args)
    {
        // A stuck session asks for nothing.
        if ('sftp_lstat' === $func && null !== self::$onStat && !$this->isStuck()) {
            (self::$onStat)((string)$args[0]);
        }
        return parent::__call($func, $args);
    }
    /** Forgets the sign-ins and the files that were counted. */
    public static function forget(): void
    {
        self::$signIns = self::$connects = self::$greetings = self::$opened = self::$probes = [];
    }
    /** The address that the caller set. */
    public function address(): string
    {
        return (string)$this->data['host'];
    }
    public function sftpUrl($path)
    {
        self::$opened[] = $path;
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
            $before($path);
        }
        return parent::sftpUrl($path);
    }
    public function login($username = null, $password = null)
    {
        $run = $this->_isOwn ? self::$onLogin : null;
        if ($run) {
            self::$onLogin = null;
            $run();
        }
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
 * @param string $home the home folder of the user, below the temporary folder.
 *                     '' for the real one
 *
 * @return array [string the temporary folder, int the port, string the user]
 */
function storeSshdStart(string $what, string $home = ''): array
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
        foreach (storeSshdHung() as $pid) {
            posix_kill($pid, SIGKILL);
        }
        exec('chmod -R u+rwX ' . escapeshellarg($work) . ' && rm -rf ' . escapeshellarg($work));
    });
    // RSA for the user, as the key of FOG: ext-ssh2 1.4.1 and older can crash
    // when it signs in with an ECDSA key.
    foreach (['host' => 'ecdsa -b 256', 'user' => 'rsa -b 2048'] as $name => $type) {
        exec("ssh-keygen -q -t $type -m PEM -N '' -f " . escapeshellarg("$work/$name"), $out, $status);
        if (0 !== $status) {
            $fail('ssh-keygen');
        }
    }
    // The stat of storeSshdDead(), first on the PATH of a command.
    mkdir("$work/bin");
    file_put_contents(
        "$work/bin/stat",
        "#!/bin/sh\nisAsked=\nfor folder; do [ x-f = \"x\$folder\" ] && isAsked=1; done\n[ \"\$isAsked\" ] && while read -r dead; do\n"
        . "case \"\$folder/\" in \"\$dead\"/*) echo \$\$ >>$work/hung; exec sleep 300;; esac\n"
        . "done <$work/dead\nPATH=/usr/bin:/bin exec stat \"\$@\"\n"
    );
    chmod("$work/bin/stat", 0755);
    touch("$work/dead");
    // Three ports that force a command. The external sftp-server reads its input,
    // also when the client asks for another command.
    $forced = ['internal-sftp' => 'internal-sftp', 'reads its input' => 'cat'];
    foreach (['/usr/libexec/openssh', '/usr/lib/openssh', '/usr/lib/ssh', '/usr/libexec'] as $path) {
        if (is_executable("$path/sftp-server")) {
            $forced['sftp-server'] = "$path/sftp-server";
            break;
        }
    }
    $ports = [];
    while (count($ports) <= count($forced)) {
        $free = storeSshdFreePort();
        $ports[$free] = $free;
    }
    $port = array_shift($ports);
    StoreIdSsh::$ports = array_combine(array_keys($forced), $ports);
    $matches = '';
    foreach (StoreIdSsh::$ports as $name => $at) {
        $matches .= "Match LocalPort $at\nForceCommand $forced[$name]\n";
    }
    file_put_contents(
        "$work/sshd_config",
        "Port $port\nPort " . implode("\nPort ", $ports) . "\nListenAddress 127.0.0.1\nHostKey $work/host\nAuthorizedKeysFile $work/user.pub\n"
        . "PidFile $work/sshd.pid\nStrictModes no\nUsePAM no\nPasswordAuthentication no\n"
        . "KbdInteractiveAuthentication no\nSubsystem sftp internal-sftp\nSetEnv PATH=$work/bin:/usr/bin:/bin"
        . ('' === $home ? '' : " HOME=$work/$home") . "\n$matches"
    );
    // A test asks for the greeting more often than a real server does, and sshd
    // blocks an address for that since OpenSSH 9.8. An older one stops at the
    // unknown setting.
    exec("$sshd -t -o PerSourcePenalties=no -f " . escapeshellarg("$work/sshd_config") . ' 2>/dev/null', $out, $status);
    if (0 === $status) {
        file_put_contents("$work/sshd_config", "PerSourcePenalties no\n" . file_get_contents("$work/sshd_config"));
    }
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
 * Makes folders dead, as a network mount whose server is off: sshd works, and a
 * stat -f of the folder, or below it, never ends. A stat with no -f answers, as
 * on a real NFS or SMB mount, whose node has the folder in its cache (#4316).
 * SFTP still reads there, so a test looks at which files it asked for.
 *
 * @param string ...$folders the only dead folders, none for all alive again
 *
 * @return void
 */
function storeSshdDead(string ...$folders): void
{
    file_put_contents(StoreIdSsh::$work . '/dead', implode('', preg_replace('/$/D', "\n", $folders)));
}

/**
 * Puts a timeout command on the PATH that fails, as on a node that has none, or
 * takes it away again.
 *
 * @param bool $isMissing true for a node with no timeout
 *
 * @return void
 */
function storeSshdNoTimeout(bool $isMissing): void
{
    $file = StoreIdSsh::$work . '/bin/timeout';
    if ($isMissing) {
        file_put_contents($file, "#!/bin/sh\nexit 127\n");
        chmod($file, 0755);
        return;
    }
    unlink($file);
}

/**
 * The process ID of each stat that hangs, since the start of the test.
 *
 * @return int[]
 */
function storeSshdHung(): array
{
    return array_map('intval', @file(StoreIdSsh::$work . '/hung') ?: []);
}

/**
 * Stops each session of the sshd that is open now: a node that hangs keeps its
 * connections and sends nothing. They run again by themselves, so a client with
 * no limit does not wait for ever.
 *
 * @param int $seconds how long they are stopped
 * @param int $sshd    the process ID of storeSshdSecond(), 0 for the first sshd
 *
 * @return int[] their process IDs
 */
function storeSshdHang(int $seconds = 40, int $sshd = 0): array
{
    $sshd = $sshd ?: (int)file_get_contents(StoreIdSsh::$work . '/sshd.pid');
    $parents = [];
    foreach (glob('/proc/[0-9]*/stat') as $file) {
        // The name of a program can have a space, so read after its ")".
        $stat = (string)@file_get_contents($file);
        $parents[(int)$stat] = (int)(explode(' ', substr((string)strrchr($stat, ')'), 2))[1] ?? 0);
    }
    $pids = [$sshd];
    for ($i = 0; $i < count($pids); $i++) {
        $pids = array_merge($pids, array_keys($parents, $pids[$i], true));
    }
    $pids = array_slice($pids, 1);
    foreach ($pids as $pid) {
        posix_kill($pid, SIGSTOP);
    }
    exec("(sleep $seconds; kill -CONT " . implode(' ', $pids) . ') >/dev/null 2>&1 &');
    return $pids;
}

/**
 * Starts one more sshd with the same settings, so that a node can have an sshd
 * of its own. It runs until the test ends.
 *
 * @return int[] its port and its process ID
 */
function storeSshdSecond(): array
{
    $work = StoreIdSsh::$work;
    $port = storeSshdFreePort();
    $config = (string)preg_replace(['/^(Port|Match|ForceCommand) .*\n/m', '/^PidFile .*$/m'], ['', 'PidFile none'], (string)file_get_contents("$work/sshd_config"));
    file_put_contents("$work/sshd_config2", "Port $port\n$config");
    $log = ['file', "$work/sshd2.log", 'a'];
    $server = proc_open(
        [is_executable('/usr/sbin/sshd') ? '/usr/sbin/sshd' : '/usr/bin/sshd', '-D', '-e', '-f', "$work/sshd_config2"],
        [['file', '/dev/null', 'r'], $log, $log],
        $pipes
    );
    if (false === $server) {
        throw new \RuntimeException('the second sshd did not start');
    }
    $pid = proc_get_status($server)['pid'];
    register_shutdown_function(static function () use ($server): void {
        // It can be stopped, and then only this signal ends it.
        proc_terminate($server, SIGKILL);
        proc_close($server);
    });
    for ($i = 0; $i < 100; $i++) {
        $up = @fsockopen('127.0.0.1', $port);
        if ($up) {
            fclose($up);
            return [$port, $pid];
        }
        usleep(100000);
    }
    throw new \RuntimeException('the second sshd does not answer');
}

/**
 * Stops an sshd that listens: the kernel still takes a connection, and nothing
 * answers on it. The open sessions work. It runs again by itself, so a client
 * with no limit does not wait for ever.
 *
 * @param int $pid     its process ID, from storeSshdSecond()
 * @param int $seconds how long it is stopped
 *
 * @return void
 */
function storeSshdFreeze(int $pid, int $seconds = 40): void
{
    posix_kill($pid, SIGSTOP);
    exec("(sleep $seconds; kill -CONT $pid) >/dev/null 2>&1 &");
}

/**
 * Lets the processes of storeSshdHang() run again.
 *
 * @param int[] $pids their process IDs
 *
 * @return void
 */
function storeSshdWake(array $pids): void
{
    foreach ($pids as $pid) {
        posix_kill($pid, SIGCONT);
    }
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
