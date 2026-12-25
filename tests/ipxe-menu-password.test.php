<?php
/**
 * Passwords on iPXE menu items (#2254).
 *
 * Two halves:
 *
 *  - The store. The REAL PxeMenuPassword runs against a fake database. set()
 *    stores a hash and never the password, and audits. verifyPath() answers
 *    locked before it looks at any password, treats a blank as not counted,
 *    counts ONE failure for a request however many passwords were wrong, and
 *    counts under its own keys, so wrong menu passwords never pause PIN entry
 *    and wrong PINs never pause menu passwords.
 *  - The boot menu. IpxeBootMenu is run by the boot-menu renderer, one child
 *    process per scenario, against a PxeMenuPassword stand-in that gives the
 *    same answers. A protected item is a stub at every level and its params
 *    never reach a menu. A nested stub posts the password of every protected
 *    item on its path. The server refuses a request that skips a level, a
 *    hidden ancestor before any password is read, an unprotected leaf, and
 *    every password posted over plain HTTP.
 *
 * Usage: php tests/ipxe-menu-password.test.php [path/to/IpxeBootMenu.php]
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = $argv[1] ?? $root . '/packages/web/src/Boot/IpxeBootMenu.php';

FogTestHarness::boot('ipxe-menu-password');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

use FOG\Items\BootPin;
use FOG\Items\PxeMenuPassword;

/*
 * The store half.
 */
/**
 * The fake tables, in memory.
 */
class MenuPwWorld
{
    /** @var array menu id => the stored hash */
    public $hashes = [];
    /** @var string|null when set, the hash read's fetch() fails with it */
    public $hashFetchError = null;
    /** @var array bpfKey => ['count' => int, 'until' => ?string] */
    public $fails = [];
    /** @var array the bound values of each audit row */
    public $audit = [];
    /** @var array every INSERT into pxeMenuPasswords, bound values */
    public $inserts = [];
    /** @var int the DELETEs from pxeMenuPasswords */
    public $deletes = 0;
    /** @var array the statements, in order, by kind */
    public $kinds = [];
    /** @var array the keys of each failure write, in order */
    public $failureKeys = [];
    /** @var bool whether a refusal may follow a read of the login */
    public $authMayRead = false;
    /** @var bool whether the clone's hash copy fails */
    public $copyFails = false;

