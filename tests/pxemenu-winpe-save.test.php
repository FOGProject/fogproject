<?php
/**
 * Saving a WinPE menu entry (#2914): PXEMenuOptions::save() checks the media.
 *
 * THE RISK. pxeMenu.pxeWinpeID is a foreign key. An id that names no media
 * must be refused with a 400 before any write, on every path that saves an
 * entry (the add and edit forms and the REST routes all call save()), not as
 * a database error. A blank value must store NULL, not 0, so the entry stays
 * an ordinary one. A submenu must not be a WinPE entry: it never runs a
 * script, and a hidden one would hide its children.
 *
 * Runs the real model over the harness fake database, with media 3 present
 * and media 99 absent.
 *
 * Usage: php tests/pxemenu-winpe-save.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('pxemenu-winpe-save');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

use FOG\Items\PXEMenuOptions;
use FOG\Router\HTTPResponseCodes;

/**
 * The writes the fake database saw. A class with methods, so the static
 * analyzer does not narrow a plain array to the literal it started as.
 */
class WinpeSaveLog
{
    /** @var array */
    private $rows = [];

    /**
     * @param array $row one write's bound values
     *
     * @return void
     */
    public function add(array $row)
    {
        $this->rows[] = $row;
    }

    /**
     * @return void
     */
    public function clear()
    {
        $this->rows = [];
    }

    /**
     * @return mixed the first write, or null
     */
    public function first()
    {
        return $this->rows[0] ?? null;
    }
}
$written = new WinpeSaveLog();
/** The one stored entry. */
$stored = [
    'pxeID' => 5, 'pxeName' => 'old', 'pxeDesc' => '', 'pxeParams' => '',
    'pxeRegOnly' => 2, 'pxeArgs' => null, 'pxeDefault' => 0,
    'pxeHotKeyEnable' => 0, 'pxeKeySequence' => '', 'pxeOrder' => null,
    'pxeSubmenu' => 0, 'pxeParentID' => null, 'pxeWinpeID' => null,
];
$db->responder = function ($sql, $p) use ($written, $stored) {
    $p = (array)$p;
    if (0 === strpos($sql, 'SELECT `pxeMenu`.* FROM `pxeMenu`')) {
        return 5 === (int)($p[':id'] ?? 0) ? $stored : [];
    }
    if (0 === strpos($sql, 'SELECT `winpeMedia`.* FROM `winpeMedia`')) {
        // Media 1 exists too, so a JSON true read as '1' would find a row.
        $mid = (int)($p[':id'] ?? 0);
        return (3 === $mid || 1 === $mid)
            ? [
                'wpmID' => $mid, 'wpmName' => 'pe' . $mid, 'wpmDescription' => '',
                'wpmBcdSHA256' => '', 'wpmBcdSize' => 0,
                'wpmSdiSHA256' => '', 'wpmSdiSize' => 0,
                'wpmWimSHA256' => '', 'wpmWimSize' => 0,
                'wpmCreatedTime' => '2026-12-16 00:00:00', 'wpmCreatedBy' => '',
                'wpmWimImaging' => 0
            ]
            : [];
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenu`')
        || (0 === strpos($sql, 'UPDATE `pxeMenu` SET')
            && false !== strpos($sql, ':fog_pk_id'))
    ) {
        $written->add($p);
        return [];
    }
    return null;
};

/**
 * Saves entry $id (0 is a new one) with the fields set.
 *
 * @return array [thrown exception or null, the write or null]
 */
$save = function ($id, array $fields) use ($written) {
    $item = new PXEMenuOptions($id ?: '');
    if (!$id) {
        $item->set('name', 'fog.winpe');
    }
    foreach ($fields as $k => $v) {
        $item->set($k, $v);
    }
    $written->clear();
    try {
        $item->save();
    } catch (\InvalidArgumentException $e) {
        return [$e, $written->first()];
    }
    return [null, $written->first()];
};
/**
 * The winpeID the save wrote: its value, or 'nothing written'.
 */
$wrote = function ($id, array $fields) use ($save) {
    list($thrown, $w) = $save($id, $fields);
    if (null !== $thrown || null === $w) {
        return 'nothing written';
    }
    foreach ([':pxeWinpeID_insert', ':pxeWinpeID_set'] as $key) {
        if (array_key_exists($key, $w)) {
            return $w[$key];
        }
    }
    return 'nothing written';
};

$t->check('a new entry may name media that exists', 3 === $wrote(0, ['winpeID' => 3]));
$t->check('the id may be posted as a string', 3 === $wrote(0, ['winpeID' => '3']));
foreach ([null, '', '  ', 0, '0'] as $blank) {
    $t->check(
        'blank media ' . json_encode($blank) . ' is stored as NULL',
        null === $wrote(0, ['winpeID' => $blank])
    );
}

// An id that names no media is a 400 and writes nothing.
foreach ([99, '99', 'abc', '-3', '1.5', '3 or 1', [3], true] as $bad) {
    list($thrown, $w) = $save(0, ['winpeID' => $bad]);
    $t->check(
        'media ' . json_encode($bad) . ' is refused with a 400 and writes nothing',
        $thrown instanceof \InvalidArgumentException
        && HTTPResponseCodes::HTTP_BAD_REQUEST === $thrown->getCode()
        && null === $w
    );
}
// The same on an edit of a stored entry.
list($thrown, $w) = $save(5, ['winpeID' => 99]);
$t->check(
    'an edit naming media that does not exist is refused with a 400',
    $thrown instanceof \InvalidArgumentException
    && HTTPResponseCodes::HTTP_BAD_REQUEST === $thrown->getCode() && null === $w
);
$t->check('an edit may name media that exists', 3 === $wrote(5, ['winpeID' => 3]));

// A submenu cannot be a WinPE entry, in either order of the two fields.
list($thrown, $w) = $save(0, ['winpeID' => 3, 'submenu' => 1]);
$t->check(
    'a submenu naming media is refused with a 400',
    $thrown instanceof \InvalidArgumentException
    && HTTPResponseCodes::HTTP_BAD_REQUEST === $thrown->getCode() && null === $w
);
list($thrown, $w) = $save(0, ['submenu' => 1, 'winpeID' => 3]);
$t->check('the same with submenu set first', $thrown instanceof \InvalidArgumentException && null === $w);
$t->check('a submenu with no media saves', 'nothing written' !== (function () use ($save) {
    list($thrown, $w) = $save(0, ['submenu' => 1, 'winpeID' => '']);
    return null === $thrown && null !== $w ? 'wrote' : 'nothing written';
})());

$t->finish();
