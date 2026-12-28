<?php
/**
 * A WinPE media keeps its own boot menu entry in step with its row (#3104).
 *
 * THE RISK. A new media must show on the boot menu with no work by an
 * administrator. But the sync must not undo an administrator's edit, must
 * not fail a save of the media, and must not let a delete leave an entry
 * that points at deleted media or delete a media that an administrator's
 * own entry boots.
 *
 * WHAT THIS DRIVES. The real WinpeMedia model on a real database, with a
 * fake SFTP session at the file store boundary:
 *  - a new media gets an entry under the WinPE submenu, and the submenu is
 *    made (under Imaging) when it is missing;
 *  - a second media reuses that submenu;
 *  - a rename moves the entry's description, but an administrator's own
 *    wording stays;
 *  - a failed menu sync does not fail the save;
 *  - a delete removes the entry (a hard delete, no recycle bin copy) and
 *    the media;
 *  - a delete is refused while an administrator's entry boots the media,
 *    and the auto entry stays.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/winpe-media-menu-sync-db.test.php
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
    echo "SKIP WinPE media menu sync: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-media-menu-sync-db');
$pdo = namedDbOpen();
require_once __DIR__ . '/lib/winpe-fake-transport.php';

use FOG\Items\Schema;
use FOG\Items\WinpeMedia;
use FOG\Util\WinpeStore;

$t = new FogChecks();

$pdo->exec(
    'CREATE TABLE `pxeMenu` ('
    . '`pxeID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`pxeName` varchar(100) NOT NULL, '
    . '`pxeDesc` longtext NOT NULL, '
    . '`pxeParams` longtext NOT NULL, '
    . '`pxeRegOnly` INT DEFAULT 0 NOT NULL, '
    . '`pxeArgs` varchar(250) NULL, '
    . '`pxeDefault` INT DEFAULT 0 NOT NULL, '
    . "`pxeHotKeyEnable` ENUM('0','1') NOT NULL, "
    . '`pxeKeySequence` VARCHAR(255) NOT NULL, '
    . '`pxeOrder` INT NULL DEFAULT NULL, '
    . '`pxeParentID` mediumint(9) NULL DEFAULT NULL, '
    . '`pxeSubmenu` TINYINT(1) NOT NULL DEFAULT 0, '
    . 'PRIMARY KEY (`pxeID`)) ENGINE=InnoDB'
);
Schema::$namedFile = null;
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
foreach (Schema::namedSteps() as $step) {
    if (in_array($step['id'], ['gh2914-winpe-media', 'gh2914-pxemenu-winpe', 'gh3029-winpe-wim-imaging'], true)) {
        FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $step['run']();
        foreach ($statements as $statement) {
            $exec($statement, $step['id'], $statements);
        }
    }
}
$t->check('the tables exist', [] === $sink->errors);

$menu = static function (string $name) use ($pdo): array {
    $q = $pdo->prepare('SELECT * FROM `pxeMenu` WHERE BINARY `pxeName` = ?');
    $q->execute([$name]);
    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
$mediaRow = static function (int $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT * FROM `winpeMedia` WHERE `wpmID` = ?');
    $q->execute([$id]);
    $got = $q->fetch(\PDO::FETCH_ASSOC);
    return false === $got ? [] : $got;
};
$fake = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake) {
    return $fake;
});
$make = static function (string $name): WinpeMedia {
    $m = (new WinpeMedia())->set('name', $name)->set('description', '');
    $m->save();
    return $m;
};

// Create: the submenu is made under Imaging, the entry under the submenu.
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, "
    . "`pxeHotKeyEnable`, `pxeKeySequence`, `pxeParentID`, `pxeSubmenu`) "
    . "VALUES ('fog.menu.imaging', 'Imaging', '', 2, '0', '', NULL, 1)"
);
$imaging = (int)$pdo->lastInsertId();
$one = $make('Lab PE');
$id1 = (int)$one->get('id');
$sub = $menu('fog.menu.winpe');
$t->check('create: one WinPE submenu is made', 1 === count($sub));
$t->check('create: it is under Imaging', $imaging === (int)($sub[0]['pxeParentID'] ?? 0) && 1 === (int)$sub[0]['pxeSubmenu']);
$entry = $menu(WinpeMedia::menuEntryName($id1));
$t->check('create: the name helper gives fog.winpe.<id>', 'fog.winpe.' . $id1 === WinpeMedia::menuEntryName($id1));
$t->check(
    'create: an entry is made under the submenu for the media',
    1 === count($entry) && (int)$sub[0]['pxeID'] === (int)$entry[0]['pxeParentID']
    && $id1 === (int)$entry[0]['pxeWinpeID'] && 'Lab PE' === $entry[0]['pxeDesc']
    && 0 === (int)$entry[0]['pxeSubmenu'] && null === $entry[0]['pxeOrder']
    && 2 === (int)$entry[0]['pxeRegOnly']
);
$two = $make('Second PE');
$id2 = (int)$two->get('id');
$t->check('a second media reuses the submenu', 1 === count($menu('fog.menu.winpe')));
$t->check('a second media gets its own entry', 1 === count($menu(WinpeMedia::menuEntryName($id2))));

// Rename: the description follows, unless an administrator edited it.
$m = new WinpeMedia($id1);
$m->set('name', 'Lab PE v2')->save();
$t->check('rename: the entry description follows', 'Lab PE v2' === $menu(WinpeMedia::menuEntryName($id1))[0]['pxeDesc']);
$pdo->prepare('UPDATE `pxeMenu` SET `pxeDesc` = ? WHERE `pxeName` = ?')
    ->execute(['My wording', WinpeMedia::menuEntryName($id2)]);
$m = new WinpeMedia($id2);
$m->set('name', 'Second PE v2')->save();
$t->check('rename: an administrator wording stays', 'My wording' === $menu(WinpeMedia::menuEntryName($id2))[0]['pxeDesc']);
$t->check('rename: the media row has the new name', 'Second PE v2' === $mediaRow($id2)['wpmName']);

// A failed menu sync does not fail the save.
$pdo->exec('RENAME TABLE `pxeMenu` TO `pxeMenuAway`');
$three = (new WinpeMedia())->set('name', 'Third PE')->set('description', '');
$saved = $three->save();
$id3 = (int)$three->get('id');
$t->check('a failed menu sync keeps the media save', false !== $saved && $id3 > 0 && [] !== $mediaRow($id3));
$pdo->exec('RENAME TABLE `pxeMenuAway` TO `pxeMenu`');
$t->check('a failed sync leaves no entry', [] === $menu(WinpeMedia::menuEntryName($id3)));
$pdo->exec('DELETE FROM `winpeMedia` WHERE `wpmID` = ' . $id3);

// Delete: the auto entry goes with the media.
$entryBefore = $menu(WinpeMedia::menuEntryName($id1));
$t->check('delete: the auto entry is there first', 1 === count($entryBefore));
$r = (new WinpeMedia($id1))->destroy();
$t->check('delete: the media is deleted', false !== $r && [] === $mediaRow($id1));
$t->check('delete: the auto entry is gone', [] === $menu(WinpeMedia::menuEntryName($id1)));

// Delete is refused while an administrator's entry boots the media.
$pdo->prepare(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, "
    . "`pxeHotKeyEnable`, `pxeKeySequence`, `pxeSubmenu`, `pxeWinpeID`) "
    . "VALUES ('admin pe', 'admin pe', '', 2, '0', '', 0, ?)"
)->execute([$id2]);
$msg = null;
$class = null;
try {
    (new WinpeMedia($id2))->destroy();
} catch (\Throwable $e) {
    $msg = $e->getMessage();
    $class = get_class($e);
}
$t->check(
    'delete: an administrator entry refuses it and is named: ' . (string)$msg,
    \InvalidArgumentException::class === $class && false !== strpos((string)$msg, 'admin pe')
    && false === strpos((string)$msg, WinpeMedia::menuEntryName($id2))
);
$t->check('delete: the refused media stays', [] !== $mediaRow($id2));
$t->check('delete: the auto entry stays on a refusal', 1 === count($menu(WinpeMedia::menuEntryName($id2))));

// Two rows named fog.menu.winpe: no entry, and the save still succeeds.
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` LIKE 'fog.winpe.%' OR `pxeName` = 'admin pe'");
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeHotKeyEnable`, `pxeKeySequence`, `pxeSubmenu`) VALUES ('fog.menu.winpe', 'WinPE', '', 2, '0', '', 1)");
$rowsBefore = count($menu('fog.menu.winpe'));
$four = (new WinpeMedia())->set('name', 'Fourth PE')->set('description', '');
$saved = $four->save();
$id4 = (int)$four->get('id');
$t->check('two submenu rows: the media save succeeds', false !== $saved && $id4 > 0 && [] !== $mediaRow($id4));
$t->check('two submenu rows: no entry is added', [] === $menu(WinpeMedia::menuEntryName($id4)));
$t->check('two submenu rows: no third row', $rowsBefore === count($menu('fog.menu.winpe')) && $rowsBefore > 1);

$t->finish();
