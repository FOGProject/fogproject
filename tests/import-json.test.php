<?php
/**
 * JSON export and import, and the CSV line-length fix.
 *
 * exportAll() writes a JSON envelope when "format=json" is posted, and
 * importPost() reads that envelope, or a bare array of row objects, through
 * the same header-mode path a CSV with a header row uses.
 *
 * importPost() needs a database to save a row, so this drives the two pure
 * helpers it is built from (exportJsonDocument(), parseJsonImport()) and
 * pins the loop's wiring in the source, where a behavioral run is not
 * available. Each source check names a property whose absence is silent.
 *
 * Usage: php tests/import-json.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('import-json');

/**
 * Reaches the two protected statics with their real signatures.
 */
/**
 * Calls the real upload helper; built without the page constructor.
 */
class ImportUploadProbe extends \FOG\Base\FOGPage
{
    /**
     * @param bool $fault
     *
     * @return array
     */
    public function open(&$fault)
    {
        return $this->openImportUpload($fault);
    }
}

abstract class ImportJsonProbe extends \FOG\Base\FOGPage
{
    /**
     * @param string $type
     * @param array  $headers
     * @param array  $data
     *
     * @return string
     */
    public static function exportDoc(string $type, array $headers, array $data)
    {
        return self::exportJsonDocument($type, $headers, $data);
    }

    /**
     * @param string $text
     * @param string|string[] $type
     *
     * @return array
     */
    public static function parse(string $text, $type)
    {
        return self::parseJsonImport($text, $type);
    }

    /**
     * @param string $mime
     * @param string $ext
     *
     * @return bool
     */
    public static function importable($mime, $ext)
    {
        return self::isImportableUpload($mime, $ext);
    }

    /**
     * The header check importPost() runs on a JSON header: forced.
     *
     * @param array $row
     * @param array $tokens
     * @param array $unknown
     *
     * @return bool
     */
    public static function forced(array $row, array $tokens, array &$unknown)
    {
        $map = [];
        return self::parseCsvHeader($row, $tokens, true, $map, $unknown);
    }
}

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

/**
 * The message parse() throws for $text, or '' when it does not throw.
 */