    /**
     * Sets one property. A method, so a static analyzer does not narrow the
     * property to the literal and then call every later read a constant.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}
$world = new MenuPwWorld();
$db->responder = function ($sql, $p) use ($world, $db) {
    $p = (array)$p;
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $world->audit[] = $p;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpfKey` FROM `bootPinFailures`')) {
        $world->kinds[] = 'lockread';
        $r = $world->fails[$p[':key']] ?? null;
        return $r && null !== $r['until'] && $r['until'] > $p[':now']
            ? ['bpfKey' => $p[':key']]
            : [];
    }
    if (0 === strpos($sql, 'INSERT INTO `bootPinFailures`')
        && false !== strpos($sql, 'ON DUPLICATE KEY UPDATE')
    ) {
        $world->kinds[] = 'failure';
        $world->failureKeys[] = $p[':key'];
        $r = $world->fails[$p[':key']] ?? ['count' => 0, 'until' => null];
        $r['count']++;
        if ($r['count'] >= $p[':limit']) {
            $r['until'] = $p[':until'];
        }
        $world->fails[$p[':key']] = $r;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `pmpMenuID` FROM `pxeMenuPasswords`')
        && false === strpos($sql, 'WHERE')
    ) {
        $rows = [];
        foreach (array_keys($world->hashes) as $id) {
            $rows[] = ['pmpMenuID' => $id];
        }
        return $rows;
    }
    if (0 === strpos($sql, 'SELECT `pmpMenuID`,`pmpHash` FROM `pxeMenuPasswords`')) {
        $world->kinds[] = 'hashread';
        if (null !== $world->hashFetchError) {
            $db->fetchError = $world->hashFetchError;
        }
        $rows = [];
        foreach ($p as $id) {
            if (isset($world->hashes[$id])) {
                $rows[] = ['pmpMenuID' => $id, 'pmpHash' => $world->hashes[$id]];
            }
        }
        return $rows;
    }
    // Clone's copy: INSERT ... SELECT the original's hash.
    if (0 === strpos($sql, 'INSERT INTO `pxeMenuPasswords`')
        && false !== strpos($sql, 'SELECT')
    ) {
        $world->inserts[] = ['sql' => $sql, 'p' => $p];
        if ($world->copyFails) {
            $db->error = 'copy failed';
            return [];
        }
        $db->affected = 0;
        if (isset($world->hashes[$p[':from']])) {
            $world->hashes[$p[':to']] = $world->hashes[$p[':from']];
            $db->affected = 1;
        }
        return [];
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenuPasswords`')) {
        $world->inserts[] = ['sql' => $sql, 'p' => $p];
        $world->hashes[$p[':menu']] = $p[':hash'];
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM `pxeMenuPasswords`')) {
        $world->deletes++;
        unset($world->hashes[$p[':menu']]);
        return [];
    }
    return null;
};
$auditTypes = function () use ($world) {
    $types = [];
    foreach ($world->audit as $row) {
        foreach ($row as $v) {
            if (is_string($v) && 0 === strpos($v, 'ipxemenu.')) {
                $types[] = $v;
            }
        }
    }
    return $types;
};
/**
 * Forgets the counters and the audit rows, keeping the stored hashes.
 *
 * @return void
 */
$reset = function () use ($world) {
    $world->setField('fails', []);
    $world->setField('audit', []);
    $world->setField('kinds', []);
    $world->setField('failureKeys', []);
};

// set(): a hash, never the password.
$t->check('set(): an empty password is refused',
    false === PxeMenuPassword::set(5, '', 3) && !count($world->inserts));
$t->check('set(): a password over 72 bytes is refused',
    false === PxeMenuPassword::set(5, str_repeat('x', 73), 3)
    && !count($world->inserts));
$t->check('set(): item 0 is refused',
    false === PxeMenuPassword::set(0, 'pw', 3));
$t->check('set(): a password of exactly 72 bytes is kept',
    true === PxeMenuPassword::set(8, str_repeat('y', 72), 3));
$world->setField('inserts', []);
$world->setField('audit', []);
$password = ' pa ss\'word "1" ';
$t->check('set(): stores', true === PxeMenuPassword::set(5, $password, 3));
$sent = $world->inserts[0]['p'] ?? [];
$t->check('set(): the stored value is a password_hash of it, edge spaces kept',
    isset($sent[':hash']) && password_verify($password, $sent[':hash'])
    && !password_verify(trim($password), $sent[':hash']));
$leak = false;
foreach ($world->inserts as $ins) {
    foreach ($ins['p'] as $v) {
        if ($v === $password) {
            $leak = true;
        }
    }
    if (false !== strpos($ins['sql'], 'pa ss')) {
        $leak = true;
    }
}
$t->check('set(): the password itself is in no bound value and not in the SQL',
    !$leak);
$t->check('set(): replaces with ON DUPLICATE KEY UPDATE, not a second row',
    false !== strpos($world->inserts[0]['sql'], 'ON DUPLICATE KEY UPDATE'));
$t->check('set(): audits ipxemenu.password.set, without the password',
    ['ipxemenu.password.set'] === $auditTypes()
    && !array_filter($world->audit[0], function ($v) {
        return is_string($v) && false !== strpos($v, 'pa ss');
    }));
$t->check('set(): the audit row names the item and the permission',
    in_array('pxemenuoptions', $world->audit[0], true)
    && in_array('ipxe.edit', $world->audit[0], true)
    && in_array(5, $world->audit[0], true));

// has() and protectedIds().
$world->setField('hashes', [5 => 'h5', 9 => 'h9']);
$t->check('protectedIds(): every protected item, as ints',
    [5, 9] === PxeMenuPassword::protectedIds());
$t->check('has(): true and false',
    true === PxeMenuPassword::has(9) && false === PxeMenuPassword::has(6));
// A failed read is not "no passwords". Only a missing table (1146, the schema
// step has not run) is.
$db->error = 'server has gone away';
$db->errorCode = 2006;
$t->check('protectedIds(): a failed read answers null, not an empty list',
    null === PxeMenuPassword::protectedIds());
$t->check('has(): a failed read fails closed',
    true === PxeMenuPassword::has(6));
$db->errorCode = 1054;
$t->check('protectedIds(): any other error answers null too',
    null === PxeMenuPassword::protectedIds());
$db->errorCode = PxeMenuPassword::TABLE_MISSING;
$t->check('protectedIds(): a missing table is no passwords',
    [] === PxeMenuPassword::protectedIds());
$db->error = false;
$db->errorCode = false;
$t->check('protectedIds(): and reads again once the error is gone',
    [5, 9] === PxeMenuPassword::protectedIds());

// copy(): Clone gives the copy the original's hash (#2254).
$world->setField('audit', []);
$world->setField('inserts', []);
$t->check('copy(): copies the stored hash to the new item',
    true === PxeMenuPassword::copy(5, 40, 3)
    && ($world->hashes[40] ?? null) === $world->hashes[5]);
$t->check('copy(): the password is never needed, only the stored hash moves',
    1 === count($world->inserts)
    && !isset($world->inserts[0]['p'][':hash']));
$t->check('copy(): audits ipxemenu.password.set on the new item',
    ['ipxemenu.password.set'] === $auditTypes()
    && in_array(40, $world->audit[0], true));
$world->setField('audit', []);
$t->check('copy(): an original with no password leaves the copy open, unaudited',
    true === PxeMenuPassword::copy(77, 41, 3) && !isset($world->hashes[41])
    && [] === $auditTypes());
$t->check('copy(): an id below 1 is refused',
    false === PxeMenuPassword::copy(0, 42, 3)
    && false === PxeMenuPassword::copy(5, 0, 3));
$world->setField('copyFails', true);
$t->check('copy(): a failed write is false, so Clone removes the copy',
    false === PxeMenuPassword::copy(5, 43, 3) && !isset($world->hashes[43]));
$world->setField('copyFails', false);
$db->error = false;
unset($world->hashes[40]);

// clear().
$world->setField('audit', []);
$t->check('clear(): removes the row', true === PxeMenuPassword::clear(9)
    && 1 === $world->deletes && [5] === PxeMenuPassword::protectedIds());
$t->check('clear(): audits ipxemenu.password.cleared',
    ['ipxemenu.password.cleared'] === $auditTypes());
$world->setField('audit', []);
$t->check('clear(): an item with no password is clear, and nothing is written',
    true === PxeMenuPassword::clear(9) && 1 === $world->deletes
    && [] === $world->audit);

// The keys.
$keys = PxeMenuPassword::lockKeys('10.0.0.5', 'AA:BB:CC:DD:EE:01');
$t->check('lockKeys(): the PIN keys, each prefixed menupw:',
    ['menupw:ip:10.0.0.5', 'menupw:mac:aa:bb:cc:dd:ee:01', 'menupw:all']
    === array_keys($keys)
    && !array_intersect(
        array_keys($keys),
        array_keys(BootPin::lockKeys('10.0.0.5', 'AA:BB:CC:DD:EE:01'))
    ));
$t->check('lockKeys(): the PIN limits',
    [BootPin::LOCK_LIMIT, BootPin::LOCK_LIMIT, BootPin::GLOBAL_LIMIT]
    === array_values($keys));
$longest = PxeMenuPassword::lockKeys(str_repeat('f', 45), 'AA:BB:CC:DD:EE:01');
$t->check('lockKeys(): the longest key fits bpfKey varchar(80)',
    max(array_map('strlen', array_keys($longest))) <= 80);

// verifyPath().
$world->setField('hashes', [
    5 => password_hash('five', PASSWORD_DEFAULT),
    9 => password_hash('nine', PASSWORD_DEFAULT),
]);
$verify = function (array $ids, array $pw, $ip = '10.0.0.5') {
    return PxeMenuPassword::verifyPath($ids, $pw, $ip, 'aa:bb:cc:dd:ee:01');
};
$reset();
$t->check('verifyPath(): every password right is ok and counts nothing',
    'ok' === $verify([5, 9], [5 => 'five', 9 => 'nine'])['result']
    && [] === $world->failureKeys);
$t->check('verifyPath(): a missing password is empty and counts nothing',
    'empty' === $verify([5, 9], [5 => 'five'])['result']
    && 'empty' === $verify([5], [5 => ''])['result']
    && 'empty' === $verify([5], [5 => ['x']])['result']
    && [] === $world->failureKeys);
$t->check('verifyPath(): a blank wins over a wrong one and counts nothing',
    'empty' === $verify([5, 9], [5 => 'nope', 9 => ''])['result']
    && [] === $world->failureKeys);
$t->check('verifyPath(): a password is checked exactly, not trimmed',
    'wrong' === $verify([5], [5 => ' five'])['result']);
$reset();
$verify([5, 9], [5 => 'wrong', 9 => 'wrong']);
$t->check('verifyPath(): two wrong passwords count ONE failure per key',
    ['menupw:ip:10.0.0.5', 'menupw:mac:aa:bb:cc:dd:ee:01', 'menupw:all']
    === $world->failureKeys);
$reset();
$t->check('verifyPath(): one wrong of two is wrong, counted once',
    'wrong' === $verify([5, 9], [5 => 'five', 9 => 'nope'])['result']
    && 3 === count($world->failureKeys));
// A read that fails in fetch(), after query() answered, leaves get() empty.
// Every item would then look "removed since drawn" and open. Only the hash
// read fails here: a lockout read that fails answers locked, before this
// read is reached (see the next check).
$reset();
$world->hashFetchError = 'server has gone away';
$fetchFailed = $verify([5, 9], [5 => 'anything', 9 => 'at all']);
$world->hashFetchError = null;
$db->fetchError = false;
$db->error = false;
$t->check('verifyPath(): a failed fetch refuses, and counts nothing',
    'wrong' === $fetchFailed['result'] && [] === $world->failureKeys);
$t->check('verifyPath(): and reads again once the fetch works',
    'ok' === $verify([5, 9], [5 => 'five', 9 => 'nine'])['result']);
// The lockout read failing must not read as "not locked": that would be
// unlimited guesses for as long as the table cannot be read.
$reset();
$db->fetchError = 'server has gone away';
$lockFailed = $verify([5, 9], [5 => 'five', 9 => 'nine']);
$db->fetchError = false;
$db->error = false;
$t->check('verifyPath(): a failed lockout read answers locked, even to a right password, and counts nothing',
    'locked' === $lockFailed['result'] && [] === $world->failureKeys);
$t->check('verifyPath(): no PIN key was written',
    !array_filter($world->failureKeys, function ($k) {
        return 0 !== strpos($k, 'menupw:');
    }));

// Separate counts from the PIN lockout.
$reset();
for ($i = 0; $i < BootPin::LOCK_LIMIT; $i++) {
    $verify([5], [5 => 'nope'], '10.0.0.9');
}
$now = date('Y-m-d H:i:s');
$t->check('lockout: five wrong passwords lock the menupw: address key',
    BootPin::isLocked('menupw:ip:10.0.0.9', $now));
$t->check('lockout: and do not lock the PIN key for the same address',
    !BootPin::isLocked('ip:10.0.0.9', $now)
    && !BootPin::isLocked('all', $now));
$answer = $verify([5], [5 => 'five'], '10.0.0.9');
$t->check('lockout: a locked key answers locked, naming the key, '
    . 'even for the right password',
    'locked' === $answer['result'] && 'menupw:ip:10.0.0.9' === $answer['key']);
$reset();
$world->setField('fails', [
    'menupw:ip:10.0.0.9' => ['count' => 5, 'until' => '2099-01-01 00:00:00'],
]);
$answer = $verify([5], [5 => 'five'], '10.0.0.9');
$t->check('lockout: locked is answered before any password is looked at',
    'locked' === $answer['result']
    && !in_array('hashread', $world->kinds, true)
    && [] === $world->failureKeys);
// The other direction: a locked PIN key does not pause menu passwords.
$reset();
$world->setField('fails', [
    'ip:10.0.0.7' => ['count' => 5, 'until' => '2099-01-01 00:00:00'],
    'all' => ['count' => 50, 'until' => '2099-01-01 00:00:00'],
]);
$t->check('lockout: wrong PINs lock no menu password',
    'ok' === $verify([5], [5 => 'five'], '10.0.0.7')['result']);
$t->check('lockout: the server-wide menu key locks everyone',
    (function () use ($world, $verify) {
        $world->setField('fails', [
            'menupw:all' => ['count' => 50, 'until' => '2099-01-01 00:00:00'],
        ]);
        return 'locked' === $verify([5], [5 => 'five'], '10.9.9.9')['result'];
    })());
$world->setField('fails', []);

// The hash is read by this class alone and is not a REST class.
$sources = [];
$it = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator(
        $root . '/packages/web',
        \FilesystemIterator::SKIP_DOTS
    )
);
foreach ($it as $file) {
    $path = (string)$file;
    if (substr($path, -4) === '.php'
        && false !== strpos((string)file_get_contents($path), 'pmpHash')
    ) {
        $sources[] = str_replace($root . '/packages/web/', '', $path);
    }
}
sort($sources);
$t->check('the hash column is named only by the store, the schema steps, the '
    . 'manifest and the Recently Deleted snapshot',
    [
        'commons/schema-expected.php',
        // Copies the row in SQL (#3584), so PHP never holds the hash.
        'commons/schema-named/gh3584-retire-capone.php',
        'commons/schema.php',
        'src/Items/PxeMenuPassword.php',
        // Copies the hash into the snapshot of a deleted item and writes it
        // back on restore (#2445). Never returned to a caller or a page.
        'src/Items/RecycleBin.php',
    ] === $sources);
