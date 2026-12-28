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
 *  - the page says which case it is, and accepts only the key that it showed.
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
        $hash = $flags & \SSH2_FINGERPRINT_SHA256 ? 'sha256' : 'sha1';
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
    ];
    // ssherror() reads error_get_last() after a failed connect.
    set_error_handler(static function (): bool {
        return true;
    });

    $database =(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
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
    function hkConnect(string $host = '10.9.0.1', bool $autologin = true): array
    {
        $GLOBALS['hk']['logins'] = 0;
        $GLOBALS['hk']['passwords'] = [];
        $ssh = new HkSsh();
        $ssh->__set('username', 'u');
        $ssh->__set('password', 'the-password');
        $ok = false !== $ssh->connect($host, 22, $autologin);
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
    $notReported = 'is not the one that this node reported';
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
    // node => fingerprint as the page shows it.
    $rows = static function () use ($pdo): array {
        $rows = [];
        foreach ($pdo->query('SELECT * FROM `nodeSshKnownKeys` ORDER BY `nskNodeID`, `nskID`') as $row) {
            $rows[(int)$row['nskNodeID']] = SshKnownKeys::shown($row['nskAlgo'], $row['nskFingerprint']);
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
        $step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4094-ssh-known-keys.php';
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
    $t->check('nothing is remembered for a node that reports', [] === $rows());
    $GLOBALS['hk']['old'] = true;
    $t->check('an ssh2 without SHA-256 refuses it by SHA-1', $out(hkConnect(), $notReported));
    hkServer([$ed => 'a']);
    $t->check('and signs in to the right one', $in(hkConnect()));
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
    $t->check('an address of no node signs in as before', $in(hkConnect('10.9.9.9')) && [] === $rows());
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
        'a reported key deletes the remembered ones',
        NodeSshHostKeys::store([1], str_repeat('a', 64), [hkLine($ed, 'm')]) && [] === $rows() && $in(hkConnect('10.9.0.7'))
    );
    hkServer([$ed => 'n']);
    $t->check('and it is the only one that counts', $out(hkConnect('10.9.0.7'), $notReported));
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
    /** Posts a key to the button; returns the status. */
    function hkAccept(string $key, string $class = HkPage::class): int
    {
        efdRequest('storagenode', '', ['key' => $key]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            (new $class())->accepthostkeyPost();
        } catch (EfdSent $sent) {
            return (int)$sent->status;
        } catch (\RuntimeException $e) {
            return 'CSRF' === $e->getMessage() ? -1 : -2;
        }
        return 0;
    }
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
    $has = static function (string $state): bool {
        return 0 === strpos(hkRow(), 'id="sshHostKeyState" data-state="' . $state . '"');
    };
    $button = 'accept-ssh-host-key';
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

    // ---- two servers behind one address -----------------------------------------
    $clear();
    $addNode(1, '10.9.0.1');
    $addNode(2, '10.9.0.1');
    hkServer([$ed => 'a']);
    hkConnect();
    hkServer([$ed => 'b']);
    $t->check('the second server is refused at first', $out(hkConnect(), $changed));
    $t->check('one accept on the page of its node', 202 === hkAccept(hkShown($ed, 'b')));
    $second = $in(hkConnect());
    hkServer([$ed => 'a']);
    $t->check('and both servers work', $second && $in(hkConnect()));

    // ---- who else could write the table -----------------------------------------
    $web = dirname(__DIR__) . '/packages/web/';
    $named = trim((string)shell_exec('grep -rl nodeSshKnownKeys ' . escapeshellarg($web . 'src') . ' ' . escapeshellarg($web . 'service') . ' ' . escapeshellarg($web . 'lib')));
    $t->check("only SshKnownKeys names the table: $named", $web . 'src/Net/SshKnownKeys.php' === $named);

    $t->finish();
}
