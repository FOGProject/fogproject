<?php
/**
 * Schema steps 551-553 add the write-safety tables and settings of the REST
 * API (phase 4): apiIdempotencyKeys, apiRateLimits and five settings.
 *
 * THE RISK. A key column that is not unique per user lets two requests with
 * one Idempotency-Key both run. A key column that compares case-blind makes
 * "A" and "a" one key. A rate-limit table with no primary key cannot take the
 * atomic upsert, and two requests then lose a count. A setting step that does
 * not use INSERT IGNORE overwrites an administrator's value on a re-run. A
 * manifest that disagrees with the steps makes the reconciler "repair" the
 * tables on every upgrade.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php, schema-expected.php
 * and packages/web/src/Base/System.php as text. No database, never skipped.
 * The upgrade tests run the steps against a real database.
 *
 * Usage: php tests/schema-551-api-write-safety.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-551-api-write-safety');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$schema = (string)file_get_contents($web . '/commons/schema.php');

$s551 = fogSchemaStepText($schema, 551);
$t->check('schema.php carries a step 551', '' !== $s551);
$t->check('step 551 creates apiIdempotencyKeys with IF NOT EXISTS', false !== strpos($s551, 'CREATE TABLE IF NOT EXISTS `apiIdempotencyKeys`'));
$t->check('a key is unique per user', false !== strpos($s551, 'UNIQUE KEY `ikUserKey` (`ikUserID`,`ikKey`)'));
$t->check('ikKey compares byte for byte, 255 characters', false !== strpos($s551, '`ikKey` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin NOT NULL'));
$t->check('ikStatus is NULL while the first request runs', false !== strpos($s551, '`ikStatus` int(11) DEFAULT NULL'));
$t->check('ikBody is mediumtext, so a large answer fits', false !== strpos($s551, '`ikBody` mediumtext'));
$t->check('ikCreated is indexed for the clean-up', false !== strpos($s551, 'KEY `ikCreated` (`ikCreated`)'));
$t->check('step 551 names no foreign key', false === stripos($s551, 'FOREIGN KEY') && false === stripos($s551, 'REFERENCES'));

$s552 = fogSchemaStepText($schema, 552);
$t->check('schema.php carries a step 552', '' !== $s552);
$t->check('step 552 creates apiRateLimits with IF NOT EXISTS', false !== strpos($s552, 'CREATE TABLE IF NOT EXISTS `apiRateLimits`'));
$t->check('rlKey is the primary key, which the upsert needs', false !== strpos($s552, 'PRIMARY KEY (`rlKey`)'));
$t->check('rlKey compares byte for byte', false !== strpos($s552, '`rlKey` varchar(191) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin NOT NULL'));
$t->check('rlWindow is indexed for the clean-up', false !== strpos($s552, 'KEY `rlWindow` (`rlWindow`)'));
$t->check('step 552 names no foreign key', false === stripos($s552, 'FOREIGN KEY') && false === stripos($s552, 'REFERENCES'));

$s553 = fogSchemaStepText($schema, 553);
$t->check('schema.php carries a step 553', '' !== $s553);
$t->check('step 553 is INSERT IGNORE, so an administrator\'s value survives a re-run', false !== strpos($s553, 'INSERT IGNORE INTO `globalSettings`'));
foreach (
    [
        'FOG_API_RATE_LIMIT_ENABLED' => '1', 'FOG_API_RATE_LIMIT_PER_MINUTE' => '1200',
        'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => '300', 'FOG_API_AUTH_FAIL_LIMIT' => '20',
        'FOG_API_AUTH_FAIL_WINDOW' => '300',
    ] as $key => $default
) {
    $t->check("step 553 seeds $key = $default in API System", 1 === preg_match("/'" . $key . "','[^']*','" . $default . "','API System'/", $s553));
}

// The limit counts a user or an OAuth client, not a token (#3216).
$step = require $web . '/commons/schema-named/gh3216-rate-limit-text.php';
$sql = $step['run']();
$t->check(
    'the later step changes the text of FOG_API_RATE_LIMIT_PER_MINUTE only, to one user or OAuth client',
    1 === count($sql)
    && 1 === preg_match(
        "/^UPDATE `globalSettings` SET `settingDesc` = '[^']*one user or OAuth client[^']*' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'$/",
        $sql[0]
    )
);

$manifest = require $web . '/commons/schema-expected.php';
$keys = $manifest['tables']['apiIdempotencyKeys'] ?? [];
$t->check(
    'the manifest holds apiIdempotencyKeys with its eight columns',
    ['ikID', 'ikUserID', 'ikKey', 'ikRequestHash', 'ikStatus', 'ikContentType', 'ikBody', 'ikCreated'] === array_keys((array)($keys['columns'] ?? []))
);
$t->check('the manifest create string holds the unique key', false !== strpos((string)($keys['create'] ?? ''), 'UNIQUE KEY `ikUserKey` (`ikUserID`,`ikKey`)'));
$limits = $manifest['tables']['apiRateLimits'] ?? [];
$t->check(
    'the manifest holds apiRateLimits with its three columns',
    ['rlKey', 'rlWindow', 'rlCount'] === array_keys((array)($limits['columns'] ?? []))
);
$t->check('the manifest create string holds the primary key', false !== strpos((string)($limits['create'] ?? ''), 'PRIMARY KEY (`rlKey`)'));

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 553 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m) && (int)$m[1] >= 553
);

$t->finish();
