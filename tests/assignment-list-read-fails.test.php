<?php
/**
 * A failed read never gives a shorter printer or software list (#4457).
 *
 * A computer can remove what is not on its list: software at the level
 * Exclusive, printers at the level "all printers", and with the old client
 * FOG's own printers at the level "assigned". So a list that lost an item to a
 * failed read is worse than no answer. Every such read must throw.
 *
 * Three ways a read can lose an item, all driven here through the real code:
 *
 *   1. The query fails, or it works and the fetch of its rows fails. Every
 *      statement of every public Resolver read is failed in turn, both ways.
 *   2. An item is on the list, but its own row cannot be read. It throws when
 *      the id exists. A deleted item is still skipped, and so is a printer
 *      that was read and has an unknown type.
 *   3. The old client reads all printers in one list. A printer that exists
 *      and is not in that list throws.
 *
 * It also pins what must not change: the answer when every read works, the
 * empty answer, and that neither runs the "does this id exist" query.
 *
 * tests/assign-resolver.test.php runs Resolver::exists() on a real server.
 *
 * Usage: php tests/assignment-list-read-fails.test.php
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

use FOG\Agent\PrinterSet;
use FOG\Agent\SoftwareSet;
use FOG\Assign\Resolver;
use FOG\Client\PrinterClient;
use FOG\Items\Host;
use FOG\Items\Software;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('assignment-list-read-fails');

$t = new FogChecks();
$db = FogTestHarness::fakeDb();

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

const HOST_ID = 11;
const RESOLVER_ERROR = 'Assignment resolution failed: ';

/** The statement Resolver::exists() runs, for either type. */
const EXISTS_SQL = '/^SELECT `(pID|swID)` FROM `(printers|software)` WHERE `\1` = \d+$/';

/** The statement that loads one item by its id. */
const LOAD_PRINTER_SQL = 'SELECT `printers`.* FROM';
const LOAD_SOFTWARE_SQL = 'SELECT `software`.* FROM';

/**
 * One row of the printers table.
 *
 * @param int    $id   the printer id
 * @param string $type its type
 *
 * @return array
 */
function printerRow($id, $type = 'Local')
{
    return [
        'pID' => $id,
        'pAlias' => 'printer-' . $id,
        'pDesc' => '',
        'pPort' => '',
        'pDefFile' => '',
        'pModel' => 'model-' . $id,
        'pConfig' => $type,
        'pConfigFile' => '',
        'pIP' => '10.0.0.' . $id,
        'pURI' => ''
    ];
}

/**
 * One row of the software table.
 *
 * @param int $id the entry id
 *
 * @return array
 */
function softwareRow($id)
{
    return [
        'swID' => $id,
        'swName' => 'software-' . $id,
        'swDesc' => '',
        'swBackend' => Software::DEFAULT_BACKEND,
        'swPackage' => 'package-' . $id,
        'swVersion' => '',
        'swState' => 'present',
        'swSource' => '',
        'swArgs' => '',
        'swTimeout' => 0,
        'swReturnCodes' => '',
        'swEnabled' => 1,
        'swStopSnapins' => 0,
        'swCache' => 0,
        'swCreateDate' => '2026-01-01 00:00:00',
        'swCreator' => 'fog',
        'swInstallSnapinID' => 0,
        'swUninstallSnapinID' => 0,
        'swDetectType' => '',
        'swDetectValue' => '',
        'swRevision' => 0
    ];
}

/**
 * The tables of a host in one group, with a row on every tier of every
 * resolver, so that each resolver runs all of its statements.
 *
 * @return array table => rows
 */