$route = fogRouteSource();
$t->check('PxeMenuPassword is not a REST class',
    false === stripos($route, 'pxemenupassword'));
$model = new \FOG\Items\PXEMenuOptions();
$fields = (new \ReflectionProperty($model, 'databaseFields'));
$fields->setAccessible(true);
$t->check('no pxemenuoptions field reads the password or its hash',
    !array_filter(array_keys($fields->getValue($model)), function ($k) {
        return false !== stripos($k, 'pass') || false !== stripos($k, 'hash');
    })
    && !array_filter(array_values($fields->getValue($model)), function ($c) {
        return 0 === strpos($c, 'pmp');
    }));

// The stand-in the boot menu half runs against must give the real answers.
$constants = function ($file) {
    $src = (string)file_get_contents($file);
    preg_match_all(
        "/const (OK|WRONG|LOCKED|BLANK) = '(\w+)';/",
        $src,
        $m
    );
    return array_combine($m[1], $m[2]);
};
$real = $constants($root . '/packages/web/src/Items/PxeMenuPassword.php');
$t->check('the harness stand-in uses the store\'s result names',
    4 === count($real)
    && $real === $constants($root . '/tests/lib/bootmenu-harness.php'));

/*
 * The boot menu half.
 */
/**
 * Renders one scenario and returns the script it printed, and what the menu
 * asked of the passwords.
 *
 * @param array $request  the request fields
 * @param array $opts     menuPasswords, menuLocked, httpproto and rows
 *
 * @return array the script, then the #menupw record
 */
$render = function (array $request, array $opts) use ($renderer, $classFile) {
    $scenario = [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios',
            'mac0' => 'aa:bb:cc:dd:ee:01'] + $request,
        'menuRows' => $opts['rows'],
        'menuPasswords' => $opts['pw'] ?? [],
        'menuLocked' => $opts['locked'] ?? false,
        'menuReadFails' => $opts['readFails'] ?? false,
        'httpproto' => $opts['proto'] ?? 'https',
        'reportMenuPw' => true,
    ] + (array)($opts['extra'] ?? []);
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = (string)shell_exec($cmd);
    $record = ['verify' => [], 'failures' => 0, 'audits' => []];
    if (preg_match('/^#menupw (.*)$/m', $out, $m)) {
        $record = json_decode($m[1], true);
    }
    return [$out, $record];
};
/**
 * The block of a label: from its line to the next label.
 *
 * @param string $out   the script
 * @param string $label the label, without the colon
 *
 * @return string
 */
$block = function ($out, $label) {
    $at = strpos($out, "\n:$label\n");
    if (false === $at) {
        return '';
    }
    $rest = substr($out, $at + 1);
    $next = strpos($rest, "\n:", 1);
    return false === $next ? $rest : substr($rest, 0, $next);
};
/**
 * The names the `item` lines of the last menu in a script list, in order.
 *
 * @param string $out the script
 *
 * @return string[]
 */
$itemsOf = function ($out) {
    $at = strrpos($out, "\n:MENU\n");
    $menu = false === $at ? $out : substr($out, $at);
    preg_match_all('/^item (?:--key \S+ )?([^-\s]\S*) /m', $menu, $m);
    return $m[1];
};
/**
 * The `param menupass...` lines of a block, in order.
 *
 * @param string $text the block
 *
 * @return string[]
 */
$passParams = function ($text) {
    preg_match_all('/^param menupass(\d+) \$\{mp\1\}$/m', $text, $m);
    return $m[1];
};

/*
 *   100 sub.a   submenu, protected "alpha"
 *     101 leaf.p   leaf, protected "beta"                   LEAF_BODY
 *     102 sub.c    submenu, no password
 *       103 leaf.d   leaf, no password                      D_BODY
 *       104 sub.e    submenu, protected "gamma"
 *         105 leaf.f   leaf, no password                    F_BODY
 *       106 leaf.q   leaf, protected "delta"                Q_BODY
 *   110 item.top  plain item                                TOP_BODY
 *   130 leaf.top  leaf at the top, protected "omega"        OMEGA_BODY
 *   120 sub.hid   submenu, regMenu 3 (debug only), protected "hid"
 *     121 sub.vis   submenu, visible                        under a hidden one
 *       122 leaf.z    leaf, protected "zed"                  Z_BODY
 *   140 sub.open  submenu, no password
 *     141 item.open  item                                   OPEN_BODY
 */
