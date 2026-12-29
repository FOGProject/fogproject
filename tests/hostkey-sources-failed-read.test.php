<?php
/**
 * FOGBase::hostKeySourceAllowed() refuses when it cannot read the list
 * (#3878).
 *
 * getSetting() answers null for a setting with no row and for a read that
 * failed. The method took both for an empty list, and an empty list allows
 * every address. So a failed read opened a list that the admin had set, and
 * status/hostgetkey.php gave the host key to an address outside it.
 *
 * The real PDODB runs on an in-memory SQLite table, so what a missing row
 * and a refused statement look like comes from PDODB and not from this test.
 *
 * Requires no database server.
 *
 * Usage: php tests/hostkey-sources-failed-read.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Db\PDODB;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('hostkey-sources-failed-read');

/**
 * PDODB, with reads of the setting that the server refuses on request.
 */
class RefusingDb extends PDODB
{
    /**
     * How many of the next reads that name the setting are refused.
     *
     * @var int
     */
    public $refuse = 0;
    /**
     * Whether a refused read fails in execute(). It fails in prepare()
     * otherwise, and then there is no statement to fetch from.
     *
     * @var bool
     */
    public $inExecute = false;
    /**
     * Runs the statement, changed to one that the server refuses when the
     * read is to be refused: a table that does not exist, or abs() of a
     * number that has no positive form.
     *
     * @param string $sql       the statement
     * @param array  $data      the values for vsprintf()
     * @param array  $paramvals the bound values
     *
     * @return PDODB
     */
    public function query($sql, $data = [], $paramvals = [])
    {
        if ($this->refuse > 0
            && false !== strpos($sql, 'FOG_HOSTKEY_ALLOWED_SOURCES')
        ) {
            --$this->refuse;
            $sql = $this->inExecute
                ? $sql . ' AND abs(-9223372036854775807 - 1) > 0'
                : str_replace('`globalSettings`', '`no_such_table`', $sql);
        }
        return parent::query($sql, $data, $paramvals);
    }
}

$t = new FogChecks();
if (!extension_loaded('pdo_sqlite')) {
    // Not a skip: this is the only test of the refusal.
    $t->check('pdo_sqlite is loaded', false);
    $t->finish();
}

$lite = new \PDO('sqlite::memory:');
$lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$lite->exec(
    'CREATE TABLE `globalSettings` '
    . '(`settingKey` TEXT PRIMARY KEY, `settingValue` TEXT)'
);
FogTestHarness::setStatic(PDODB::class, '_link', $lite);
FogTestHarness::setStatic(PDODB::class, '_dbName', 'main');
$db = new RefusingDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

/**
 * Asks whether 192.0.2.10 may have a host key, with nothing cached.
 *
 * @param string|null $list   the setting's value, null for no row
 * @param int         $refuse how many reads of the setting are refused
 *
 * @return bool
 */
$ask = static function ($list, $refuse = 0) use ($lite, $db) {
    $lite->exec('DELETE FROM `globalSettings`');
    if (null !== $list) {
        $lite->prepare('INSERT INTO `globalSettings` VALUES (?, ?)')
            ->execute(['FOG_HOSTKEY_ALLOWED_SOURCES', $list]);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    $db->refuse = $refuse;
    return FOGBase::hostKeySourceAllowed('192.0.2.10');
};

$t->check('an empty list allows', true === $ask(''));
$t->check('a list with the caller allows', true === $ask('10.0.0.0/8, 192.0.2.0/24'));
$t->check('a list without the caller refuses', false === $ask('10.0.0.0/8'));
$t->check('a missing row allows', true === $ask(null));

$t->check('a failed read refuses', false === $ask('10.0.0.0/8', 2));
$t->check('after a second read of the row, which failed too', 0 === $db->refuse);
$t->check(
    'a read that fails once refuses: the row is there, so it was not missing',
    false === $ask('10.0.0.0/8', 1)
);
// PDODB answers an empty set here, as for a missing row, and only ->error
// says that the read failed.
$db->inExecute = true;
$t->check('a read that fails in execute() refuses', false === $ask('10.0.0.0/8', 2));
$t->check(
    'and PDODB answered an empty set with an error for it',
    [] === $db->get() && !empty($db->error)
);

// The web tier, where hostgetkey.php runs, first warms every setting from a
// shared file. With no file it reads the table.
FOGBase::$settingsFileCache = true;
$web = static function () {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', false);
    return FOGBase::hostKeySourceAllowed('192.0.2.10');
};
$lite->exec('DELETE FROM `globalSettings`');
$t->check('web tier: a missing row allows', true === $web());
FOGBase::clearSettingsCache();
// No connection: PDODB runs no statement at all.
FogTestHarness::setStatic(PDODB::class, '_link', null);
$t->check('web tier: no connection refuses', false === $web());

$t->finish();
