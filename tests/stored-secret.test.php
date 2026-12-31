<?php
/**
 * StoredSecret: a stored credential is sealed under the key file stored.key.
 *
 * #3156. This checks the seal and the open of one value, with generated keys:
 *
 *   - an empty value is never sealed
 *   - a value round-trips, and the stored text is not the value
 *   - sealing a sealed value changes nothing
 *   - a wrong key opens to '', never to the ciphertext
 *   - a sealed value of another server is refused while the key is usable
 *   - with no key, a value stays plain, and a sealed one passes through
 *   - the mark "fogsec1:" without the whole shape is plain text
 *   - a canary that does not open makes the key unusable
 *
 * Usage: php tests/stored-secret.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Util\StoredSecret;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-stored-secret-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
mkdir($keyDir, 0700, true);
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('stored-secret');
FogTestHarness::fakeDb();
$t = new FogChecks();

$cls = StoredSecret::class;
// A process keeps what it opened. The test changes keys, so it clears that,
// and it names the canary itself instead of reading the setting.
$reset = function (string $canary = '') use ($cls) {
    FogTestHarness::setStatic($cls, 'opened', []);
    FogTestHarness::setStatic($cls, 'usable', false);
    FogTestHarness::setStatic($cls, 'logged', []);
    StoredSecret::useCanary($canary);
};
$newKey = function () use ($keyFile) {
    file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
};

// No key at all.
$reset();
$t->check('with no key, the key is not usable', false === StoredSecret::usable());
$t->check('with no key, a value stays plain', 'hunter2' === StoredSecret::seal('hunter2'));

$newKey();
$reset();
$t->check('a key that reads is usable', true === StoredSecret::usable());
$t->check('an empty value is never sealed', '' === StoredSecret::seal(''));
$t->check('a null value is never sealed', '' === StoredSecret::seal(null));

$plain = 'p@ss w0rd ' . bin2hex(random_bytes(8));
$sealed = StoredSecret::seal($plain);
$t->check('a sealed value has the whole shape', StoredSecret::isSealed($sealed));
$t->check('the stored text is not the value', false === strpos($sealed, $plain));
$t->check('open() returns the value', $plain === StoredSecret::open($sealed));
$t->check(
    'the same value seals to a different text each time',
    $sealed !== StoredSecret::seal($plain)
);
$t->check('sealing a sealed value changes nothing', $sealed === StoredSecret::seal($sealed));

// Text that the cipher's padding would damage, and a legacy encoding.
foreach ([
    'a trailing space ' => "pw ",
    'a trailing NUL' => "pw\0",
    'a legacy base64 value' => base64_encode('legacy'),
    'a legacy iv|cipher|key value' => 'abc|def|ghi',
    'a long value' => str_repeat('x', 1000),
] as $label => $value) {
    $t->check("$label round-trips", $value === StoredSecret::open(StoredSecret::seal($value)));
}

$t->check('open() passes a plain value through', 'plain' === StoredSecret::open('plain'));
$t->check('open() passes an empty value through', '' === StoredSecret::open(''));

// The mark without the whole shape is plain text.
$marked = 'fogsec1:not a ciphertext';
$t->check('the mark alone is not sealed', false === StoredSecret::isSealed($marked));
$t->check('and open() returns it as it is', $marked === StoredSecret::open($marked));
$markedSealed = StoredSecret::seal($marked);
$t->check('and seal() seals it', StoredSecret::isSealed($markedSealed));
$t->check('and it reads back exact', $marked === StoredSecret::open($markedSealed));

// A wrong key.
$other = $sealed;
$newKey();
$reset();
$t->check('under a different key, open() returns an empty string', '' === StoredSecret::open($other));
$t->check('and never the ciphertext', $other !== StoredSecret::open($other));
$refused = false;
try {
    StoredSecret::seal($other);
} catch (\InvalidArgumentException $e) {
    $refused = "sealed under another server's key; type it again" === $e->getMessage();
}
$t->check('seal() of a foreign sealed value is refused with a usable key', $refused);

// A canary that does not open: the key is the wrong one.
$keyA = bin2hex(random_bytes(32));
file_put_contents($keyFile, $keyA);
$reset();
$canary = StoredSecret::seal(StoredSecret::CANARY_PLAIN);
$t->check('the canary seals', StoredSecret::isSealed($canary));
$reset($canary);
$t->check('a canary that opens leaves the key usable', true === StoredSecret::usable());
$newKey();
$reset($canary);
$t->check('a canary that does not open makes the key unusable', false === StoredSecret::usable());
$t->check(
    'and a value then stays plain',
    'hunter2' === StoredSecret::seal('hunter2')
);
$t->check(
    'and a sealed value passes through',
    $other === StoredSecret::seal($other)
);

// The key gone.
unlink($keyFile);
$reset();
$t->check('with the key gone, a sealed value reads as an empty string', '' === StoredSecret::open($other));
$t->check('and seal() leaves a plain value plain', 'hunter2' === StoredSecret::seal('hunter2'));
$t->check('and a sealed value passes through', $other === StoredSecret::seal($other));

// The registry, read at run time so static analysis does not fold it.
$registry = (array)(new \ReflectionClassConstant(StoredSecret::class, 'SETTINGS'))->getValue();
$t->check(
    'the settings registry names the eight sealed settings',
    8 === count($registry)
);
$t->check(
    'and holds neither FOG_API_TOKEN nor FOG_STORAGENODE_MYSQLPASS',
    !in_array('FOG_API_TOKEN', $registry, true)
    && !in_array('FOG_STORAGENODE_MYSQLPASS', $registry, true)
);

// hasCanary(): the Dashboard warning rests on it.
$reset();
$t->check('with no canary, hasCanary() is false', false === StoredSecret::hasCanary());
$reset(StoredSecret::PREFIX . str_repeat('a', 32) . '|' . str_repeat('b', 32));
$t->check('with a canary, hasCanary() is true', true === StoredSecret::hasCanary());

// plainLimit(): the API keeps the plaintext limit of a widened core column.
$t->check(
    'plainLimit() keeps 250 for the three widened core columns',
    250 === StoredSecret::plainLimit('hosts', 'hostADPass')
    && 250 === StoredSecret::plainLimit('nfsGroupMembers', 'ngmPass')
    && 250 === StoredSecret::plainLimit('nfsGroupMembers', 'ngmKey')
);
$t->check('and 0 for any other column', 0 === StoredSecret::plainLimit('hosts', 'hostName'));

// #4504: the key was there, and the value still did not encrypt.
$newKey();
$reset();
StoredSecret::usable();
unlink($keyFile);
$log = FogTestHarness::errorLogOf(static function () {
    StoredSecret::seal('hunter2', 'FOG_PROXY_PASSWORD');
    StoredSecret::seal('hunter2', 'FOG_PROXY_PASSWORD');
    StoredSecret::seal('hunter2');
});
$text = implode("\n", $log);
$t->check('a value that did not encrypt is logged once, with its name: ' . $text, 1 === substr_count($text, 'A secret of FOG_PROXY_PASSWORD was not sealed'));
$t->check('and without a name when the caller gives none', 1 === substr_count($text, 'A secret was not sealed'));
$t->check('and never with the value', '' !== $text && false === strpos($text, 'hunter2'));
$newKey();
$reset();
$log = FogTestHarness::errorLogOf(static function () {
    StoredSecret::seal('hunter2', 'FOG_PROXY_PASSWORD');
});
$t->check('a value that is sealed writes no line', [] === $log);

$t->finish();
