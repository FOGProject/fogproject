<?php
/**
 * A CSV from "CSV (All)" imports back without editing (GH-1851).
 *
 * THE BUG THIS GUARDS. exportAll() starts the file with a UTF-8 byte-order
 * mark. importPost() read it with fgetcsv(), which keeps the BOM, so the
 * first header cell was "\xEF\xBB\xBFprimac". That is not a header token, so
 * auto-detect said "no header", the header row was imported as host #1, and
 * its "primac" value failed with "No viable macs to use". Ticking "First row
 * is a header" failed too: the required "primac" column was missing.
 *
 * The second half: every importer message ended in a literal "<br/>", and a
 * toast body is textContent, so the user saw the markup. Messages now end in
 * "\n" and the toast body shows those as line breaks.
 *
 * Usage: php tests/import-reads-exported-csv.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('import-reads-exported-csv');
FogTestHarness::fakeDb();

/**
 * Reaches the two protected statics with their real signatures, so the
 * by-reference header map is typed rather than lost through reflection.
 */
abstract class ImportCsvProbe extends \FOG\Base\FOGPage
{
    /**
     * @param resource $fh
     *
     * @return void
     */
    public static function skipBom($fh)
    {
        self::skipUtf8Bom($fh);
    }

    /**
     * @param mixed $row
     * @param array $tokens
     * @param array $map
     *
     * @return bool
     */
    public static function header($row, array $tokens, array &$map)
    {
        $unknown = [];
        return self::parseCsvHeader($row, $tokens, false, $map, $unknown);
    }

    /**
     * @param string $class
     * @param array  $dbkeys
     *
     * @return array
     */
    public static function tokens($class, array $dbkeys)
    {
        return self::importHeaderTokens($class, $dbkeys);
    }
}

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The host header exactly as exportAll() writes it: BOM, then primac and
// the field keys, through fputcsv().
$fields = (new \ReflectionClass(\FOG\Items\Host::class))
    ->getDefaultProperties()['databaseFields'];
unset($fields['id']);
$keys = array_keys($fields);
$header = array_merge(['primac'], $keys);
$row = array_merge(['00:11:22:33:44:55'], array_fill(0, count($keys), ''));
$tokens = array_map('strtolower', $header);

$csv = function ($bom) use ($header, $row) {
    $fh = fopen('php://memory', 'w+b');
    if ($bom) {
        fwrite($fh, "\xEF\xBB\xBF");
    }
    fputcsv($fh, $header);
    fputcsv($fh, $row);
    rewind($fh);
    return $fh;
};
$readHeader = function ($fh) use ($tokens) {
    ImportCsvProbe::skipBom($fh);
    $map = [];
    $first = fgetcsv($fh, 1000, ',');
    $isHeader = ImportCsvProbe::header($first, $tokens, $map);
    return [$isHeader, $map, $first];
};

/*
 * 1. An exported file (with a BOM) is detected as a header, and primac maps
 *    to the first column.
 */
list($isHeader, $map, $first) = $readHeader($csv(true));
$t->check('exported CSV: first row is detected as a header', $isHeader === true);
$t->check(
    'exported CSV: primac maps to column 0',
    isset($map['primac']) && $map['primac'] === 0
);
$t->check('exported CSV: first cell carries no BOM', $first[0] === 'primac');

/*
 * 1b. The columns a host export really writes, against the names the importer
 *     really reads. One unknown name makes the file import by position, and
 *     every value lands in the wrong field (#3205, the Other Tag columns).
 */
$page = (new \ReflectionClass(\FOG\Pages\HostManagement::class))->newInstanceWithoutConstructor();
$childClass = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'childClass');
$childClass->setAccessible(true);
$childClass->setValue($page, 'Host');
$build = new \ReflectionMethod(\FOG\Base\FOGPage::class, '_buildExportColumns');
$build->setAccessible(true);
$exported = array_column($build->invoke($page)[2], 'dt');
$map = [];
$t->check('the host export writes both Other Tags', 2 === count(array_intersect(['otherTag1', 'otherTag2'], $exported)));
$t->check(
    'every column a host export writes is a header name the importer reads',
    ImportCsvProbe::header($exported, ImportCsvProbe::tokens('Host', $keys), $map) && count($exported) === count($map)
);

/*
 * 2. A file with no BOM is not shortened: the first three bytes stay.
 */
list($isHeader, $map, $first) = $readHeader($csv(false));
$t->check('plain CSV: header still detected', $isHeader === true);
$t->check('plain CSV: first cell intact', $first[0] === 'primac');

/*
 * 3. A headerless file with a BOM keeps its first MAC readable.
 */
$fh = fopen('php://memory', 'w+b');
fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, $row);
rewind($fh);
ImportCsvProbe::skipBom($fh);
$data = fgetcsv($fh, 1000, ',');
$t->check('headerless BOM CSV: first MAC is clean', $data[0] === '00:11:22:33:44:55');

