<?php
/**
 * A missing table is no fault while the database holds no table (#3487).
 *
 * A new install wrote about 50 lines to the fault log before the schema ran.
 * One table is enough to make a missing one a fault again, and any other error
 * is logged on an empty database too. A failed save of an object follows the
 * same rule: each new event name is a save, and gave one more line (#4715).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, named with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/fault-log-new-install-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Items\HookEvent;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP fault log new install DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('newinstall');
$t = new FogChecks();
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);

/** What the fault log holds now. */
function flnLog()
{
    $text = '';
    foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
}

/** How many failed saves of an event name the fault log holds now. */
function flnSaves()
{
    return substr_count(flnLog(), 'Database save failed: Class: HookEvent');
}

$db = \FogTestHarness::getStatic('FOGBase', 'DB');
$name = $pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec("DROP DATABASE `$name`");
$pdo->exec("CREATE DATABASE `$name`");
$pdo->exec("USE `$name`");
$db->query("USE `$name`");

$db->query('SELECT `a` FROM `flnFirst`');
$t->check('the query still reports its error', 1146 === (int)$db->errorCode);
$t->check('no table at all: a missing table is not logged', false === strpos(flnLog(), 'flnFirst'));
$db->query('SELECT `flnNoColumn`');
$t->check('no table at all: another error is logged', false !== strpos(flnLog(), 'flnNoColumn'));
$t->check('no table at all: the save of an event name still fails', false === (new HookEvent())->set('name', 'FLN_FIRST')->save());
$t->check('no table at all: that save is not logged', false === strpos(flnLog(), 'hookEvents') && 0 === flnSaves());
// No name, so no statement runs. The error before it must not hide this one.
$db->query('SELECT `a` FROM `flnFirst`');
$t->check('no table at all: a save with another error fails', false === (new HookEvent())->save());
$t->check('no table at all: a save with another error is logged', 1 === flnSaves());

$pdo->exec('CREATE TABLE `flnAny` (`a` int)');
$db->query('SELECT `a` FROM `flnSecond`');
$t->check('one table: a missing table is logged', false !== strpos(flnLog(), 'flnSecond'));
$t->check('one table: the save of an event name fails', false === (new HookEvent())->set('name', 'FLN_SECOND')->save());
$t->check('one table: that save is logged', 2 === flnSaves());

$t->finish();
