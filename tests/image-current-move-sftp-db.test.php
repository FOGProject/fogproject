<?php
/** The Current move transport uses the real SFTP and SSH operations. */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP current image move SFTP: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Util\ImageMoveFiles;

require_once __DIR__ . '/lib/edit-field-db.php';
efdBoot('movesftp');
require_once __DIR__ . '/lib/store-sshd-rig.php';
[$work, $port, $user] = storeSshdStart('current image move');
$t = new FogChecks();
$ssh = new StoreIdSsh();
$ssh->host = '127.0.0.1';
$ssh->username = $user;
$connected = (bool)$ssh->connect('', $port);
$t->check('native test SSH session connects', $connected);
if (!$connected) {
    $t->finish();
}
$ssh->sftp();

$source = "$work/source";
$target = "$work/target";
mkdir("$source/win11", 0755, true);
mkdir("$target/dev", 0755, true);
file_put_contents("$source/win11/d1p1.img", str_repeat('Current image data', 70000));
mkdir("$source/win11/empty");
$stage = "$target/dev/.fog-move-fixture/current";
$files = new ImageMoveFiles($ssh, static function (): void {});
$manifest = $files->manifest("$source/win11");
$stats = $ssh->currentMoveFilesystem($target);
$ssh->assertCurrentMoveMounts($target, "$target/win11");
$t->check('the real SFTP manifest contains bytes and empty directories', $manifest['empty'] === null
    && $manifest['d1p1.img'] === [filesize("$source/win11/d1p1.img"), hash_file('sha256', "$source/win11/d1p1.img")]);
$files->stage("$source/win11", "$target/win11", $stage, $manifest, $stats['free']);
$ssh->syncCurrentMove($target);
$hash = ImageMoveFiles::digest($manifest);
$files->publish($stage, "$target/win11", $hash);
$files->publish($stage, "$target/win11", $hash);
$t->check('the real transport publishes and can replay a completed rename', $files->manifest("$target/win11") === $manifest);
$t->check('staging and publication leave all source files intact', $files->manifest("$source/win11") === $manifest);
mkdir("$target/blocked");
mkdir("$target/replacement");
try {
    $ssh->publishCurrentMove("$target/replacement", "$target/blocked");
    $t->check('publication cannot replace an unrelated destination folder', false);
} catch (\RuntimeException $error) {
    $t->check('publication cannot replace an unrelated destination folder', is_dir("$target/replacement") && is_dir("$target/blocked"));
}
$ssh->disconnect();
$t->finish();