function fullTables()
{
    return [
        'snapinAssoc' => [['saHostID' => HOST_ID, 'saSnapinID' => 1]],
        'groupSnapinAssoc' => [['gsaGroupID' => 7, 'gsaSnapinID' => 2]],
        'softwareAssoc' => [
            ['swaHostID' => HOST_ID, 'swaSoftwareID' => 3, 'swaState' => null],
            ['swaHostID' => HOST_ID, 'swaSoftwareID' => 5, 'swaState' => null]
        ],
        'groupSoftwareAssoc' => [
            ['gswaGroupID' => 7, 'gswaSoftwareID' => 5, 'gswaState' => null]
        ],
        'printerAssoc' => [
            ['paHostID' => HOST_ID, 'paPrinterID' => 3, 'paIsDefault' => 1],
            ['paHostID' => HOST_ID, 'paPrinterID' => 5, 'paIsDefault' => 0]
        ],
        'groupPrinterAssoc' => [
            ['gpaGroupID' => 7, 'gpaPrinterID' => 5, 'gpaIsDefault' => 0]
        ],
        'moduleStatusByHost' => [
            ['msHostID' => HOST_ID, 'msModuleID' => 1, 'msState' => 1]
        ],
        'modules' => [['id' => 2]],
        'groupModuleAssoc' => [['gmaGroupID' => 7, 'gmaModuleID' => 3]],
        'powerManagement' => [[
            'pmHostID' => HOST_ID, 'pmMin' => '0', 'pmHour' => '1',
            'pmDom' => '*', 'pmMonth' => '*', 'pmDow' => '*',
            'pmAction' => 'shutdown'
        ]],
        'groupPowerManagement' => [[
            'gpmGroupID' => 7, 'gpmMin' => '0', 'gpmHour' => '2',
            'gpmDom' => '*', 'gpmMonth' => '*', 'gpmDow' => '*',
            'gpmAction' => 'reboot'
        ]],
        'groupMembers' => [['gmHostID' => HOST_ID, 'gmGroupID' => 7]],
        'groups' => [['groupID' => 7]],
        'bundleAssoc' => [['baHostID' => HOST_ID, 'baBundleID' => 4]],
        'groupBundleAssoc' => [['gbaGroupID' => 7, 'gbaBundleID' => 4]],
        'bundleItems' => [
            ['biBundleID' => 4, 'biItemID' => 5, 'biState' => null]
        ],
        'printers' => [3 => printerRow(3), 5 => printerRow(5)],
        'software' => [3 => softwareRow(3), 5 => softwareRow(5)]
    ];
}

/**
 * Points the fake database at a set of tables.
 *
 * @param FogFakeDb     $db     the fake
 * @param array         $tables table => rows; printers and software by id
 * @param callable|null $fail   fn(string $sql, array $params): '' for a read
 *                              that works, 'query' or 'fetch' for the half
 *                              of it that fails
 *
 * @return void
 */
function serve($db, array $tables, ?callable $fail = null)
{
    $db->log = [];
    $db->pdo->log = [];
    $db->responder = function ($sql, $params = []) use ($db, $tables, $fail) {
        // One statement at a time: each one starts with no error.
        $how = null === $fail ? '' : $fail($sql, $params);
        $db->error = 'query' === $how
            ? "the query broke\nSQL: SELECT TEST-ONLY-tail"
            : false;
        $db->fetchError = 'fetch' === $how ? 'the fetch broke' : false;
        if ('query' === $how) {
            return [];
        }
        // getList() asks which columns the table has.
        if (false !== strpos($sql, 'information_schema')
            && false !== strpos($sql, "'printers'")
        ) {
            $rows = [];
            foreach (array_keys(printerRow(1)) as $column) {
                $rows[] = ['COLUMN_NAME' => $column];
            }
            return $rows;
        }
        if (!preg_match('/ FROM `(\w+)`/', $sql, $m)
            || !isset($tables[$m[1]])
        ) {
            return null;
        }
        $rows = $tables[$m[1]];
        // One item by its id: load() reads a single row.
        if (false !== strpos($sql, '`.* FROM')) {
            return $rows[(int)reset($params)] ?? [];
        }
        if (preg_match(EXISTS_SQL, $sql, $which)) {
            $id = (int)substr($sql, (int)strrpos($sql, ' '));
            return isset($rows[$id]) ? [[$which[1] => $id]] : [];
        }
        // The default printer's name, by a bound id.
        if ('printers' === $m[1] && $params) {
            return array_values(
                array_intersect_key(
                    $rows,
                    array_flip(array_map('intval', $params))
                )
            );
        }
        return array_values($rows);
    };
}

/**
 * The rows Route::getList('printer') reads, which come from the PDO handle.
 *
 * @param FogFakeDb $db   the fake
 * @param array     $rows the printers in the list
 *
 * @return void
 */
function listPrinters($db, array $rows)
{
    $rows = array_values($rows);
    $db->pdo->rowCount = count($rows);
    $db->pdo->countValue = count($rows);
    $db->pdo->rowFactory = function ($columns, $n) use ($rows) {
        if (!in_array('pID', $columns, true)) {
            return FogFakePdo::defaultRow($columns, $n);
        }
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = $rows[$n - 1][$column] ?? '';
        }
        return $out;
    };
}

/**
 * What a call throws, or null when it returns.
 *
 * @param callable $work the call
 *
 * @return \Throwable|null
 */