$rows = [
    ['id' => 100, 'name' => 'sub.a', 'description' => 'Tools', 'submenu' => 1],
    ['id' => 101, 'name' => 'leaf.p', 'parent' => 100, 'params' => 'echo LEAF_BODY'],
    ['id' => 102, 'name' => 'sub.c', 'parent' => 100, 'submenu' => 1,
        'description' => 'More tools'],
    ['id' => 103, 'name' => 'leaf.d', 'parent' => 102, 'params' => 'echo D_BODY'],
    ['id' => 104, 'name' => 'sub.e', 'parent' => 102, 'submenu' => 1],
    ['id' => 105, 'name' => 'leaf.f', 'parent' => 104, 'params' => 'echo F_BODY'],
    ['id' => 106, 'name' => 'leaf.q', 'parent' => 102, 'params' => 'echo Q_BODY'],
    ['id' => 110, 'name' => 'item.top', 'params' => 'echo TOP_BODY'],
    ['id' => 130, 'name' => 'leaf.top', 'params' => 'echo OMEGA_BODY'],
    ['id' => 120, 'name' => 'sub.hid', 'regMenu' => '3', 'submenu' => 1],
    ['id' => 121, 'name' => 'sub.vis', 'parent' => 120, 'submenu' => 1],
    ['id' => 122, 'name' => 'leaf.z', 'parent' => 121, 'params' => 'echo Z_BODY'],
    ['id' => 140, 'name' => 'sub.open', 'submenu' => 1],
    ['id' => 141, 'name' => 'item.open', 'parent' => 140, 'params' => 'echo OPEN_BODY'],
];
$pw = [100 => 'alpha', 101 => 'beta', 104 => 'gamma', 106 => 'delta',
    130 => 'omega', 120 => 'hid', 122 => 'zed'];
$base = ['rows' => $rows, 'pw' => $pw];
$notAvailable = 'That menu is not available.';

// The top menu.
list($top, $rec) = $render([], $base);
$stub = $block($top, 'sub.a');
$t->check('top menu: a protected submenu asks for the password and clears '
    . 'password and username at once, in that order',
    1 === preg_match(
        '/^:sub\.a\nlogin\nset mp100 \$\{password\}\nclear password\n'
        . 'clear username\nparams\n/',
        $stub
    ));
$t->check('top menu: its stub posts its id and its own password',
    false !== strpos($stub, "\nparam menuitem 100\n")
    && ['100'] === $passParams($stub)
    && 'goto bootme' === substr(rtrim($stub), -11));
$t->check('top menu: a protected leaf is a stub too, and its params are absent',
    false !== strpos($block($top, 'leaf.top'), "\nparam menuitem 130\n")
    && false === strpos($top, 'OMEGA_BODY'));
$t->check('top menu: a plain item keeps its params',
    false !== strpos($top, 'TOP_BODY'));
$t->check('top menu: no protected item\'s params, and no password, is in it',
    false === strpos($top, 'LEAF_BODY') && false === strpos($top, 'Q_BODY')
    && false === strpos($top, 'Z_BODY')
    && false === strpos($top, 'alpha') && false === strpos($top, 'beta')
    && false === strpos($top, '$2y$'));
$menuHead = substr($top, (int)strrpos($top, "\n:MENU\n"), 160);
$t->check('top menu: clears mp<id> of every protected item right after :MENU',
    1 === preg_match(
        '/^\n:MENU\n(clear mp\d+\n)+menu\n/',
        $menuHead
    ));
foreach (array_keys($pw) as $pid) {
    $t->check("top menu: clears mp$pid",
        false !== strpos($top, "\n:MENU\n") && 1 === preg_match(
            '/\n:MENU\n(clear mp\d+\n)*clear mp' . $pid . '\n/',
            $top
        ));
}
$t->check('top menu: asks the password store nothing',
    [] === $rec['verify'] && [] === $rec['audits']);
list($plainTop) = $render([], ['rows' => $rows]);
$t->check('top menu: with no password set it clears nothing and has no login',
    false === strpos($plainTop, 'clear mp')
    && false === strpos($plainTop, "\nlogin\n")
    && false === strpos($plainTop, 'menupass'));

// A submenu: stubs carry the passwords above them.
list($sub, $rec) = $render(
    ['menuitem' => '100', 'menupass100' => 'alpha'],
    $base
);
$t->check('submenu: right password draws it, direct items then Back',
    ['leaf.p', 'sub.c', 'fog.back'] === $itemsOf($sub)
    && false !== strpos($sub, "\n:MENU\nmenu Tools\n"));
$t->check('submenu: a protected leaf in it is a stub that posts the whole path, '
    . 'ancestor first',
    ['100', '101'] === $passParams($block($sub, 'leaf.p'))
    && false !== strpos($block($sub, 'leaf.p'), "\nset mp101 \${password}\n")
    && false === strpos($sub, 'LEAF_BODY'));
$t->check('submenu: an UNPROTECTED submenu under a protected one posts the '
    . 'protected password above it, or the server would refuse it',
    ['100'] === $passParams($block($sub, 'sub.c'))
    && false !== strpos($block($sub, 'sub.c'), "\nparam menuitem 102\n")
    && false === strpos($block($sub, 'sub.c'), 'login'));
$t->check('submenu: Back at the top level posts no password',
    [] === $passParams($block($sub, 'fog.back'))
    && false === strpos($block($sub, 'fog.back'), 'menuitem'));
$t->check('submenu: the password store is asked once, for the path, and the '
    . 'request is audited as unlocked once',
    [[[100], ['100' => 'alpha']]] === $rec['verify']
    && 1 === count($rec['audits'])
    && 'ipxemenu.unlocked' === $rec['audits'][0][0]
    && 100 === $rec['audits'][0][1]
    && 0 === $rec['failures']);
$t->check('submenu: the audit row says nothing of the password',
    false === strpos(json_encode($rec['audits']), 'alpha'));

// Two levels down, with a protected submenu above and a protected leaf in it.
list($nested, $rec) = $render(
    ['menuitem' => '102', 'menupass100' => 'alpha'],
    $base
);
$t->check('nested: lists its items then Back',
    ['leaf.d', 'sub.e', 'leaf.q', 'fog.back'] === $itemsOf($nested));
$t->check('nested: a protected leaf two levels deep posts every protected id '
    . 'on its path',
    ['100', '106'] === $passParams($block($nested, 'leaf.q'))
    && false !== strpos($block($nested, 'leaf.q'), "\nparam menuitem 106\n"));
$t->check('nested: a protected submenu in it posts the path too',
    ['100', '104'] === $passParams($block($nested, 'sub.e')));
$t->check('nested: Back asks for the parent, with the parent\'s password',
    false !== strpos($block($nested, 'fog.back'), "\nparam menuitem 100\n")
    && ['100'] === $passParams($block($nested, 'fog.back')));
$t->check('nested: an unprotected leaf keeps its params inline',
    false !== strpos($nested, 'D_BODY') && false === strpos($nested, 'Q_BODY'));

// A protected leaf: the right passwords return its script.
list($leaf, $rec) = $render(
    ['menuitem' => '101', 'menupass100' => 'alpha', 'menupass101' => 'beta'],
    $base
);
$t->check('leaf: right passwords return its script',
    false !== strpos($leaf, "\n:leaf.p\n") && false !== strpos($leaf, 'LEAF_BODY'));
