<?php
/**
 * The signed operation transferCheck: the main server answers whether an
 * image transfer grant that a storage node serves still passes (#2998, ADR
 * 0055, ADR 0063).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() against a scratch
 * database. Key A is bound to node 1, the node that serves the grants. For
 * each case it checks the answer:
 *  - allowed true: a live grant of node 1 for its image, minted by a live API
 *    token that holds imagetransfer.pull;
 *  - allowed false: the API token is disabled, the grant expired, the grant is
 *    for another image, the grant names node 2 (not a record of key A), the
 *    token is unknown;
 *  - refused: a field the operation does not know, a token of the wrong shape.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_xfer_<pid>.
 *
 * Usage: php tests/node-transfer-check-db.test.php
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
    echo "SKIP node transfer check: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\NodeWrites;

$pdo = nodeReportRigOpen('xfer');
$t = new FogChecks();
NodeWrites::useForTest(null, false);
// The owner of the API token holds '*', as the content.php child of
// api-imagetransfer-db.test.php gives it.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-xfer-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const XFER_PATH = '/fog/service/nodereport.php';
$GLOBALS['clock'] = 1800000000;

nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 2, 2, true, '10.0.0.2');
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
NodeIdentity::enroll([1], $pemA);
nodeReportRigImage($pdo, 10, 1, 1);
nodeReportRigImage($pdo, 11, 1, 1);
$pdo->exec('UPDATE `images` SET `imageAllowRemotePull` = 1 WHERE `imageID` IN (10, 11)');

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'xfer-owner', 'x')");
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atID`, `atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (?, 1, ?, ?, ?, ?)'
)->execute([1, 'pull', hash('sha256', 'fog_x_pull'), 1, '["imagetransfer.pull"]']);
$pdo->prepare(
    'INSERT INTO `apiTokens` (`atID`, `atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (?, 1, ?, ?, ?, ?)'
)->execute([2, 'off', hash('sha256', 'fog_x_off'), 0, '["imagetransfer.pull"]']);

$tok = [];
foreach (['live', 'disabled', 'expired', 'otherImage', 'otherNode'] as $name) {
    $tok[$name] = bin2hex(random_bytes(32));
}
$grant = $pdo->prepare(
    'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`)'
    . ' VALUES (?, ?, 1, ?, ?, ?)'
);
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$past = gmdate('Y-m-d H:i:s', time() - 3600);
$grant->execute([hash('sha256', $tok['live']), 10, 1, 1, $future]);
$grant->execute([hash('sha256', $tok['disabled']), 10, 1, 2, $future]);
$grant->execute([hash('sha256', $tok['expired']), 10, 1, 1, $past]);
$grant->execute([hash('sha256', $tok['otherImage']), 11, 1, 1, $future]);
$grant->execute([hash('sha256', $tok['otherNode']), 10, 2, 1, $future]);

/**
 * Sends one transferCheck as node 1's key; returns its result.
 */
function xferOne(array $op): array
{
    global $fileA, $fpA;
    $now = ++$GLOBALS['clock'];
    list($h, $b) = nodeReportRigRequest($fileA, $fpA, XFER_PATH, ['ops' => [$op]], $now);
    list($code, $out) = NodeReportEndpoint::handle($h, 'POST', XFER_PATH, $b, $now);
    return 200 === $code ? $out['results'][0] : ['ok' => false, 'error' => "HTTP $code"];
}
$check = static function (string $token, int $image) {
    return xferOne(['op' => 'transferCheck', 'token' => $token, 'image' => $image]);
};

$r = $check($tok['live'], 10);
$t->check('a live grant of the node: ok and allowed', true === $r['ok'] && true === $r['allowed']);
$r = $check($tok['disabled'], 10);
$t->check('a grant of a disabled API token is allowed false', true === $r['ok'] && false === $r['allowed']);
$pdo->exec('UPDATE `apiTokens` SET `atEnabled` = 0 WHERE `atID` = 1');
$r = $check($tok['live'], 10);
$t->check('the live grant stops when its API token is disabled', true === $r['ok'] && false === $r['allowed']);
$pdo->exec('UPDATE `apiTokens` SET `atEnabled` = 1 WHERE `atID` = 1');
$r = $check($tok['live'], 10);
$t->check('and passes again when it is enabled', true === $r['ok'] && true === $r['allowed']);
$pdo->exec('UPDATE `images` SET `imageAllowRemotePull` = 0 WHERE `imageID` = 10');
$r = $check($tok['live'], 10);
$t->check('the box of the image is read on every check', true === $r['ok'] && false === $r['allowed']);
$pdo->exec('UPDATE `images` SET `imageAllowRemotePull` = 1 WHERE `imageID` = 10');
$r = $check($tok['expired'], 10);
$t->check('an expired grant is allowed false', true === $r['ok'] && false === $r['allowed']);
$r = $check($tok['otherImage'], 10);
$t->check('a grant for another image is allowed false', true === $r['ok'] && false === $r['allowed']);
$r = $check($tok['otherNode'], 10);
$t->check('a grant that names a node outside the key is allowed false', true === $r['ok'] && false === $r['allowed']);
$r = $check(bin2hex(random_bytes(32)), 10);
$t->check('an unknown token is allowed false', true === $r['ok'] && false === $r['allowed']);
$r = $check('not-a-token', 10);
$t->check('a token of the wrong shape is refused', false === $r['ok']);
$r = xferOne(['op' => 'transferCheck', 'token' => $tok['live'], 'image' => 10, 'extra' => 1]);
$t->check('an unknown field is refused', false === $r['ok']);
$r = xferOne(['op' => 'transferCheck', 'token' => $tok['live'], 'image' => 'ten']);
$t->check('an image that is not a number is refused', false === $r['ok']);

$t->finish();
