<?php
/**
 * Image Verify gives a result for a folder with a file name that the database
 * cannot hold (#3469).
 *
 * fileHashes.fhPath and imageManifestFiles.imfPath are utf8mb3. A name that is
 * not UTF-8, or that has a character above U+FFFF, was refused with error
 * 1366: the pass ended, the image stayed Pending, and the images after it were
 * not verified. This runs the real ImageVerify::serveImage(), FileHashCache and
 * managers on real files and a real database in strict mode.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-verify-odd-names-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Service\ImageVerify;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image verify odd names: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('verify-names');
$t = new FogChecks();
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
foreach (['IMAGEVERIFYREADLIMIT' => '0', 'IMAGEVERIFYREPAIR' => '0'] as $key => $value) {
    $pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('$key', '$value')");
}

$root = (string)tempnam(sys_get_temp_dir(), 'fogverify');
unlink($root);
register_shutdown_function(static function () use ($root) {
    exec('rm -rf ' . escapeshellarg($root));
});

$put = static function ($file, $text) {
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $text);
    // hashFor() does not hash a file younger than a minute.
    touch($file, time() - 3600);
};
// An administrator's request for image $id at generation 1.
$serve = static function ($id, $folder, $generation = 1, $flag = 1, $tick = false) use ($pdo, $root) {
    $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $id");
    $pdo->exec("INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivRequested`) VALUES ($id, 1, 'pending', $flag)");
    $thrown = '';
    try {
        ob_start();
        ImageVerify::serveImage(
            new ImageVerificationManager(),
            new ImageManifestFileManager(),
            1,
            $id,
            "img$id",
            $generation,
            $folder,
            $root,
            true,
            static function () {
                return true;
            },
            $tick,
            'node1'
        );
    } catch (\Throwable $e) {
        $thrown = $e->getMessage();
    } finally {
        ob_end_clean();
    }
    $row = (array)$pdo->query("SELECT * FROM `imageVerifications` WHERE `ivImageID` = $id")->fetch(\PDO::FETCH_ASSOC);
    return [(string)$row['ivState'], (string)$row['ivMessage'], (string)$row['ivFailures'], $thrown];
};

$id = 0;
foreach (["not UTF-8" => "caf\xE9n.img", 'above U+FFFF' => "disk\u{1F600}.img"] as $what => $name) {
    // The file is there when the first pass would record the manifest.
    $id++;
    $folder = "$root/img$id";
    $put("$folder/d1.img", 'one');
    $put("$folder/$name", 'odd');
    list($state, $message, , $thrown) = $serve($id, $folder);
    $t->check("$what: no error, got $thrown", '' === $thrown);
    $t->check(
        "$what: no manifest is recorded, and the result names the file, got $state: $message",
        'unavailable' === $state && false !== strpos($message, '.img') && false !== strpos($message, 'Rename')
        && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = $id")->fetchColumn()
    );

    // An image from before FOG kept manifests: the request of an administrator,
    // then the full pass, which has no flag. And a scheduled look (3).
    foreach (['a request' => [0, 1, false], 'the full pass' => [0, 0, false], 'a scheduled look' => [1, 3, true]] as $pass => $how) {
        list($state, $message, , $thrown) = $serve($id, $folder, ...$how);
        $t->check(
            "$what: $pass names the file and is recorded, got $state: $message $thrown",
            'unavailable' === $state && false !== strpos($message, 'Rename')
            && 0 === (int)$pdo->query("SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = $id")->fetchColumn()
        );
    }

    // The file arrives after the manifest was recorded.
    $id++;
    $folder = "$root/img$id";
    $put("$folder/d1.img", 'one');
    list($state, , , $thrown) = $serve($id, $folder);
    $t->check("$what: the image without the file is verified, got $state $thrown", 'verified' === $state);
    $put("$folder/$name", 'odd');
    list($state, , $failures, $thrown) = $serve($id, $folder);
    $items = json_decode($failures, true)['items'] ?? [];
    $t->check(
        "$what: a later file fails the image as an extra file, got $state $failures $thrown",
        '' === $thrown && 'failed' === $state && 1 === count($items) && 'extra' === $items[0]['problem']
    );
    $text = (string)$pdo->query("SELECT GROUP_CONCAT(`alText`) FROM `auditLog` WHERE `alSubjectID` = $id")->fetchColumn();
    $t->check("$what: the audit row names the file, got $text", false !== strpos($text, 'extra "') && false !== strpos($text, '.img"'));
}
$t->check(
    'the files with a good name are cached, the others are not',
    '4,0' === implode(',', (array)$pdo->query(
        "SELECT SUM(`fhPath` LIKE '%d1.img'), SUM(`fhPath` NOT LIKE '%d1.img') FROM `fileHashes`"
    )->fetch(\PDO::FETCH_NUM))
);
// An accent and a Chinese name fit in the column, so nothing changes for them.
$folder = "$root/plain";
$put("$folder/caf\u{E9}.img", 'x');
$put("$folder/\u{78C1}\u{76D8}.img", 'y');
list($state, $message, , $thrown) = $serve(9, $folder);
$t->check("a name in another language is verified, got $state $message $thrown", 'verified' === $state);

$t->finish();
