<?php
/**
 * Hosts that hold one sealed secret agree about it (#3709).
 *
 * The AD password and the product key are sealed (#3156), and one value seals
 * to another text on each write. SQL then counts two values, and mass edit
 * said "(varies)" for hosts that hold the same password.
 *
 * Usage: php tests/shared-host-values-sealed.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Util\SharedHostValues;
use FOG\Util\StoredSecret;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-shared-sealed-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyFile = $keyRoot . '/secrets/stored.key';
mkdir(dirname($keyFile), 0700, true);
register_shutdown_function(static function () use ($keyFile, $keyRoot) {
    @unlink($keyFile);
    @rmdir(dirname($keyFile));
    @rmdir($keyRoot);
});
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('shared-host-values-sealed');
FogTestHarness::fakeDb();
$t = new FogChecks();
StoredSecret::useCanary('');

/**
 * The hosts, and the last result only, as PDODB keeps it: a new query replaces
 * the result of the one before, and get() with an unknown key answers the
 * whole result.
 */
class SealedValuesDb extends FogFakeDb
{
    /** @var array one row per host: column => stored value */
    public $hosts = [];
    /** @var array */
    private $_last = [];

    public function query($sql, $a = [], $params = [])
    {
        $this->_last = [];
        if (1 === preg_match('/^SELECT DISTINCT CAST\(COALESCE\(`(\w+)`, \'\'\) AS BINARY\)/', $sql, $m)) {
            foreach (array_unique(array_column($this->hosts, $m[1])) as $text) {
                $this->_last[] = ['v' => $text];
            }
            return $this;
        }
        $this->_last['_n'] = count($this->hosts);
        preg_match_all("/(COUNT\(DISTINCT|MIN\()\s*(?:CAST\()?COALESCE\(`(\w+)`, ''\)(?: AS BINARY\))?\) AS `(\w+)`/", $sql, $all, PREG_SET_ORDER);
        foreach ($all as $m) {
            $texts = array_unique(array_column($this->hosts, $m[2]));
            $this->_last[$m[3]] = 'MIN(' === $m[1] ? min($texts ?: ['']) : count($texts);
        }
        return $this;
    }

    public function get($field = '')
    {
        if (array_key_exists($field, $this->_last)) {
            return $this->_last[$field];
        }
        return array_column($this->_last, $field) ?: $this->_last;
    }
}
$db = new SealedValuesDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

$columns = ['productKey' => 'hostProductKey', 'image' => 'hostImage', 'ADPass' => 'hostADPass', 'kernel' => 'hostKernel'];
$ask = static function (array $pass, array $key = ['', ''], array $sealed = ['productKey', 'ADPass']) use ($db, $columns) {
    $db->hosts = [];
    foreach ([0, 1] as $i) {
        $db->hosts[] = [
            'hostProductKey' => $key[$i],
            'hostImage' => (string)$i,
            'hostADPass' => $pass[$i],
            'hostKernel' => 'bzImage',
        ];
    }
    return SharedHostValues::forHosts([1, 2], $columns, $sealed);
};
$same = static function (array $pass) use ($ask) {
    return $ask($pass)['ADPass']['uniform'];
};

$one = StoredSecret::seal('one password');
$two = StoredSecret::seal('one password');
$other = StoredSecret::seal('another password');
$t->check('the fixture seals one value to two texts', $one !== $two && StoredSecret::isSealed($one));

$got = $ask([$one, $two])['ADPass'];
$t->check('two sealed texts of one value agree', true === $got['uniform']);
$t->check('and the answer never holds the plain value', 'one password' !== $got['value'] && '' !== $got['value']);
$t->check('and it renders as set on all', _('(set on all)') === SharedHostValues::text($got, true));
$t->check('a sealed and a plain copy of one value agree', true === $same([$one, 'one password']));
$t->check('a base64 copy, which the clients also read, agrees', true === $same([$one, base64_encode('one password')]));
$t->check('two different values do not agree', false === $same([$one, $other]));
$t->check('a value on one host and none on the other do not agree', false === $same([$one, '']));
$t->check(
    'a column that is not named as sealed is compared as text',
    false === $ask([$one, $two], ['', ''], [])['ADPass']['uniform']
);

// A `|` in a password is not a seal of the older kind. The decoder gave ''
// for it, and pack() warned with its characters (#3726).
$warnings = [];
set_error_handler(static function ($no, $message) use (&$warnings) {
    $warnings[] = $message;
    return true;
});
$t->check('two sealed texts of a value with a | agree', true === $same([StoredSecret::seal('zy|wx'), StoredSecret::seal('zy|wx')]));
$t->check('two different values with a | do not agree', false === $same([StoredSecret::seal('zy|wx'), StoredSecret::seal('zy|wv')]));
restore_error_handler();
$t->check('and nothing warns: ' . implode('; ', $warnings), [] === $warnings);

// Two secrets that differ, and the fields between and after them.
$got = $ask([$one, $other], [StoredSecret::seal('KEY-1'), '']);
$t->check(
    'a secret that differs changes no other field: ' . json_encode(array_column($got, 'uniform')),
    [false, false, false, true] === array_column($got, 'uniform') && 'bzImage' === $got['kernel']['value']
);

// Sealed with a key that is gone: nothing says that the two are the same.
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
FogTestHarness::setStatic(StoredSecret::class, 'opened', []);
FogTestHarness::setStatic(StoredSecret::class, 'usable', false);
$t->check('two values that do not open do not agree', false === $same([$one, $two]));

// The mass edit form names its secret fields.
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/HostManagement.php');
$t->check(
    'mass edit passes the fields it marks as secret',
    1 === preg_match(
        '/SharedHostValues::forHosts\(\s*\$hostIDs,\s*\$this->massEditColumnMap\(\$core\),\s*'
        . 'array_keys\(array_filter\(\$core, static function \(\$spec\) \{\s*return !empty\(\$spec\[\'secret\'\]\);/',
        $page
    )
);
$t->finish();