function thrownBy(callable $work)
{
    try {
        $work();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}

/**
 * Is it a RuntimeException with this exact text?
 *
 * @param \Throwable|null $e    what was thrown
 * @param string          $text the text
 *
 * @return bool
 */
function isRefusal($e, $text)
{
    return $e instanceof \RuntimeException && $text === $e->getMessage();
}

/**
 * Fails the read of one item by its id: the row is there, load() misses it.
 *
 * @param string $loadSql the start of the statement
 * @param int    $id      the item
 * @param string $how     'query' or 'fetch'
 *
 * @return callable for serve()
 */
function failLoad($loadSql, $id, $how)
{
    return function ($sql, $params) use ($loadSql, $id, $how) {
        return 0 === strpos($sql, $loadSql) && $id === (int)reset($params)
            ? $how
            : '';
    };
}

/**
 * How many "does this id exist" queries ran since serve().
 *
 * @param FogFakeDb $db the fake
 *
 * @return int
 */
function existsQueries($db)
{
    return count(preg_grep(EXISTS_SQL, $db->log));
}

$Host = (new Host())
    ->set('id', HOST_ID)
    ->set('printerLevel', 2)
    ->set('softwareLevel', SoftwareSet::LEVEL_EXCLUSIVE);
FogTestHarness::setStatic('FOGBase', 'Host', $Host);

$json = function () {
    // The constructor needs a client session; json() does not. See
    // tests/printer-grants-reach-the-client.test.php.
    return (new \ReflectionClass(PrinterClient::class))
        ->newInstanceWithoutConstructor()
        ->json();
};
$agentPrinters = function () use ($Host) {
    return PrinterSet::desired($Host);
};
$agentSoftware = function () use ($Host) {
    return SoftwareSet::desired($Host);
};

// ---------------------------------------------------------------
// 1. Every statement of every Resolver read, failed in turn.
$reads = [];
foreach ([
    'resolveSnapins', 'resolveSoftware', 'resolveSoftwareDetail',
    'resolvePrinters', 'resolveModules', 'resolvePowerManagement'
] as $method) {
    $reads[$method] = function () use ($method) {
        return Resolver::$method([HOST_ID]);
    };
}
foreach (['printer', 'software'] as $type) {
    $reads["exists($type)"] = function () use ($type) {
        return Resolver::exists($type, 5);
    };
}
// How many statements each one runs with a row on every tier. A lower number
// means a fixture row went missing, and a read below was never failed.
// Every list with bundles also reads the grants of the hardware model (#3178).
$statements = [
    'resolveSnapins' => 8, 'resolveSoftware' => 9, 'resolveSoftwareDetail' => 9,
    'resolvePrinters' => 8, 'resolveModules' => 4, 'resolvePowerManagement' => 4,
    'exists(printer)' => 1, 'exists(software)' => 1
];
foreach ($reads as $name => $read) {
    serve($db, fullTables());
    $t->check("$name: answers when every read works", null === thrownBy($read));
    $ran = $db->log;
    $t->check(
        "$name: runs {$statements[$name]} statements, got " . count($ran),
        $statements[$name] === count($ran)
    );
    foreach ($ran as $n => $sql) {
        foreach (['query', 'fetch'] as $how) {
            $at = 0;
            serve(
                $db,
                fullTables(),
                function () use (&$at, $n, $how) {
                    return $n === $at++ ? $how : '';
                }
            );
            $t->check(
                "$name: throws when the $how fails: $sql",
                isRefusal(
                    thrownBy($read),
                    RESOLVER_ERROR . "the $how broke"
                )
            );
        }
    }
}

serve($db, fullTables());
$t->check('exists() is true for a printer with a row', Resolver::exists('printer', 5));
$t->check('exists() is false for a printer without one', !Resolver::exists('printer', 9));
$t->check('exists() is true for software with a row', Resolver::exists('software', 5));
$t->check('exists() is false for software without one', !Resolver::exists('software', 9));
$t->check(
    'exists() refuses another type',
    thrownBy(function () {
        Resolver::exists('snapin', 5);
    }) instanceof \InvalidArgumentException
);

// ---------------------------------------------------------------
// 2. A list that names an item whose own row cannot be read.
$items = [
    'agent printers' => [$agentPrinters, LOAD_PRINTER_SQL, 'Printer', 'printers'],
    'agent software' => [$agentSoftware, LOAD_SOFTWARE_SQL, 'Software', 'entries']
];
foreach ($items as $name => list($read, $loadSql, $label, $key)) {
    foreach (['query', 'fetch'] as $how) {
        serve($db, fullTables(), failLoad($loadSql, 5, $how));
        $t->check(
            "$name: an item that exists throws when the $how of its row fails",
            isRefusal(thrownBy($read), "$label 5 could not be read")
        );
        // The question itself fails too: still no shorter list.
        $load = failLoad($loadSql, 5, $how);
        serve(
            $db,
            fullTables(),
            function ($sql, $params) use ($load, $how) {
                return preg_match(EXISTS_SQL, $sql) ? $how : $load($sql, $params);
            }
        );
        $t->check(
            "$name: throws when the $how that asks for the id fails as well",
            isRefusal(thrownBy($read), RESOLVER_ERROR . "the $how broke")
        );
    }

    // Item 3 is assigned and deleted. It comes first, so that skipping it
    // and stopping at it are different answers.
    $tables = fullTables();
    unset($tables['printers'][3], $tables['software'][3]);
    serve($db, $tables);
    $t->check(
        "$name: a deleted item is left out and the other one stays",
        [5] === array_column($read()[$key], 'id')
    );

    // What a normal answer costs.
    serve($db, fullTables());
    $answer = $read();
    $t->check(
        "$name: both items are sent when every read works",
        [3, 5] === array_column($answer[$key], 'id')
    );
    $t->check(
        "$name: a normal answer does not ask whether an id exists",
        0 === existsQueries($db)
    );
}

$tables = fullTables();
$tables['printers'][3] = printerRow(3, 'TEST-ONLY-unknown');
serve($db, $tables);
$t->check(
    'agent printers: an unknown type is left out without an error',
    [5] === array_column($agentPrinters()['printers'], 'id')
);
$t->check(
    'agent printers: a printer that was read is not asked for again',
    0 === existsQueries($db)
);

serve($db, fullTables());
$t->check(
    'agent printers: the whole answer is the same as before',
    [
        'manage' => 'exclusive',
        'default' => 'printer-3',
        'printers' => [
            [
                'id' => 3, 'name' => 'printer-3',
                'uri' => 'socket://10.0.0.3:9100', 'driver' => 'model-3'
            ],
            [
                'id' => 5, 'name' => 'printer-5',
                'uri' => 'socket://10.0.0.5:9100', 'driver' => 'model-5'
            ]
        ]
    ] === $agentPrinters()
);

serve($db, fullTables());
$entry = function ($id) {
    return [
        'id' => $id, 'backend' => Software::DEFAULT_BACKEND,
        'package' => 'package-' . $id, 'version' => '', 'state' => 'present',
        'source' => '', 'args' => '', 'timeout' => 0, 'stop_snapins' => false
    ];
};
$t->check(
    'agent software: the whole answer is the same as before',
    [
        'drift_interval' => 0,
        'bootstrap' => ['url' => '', 'nupkg_url' => ''],
        'entries' => [$entry(3), $entry(5)],
        'manage' => 'exclusive'
    ] === $agentSoftware()
);

// ---------------------------------------------------------------
// 3. The old client: one list of all printers.
serve($db, fullTables());
listPrinters($db, [printerRow(3)]);
$t->check(
    'old client: a printer that exists and is not in the list throws',
    isRefusal(thrownBy($json), 'Printer 5 could not be read')
);
foreach (['query', 'fetch'] as $how) {
    serve(
        $db,
        fullTables(),
        function ($sql) use ($how) {
            return preg_match(EXISTS_SQL, $sql) ? $how : '';
        }
    );
    $t->check(
        "old client: throws when the $how that asks for the id fails",
        isRefusal(thrownBy($json), RESOLVER_ERROR . "the $how broke")
    );
}

$tables = fullTables();
unset($tables['printers'][3]);
serve($db, $tables);
listPrinters($db, [printerRow(5)]);
$t->check(
    'old client: a deleted printer is left out and the other one stays',
    ['printer-5'] === array_column($json()['printers'], 'name')
);

serve($db, fullTables());
listPrinters($db, [printerRow(3), printerRow(5)]);
$wire = function ($id) {
    return [
        'type' => 'Local', 'port' => '', 'file' => '', 'model' => 'model-' . $id,
        'name' => 'printer-' . $id, 'ip' => '10.0.0.' . $id, 'configFile' => ''
    ];
};
$t->check(
    'old client: the whole answer is the same as before',
    [
        'noPrinters' => false,
        'mode' => 'ar',
        'allPrinters' => ['printer-3', 'printer-5'],
        'default' => 'printer-3',
        'printers' => [$wire(3), $wire(5)]
    ] === $json()
);
$t->check(
    'old client: a normal answer does not ask whether an id exists',
    0 === existsQueries($db)
);

// ---------------------------------------------------------------
// 4. A host with no printer.
$tables = ['printers' => fullTables()['printers']];
serve($db, $tables);
$t->check(
    'agent printers: a host with none gets the empty answer',
    ['manage' => 'exclusive', 'default' => '', 'printers' => []]
        === $agentPrinters()
);
$t->check(
    'old client: a host with none gets the empty answer',
    [
        'error' => 'np',
        'noPrinters' => true,
        'mode' => 'ar',
        'allPrinters' => ['printer-3', 'printer-5'],
        'default' => '',
        'printers' => []
    ] === $json()
);
$t->check(
    'an empty answer does not ask whether an id exists',
    0 === existsQueries($db)
);

$t->finish();
