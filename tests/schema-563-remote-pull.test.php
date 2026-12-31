<?php
/**
 * Schema step 563 creates the puller's tables and the reconcile declares their
 * foreign keys (ADR 0055, slice 3b).
 *
 * THE RISK. remoteServers holds the sealed API token of another server, and
 * remoteImages holds the pull state of each picked image. A foreign key that
 * is missing leaves a row behind when its server or its image goes, and the
 * pass then pulls into an image that no longer exists. A SET NULL that is a
 * CASCADE deletes a server when an admin deletes a storage group. A step that
 * disagrees with the manifest makes the reconciler "repair" the table on every
 * upgrade.
 *
 * WHAT THIS RUNS, against a scratch database of its own:
 *   - the CREATE statements of step 563, read out of commons/schema.php,
 *     and the parent tables (images, nfsGroups) from the manifest;
 *   - the group 20 statements that SchemaReconciler::planConstraints() plans;
 *   - the columns, the unique keys and the three foreign keys with their rules;
 *   - a re-run of the step, which must change nothing;
 *   - CASCADE: deleting a server or an image removes its remoteImages rows;
 *   - SET NULL: deleting the storage group keeps the server, with no group.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/schema-563-remote-pull.test.php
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

use FOG\Db\DatabaseManager;
use FOG\Db\SchemaReconciler;
use FOG\Items\Schema;

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/schema-step-text.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 563 remote pull: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('schema-563-remote-pull');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The step's own statements, from the source text.
$step = fogSchemaStepText((string)file_get_contents($web . '/commons/schema.php'), 563);
$t->check('schema.php carries a step 563', '' !== $step);
preg_match_all('/"(CREATE TABLE IF NOT EXISTS `remote\w+` .*?)"(?:,|\n\];)/s', $step, $m);
$creates = array_map(static function ($sql) {
    return str_replace("\\'", "'", $sql);
}, $m[1]);
$t->check('the step creates two tables', 2 === count($creates));
$t->check(
    'the statements name no foreign key',
    false === stripos(implode(' ', $creates), 'FOREIGN KEY')
    && false === stripos(implode(' ', $creates), 'REFERENCES')
);

// A scratch database of its own, named per run.
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$server = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$name = 'fog_s563_' . getmypid();
$opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
$admin = new \PDO($server, $user, $pass, $opts);
$admin->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '`');
$creator = getmypid();
register_shutdown_function(static function () use ($name, $creator, $server, $user, $pass, $opts) {
    if (getmypid() !== $creator) {
        return;
    }
    try {
        (new \PDO($server, $user, $pass, $opts))->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot drop ' . $name . ': ' . $e->getMessage() . "\n");
    }
});
$pdo = new \PDO($server . ';dbname=' . $name . ';charset=utf8', $user, $pass, $opts);
$pdo->exec("SET SESSION sql_mode = ''");

// The parents come from the manifest, which holds no foreign key.
$manifest = require $web . '/commons/schema-expected.php';
foreach (['images', 'nfsGroups'] as $parent) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$parent]['create']));
}
foreach ($creates as $sql) {
    $pdo->exec($sql);
}
// A second run changes nothing and throws nothing.
$rerun = true;
try {
    foreach ($creates as $sql) {
        $pdo->exec($sql);
    }
} catch (\Throwable $e) {
    $rerun = false;
}
$t->check('a re-run of the step succeeds', $rerun);

// The positional step cannot create the columns added by the named step.
$namedColumns = ['rsPeerApprovalPull', 'rsPeerApprovalTokenID', 'rsReceiveBandwidth', 'rsPullAll', 'rsPullAllUser', 'rsPullAllError'];
foreach (['remoteServers', 'remoteImages'] as $table) {
    $have = $pdo->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
        . "AND TABLE_NAME = '$table' ORDER BY ORDINAL_POSITION"
    )->fetchAll(\PDO::FETCH_COLUMN);
    $t->check(
        "$table: the positional columns match the manifest in order",
        $have === array_values(array_diff(array_keys($manifest['tables'][$table]['columns']), $namedColumns))
    );
}

// The unique keys.
$unique = static function (\PDO $pdo, string $table): array {
    $rows = $pdo->query(
        "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols "
        . "FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
        . "AND TABLE_NAME = '$table' AND NON_UNIQUE = 0 GROUP BY INDEX_NAME ORDER BY INDEX_NAME"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    return $rows;
};
$t->check(
    'remoteServers: rsName is unique',
    ['PRIMARY' => 'rsID', 'rsName' => 'rsName'] === $unique($pdo, 'remoteServers')
);
$t->check(
    'remoteImages: one row per local image and one per remote image',
    [
        'PRIMARY' => 'riID',
        'riLocalImageID' => 'riLocalImageID',
        'riServerImage' => 'riRemoteServerID,riRemoteImageID',
    ] === $unique($pdo, 'remoteImages')
);

// The foreign keys: plan group 20 as the trailing reconcile does.
$have = [];
foreach (['images', 'nfsGroups', 'remoteServers', 'remoteImages'] as $table) {
    $have[strtolower($table)] = array_map(
        'strtolower',
        array_keys($manifest['tables'][$table]['columns'])
    );
}
$plan = SchemaReconciler::planConstraints(SchemaReconciler::constraints(), $have, [], 20);
$t->check('group 20 plans three statements', 3 === count($plan));
foreach ($plan as $sql) {
    $pdo->exec($sql);
}
$fks = $pdo->query(
    'SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE '
    . 'FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() '
    . 'ORDER BY CONSTRAINT_NAME'
)->fetchAll(\PDO::FETCH_ASSOC);
$want = [
    ['remoteImages', 'fk_remoteImages_riLocalImageID', 'images', 'CASCADE', 'RESTRICT'],
    ['remoteImages', 'fk_remoteImages_riRemoteServerID', 'remoteServers', 'CASCADE', 'RESTRICT'],
    ['remoteServers', 'fk_remoteServers_rsStorageGroupID', 'nfsGroups', 'SET NULL', 'RESTRICT'],
];
$got = array_map('array_values', $fks);
$t->check('exactly the three foreign keys exist, with their rules', $want === $got);

// CASCADE and SET NULL, run for real.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'g1')");
$pdo->exec("INSERT INTO images (imageID, imageName) VALUES (7, 'i7'), (8, 'i8')");
$pdo->exec(
    "INSERT INTO remoteServers (rsID, rsName, rsURL, rsStorageGroupID) VALUES "
    . "(1, 'srv1', 'https://a.example/fog', 1), (2, 'srv2', 'https://b.example/fog', 1)"
);
$pdo->exec(
    "INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES "
    . "(1, 11, 7), (2, 12, 8)"
);
$count = static function (\PDO $pdo, string $table): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
};
$row = $pdo->query('SELECT riState, riWasEnabled, riAuto, riMessage FROM remoteImages WHERE riID = 1')
    ->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'a new remoteImages row defaults to state new, was-enabled, not auto, no message',
    ['riState' => 'new', 'riWasEnabled' => 1, 'riAuto' => 0, 'riMessage' => ''] == $row
);
$refused = false;
try {
    $pdo->exec("INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES (99, 1, 1)");
} catch (\PDOException $e) {
    $refused = true;
}
$t->check('a row for a server that does not exist is refused', $refused);

$pdo->exec('DELETE FROM images WHERE imageID = 7');
$t->check('deleting an image removes its remoteImages row', 1 === $count($pdo, 'remoteImages'));
$pdo->exec('DELETE FROM remoteServers WHERE rsID = 2');
$t->check('deleting a server removes its remoteImages rows', 0 === $count($pdo, 'remoteImages'));
$t->check('and keeps the image as a local image', 1 === $count($pdo, 'images'));
$pdo->exec('DELETE FROM nfsGroups WHERE ngID = 1');
$t->check('deleting the storage group keeps the server', 1 === $count($pdo, 'remoteServers'));
$t->check(
    'and leaves it with a NULL group, never 0',
    null === $pdo->query('SELECT rsStorageGroupID FROM remoteServers WHERE rsID = 1')->fetchColumn()
);

$pdo->exec(portableCreate($pdo, $manifest['tables']['apiTokens']['create']));
efdBind($pdo, $name);
$namedSteps = array_column(Schema::namedSteps(), 'run', 'id');
$upgrade = $namedSteps['gh3089-peer-enrollment-approval'] ?? null;
if (!$t->check('the named peer approval step exists', is_callable($upgrade))) {
    $t->finish();
}
for ($run = 0; $run < 2; $run++) {
    DatabaseManager::forgetTableColumns();
    foreach ($upgrade() as $statement) {
        if (is_string($statement)) {
            $pdo->exec($statement);
        } else {
            $t->check('the named step applies its foreign key group', true === $statement());
        }
    }
}
$bandwidthUpgrade = $namedSteps['gh2331-remote-receive-bandwidth'] ?? null;
if (!$t->check('the named receive bandwidth step exists', is_callable($bandwidthUpgrade))) {
    $t->finish();
}
DatabaseManager::forgetTableColumns();
foreach ($bandwidthUpgrade() as $statement) {
    $pdo->exec($statement);
}
$t->check(
    'the existing peer keeps its name and starts unlimited',
    ['rsName' => 'srv1', 'rsReceiveBandwidth' => 0] == $pdo->query(
        'SELECT rsName, rsReceiveBandwidth FROM remoteServers WHERE rsID = 1'
    )->fetch(\PDO::FETCH_ASSOC)
);
$pdo->exec('UPDATE remoteServers SET rsReceiveBandwidth = 2048 WHERE rsID = 1');
DatabaseManager::forgetTableColumns();
$t->check('the receive bandwidth step is idempotent and preserves the setting', [] === $bandwidthUpgrade()
    && 2048 === (int)$pdo->query('SELECT rsReceiveBandwidth FROM remoteServers WHERE rsID = 1')->fetchColumn());

// "Pull all images" (#3089): off for the server that exists, and an image that
// is linked counts as handled. Twice, as an upgrade that stopped runs it again.
$pdo->exec("INSERT INTO images (imageID, imageName) VALUES (9, 'i9')");
$pdo->exec('INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES (1, 13, 9)');
$pullAllUpgrade = $namedSteps['gh3089-pull-all-images'] ?? null;
if (!$t->check('the named pull all images step exists', is_callable($pullAllUpgrade))) {
    $t->finish();
}
for ($run = 0; $run < 2; $run++) {
    DatabaseManager::forgetTableColumns();
    foreach ($pullAllUpgrade() as $statement) {
        if (is_string($statement)) {
            $pdo->exec(portableCreate($pdo, $statement));
        } else {
            $t->check('the pull all images step applies its foreign key group', true === $statement());
        }
    }
    if (0 === $run) {
        $t->check('the option is off and names no user after the upgrade', [
            'rsPullAll' => 0,
            'rsPullAllUser' => 0,
            'rsPullAllError' => ''
        ] == $pdo->query('SELECT rsPullAll, rsPullAllUser, rsPullAllError FROM remoteServers WHERE rsID = 1')->fetch(\PDO::FETCH_ASSOC));
        $pdo->exec("INSERT INTO remoteImageOffers VALUES (1, 14, 'why')");
        $pdo->exec('UPDATE remoteServers SET rsPullAll = 1, rsPullAllUser = 5 WHERE rsID = 1');
    }
}
$t->check('a linked image is handled, and a second run changes no row', [13 => '', 14 => 'why'] === $pdo->query(
    'SELECT rioRemoteImageID, rioReason FROM remoteImageOffers ORDER BY rioRemoteImageID'
)->fetchAll(\PDO::FETCH_KEY_PAIR)
    && 1 === (int)$pdo->query('SELECT rsPullAll FROM remoteServers WHERE rsID = 1')->fetchColumn());
$pdo->exec("INSERT INTO remoteServers (rsName, rsURL) VALUES ('srv3', 'https://c.example/fog')");
$t->check('a new server starts with the option off', 0 === (int)$pdo->query(
    "SELECT rsPullAll + rsPullAllUser FROM remoteServers WHERE rsName = 'srv3'"
)->fetchColumn());
$pdo->exec("INSERT INTO remoteImageOffers SELECT rsID, 1, '' FROM remoteServers WHERE rsName = 'srv3'");
$pdo->exec("DELETE FROM remoteServers WHERE rsName = 'srv3'");
$t->check('deleting a server removes its handled images only', 2 === $count($pdo, 'remoteImageOffers'));

$have = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'remoteServers' ORDER BY ORDINAL_POSITION"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check('the upgraded server columns match the entire manifest in order', $have === array_keys(
    $manifest['tables']['remoteServers']['columns']
));
$t->check('an existing pairing keeps peer approval disabled and unbound', [
    'rsPeerApprovalPull' => 0,
    'rsPeerApprovalTokenID' => null
] == $pdo->query(
    'SELECT rsPeerApprovalPull, rsPeerApprovalTokenID FROM remoteServers WHERE rsID = 1'
)->fetch(\PDO::FETCH_ASSOC));
$t->check('the named step adds one inbound binding per token', [
    'PRIMARY' => 'rsID',
    'rsName' => 'rsName',
    'rsPeerApprovalTokenID' => 'rsPeerApprovalTokenID'
] === $unique($pdo, 'remoteServers'));

$t->finish();
