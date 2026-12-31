<?php
/**
 * Asks for a dead folder, and ends with the session open (#4177).
 *
 * tests/store-hang-db.test.php runs it: the end of PHP must not wait for the
 * command that hangs on the node.
 *
 * Usage: php store-hang-child.php <folder of the rig> <port> <folder>
 */

require __DIR__ . '/fog-test-harness.php';

use FOG\Service\NodeWrites;
use FOG\Util\StoreId;

FogTestHarness::boot('store-hang-child');
require_once __DIR__ . '/store-sshd-rig.php';
$db = FogTestHarness::fakeDb();
$db->pdo->rowCount = 0;
NodeWrites::useForTest(null, false);
StoreIdSsh::$work = $argv[1];
StoreIdSsh::$user = posix_getpwuid(posix_geteuid())['name'];
StoreIdSsh::$isOld = true;
StoreIdSsh::$limit = 2;
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdSsh());
$ssh = StoreId::connect((object)['user' => StoreIdSsh::$user, 'pass' => '', 'ip' => '127.0.0.1', 'sshport' => (int)$argv[2]]);
$ssh->sftp_lstat('/');
$ssh->checkAnswers($argv[3]);
echo $ssh->isStuck() ? "stuck\n" : "not stuck\n";
FogTestHarness::markVerdict();