$t->check('leaf: the response has :bootme and a :MENU that goes back to its '
    . 'submenu, with that submenu\'s password',
    false !== strpos($leaf, "\n:bootme\nchain -ar ")
    && false !== strpos($block($leaf, 'MENU'), "\nparam menuitem 100\n")
    && ['100'] === $passParams($block($leaf, 'MENU')));
$t->check('leaf: nothing of any menu is drawn',
    !in_array('fog.back', $itemsOf($leaf), true)
    && 1 !== preg_match('/^menu \S/m', $leaf));
$t->check('leaf: audited as unlocked once, nothing counted',
    1 === count($rec['audits']) && 'ipxemenu.unlocked' === $rec['audits'][0][0]
    && 101 === $rec['audits'][0][1] && 0 === $rec['failures']
    && [[[100, 101], ['100' => 'alpha', '101' => 'beta']]] === $rec['verify']);
list($topLeaf, $rec) = $render(
    ['menuitem' => '130', 'menupass130' => 'omega'],
    $base
);
$t->check('leaf at the top: its :MENU asks for the top menu',
    false !== strpos($topLeaf, 'OMEGA_BODY')
    && false === strpos($block($topLeaf, 'MENU'), 'menuitem')
    && false === strpos($block($topLeaf, 'MENU'), 'menupass'));
// The password is read exactly as sent.
list($edge) = $render(
    ['menuitem' => '130', 'menupass130' => ' om ega '],
    ['rows' => $rows, 'pw' => [130 => ' om ega ']]
);
$t->check('leaf: a password with edge spaces is read as sent',
    false !== strpos($edge, 'OMEGA_BODY'));

// Wrong, missing, locked.
list($wrong, $rec) = $render(
    ['menuitem' => '101', 'menupass100' => 'alpha', 'menupass101' => 'nope'],
    $base
);
$t->check('wrong: says so, and the script is not returned',
    false !== strpos($wrong, 'echo That password is not valid.')
    && false === strpos($wrong, 'LEAF_BODY'));
$t->check('wrong: one wrong password on a path of two counts once',
    1 === $rec['failures'] && [[[100, 101], ['100' => 'alpha', '101' => 'nope']]]
    === $rec['verify']);
$t->check('wrong: audited as ipxemenu.rejected, denied, once',
    1 === count($rec['audits'])
    && 'ipxemenu.rejected' === $rec['audits'][0][0]
    && 'denied' === $rec['audits'][0][3]['outcome']
    && 'ipxe-menu-password' === $rec['audits'][0][3]['authSource']
    && false === strpos(json_encode($rec['audits']), 'nope'));
$tail = substr($wrong, (int)strpos($wrong, 'sleep'));
$t->check('wrong: forgets every password on the path and starts again from '
    . 'the top menu, with no menuitem and no menupass',
    false !== strpos(
        $wrong,
        "echo That password is not valid.\nclear mp100\nclear mp101\nsleep 3\n"
    )
    && false === strpos($tail, 'menuitem')
    && [] === $passParams($tail)
    && false === strpos($tail, 'menupass'));
list($both, $rec) = $render(
    ['menuitem' => '101', 'menupass100' => 'x', 'menupass101' => 'y'],
    $base
);
$t->check('wrong: both wrong still counts once',
    1 === $rec['failures'] && 1 === count($rec['audits']));
list($skip, $rec) = $render(['menuitem' => '106', 'menupass106' => 'delta'], $base);
$t->check('skip a level: the right password of the leaf alone is refused',
    false !== strpos($skip, 'echo Enter the password.')
    && false === strpos($skip, 'Q_BODY') && 0 === $rec['failures']);
$t->check('skip a level: the store is asked for the whole server-side path',
    [[100, 106]] === array_column($rec['verify'], 0));
$t->check('skip a level: refused, audited, not counted',
    1 === count($rec['audits']) && 'ipxemenu.rejected' === $rec['audits'][0][0]);
list($skip2, $rec) = $render(
    ['menuitem' => '106', 'menupass100' => 'wrong', 'menupass106' => 'delta'],
    $base
);
$t->check('a wrong ancestor password refuses the leaf, counted once',
    false !== strpos($skip2, 'echo That password is not valid.')
    && false === strpos($skip2, 'Q_BODY') && 1 === $rec['failures']);
$tail2 = substr($skip2, (int)strpos($skip2, 'sleep'));
$t->check('a wrong ancestor password: exactly one failure, every password '
    . 'on the path forgotten, and no menupass or menuitem in the way back, '
    . 'so no level can count the stale one again',
    1 === $rec['failures'] && 1 === count($rec['verify'])
    && false !== strpos($skip2, "clear mp100\nclear mp106\nsleep 3\n")
    && false === strpos($tail2, 'menupass')
    && false === strpos($tail2, 'menuitem'));
list($ok2) = $render(
    ['menuitem' => '106', 'menupass100' => 'alpha', 'menupass106' => 'delta'],
    $base
);
$t->check('control: both right passwords open the same leaf',
    false !== strpos($ok2, 'Q_BODY'));
list($none, $rec) = $render(['menuitem' => '100'], $base);
$t->check('no password posted: asks for it, counts nothing',
    false !== strpos($none, 'echo Enter the password.') && 0 === $rec['failures']);
list($locked, $rec) = $render(
    ['menuitem' => '101', 'menupass100' => 'alpha', 'menupass101' => 'beta'],
    $base + ['locked' => true]
);
$t->check('locked: says so, and the right passwords are not honored',
    false !== strpos(
        $locked,
        'echo Too many wrong passwords. Wait a few minutes and try again.'
    ) && false === strpos($locked, 'LEAF_BODY'));
$t->check('locked: audited as rejected, with the key',
    1 === count($rec['audits'])
    && 'ipxemenu.rejected' === $rec['audits'][0][0]
    && false !== strpos($rec['audits'][0][2], 'locked out: menupw:all'));

// Visibility is checked before any password is read.
list($hid, $rec) = $render(
    ['menuitem' => '122', 'menupass120' => 'hid', 'menupass122' => 'zed'],
    $base
);
$t->check('hidden ancestor: a visible protected leaf under a hidden submenu '
    . 'is refused before any password is read',
    false !== strpos($hid, $notAvailable) && false === strpos($hid, 'Z_BODY')
    && [] === $rec['verify']);
$t->check('hidden ancestor: nothing is counted or audited',
    0 === $rec['failures'] && [] === $rec['audits']);
list($hid2, $rec) = $render(
    ['menuitem' => '120', 'menupass120' => 'hid'],
    $base
);
$t->check('hidden item: refused before any password is read',
    false !== strpos($hid2, $notAvailable) && [] === $rec['verify']
    && [] === $rec['audits']);
list($shown, $rec) = $render(
    ['menuitem' => '122', 'debug' => '1', 'menupass120' => 'hid',
        'menupass122' => 'zed'],
    $base
);
$t->check('control: with the hidden submenu shown, the same request opens '
    . 'the leaf',
    false !== strpos($shown, 'Z_BODY') && false === strpos($shown, $notAvailable));
list($open, $rec) = $render(['menuitem' => '103'], $base);
$t->check('an unprotected leaf is refused: it is inline in its menu',
    false !== strpos($open, $notAvailable) && false === strpos($open, 'D_BODY')
    && [] === $rec['verify']);

