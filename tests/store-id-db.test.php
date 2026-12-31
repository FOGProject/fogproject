<?php
/**
 * The places of the image store IDs (#4177): the table imageStorePlaces.
 *
 * Runs the real schema step and FOG\Util\StorePlaces against a scratch database.
 * Checks that:
 *  - two nodes can have one ID, and places() names both;
 *  - /mnt/A and /mnt/a are two places, and two spellings of one path are one;
 *  - a folder that has a new ID keeps one record;
 *  - remove() takes one folder of one node;
 *  - the places of a node go with the node;
 *  - the schema step runs twice.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_storeplaces_<pid>.
 *
 * Usage: php tests/store-id-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store ID places DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Service\NodeWrites;
use FOG\Util\StorePlaces;

$pdo = nodeReportRigOpen('storeplaces');
NodeWrites::useForTest(null, false);
$t = new FogChecks();

$run = \Closure::bind(static function () use ($pdo): array {
    $step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4177-image-stores.php';
    \FOG\Db\DatabaseManager::forgetTableColumns();
    return array_map(static function ($do) use ($pdo) {
        return is_string($do) ? false !== $pdo->exec(portableCreate($pdo, $do)) : $do();
    }, $step['run']());
}, null, \FOG\Items\Schema::class);

// The step makes the table, not the rig.
$pdo->exec('DROP TABLE `imageStorePlaces`');
$t->check('the step makes the table and its foreign key', [true, true] === $run());
$t->check('a second run changes nothing', [true, true] === $run());

nodeReportRigNode($pdo, 1, 1, true, '10.254.0.1');
nodeReportRigNode($pdo, 2, 1, false, '10.254.0.2');
$one = str_repeat('a', 32);
$two = str_repeat('b', 32);
$count = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM `imageStorePlaces`')->fetchColumn();
};

StorePlaces::store(1, '/images', $one);
StorePlaces::store(2, '/mnt/nas', $one);
$t->check('two nodes on one store: ' . json_encode(StorePlaces::places($one)), [
    ['node' => 1, 'path' => '/images'],
    ['node' => 2, 'path' => '/mnt/nas']
] === StorePlaces::places($one));

StorePlaces::store(1, '/mnt/A', $two);
StorePlaces::store(1, '/mnt/a', $two);
$t->check('/mnt/A and /mnt/a are two places', 2 === count(StorePlaces::places($two)) && 4 === $count());
StorePlaces::store(1, '/mnt//a/', $two);
$t->check('two spellings of one path are one place', 2 === count(StorePlaces::places($two)) && 4 === $count());

StorePlaces::store(1, '/mnt/a', $one);
$t->check('a folder with a new ID keeps one record', 3 === count(StorePlaces::places($one))
    && 1 === count(StorePlaces::places($two)) && 4 === $count());
StorePlaces::store(1, '/images', 'no id');
$t->check('a text that is no ID is not stored', 3 === count(StorePlaces::places($one)));

StorePlaces::remove(1, '/mnt/A/');
$t->check('remove() takes one folder', [] === StorePlaces::places($two) && 3 === $count());
StorePlaces::remove(2, '/images');
$t->check('and only of its node', 3 === $count());

$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$t->check('the places of a node go with it', [['node' => 2, 'path' => '/mnt/nas']] === StorePlaces::places($one) && 1 === $count());

$t->finish();
