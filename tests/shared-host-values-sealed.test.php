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
 * The stored values of the hosts, answered as PDODB answers the two reads:
 * a column of the one row, and a column of all rows.
 */
class SealedValuesDb extends FogFakeDb
{
    /** @var string[] one stored value per host */
    public $stored = [''];

    public function get($field = '')
    {
        $texts = array_values(array_unique($this->stored));
        $row = ['_n' => count($this->stored), 'd_ADPass' => count($texts), 'v_ADPass' => min($texts ?: [''])];
        return 'v' === $field ? $texts : ($row[$field] ?? null);
    }
}
$db = new SealedValuesDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

$ask = static function (array $values, array $sealed = ['ADPass']) use ($db) {
    $db->stored = $values;
    return SharedHostValues::forHosts([1, 2], ['ADPass' => 'hostADPass'], $sealed)['ADPass'];
};

$one = StoredSecret::seal('one password');
$two = StoredSecret::seal('one password');
$other = StoredSecret::seal('another password');
$t->check('the fixture seals one value to two texts', $one !== $two && StoredSecret::isSealed($one));

$got = $ask([$one, $two]);
$t->check('two sealed texts of one value agree', true === $got['uniform']);
$t->check('and the answer never holds the plain value', 'one password' !== $got['value'] && '' !== $got['value']);
$t->check('and it renders as set on all', _('(set on all)') === SharedHostValues::text($got, true));
$t->check('a sealed and a plain copy of one value agree', true === $ask([$one, 'one password'])['uniform']);
$t->check('two different values do not agree', false === $ask([$one, $other])['uniform']);
$t->check('a value on one host and none on the other do not agree', false === $ask([$one, ''])['uniform']);
$t->check('a column that is not named as sealed is compared as text', false === $ask([$one, $two], [])['uniform']);

// Sealed with a key that is gone: nothing says that the two are the same.
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
FogTestHarness::setStatic(StoredSecret::class, 'opened', []);
FogTestHarness::setStatic(StoredSecret::class, 'usable', false);
$t->check('two values that do not open do not agree', false === $ask([$one, $two])['uniform']);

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
