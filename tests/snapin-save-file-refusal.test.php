<?php
/**
 * Snapin::save() refuses a file name that is not one plain name (#2336).
 *
 * The replicator copies a snapin as root from snapinpath/file, so a name
 * like ../../tftpboot/ipxe.efi writes outside the node's snapin folder. The
 * check runs for a new row or a changed file, through the real save() and a
 * database that holds one stored row. A stored row with an odd name still
 * saves its other fields.
 *
 * Usage: php tests/snapin-save-file-refusal.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-save-file-refusal');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// Snapin 5 is stored with a name that rule A refuses, as a database edit
// would leave it.
$snapinRow = [
    'sID' => 5, 'sName' => 'Stored', 'sDesc' => '', 'sFilePath' => 'a/b',
    'sArgs' => '', 'sCreateDate' => '2026-12-02 00:00:00', 'sCreator' => '',
    'sReboot' => 0, 'sShutdown' => 0, 'sRunWith' => '', 'sRunWithArgs' => '',
    'snapinProtect' => 0, 'sEnabled' => 1, 'sReplicate' => 1, 'sHideLog' => 0,
    'sBeforeSoftware' => 0, 'sOS' => '', 'sTimeout' => 0, 'sReturnCodes' => '',
    'sPackType' => 0, 'sHash' => '', 'sSize' => 0, 'sAnon3' => '',
    'sRerunLimit' => 0,
];
$db->responder = function ($sql, $params) use ($snapinRow) {
    if (preg_match('/FROM `snapins`.*WHERE `sID`/s', $sql)) {
        return $snapinRow;
    }
    return null;
};

/**
 * The refusal message, 'wrote' when the snapin row was written, or ''.
 *
 * @param callable $build Builds the Snapin.
 *
 * @return string
 */
$save = function (callable $build) use ($db) {
    $db->log = [];
    $message = '';
    try {
        $build()->save();
    } catch (\InvalidArgumentException $e) {
        $message = $e->getMessage();
    }
    $wrote = (bool)preg_grep('/^\s*(INSERT|UPDATE|REPLACE)\b.*`snapins`/is', $db->log);
    return $wrote ? 'wrote' : $message;
};
$newSnapin = function ($file) {
    return function () use ($file) {
        return (new FOG\Items\Snapin())
            ->set('name', 'New snapin')
            ->set('file', $file);
    };
};

foreach (['a/b', '../x', '..', '.', 'a\\b', "a\0b", '/etc/shadow'] as $file) {
    $why = $save($newSnapin($file));
    $t->check(
        sprintf('Snapin::save() refuses a new snapin with file %s', json_encode($file)),
        0 === strpos($why, 'The snapin file name ') && 'wrote' !== $why
    );
}
$t->check(
    'Snapin::save() refuses with a 400 InvalidArgumentException, like Image::save()',
    (function () use ($newSnapin) {
        try {
            $newSnapin('a/b')()->save();
        } catch (\InvalidArgumentException $e) {
            return 400 === $e->getCode();
        }
        return false;
    })()
);
// A control character in the file or the name would split the lftp script.
$t->check(
    'Snapin::save() refuses a new snapin with a newline in the file',
    0 === strpos($save($newSnapin("a\nb")), 'The snapin file name a\\nb has a control character.')
);
$t->check(
    'Snapin::save() refuses a new snapin with a newline in the name',
    'The snapin name x\\n!echo INJECTED # has a control character.' === $save(function () {
        return (new FOG\Items\Snapin())
            ->set('name', "x\n!echo INJECTED #")
            ->set('file', 'setup.exe');
    })
);
$t->check(
    'changing a stored snapin to a name with a newline is refused',
    'The snapin name a\\rb has a control character.' === $save(function () {
        return (new FOG\Items\Snapin(5))->set('name', "a\rb");
    })
);
foreach (['openssl.exe', 'ssl', 'setup.msi'] as $file) {
    $t->check(
        sprintf('Snapin::save() writes a new snapin with file %s', $file),
        'wrote' === $save($newSnapin($file))
    );
}
$t->check(
    'an unrelated save of a stored row with an odd file name does not check the unchanged file',
    'wrote' === $save(function () {
        return (new FOG\Items\Snapin(5))->set('name', 'Renamed');
    })
);
$t->check(
    'changing a stored row to a refused file name is refused',
    0 === strpos(
        $save(function () {
            return (new FOG\Items\Snapin(5))->set('file', '../x');
        }),
        'The snapin file name ../x '
    )
);
$t->check(
    'changing a stored row to a plain file name saves',
    'wrote' === $save(function () {
        return (new FOG\Items\Snapin(5))->set('file', 'setup.exe');
    })
);

$t->finish();
