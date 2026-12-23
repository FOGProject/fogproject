<?php
/**
 * WinpeMedia::forWimTask(): the media a WIM task boots (#3029).
 *
 * THE RISK. A WIM task boots the media this function returns. A media that
 * is not flagged may lack the PowerShell components and cannot run the FOG
 * script. A media that is not complete (a file missing, or a swap in
 * progress, which empties the hashes first) would send the client to files
 * that are not there. wimboot cannot run on ARM or on 32-bit UEFI. In each
 * case the answer must be null, so the task is refused.
 *
 * WHAT THIS DRIVES. The real model on a real database, with the table made
 * by the shipped steps (gh2914-winpe-media, gh3029-winpe-wim-imaging):
 *  - no media flagged -> null;
 *  - the lowest id among the flagged complete media is returned;
 *  - a flagged incomplete media is skipped, and so is a complete media that
 *    is not flagged;
 *  - a deleted media is not returned;
 *  - an ARM client or a 32-bit UEFI client gets null.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/winpe-wim-pick.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE WIM pick: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-wim-pick');
$pdo = namedDbOpen();

use FOG\Items\Schema;
use FOG\Items\WinpeMedia;

$t = new FogChecks();

Schema::$namedFile = null;
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
foreach (Schema::namedSteps() as $step) {
    if (in_array($step['id'], ['gh2914-winpe-media', 'gh3029-winpe-wim-imaging'], true)) {
        FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $step['run']();
        foreach ($statements as $statement) {
            $exec($statement, $step['id'], $statements);
        }
    }
}
$t->check('the table is made by the shipped steps', [] === $sink->errors);

// Rows are written directly, so the test controls the id order and the
// hashes. A complete row has three 64-digit hashes and three sizes above 0.
$add = static function (string $name, bool $complete, int $flag) use ($pdo): int {
    $hash = $complete ? str_repeat('a', 64) : '';
    $size = $complete ? 10 : 0;
    $q = $pdo->prepare(
        'INSERT INTO `winpeMedia` (`wpmName`, `wpmBcdSHA256`, `wpmBcdSize`, '
        . '`wpmSdiSHA256`, `wpmSdiSize`, `wpmWimSHA256`, `wpmWimSize`, '
        . '`wpmWimImaging`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $q->execute([$name, $hash, $size, $hash, $size, $hash, $size, $flag]);
    return (int)$pdo->lastInsertId();
};
$pick = static function (bool $isArm = false, bool $efi32 = false): int {
    $media = WinpeMedia::forWimTask($isArm, $efi32);
    return null === $media ? 0 : (int)$media->get('id');
};

$unflagged = $add('complete, not flagged', true, 0);
$t->check('no media flagged -> null', 0 === $pick());

$incomplete = $add('flagged, incomplete', false, 1);
$t->check('a flagged incomplete media is skipped -> null', 0 === $pick());

$first = $add('flagged, complete, first', true, 1);
$second = $add('flagged, complete, second', true, 1);
$t->check(
    'the lowest id among the flagged complete media is returned',
    $first === $pick() && $first < $second && $incomplete < $first && $unflagged < $first
);
$t->check('the returned media is complete', true === WinpeMedia::forWimTask(false, false)->isComplete());

// A swap empties the hashes first: the media is skipped until it is complete.
$pdo->prepare("UPDATE `winpeMedia` SET `wpmWimSHA256` = '' WHERE `wpmID` = ?")->execute([$first]);
$t->check('a media in the middle of a swap is skipped for the next one', $second === $pick());

// A deleted media is not returned.
$pdo->prepare('DELETE FROM `winpeMedia` WHERE `wpmID` = ?')->execute([$second]);
$t->check('a deleted media is not returned -> null', 0 === $pick());

$third = $add('flagged, complete, third', true, 1);
$t->check('a flagged complete media is returned', $third === $pick());
$t->check('an ARM client gets null', 0 === $pick(true, false));
$t->check('a 32-bit UEFI client gets null', 0 === $pick(false, true));

$t->finish();