/*
 * 4. importPost() skips the BOM right after it opens the upload.
 */
$src = (string)file_get_contents($web . '/src/Base/FOGPage.php');
preg_match('/function importPost\(\).*?\n    \}\n/s', $src, $m);
$body = $m[0] ?? '';
$t->check('importPost() body found', $body !== '');
// The open moved into openImportUpload(), which every importPost() calls.
preg_match('/function openImportUpload\(.*?\n    \}\n/s', $src, $m);
$upload = $m[0] ?? '';
$t->check('openImportUpload() body found', $upload !== '');
$t->check(
    'importPost() opens the upload through openImportUpload()',
    strpos($body, '$this->openImportUpload($serverFault)') !== false
);
$t->check(
    'openImportUpload() calls skipUtf8Bom() on the handle it opened',
    (bool)preg_match(
        '/\$fh = fopen\(\$file, \'rb\'\);\s*self::skipUtf8Bom\(\$fh\);/',
        $upload
    )
);

/*
 * 5. No importer message carries HTML; the toast body shows "\n" breaks.
 */
$t->check('importPost() emits no <br/>', strpos($body, '<br') === false);
$js = (string)file_get_contents($web . '/management/js/fog/fog.common.js');
$t->check(
    'toast body keeps line breaks (white-space: pre-line)',
    (bool)preg_match("/bodyEl\\.style\\.whiteSpace = 'pre-line'/", $js)
);

/*
 * 6. An image file with no engine value imports (the imaging engine, #3029).
 *    A file from before the engine column has no such header, a headerless
 *    one has a short row, and an export can hold a blank cell. Each used to
 *    set the engine to '' and fail the row in Image::save(). Needs a real
 *    database to save a row; skips without FOG_TEST_DSN.
 */