// A failed read of the passwords refuses; it never opens.
list($failTop, $rec) = $render([], $base + ['readFails' => true]);
$t->check('read fails: no script reaches the top menu, protected or not, '
    . 'and every item asks for a password',
    false === strpos($failTop, 'LEAF_BODY') && false === strpos($failTop, 'TOP_BODY')
    && false === strpos($failTop, 'OMEGA_BODY')
    && false !== strpos($block($failTop, 'item.top'), "\nlogin\n")
    && false !== strpos($block($failTop, 'leaf.top'), "\nlogin\n"));
list($failLeaf, $rec) = $render(
    ['menuitem' => '130', 'menupass130' => ''],
    $base + ['readFails' => true, 'pw' => []]
);
$t->check('read fails: a leaf with no password on record is asked for one, '
    . 'not served',
    false === strpos($failLeaf, 'OMEGA_BODY')
    && false !== strpos($failLeaf, 'echo Enter the password.'));
list($failOpen, $rec) = $render(
    ['menuitem' => '103'],
    $base + ['readFails' => true]
);
$t->check('read fails: an unprotected leaf is not served either',
    false === strpos($failOpen, 'D_BODY')
    && false !== strpos($failOpen, 'echo Enter the password.'));

// Plain HTTP.
list($httpTop, $rec) = $render([], $base + ['proto' => 'http']);
$httpStub = $block($httpTop, 'sub.a');
$t->check('HTTP: a protected stub does not prompt, and says why',
    false !== strpos(
        $httpStub,
        "echo This menu item needs HTTPS boot. Ask your FOG administrator.\n"
        . "sleep 5\ngoto MENU"
    )
    && false === strpos($httpStub, 'login')
    && false === strpos($httpStub, 'set mp')
    && false === strpos($httpStub, 'menupass')
    && false === strpos($httpStub, 'password'));
$t->check('HTTP: the leaf stub is the same',
    false !== strpos($block($httpTop, 'leaf.top'), 'needs HTTPS boot')
    && false === strpos($block($httpTop, 'leaf.top'), 'login'));
list($httpPost, $rec) = $render(
    ['menuitem' => '100', 'menupass100' => 'alpha'],
    $base + ['proto' => 'http']
);
$t->check('HTTP: a posted password is refused before it is looked at, with '
    . 'the same message',
    false !== strpos(
        $httpPost,
        'echo This menu item needs HTTPS boot. Ask your FOG administrator.'
    ) && [] === $rec['verify'] && 1 !== preg_match('/^menu \S/m', $httpPost));
$t->check('HTTP: audited as rejected with the reason, and not counted',
    1 === count($rec['audits'])
    && 'ipxemenu.rejected' === $rec['audits'][0][0]
    && false !== strpos($rec['audits'][0][2], 'not HTTPS')
    && 0 === $rec['failures']);
list($httpLeaf, $rec) = $render(
    ['menuitem' => '101', 'menupass100' => 'alpha', 'menupass101' => 'beta'],
    $base + ['proto' => 'http']
);
$t->check('HTTP: the right passwords do not open a leaf either',
    false === strpos($httpLeaf, 'LEAF_BODY') && [] === $rec['verify']);
list($httpOpen, $rec) = $render(['menuitem' => '140'], $base + ['proto' => 'http']);
$t->check('HTTP: a submenu with no password on its path still draws, and no '
    . 'password is asked of the store',
    ['item.open', 'fog.back'] === $itemsOf($httpOpen)
    && [] === $rec['verify'] && [] === $rec['audits']);

/*
 * The handler gates. A password on an item gates every server path that acts
 * on the item by name, not only its menu stub: a client can post qihost=1 and
 * the rest without ever drawing the item. The built-in rows are the fixture's
 * own: 4 fog.keyreg, 6 fog.deployimage, 7 fog.multijoin, 10 fog.debug,
 * 11 fog.advanced, 12 fog.advancedlogin, 14 fog.enrollsecureboot. The host is
 * registered, so the unregistered-host refusal is out of the way.
 */