$refusal = function (string $text, string $type = 'host') {
    try {
        ImportJsonProbe::parse($text, $type);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
};

/*
 * 1. The export envelope.
 */
$headers = ['primac', 'name', 'description'];
$data = [
    ['primac' => 'aa:bb:cc:dd:ee:ff', 'name' => 'pc1', 'description' => 'caf' . "\xC3\xA9" . ' /a'],
    ['primac' => '11:22:33:44:55:66', 'name' => 'pc2'],
];
$json = ImportJsonProbe::exportDoc('host', $headers, $data);
$doc = json_decode($json, true);
$t->check('export: valid JSON', is_array($doc));
$t->check('export: format is fog-export', ($doc['format'] ?? null) === 'fog-export');
$t->check('export: version is 1', ($doc['version'] ?? null) === 1);
$t->check('export: type is the lowercased class', ($doc['type'] ?? null) === 'host');
$t->check(
    'export: exported is an ISO 8601 UTC time',
    (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', (string)($doc['exported'] ?? ''))
);
$t->check(
    'export: rows are objects keyed by the CSV headers',
    array_keys($doc['rows'][0] ?? []) === $headers
);
$t->check('export: a missing value is an empty string', ($doc['rows'][1]['description'] ?? null) === '');
$t->check(
    'export: unicode and slashes are not escaped',
    strpos($json, "caf\xC3\xA9 /a") !== false
);
$t->check('export: no BOM', strncmp($json, "\xEF\xBB\xBF", 3) !== 0);
$t->check(
    'export: no rows is an empty list, not null',
    (json_decode(ImportJsonProbe::exportDoc('host', $headers, []), true)['rows'] ?? null) === []
);

/*
 * 2. exportAll() keeps the CSV output when the format is not json.
 */
$src = (string)file_get_contents($web . '/src/Base/FOGPage.php');
preg_match('/public function exportAll\(\).*?\n    \}\n/s', $src, $m);
$export = $m[0] ?? '';
$t->check('exportAll() body found', $export !== '');
$t->check(
    "exportAll() reads format with a 'csv' default",
    strpos($export, "self::requestParam('format', 'csv') === 'json'") !== false
);
$t->check(
    'exportAll() CSV branch still writes the BOM, header and rows',
    strpos($export, 'fwrite($fh, "\xEF\xBB\xBF");') !== false
    && strpos($export, 'fputcsv($fh, $headers);') !== false
    && strpos($export, 'fputcsv($fh, self::_csvLine($headers, $row));') !== false
    && strpos($export, "header('Content-Type: text/csv; charset=UTF-8');") !== false
);
$t->check(
    'exportAll() JSON branch sends the JSON content type',
    strpos($export, "header('Content-Type: application/json; charset=UTF-8');") !== false
);

/*
 * 3. Import: an envelope, and a bare array.
 */
$env = json_encode([
    'format' => 'fog-export',
    'version' => 1,
    'type' => 'host',
    'rows' => [
        ['Name' => 'a', 'primac' => 'aa:bb:cc:dd:ee:ff'],
        ['name' => 'b', 'description' => 'x'],
    ],
]);
list($header, $rows, $errors) = ImportJsonProbe::parse($env, 'host');
$t->check('envelope: header is the lowercased union in first-seen order', $header === ['name', 'primac', 'description']);
$t->check('envelope: two rows, numbered from 1', array_keys($rows) === [1, 2]);
$t->check('envelope: row 1 is positional and sparse', $rows[1] === [0 => 'a', 1 => 'aa:bb:cc:dd:ee:ff']);
$t->check('envelope: a key the row lacks is left out, not ""', !array_key_exists(1, $rows[2]) && $rows[2] === [0 => 'b', 2 => 'x']);
$t->check('envelope: no row errors', $errors === []);

list($header, $rows) = ImportJsonProbe::parse('  [{"name":"a","primac":"m"},{"name":"b"}]', 'host');
$t->check('bare array: read as rows', $header === ['name', 'primac'] && count($rows) === 2);

/*
 * 4. Present '' differs from absent.
 */
list($header, $rows) = ImportJsonProbe::parse(
    '[{"name":"a","description":""},{"name":"b"}]',
    'host'
);
$t->check('present "" is kept as ""', ($rows[1][1] ?? null) === '');
$t->check('absent key has no entry', !array_key_exists(1, $rows[2]));

/*
 * 5. Value conversion.
 */
list($header, $rows) = ImportJsonProbe::parse(
    '[{"a":"s","b":3,"c":1.5,"d":true,"e":false,"f":null}]',
    'host'
);
$t->check(
    'values: string as-is, numbers and booleans as text, null as ""',
    $rows[1] === [0 => 's', 1 => '3', 2 => '1.5', 3 => '1', 4 => '0', 5 => '']
);

/*
 * 6. A list value fails only its own row.
 */
list($header, $rows, $errors) = ImportJsonProbe::parse(
    '[{"name":"a"},{"name":"b","tags":["x"]},{"name":"c"}]',
    'host'
);
$t->check('list value: only row 2 has an error', array_keys($errors) === [2]);
$t->check(
    'list value: message names the key',
    ($errors[2] ?? '') === 'tags must be text or a number, not a list or an object'
);
$t->check('list value: other rows are intact', $rows[1] === [0 => 'a'] && $rows[3] === [0 => 'c']);

/*
 * 7. Refusals.
 */
$msg = $refusal('{"type":"image","version":1,"rows":[{"name":"a"}]}');
$t->check('type mismatch refused, naming both pages', $msg === 'This file is a image export. Import it on the image page.');
$t->check('matching type accepted', $refusal('{"type":"host","rows":[{"name":"a"}]}') === '');
$t->check('no type accepted', $refusal('{"rows":[{"name":"a"}]}') === '');
$t->check(
    'newer version refused',
    $refusal('{"type":"host","version":2,"rows":[{"name":"a"}]}') === 'This export was made by a newer FOG. Update FOG to import it.'
);
$t->check('version 1 accepted', $refusal('{"version":1,"rows":[{"name":"a"}]}') === '');
$t->check(
    'invalid JSON refused',
    strpos($refusal('{"rows": [}'), 'The file is not valid JSON: ') === 0
);
$t->check('envelope without rows refused', $refusal('{"type":"host"}') === 'The JSON file has no rows to import.');
$t->check('envelope with non-array rows refused', $refusal('{"rows":"x"}') === 'The JSON file has no rows to import.');
$t->check('top-level scalar refused', $refusal('5') === 'The JSON file has no rows to import.');

/*
 * 8. Unknown key: it joins the header, where parseCsvHeader() warns on it.
 */
list($header) = ImportJsonProbe::parse('[{"name":"a","bogus":"x"}]', 'host');
$unknown = [];
ImportJsonProbe::forced($header, ['name', 'primac'], $unknown);
$t->check('unknown key: reaches the header and is reported', $unknown === ['bogus']);

/*
 * 9. importPost() wiring: pinned in the source because a row needs a database.
 */
// importPost() reads the upload and hands the text to importText(), which the
// REST API runs too (#2279). The row loop lives in importText().
preg_match('/function importPost\(\).*?\n    \}\n/s', $src, $m);
$postBody = $m[0] ?? '';
$t->check('importPost() body found', $postBody !== '');
preg_match('/function importText\(.*?\n    \}\n/s', $src, $m);
$body = $m[0] ?? '';
$t->check('importText() body found', $body !== '');
$t->check(
    'importPost() runs importText() on the upload text',
    strpos($postBody, '$this->importText($text, $isJson)') !== false
);
// The upload checks and the JSON sniff moved into two helpers that every
// importPost() calls (the iPXE import too); pin the helpers and the calls.
preg_match('/function openImportUpload\(.*?\n    \}\n/s', $src, $m);
$upload = $m[0] ?? '';
preg_match('/function isJsonImport\(.*?\n    \}\n/s', $src, $m);
$sniff = $m[0] ?? '';
$t->check('the upload and sniff helpers were found', $upload !== '' && $sniff !== '');
$t->check(
    'importPost() opens the upload and sniffs JSON through the helpers',
    strpos($postBody, '$this->openImportUpload($serverFault)') !== false
    && strpos($postBody, 'self::isJsonImport($fh, $ext)') !== false
);
// The mime and extension rule is behavior-tested below
// (ImportJsonProbe::importable()).
$t->check(
    'isJsonImport() reads JSON from the first byte or the extension',
    strpos($sniff, "\$ch === '{' || \$ch === '['") !== false
    && strpos($sniff, "\$isJson = \$lcExt === 'json';") !== false
    && strpos($sniff, 'fseek($fh, $afterBom);') !== false
);
$t->check(
    'importText() forces header mode for JSON',
    strpos($body, '$forceHeader || $isJson') !== false
);
$t->check(
    'importText() skips an absent column only for a JSON row',
    (bool)preg_match('/if \(\$isJson && !array_key_exists\(\$colIdx, \$data\)\) \{\s*continue;/', $body)
);
$t->check(
    'importText() fails a bad JSON row through the row error path',
    strpos($body, 'throw new \Exception($jsonErrors[$rowNum]);') !== false
);
$t->check(
    'importText() counts no header row for JSON',
    strpos($body, '$rowNum = ($headerMode && !$isJson) ? 1 : 0;') !== false
);

/*
 * 10. CSV rows are read with no line-length limit.
 */
$t->check('importText() no longer reads CSV with a 1000 byte limit', strpos($body, 'fgetcsv($fh, 1000') === false);
$t->check('importText() reads CSV through one row source', substr_count($body, "fgetcsv(\$fh, 0, ',')") === 1);
// Four reads: the first row, the first data row, the next row of the loop, and
// the site check that reads every row of a restricted host import ahead of it.
$t->check('importText() takes every row from $nextRow()', substr_count($body, '$nextRow()') === 4);

// What the limit did: a row over 1000 bytes split in two.
$long = str_repeat('x', 1500);
$mem = fopen('php://memory', 'w+b');
fputcsv($mem, ['name', 'description']);
fputcsv($mem, ['pc1', $long]);
rewind($mem);
$count = 0;
while (fgetcsv($mem, 0, ',') !== false) {
    $count++;
}
$t->check('a CSV row over 1000 bytes reads as one row with no limit', $count === 2);
rewind($mem);
$count = 0;
while (fgetcsv($mem, 1000, ',') !== false) {
    $count++;
}
$t->check('the same file read with limit 1000 splits (the old bug)', $count > 2);

/*
 * 11. The page offers JSON.
 */
$t->check('import card says "Import CSV or JSON"', strpos($src, "_('Import CSV or JSON')") !== false);
$js = (string)file_get_contents($web . '/management/js/fog/fog.common.js');
$t->check(
    'JSON (All) button follows CSV (All) and sends format=json',
    (bool)preg_match("/CSV \(All\).*?JSON \(All\).*?fogExportAll\(dt, 'json'\)/s", $js)
    && strpos($js, "body.set('format', 'json');") !== false
);

// An empty rows list says there is nothing to import.
$t->check('empty rows: refused as no rows to import',
    false !== strpos($refusal('{"format":"fog-export","version":1,"type":"host","rows":[]}'), 'no rows to import')
    && false !== strpos($refusal('[]'), 'no rows to import'));
// A row that is a JSON array is not an object: that row fails, the rest import.
list($header, $rows, $errors) = ImportJsonProbe::parse('[["a","b"],{"name":"c","primac":"m"}]', 'host');
$t->check('a list row fails alone, the object row imports',
    isset($errors[1]) && false !== strpos($errors[1], 'must be an object')
    && !isset($errors[2]) && ['name', 'primac'] === $header);

// No object rows: a clear file-level refusal, not "missing the name column".
$t->check('no object rows: refused by name',
    false !== strpos($refusal('[["a","b"],[1]]'), 'No row in the JSON file is an object'));
// The type check is case-blind, and a non-text type has its own message.
$t->check('type: "Host" imports on the host page',
    '' === $refusal('{"type":"Host","rows":[{"name":"a","primac":"m"}]}'));
$t->check('type: a non-text type is refused as not valid',
    false !== strpos($refusal('{"type":["x"],"rows":[{"name":"a"}]}'), 'is not valid'));
// Export survives a byte that is not UTF-8 (the CSV does).
$t->check('export: invalid UTF-8 still gives a JSON document',
    is_array(json_decode(ImportJsonProbe::exportDoc('host', ['name'], [['name' => "bad\xC3("]]), true)));
// A .csv is never sniffed as JSON: its first cell may start with "[".
$t->check('isJsonImport() sniffs JSON only when the extension is neither csv nor json',
    false !== strpos($sniff, "if (!\$isJson && \$lcExt !== 'csv') {"));

// A file that is not CSV or JSON is refused with a message. It used to
// redirect with a 308, and the browser resent the XHR POST in a loop.
$t->check('upload: a CSV or JSON type or name is importable, a PDF is not',
    ImportJsonProbe::importable('text/csv', 'txt')
    && ImportJsonProbe::importable('application/json', 'txt')
    && ImportJsonProbe::importable('application/pdf', 'csv')
    && ImportJsonProbe::importable('application/octet-stream', 'JSON')
    && !ImportJsonProbe::importable('application/pdf', 'pdf'));
// Run the real openImportUpload() on a PDF upload: it must throw the
// refusal (a 400 at the caller), not redirect and not flag a server fault.
$upProbe = (new \ReflectionClass(ImportUploadProbe::class))->newInstanceWithoutConstructor();
$savedFiles = $_FILES;
$_FILES = ['file' => [
    'name' => 'notes.pdf', 'type' => 'application/pdf',
    'tmp_name' => __FILE__, 'error' => 0, 'size' => 1,
]];
$fault = false;
$thrown = '';
try {
    $upProbe->open($fault);
} catch (\Exception $e) {
    $thrown = $e->getMessage();
}
$_FILES = $savedFiles;
$t->check('upload: a PDF is refused with a message, not a server fault',
    'Only a CSV or JSON file can be imported.' === $thrown && false === $fault);

// parseJsonImport() takes one type or a list. The iPXE page accepts "ipxe"
// and the "pxemenuoptions" files exported before the type became the node.
$both = ['ipxe', 'pxemenuoptions'];
$accepted = function (string $type, $accept) {
    try {
        ImportJsonProbe::parse(
            json_encode(['type' => $type, 'version' => 1, 'rows' => [['name' => 'a']]]),
            $accept
        );
        return '';
    } catch (\Exception $e) {
        return $e->getMessage();
    }
};
$t->check('a list of types accepts "ipxe"', '' === $accepted('ipxe', $both));
$t->check('a list of types accepts "pxemenuoptions"', '' === $accepted('pxemenuoptions', $both));
$t->check(
    'a list of types still refuses a "host" file, naming it',
    'This file is a host export. Import it on the host page.' === $accepted('host', $both)
);
$t->check('a single type still imports its own file', '' === $accepted('host', 'host'));
$t->check('a single type still refuses another page\'s file', '' !== $accepted('image', 'host'));
// The export writes the page name as the type.
$exportAll = (string)file_get_contents($web . '/src/Base/FOGPage.php');
$t->check(
    'exportAll() writes the node as the JSON type',
    (bool)preg_match('/echo self::exportJsonDocument\(\s*\$this->node,/', $exportAll)
);

FogTestHarness::cleanup();
$t->finish();
