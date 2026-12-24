<?php
/**
 * WinPE boot media: what is accepted, and where it is written (#2914).
 *
 * THE RISK. A person with winpe.create uploads files that a client boots with
 * no login. If the name the browser sends reached a path, an upload named
 * ../../x.php could write outside the media folder. If a file were accepted
 * by its name, a PHP file named boot.wim would be stored and served. If a
 * failed upload left a half-written set, a client would boot a broken one.
 *
 * WHAT THIS PINS, with no database and no server (a fake WinpeTransport takes
 * the place of the SFTP session, and records every remote path it is given):
 *  - a file is accepted by its first bytes: regf, $SDI0001, MSWIM and three
 *    zero bytes; a PHP file, a swapped file, an empty file and a short file
 *    are refused whatever they are named;
 *  - the paths built are always <base>/winpe/<int>/<fixed name>, for an id
 *    and a key, and the page code takes no file name at all;
 *  - collectUploads ignores the name the browser sent, whatever it is (a
 *    traversal, a path inside the name, a NUL byte), and refuses a broken or
 *    foreign upload;
 *  - install writes only fixed paths with the temporary suffix, renames them
 *    into place, and a failure at any step puts the old files back (or
 *    removes the new ones) and leaves no temporary file;
 *  - a rollback that fails says so with ROLLBACK_FAILED;
 *  - remove asks for the folder of the id and nothing else.
 *
 * Usage: php tests/winpe-store.test.php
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

use FOG\Util\WinpeStore;

FogTestHarness::boot('winpe-store');
require_once __DIR__ . '/lib/winpe-fake-transport.php';
$t = new FogChecks();

$dir = sys_get_temp_dir() . '/winpe-store-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$make = static function (string $name, string $bytes) use ($dir): string {
    $path = $dir . '/' . $name;
    file_put_contents($path, $bytes);
    return $path;
};
$good = [
    'bcd' => $make('good-bcd', "regf" . str_repeat("\1", 64)),
    'sdi' => $make('good-sdi', '$SDI0001' . str_repeat("\2", 64)),
    'wim' => $make('good-wim', "MSWIM\0\0\0" . str_repeat("\3", 64)),
];

// --- content, not name ---------------------------------------------------------
foreach ($good as $key => $path) {
    $t->check("the $key file with the right first bytes is accepted", null === WinpeStore::refusal($key, $path));
}
$php = $make('boot.wim', "<?php system(\$_GET['c']); ?>");
$t->check('a PHP file named boot.wim is refused as the wim', null !== WinpeStore::refusal('wim', $php));
$t->check('the same PHP file is refused as the bcd', null !== WinpeStore::refusal('bcd', $php));
$t->check('the same PHP file is refused as the sdi', null !== WinpeStore::refusal('sdi', $php));
$t->check('a wim sent as the bcd is refused', null !== WinpeStore::refusal('bcd', $good['wim']));
$t->check('a bcd sent as the sdi is refused', null !== WinpeStore::refusal('sdi', $good['bcd']));
$t->check('an sdi sent as the wim is refused', null !== WinpeStore::refusal('wim', $good['sdi']));
$t->check('an empty file is refused', null !== WinpeStore::refusal('bcd', $make('empty', '')));
$t->check('a file shorter than its signature is refused', null !== WinpeStore::refusal('wim', $make('short', 'MSWIM')));
$t->check('a wim signature without its three zero bytes is refused', null !== WinpeStore::refusal('wim', $make('nonul', 'MSWIMxxx')));
$t->check('a file that does not exist is refused', null !== WinpeStore::refusal('bcd', $dir . '/nope'));
$t->check('an unknown key is refused', null !== WinpeStore::refusal('exe', $good['bcd']));

// --- paths ---------------------------------------------------------------------
$base = '/opt/fog';
$t->check(
    'the three paths are <base>/winpe/<id>/<fixed name>',
    '/opt/fog/winpe/42/bcd' === WinpeStore::path($base, 42, 'bcd')
    && '/opt/fog/winpe/42/boot.sdi' === WinpeStore::path($base, 42, 'sdi')
    && '/opt/fog/winpe/42/boot.wim' === WinpeStore::path($base, 42, 'wim')
);
$t->check('a trailing slash on the base changes nothing', '/opt/fog/winpe/7/bcd' === WinpeStore::path('/opt/fog/', 7, 'bcd'));
foreach (['../x', 'boot.wim/../../a', '', "bcd\0", 'BCD', 'boot.wim', '../../x.php'] as $badKey) {
    $threw = false;
    try {
        WinpeStore::path($base, 1, $badKey);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $t->check('path() refuses the key ' . json_encode($badKey), $threw);
}
foreach ([0, -1] as $badId) {
    $threw = false;
    try {
        WinpeStore::mediaDir($base, $badId);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $t->check("mediaDir() refuses the id $badId", $threw);
}

// --- collectUploads ignores the name ------------------------------------------
$hostile = ['../../x.php', 'boot.wim/../../a', "evil\0.php", '/etc/passwd', 'C:\\x\\boot.wim', '../bcd'];
foreach ($hostile as $name) {
    $files = [];
    foreach (WinpeStore::KEYS as $key) {
        $files[WinpeStore::FIELDS[$key]] = [
            'name' => $name,
            'type' => 'application/octet-stream',
            'tmp_name' => $good[$key],
            'error' => UPLOAD_ERR_OK,
            'size' => 100,
        ];
    }
    $got = WinpeStore::collectUploads($files, static function () {
        return true;
    });
    $t->check(
        'the name ' . json_encode($name) . ' never reaches the result: only the three temporary files do',
        $got === $good
    );
    $fake = new WinpeFakeTransport();
    WinpeStore::install($fake, $base, 9, $got);
    $paths = $fake->touchedPaths();
    $allowed = true;
    foreach ($paths as $p) {
        if (!preg_match('#^/opt/fog/winpe/9/(bcd|boot\.sdi|boot\.wim)(\.fogupload-[0-9a-f]{12}|\.fogold-[0-9a-f]{12})?$#', $p)
            && '/opt/fog/winpe/9' !== $p
        ) {
            $allowed = false;
        }
    }
    $t->check('every remote path for the name ' . json_encode($name) . ' is a fixed path', [] !== $paths && $allowed);
    $t->check(
        'the three fixed files exist after the install for ' . json_encode($name),
        $fake->has('/opt/fog/winpe/9/bcd') && $fake->has('/opt/fog/winpe/9/boot.sdi') && $fake->has('/opt/fog/winpe/9/boot.wim')
    );
}

$threw = static function (callable $fn): ?string {
    try {
        $fn();
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return null;
};
$entry = static function (string $tmp, int $error = UPLOAD_ERR_OK): array {
    return ['name' => 'a', 'type' => '', 'tmp_name' => $tmp, 'error' => $error, 'size' => 1];
};
$yes = static function () {
    return true;
};
$t->check(
    'an upload with a wrong signature is refused by collectUploads',
    null !== $threw(static function () use ($entry, $php, $yes) {
        WinpeStore::collectUploads(['winpewim' => $entry($php)], $yes);
    })
);
$t->check(
    'a file PHP did not receive as an upload is refused (is_uploaded_file says no)',
    null !== $threw(static function () use ($entry, $good) {
        WinpeStore::collectUploads(['winpebcd' => $entry($good['bcd'])], static function () {
            return false;
        });
    })
);
$t->check(
    'a real is_uploaded_file refuses a plain local file',
    null !== $threw(static function () use ($entry, $good) {
        WinpeStore::collectUploads(['winpebcd' => $entry($good['bcd'])]);
    })
);
$t->check(
    'an upload error other than "no file" is refused',
    null !== $threw(static function () use ($entry, $yes) {
        WinpeStore::collectUploads(['winpewim' => $entry('', UPLOAD_ERR_INI_SIZE)], $yes);
    })
);
// A file over upload_max_filesize alone says so (#3662).
$tooBig = (string)$threw(static function () use ($entry, $yes) {
    WinpeStore::collectUploads(['winpewim' => $entry('', UPLOAD_ERR_INI_SIZE)], $yes);
});
$t->check(
    'a file over upload_max_filesize is named too large, with the limit',
    false !== strpos($tooBig, 'too large')
        && false !== strpos($tooBig, (string)ini_get('upload_max_filesize'))
);
$t->check(
    'a field with no file is skipped',
    [] === WinpeStore::collectUploads(['winpewim' => $entry('', UPLOAD_ERR_NO_FILE)], $yes)
);
$t->check(
    'a tmp_name with a NUL byte is refused',
    null !== $threw(static function () use ($entry, $yes) {
        WinpeStore::collectUploads(['winpewim' => $entry("/tmp/a\0b")], $yes);
    })
);
$t->check(
    'a field outside the three is ignored',
    [] === WinpeStore::collectUploads(['evil' => $entry($good['bcd'])], $yes)
);

// --- install: success ---------------------------------------------------------
$fake = new WinpeFakeTransport();
WinpeStore::install($fake, $base, 3, $good);
$t->check('install creates the media folder once', ['/opt/fog/winpe/3'] === $fake->dirs());
$t->check(
    'install leaves exactly the three fixed files and no temporary name',
    ['/opt/fog/winpe/3/bcd', '/opt/fog/winpe/3/boot.sdi', '/opt/fog/winpe/3/boot.wim'] === $fake->files()
);
$t->check(
    'each fixed file holds the bytes of its own source',
    $fake->content('/opt/fog/winpe/3/bcd') === file_get_contents($good['bcd'])
    && $fake->content('/opt/fog/winpe/3/boot.sdi') === file_get_contents($good['sdi'])
    && $fake->content('/opt/fog/winpe/3/boot.wim') === file_get_contents($good['wim'])
);
$t->check('each file was made world-readable (0644)', [0644] === array_values(array_unique($fake->modes())));

// --- install: replace a subset, then fail ------------------------------------
$fake->failOn('rename', '/boot.wim.fogupload-', 'from');
$before = $fake->snapshot();
$newBcd = $make('new-bcd', "regf" . str_repeat("\9", 32));
$newWim = $make('new-wim', "MSWIM\0\0\0" . str_repeat("\8", 32));
$code = null;
try {
    WinpeStore::install($fake, $base, 3, ['bcd' => $newBcd, 'wim' => $newWim]);
} catch (\RuntimeException $e) {
    $code = $e->getCode();
}
$t->check('a failed rename of the second file throws', null !== $code);
$t->check('a restored rollback has code 0, not ROLLBACK_FAILED', 0 === $code);
$t->check(
    'the previous complete set is back, byte for byte, with no temporary or aside file',
    $before === $fake->snapshot()
);

// --- install: a new media (no previous files) fails: none ---------------------
$fake2 = new WinpeFakeTransport();
$fake2->failOn('rename', '/boot.wim.fogupload-', 'from');
try {
    WinpeStore::install($fake2, $base, 4, $good);
} catch (\RuntimeException $e) {
    $code = $e->getCode();
}
$t->check('a failed new set leaves no file at all', [] === $fake2->files());

// --- install: a failed put leaves nothing ------------------------------------
$fake3 = new WinpeFakeTransport();
$fake3->failOn('put', '/boot.sdi.fogupload-');
$threwPut = false;
try {
    WinpeStore::install($fake3, $base, 5, $good);
} catch (\RuntimeException $e) {
    $threwPut = true;
}
$t->check('a failed put throws and leaves no file at all', $threwPut && [] === $fake3->files());

// --- install: the rollback itself fails ---------------------------------------
$fake4 = new WinpeFakeTransport();
WinpeStore::install($fake4, $base, 6, $good);
$fake4->failOn('rename', '/boot.wim.fogupload-', 'from');
$fake4->failOn('rename', '.fogold-', 'from');
$rb = null;
try {
    WinpeStore::install($fake4, $base, 6, ['bcd' => $newBcd, 'wim' => $newWim]);
} catch (\RuntimeException $e) {
    $rb = $e->getCode();
}
$t->check('a rollback that cannot restore says ROLLBACK_FAILED', WinpeStore::ROLLBACK_FAILED === $rb);

// --- install: nothing given ---------------------------------------------------
$none = false;
try {
    WinpeStore::install(new WinpeFakeTransport(), $base, 8, []);
} catch (\InvalidArgumentException $e) {
    $none = true;
}
$t->check('install with no file is refused', $none);
$ignored = new WinpeFakeTransport();
$unknownOnly = false;
try {
    WinpeStore::install($ignored, $base, 8, ['../../evil' => $good['bcd']]);
} catch (\InvalidArgumentException $e) {
    $unknownOnly = true;
}
$t->check('install ignores a key that is not one of the three, and writes nothing', $unknownOnly && [] === $ignored->touchedPaths());

// --- beforeSwap: after every upload, before the first rename ---------------------
$fake6 = new WinpeFakeTransport();
$order = [];
$fake6->onRename = static function () use (&$order) {
    $order[] = 'rename';
};
WinpeStore::install($fake6, $base, 13, $good, static function () use (&$order, $fake6) {
    $order[] = 'before:' . count($fake6->files());
});
$t->check(
    'beforeSwap runs once, after the three uploads and before the first rename',
    'before:3' === ($order[0] ?? '') && 1 === count(array_keys($order, 'before:3', true)) && 'rename' === ($order[1] ?? '')
);
$fake7 = new WinpeFakeTransport();
$thrown = null;
try {
    WinpeStore::install($fake7, $base, 14, $good, static function () {
        throw new \RuntimeException('cannot mark incomplete');
    });
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$t->check(
    'a beforeSwap that throws stops the install with no file left and no rename',
    null !== $thrown && 0 === $thrown->getCode() && [] === $fake7->files()
);

// --- a leftover that cannot be removed is logged with its path ------------------
$logLines = [];
WinpeStore::useLogger(static function ($line) use (&$logLines) {
    $logLines[] = $line;
});
$fake8 = new WinpeFakeTransport();
WinpeStore::install($fake8, $base, 15, $good);
$fake8->failOn('unlink', '.fogold-');
WinpeStore::install($fake8, $base, 15, ['wim' => $newWim]);
$fake9 = new WinpeFakeTransport();
WinpeStore::install($fake9, $base, 16, $good);
$fake9->failOn('rename', '/boot.wim.fogupload-', 'from');
$fake9->failOn('unlink', '.fogupload-');
try {
    WinpeStore::install($fake9, $base, 16, ['bcd' => $newBcd, 'wim' => $newWim]);
} catch (\RuntimeException $e) {
}
WinpeStore::useLogger(null);
$logged = implode("\n", $logLines);
$t->check(
    'an aside file that cannot be removed is logged with its path',
    1 === preg_match('#could not remove the leftover file /opt/fog/winpe/15/boot\.wim\.fogold-[0-9a-f]{12}#', $logged)
);
$t->check(
    'a temporary file that cannot be removed is logged with its path',
    1 === preg_match('#could not remove the leftover file /opt/fog/winpe/16/boot\.wim\.fogupload-[0-9a-f]{12}#', $logged)
);

// --- label is public, one map for every caller ------------------------------------
$t->check(
    'label() names the three files',
    'boot.sdi' === WinpeStore::label('sdi') && 'boot.wim' === WinpeStore::label('wim') && '' !== WinpeStore::label('bcd')
);

// --- remove ---------------------------------------------------------------------
$fake5 = new WinpeFakeTransport();
WinpeStore::install($fake5, $base, 11, $good);
WinpeStore::install($fake5, $base, 12, $good);
$t->check('remove reports true', true === WinpeStore::remove($fake5, $base, 11));
$t->check(
    'remove takes the folder of that id only',
    ['/opt/fog/winpe/12/bcd', '/opt/fog/winpe/12/boot.sdi', '/opt/fog/winpe/12/boot.wim'] === $fake5->files()
);
$t->check('remove of a folder that is not there reports true', true === WinpeStore::remove($fake5, $base, 99));

$t->finish();
