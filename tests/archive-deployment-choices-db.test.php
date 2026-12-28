<?php
/**
 * No form or menu offers an archived generation that FOG refuses for its
 * engine (#3718). The same rows go through each list and through the refusal
 * of a hostless task. FOG_TEST_DSN points to the disposable test database host.
 */

use FOG\Boot\IpxeBootMenu;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Managers\ImageArchiveManager;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\TaskHandling\BootToken;
use FOG\Util\ImageGenerations;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive deployment choices: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$db = nodeReportRigOpen('archive_choices');
$checks = new FogChecks();
nodeReportRigNode($db, 1, 1, true);
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1');
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
$db->exec("INSERT INTO globalSettings (settingKey, settingValue)
    VALUES ('FOG_UUID', 'archive-choices'), ('FOG_PXE_ARCHIVE_DEPLOY', '1')");
$db->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'operator', 'fixture')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['*']]);

// The generations of image 10 (Partclone now) and image 11 (WIM now) are the
// same. Image 12 is WIM now and has only WIM generations. Image 13 has none.
$recorded = [
    0 => '{"engine":"partclone","imageTypeID":1}',
    1 => '{"engine":"wim","imageTypeID":1}',
    2 => null,
    3 => '{"engine":"partclone"',
    4 => '',
    5 => '5',
    6 => '{"imageTypeID":1}',
    7 => '{"engine":null}',
];
$archive = $db->prepare("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)
    VALUES (?, ?, 1, 'archived', ?)");
$file = $db->prepare("INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
    VALUES (?, ?, 'd1p1.img', 1048576, REPEAT('a', 64), NOW())");
foreach ([10 => 'partclone', 11 => 'wim', 12 => 'wim', 13 => 'wim'] as $id => $engine) {
    nodeReportRigImage($db, $id, 9);
    $db->prepare('UPDATE images SET imageEngine = ?, imageOSID = 1 WHERE imageID = ?')->execute([$engine, $id]);
    foreach (12 === $id ? [1 => $recorded[1], 2 => null] : (13 === $id ? [] : $recorded) as $generation => $settings) {
        $archive->execute([$id, $generation, $settings]);
        $file->execute([$id, $generation]);
    }
}
// A generation that is not archived yet stays out, whatever its engine.
$db->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)
    VALUES (10, 8, 1, 'pending', '{\"engine\":\"partclone\"}')");

$archives = new ImageArchiveManager();
$same = static function (string $name, $expected, $got) use ($checks): void {
    $checks->check($name . '; got ' . json_encode($got), $expected === $got);
};
$same(
    'a Partclone image offers its Partclone generations, and those that record no engine',
    [7 => true, 6 => true, 2 => false, 0 => true],
    $archives->deploymentChoices(10)
);
$same(
    'a WIM image offers only the generation that recorded Partclone',
    [0 => true],
    $archives->deploymentChoices(11)
);
$same('a WIM image with only WIM generations offers none', [], $archives->deploymentChoices(12));

// The three forms.
$private = static function (string $class, string $method): \ReflectionMethod {
    $reflected = new \ReflectionMethod($class, $method);
    $reflected->setAccessible(true);
    return $reflected;
};
$values = static function (string $html): array {
    preg_match_all('/<option value="([^"]+)"/', $html, $found);
    return $found[1];
};
$deployForm = $private(HostManagement::class, 'archiveChoices');
$multicastForm = $private(HostManagement::class, 'multicastArchiveSelect');
$offers = [
    10 => ['current', 'archive:7', 'archive:6', 'archive:2', 'archive:0'],
    11 => ['current', 'archive:0'],
    12 => ['current'],
];
foreach ($offers as $id => $expected) {
    $same("the Deploy form of image $id", $expected, array_keys($deployForm->invoke(null, $id)));
    $same("the host Multi-Cast form of image $id", $expected, $values((string)$multicastForm->invoke(null, $id)));
}
$checks->check(
    'with no generation left, both host forms are those of an image with no archive',
    $deployForm->invoke(null, 12) === $deployForm->invoke(null, 13)
    && $multicastForm->invoke(null, 12) === $multicastForm->invoke(null, 13)
);
preg_match('/data-multicast-generations="([^"]*)"/', ImageManagement::multicastGenerationSelect(), $found);
$catalog = array_map('array_keys', (array)json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true));
$catalog = array_map(static function (array $generations): array {
    sort($generations);
    return $generations;
}, $catalog);
ksort($catalog);
$same(
    'the image Multi-Cast form',
    [10 => ['archive:0', 'archive:2', 'archive:6', 'archive:7'], 11 => ['archive:0']],
    $catalog
);

// The PXE archive menu.
$menu = new class extends IpxeBootMenu {
    public function __construct()
    {
        $this->_kernel = $this->_storage = '';
    }
};
$url = new \ReflectionProperty(IpxeBootMenu::class, '_booturl');
$url->setAccessible(true);
$url->setValue($menu, 'http://fog.test/fog');
$pxe = $private(IpxeBootMenu::class, '_pxeArchiveMenu');
$pxeItems = static function (int $id) use ($menu, $pxe): array {
    ob_start();
    $shown = $pxe->invoke($menu, new Image($id), []);
    preg_match_all('/^item (\d+) /m', (string)ob_get_clean(), $items);
    $items = array_map('intval', $items[1]);
    sort($items);
    return [$shown, $items];
};
$same('the PXE menu of a Partclone image', [true, [0, 2, 6, 7]], $pxeItems(10));
$same('the PXE menu of a WIM image', [true, [0]], $pxeItems(11));
$same('no PXE menu with no generation left', [false, []], $pxeItems(12));

// The refusal agrees with the list. Unreadable settings stop the task with
// the error of the JSON, as before.
$refusal = static function (int $id, int $generation): string {
    try {
        BootToken::issueArchive(
            new Image($id), new StorageNode(1), $generation, '02:37:18:00:00:01',
            'archive choices', 'x86_64', false, false, false
        );
        return '';
    } catch (DeployRefused $error) {
        return $error->getMessage();
    } catch (\JsonException $error) {
        return 'unreadable';
    }
};
$engine = 'The archived generation does not support native unicast deployment';
$unreadable = [1 => $engine, 3 => 'unreadable', 4 => 'unreadable', 5 => $engine];
$expected = [
    10 => [0 => '', 2 => '', 6 => '', 7 => ''] + $unreadable,
    11 => [0 => '', 2 => $engine, 6 => $engine, 7 => $engine] + $unreadable,
];
foreach ($expected as $id => $texts) {
    foreach ($texts as $generation => $text) {
        $same("image $id, generation $generation: the answer of a task", $text, $refusal($id, $generation));
        $checks->check(
            "image $id, generation $generation: it is offered only when a task takes it",
            ('' === $text) === array_key_exists($generation, $archives->deploymentChoices($id))
        );
    }
}

// The Generations tab keeps every generation, for a restore and a delete.
$listed = array_column(ImageGenerations::listFor(12)['generations'], 'generation');
sort($listed);
$same('the Generations tab still lists the WIM generations', [1, 2], $listed);
$checks->finish();