$hostReg = ['host' => ['id' => 1, 'name' => 'testhost']];
$who = ['username' => 'menuuser', 'password' => 'x'];
$pinRows = [
    ['id' => 300, 'name' => 'fog.multijoinpin', 'regMenu' => '1'],
    ['id' => 301, 'name' => 'fog.deployimagepin', 'regMenu' => '1'],
];
// label => [request, protected id, the password, extra scenario fields]
$paths = [
    'qihost' => [$who + ['qihost' => '1'], 6, 'pw6', ['login' => true]],
    'sessionJoin' => [$who + ['sessionJoin' => '1'], 7, 'pw7', ['login' => true]],
    'keyreg' => [$who + ['keyreg' => '1'], 4, 'pw4', ['login' => true]],
    'debugAccess' => [$who + ['debugAccess' => '1'], 10, 'pw10',
        ['login' => true]],
    'advLog' => [$who + ['advLog' => '1'], 12, 'pw12',
        ['login' => true, 'settings' => ['FOG_ADVANCED_MENU_LOGIN' => '1']]],
    // The key hop carries the login (#2645): an anonymous key is refused.
    'key' => [$who + ['key' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE'], 4, 'pw4',
        ['login' => true]],
    // An empty key clears the stored key, so it is asked like a full one.
    'key clear' => [$who + ['key' => ''], 4, 'pw4', ['login' => true]],
    'sbenroll' => [['sbenroll' => '1'], 14, 'pw14', []],
    'session PIN' => [['bootpin' => '123456', 'sessionPinJoin' => '1'], 300,
        'pw300', []],
    'image PIN' => [['bootpin' => '123456', 'imagePinDeploy' => '1'], 301,
        'pw301', []],
];
$gateRun = function ($request, $pw, $extra, $proto = 'https', $more = [])
    use ($render, $hostReg, $pinRows) {
    // $more holds render options: locked, readFails.
    return $render(
        $request,
        $more + [
            'rows' => $pinRows,
            'pw' => $pw,
            'proto' => $proto,
            'extra' => $hostReg + $extra,
        ]
    );
};
// Deploy and join are asked after the unregistered-host refusal, which is in
// their branch, so their login is read first; every other path is not.
$refusedHow = function ($out, $rec, $screen) use ($world) {
    return false !== strpos($out, "echo $screen")
        && 1 === count($rec['audits'])
        && 'ipxemenu.rejected' === $rec['audits'][0][0]
        && ($world->authMayRead || false === $rec['authRead'])
        && 0 === $rec['pinLookups'];
};
foreach ($paths as $label => list($request, $itemID, $password, $extra)) {
    $world->setField(
        'authMayRead',
        in_array($label, ['qihost', 'sessionJoin'], true)
    );
    $pw = [$itemID => $password];
    $given = ['menupass' . $itemID => $password];
    // Not posted at all.
    list($out, $rec) = $gateRun($request, $pw, $extra);
    $t->check("$label: no password is refused, audited, before any credential "
        . 'or PIN is read, and not counted (a blank is a slip)',
        $refusedHow($out, $rec, 'Enter the password.')
        && 0 === $rec['failures']);
    // A wrong one.
    list($out, $rec) = $gateRun(
        $request + ['menupass' . $itemID => 'wrong'],
        $pw,
        $extra
    );
    $t->check("$label: a wrong password is refused, audited, counted once, "
        . 'before any credential or PIN is read',
        $refusedHow($out, $rec, 'That password is not valid.')
        && 1 === $rec['failures']
        && 'wrong password, mac=aa:bb:cc:dd:ee:01' === $rec['audits'][0][2]
        && false === strpos(json_encode($rec['audits']), 'wrong"'));
    // The right one.
    list($out, $rec) = $gateRun($request + $given, $pw, $extra);
    $t->check("$label: the right password goes through, once, audited as "
        . 'unlocked',
        1 === count($rec['audits'])
        && 'ipxemenu.unlocked' === $rec['audits'][0][0]
        && $itemID === $rec['audits'][0][1]
        && 0 === $rec['failures']
        && false === strpos($out, 'echo Enter the password.')
        && false === strpos($out, 'echo That password is not valid.'));
    // Over plain HTTP.
    list($out, $rec) = $gateRun($request + $given, $pw, $extra, 'http');
    $t->check("$label: over HTTP the right password is refused, audited, "
        . 'not counted, and never looked up',
        $refusedHow(
            $out,
            $rec,
            'This menu item needs HTTPS boot. Ask your FOG administrator.'
        ) && 0 === $rec['failures'] && [] === $rec['verify']);
    // Locked.
    list($out, $rec) = $gateRun(
        $request + $given,
        $pw,
        $extra,
        'https',
        ['locked' => true]
    );
    $t->check("$label: a locked key refuses the right password",
        $refusedHow(
            $out,
            $rec,
            'Too many wrong passwords. Wait a few minutes and try again.'
        ));
    // An item with no password is unchanged.
    list($out, $rec) = $gateRun($request, [], $extra);
    $t->check("$label: with no password on the item nothing is asked and "
        . 'nothing is posted on',
        [] === $rec['verify'] && [] === $rec['audits']
        && false === strpos($out, 'menupass')
        && false === strpos($out, 'Enter the password'));
}
$world->setField('authMayRead', false);
// An unregistered host is refused as unregistered, with no password looked up
// and nothing counted: a right guess must not read differently from a wrong
// one, and must not audit an unlock.
foreach (['qihost' => [6, 'pw6'], 'sessionJoin' => [7, 'pw7']] as $param => list($itemID, $password)) {
    foreach (['' => 'no password', 'menupass' . $itemID => 'right password',
        'menupasswrong' => 'wrong password'] as $field => $what) {
        $post = $who + [$param => '1'];
        if ('' !== $field) {
            $post[$field] = 'menupasswrong' === $field ? 'nope' : $password;
        }
        list($out, $rec) = $render(
            $post,
            [
                'rows' => [],
                'pw' => [$itemID => $password],
                'extra' => ['login' => true,
                    'requestMacs' => ['aa:bb:cc:dd:ee:ff']],
            ]
        );
        $t->check("$param: an unregistered host with a $what gets the "
            . 'unregistered refusal, no password lookup, nothing counted',
            false !== strpos(
                $out,
                'This host must be registered before it can be imaged.'
            )
            && [] === $rec['verify'] && [] === $rec['audits']
            && 0 === $rec['failures']);
    }
}
// The passwords ride on: what the handler answers carries them, or it would
// refuse the technician who just typed the right one.
list($out) = $gateRun(
    $who + ['qihost' => '1', 'menupass6' => 'pw6'],
    [6 => 'pw6'],
    ['login' => true]
);
$t->check('qihost: the image list posts the password back',
    ['6'] === $passParams($out));
list($out) = $gateRun(
    $who + ['sessionJoin' => '1', 'menupass7' => 'pw7'],
    [7 => 'pw7'],
    ['login' => true]
);
$t->check('sessionJoin: the session prompt posts the password back',
    false !== strpos($out, "param sessionJoin 1\n") && ['7'] === $passParams($out));
list($out) = $gateRun(
    $who + ['keyreg' => '1', 'menupass4' => 'pw4'],
    [4 => 'pw4'],
    ['login' => true]
);
$t->check('keyreg: the key prompt posts the password back',
    false !== strpos($out, "param key \${key}\n") && ['4'] === $passParams($out));
list($out) = $gateRun(
    $who + ['advLog' => '1', 'menupass12' => 'pw12'],
    [12 => 'pw12'],
    ['login' => true, 'settings' => ['FOG_ADVANCED_MENU_LOGIN' => '1']]
);
$t->check('advLog: the chain to advanced.php posts the password back',
    false !== strpos(
        $out,
        "params\nparam mac0 \${net0/mac}\nparam menupass12 \${mp12}\n"
        . 'chain -ar https://10.0.0.1/fog/service/ipxe/advanced.php##params'
    ));
list($out) = $gateRun(
    $who + ['key' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE', 'menupass4' => 'pw4'],
    [4 => 'pw4'],
    ['login' => true]
);
$t->check('key: the answer posts the password back too',
    ['4'] === $passParams($out));
// The script the server returns for an unlocked item posts them, or the
// handler on the other end refuses the user who just typed the password.
list($out) = $gateRun(['menuitem' => '6', 'menupass6' => 'pw6'], [6 => 'pw6'], []);
$t->check('fog.deployimage unlocked: the script posts menupass6 right after '
    . '`params`, before qihost',
    1 === preg_match(
        '/^:fog\.deployimage\nlogin\nparams\nparam menupass6 \$\{mp6\}\n/m',
        $out
    ) && false !== strpos($out, "param qihost 1\n"));
list($out) = $gateRun(
    ['menuitem' => '11', 'menupass11' => 'pw11'],
    [11 => 'pw11'],
    ['settings' => ['FOG_PXE_ADVANCED' => '1']]
);
$t->check('fog.advanced unlocked: the chain to advanced.php posts the password',
    false !== strpos(
        $out,
        "params\nparam mac0 \${net0/mac}\nparam menupass11 \${mp11}\n"
        . 'chain -ar https://10.0.0.1/fog/service/ipxe/advanced.php##params'
    ));
// A password on a submenu above the item gates it too. fog.deployimage sits
// in 200 sub.tools (protected "S"), and the top-level row is dropped.
$under = [
    ['id' => 200, 'name' => 'sub.tools', 'submenu' => 1],
    ['id' => 201, 'name' => 'fog.deployimage', 'parent' => 200,
        'regMenu' => '1', 'params' => ''],
];
$world->setField('authMayRead', true); // qihost below: asked after the unregistered refusal
$underRun = function ($request, $pw, $proto = 'https') use ($render, $hostReg, $under, $who) {
    return $render(
        $who + ['qihost' => '1'] + $request,
        [
            'rows' => $under,
            'pw' => $pw,
            'proto' => $proto,
            'extra' => $hostReg + ['login' => true,
                'dropItems' => ['fog.deployimage']],
        ]
    );
};
list($out, $rec) = $underRun([], [200 => 'S']);
$t->check('a submenu above: no password is refused, audited, not counted',
    $refusedHow($out, $rec, 'Enter the password.') && 0 === $rec['failures']);
list($out, $rec) = $underRun(['menupass200' => 'no'], [200 => 'S']);
$t->check('a submenu above: a wrong password counts one failure',
    $refusedHow($out, $rec, 'That password is not valid.')
    && 1 === $rec['failures'] && [[[200], ['200' => 'no']]] === $rec['verify']);
list($out, $rec) = $underRun(['menupass200' => 'S'], [200 => 'S']);
$t->check('a submenu above: its password alone opens an item with none of '
    . 'its own, and the chain posts it',
    'ipxemenu.unlocked' === ($rec['audits'][0][0] ?? '')
    && [[200], ['200' => 'S']] === $rec['verify'][0]
    && ['200'] === $passParams($out));
list($out, $rec) = $underRun(
    ['menupass200' => 'S'],
    [200 => 'S', 201 => 'D']
);
$t->check('a submenu above and its own: the submenu password alone is not '
    . 'enough, and the store is asked for the whole path',
    $refusedHow($out, $rec, 'Enter the password.')
    && [[200, 201]] === array_column($rec['verify'], 0));
list($out, $rec) = $underRun(
    ['menupass200' => 'S', 'menupass201' => 'D'],
    [200 => 'S', 201 => 'D']
);
$t->check('a submenu above and its own: both open it, and the chain posts '
    . 'both',
    'ipxemenu.unlocked' === ($rec['audits'][0][0] ?? '')
    && ['200', '201'] === $passParams($out));
// One row of the name with no password on its path keeps the item open.
list($out, $rec) = $render(
    $who + ['qihost' => '1'],
    [
        'rows' => [],
        'pw' => [6 => 'pw6'],
        'extra' => $hostReg + ['login' => true,
            'extraItems' => ['fog.deployimage' => 1]],
    ]
);
$t->check('a second, unprotected row of the same name keeps the item open',
    [] === $rec['audits'] && [] === $rec['verify']
    && false === strpos($out, 'Enter the password'));
// A request cannot hide the row it is for. The debug row (regMenu 3) is only
// shown when the request says debug=1, and a client can leave that out.
list($out, $rec) = $gateRun(
    $who + ['debugAccess' => '1'],
    [10 => 'pw10'],
    ['login' => true]
);
$t->check('a row hidden from the request is still gated',
    false !== strpos($out, 'echo Enter the password.')
    && false === strpos($out, 'isdebug=yes'));
// A failed read of the passwords refuses the handlers too.
list($out, $rec) = $gateRun(
    $who + ['qihost' => '1'],
    [],
    ['login' => true],
    'https',
    ['readFails' => true]
);
$t->check('a failed read refuses a handler: every item is protected',
    false !== strpos($out, 'echo Enter the password.')
    && 1 === count($rec['audits']));

// advanced.php asks the static gate, with no host.
$adv = function ($request, $pw, $proto = 'https', $settings = []) use ($render) {
    list($out, $rec) = $render(
        $request,
        [
            'rows' => [],
            'pw' => $pw,
            'proto' => $proto,
            'extra' => ['advancedGate' => true, 'settings' => $settings],
        ]
    );
    $answer = preg_match('/^#advgate (.*)$/m', $out, $m)
        ? json_decode($m[1], true) : null;
    return [$answer, $rec];
};
list($answer, $rec) = $adv([], [11 => 'pw11']);
$t->check('advanced.php: no password is refused, audited, not counted; the '
    . 'script forgets the password and returns to the top menu',
    ['#!ipxe', 'echo Enter the password.', 'clear mp11', 'sleep 3',
        // The re-chain carries the client type, so the redrawn menu still
        // hides Secure Boot and 32-bit UEFI entries (#2969).
        'chain -ar ${boot-url}/service/ipxe/boot.php'
        . '?arch=${arch}&platform=${platform}&buildarch=${buildarch}'] === $answer['refusal']
    && 1 === count($rec['audits']) && 0 === $rec['failures']);
list($answer, $rec) = $adv(['menupass11' => 'no'], [11 => 'pw11']);
$t->check('advanced.php: a wrong password is refused and counted once',
    'echo That password is not valid.' === ($answer['refusal'][1] ?? '')
    && 1 === $rec['failures'] && 1 === count($rec['audits']));
list($answer, $rec) = $adv(['menupass11' => 'pw11'], [11 => 'pw11']);
$t->check('advanced.php: the right password proceeds and is carried on',
    [] === $answer['refusal']
    && ['param menupass11 ${mp11}'] === $answer['carry']
    && 'ipxemenu.unlocked' === $rec['audits'][0][0]);
list($answer, $rec) = $adv(['menupass11' => 'pw11'], [11 => 'pw11'], 'http');
$t->check('advanced.php: over HTTP it is refused and not counted',
    false !== strpos(
        (string)($answer['refusal'][1] ?? ''),
        'needs HTTPS boot'
    ) && 0 === $rec['failures'] && [] === $rec['verify']);
list($answer, $rec) = $adv([], []);
$t->check('advanced.php: an item with no password is unchanged',
    ['refusal' => [], 'carry' => []] === $answer && [] === $rec['audits']);
list($answer, $rec) = $adv(
    ['menupass12' => 'pw12'],
    [12 => 'pw12'],
    'https',
    ['FOG_ADVANCED_MENU_LOGIN' => '1']
);
$t->check('advanced.php: with the login setting it is fog.advancedlogin that '
    . 'is asked',
    [] === $answer['refusal']
    && ['param menupass12 ${mp12}'] === $answer['carry']);
list($answer, $rec) = $adv([], [12 => 'pw12']);
$t->check('advanced.php: without the setting a password on '
    . 'fog.advancedlogin does not gate it',
    ['refusal' => [], 'carry' => []] === $answer);

// The file itself calls the gate, ahead of the login prompt, the setting and
// any credential, and prints what the gate says. The static gate is tested
// above; this pins the call.
$advSrc = (string)file_get_contents(
    $root . '/packages/web/service/ipxe/advanced.php'
);
$gateAt = strpos($advSrc, 'IpxeBootMenu::advancedPasswordGate()');
$t->check('advanced.php asks the gate before it reads a login or a setting, '
    . 'and prints its refusal',
    false !== $gateAt
    && $gateAt < (int)strpos($advSrc, "hasRequestParam('login')")
    && $gateAt < (int)strpos($advSrc, "IpxeForm::param('username'")
    && $gateAt < (int)strpos($advSrc, 'authenticateOnly(')
    && 1 === preg_match(
        '/advancedPasswordGate\(\);\s+if \(count\(\$menuGate\[\'refusal\'\]\) > 0\) \{'
        . '\s+\$parseMe\(\[\'menupassrefused\' => \$menuGate\[\'refusal\'\]\]\);'
        . '\s+exit;/',
        $advSrc
    ));
$t->check('advanced.php posts the passwords on in the login prompt and in '
    . 'the failed-login chain',
    2 === substr_count($advSrc, "\$menuPasses,\n"));

// No session, no user.
$menuSrc = (string)file_get_contents($classFile);
$from = (int)strpos($menuSrc, 'public function menuItem()');
$to = (int)strpos($menuSrc, 'private function _menuRefused()');
$mine = substr($menuSrc, $from, $to - $from);
$from2 = (int)strpos($menuSrc, 'private function _menuPasswordsOk(');
$to2 = (int)strpos($menuSrc, 'private function _menuBootme()');
$mine .= substr($menuSrc, $from2, $to2 - $from2);
$t->check('the menu password path calls no login function',
    strlen($mine) > 2000
    && !preg_match('/attemptLogin|validatePw|authenticateOnly|establishSession/', $mine));
$t->check('the menu password path reads its passwords with IpxeForm::param '
    . '(raw, and a "+" kept: #2445)',
    false !== strpos($mine, "IpxeForm::param(\n                'menupass'")
    && false === strpos($mine, "requestParam('menupass"));

$t->finish();
