<?php
/**
 * FOGSSH checks the host key of a storage node before it signs in (ADR 0070).
 *
 * The real FOGSSH::connect(), SshKnownKeys and storage node page run against a
 * scratch database. Only the ssh2 functions are replaced: they are called
 * unqualified inside namespace FOG\Net, so PHP finds the stubs below first.
 *
 * It checks that:
 *  - a key that the node reported signs in, and another one is refused before
 *    login() runs, so the server gets no password and no key signature;
 *  - a server that reports no key is remembered at the first sign-in, and
 *    another key is refused after that;
 *  - a key that cannot be checked refuses too, and the text says so;
 *  - two first contacts at once keep one key;
 *  - a saved key counts beside the reported ones, for its own address and port;
 *  - the page says which case it is, and accepts only the key that it showed;
 *  - Remove takes only the key that the page showed, and only while the
 *    reported keys of the node keep the address checked;
 *  - a first report does not replace a remembered key, also not the one of
 *    another record, and a report during a first sign-in counts for it;
 *  - an offer never opens the address by itself. The approval of another node
 *    key does when the node has reported keys, so it takes full access then;
 *  - a storage node signs in only to itself, and reads and writes no key;
 *  - each caller that shows a failed connect() shows the refusal.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_editfield_hostkey_<pid>.
 *
 * Usage: php tests/fogssh-host-key.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

namespace FOG\Net {
    /** Stub: the ssh2 extension is loaded. */
    function function_exists($name)
    {
        return 'ssh2_connect' === $name || \function_exists($name);
    }
    /** Stub: $GLOBALS['hk']['old'] plays an ext-ssh2 without SHA-256. */
    function defined($name)
    {
        return !('SSH2_FINGERPRINT_SHA256' === $name && $GLOBALS['hk']['old']) && \defined($name);
    }
    /** Stub: "sshd -T" gives no answer, as without root. */
    function is_executable($file)
    {
        return false === strpos($file, 'sshd') && \is_executable($file);
    }
    /** Stub: $GLOBALS['hk']['etcSsh'] plays /etc/ssh. */
    function glob($pattern, $flags = 0)
    {
        return \glob(str_replace('/etc/ssh', $GLOBALS['hk']['etcSsh'], $pattern), $flags);
    }
    /**
     * Stub: the server shows the first of its keys that the client asks for,
     * as sshd does.
     */
    function ssh2_connect($host, $port, array $methods = [])
    {
        $GLOBALS['hk']['asked'] = (string)($methods['hostkey'] ?? '');
        $asked = '' === $GLOBALS['hk']['asked'] ? SshKnownKeys::METHODS : explode(',', $GLOBALS['hk']['asked']);
        foreach ($asked as $method) {
            $type = in_array($method, SshKnownKeys::RSA_METHODS, true) ? 'ssh-rsa' : $method;
            if (isset($GLOBALS['hk']['server'][$type])) {
                $link = fopen('php://memory', 'r');
                $GLOBALS['hk']['links'][(int)$link] = [$method, $GLOBALS['hk']['server'][$type]];
                return $link;
            }
        }
        return false;
    }
    /** Stub: the method of the link. */
    function ssh2_methods_negotiated($link)
    {
        return ['hostkey' => $GLOBALS['hk']['links'][(int)$link][0]];
    }
    /** Stub: the fingerprint, in upper case as the extension gives it. */
    function ssh2_fingerprint($link, $flags)
    {
        if ($GLOBALS['hk']['noFingerprint']) {
            return false;
        }
        $hash = $flags & \constant('SSH2_FINGERPRINT_SHA256') ? 'sha256' : 'sha1';
        return strtoupper(hash($hash, (string)base64_decode($GLOBALS['hk']['links'][(int)$link][1], true)));
    }
    /** Stub: closes the link. */
    function ssh2_disconnect($link)
    {
        return fclose($link);
    }
}