if (getenv('FOG_TEST_DSN')) {
    require_once __DIR__ . '/lib/api-write-safety-db.php';
    $db = wsafeSetup();
    $pdo = wsafePdo($db);
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb($db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $pdo->exec("INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
    $pdo->exec(
        "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
        . " VALUES (1, 'Single Disk', 'n')"
    );
    $importImage = static function ($header, $row, $name, $column = 'imageEngine') use ($pdo) {
        $page = \FOG\Router\Route::importExportPage('image', 'import');
        $page->importText(($header !== '' ? $header . "\n" : '') . $row . "\n", false);
        $q = $pdo->prepare("SELECT `$column` FROM `images` WHERE `imageName` = ?");
        $q->execute([$name]);
        $r = $q->fetchColumn();

        return false === $r ? null : $r;
    };
    $r = $importImage('name,path,osID,imageTypeID', 'impeng1,/images/impeng1,1,1', 'impeng1');
    $t->check('a pre-engine image export (no engine column) imports as partclone, got ' . json_encode($r), 'partclone' === $r);
    $r = $importImage('name,path,osID,imageTypeID,engine', 'impeng2,/images/impeng2,1,1,', 'impeng2');
    $t->check('a blank engine cell imports as partclone, got ' . json_encode($r), 'partclone' === $r);
    $r = $importImage('name,path,osID,imageTypeID,engine', 'impeng3,/images/impeng3,1,1,wim', 'impeng3');
    $t->check('an engine cell of wim is kept, got ' . json_encode($r), 'wim' === $r);
    // A headerless file from before the engine column: every field in order
    // up to archiveKeep, then the associations cell, and no engine cell.
    $imageKeys = array_keys((new \ReflectionClass(\FOG\Items\Image::class))->getDefaultProperties()['databaseFields']);
    $imageKeys = array_values(array_diff(
        $imageKeys,
        [
            'id', 'engine', 'wimCompress', 'cleanBootEntries', 'wimIndex', 'wimAppliedBytes', 'wimRecovery',
            'wimSourceID', 'dataState', 'wimFastStartupOff'
        ]
    ));
    $old = array_fill_keys($imageKeys, '');
    $old['name'] = 'impeng4';
    $old['path'] = '/images/impeng4';
    $old['imageTypeID'] = '1';
    $old['osID'] = '1';
    $oldRow = fopen('php://memory', 'w+b');
    fputcsv($oldRow, array_merge(array_values($old), ['']));
    rewind($oldRow);
    $r = $importImage('', rtrim((string)stream_get_contents($oldRow)), 'impeng4');
    $t->check('a headerless pre-engine image row imports as partclone, got ' . json_encode($r), 'partclone' === $r);
    // The state of the data (#3690): a file without the cell, and one with it.
    $r = $importImage('name,path,osID,imageTypeID', 'impstate1,/images/impstate1,1,1', 'impstate1', 'imageDataState');
    $t->check('an image row without dataState imports with state 0, got ' . json_encode($r), null !== $r && '0' === (string)$r);
    $r = $importImage(
        'name,path,osID,imageTypeID,dataState',
        'impstate2,/images/impstate2,1,1,1',
        'impstate2',
        'imageDataState'
    );
    $t->check('a CSV does not set dataState, got ' . json_encode($r), null === $r || '0' === (string)$r);
    // A host row under the header a host export writes, Other Tags included.
    $cells = ['primac' => '00:11:22:33:44:66', 'name' => 'exphost', 'kernelArgs' => 'kept', 'otherTag1' => 'A-1'];
    $line = [];
    foreach ($exported as $key) {
        $line[] = $cells[$key] ?? '';
    }
    \FOG\Router\Route::importExportPage('host', 'import')
        ->importText(implode(',', $exported) . "\n" . implode(',', $line) . "\n", false);
    $got = $pdo->query("SELECT `hostKernelArgs` FROM `hosts` WHERE `hostName` = 'exphost'")->fetchColumn();
    $t->check('a host row under the exported header imports into its own fields, got ' . json_encode($got), 'kept' === $got);
    // The WIM compression level (#3384): the same three cases.
    foreach (['' => 'max', 'fast' => 'fast', 'lzms' => null] as $cell => $want) {
        $name = 'impwim' . $cell;
        $r = $importImage(
            'name,path,osID,imageTypeID,engine,wimCompress',
            "$name,/images/$name,1,1,wim,$cell",
            $name,
            'imageWimCompress'
        );
        $t->check(
            "a wimCompress cell of '$cell' imports as " . json_encode($want) . ', got ' . json_encode($r),
            $want === $r
        );
    }
    // The recovery partition option (#3578) and the Fast Startup option
    // (#3790). A blank cell is off. A value that is not 0 or 1 fails the row.
    // A value that FOG exported imports as it was.
    foreach (['wimRecovery' => 'imageWimRecovery', 'wimFastStartupOff' => 'imageWimFastStartupOff'] as $field => $column) {
        foreach (['' => '0', '0' => '0', '1' => '1', 'yes' => null] as $cell => $want) {
            $name = "imp$field$cell";
            $r = $importImage(
                "name,path,osID,imageTypeID,engine,$field",
                "$name,/images/$name,1,1,wim,$cell",
                $name,
                $column
            );
            $t->check(
                "a $field cell of '$cell' imports as " . json_encode($want) . ', got ' . json_encode($r),
                $want === (null === $r ? null : (string)$r)
            );
        }
        foreach (['0', '1'] as $value) {
            $id = (int)$pdo->query("SELECT `imageID` FROM `images` WHERE `imageName` = 'imp$field$value'")->fetchColumn();
            $line = \FOG\Router\Route::importExportPage('image', 'export')->exportRow($id);
            $cell = $line[$field] ?? null;
            $line['name'] = "back$field$value";
            $line['path'] = "/images/back$field$value";
            $file = fopen('php://memory', 'w+b');
            fputcsv($file, array_keys($line));
            fputcsv($file, $line);
            rewind($file);
            list($head, $row) = explode("\n", (string)stream_get_contents($file));
            $r = $importImage($head, $row, $line['name'], $column);
            $t->check(
                "round trip: $field $value is exported and imports back, got " . json_encode([$cell, $r]),
                $value === (string)$cell && null !== $r && $value === (string)$r
            );
        }
    }
    // The boot entry cleanup (#3567): a blank cell is off, and so is a file
    // from before the column. A value that is not 0, 1 or 2 fails the row
    // (#3989).
    foreach (['' => '0', '0' => '0', '1' => '1', '2' => '2', '3' => null] as $cell => $want) {
        $name = 'impclean' . $cell;
        $r = $importImage(
            'name,path,osID,imageTypeID,cleanBootEntries',
            "$name,/images/$name,1,1,$cell",
            $name,
            'imageCleanBootEntries'
        );
        $t->check(
            "a cleanBootEntries cell of '$cell' imports as " . json_encode($want) . ', got ' . json_encode($r),
            $want === (null === $r ? null : (string)$r)
        );
    }
    $id = (int)$pdo->query("SELECT `imageID` FROM `images` WHERE `imageName` = 'impclean2'")->fetchColumn();
    $line = \FOG\Router\Route::importExportPage('image', 'export')->exportRow($id);
    $t->check('an export carries cleanBootEntries 2', '2' === (string)($line['cleanBootEntries'] ?? ''));
    $r = $pdo->query("SELECT `imageCleanBootEntries` FROM `images` WHERE `imageName` = 'impeng1'")->fetchColumn();
    $t->check('an image file with no cleanBootEntries column imports as 0, got ' . json_encode($r), '0' === (string)$r);
} else {
    echo "SKIP image engine import rows: FOG_TEST_DSN not set\n";
}

FogTestHarness::cleanup();
$t->finish();
