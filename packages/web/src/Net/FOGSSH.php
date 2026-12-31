<?php
/**
 * Handles SSH connections and operations for FOG
 *
 * PHP version 7.4+
 *
 * @category FOGSSH
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Audit\Audit;
use FOG\Base\FOGCore;
use FOG\Util\SyncPathRules;

/**
 * Handles FTP connections and operations for FOG
 *
 * @category FOGSSH
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 *
 * @method resource|false exec(string $command) ssh2_exec(), via __call
 * @method array|false sftp_stat(string $path) ssh2_sftp_stat(), via __call
 * @method array|false sftp_lstat(string $path) ssh2_sftp_lstat(), via __call
 * @method string|false sftp_realpath(string $path) ssh2_sftp_realpath(), via __call
 * @method bool sftp_mkdir(string $dirname, int $mode = 0777, bool $recursive = false) ssh2_sftp_mkdir(), via __call
 * @method bool sftp_rmdir(string $dirname) ssh2_sftp_rmdir(), via __call
 * @method bool sftp_rename(string $from, string $to) ssh2_sftp_rename(), via __call
 * @method bool auth_pubkey_file(string $username, string $pubkeyfile, string $privkeyfile) ssh2_auth_pubkey_file(), via __call
 */
class FOGSSH
{
    /**
     * How much of a file put() holds in memory at once.
     *
     * 256KB is a compromise, not a magic number: the ssh2 layer wraps each
     * write in its own packet, so a tiny chunk turns a large upload into a very
     * large number of round trips, while a huge one gives back the memory
     * ceiling this exists to stay under. Whatever is chosen here, the memory
     * cost of an upload stops depending on the size of the file.
     *
     * @var int
     */
    const CHUNK_SIZE = 262144;
    /**
     * The most of /proc/self/mountinfo that _readMountTable() reads.
     * A real table is a few KB. A larger one is treated as unreadable so a
     * hostile or broken node cannot make the capture read without bound.
     *
     * @var int
     */
    const MOUNTINFO_MAX_BYTES = 1048576;
    /**
     * The default data layout
     *
     * @var array
     */
    protected $data = [
        'host' => '',
        'username' => '',
        'password' => '',
        'port' => 22,
        // Seconds ssh2_connect() waits for the TCP connection; the port
        // test uses the same 30.
        'timeout' => 30,
        // Seconds the login and each later call may wait for an answer, 0 for
        // no limit. ssh2_connect() itself takes none for its key exchange. The
        // session stays in use after a late answer, unlike with 'limit'.
        'calltimeout' => 0,
        'usekey' => true,
        // Seconds that one call can wait for the server, 0 for no end. Only
        // for a session that reads small files (StoreNodes): the unlink of a
        // large image or a command with no output can take long. See within().
        'limit' => 0,
    ];
    /**
     * The link to the ssh server
     *
     * @var resource|false|null
     */
    private $_link;
    /**
     * The link to the sftp instance
     *
     * @var resource|false|null
     */
    private $_sftp;
    /**
     * Which stage of connect() failed, if one did.
     *
     * Either 'connect' (the handshake never completed), 'hostkey' (FOG did not
     * accept the server, so it sent no credentials) or 'login' (the server
     * answered and refused the credentials). connect() returns a bare false
     * for all, so without this the caller cannot tell a transport problem
     * from a wrong password. FOGFTP already carries the first and the last for
     * the same reason; this mirrors it.
     *
     * @var string
     */
    private $_lastFailure = '';
    /**
     * Why connect() did not accept the host key, as a text for the user.
     *
     * @var string
     */
    private $_hostKeyRefusal = '';
    /**
     * The saved host keys for the server of this session (SshKnownKeys::at()),
     * null when no storage node has its address.
     *
     * @var array|null
     */
    private $_savedKeys;
    /**
     * Which credential the last successful login() used.
     *
     * 'key' when FOG's own SSH key was accepted, 'password' when the node
     * only took the password, '' before any login has succeeded. Callers use
     * it to tell an admin that a node still depends on password logins.
     *
     * @var string
     */
    private $_authMethod = '';
    /**
     * As stuckAt().
     *
     * @var string|null
     */
    private $_stuckAt = null;
    /**
     * Copy connection settings without sharing the original client's session.
     *
     * @return void
     */
    public function __clone()
    {
        $this->_link = null;
        $this->_sftp = null;
        $this->_lastFailure = '';
        $this->_hostKeyRefusal = '';
        $this->_savedKeys = null;
        $this->_authMethod = '';
        $this->_stuckAt = null;
    }
    /**
     * Runs a call to the server under the 'limit' of this session.
     *
     * libssh2 gives a plain failure for a call that reached the limit: a list
     * of names just ends early, and the next call can get the late answer of
     * this one. So the time tells, and after it the session is never used
     * again: each later call gets $failed at once.
     *
     * @param callable $call   the call
     * @param mixed    $failed the answer for a call that reached the limit. It
     *                         must not say that a file is gone
     * @param string   $path   the path that the call asks for, for stuckAt()
     *
     * @return mixed the answer of $call, or $failed
     */
    public function within(callable $call, $failed, string $path = '')
    {
        if (null !== $this->_stuckAt) {
            return $failed;
        }
        $limit = (int)$this->data['limit'];
        $since = hrtime(true);
        try {
            $answer = $call();
        } finally {
            // libssh2 counts in whole seconds, so it can end one too early.
            if ($limit > 0 && hrtime(true) - $since >= ($limit - 1) * 1e9) {
                $this->_stuckAt = $path;
                $this->_setLimit(0, 1000);
            }
        }
        return $this->isStuck() ? $failed : $answer;
    }
    /**
     * Whether a call reached the 'limit', so the server possibly hangs.
     *
     * @return bool
     */
    public function isStuck(): bool
    {
        return null !== $this->_stuckAt;
    }
    /**
     * The path that the call that reached the 'limit' asked for.
     *
     * @return string|null '' for a call with no path, null when none did
     */
    public function stuckAt(): ?string
    {
        return $this->_stuckAt;
    }
    /**
     * Quotes a text for the shell of the node.
     *
     * Not escapeshellarg(): it drops each byte that the locale does not know,
     * such as an umlaut in the C locale, and then names another folder.
     *
     * @param string $text the text
     *
     * @return string
     */
    private static function _quote(string $text): string
    {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }
    /**
     * Asks for a folder in a way that can end, when ext-ssh2 cannot limit a
     * call. On a mount that is dead, sshd still answers, and an SFTP call waits
     * for ever. When this one waits too, isStuck() is true.
     *
     * Only the end counts, not the answer: an account with no shell, or with
     * SFTP only, gives an error at once.
     *
     * @param string $folder the folder
     *
     * @return void
     */
    public function checkAnswers(string $folder): void
    {
        if ($this->isStuck() || $this->data['limit'] < 1 || $this->canLimit() || !is_resource($this->_link)) {
            return;
        }
        // timeout kills the stat on the node, so that a dead mount does not
        // collect processes. It is tried first: a node can have none, or an old
        // BusyBox with other options. -f asks the server of an NFS or SMB mount.
        // Without it, the node answers from its cache for up to a minute after
        // the server is gone (#4316). It follows a link to the mount.
        $script = sprintf('t="timeout -s KILL %d"; $t true 2>/dev/null || t=; exec $t stat -f -- "$1"', (int)$this->data['limit'] + 5);
        $stream = @ssh2_exec($this->_link, sprintf('sh -c %s sh %s', self::_quote($script), self::_quote($folder)));
        if (!is_resource($stream)) {
            return;
        }
        // sshd can force another command for the account, such as sftp-server,
        // and that one ends at the end of its input. ext-ssh2 has this function
        // since 1.3. Before that, such an account looks like a folder that
        // hangs, and FOG keeps the files.
        if (function_exists('ssh2_send_eof')) {
            @ssh2_send_eof($stream);
        }
        // The stream has no end while there is an error text to read.
        $both = [$stream, ssh2_fetch_stream($stream, SSH2_STREAM_STDERR)];
        foreach ($both as $one) {
            stream_set_blocking($one, false);
        }
        $end = hrtime(true) + (int)$this->data['limit'] * 1e9;
        do {
            $text = @fread($both[0], 8192) . @fread($both[1], 8192);
            $isDone = feof($both[0]) && feof($both[1]);
            if (!$isDone && '' === $text) {
                usleep(5000);
            }
        } while (!$isDone && hrtime(true) < $end);
        if ($isDone) {
            // A read sets the mode of the whole session, and an SFTP call
            // fails at once when the session does not wait. At the end of the
            // stream this read returns at once.
            stream_set_blocking($stream, true);
            @fread($stream, 1);
        } else {
            // The session does not wait now, so no close waits for the command.
            $this->_stuckAt = $folder;
        }
        array_map('fclose', $both);
    }
    /**
     * Whether an SSH server says its first line at the host of this session. It
     * waits for greetingLimit() at most.
     *
     * ssh2_connect() has no limit: when a node hangs as a whole, its kernel
     * still takes the connection, and no line comes. Ask only for a node that
     * hung before, or once in a request when a person waits for the answer.
     * fail2ban and PerSourcePenalties of sshd can read a connection with no
     * sign-in as a scan, and block the FOG server.
     *
     * @param int $port the port
     *
     * @return bool|null null for a server that takes the connection and says
     *                   nothing in time: it hangs. False for one that takes no
     *                   connection, or closes it, as in a restart. A machine
     *                   that is off can give no answer at all, so that is false
     *                   too
     */
    public function greets(int $port): ?bool
    {
        $seconds = $this->greetingLimit();
        $end = hrtime(true) + $seconds * 1e9;
        $host = FOGCore::urlHost(trim((string)$this->data['host'], '[]'));
        $stream = @stream_socket_client("tcp://$host:$port", $code, $error, $seconds);
        if (false === $stream) {
            return false;
        }
        stream_set_blocking($stream, false);
        $text = '';
        $isSsh = null;
        // A server can send other lines first.
        while (null === $isSsh && hrtime(true) < $end) {
            $more = (string)@fread($stream, 8192);
            $text .= $more;
            if (1 === preg_match('/^SSH-/m', $text)) {
                $isSsh = true;
            } elseif (feof($stream) || strlen($text) > 65536) {
                $isSsh = false;
            } elseif ('' === $more) {
                usleep(5000);
            }
        }
        fclose($stream);
        return $isSsh;
    }
    /**
     * Seconds that greets() waits: the 'limit' of the session, 10 at most. A
     * test overrides it.
     *
     * @return int
     */
    protected function greetingLimit(): int
    {
        return min(10, (int)$this->data['limit']);
    }
    /**
     * Whether ext-ssh2 can limit a call: since 1.5.0. A test overrides it.
     *
     * @return bool
     */
    protected function canLimit(): bool
    {
        return function_exists('ssh2_set_timeout');
    }
    /** Limits each call of this session, when ext-ssh2 can. */
    private function _setLimit(int $seconds, int $microseconds = 0): void
    {
        // Asked here too: PHPStan knows no ssh2 function that is not loaded.
        if ($this->canLimit() && function_exists('ssh2_set_timeout') && is_resource($this->_link)) {
            ssh2_set_timeout($this->_link, $seconds, $microseconds);
        }
    }
    /**
     * Which credential the last successful login() used.
     *
     * @return string 'key', 'password', or '' before a login.
     */
    public function authMethod()
    {
        return $this->_authMethod;
    }
    /**
     * The private half of FOG's SSH key pair; the public half is this path
     * plus '.pub'.
     *
     * Under /etc/fog, not the FOG program directory: ADR 0037 puts keys in
     * /etc because they are configuration that a backup policy captures, and
     * losing this key locks FOG out of every node that trusts it. /etc/fog is
     * a fixed, real directory on every install (GH-850), so the path does not
     * depend on where FOG itself was installed.
     *
     * @return string
     */
    public static function keyPath()
    {
        return '/etc/fog/ssh/fog_ssh_key';
    }
    /**
     * Where FOG's SSH key pair lives, when both halves are usable.
     *
     * The pair is created by the installer on the main server, in the same
     * place the node-side installer fetches the public half from (see
     * service/nodesshkey.php). A half that exists but cannot be read by the
     * web user counts as absent, so a permissions slip falls back to the
     * password instead of failing the login.
     *
     * @return array|null [public key path, private key path], or null.
     */
    private static function _keyFiles()
    {
        $base = self::keyPath();
        $pub = $base . '.pub';
        if (!is_readable($base) || !is_readable($pub)) {
            return null;
        }
        return [$pub, $base];
    }
    /**
     * Whether this server has an SSH key to offer a node.
     *
     * @return bool
     */
    public static function hasKey()
    {
        return self::_keyFiles() !== null;
    }
    /**
     * Which stage of the last connect() failed.
     *
     * @return string 'connect', 'hostkey', 'login', or '' when it succeeded.
     */
    public function lastFailure()
    {
        return $this->_lastFailure;
    }
    /**
     * Why the last connect() did not accept the host key of the server.
     *
     * @return string The translated text, '' when lastFailure() is not hostkey.
     */
    public function hostKeyRefusal()
    {
        return $this->_hostKeyRefusal;
    }
    /**
     * What to show or to log when connect() returned false.
     *
     * Not for a computer that images: the text has the address of the node.
     *
     * @param string $text The text of the caller.
     *
     * @return string The host key refusal when there is one, else $text
     */
    public function failureText(string $text): string
    {
        return '' === $this->_hostKeyRefusal ? $text : $this->_hostKeyRefusal;
    }
    /**
     * Sets the variable for us to use later.
     *
     * @param string $key   The key to set.
     * @param mixed  $value The value to set to.
     *
     * @return self
     */
    public function __set($key, $value)
    {
        return $this->data[$key] = $value;
    }
    /**
     * Gets the variable for us to use later.
     *
     * @param string $key The key to get.
     *
     * @return self
     */
    public function __get($key)
    {
        return $this->data[$key];
    }
    /**
     * Refuses a call when no session is open. PHP 8 answers such a call with a
     * TypeError, which @ does not suppress and the callers do not catch.
     *
     * @throws \Exception
     *
     * @return void
     */
    private function _needsSession(): void
    {
        if (!is_resource($this->_link)) {
            throw new \Exception(sprintf(_('No SSH session is open to %s'), $this->data['host']));
        }
    }
    /**
     * Open the sftp connection automatedly.
     *
     * @return void
     */
    public function sftp()
    {
        $this->_needsSession();
        if (!isset($this->_sftp) && !($this->_sftp = @ssh2_sftp($this->_link))) {
            // A failed open must not stay cached as false: isset(false) is
            // true, so the next call would skip the open and use a dead handle.
            $this->_sftp = null;
            $this->ssherror($this->data);
        }
    }
    /**
     * We have to sever all open connections.
     *
     * This will perform that task in a semi-automated fashion.
     *
     * @return bool (From the main connection only)
     */
    public function disconnect()
    {
        // Null, never unset(). An unset declared property routes the next
        // read of it to __get(), which looks it up in $data and warns
        // 'Undefined array key "_link"' on every reuse of this shared
        // instance -- the next connect() or disconnect() reads both.
        if ($this->_sftp) {
            @ssh2_disconnect($this->_sftp);
            $this->_sftp = null;
        }
        // No session to close after a failed connect (false) or an earlier
        // disconnect (null). ssh2_disconnect() takes only a resource, and on
        // PHP 8 anything else is a TypeError that @ does not suppress.
        $test = is_resource($this->_link)
            ? @ssh2_disconnect($this->_link)
            : false;
        $this->_link = null;
        return $test;
    }
    /**
     * Magic class to do ssh2 functions.
     *
     * @param string $func The ssh2_function name to be called.
     * @param array  $args The arguments to pass in.
     *
     * @return mixed
     */
    public function __call($func, $args)
    {
        return $this->within(function () use ($func, $args) {
            if (false !== strpos($func, 'scp')) {
                $linker = $this->_link;
            } elseif (false !== strpos($func, 'sftp_')) {
                if (!$this->_sftp) {
                    $this->sftp();
                }
                $linker = $this->_sftp;
            } else {
                $linker = $this->_link;
            }
            if ($func != 'fetch_stream') {
                $this->_needsSession();
                array_unshift(
                    $args,
                    $linker
                );
            }
            $func = 'ssh2_' . $func;
            return $func(...$args);
        }, false, 0 === strpos($func, 'sftp_') ? (string)($args[0] ?? '') : '');
    }
    /**
     * The key type that the server of this session showed.
     *
     * @return string
     */
    private function _hostKeyType(): string
    {
        $methods = @ssh2_methods_negotiated($this->_link);
        $type = (string)($methods['hostkey'] ?? '');
        // Three signatures of one RSA key.
        return in_array($type, SshKnownKeys::RSA_METHODS, true) ? 'ssh-rsa' : $type;
    }
    /**
     * The fingerprint of the host key of this session.
     *
     * @param string $hash sha256 or sha1
     *
     * @return string Lowercase hex, '' when ssh2 cannot make it
     */
    private function _fingerprint(string $hash): string
    {
        // An older ext-ssh2 has no SHA-256.
        $name = 'SSH2_FINGERPRINT_' . strtoupper($hash);
        if (!defined($name)) {
            return '';
        }
        $hex = @ssh2_fingerprint($this->_link, constant($name) | SSH2_FINGERPRINT_HEX);
        return is_string($hex) ? strtolower($hex) : '';
    }
    /**
     * Connect to the ssh server
     *
     * The host key of a storage node is checked before the sign-in, so another
     * server at its address gets no password and no key signature (ADR 0070).
     *
     * @param string $host          the host to connect to
     * @param int    $port          the port to use
     * @param bool   $autologin     should we auto login
     * @param string $connectmethod how to connect to the ftp server
     *
     * @return self|false
     */
    public function connect(
        $host = '',
        $port = 0,
        $autologin = true,
        $connectmethod = 'ssh2_connect'
    ) {
        $this->_lastFailure = '';
        $this->_hostKeyRefusal = '';
        $this->_savedKeys = null;
        try {
            if (!$host) {
                $host = $this->host;
            }
            list($portOverride) = FOGCore::getSetting(['FOG_SSH_PORT']);
            if (!$port) {
                if ($portOverride) {
                    $port = $portOverride;
                } else {
                    $port = $this->port;
                }
            }
            $this->_lastFailure = 'connect';
            // Without the extension the call below is a fatal error, not a
            // false return, and the caller's own "connection failed" message
            // never runs. Forum 18289: a snapin upload became a bare 500.
            if (!function_exists('ssh2_connect')) {
                throw new \Exception(
                    _('The PHP ssh2 extension is not loaded')
                );
            }
            $this->_lastFailure = 'hostkey';
            $this->_savedKeys = SshKnownKeys::at((string)$host, (int)$port);
            $this->_lastFailure = 'connect';
            // A client that is used again must not keep the SFTP handle of the
            // server before: file calls would go to that server.
            $this->disconnect();
            $this->_stuckAt = null;
            $methods = null === $this->_savedKeys ? '' : SshKnownKeys::methods($this->_savedKeys);
            // ssh2_connect() takes no limit of its own: it uses
            // default_socket_timeout for the TCP connection. Set it for this
            // call only, so other streams in the request keep their value.
            $oldTimeout = ini_set(
                'default_socket_timeout',
                (string)$this->data['timeout']
            );
            $since = hrtime(true);
            try {
                // ext-ssh2 takes an IPv6 address without brackets only.
                $this->_link = ssh2_connect(
                    trim((string)$host, '[]'),
                    $port,
                    '' === $methods ? [] : ['hostkey' => $methods]
                );
            } finally {
                if ($oldTimeout !== false) {
                    ini_set('default_socket_timeout', $oldTimeout);
                }
            }
            if ($this->_link === false) {
                // The TCP connection alone ends after 'timeout', which is less
                // than 'limit'. So this server took it, and then it hung.
                if ($this->data['limit'] > 0 && hrtime(true) - $since >= (int)$this->data['limit'] * 1e9) {
                    $this->_stuckAt = '';
                }
                trigger_error(_('SSH Connection Failed'), E_USER_NOTICE);
                $this->ssherror($this->data);
            }
            if ($this->data['calltimeout'] > 0 && function_exists('ssh2_set_timeout')) {
                // An old version of the extension does not have it.
                ssh2_set_timeout($this->_link, (int)$this->data['calltimeout']);
            }
            // Known limit: nothing ends ssh2_connect() above when the server
            // sends nothing, nor the sign-in when ext-ssh2 cannot limit a call.
            // For a node that hung before, StoreNodes asks greets() first.
            if ($this->data['limit'] > 0) {
                $this->_setLimit((int)$this->data['limit']);
            }
            // Also without $autologin: the caller signs in on this link.
            if (null !== $this->_savedKeys) {
                $this->_lastFailure = 'hostkey';
                $refusal = SshKnownKeys::check($this->_savedKeys, $this->_hostKeyType(), function (string $hash): string {
                    return $this->_fingerprint($hash);
                });
                if ('' !== $refusal) {
                    throw new \Exception($refusal);
                }
            }
            if ($autologin) {
                $this->_lastFailure = 'login';
                $this->login();
            }
            $this->_lastFailure = '';
        } catch (\Exception $e) {
            if ('hostkey' === $this->_lastFailure) {
                // No later call may use this link, or one from before.
                $this->disconnect();
                $this->_hostKeyRefusal = $e->getMessage();
            }
            FOGCore::error($e->getMessage());
            return false;
        }
        return $this;
    }
    /**
     * Connects to the TFTP host as the storage account.
     *
     * The Kernel Update path and the WinPE media upload write boot files
     * through it: FOG_TFTP_FTP_USERNAME and FOG_TFTP_FTP_PASSWORD, to
     * FOG_TFTP_HOST. The TFTP host is not a storage node: it has no
     * per-node port, so this stays on the global FOG_SSH_PORT.
     *
     * @throws \Exception when the session cannot open
     *
     * @return self the connected session
     */
    public function connectTftp()
    {
        list(
            $tftpPass,
            $tftpUser,
            $tftpHost
        ) = FOGCore::getSetting(
            [
                'FOG_TFTP_FTP_PASSWORD',
                'FOG_TFTP_FTP_USERNAME',
                'FOG_TFTP_HOST'
            ]
        );
        $this->data['username'] = $tftpUser;
        $this->data['password'] = $tftpPass;
        $this->data['host'] = $tftpHost;
        if (!$this->connect()) {
            throw new \Exception($this->failureText(_('Unable to connect to ssh')));
        }
        return $this;
    }
    /**
     * Returns the ssh error
     *
     * @param mixed $data the data info
     *
     * @throws Exception
     * @return void
     */
    public function ssherror($data)
    {
        $error = error_get_last();
        throw new \Exception(
            sprintf(
                '%s: %s, %s: %s, %s: %s, %s: %s, %s: %s, %s: %s',
                _('Type'),
                $error['type'],
                _('File'),
                $error['file'],
                _('Line'),
                $error['line'],
                _('Message'),
                $error['message'],
                _('Host'),
                $data['host'],
                _('Username'),
                $data['username']
            )
        );
    }
    /**
     * Perform the login
     *
     * @param string $username the username to login with
     * @param string $password the password to login with
     *
     * @throws Exception
     * @return object
     */
    public function login(
        $username = null,
        $password = null
    ) {
        try {
            // Every login attempt starts with no recorded method, so a
            // failed attempt does not report how an earlier one logged in.
            $this->_authMethod = '';
            if (!$username) {
                $username = $this->username;
            }
            if (!$password) {
                $password = $this->password;
            }
            // Key first, password second. Forum 18303 / GH-2058: an sshd set
            // to key-only logins needed a password exception for the service
            // account just so FOG could reach the node. Offering FOG's key
            // first removes that exception, and the password fallback keeps
            // a node that does not have the key yet working as before.
            // A refused key returns false -- it does not throw -- so a
            // failure here falls straight through to the password attempt.
            // usekey is off only for the save-time password check in
            // StorageNodeManagement, which must prove the password itself.
            $keys = $this->data['usekey'] ? self::_keyFiles() : null;
            // Silenced: a node without the key would otherwise log one
            // E_WARNING per password login. authMethod() and the save-time
            // warning are where that state is reported.
            if ($keys !== null
                && @$this->auth_pubkey_file($username, $keys[0], $keys[1]) !== false
            ) {
                $this->_authMethod = 'key';
            } else {
                if ($this->auth_password($username, $password) === false) {
                    $this->ssherror($this->data);
                }
                $this->_authMethod = 'password';
            }
            $this->_rememberHostKey();
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
        return $this;
    }
    /**
     * Saves the host key of a storage node after its first sign-in. Another
     * request can have saved the key of another server since the check: then
     * this session ends.
     *
     * @throws \Exception
     *
     * @return void
     */
    private function _rememberHostKey(): void
    {
        if (null === $this->_savedKeys) {
            return;
        }
        $stage = $this->_lastFailure;
        $this->_lastFailure = 'hostkey';
        try {
            $refusal = SshKnownKeys::remember($this->_savedKeys, $this->_hostKeyType(), function (string $hash): string {
                return $this->_fingerprint($hash);
            });
        } catch (\Exception $e) {
            $refusal = $e->getMessage();
        }
        if ('' !== $refusal) {
            $this->_authMethod = '';
            $this->disconnect();
            throw new \Exception($refusal);
        }
        $this->_lastFailure = $stage;
    }
    /**
     * Checks if a file exists
     *
     * @params string $path The path/file to check if it exists
     *
     * @return bool
     */
    public function exists($path)
    {
        $this->sftp();
        $sftp_wrap = "ssh2.sftp://{$this->_sftp}{$path}";
        // PHP keeps the last good stat, and a rename or an unlink on the node
        // does not clear it, so a file that moved would still be there.
        clearstatcache();
        return @is_dir($sftp_wrap) || @file_exists($sftp_wrap);
    }
    /**
     * Removes a file that FOG made on a node, and says why when it stays.
     *
     * It never throws, so the caller keeps its own answer.
     *
     * @param object $ssh  the open session
     * @param string $path the absolute path on the node
     *
     * @return string|null null when the file is removed or gone, else the cause
     */
    public static function whyStillThere(object $ssh, string $path): ?string
    {
        $why = 'the removal answered false';
        try {
            if ($ssh->unlinkFile($path)) {
                return null;
            }
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        return self::knownGone($ssh, $path) ? null : $why;
    }
    /**
     * Whether a file is known to be gone. A failed lookup means not known.
     *
     * @param object $ssh  the open session
     * @param string $path the absolute path on the node
     *
     * @return bool
     */
    public static function knownGone(object $ssh, string $path): bool
    {
        try {
            return $ssh->isGone($path);
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * The words of a log line about a file that stays on a node. It "remains"
     * only when the node shows it, else it "can remain".
     *
     * @param object $ssh  the open session
     * @param string $path the absolute path on the node
     *
     * @return string the words with the path
     */
    public static function remainsText(object $ssh, string $path): string
    {
        try {
            if ($ssh->exists($path)) {
                return 'it remains at ' . $path;
            }
        } catch (\Throwable $e) {
            // Not confirmed.
        }
        return 'it can remain at ' . $path;
    }
    /**
     * Moves a file aside. When the node reports a failure but the file can be
     * at $aside, $undo gets the cause, so the caller can put the file back.
     *
     * @param object   $ssh   the open session
     * @param string   $dest  the name the file has
     * @param string   $aside the name to move it to
     * @param callable $undo  takes the cause
     *
     * @throws \Throwable what the rename throws, after $undo
     *
     * @return bool whether the node said that the file moved
     */
    public static function moveAside(object $ssh, string $dest, string $aside, callable $undo): bool
    {
        $thrown = null;
        try {
            if ($ssh->sftp_rename($dest, $aside)) {
                return true;
            }
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        if (!self::knownGone($ssh, $aside)) {
            $undo(null === $thrown ? 'the move aside answered false' : $thrown->getMessage());
        }
        if (null !== $thrown) {
            throw $thrown;
        }
        return false;
    }
    /**
     * Whether a file that was moved aside can go back to its name: only when
     * nothing is there. It never throws.
     *
     * @param object $ssh  the open session
     * @param string $dest the name the file had
     *
     * @return string|null null when it can go back, else the reason it stays
     */
    public static function whyNotBack(object $ssh, string $dest): ?string
    {
        if (self::knownGone($ssh, $dest)) {
            return null;
        }
        try {
            if ($ssh->exists($dest)) {
                return 'a file is there';
            }
        } catch (\Throwable $e) {
            // Not known, so the file stays where it is.
        }
        return 'FOG cannot tell whether a file is there';
    }
    /**
     * Whether a path is a folder. exists() is true for a file too.
     *
     * @param string $path The absolute path on the node.
     *
     * @return bool
     */
    public function isFolder(string $path): bool
    {
        $this->sftp();
        return @is_dir("ssh2.sftp://{$this->_sftp}{$path}");
    }
    /**
     * Whether a path is really not there (#3494).
     *
     * lstat answers false for a missing name and for a failed lookup, such
     * as a dropped session. So the parent must also be listed without the
     * name, and be searchable. A parent that cannot be listed counts when it
     * is itself really gone, unless it is directly in "/". Any doubt answers
     * false.
     *
     * @param string $path The absolute path on the node.
     *
     * @return bool
     */
    public function isGone(string $path): bool
    {
        $path = rtrim(preg_replace('~/+~', '/', $path), '/');
        $slash = strrpos($path, '/');
        if (false === $slash || false !== @$this->sftp_lstat($path)) {
            return false;
        }
        $parent = substr($path, 0, $slash);
        $names = $this->listDir($parent);
        if (null === $names) {
            // A missing folder directly in "/" proves nothing: the path can be
            // wrong for an SFTP user that is locked into one folder (#3682).
            return 0 !== strrpos($parent, '/') && $this->isGone($parent);
        }
        return !in_array(substr($path, $slash + 1), $names, true)
            && false !== @$this->sftp_lstat($parent . '/.');
    }
    /**
     * Verify the capture destination on the node before a move or cleanup.
     *
     * @param string $root      Configured storage root on this node.
     * @param string $imagePath Image path below the root.
     *
     * @throws \Exception If the destination cannot be safely used.
     * @return bool Whether a verified destination directory exists.
     */
    public function captureDestinationExists(string $root, string $imagePath): bool
    {
        $relative = trim($imagePath, '/');
        $display = rtrim($root, '/') . '/' . $relative;
        $unverified = sprintf(_('Unable to verify the capture destination: %s'), $display);
        if ('' === $relative || 0 !== strpos($root, '/')
            || SyncPathRules::hasDotFolder($relative)
            || SyncPathRules::hasControlChar($relative)
        ) {
            throw new \Exception($unverified);
        }

        $resolvedRoot = @$this->sftp_realpath($root);
        if (false === $resolvedRoot || 0 !== strpos($resolvedRoot, '/')) {
            throw new \Exception($unverified);
        }
        $base = rtrim($resolvedRoot, '/');
        $dest = $base . '/' . preg_replace('~/+~', '/', $relative);
        $parent = dirname($dest);
        if (@$this->sftp_realpath($parent) !== $parent) {
            throw new \Exception($unverified);
        }

        $stat = @$this->sftp_lstat($dest);
        if (false === $stat) {
            // Only a name that is really absent is a new image.
            if (!$this->isGone($dest)) {
                throw new \Exception($unverified);
            }
        } else {
            $type = ($stat['mode'] ?? 0) & 0170000;
            if (0120000 === $type) {
                throw new \Exception(sprintf(_('The capture destination is a symbolic link: %s'), $display));
            }
            if (0040000 !== $type) {
                throw new \Exception($unverified);
            }
        }
        $this->_checkCaptureMounts($base, $dest);
        return false !== $stat;
    }

    /**
     * Refuse mounts below the storage root that overlap the destination.
     * The proc file is opened by the same SFTP process that renames the image.
     *
     * The check is best effort. A node whose SFTP cannot read a Linux mount
     * table (a FreeBSD NAS, or a chrooted SFTP user) skips it with a log
     * line and a PARTIAL side audit row, and the
     * capture goes on as it did before the check existed: a
     * rename of a mount point then fails, and the checkout restores the old
     * image. Refusing there would stop every capture to such a node.
     *
     * @param string $base Canonical storage root with its trailing slash removed.
     * @param string $dest Canonical destination.
     *
     * @throws \Exception If the path overlaps a mount.
     * @return void
     */
    private function _checkCaptureMounts(string $base, string $dest): void
    {
        $mounts = $this->_readMountTable();
        if (null === $mounts) {
            error_log(sprintf(
                'FOG capture: mount table unavailable on the storage node, mount check skipped for %s',
                $dest
            ));
            // The log line is not seen by the admin. Record the skipped
            // check as its own audit row. A side row, not markOutcome() on
            // the checkout's row: that row keeps its own outcome and its
            // own text if the move fails after this point.
            Audit::recordAside(
                [
                    'type' => 'capture.mountcheck',
                    'subjectType' => 'storagenode',
                    'subjectLabel' => $base,
                    'outcome' => Audit::PARTIAL,
                    'renderable' => 1,
                    // Untranslated, like every other alText.
                    'text' => sprintf(
                        'The storage node mount table could not be read,'
                        . ' so mount points under %s were not checked.',
                        $base
                    )
                ]
            );
            return;
        }
        $mount = self::_overlappingMount($mounts, $base, $dest);
        if (null !== $mount) {
            throw new \Exception(sprintf(_('The capture destination overlaps a mount point: %s'), $mount));
        }
    }

    /**
     * The first mount point below a storage root that is a folder, in it or
     * above it.
     *
     * @param string[] $mounts From _readMountTable().
     * @param string   $base   The storage root without a slash at its end.
     * @param string   $folder The folder below it.
     *
     * @return string|null
     */
    private static function _overlappingMount(array $mounts, string $base, string $folder): ?string
    {
        foreach ($mounts as $mount) {
            if (0 === strpos($mount, $base . '/')
                && ($mount === $folder || 0 === strpos($folder, $mount . '/')
                    || 0 === strpos($mount, $folder . '/'))
            ) {
                return $mount;
            }
        }
        return null;
    }

    /**
     * Read the mount points from /proc/self/mountinfo over this SFTP session.
     *
     * @return string[]|null The mount points, or null when the table cannot
     *                       be read or parsed in full.
     */
    private function _readMountTable(): ?array
    {
        $stream = @fopen($this->sftpUrl('/proc/self/mountinfo'), 'rb');
        if (false === $stream) {
            return null;
        }
        try {
            $table = '';
            do {
                $offset = strlen($table);
                // Procfs can return a short read at a record boundary. Seek
                // to the bytes actually received so SFTP read-ahead cannot
                // skip the next records and report an apparently clean EOF.
                if ($offset >= self::MOUNTINFO_MAX_BYTES || 0 !== @fseek($stream, $offset)) {
                    return null;
                }
                $chunk = @fread($stream, 8192);
                if (false === $chunk || ('' === $chunk && !feof($stream))) {
                    return null;
                }
                $table .= $chunk;
            } while ('' !== $chunk);
            if ("\n" !== substr($table, -1)) {
                return null;
            }
        } finally {
            fclose($stream);
        }
        $hasRoot = false;
        $mounts = [];
        foreach (explode("\n", rtrim($table, "\n")) as $record) {
            // The fifth field is the mount point. Decode the kernel's escapes
            // without treating the filesystem device number as a mount ID.
            $fields = explode(' ', $record);
            if (count($fields) < 10 || !ctype_digit($fields[0])
                || 0 !== strpos($fields[4], '/') || !in_array('-', $fields, true)
            ) {
                return null;
            }
            $mount = strtr($fields[4], ['\040' => ' ', '\011' => "\t", '\012' => "\n", '\134' => '\\']);
            $hasRoot = $hasRoot || '/' === $mount;
            $mounts[] = $mount;
        }
        return $hasRoot ? $mounts : null;
    }
    /** Check the pool mount and that its SFTP alias names the same directory. */
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        $path = self::_quote($root);
        $ftpPath = self::_quote($alias);
        $command = "test \"$(realpath -- $path)\" = $path && "
            . "test \"$(stat -Lc '%d:%i' -- $path)\" = \"$(stat -Lc '%d:%i' -- $ftpPath)\" && "
            . "printf '\\nfog-pool ' && findmnt -rn -o UUID --target $path && echo fog-end";
        // Mounts on top of each other give one line each, the hidden one first,
        // and an empty one for a mount with no UUID. Each line must be the asked
        // disk: one disk can be there twice (mount --bind), another one cannot.
        return 1 === preg_match('/^fog-pool ?((?:\S*\n)+)fog-end\z/m', $this->_captureProbe($command), $match)
            && [strtolower($uuid)] === array_unique(explode("\n", strtolower(substr($match[1], 0, -1))));
    }

    /**
     * Whether two folders of the node are on one filesystem, so that a rename
     * can go from one to the other. SFTP does not give the device number.
     */
    public function currentMoveFilesystem(string $one, string $other): bool
    {
        return $this->_hasSameFacts('%d', $one, $other);
    }

    /**
     * Whether two folders of the node are one and the same: a bind mount shows
     * a folder at a second path, and SFTP does not give the inode.
     */
    public function isSameFolder(string $one, string $other): bool
    {
        return $this->_hasSameFacts('%d:%i', $one, $other);
    }

    /**
     * Compares what stat says about two folders.
     *
     * @throws \RuntimeException when the node does not answer about both
     */
    private function _hasSameFacts(string $format, string $one, string $other): bool
    {
        $answer = $this->_moveAnswer("printf '\\n' && stat -L -c 'fog-move $format' -- " . self::_quote($one) . ' ' . self::_quote($other));
        if (2 !== preg_match_all('/^fog-move ([0-9:]+)$/m', $answer, $match)) {
            throw new \RuntimeException(_('The filesystem of a storage folder could not be read on the storage node.'));
        }
        return $match[1][0] === $match[1][1];
    }

    /** A move must be able to exclude mounts within the image tree. */
    public function assertCurrentMoveMounts(string $root, string $folder): void
    {
        $mounts = $this->_readMountTable();
        if ($mounts === null) {
            throw new \RuntimeException(_('The storage node mount table could not be read for the move.'));
        }
        $mount = self::_overlappingMount($mounts, rtrim($root, '/'), $folder);
        if (null !== $mount) {
            throw new \RuntimeException(sprintf(_('The mount point %1$s is at the folder %2$s, in it or above it. FOG does not move an image there.'), $mount, $folder));
        }
    }

    /**
     * Makes a folder, writes that to the disk, and removes it. A disk that is
     * dead can still answer a read from memory, but not this.
     *
     * @param string $folder A folder of its own for this. It can be there from
     *                       a try that was cut off.
     *
     * @throws \RuntimeException when the node does not say that it is written
     */
    public function assertCurrentMoveWrites(string $folder): void
    {
        $folder = self::_quote($folder);
        // timeout kills the sync on the node, so that a dead disk does not
        // collect processes.
        $answer = $this->_moveAnswer(sprintf(
            "mkdir -p -- %1\$s && timeout -s KILL %2\$d sync -- %1\$s && rmdir -- %1\$s && printf '\\nfog-move written\\n'",
            $folder,
            (int)$this->data['limit'] ?: 10
        ));
        if (1 !== preg_match('/^fog-move written$/m', $answer)) {
            throw new \RuntimeException(_('The storage node could not write to the disk of the new storage pool, or it gave no answer.'));
        }
    }

    /**
     * Writes the names in some folders to the disk of the node. Not sync -f: on
     * a busy disk that one can need more time than a command here gets.
     *
     * @throws \RuntimeException when the node does not say that it is done
     */
    public function syncCurrentMove(string ...$folders): void
    {
        $answer = $this->_moveAnswer('sync -- ' . implode(' ', array_map([self::class, '_quote'], $folders)) . " && printf '\\nfog-move synced\\n'");
        if (1 !== preg_match('/^fog-move synced$/m', $answer)) {
            throw new \RuntimeException(_('The storage node did not say that the folders are written to its disk.'));
        }
    }

    /**
     * Renames a folder within one pool. It never replaces something at the
     * target.
     *
     * @throws \RuntimeException when nobody can tell whether it was renamed
     *
     * @return bool false when the node refused it and the folder is still there
     */
    public function publishCurrentMove(string $from, string $to): bool
    {
        if (!$this->isGone($to)) {
            throw new \RuntimeException(sprintf(_('Something is at %s, or the storage node does not answer.'), $to));
        }
        @$this->sftp_rename($from, $to);
        if ($this->isGone($from)) {
            return true;
        }
        if (false !== @$this->sftp_lstat($from)) {
            return false;
        }
        throw new \RuntimeException(_('The storage node did not say whether the folder has its new name.'));
    }

    /** Whether the installed node can copy an image into another pool (ADR 0072). */
    public function hasMoveProgram(): bool
    {
        return 1 === preg_match('/^fog-image-move 1$/m', $this->_moveAnswer($this->_moveCommand('version')));
    }

    /**
     * Starts the copy of a job. It goes on when this session ends. A second
     * start does nothing while a copy runs.
     *
     * @param string $token 32 hex characters: the only text of FOG in a command
     */
    public function startMove(string $token): void
    {
        $command = $this->_moveCommand('run', $token);
        if ('' !== $command) {
            $this->_moveAnswer("setsid $command </dev/null >/dev/null 2>&1 &");
        }
    }

    /** What the copy of a job does: running, stopped or none. Null for no answer. */
    public function moveStatus(string $token): ?string
    {
        $answer = $this->_moveAnswer($this->_moveCommand('status', $token));
        return 1 === preg_match('/^fog-image-move 1 (running|stopped|none)$/m', $answer, $match) ? $match[1] : null;
    }

    /** Asks the copy of a job to stop and to remove what it wrote. */
    public function stopMove(string $token): void
    {
        $this->_moveAnswer($this->_moveCommand('stop', $token));
    }

    /**
     * A small file of the node, or null when it is not there, cannot be read or
     * is larger.
     *
     * Not readFile(): that one gives '' for a file it cannot read, cuts a large
     * one, and has no time limit. Not readRange(): the caller must know the
     * length first.
     */
    public function readSmallFile(string $path, int $maxBytes): ?string
    {
        $text = $this->within(function () use ($path, $maxBytes) {
            $stream = @fopen($this->sftpUrl($path), 'rb');
            if (!is_resource($stream)) {
                return null;
            }
            $text = @stream_get_contents($stream, $maxBytes + 1);
            fclose($stream);
            return $text;
        }, null, $path);
        return is_string($text) && strlen($text) <= $maxBytes ? $text : null;
    }

    /**
     * A command of fog-image-move, or '' when the node does not say where it is.
     * The installer writes the folder of FOG to /etc/fog/fog.conf there.
     */
    private function _moveCommand(string $verb, string $token = ''): string
    {
        $conf = (string)$this->readSmallFile('/etc/fog/fog.conf', 8192);
        // A ' in the path is '\'' there (writeBasePathConf()).
        if (1 !== preg_match("~^fogprogramdir='(/(?:[^'\n]|'\\\\'')*)'\s*$~m", $conf, $match)
            || ('' !== $token && 1 !== preg_match('/\A[0-9a-f]{32}\z/', $token))
        ) {
            return '';
        }
        $folder = rtrim(str_replace("'\\''", "'", $match[1]), '/');
        return rtrim(self::_quote($folder . '/bin/fog-image-move') . ' ' . $verb . ' ' . $token);
    }

    /** _captureProbe() under the time limit of the session. '' for no command. */
    private function _moveAnswer(string $command): string
    {
        return '' === $command ? '' : (string)$this->within(function () use ($command) {
            return $this->_captureProbe($command);
        }, '');
    }

    /** Whether the installed node can take a capture into a storage pool. */
    public function supportsPinnedCapture(string $webroot): bool
    {
        return $this->_sendsHeader($webroot, 'X-FOG-Capture-Pool: 1');
    }

    /** Whether the installed node stores and sweeps older generations in a storage pool (#4000). */
    public function supportsPoolArchive(string $webroot): bool
    {
        return $this->_sendsHeader($webroot, 'X-FOG-Archive-Pool: 1');
    }

    /** Read the installed node's live capability over the existing SSH session. */
    private function _sendsHeader(string $webroot, string $header): bool
    {
        foreach (['http', 'https'] as $scheme) {
            $url = self::_quote(ContentToken::serviceUrl($scheme, '127.0.0.1', $webroot, 'service/content.php'));
            // TLS is inside this authenticated connection, to loopback only.
            // Do not follow redirects into another web site.
            $headers = $this->_captureProbe(
                "printf '\\n'; curl -ksS --noproxy '*' --max-time 4 -o /dev/null -D - $url"
                . " | tr -d '\\r' | grep -ix " . self::_quote($header)
            );
            if (1 === preg_match('/^' . preg_quote($header, '/') . '$/mi', $headers)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What a command prints. The .bashrc of the account can print a text first
     * (#4392), so a caller looks for a line of its own.
     */
    private function _captureProbe(string $command): string
    {
        $stream = @$this->exec($command);
        if (!is_resource($stream)) {
            return '';
        }
        try {
            stream_set_blocking($stream, true);
            stream_set_timeout($stream, 10);
            return trim((string)stream_get_contents($stream, 65536));
        } finally {
            fclose($stream);
        }
    }

    /**
     * The stream URL of a remote path over the open sftp session, the same
     * ssh2.sftp:// form exists() and put() use. A caller that streams a
     * download straight into a remote file (BootFileMirror, #2914) opens it.
     *
     * @params string $path The remote path
     *
     * @return string
     */
    public function sftpUrl($path)
    {
        $this->sftp();
        return "ssh2.sftp://{$this->_sftp}{$path}";
    }
    /**
     * Sets the chmod permissions of the file
     *
     * @params string $path The path/file to set mode
     * @params int    $mode The mode to set
     *
     * @return bool
     */
    public function sftp_chmod($path, $mode)
    {
        return $this->within(function () use ($path, $mode) {
            return @ssh2_sftp_chmod($this->_sftp, $path, intval($mode));
        }, false, (string)$path);
    }
    /**
     * Puts the files from one place to another remotely/Uploads the file
     *
     * Copied in fixed-size chunks rather than read whole. This used to be a
     * file_get_contents() of the local file followed by one fwrite(), which
     * charges the entire file to PHP's memory_limit -- so uploading a snapin
     * larger than that limit was a fatal error rather than a slow upload, and
     * the only thing the admin saw was "Allowed memory size of 268435456 bytes
     * exhausted (tried to allocate 623026208 bytes)" in the web server log. The
     * file size that breaks it is whatever memory_limit happens to be, which is
     * why this reads as a distro-specific fault and is not one.
     *
     * The loop is written out rather than handed to stream_copy_to_stream()
     * because a write to an ssh2.sftp:// stream is not guaranteed to consume
     * everything offered: a short write has to be resumed at the right offset,
     * and a silently truncated upload is worse than a failed one -- the snapin
     * would be stored with the hash and size of the file that was MEANT to
     * arrive, so the client would fetch it, fail its checksum, and never say
     * why.
     *
     * @param string $localfile  The local file to put on the remote
     * @param string $remotefile The place/name the file is being placed.
     *
     * @throws Exception
     * @return void
     */
    public function put($localfile, $remotefile)
    {
        $sftp = $this->_sftp;
        $in = @fopen($localfile, 'rb');
        if (!$in) {
            throw new \Exception(_("Could not open local file"). ": $localfile");
        }
        $stream = @fopen("ssh2.sftp://$sftp$remotefile", 'w');
        if (!$stream) {
            @fclose($in);
            throw new \Exception(_("Could not open file"). ": $remotefile");
        }
        try {
            while (!feof($in)) {
                $chunk = @fread($in, self::CHUNK_SIZE);
                if (false === $chunk) {
                    throw new \Exception(
                        _("Could not read local file"). ": $localfile"
                    );
                }
                // A zero-length read at a point feof() has not yet flagged is
                // the end of the file for every stream this is used with; only
                // treat it as one when feof() agrees, so a genuine read error
                // reported as '' cannot masquerade as a complete upload.
                if ('' === $chunk) {
                    if (feof($in)) {
                        break;
                    }
                    throw new \Exception(
                        _("Could not read local file"). ": $localfile"
                    );
                }
                for ($sent = 0, $len = strlen($chunk); $sent < $len;) {
                    $wrote = @fwrite($stream, substr($chunk, $sent));
                    if (false === $wrote || $wrote === 0) {
                        throw new \Exception(
                            _("Could not send data from file"). ": $localfile"
                        );
                    }
                    $sent += $wrote;
                }
            }
        } finally {
            @fclose($in);
            @fclose($stream);
        }
    }
    /**
     * Scan all files as it's likely a directory.
     *
     * @param string $remote_file The path to look up.
     *
     * @return array
     */
    /**
     * Reads a small remote file over the open sftp session.
     *
     * Same ssh2.sftp:// stream wrapper scanFilesystem() below uses. Bounded on
     * purpose: every caller so far wants a metadata sidecar of a few hundred
     * bytes, and an unbounded read here would happily pull a 40GB image into
     * memory if a path were ever wrong.
     *
     * Returns '' for absent or unreadable rather than false, so callers can
     * treat "not there" and "could not read it" the same way -- which is what
     * they want, because both mean "we do not know".
     *
     * @param string $remote_file the path on the node
     * @param int    $maxBytes    hard cap on what is read
     *
     * @return string
     */
    public function readFile($remote_file, $maxBytes = 65536)
    {
        if (!$this->exists($remote_file)) {
            return '';
        }
        if (!$this->_sftp) {
            $this->sftp();
        }
        $sftp = $this->_sftp;
        $data = @file_get_contents(
            "ssh2.sftp://$sftp$remote_file",
            false,
            null,
            0,
            $maxBytes
        );

        return false === $data ? '' : (string)$data;
    }
    /**
     * Reads one range of a remote file over the open sftp session (#3574).
     *
     * Not readFile(): that reads from the start, and gives '' for a file it
     * cannot read. A caller that parses the bytes must know the difference.
     *
     * @param string $path   the path on the node
     * @param int    $offset the first byte
     * @param int    $length the number of bytes
     *
     * @throws \RuntimeException when the open, the seek or the read fails, or
     *                           the file ends first
     *
     * @return string exactly $length bytes
     */
    public function readRange(string $path, int $offset, int $length): string
    {
        $stream = $this->within(function () use ($path) {
            return @fopen($this->sftpUrl($path), 'rb');
        }, false, $path);
        if (false === $stream) {
            throw new \RuntimeException(sprintf('%s cannot be opened', $path));
        }
        try {
            $data = '';
            while (strlen($data) < $length) {
                // A short read is normal. Seek to the bytes received, as
                // _readMountTable() does, so read-ahead skips nothing.
                $at = $offset + strlen($data);
                $chunk = $this->within(static function () use ($stream, $at, $length, $data) {
                    return 0 === @fseek($stream, $at)
                        ? @fread($stream, min(self::CHUNK_SIZE, $length - strlen($data)))
                        : false;
                }, false, $path);
                if (false === $chunk || '' === $chunk) {
                    throw new \RuntimeException(sprintf('%s cannot be read at byte %d', $path, $at));
                }
                $data .= $chunk;
            }
        } finally {
            fclose($stream);
        }
        return $data;
    }
    /**
     * The names directly in one remote directory, no recursion.
     *
     * scanFilesystem() walks the whole tree, but it lists a symlink or a FIFO
     * as a file with no way to tell. The script import (FosScriptImport) needs
     * one level at a time and an lstat() of each entry (sftp_lstat), so it can
     * refuse a link.
     *
     * @param string $remote_dir the directory on the node; an empty path is
     *                           "/", the parent of what is directly in it
     *
     * @return string[]|null the names without . and .., null when the
     *                       directory cannot be read, or has a name twice
     */
    public function listDir($remote_dir)
    {
        // The ssh2 wrapper cannot open "/" or an empty path, only "/." (#3682).
        $dir = '' === rtrim($remote_dir, '/') ? '/.' : $remote_dir;
        $names = $this->within(function () use ($dir) {
            $this->sftp();
            return @scandir("ssh2.sftp://{$this->_sftp}{$dir}");
        }, false, $dir);
        // On PHP 7.4 ext-ssh2 drops the first bytes of a name that are not
        // UTF-8. The same name twice shows it: one of the two is not seen.
        if (false === $names || count($names) !== count(array_unique($names))) {
            return null;
        }
        return array_values(array_diff($names, ['.', '..']));
    }
    /**
     * Whether a remote path names or resolves into the reserved alias space.
     *
     * @param string $path Remote file or directory.
     * @return bool
     */
    public function isPoolAliasPath(string $path): bool
    {
        return SyncPathRules::isPoolAliasPath($path)
            || SyncPathRules::isPoolAliasPath((string)@$this->sftp_realpath($path));
    }

    public function scanFilesystem($remote_file)
    {
        if ($this->isPoolAliasPath($remote_file) || !$this->exists($remote_file)) {
            return [];
        }
        $sftp = $this->_sftp;
        $dir = "ssh2.sftp://$sftp$remote_file";
        $tempArray = [];

        if (is_dir($dir)) {
            if ($dh = opendir($dir)) {
                while (($file = readdir($dh)) !== false) {
                    if ($file === '.' || $file === '..' || SyncPathRules::isPoolAliasPath($file)) {
                        continue;
                    }
                    // filetype() does not follow a symlink: a link reads as
                    // 'link', so it is listed as an entry and never walked.
                    $filetype = filetype($dir . DS . $file);
                    if ($filetype == 'dir') {
                        // The recursion returns full paths already, so merge
                        // them as they are. Prefixing them again doubled the
                        // path of every file below the first level.
                        $tempArray = array_merge(
                            $tempArray,
                            $this->scanFilesystem($remote_file.DS.$file)
                        );
                    } else {
                        $tempArray[] = $remote_file.DS.$file;
                    }
                }
                closedir($dh);
            }
        }

        return $tempArray;
    }
    /**
     * Total bytes of a remote file, or of the files under a remote
     * directory, at any depth.
     *
     * TaskQueue measures a captured image with this while the session to the
     * storage node is still open. The web server cannot measure it locally:
     * the image is on the node, and the node may be a different machine.
     *
     * @param string $path The remote file or directory
     *
     * @return int The size in bytes, 0 when the path is not there
     */
    public function size($path)
    {
        if ($this->isPoolAliasPath($path) || !$this->exists($path)) {
            return 0;
        }
        $files = $this->scanFilesystem($path) ?: [$path];
        $size = 0;
        foreach ($files as $file) {
            $stat = $this->sftp_stat($file);
            $size += (int)($stat['size'] ?? 0);
        }
        return $size;
    }
    /**
     * Removes a single regular file. Never recurses, and never falls
     * back to a directory walk.
     *
     * delete() below is the recursive helper: when both sftp_rmdir and
     * sftp_unlink fail (which is what happens when $path is a
     * directory) it scans that directory and unlinks its contents. The
     * snapin upload paths only ever mean "overwrite this one file", so
     * they call this instead -- a bad filename there can now fail the
     * upload, but it can no longer empty the snapin directory.
     * Reported by Aisle Research (035 / 2.3.1).
     *
     * @param string $path The file to remove
     *
     * @return bool True if the file was removed
     */
    public function unlinkFile($path)
    {
        return $this->within(function () use ($path) {
            $this->sftp();
            return @unlink("ssh2.sftp://{$this->_sftp}{$path}");
        }, false, (string)$path);
    }
    /**
     * Deletes the item passed.
     *
     * Bounded, and it answers with a bool.
     *
     * THE RECURSION USED TO BE UNBOUNDED. The old shape ended with a bare
     * `$this->delete($path)` after emptying the directory -- an unconditional
     * self-call with identical arguments and no test for whether anything had
     * changed. For a path that exists but CANNOT be removed, every pass
     * repeated itself exactly: sftp_rmdir failed, sftp_unlink failed,
     * scanFilesystem() returned [] (it lists files, and a plain file is not a
     * directory), and delete() called itself again. That recursion had no
     * termination condition at all; it ran until PHP exhausted memory_limit.
     *
     * A PHP memory-exhaustion fatal is NOT catchable, so no catch block
     * anywhere upstream could see it. TaskQueue::checkout() caught nothing, the
     * response body was empty, and FOS -- which reads the body and waits for
     * '##' -- printed "Error returned:" with nothing after it and retried until
     * it gave up. A capture that had already been renamed into place therefore
     * never reached Complete.
     *
     * How it was reached in the field: `_moveUpload()` renames the previous
     * image aside to `<image>.movetmp` and deletes it after the new one lands.
     * That directory keeps the OWNERSHIP of whatever it was renamed from, and a
     * root-owned 0755 directory cannot be emptied by the storage node's SSH
     * user -- unlinking a file needs write permission on its parent. So both
     * primitives failed forever.
     *
     * The fix is the missing progress condition, not a depth cap: after
     * emptying a directory the primitives are retried EXACTLY ONCE, and if the
     * path is still there we say so instead of asking again.
     *
     * Nested directories go depth first (#3494): each level is listed with
     * listDir() and every entry is deleted before its directory.
     *
     * @param string $path the item to delete
     *
     * @return bool true when the path is gone, false when it is still there
     *              or that cannot be told (isGone())
     */
    public function delete($path)
    {
        // A symlink at the final component can still be unlinked. Its parent
        // must not resolve inside a reserved alias.
        return '' !== rtrim($path, '/') && !$this->isPoolAliasPath(dirname($path)) && $this->_deleteTree($path);
    }

    private function _deleteTree($path): bool
    {
        if (SyncPathRules::isPoolAliasPath($path)) {
            return false;
        }
        // lstat, not exists(): exists() follows a symlink, so a link whose
        // target is gone reads as "not there" and was never unlinked, and a
        // directory holding one then failed its rmdir (#2613). lstat sees the
        // link itself and never touches its target.
        $st = @$this->sftp_lstat($path);
        if (false === $st) {
            return $this->isGone($path);
        }
        // The answer of the server to a removal proves nothing: a Synology NAS
        // answers OK to an unlink of a folder that is not empty, and removes
        // nothing (#3866). So the type picks the call, and a lookup decides.
        //
        // Only a real folder is emptied. listDir() follows a link to a folder,
        // so for a link this would empty its target (#2613).
        if (0040000 !== ((int)($st['mode'] ?? 0) & 0170000)) {
            return (@$this->sftp_unlink($path) && false === @$this->sftp_lstat($path))
                || $this->isGone($path);
        }
        // Fails while the folder is not empty, which is the signal to empty it
        // and try once more.
        if (@$this->sftp_rmdir($path) && false === @$this->sftp_lstat($path)) {
            return true;
        }
        // Null for a folder that cannot be read: nothing to empty, and the
        // retry below answers.
        $emptied = true;
        foreach ((array)$this->listDir($path) as $name) {
            if (!$this->_deleteTree(rtrim($path, '/') . '/' . $name)) {
                $emptied = false;
            }
        }
        if (!$emptied) {
            return false;
        }
        if (@$this->sftp_rmdir($path) && false === @$this->sftp_lstat($path)) {
            return true;
        }

        // Re-checked rather than assumed: another writer may have removed it
        // while we were working, and reporting a failure for a path that is
        // gone would send a caller looking for something that is not there.
        // isGone() uses lstat, so a link left behind is not mistaken for gone
        // (#2613), and neither is a path behind a dropped session (#3494).
        return $this->isGone($path);
    }
}
