<?php
/**
 * iPXE menu import (#2272).
 *
 * The import is all or nothing. IpxeImport::plan() decides, with no database:
 * every error with its row number, the skipped names, the warnings and the
 * order to create the items in. IpxeManagement::readImportRows() reads the
 * CSV or JSON file. Both are driven for real here. importPost() needs a
 * database to save, so its transaction wiring is pinned in the source.
 *
 * Usage: php tests/ipxe-import.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ipxe-import');

use FOG\Util\IpxeImport;

/**
 * Reaches the protected reader and the JSON exporter with real signatures.
 */
abstract class IpxeImportProbe extends \FOG\Pages\IpxeManagement
{
    /**
     * @param string $text The file contents.
     * @param string $ext  The uploaded extension.
     *
     * @return array
     */
    public static function read(string $text, string $ext)
    {
        $fh = fopen('php://memory', 'r+b');
        fwrite($fh, $text);
        rewind($fh);
        try {
            // openImportUpload() skips the BOM before the reader runs.
            self::skipUtf8Bom($fh);
            return self::readImportRows($fh, $ext);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @param array $headers The header.
     * @param array $data    The rows.
     *
     * @return string
     */
    public static function exportDoc(array $headers, array $data)
    {
        return self::exportJsonDocument('ipxe', $headers, $data);
    }
}

$t = new FogChecks();
$cols = ['name', 'description', 'params', 'default', 'regMenu', 'args',
    'hotkey', 'keysequence', 'order', 'parent', 'submenu', 'haspassword'];

/**
 * One row as the export writes it, with overrides.
 *
 * @param array $over The columns to change.
 *
 * @return array
 */
function irow(array $over)
{
    return array_merge([
        'name' => 'item', 'description' => '', 'params' => '', 'default' => '0',
        'regmenu' => '0', 'args' => '', 'hotkey' => '0', 'keysequence' => '',
        'order' => '', 'parent' => '', 'submenu' => '0', 'haspassword' => '0',
    ], $over);
}

/**
 * Runs the planner over rows numbered from 1.
 *
 * @param array $rows     The rows.
 * @param array $existing Server name => [id, submenu].
 * @param bool  $hasDef   Whether the server has a default.
 *
 * @return array
 */
function iplan(array $rows, array $existing = [], $hasDef = false)
{
    $header = [];
    foreach ($rows as $r) {
        $header = array_unique(array_merge($header, array_keys($r)));
    }
    return IpxeImport::plan(
        array_combine(range(1, count($rows)), array_values($rows)),
        array_values($header),
        $existing,
        $hasDef
    );
}

/**
 * Whether one of the messages holds the text.
 *
 * @param string[] $list The messages.
 * @param string   $text The text.
 *
 * @return bool
 */
function has(array $list, $text)
{
    foreach ($list as $line) {
        if (false !== strpos($line, $text)) {
            return true;
        }
    }
    return false;
}

// --- The reader ---------------------------------------------------------
$csv = "\xEF\xBB\xBF" . implode(',', $cols) . "\n"
    . "Lab,\"Lab, tools\",\"echo hi\nboot\",0,0,,0,,3,,1,0\n"
    . "\n"
    . "Memtest,,chain mt.efi,1,0,,1,m,,Lab,0,1\n";
$got = IpxeImportProbe::read($csv, 'csv');
$t->check(
    'a CSV with a BOM reads the header (' . implode(',', $got['header']) . ')',
    array_map('strtolower', $cols) === $got['header']
);
$t->check(
    'CSV rows are numbered with the header as row 1 and a blank line counted',
    [2, 4] === array_keys($got['rows'])
);
$t->check(
    'a quoted cell with a comma and a newline stays whole',
    'Lab, tools' === $got['rows'][2]['description']
    && "echo hi\nboot" === $got['rows'][2]['params']
);
$t->check(
    'CSV parent and haspassword read by name',
    'Lab' === $got['rows'][4]['parent'] && '1' === $got['rows'][4]['haspassword']
);

$threw = '';
try {
    IpxeImportProbe::read("description,params\nx,y\n", 'csv');
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check(
    'a CSV whose header lacks name is refused (' . $threw . ')',
    false !== strpos($threw, '"name"')
);
$threw = '';
try {
    IpxeImportProbe::read("Lab,desc,1\nMemtest,x,0\n", 'csv');
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check(
    'a headerless CSV is never read by column order',
    false !== strpos($threw, '"name"')
);
$short = IpxeImportProbe::read("name,parent\nA\nB,A,extra\n", 'csv');
$t->check(
    'a short CSV row reads blank cells; a long row is a row error',
    '' === $short['rows'][2]['parent'] && isset($short['errors'][3])
);

// Export round trip: the JSON envelope the export writes reads back.
$exported = IpxeImportProbe::exportDoc(
    $cols,
    [
        array_combine($cols, ['Lab', 'd', 'p', '0', '0', '', '0', '', '', '', '1', '0']),
        array_combine($cols, ['Tool', '', 'x', '0', '0', '', '0', '', '2', 'Lab', '0', '1']),
    ]
);
$json = IpxeImportProbe::read($exported, 'json');
$t->check(
    'the exported JSON reads back by column name',
    'Lab' === $json['rows'][1]['name'] && 'Lab' === $json['rows'][2]['parent']
    && '1' === $json['rows'][2]['haspassword']
);
$sniff = IpxeImportProbe::read("  \n" . $exported, 'txt');
$t->check(
    'a file with neither extension is JSON when it starts with {',
    2 === count($sniff['rows'])
);
$threw = '';
try {
    IpxeImportProbe::read(
        json_encode(['type' => 'hosts', 'version' => 1, 'rows' => [['name' => 'a']]]),
        'json'
    );
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check(
    'JSON of another type is refused (' . $threw . ')',
    false !== strpos($threw, 'hosts')
);
$threw = '';
try {
    IpxeImportProbe::read(json_encode([['description' => 'a']]), 'json');
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check(
    'JSON with no name column is refused',
    false !== strpos($threw, '"name"')
);
// The round trip into the planner: a round-tripped file plans cleanly.
$p = IpxeImport::plan(
    $json['rows'],
    $json['header'],
    [],
    false,
    $json['errors']
);
$t->check(
    'an exported file plans with no error, submenu first (' . implode('|', $p['errors']) . ')',
    [] === $p['errors'] && ['Lab', 'Tool'] === array_column($p['plan'], 'name')
);

// --- The planner --------------------------------------------------------
$p = iplan([irow(['name' => 'A']), irow(['name' => 'B'])]);
$t->check(
    'plain rows plan in file order with the fields',
    [] === $p['errors'] && ['A', 'B'] === array_column($p['plan'], 'name')
    && 0 === $p['plan'][0]['parentID'] && 0 === $p['plan'][0]['parentRow']
);

$p = iplan([irow(['name' => '']), irow(['name' => '  '])]);
$t->check(
    'a blank name is an error on each row',
    has($p['errors'], 'Row #1:') && has($p['errors'], 'Row #2:')
    && [] === $p['plan']
);

$p = iplan([irow(['name' => 'Dup']), irow(['name' => 'dup'])]);
$t->check(
    'a name twice in the file (any case) is an error naming the first row',
    1 === count($p['errors']) && has($p['errors'], 'Row #2:')
    && has($p['errors'], 'row #1')
);

$p = iplan(
    [irow(['name' => 'Fog.Memtest']), irow(['name' => 'New'])],
    ['fog.memtest' => ['id' => 4, 'submenu' => 0]]
);
$t->check(
    'an existing name (any case) is skipped, not an error',
    [] === $p['errors'] && ['Fog.Memtest'] === $p['skipped']
    && ['New'] === array_column($p['plan'], 'name')
);

$p = iplan([irow(['name' => 'A', 'extra' => 'x'])]);
$t->check(
    'an unknown column is a warning, not an error',
    [] === $p['errors'] && has($p['warnings'], 'unknown columns: extra')
);

$p = iplan([
    irow(['name' => 'Kid', 'parent' => 'Lab']),
    irow(['name' => 'Lab', 'submenu' => '1']),
]);
$t->check(
    'a parent in the file: the submenu is planned before a child listed first',
    [] === $p['errors'] && ['Lab', 'Kid'] === array_column($p['plan'], 'name')
    && 2 === $p['plan'][0]['row'] && 2 === $p['plan'][1]['parentRow']
);

$p = iplan(
    [irow(['name' => 'Kid', 'parent' => 'SRV'])],
    ['srv' => ['id' => 7, 'submenu' => 1]]
);
$t->check(
    'a parent on the server resolves to its id',
    [] === $p['errors'] && 7 === $p['plan'][0]['parentID']
    && 0 === $p['plan'][0]['parentRow']
);

$p = iplan(
    [irow(['name' => 'Srv', 'submenu' => '1']), irow(['name' => 'Kid', 'parent' => 'Srv'])],
    ['srv' => ['id' => 7, 'submenu' => 1]]
);
$t->check(
    'a parent that is a skipped existing name resolves to the server item',
    [] === $p['errors'] && ['Srv'] === $p['skipped']
    && ['Kid'] === array_column($p['plan'], 'name')
    && 7 === $p['plan'][0]['parentID']
);

$p = iplan(
    [irow(['name' => 'Kid', 'parent' => 'Srv'])],
    ['srv' => ['id' => 7, 'submenu' => 0]]
);
$t->check(
    'a server parent that is not a submenu is an error',
    has($p['errors'], 'Row #1: The parent Srv is not a submenu in the file or on this server.')
);

$p = iplan([irow(['name' => 'Kid', 'parent' => 'Nowhere'])]);
$t->check(
    'an unresolved parent is an error',
    has($p['errors'], 'Row #1: The parent Nowhere is not a submenu')
);

$p = iplan([irow(['name' => 'Leaf']), irow(['name' => 'Kid', 'parent' => 'Leaf'])]);
$t->check(
    'a file parent that is not a submenu is an error',
    1 === count($p['errors']) && has($p['errors'], 'Row #2: The parent Leaf')
);

$p = iplan([irow(['name' => 'Top', 'parent' => '0']), irow(['name' => 'T2', 'parent' => ''])]);
$t->check(
    'parent 0 and blank both mean the top',
    [] === $p['errors'] && 0 === $p['plan'][0]['parentID'] && 0 === $p['plan'][1]['parentID']
);

$p = iplan([
    irow(['name' => 'A', 'submenu' => '1', 'parent' => 'B']),
    irow(['name' => 'B', 'submenu' => '1', 'parent' => 'A']),
    irow(['name' => 'C', 'submenu' => '1', 'parent' => 'C']),
    irow(['name' => 'Ok']),
]);
$t->check(
    'a cycle among file rows, and a submenu inside itself, are errors',
    has($p['errors'], 'Row #1:') && has($p['errors'], 'Row #2:')
    && has($p['errors'], 'Row #3:') && !has($p['errors'], 'Row #4:')
);

$p = iplan([
    irow(['name' => 'Lab', 'submenu' => '1', 'haspassword' => '1']),
    irow(['name' => 'Open']),
]);
$t->check(
    'haspassword=1 warns, names the row, and imports no password',
    [] === $p['errors'] && 1 === count($p['warnings'])
    && has($p['warnings'], 'Row #1: Lab had a password on the source server')
    && !array_key_exists('haspassword', $p['plan'][0]['fields'])
);

$p = iplan([
    irow(['name' => 'Net', 'params' => "chain http://10.1.2.3/a.ipxe\nset s 192.168.0.9\nset v 1.2.3\n"]),
    irow(['name' => 'Clean', 'params' => 'set x 300.1.1.1']),
]);
$t->check(
    'an IP and a URL in params warn once each, a non-address does not',
    [] === $p['errors'] && 1 === count($p['warnings'])
    && has($p['warnings'], 'Row #1: Net holds an address (http://10.1.2.3/a.ipxe, 192.168.0.9)')
);

$p = iplan([irow(['name' => 'D', 'default' => '1'])], [], true);
$t->check(
    'a default is dropped, with a warning, when the server has one',
    [] === $p['errors'] && 0 === $p['plan'][0]['fields']['default']
    && has($p['warnings'], 'Row #1: D was the default')
);
$p = iplan([irow(['name' => 'D1', 'default' => '1']), irow(['name' => 'D2', 'default' => '1'])]);
$t->check(
    'the first default imports; a second one is dropped, not an error',
    [] === $p['errors'] && 1 === $p['plan'][0]['fields']['default']
    && 0 === $p['plan'][1]['fields']['default'] && has($p['warnings'], 'Row #2:')
);
$p = iplan([irow(['name' => 'S', 'default' => '1', 'submenu' => '1'])]);
$t->check(
    'a default submenu is an error, as the model refuses it',
    has($p['errors'], 'Row #1: A submenu cannot be the default')
);

$p = iplan([irow(['name' => 'A', 'params' => ":x\n:x\n"])]);
$t->check(
    'a duplicate label in params is an error, as the edit form refuses it',
    has($p['errors'], 'Row #1:') && has($p['errors'], 'label :x is already defined')
);
$p = iplan([irow(['name' => 'A', 'params' => 'goto nowhere'])]);
$t->check(
    'a goto with no label is not a planner error (the page warns after saving)',
    [] === $p['errors']
);
$p = iplan([irow(['name' => 'fog.back'])]);
$t->check(
    'a name that is a reserved boot menu label is an error',
    has($p['errors'], 'Row #1: The name fog.back is used by the boot menu')
);

$p = iplan([irow(['name' => 'A', 'order' => '-1']), irow(['name' => 'B', 'hotkey' => 'yes'])]);
$t->check(
    'a bad order or flag is an error on its row',
    has($p['errors'], 'Row #1: Display Order') && has($p['errors'], 'Row #2: hotkey must be a whole number')
);
$p = iplan([irow(['name' => 'A', 'hotkey' => '2', 'submenu' => '-1', 'default' => '00'])]);
$t->check(
    'a non-zero whole number is on and 0 or 00 is off, as the form treats it',
    [] === $p['errors'] && 1 === $p['plan'][0]['fields']['hotkey']
    && 1 === $p['plan'][0]['fields']['submenu'] && 0 === $p['plan'][0]['fields']['default']
);
$p = iplan([irow(['name' => 'A', 'hotkey' => '1.5'])]);
$t->check(
    'a value that is not a whole number is an error',
    has($p['errors'], 'Row #1: hotkey must be a whole number')
);

// --- Depth: refused before any write, at the model's own limit -----------
$limit = \FOG\Items\PXEMenuOptions::MAX_DEPTH;
/**
 * A chain of submenus in the file: row 1 on $parent, each next row in the last.
 *
 * @param int    $n      How many rows.
 * @param string $parent The parent of row 1.
 *
 * @return array
 */
function ichain($n, $parent = '')
{
    $rows = [];
    for ($i = 1; $i <= $n; $i++) {
        $rows[] = irow([
            'name' => 'S' . $i, 'submenu' => '1',
            'parent' => 1 === $i ? $parent : 'S' . ($i - 1),
        ]);
    }
    return $rows;
}
// Row k sits in k - 1 submenus; the model refuses a parent that already has
// MAX_DEPTH - 1 ancestors, so row MAX_DEPTH + 1 is the first refused.
$p = iplan(ichain($limit));
$t->check(
    'a file chain exactly at the limit passes (' . $limit . ' rows)',
    [] === $p['errors'] && $limit === count($p['plan'])
);
$p = iplan(ichain($limit + 3));
$t->check(
    'a file chain over the limit reports every row past it (' . count($p['errors']) . ')',
    3 === count($p['errors'])
    && has($p['errors'], 'Row #' . ($limit + 1) . ':')
    && has($p['errors'], 'Row #' . ($limit + 3) . ':')
    && !has($p['errors'], 'Row #' . $limit . ':')
    && has($p['errors'], 'at most ' . ($limit - 1) . ' levels')
);
$p = iplan(
    ichain(15, 'Deep'),
    ['deep' => ['id' => 9, 'submenu' => 1, 'depth' => $limit - 10]]
);
// Server item has 22 ancestors; row 1 has 23, row k has 22 + k.
$t->check(
    'a server chain plus a file chain over the limit is refused, row by row',
    has($p['errors'], 'Row #' . 10 . ':') && !has($p['errors'], 'Row #' . 9 . ':')
    && 6 === count($p['errors'])
);
$p = iplan(
    ichain(9, 'Deep'),
    ['deep' => ['id' => 9, 'submenu' => 1, 'depth' => $limit - 10]]
);
$t->check(
    'a server chain plus a file chain exactly at the limit passes',
    [] === $p['errors']
);
$p = iplan(
    [irow(['name' => 'Kid', 'parent' => 'Deep'])],
    ['deep' => ['id' => 9, 'submenu' => 1, 'depth' => $limit - 1]]
);
$t->check(
    'an item under a server submenu that already has the most ancestors is refused',
    has($p['errors'], 'Row #1: Submenus can be at most')
);

// A child of a row with an unrelated error is still counted below it (the
// errored row is not in the plan, so the depth must come from the rows).
$p = iplan(
    [
        irow(['name' => 'A', 'parent' => 'Deep', 'submenu' => '1', 'default' => 'x']),
        irow(['name' => 'B', 'parent' => 'A', 'submenu' => '1']),
    ],
    ['deep' => ['id' => 9, 'submenu' => 1, 'depth' => $limit - 2]]
);
$t->check(
    'a child of a row with a field error still gets its depth error',
    has($p['errors'], 'Row #1:') && has($p['errors'], 'Row #2: Submenus can be at most')
);

// "warned": a skipped name alone is a warning; a clean file is not.
$p = iplan([irow(['name' => 'Old'])], ['old' => ['id' => 3, 'submenu' => 0, 'depth' => 0]]);
$t->check('a skipped name alone sets warned', true === $p['warned'] && [] === $p['warnings']);
$p = iplan([irow(['name' => 'Fresh'])]);
$t->check('a clean file does not set warned', false === $p['warned']);

// --- The page hooks -------------------------------------------------------
$iRef = new \ReflectionClass('FOG\\Pages\\IpxeManagement');
$ipxePage = $iRef->newInstanceWithoutConstructor();
$hostPage = (new \ReflectionClass('FOG\\Pages\\HostManagement'))
    ->newInstanceWithoutConstructor();
$call = function ($obj, $method) {
    $m = new \ReflectionMethod($obj, $method);
    $m->setAccessible(true);
    return $m->invoke($obj);
};
$t->check(
    'the iPXE import page has its own title and no header box',
    'Import iPXE Menu Items' === $call($ipxePage, 'importTitle')
    && false === $call($ipxePage, 'importHeaderOption')
);
$t->check(
    'every other import page keeps the header box',
    true === $call($hostPage, 'importHeaderOption')
);

// --- The transaction wrapper ----------------------------------------------
$link = new class {
    /** @var string[] */
    public $calls = [];
    /** @var \Throwable|null */
    public $rollBackThrows = null;

    /**
     * Clears the record, and sets what rollBack() throws.
     *
     * @param \Throwable|null $throws What rollBack() throws, or null.
     *
     * @return void
     */
    public function reset($throws = null)
    {
        $this->calls = [];
        $this->rollBackThrows = $throws;
    }

    /**
     * The calls so far, read by method so the checks see what the wrapper did.
     *
     * @return string[]
     */
    public function calls()
    {
        return $this->calls;
    }

    public function beginTransaction()
    {
        $this->calls[] = 'begin';
    }

    public function commit()
    {
        $this->calls[] = 'commit';
    }

    public function rollBack()
    {
        $this->calls[] = 'rollBack';
        if (null !== $this->rollBackThrows) {
            throw $this->rollBackThrows;
        }
    }
};
$ran = IpxeImport::inTransaction($link, function () {
    return 'done';
});
$t->check(
    'inTransaction: success is begin, commit, no rollBack, and returns the result',
    ['begin', 'commit'] === $link->calls() && 'done' === $ran
);
$link->reset();
$caught = null;
try {
    IpxeImport::inTransaction($link, function () {
        throw new \InvalidArgumentException('refused');
    });
} catch (\Throwable $e) {
    $caught = $e;
}
$t->check(
    'inTransaction: a refusal is begin, rollBack, no commit, and the same exception',
    ['begin', 'rollBack'] === $link->calls()
    && $caught instanceof \InvalidArgumentException && 'refused' === $caught->getMessage()
);
$link->reset(new \PDOException('no transaction'));
$caught = null;
try {
    IpxeImport::inTransaction($link, function () {
        throw new \InvalidArgumentException('first');
    });
} catch (\Throwable $e) {
    $caught = $e;
}
$t->check(
    'inTransaction: a rollBack that throws a PDOException keeps the first exception',
    ['begin', 'rollBack'] === $link->calls()
    && $caught instanceof \InvalidArgumentException && 'first' === $caught->getMessage()
);
$link->reset();
$caught = null;
try {
    IpxeImport::inTransaction($link, function () {
        throw new \Error('fault');
    });
} catch (\Throwable $e) {
    $caught = $e;
}
$t->check(
    'inTransaction: a non-Exception Throwable also rolls back and rethrows',
    ['begin', 'rollBack'] === $link->calls() && $caught instanceof \Error
);

// iPXE import accepts both export types.
$mk = function ($type) use ($cols) {
    return json_encode(['type' => $type, 'version' => 1,
        'rows' => [array_combine($cols, ['A', '', '', '0', '0', '', '0', '', '', '', '0', '0'])]]);
};
$t->check(
    'the iPXE import accepts the "ipxe" type and the older "pxemenuoptions" type',
    'A' === IpxeImportProbe::read($mk('ipxe'), 'json')['rows'][1]['name']
    && 'A' === IpxeImportProbe::read($mk('pxemenuoptions'), 'json')['rows'][1]['name']
);
$threw = '';
try {
    IpxeImportProbe::read($mk('host'), 'json');
} catch (\Exception $e) {
    $threw = $e->getMessage();
}
$t->check(
    'a "host" file is refused on the iPXE import (' . $threw . ')',
    false !== strpos($threw, 'host export')
);

$rows = [
    1 => irow(['name' => '']),
    2 => irow(['name' => 'Kid', 'parent' => 'Nowhere']),
    3 => irow(['name' => 'Ok']),
    4 => irow(['name' => 'Bad', 'params' => ":a\n:a"]),
];
$p = IpxeImport::plan($rows, $cols, [], false, [5 => 'unreadable']);
$t->check(
    'all errors are reported together, in row order (' . count($p['errors']) . ')',
    4 === count($p['errors'])
    && has([$p['errors'][0]], 'Row #1:') && has([$p['errors'][1]], 'Row #2:')
    && has([$p['errors'][2]], 'Row #4:') && has([$p['errors'][3]], 'Row #5: unreadable')
);

// --- The wiring in importPost() ------------------------------------------
$src = (string)file_get_contents(
    __DIR__ . '/../packages/web/src/Pages/IpxeManagement.php'
);
// FOGPage::importPost() reads the upload and calls importText(), which the
// iPXE page overrides with the all-or-nothing import. The REST API runs the
// same importText() (#2279).
preg_match('/function importText\(.*?\n    \}\n/s', $src, $m);
$body = $m[0] ?? '';
$t->check(
    'the iPXE page has no importPost of its own: the page runs FOGPage::importPost()',
    'FOG\\Base\\FOGPage'
        === (new \ReflectionMethod('FOG\\Pages\\IpxeManagement', 'importPost'))->class
    && 'FOG\\Pages\\IpxeManagement'
        === (new \ReflectionMethod('FOG\\Pages\\IpxeManagement', 'importText'))->class
);
$posPlan = strpos($body, 'IpxeImport::plan(');
$posRefuse = strpos($body, 'count($plan[\'errors\']) > 0');
$posBegin = strpos($body, 'IpxeImport::inTransaction(');
$posSave = strpos($body, '$new->save()');
$t->check(
    'importPost plans and refuses on an error before the transaction begins',
    false !== $posPlan && $posPlan < $posRefuse && $posRefuse < $posBegin
);
$t->check(
    'importPost saves inside IpxeImport::inTransaction() and opens no transaction itself',
    false !== $posBegin && $posBegin < $posSave
    && false === strpos($body, 'beginTransaction')
    && false === strpos($body, '->commit()')
    && false === strpos($body, '->rollBack()')
);
$t->check(
    'importText reads its text through the shared stream helper and fires the per-item hook',
    false !== strpos($body, 'self::importStream($text)')
    && false !== strpos($body, "'PXEMENUOPTIONS_IMPORT'")
);
// The page reads "warned" from the plan; the plan decides it.
$t->check(
    'importPost takes "warned" from the plan and the goto warnings',
    false !== strpos($body, "\$warned = \$plan['warned'] || count(\$gotos) > 0;")
    && false !== strpos($body, '$warned ? \'warning\'')
);
$t->check(
    'importPost writes every item through the model save and never a password',
    false !== $posSave && false === stripos($body, 'PxeMenuPassword')
    && false === strpos($body, '_applyPassword')
);
$t->check(
    'importText answers a refusal as 400 and sets the server fault for a PDO error',
    false !== strpos($body, 'self::importFailure($e, $serverFault)')
    && false !== strpos($body, '$e instanceof \PDOException')
);

$t->finish();
