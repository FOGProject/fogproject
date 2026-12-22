<?php
/**
 * WIM boot wait across capture and verification on a scratch database.
 *
 * Requires FOG_TEST_DSN. namedDbOpen() creates and drops a database per run.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentToken;
use FOG\Util\ImageIntegrity;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM boot verification: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('wim-boot-verification-db');
$pdo = namedDbOpen();
$t = new FogChecks();

$pdo->exec('CREATE TABLE `globalSettings` (`settingKey` varchar(64), `settingValue` varchar(64))');
$pdo->exec("INSERT INTO `globalSettings` VALUES ('IMAGEVERIFYGLOBALENABLED', '1'), ('IMAGEVERIFYSLEEPTIME', '3600')");
$pdo->exec('CREATE TABLE `images` (`imageID` int PRIMARY KEY, `imageGeneration` int, `imageDeployed` datetime)');
$pdo->exec('CREATE TABLE `imageVerifications` ('
    . '`ivID` int PRIMARY KEY AUTO_INCREMENT, `ivImageID` int, `ivNodeID` int,'
    . ' `ivGeneration` int DEFAULT 0, `ivState` varchar(32) DEFAULT \'notverified\','
    . ' `ivRequested` int DEFAULT 0, `ivRequestedAt` datetime NULL, UNIQUE (`ivImageID`, `ivNodeID`))');
$pdo->exec('INSERT INTO `images` VALUES (5, 2, NOW() - INTERVAL 1 MINUTE)');

$manager = new ImageVerificationManager();
$waiting = static function (int $node = 31, int $generation = 2): bool {
    return ImageVerificationManager::hasOpenRequestForCopy(5, $node, $generation, [ContentToken::class, 'rows']);
};

$t->check('no copy row or request', !$waiting());
$pdo->exec("INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivRequested`, `ivRequestedAt`)"
    . " VALUES (5, 31, 1, 'verified', " . ImageIntegrity::DUE . ', NOW() - INTERVAL 2 MINUTE)');
$t->check('a request before the capture is not evidence for the current copy', !$waiting());

// Capture checkout uses this writer after advancing the image generation.
// The prior verified result is still stored for generation 1.
$manager->markDue(5, 31);
$t->check('the capture mark puts the current copy in the verification queue', $waiting());
$t->check('an open request is specific to its node and generation', !$waiting(32) && !$waiting(31, 1));

$pdo->exec('UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 2 HOUR');
$t->check('a due mark outside the verifier window is no longer queued', !$waiting());
$manager->markDue(5, 31);
$pdo->exec('UPDATE `imageVerifications` SET `ivGeneration` = 2, `ivState` = \'failed\'');
$t->check('a failure of the current generation takes precedence over a due mark', !$waiting());
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'unavailable\'');
$t->check('an unavailable copy of the current generation does not wait', !$waiting());
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'pending\'');
$t->check('a pending copy with an open verification request waits', $waiting());
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0');
$t->check('a pending state without an open request does not wait', !$waiting());
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\'');
$t->check('a successfully verified copy is no longer waiting', !$waiting());

$t->finish();