namespace {
    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP FOGSSH host key: FOG_TEST_DSN not set\n";
        exit(0);
    }
    // The values of the extension, for a machine that does not have it.
    foreach (['SHA1' => 1, 'HEX' => 0, 'SHA256' => 4] as $name => $value) {
        defined("SSH2_FINGERPRINT_$name") || define("SSH2_FINGERPRINT_$name", $value);
    }

    // rawRequestParam() reads filter_input(), which the CLI answers with null.
    require_once __DIR__ . '/lib/filter-input-fixture.php';
    require_once __DIR__ . '/lib/edit-field-db.php';

    use FOG\Auth\Authorization;
    use FOG\Items\User;
    use FOG\Net\FOGSSH;
    use FOG\Net\NodeIdentity;
    use FOG\Net\NodeSshHostKeys;
    use FOG\Net\SshKnownKeys;

    // Before the classes: it loads their parents.
    $pdo = efdBoot('hostkey');

    /**
     * Counts what goes to the server.
     */
    class HkSsh extends FOGSSH
    {
        public function login($username = null, $password = null)
        {
            $GLOBALS['hk']['logins']++;
            return parent::login($username, $password);
        }
        public function auth_password($user, $password)
        {
            $GLOBALS['hk']['passwords'][] = $password;
            if ($GLOBALS['hk']['during']) {
                $during = $GLOBALS['hk']['during'];
                $GLOBALS['hk']['during'] = null;
                $during();
            }
            return $GLOBALS['hk']['accepts'];
        }
        public function isOpen(): bool
        {
            $link = new \ReflectionProperty(FOGSSH::class, '_link');
            if (PHP_VERSION_ID < 80100) {
                $link->setAccessible(true);
            }
            return is_resource($link->getValue($this));
        }
    }
    /** The real page. Only the end of a request is replaced. */
    class HkPage extends \FOG\Pages\StorageNodeManagement
    {
        use EfdPageStub;
    }
    /** The page for a request that fails the sign-in or CSRF check. */
    class HkNoCsrfPage extends HkPage
    {
        public static function checkAuthAndCSRF()
        {
            throw new \RuntimeException('CSRF');
        }
    }

    $GLOBALS['hk'] = [
        'server' => [], 'links' => [], 'logins' => 0, 'passwords' => [], 'asked' => '',
        'old' => false, 'noFingerprint' => false, 'accepts' => true, 'during' => null,
        'etcSsh' => '/nonexistent',
    ];
    // ssherror() reads error_get_last() after a failed connect.
    set_error_handler(static function (): bool {
        return true;
    });

    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    // The link of the application is unbuffered, as in production.
    $link = efdConnect($database);
    $link->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $link->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    // Not efdBind() again: the end of the old PDODB closes the shared link.
    FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $link);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    $t = new FogChecks();

    /** The base64 of a key of a type. */
    function hkBlob(string $type, string $fill): string
    {
        return base64_encode(pack('N', strlen($type)) . $type . str_repeat($fill, 40));
    }
    /** One line of niSshHostKeys. */
    function hkLine(string $type, string $fill): string
    {
        return $type . ' ' . hkBlob($type, $fill);
    }
    /** What a page shows for a key. */
    function hkShown(string $type, string $fill, string $hash = 'sha256'): string
    {
        return SshKnownKeys::shown($hash, hash($hash, (string)base64_decode(hkBlob($type, $fill), true)));
    }
    /** Sets the keys of the server: type => fill. */
    function hkServer(array $keys): void
    {
        $GLOBALS['hk']['server'] = [];
        foreach ($keys as $type => $fill) {
            $GLOBALS['hk']['server'][$type] = hkBlob($type, $fill);
        }
    }
    /** How often login() ran since the last reset. */
    function hkLogins(): int
    {
        return $GLOBALS['hk']['logins'];
    }
    /** Connects: [signed in, login() ran, passwords sent, lastFailure(), text, client]. */
    function hkConnect(string $host = '10.9.0.1', bool $autologin = true, int $port = 22): array
    {
        $GLOBALS['hk']['logins'] = 0;
        $GLOBALS['hk']['passwords'] = [];
        $ssh = new HkSsh();
        $ssh->__set('username', 'u');
        $ssh->__set('password', 'the-password');
        $ok = false !== $ssh->connect($host, $port, $autologin);
        return [
            $ok, $GLOBALS['hk']['logins'], count($GLOBALS['hk']['passwords']),
            $ssh->lastFailure(), $ssh->hostKeyRefusal(), $ssh
        ];
    }
    $in = static function (array $r): bool {
        return true === $r[0] && 1 === $r[1] && 1 === $r[2] && '' === $r[3] && '' === $r[4] && $r[5]->isOpen();
    };
    // Refused before login(), with this text, and no link is left open.
    $out = static function (array $r, string $text): bool {
        return false === $r[0] && 0 === $r[1] && 0 === $r[2] && 'hostkey' === $r[3]
            && false !== strpos($r[4], $text) && !$r[5]->isOpen();
    };
    $notReported = 'is not one that this node reported';
    $changed = 'has changed. FOG did not sign in.';
    $unchecked = 'This does not say that the key is wrong.';
    // Not $node: the page has a global of that name.
    $addNode = static function (int $id, string $address, ?string $reported = null) use ($pdo): void {
        $pdo->prepare(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`,'
            . ' `ngmFTPPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`)'
            . " VALUES (?, ?, '0', 1, '/images', '/images', ?, '1', 'u', 'p')"
        )->execute([$id, 'node' . $id, $address]);
        $pdo->prepare(
            "INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`, `niSshHostKeys`) VALUES (?, 'k', ?, ?)"
        )->execute([$id, str_repeat('a', 64), $reported]);
    };
    $clear = static function () use ($pdo): void {
        foreach (['nodeSshKnownKeys', 'nodeAddresses', 'nodeIdentities', 'nfsGroupMembers', 'auditLog'] as $table) {
            $pdo->exec("DELETE FROM `$table`");
        }
    };
    // node => fingerprint as the page shows it, or 'offer' for a row without a key.
    $rows = static function () use ($pdo): array {
        $rows = [];
        foreach ($pdo->query('SELECT * FROM `nodeSshKnownKeys` ORDER BY `nskNodeID`, `nskID`') as $row) {
            $rows[(int)$row['nskNodeID']] = '' === $row['nskFingerprint']
                ? 'offer' : SshKnownKeys::shown($row['nskAlgo'], $row['nskFingerprint']);
        }
        return $rows;
    };
    $ed = 'ssh-ed25519';
    $rsa = 'ssh-rsa';
    $ec = 'ecdsa-sha2-nistp256';
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");

    // ---- the schema step ------------------------------------------------------
    $pdo->exec('DROP TABLE `nodeSshKnownKeys`');
    $step = \Closure::bind(static function () use ($link): array {
        $step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3995-ssh-known-keys.php';
        return array_map(static function ($do) use ($link) {
            return is_string($do) ? false !== $link->exec(portableCreate($link, $do)) : $do();
        }, $step['run']());
    }, null, \FOG\Items\Schema::class);
    $link->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $t->check('the step makes the table: ' . json_encode($did = $step()), [true, true] === $did);
    $t->check('a second run changes nothing', [true, true] === $step());
    $link->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

    // ---- a key that the node reported -----------------------------------------
    $addNode(1, '10.9.0.1', hkLine($ed, 'a') . "\n" . hkLine($rsa, 'a'));
    hkServer([$ed => 'a']);
    $t->check('a reported key signs in', $in(hkConnect()) && [] === $rows());
    hkServer([$rsa => 'a']);
    $t->check('and so does the second line', $in(hkConnect()));
    hkServer([$ec => 'z', $ed => 'a']);
    $t->check('the server is asked for a reported type first', $in(hkConnect()));
    hkServer([$ec => 'z']);
    $t->check('a type that was not reported is refused', $out(hkConnect(), $notReported));
    hkServer([$ed => 'b', $rsa => 'b']);
    $r = hkConnect();
    $t->check('another key is refused, and login() never ran: ' . $r[4], $out($r, $notReported) && false !== strpos($r[4], '10.9.0.1'));
    $t->check('also without autologin', $out(hkConnect('10.9.0.1', false), $notReported));
    $t->check('the refused key is only an offer, in a row without a key', [1 => 'offer'] === $rows() && $out(hkConnect(), $notReported));
    $GLOBALS['hk']['old'] = true;
    $t->check('an ssh2 without SHA-256 refuses it by SHA-1', $out(hkConnect(), $notReported));
    hkServer([$ed => 'a']);
    $t->check('and signs in to the right one, which takes the offer away', $in(hkConnect()) && [] === $rows());
    $GLOBALS['hk']['old'] = false;

    $set = $pdo->prepare('UPDATE `nodeIdentities` SET `niSshHostKeys` = ? WHERE `niNodeID` = ?');
    $set->execute(["ssh-ed25519 !!\n" . hkLine($ed, 'a') . "\nx", 1]);
    $t->check('a broken line is ignored', $in(hkConnect()));
    $set->execute(["ssh-ed25519 !!\nx", 1]);
    $t->check('only broken lines refuse', $out(hkConnect(), $unchecked));
    $set->execute([hkLine($ed, 'a'), 1]);
    $GLOBALS['hk']['noFingerprint'] = true;
    $t->check('a fingerprint that cannot be made refuses', $out(hkConnect(), $unchecked));
    $GLOBALS['hk']['noFingerprint'] = false;
    $pdo->exec('ALTER TABLE `nodeIdentities` RENAME TO `niAway`');
    $r = hkConnect();
    $t->check('a read error refuses, and does not say that the key is wrong: ' . $r[4], $out($r, $unchecked));
    $pdo->exec('ALTER TABLE `niAway` RENAME TO `nodeIdentities`');

    // ---- which records count --------------------------------------------------
    $addNode(2, '10.9.0.1', hkLine($ed, 'c'));
    hkServer([$ed => 'c']);
    $t->check('two records with one address: the keys of both count', $in(hkConnect()));
    hkServer([$ed => 'a']);
    $t->check('the first one too', $in(hkConnect()));
    hkServer([$ed => 'd']);
    $t->check('and no other key', $out(hkConnect(), $notReported));
    $set->execute([null, 2]);
    $t->check('a record without a key does not open the address', $out(hkConnect(), $notReported));
    $set->execute([hkLine($ed, 'a'), 1]);
    $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (1, 'fd00::1', 6)");
    foreach (['fd00::1', '[fd00::1]', 'FD00:0:0::1'] as $host) {
        $t->check("$host is another address of the node", $out(hkConnect($host), $notReported));
    }
    $addNode(3, 'NAS.example', hkLine($ed, 'a'));
    $t->check('a name with other letter case is the same name', $out(hkConnect('nas.EXAMPLE'), $notReported));
    hkServer([$ed => 'z']);
    $GLOBALS['hk']['noFingerprint'] = true;
    $before = $rows();
    $t->check('an address of no node signs in as before', $in(hkConnect('10.9.9.9')) && $before === $rows());
    $GLOBALS['hk']['noFingerprint'] = false;
    $pdo->exec(
        "REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES"
        . " ('FOG_TFTP_HOST', '', '10.9.0.1', 'x'), ('FOG_TFTP_FTP_USERNAME', '', 'u', 'x'), ('FOG_TFTP_FTP_PASSWORD', '', 'p', 'x')"
    );
    $GLOBALS['hk']['logins'] = 0;
    $thrown = false;
    $ssh = new HkSsh();
    try {
        $ssh->connectTftp();
    } catch (\Exception $e) {
        $thrown = true;
    }
    $t->check(
        'connectTftp() to the address of a node is checked too',
        $thrown && 0 === hkLogins() && 'hostkey' === $ssh->lastFailure()
    );

    // ---- a server that reports no key -----------------------------------------
    $clear();
    $addNode(1, '10.9.0.1');
    hkServer([$ed => 'a']);
    $GLOBALS['hk']['accepts'] = false;
    $r = hkConnect();
    $t->check('a sign-in that fails remembers nothing', false === $r[0] && 'login' === $r[3] && [] === $rows());
    $GLOBALS['hk']['accepts'] = true;
    $t->check('the first contact signs in and is remembered', $in(hkConnect()) && [1 => hkShown($ed, 'a')] === $rows());
    $t->check('the same key signs in again', $in(hkConnect()) && [1 => hkShown($ed, 'a')] === $rows());
    hkServer([$ec => 'z', $ed => 'a', $rsa => 'z']);
    $r = hkConnect();
    $t->check('a server that prefers another type now is asked for the remembered one: ' . $GLOBALS['hk']['asked'], $in($r));
    hkServer([$ed => 'b']);
    $r = hkConnect();
    $t->check('a changed key is refused, and login() never ran: ' . $r[4], $out($r, $changed));
    $t->check('also without autologin', $out(hkConnect('10.9.0.1', false), $changed));
    hkServer([$rsa => 'b']);
    $t->check('and so is one of another type', $out(hkConnect(), $changed));
    $t->check('the remembered key stays', [1 => hkShown($ed, 'a')] === $rows());

    // A session that is open already must not outlive a refusal.
    hkServer([$ed => 'a']);
    $open = hkConnect()[5];
    hkServer([$ed => 'b']);
    $t->check('a client that is used again closes its old session', false === $open->connect('10.9.0.1', 22) && !$open->isOpen());

    $pdo->exec('ALTER TABLE `nodeSshKnownKeys` RENAME TO `nskAway`');
    hkServer([$ed => 'a']);
    $t->check('a read error of the remembered keys refuses', $out(hkConnect(), $unchecked));
    $pdo->exec('ALTER TABLE `nskAway` RENAME TO `nodeSshKnownKeys`');

    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $r = hkConnect('10.9.0.1', false);
    $t->check('without autologin nothing is remembered before login()', true === $r[0] && 0 === $r[1] && [] === $rows());
    $r[5]->login();
    $t->check('and login() remembers it', [1 => hkShown($ed, 'a')] === $rows());

    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $GLOBALS['hk']['old'] = true;
    $t->check('an ssh2 without SHA-256 remembers SHA-1', $in(hkConnect()) && [1 => hkShown($ed, 'a', 'sha1')] === $rows());
    $GLOBALS['hk']['old'] = false;
    $t->check('which still counts when SHA-256 is there', $in(hkConnect()));
    hkServer([$ed => 'b']);
    $t->check('and still refuses another key', $out(hkConnect(), $changed));

    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $pdo->exec('ALTER TABLE `nodeSshKnownKeys` ADD COLUMN `nskStop` int NOT NULL');
    $t->check('a failed write of the first key does not stop the sign-in', $in(hkConnect()) && [] === $rows());
    $pdo->exec('ALTER TABLE `nodeSshKnownKeys` DROP COLUMN `nskStop`');

    // ---- two first contacts at once -------------------------------------------
    foreach ([[1], [1, 2]] as $ids) {
        $clear();
        foreach ($ids as $id) {
            $addNode($id, '10.9.0.1');
        }
        $label = count($ids) . ' record(s)';
        $second = null;
        hkServer([$ed => 'a']);
        $GLOBALS['hk']['during'] = static function () use ($ed, &$second): void {
            hkServer([$ed => 'b']);
            $second = hkConnect()[0];
        };
        $r = hkConnect();
        $t->check(
            "two first contacts, $label: the first row wins, and the other session ends: " . $r[4],
            true === $second && false === $r[0] && 'hostkey' === $r[3] && !$r[5]->isOpen()
                && array_fill_keys($ids, hkShown($ed, 'b')) === $rows()
        );
    }
    $clear();
    $addNode(1, '10.9.0.1');
    hkServer([$ed => 'a']);
    $GLOBALS['hk']['during'] = static function () use (&$second): void {
        $second = hkConnect()[0];
    };
    $r = hkConnect();
    $t->check('two first contacts to the same key both work', true === $second && true === $r[0] && [1 => hkShown($ed, 'a')] === $rows());

    // ---- what ends a remembered key -------------------------------------------
    $addNode(2, '10.9.0.1');
    $t->check('a record that joins the address gets the key', $in(hkConnect()) && [1 => hkShown($ed, 'a'), 2 => hkShown($ed, 'a')] === $rows());
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2');
    $t->check('a deleted node takes its row', [1 => hkShown($ed, 'a')] === $rows());
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.7' WHERE `ngmID` = 1");
    hkServer([$ed => 'n']);
    $t->check('another address is a new first contact', $in(hkConnect('10.9.0.7')));
    hkServer([$ed => 'm']);
    $t->check('and has its own key then', $out(hkConnect('10.9.0.7'), $changed));
    $t->check(
        'a report that has the remembered keys deletes them',
        NodeSshHostKeys::store([1], str_repeat('a', 64), [hkLine($ed, 'n'), hkLine($ed, 'a')]) && [] === $rows()
    );
    $t->check('and its keys are the only ones that count', $out(hkConnect('10.9.0.7'), $notReported));
    hkServer([$ed => 'n']);
    $t->check('the reported one signs in', $in(hkConnect('10.9.0.7')) && [] === $rows());
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.1' WHERE `ngmID` = 1");

    // A client that is used again for another server.
    hkServer([$ed => 'a']);
    $again = hkConnect('10.9.0.99')[5];
    $sftp = new \ReflectionProperty(FOGSSH::class, '_sftp');
    if (PHP_VERSION_ID < 80100) {
        $sftp->setAccessible(true);
    }
    $sftp->setValue($again, fopen('php://memory', 'r'));
    $again->connect('10.9.0.98', 22);
    $t->check('a second connect drops the SFTP handle of the first server', null === $sftp->getValue($again) && $again->isOpen());

    // ---- the page --------------------------------------------------------------
    /** Signs in user 2 with these permissions, or user 1 with full access. */
    function hkSignIn(?array $perms): void
    {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
        foreach (['FOGBase', 'Authorization'] as $class) {
            FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
        }
    }
    /** The SSH Host Key row of the page. */
    function hkRow(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $html = (string)strstr(efdRender(HkPage::class, 'storagenode'), 'id="sshHostKeyState"');
        return substr($html, 0, (int)strpos($html, 'graphcolor'));
    }
    /** Posts a key to a button of the page; returns the status. */
    function hkPost(string $sub, string $key, int $row = 0, string $class = HkPage::class): int
    {
        efdRequest('storagenode', '', ['key' => $key, 'row' => (string)$row, 'fingerprint' => $key]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            (new $class())->{$sub . 'Post'}();
        } catch (EfdSent $sent) {
            return (int)$sent->status;
        } catch (\RuntimeException $e) {
            return 'CSRF' === $e->getMessage() ? -1 : -2;
        }
        return 0;
    }
    /** Posts a key to the Accept button; returns the status. */
    function hkAccept(string $key, string $class = HkPage::class): int
    {
        return hkPost('accepthostkey', $key, 0, $class);
    }
    /** Posts a key of a row to the Remove button; returns the status. */
    function hkRemove(int $row, string $key, string $class = HkPage::class): int
    {
        return hkPost('removehostkey', $key, $row, $class);
    }
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
    $has = static function (string $state): bool {
        return 0 === strpos(hkRow(), 'id="sshHostKeyState" data-state="' . $state . '"');
    };
    $button = 'accept-ssh-host-key';
    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $t->check('the page says: reported', $has('reported') && false === strpos(hkRow(), $button));
    $set->execute([null, 1]);
    $t->check('the page says: not seen yet', $has('none') && false === strpos(hkRow(), $button));
    hkServer([$ed => 'a']);
    $t->check('sign-in', $in(hkConnect()));
    $t->check('the page says: remembered, with the key', $has('known') && false !== strpos(hkRow(), hkShown($ed, 'a')) && false === strpos(hkRow(), $button));
    hkServer([$ed => 'b']);
    hkConnect();
    $html = hkRow();
    $t->check(
        'after a refusal it has both keys and the button',
        $has('known') && false !== strpos($html, hkShown($ed, 'a')) && false !== strpos($html, 'data-key="' . hkShown($ed, 'b') . '"')
    );

    foreach ([true, false] as $isPost) {
        $t->check(
            'the sub ' . ($isPost ? 'takes storagenode.edit on a POST' : 'does nothing on a GET'),
            ($isPost ? 'storagenode.edit' : 'storagenode.view') === Authorization::resolvePagePermission('storagenode', 'accepthostkey', $isPost)
                && ($isPost ? 'storagenode.edit' : 'storagenode.view') === Authorization::resolvePagePermission('storagenode', 'removehostkey', $isPost)
        );
    }
    hkSignIn(['storagenode.view']);
    $locked = hkRow();
    $t->check('a user who may not edit gets no active button', false === strpos($locked, $button) || 1 === preg_match('/<button[^>]*' . $button . '[^>]*(hidden|d-none)/', $locked));
    hkSignIn(['storagenode.view', 'storagenode.edit']);
    $limited = hkRow();
    $t->check(
        'a user who may edit but has no full access gets the keys and who can accept them',
        false === strpos($limited, $button) && false !== strpos($limited, hkShown($ed, 'b')) && false !== strpos($limited, 'full access')
    );
    $accepted = $rows();
    $t->check('and the accept of that user is refused', 403 === hkAccept(hkShown($ed, 'b')) && $accepted === $rows());
    hkSignIn(null);
    $t->check('a user with full access gets the button', false !== strpos(hkRow(), $button));

    $t->check('a request that fails the CSRF check accepts nothing', -1 === hkAccept(hkShown($ed, 'b'), HkNoCsrfPage::class) && $accepted === $rows());
    foreach (['nothing' => '', 'the old key' => hkShown($ed, 'a'), 'a key that nobody saw' => hkShown($ed, 'q')] as $label => $key) {
        $t->check("$label is not accepted", 409 === hkAccept($key) && $accepted === $rows());
    }
    hkServer([$ed => 'c']);
    hkConnect();
    $t->check('the page of before is refused when the server changed again', 409 === hkAccept(hkShown($ed, 'b')) && $accepted === $rows());
    $t->check('no refused button wrote an audit row', '0' === (string)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'storagenode.sshhostkey'")->fetchColumn());
    $t->check('the key that the page shows now is accepted', 202 === hkAccept(hkShown($ed, 'c')) && [1 => hkShown($ed, 'c')] === $rows());
    $audit = $pdo->query("SELECT `alSubjectID`, `alOutcome`, `alText` FROM `auditLog` WHERE `alType` = 'storagenode.sshhostkey'")->fetchAll(\PDO::FETCH_ASSOC);
    $t->check(
        'the audit row has both keys: ' . json_encode($audit),
        1 === count($audit) && 1 === (int)$audit[0]['alSubjectID'] && 'allowed' === $audit[0]['alOutcome']
            && false !== strpos($audit[0]['alText'], hkShown($ed, 'a')) && false !== strpos($audit[0]['alText'], hkShown($ed, 'c'))
    );
    $t->check('the new key signs in, and the button is gone', $in(hkConnect()) && false === strpos(hkRow(), $button));
    hkServer([$ed => 'a']);
    $t->check('the old one does not', $out(hkConnect(), $changed));
    $t->check('a second click does nothing', 409 === hkAccept(hkShown($ed, 'c')));
    hkServer([$ed => 'c']);
    $t->check('the right server again takes the offer away', $in(hkConnect()) && 409 === hkAccept(hkShown($ed, 'a')) && false === strpos(hkRow(), $button));

    $evil = '<script>alert(1)</script>"';
    $pdo->prepare('UPDATE `nodeSshKnownKeys` SET `nskType` = ?, `nskNewType` = ?, `nskNewAlgo` = ?, `nskNewFingerprint` = ?, `nskNewTime` = NOW()')
        ->execute([$evil, $evil, '<i>x', $evil]);
    $html = hkRow();
    $t->check('every value is escaped', false !== strpos($html, '&lt;script') && false === strpos($html, '<script>alert') && false === stripos($html, '<i>x'));
    $pdo->exec('ALTER TABLE `nodeSshKnownKeys` RENAME TO `nskAway`');
    $t->check('the page says when the keys cannot be read', $has('unknown'));
    $pdo->exec('ALTER TABLE `nskAway` RENAME TO `nodeSshKnownKeys`');

    // ---- two records of one address ----------------------------------------------
    $audits = static function () use ($pdo): array {
        return $pdo->query("SELECT `alText` FROM `auditLog` WHERE `alType` = 'storagenode.sshhostkey'")->fetchAll(\PDO::FETCH_COLUMN);
    };
    $clear();
    $addNode(1, '10.9.0.1');
    $addNode(2, '10.9.0.1');
    hkServer([$ed => 'a']);
    hkConnect();
    hkServer([$ed => 'b']);
    $t->check('another key is refused', $out(hkConnect(), $changed));
    $t->check(
        'one accept changes the row of each record',
        202 === hkAccept(hkShown($ed, 'b')) && array_fill_keys([1, 2], hkShown($ed, 'b')) === $rows() && $in(hkConnect())
    );
    $audit = $audits();
    $t->check('the audit row names the address once: ' . json_encode($audit), 1 === count($audit) && 1 === substr_count($audit[0], '10.9.0.1'));
    hkServer([$ed => 'a']);
    $t->check('and the old key does not count for the address any more', $out(hkConnect(), $changed));

    // ---- a first report and a remembered key ---------------------------------------
    $fp = str_repeat('a', 64);
    $reported = static function (int $id = 1) use ($pdo): ?string {
        return $pdo->query("SELECT `niSshHostKeys` FROM `nodeIdentities` WHERE `niNodeID` = $id")->fetchColumn();
    };
    $clear();
    $addNode(1, '10.9.0.1');
    $addNode(2, '10.9.0.2');
    hkServer([$ed => 'a']);
    hkConnect();
    $t->check(
        'a first report with other keys stores nothing, for none of its records, and the node sees no error',
        true === NodeSshHostKeys::store([1, 2], $fp, [hkLine($ed, 'b'), hkLine($rsa, 'b')])
            && null === $reported() && null === $reported(2) && [1 => hkShown($ed, 'a')] === $rows()
    );
    $t->check('its first key is the offer', false !== strpos(hkRow(), 'data-key="' . hkShown($ed, 'b') . '"'));
    $t->check('the remembered server still signs in', $in(hkConnect()));
    hkServer([$ed => 'b']);
    $t->check('the one that reported does not', $out(hkConnect(), $changed));
    $t->check('a report with an unknown node key is refused', false === NodeSshHostKeys::store([1], str_repeat('c', 64), [hkLine($ed, 'b')]));
    $t->check('the offer can be accepted', 202 === hkAccept(hkShown($ed, 'b')) && $in(hkConnect()));
    $t->check(
        'and the next report is stored',
        true === NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b')]) && hkLine($ed, 'b') === $reported() && [] === $rows()
    );
    hkServer([$ed => 'c']);
    hkConnect();
    // How many rows have an offer.
    $waiting = static function () use ($pdo): int {
        return (int)$pdo->query('SELECT COUNT(*) FROM `nodeSshKnownKeys` WHERE `nskNewFingerprint` IS NOT NULL')->fetchColumn();
    };
    $before = $waiting();
    $isStored = NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'c')]);
    $t->check(
        'a node that reported before can change its keys, also after a refusal',
        1 === $before && $isStored && hkLine($ed, 'c') === $reported() && 0 === $waiting()
    );
    $clear();
    $addNode(1, '10.9.0.1');
    $GLOBALS['hk']['old'] = true;
    hkConnect();
    $GLOBALS['hk']['old'] = false;
    $t->check('a remembered SHA-1 is compared as SHA-1', NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'c')]) && hkLine($ed, 'c') === $reported());

    // Rows of places that the node has no more: 10.9.0.1, and port 22.
    foreach (["`ngmHostname` = '10.9.0.8'" => ['10.9.0.8', 22], '`ngmSshPort` = 2222' => ['10.9.0.1', 2222]] as $moved => $place) {
        $clear();
        $addNode(1, '10.9.0.1');
        hkServer([$ed => 'a']);
        hkConnect();
        $pdo->exec("UPDATE `nfsGroupMembers` SET $moved WHERE `ngmID` = 1");
        $t->check(
            "a key from before $moved does not hold the report back",
            NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b')]) && hkLine($ed, 'b') === $reported()
        );
        $t->check(
            'the report deletes it when the node left its address, and keeps it when only the port changed',
            (22 === $place[1] ? [] : [1 => hkShown($ed, 'a')]) === $rows()
        );
        $t->check('and it does not count at the new place', $out(hkConnect($place[0], true, $place[1]), $notReported));
    }

    // ---- another server at the address of a node that reported ------------------------
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a') . "\n" . hkLine($rsa, 'a'));
    $addNode(2, '10.9.0.1', hkLine($ed, 'a'));
    hkServer([$ed => 'b']);
    $r = hkConnect();
    $html = hkRow();
    $t->check(
        'the refusal says both ways out, and the page of the node has the offer: ' . $r[4],
        $out($r, 'approve its new key') && false !== strpos($r[4], 'accept its key') && $has('reported')
            && false !== strpos($html, 'data-key="' . hkShown($ed, 'b') . '"')
    );
    $t->check('an offer without a saved key shows none', false === strpos($html, 'Saved key'));
    $t->check('the page has the command to compare', false !== strpos($html, 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code>'));
    $t->check('the offer does not open the address', $out(hkConnect(), $notReported));
    $GLOBALS['hk']['old'] = true;
    hkConnect();
    $GLOBALS['hk']['old'] = false;
    $t->check(
        'a SHA-1 fingerprint comes with a command that shows SHA-1',
        false !== strpos($html = hkRow(), hkShown($ed, 'b', 'sha1')) && false !== strpos($html, 'ssh-keygen -E sha1 -lf /etc/ssh/ssh_host_ed25519_key.pub')
    );
    hkServer([$ed => 'a']);
    $t->check('a reported key takes the offers away', $in(hkConnect()) && [] === $rows() && 409 === hkAccept(hkShown($ed, 'b')));
    hkServer([$ed => 'b']);
    hkConnect();
    $t->check(
        'the accept changes the row of each record and keeps the reported keys',
        202 === hkAccept(hkShown($ed, 'b')) && hkLine($ed, 'a') . "\n" . hkLine($rsa, 'a') === $reported()
            && hkLine($ed, 'a') === $reported(2) && array_fill_keys([1, 2], hkShown($ed, 'b')) === $rows()
    );
    $audit = $audits();
    $t->check(
        'and the audit row says so: ' . json_encode($audit),
        ['SSH host key of 10.9.0.1: ' . hkShown($ed, 'b') . ' accepted beside the reported keys'] === $audit
    );
    $html = hkRow();
    $t->check('the page says: reported, and has the accepted key', $has('reported') && false !== strpos($html, hkShown($ed, 'b')) && false === strpos($html, $button));
    $isStable = true;
    foreach (['a', 'b', 'a', 'b'] as $key) {
        hkServer([$ed => $key]);
        $isStable = $in(hkConnect()) && $isStable;
    }
    $t->check('both servers of the address sign in from then on', $isStable && false === strpos(hkRow(), $button));
    hkServer([$ed => 'c']);
    $t->check('a third one does not, and is the offer of these rows', $out(hkConnect(), $notReported) && array_fill_keys([1, 2], hkShown($ed, 'b')) === $rows());
    $t->check('beside the saved key', false !== strpos($html = hkRow(), 'Saved key') && false !== strpos($html, 'data-key="' . hkShown($ed, 'c') . '"'));
    hkServer([$ed => 'b']);
    $t->check('the accepted server takes that offer away', $in(hkConnect()) && false === strpos(hkRow(), $button));
    $t->check(
        'the next report keeps the accepted key',
        NodeSshHostKeys::store([1, 2], $fp, [hkLine($ed, 'a'), hkLine($rsa, 'a')])
            && array_fill_keys([1, 2], hkShown($ed, 'b')) === $rows() && $in(hkConnect())
    );
    hkServer([$ed => 'c']);
    hkConnect();
    $t->check(
        'a report that has the accepted key deletes its rows, with their offers',
        NodeSshHostKeys::store([1, 2], $fp, [hkLine($ed, 'a'), hkLine($ed, 'b')]) && [] === $rows()
    );

    // An accept counts for its own address only.
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (1, 'fd00::1', 6)");
    $addNode(2, 'fd00::1');
    hkServer([$rsa => 'b']);
    hkConnect('fd00::1');
    $t->check(
        'an accept at another address of the node keeps the reported keys',
        202 === hkAccept(hkShown($rsa, 'b')) && hkLine($ed, 'a') === $reported() && $in(hkConnect('fd00::1'))
    );
    $t->check('a record without reported keys gets no copy', [1 => hkShown($rsa, 'b')] === $rows());
    hkServer([$ec => 'z', $rsa => 'b']);
    $t->check('the server is asked for the type of the accepted key too', $in(hkConnect('fd00::1')));
    $t->check('and the main address stays checked', $out(hkConnect(), $notReported));
    hkServer([$ed => 'a']);
    $t->check('by the reported key', $in(hkConnect()) && $in(hkConnect('fd00::1')));

    // An offer of an address that the node left.
    hkServer([$ed => 'c']);
    hkConnect('fd00::1');
    hkConnect('fd00::1', true, 2200);
    $html = hkRow();
    $t->check('each offer of an address of the node is on the page', false !== strpos($html, 'for fd00::1.') && false !== strpos($html, 'for [fd00::1]:2200.'));
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $t->check('but not when the node left the address', $has('reported') && false === strpos(hkRow(), $button));

    // address => fingerprint as the page shows it, or 'offer', for one node.
    $places = static function (int $id = 1) use ($pdo): array {
        $places = [];
        foreach ($pdo->query("SELECT * FROM `nodeSshKnownKeys` WHERE `nskNodeID` = $id ORDER BY `nskAddress`") as $row) {
            $places[$row['nskAddress']] = '' === $row['nskFingerprint']
                ? 'offer' : SshKnownKeys::shown($row['nskAlgo'], $row['nskFingerprint']);
        }
        return $places;
    };
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $addNode(2, 'fd00::1', hkLine($ed, 'a'));
    $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (1, 'fd00::1', 6)");
    $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (2, '10.9.0.1', 4)");
    hkServer([$ed => 'b']);
    hkConnect();
    hkConnect('fd00::1');
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $t->check(
        'an accept changes no row of an address that its node left',
        202 === hkAccept(hkShown($ed, 'b')) && ['10.9.0.1' => hkShown($ed, 'b'), 'fd00::1' => 'offer'] === $places()
            && ['10.9.0.1' => 'offer', 'fd00::1' => 'offer'] === $places(2)
            && 1 === count($audit = $audits()) && false === strpos($audit[0], 'fd00')
    );
    $pdo->exec("UPDATE `nodeSshKnownKeys` SET `nskAlgo` = 'sha256', `nskFingerprint` = REPEAT('0', 64) WHERE `nskAddress` = 'fd00::1'");
    $t->check(
        'a report deletes the keys of an address that the node left, and no other',
        NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'a')]) && ['10.9.0.1' => hkShown($ed, 'b')] === $places() && 2 === count($places(2))
    );

    // A right server takes every offer of the place away.
    foreach (['a' => 'the reported', 'b' => 'the accepted'] as $key => $label) {
        $clear();
        $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
        hkServer([$ed => 'b']);
        hkConnect();
        hkAccept(hkShown($ed, 'b'));
        $addNode(2, '10.9.0.1', hkLine($ed, 'a'));
        hkServer([$ed => 'c']);
        hkConnect();
        $before = $waiting();
        hkServer([$ed => $key]);
        $t->check(
            "a server with $label key takes the offers of every record away",
            2 === $before && $in(hkConnect()) && 0 === $waiting() && [1 => hkShown($ed, 'b')] === $rows()
        );
    }
    $writes = static function () use ($link): int {
        $total = 0;
        foreach ($link->query(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_update', 'Com_delete', 'Com_replace')"
        )->fetchAll(\PDO::FETCH_NUM) as $row) {
            $total += (int)$row[1];
        }
        return $total;
    };
    $before = $writes();
    $t->check('a sign-in without an offer writes nothing', $in(hkConnect()) && $before === $writes());

    // ---- the Remove button ------------------------------------------------------------
    $remove = 'remove-ssh-host-key';
    $rowOf = static function (int $node, string $address = '10.9.0.1') use ($pdo): int {
        return (int)$pdo->query("SELECT `nskID` FROM `nodeSshKnownKeys` WHERE `nskNodeID` = $node AND `nskAddress` = '$address'")->fetchColumn();
    };
    $b = hkShown($ed, 'b');
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $addNode(2, '10.9.0.1', hkLine($ed, 'a'));
    $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (1, 'fd00::1', 6)");
    hkServer([$ed => 'b']);
    hkConnect();
    hkConnect('fd00::1');
    hkAccept($b);
    $html = hkRow();
    $t->check(
        'the page has each accepted key of the node once, with its address and a button',
        2 === substr_count($html, ' ' . $remove . '"') && false !== strpos($html, 'Saved key for 10.9.0.1<')
            && false !== strpos($html, 'Saved key for fd00::1<') && false === strpos($html, 'Saved key on')
            && false !== strpos($html, 'data-row="' . $rowOf(1) . '" data-key="' . $b . '"')
    );
    hkSignIn(['storagenode.view', 'storagenode.edit']);
    $before = $rows();
    $t->check(
        'a user without full access sees the keys, gets no button, and cannot remove one',
        false !== strpos($html = hkRow(), $b) && false === strpos($html, $remove)
            && 403 === hkRemove($rowOf(1), $b) && $before === $rows()
    );
    hkSignIn(null);
    $t->check('a remove that fails the CSRF check does nothing', -1 === hkRemove($rowOf(1), $b, HkNoCsrfPage::class) && $before === $rows());
    $t->check('the key of another row is not removed', 409 === hkRemove($rowOf(1) + 1000, $b) && $before === $rows());
    $count = count($audits());
    $t->check(
        'the remove deletes the key at this address, on both records',
        202 === hkRemove($rowOf(1), $b) && ['fd00::1' => $b] === $places() && [] === $places(2)
    );
    $audit = $audits();
    $t->check(
        'and writes an audit row: ' . json_encode(end($audit)),
        $count + 1 === count($audit) && "SSH host key of 10.9.0.1: saved key $b removed" === end($audit)
    );
    $t->check('the server with that key is refused again', $out(hkConnect(), $notReported));
    $t->check('but not at the other address', $in(hkConnect('fd00::1')));
    hkAccept($b);
    // Not $id: the page has a global of that name.
    $rowID = $rowOf(1);
    hkServer([$ed => 'c']);
    hkConnect();
    hkAccept(hkShown($ed, 'c'));
    $answer = [$rowID === $rowOf(1), hkRemove($rowID, $b), $places()];
    $t->check(
        'a key that changed meanwhile is not removed: ' . json_encode($answer),
        [true, 409, ['10.9.0.1' => hkShown($ed, 'c'), 'fd00::1' => $b]] === $answer
    );

    // The key of another record that shares the address.
    $clear();
    $addNode(2, '10.9.0.1');
    hkServer([$ed => 'b']);
    hkConnect();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $html = hkRow();
    $t->check(
        'the page has the key of another record of the address too',
        false !== strpos($html, 'Saved key on node2 for 10.9.0.1<') && false !== strpos($html, 'data-row="' . $rowOf(2) . '"')
    );
    $t->check('it can be removed', 202 === hkRemove($rowOf(2), $b) && [] === $rows() && $out(hkConnect(), $notReported));

    // Without reported keys of this node a removal would open a first contact.
    $clear();
    $addNode(1, '10.9.0.1');
    hkConnect();
    $t->check(
        'a node without reported keys has no such button, and the remove is refused',
        $has('known') && false === strpos(hkRow(), $remove) && 409 === hkRemove($rowOf(1), $b) && [1 => $b] === $rows()
    );
    $set->execute(['x', 1]);
    $t->check('also when no reported line is a key', false === strpos(hkRow(), $remove) && 409 === hkRemove($rowOf(1), $b) && [1 => $b] === $rows());
    // A record with its own port takes the place over, and it reported nothing.
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    hkConnect('10.9.0.1', true, 2200);
    hkAccept($b);
    $addNode(2, '10.9.0.1');
    $pdo->exec('UPDATE `nfsGroupMembers` SET `ngmSshPort` = 2200 WHERE `ngmID` = 2');
    hkConnect('10.9.0.1', true, 2200);
    $t->check(
        'also when the reported keys do not count at the place of the key',
        false === strpos(hkRow(), $remove) && 409 === hkRemove($rowOf(1, '[10.9.0.1]:2200'), $b) && [1 => $b, 2 => $b] === $rows()
    );

    // A row that is only an offer, after the reported keys went.
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $addNode(2, '10.9.0.1');
    hkServer([$ed => 'b']);
    hkConnect();
    $t->check('a record that reported nothing gets no offer', [1 => 'offer'] === $rows());
    $set->execute(['x', 1]);
    $t->check('an offer lets no server in when no reported line is a key', $out(hkConnect(), $unchecked));
    $set->execute([null, 1]);
    hkServer([$ed => 'c']);
    $t->check('an offer does not stop a first contact', $in(hkConnect()) && array_fill_keys([1, 2], hkShown($ed, 'c')) === $rows());
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    hkServer([$ed => 'b']);
    hkConnect();
    $set->execute([null, 1]);
    $t->check('and holds no report back', NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'c')]) && hkLine($ed, 'c') === $reported() && [] === $rows());

    // ---- the remembered key of another record ------------------------------------------
    $clear();
    $addNode(2, '10.9.0.1');
    hkServer([$ed => 'a']);
    hkConnect();
    $addNode(1, '10.9.0.1');
    $t->check(
        'a first report must have the remembered key of each record at the address',
        true === NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b')]) && null === $reported()
            && [2 => hkShown($ed, 'a')] === $rows() && 1 === $waiting()
    );
    $t->check(
        'and is stored when it has it',
        true === NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b'), hkLine($ed, 'a')]) && null !== $reported()
    );
    $clear();
    $addNode(2, '10.9.0.1');
    hkConnect();
    $pdo->exec('UPDATE `nfsGroupMembers` SET `ngmSshPort` = 2222 WHERE `ngmID` = 2');
    $addNode(1, '10.9.0.1');
    $t->check(
        'the key of a record that is at another port now does not hold it back',
        true === NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b')]) && hkLine($ed, 'b') === $reported()
    );
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    hkServer([$ed => 'b']);
    hkConnect();
    hkAccept(hkShown($ed, 'b'));
    $addNode(2, '10.9.0.1');
    $t->check(
        'and neither does a saved key beside the reported keys of another record',
        [1 => hkShown($ed, 'b')] === $rows()
            && true === NodeSshHostKeys::store([2], $fp, [hkLine($ed, 'a')]) && hkLine($ed, 'a') === $reported(2)
    );
    hkServer([$rsa => 'z', $ed => 'b']);
    $set->execute([hkLine($rsa, 'a'), 1]);
    $set->execute([hkLine($rsa, 'a'), 2]);
    $t->check('the server is asked for the type of a saved key before a reported one', $in(hkConnect()));

    // ---- a report during a first sign-in ------------------------------------------------
    foreach (['b' => false, 'a' => true] as $key => $isRight) {
        $clear();
        $addNode(1, '10.9.0.1');
        $addNode(2, '10.9.0.1');
        hkServer([$ed => 'a']);
        $GLOBALS['hk']['during'] = static function () use ($fp, $ed, $key): void {
            NodeSshHostKeys::store([2], $fp, [hkLine($ed, $key)]);
        };
        $r = hkConnect();
        $t->check(
            'a report during the first sign-in saves no key, and ' . ($isRight ? 'the right server stays' : 'another server is refused') . ': ' . $r[4],
            hkLine($ed, $key) === $reported(2) && !in_array(hkShown($ed, 'a'), $rows(), true)
                && ($isRight ? $in($r) : false === $r[0] && 'hostkey' === $r[3] && false !== strpos($r[4], $notReported) && !$r[5]->isOpen())
        );
    }
    // Another request holds the row, as store() does until its end.
    $db = FogTestHarness::getStatic('FOGBase', 'DB');
    $db->link()->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $clear();
    $addNode(1, '10.9.0.1');
    $GLOBALS['hk']['during'] = static function () use ($pdo): void {
        $pdo->beginTransaction();
        $pdo->query('SELECT * FROM `nodeIdentities` WHERE `niNodeID` = 1 FOR UPDATE')->fetchAll();
    };
    $r = hkConnect();
    $pdo->rollBack();
    $t->check('the first contact waits for it, and is refused when it cannot get the lock', false === $r[0] && false !== strpos($r[4], $unchecked) && [] === $rows());
    hkConnect();
    $pdo->beginTransaction();
    $pdo->query('SELECT * FROM `nodeIdentities` WHERE `niNodeID` = 1 FOR UPDATE')->fetchAll();
    $isRefused = false;
    try {
        NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'b')]);
    } catch (\PDOException $e) {
        $isRefused = 1205 === (int)$e->errorInfo[1];
    }
    $pdo->rollBack();
    $t->check('a report takes the lock before it compares the keys', $isRefused && 0 === $waiting());
    $db->link()->exec('SET SESSION innodb_lock_wait_timeout = 50');
    // The caller has a transaction that read the tables before the report.
    $clear();
    $addNode(1, '10.9.0.1');
    $GLOBALS['hk']['during'] = static function () use ($set, $ed): void {
        $set->execute([hkLine($ed, 'b'), 1]);
    };
    $r = [];
    try {
        $db->transaction(static function () use (&$r): void {
            $r = hkConnect();
        });
    } catch (\PDOException $e) {
        // MariaDB 11.8 ends the whole transaction with error 1020 when a row
        // changed since its first read. The caller must hear of that.
        $t->check('only a lost transaction stops the caller: ' . $e->getMessage(), !$db->hasActiveTransaction());
    }
    $t->check('a caller with an old view of the tables is refused too', false === $r[0] && false !== strpos($r[4], $unchecked) && [] === $rows());
    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $set->execute([null, 1]);
    $db->link()->beginTransaction();
    $r = hkConnect();
    $isStored = NodeSshHostKeys::store([1], $fp, [hkLine($ed, 'a')]);
    $db->link()->rollBack();
    $t->check(
        'a first contact and a report in the transaction of a caller work, and do not commit it',
        $in($r) && $isStored && [] === $rows() && null === $reported()
    );

    // ---- the approval of another node key ---------------------------------------------
    $pending = str_repeat('b', 64);
    $waits = static function (int $id = 1) use ($pdo, $pending): void {
        $pdo->exec("UPDATE `nodeIdentities` SET `niPendingKey` = 'k2', `niPendingFingerprint` = '$pending' WHERE `niNodeID` = $id");
    };
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    $waits();
    hkServer([$ed => 'b']);
    hkConnect();
    $t->check('a wrong approval keeps the offer', false === NodeIdentity::approvePending(1, $fp) && [1 => 'offer'] === $rows());
    $t->check(
        'the approval for a rebuilt node takes its offer away, so it is not refused',
        true === NodeIdentity::approvePending(1, $pending) && null === $reported() && [] === $rows() && $in(hkConnect())
    );
    $waits();
    $t->check(
        'without reported keys the approval keeps the remembered key',
        true === NodeIdentity::approvePending(1, $pending) && [1 => hkShown($ed, 'b')] === $rows()
    );
    hkServer([$ed => 'c']);
    $t->check('which still refuses another one', $out(hkConnect(), $changed));

    // Who may approve.
    $approve = 'id="approve-report-key"';
    $reportRow = static function (): string {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $html = (string)strstr(efdRender(HkPage::class, 'storagenode'), 'id="reportKeyState"');
        return substr($html, 0, (int)strpos($html, 'sshHostKeyState'));
    };
    $isPending = static function () use ($pdo): bool {
        return 'k2' === $pdo->query('SELECT `niPendingKey` FROM `nodeIdentities` WHERE `niNodeID` = 1')->fetchColumn();
    };
    $edits = ['storagenode.view', 'storagenode.edit'];
    $clear();
    $addNode(1, '10.9.0.1', hkLine($ed, 'a'));
    hkServer([$ed => 'b']);
    hkConnect();
    hkAccept(hkShown($ed, 'b'));
    $waits();
    hkSignIn($edits);
    $html = $reportRow();
    $t->check(
        'with reported keys, a user without full access sees who can approve, and no button',
        false === strpos($html, $approve) && false !== strpos($html, 'A user with full access can approve this key.')
    );
    $t->check(
        'and the approval of that user is refused and changes nothing',
        403 === hkPost('approvekey', $pending) && $isPending() && hkLine($ed, 'a') === $reported() && [1 => hkShown($ed, 'b')] === $rows()
    );
    hkSignIn(null);
    $t->check(
        'a user with full access gets the button, and approves',
        false !== strpos($reportRow(), $approve) && 202 === hkPost('approvekey', $pending)
            && !$isPending() && null === $reported() && [] === $rows()
    );
    $waits();
    hkSignIn($edits);
    $html = $reportRow();
    $t->check(
        'without reported keys, storagenode.edit is enough',
        false !== strpos($html, $approve) && false === strpos($html, 'full access') && 202 === hkPost('approvekey', $pending) && !$isPending()
    );
    $waits();
    $reportRow();
    $set->execute([hkLine($ed, 'a'), 1]);
    $t->check('but not when the report came after the page', 403 === hkPost('approvekey', $pending) && $isPending());
    hkSignIn(null);

    // A rebuilt machine with two records, approved one after the other.
    $clear();
    foreach ([1, 2] as $id) {
        $addNode($id, '10.9.0.1', hkLine($ed, 'a'));
        $waits($id);
    }
    hkServer([$ed => 'b']);
    hkConnect();
    $isFirst = NodeIdentity::approvePending(1, $pending);
    $t->check(
        'between two approvals the machine is refused, and only the record that still has reported keys gets the offer',
        $isFirst && $out(hkConnect(), $notReported) && [2 => 'offer'] === $rows()
    );
    $t->check('after both it signs in', NodeIdentity::approvePending(2, $pending) && $in(hkConnect()));

    // ---- the port ------------------------------------------------------------------------
    $clear();
    $addNode(1, '10.9.0.1');
    $addNode(2, '10.9.0.1');
    $pdo->exec('UPDATE `nfsGroupMembers` SET `ngmSshPort` = 2222 WHERE `ngmID` = 2');
    hkServer([$ed => 'a']);
    $first = $in(hkConnect());
    hkServer([$ed => 'b']);
    $t->check('two servers on two ports of one address both sign in', $first && $in(hkConnect('10.9.0.1', true, 2222)));
    $t->check(
        'each has a row, written as in known_hosts',
        ['1 10.9.0.1', '2 [10.9.0.1]:2222'] === $pdo->query("SELECT CONCAT(`nskNodeID`, ' ', `nskAddress`) FROM `nodeSshKnownKeys` ORDER BY `nskNodeID`")->fetchAll(\PDO::FETCH_COLUMN)
    );
    $t->check('the key of one port does not count for the other', $out(hkConnect(), $changed));
    hkServer([$ed => 'a']);
    $t->check('in both directions', $out(hkConnect('10.9.0.1', true, 2222), '[10.9.0.1]:2222 has changed'));
    $pdo->exec('DELETE FROM `nodeSshKnownKeys`');
    $set->execute([hkLine($ed, 'r'), 1]);
    $t->check('a record with this port counts alone', $in(hkConnect('10.9.0.1', true, 2222)));
    $t->check('reported keys count for a port that no record has', $out(hkConnect('10.9.0.1', true, 2200), $notReported));
    $t->check('and the page of the node shows that offer too', false !== strpos(hkRow(), '[10.9.0.1]:2200'));

    // ---- on a storage node ---------------------------------------------------------------
    $clear();
    $addNode(1, '10.9.0.1');
    $etc = (string)tempnam(sys_get_temp_dir(), 'fog-hk-');
    unlink($etc);
    mkdir($etc, 0700) || exit(1);
    register_shutdown_function(static function () use ($etc): void {
        exec('rm -rf ' . escapeshellarg($etc));
    });
    touch($etc . '/ssh_host_ed25519_key');
    file_put_contents($etc . '/ssh_host_ed25519_key.pub', hkLine($ed, 'own') . " root@node\n");
    $GLOBALS['hk']['etcSsh'] = $etc;
    // A node has none of these tables: at() refuses when it reads one.
    foreach (['nodeSshKnownKeys', 'nodeIdentities', 'nodeAddresses'] as $table) {
        $pdo->exec("ALTER TABLE `$table` RENAME TO `{$table}Away`");
    }
    \FOG\Service\NodeWrites::useForTest(null, true);
    $isOther = 'it is another machine, and a storage node signs in only to itself.';
    hkServer([$ed => 'z']);
    foreach (['127.0.0.1', '::1', '[::1]'] as $host) {
        $t->check("a node signs in at its own address $host", $in(hkConnect($host)));
    }
    // ssh2 can get another address for the name than the test of the name got.
    $t->check('a name is checked, also one of this machine', $out(hkConnect('localhost'), $isOther));
    $r = hkConnect();
    $t->check('at another address it does not sign in to another machine: ' . $r[4], $out($r, $isOther) && false === strpos($r[4], 'accept'));
    $t->check('also without autologin', $out(hkConnect('10.9.0.1', false), $isOther));
    hkServer([$ed => 'own', $ec => 'z']);
    $t->check('but it does to itself, by its own key', $in(hkConnect('10.9.0.1', true, 2222)));
    $t->check('also when its address is a name', $in(hkConnect('localhost')));
    $GLOBALS['hk']['etcSsh'] = '/nonexistent';
    $t->check('without a readable own key it does not', $out(hkConnect(), $isOther));
    foreach (['nodeSshKnownKeys', 'nodeIdentities', 'nodeAddresses'] as $table) {
        $pdo->exec("ALTER TABLE `{$table}Away` RENAME TO `$table`");
    }
    // A write that fails only goes to the log. So the tables are there now, and
    // the server counts the write statements.
    $before = $writes();
    $refused = $out(hkConnect(), $isOther);
    $GLOBALS['hk']['etcSsh'] = $etc;
    $sent = $refused && $in(hkConnect()) ? $writes() - $before : -1;
    $t->check("a refusal and a sign-in on a node send no write statement: $sent", 0 === $sent);
    \FOG\Service\NodeWrites::useForTest();
    $set->execute([hkLine($ed, 'r'), 1]);

    // ---- what a person sees ---------------------------------------------------------------
    $r = hkConnect();
    $t->check('failureText() gives the refusal', $out($r, $notReported) && $r[4] === $r[5]->failureText('other'));
    hkServer([]);
    $r = hkConnect();
    $t->check('and the text of the caller for another failure', 'connect' === $r[3] && 'other' === $r[5]->failureText('other'));
    hkServer([$ed => 'r']);
    $t->check('a new connect() forgets the refusal', false !== $r[5]->connect('10.9.0.1', 22) && 'other' === $r[5]->failureText('other'));

    $web = dirname(__DIR__) . '/packages/web/';
    $shown = 0;
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web . 'src', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $code = 'php' === $file->getExtension() && 'FOGFTP.php' !== $file->getFilename() ? (string)file_get_contents((string)$file) : '';
        // Each block that runs when a sign-in failed, up to its own brace.
        preg_match_all(
            '/^( *)if \([^\n]*!(?:(?:self::\$FOGSSH|\$ssh|\$this)->connect\(|[^\n]*->sftpConnect\(|self::_connect(?:Sftp)?\(|\$this->_openSession\(|\$open\))[^\n]*\{\n(.*?)^\1\}/ms',
            $code,
            $blocks
        );
        foreach ($blocks[2] as $block) {
            if (1 === preg_match('/throw |outall\(|_log\(|_outcome\(/', $block)) {
                $shown++;
                $t->check($file->getFilename() . ' shows the refusal of a failed sign-in', false !== strpos($block, 'failureText('));
            }
        }
    }
    // FOGPage 2, Snapin 4, FOGItemScanner 2, and one in each of 11 other files.
    $t->check("the search finds each caller: $shown", 19 === $shown);

    // ---- who else could write the table -----------------------------------------
    $named = trim((string)shell_exec('grep -rl nodeSshKnownKeys ' . escapeshellarg($web . 'src') . ' ' . escapeshellarg($web . 'service') . ' ' . escapeshellarg($web . 'lib')));
    $t->check("only SshKnownKeys names the table: $named", $web . 'src/Net/SshKnownKeys.php' === $named);

    $t->finish();
}
