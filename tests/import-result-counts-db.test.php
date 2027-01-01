<?php
/**
 * An import's answer starts with the counts, and lists refused rows apart
 * from warnings (#3165), through the real FOGPage::importText() against a
 * real scratch database.
 *
 * THE GAP THIS GUARDS. importText() counted imported and failed rows but
 * never showed the counts. Failed rows, rows for a host that is already
 * here, and warnings on rows that DID import all came back as one list of
 * "Row #N:" lines. A 185-host import could not tell which rows were in.
 * And a row whose save() returned false was counted as failed with no line
 * at all.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/import-result-counts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP import result counts db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('import-result-counts-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

/**
 * Runs one host import.
 *
 * @param string $csv the whole file
 *
 * @return array the answer body
 */
$import = static function ($csv) {
    $page = Route::importExportPage('host', 'import');
    list(, $body) = $page->importText($csv, false);

    return (array)$body;
};

// A clean file: the success message keeps its sentence and adds the counts.
$body = $import("primac,name\n02:00:00:00:66:01,cnt3165a\n");
$t->check(
    'a clean import says so and counts it, got ' . json_encode($body),
    'Import Succeeded' === ($body['title'] ?? '')
        && false !== strpos((string)($body['msg'] ?? ''), 'All items imported successfully')
        && false !== strpos((string)($body['msg'] ?? ''), 'Imported: 1. Already exist: 0. Failed: 0.')
);

// One new row with a warning, one host that is here by name, one by MAC,
// and one that fails.
$csv = "primac,name,siteScopeID\n"
    . "02:00:00:00:66:02,cnt3165b,No Such Scope\n"
    . "02:00:00:00:66:03,cnt3165a,\n"
    . "02:00:00:00:66:01,cnt3165c,\n"
    . "not-a-mac,cnt3165d,\n";
$body = $import($csv);
$text = (string)($body['warning'] ?? '');
$t->check(
    'a mixed file is partial, got ' . json_encode($body),
    'Import Partially Succeeded' === ($body['title'] ?? '')
);
$t->check(
    'the answer starts with the counts, got ' . json_encode($text),
    0 === strpos($text, 'Imported: 1. Already exist: 2. Failed: 1.')
);
$fail = strpos($text, "Failed rows:\n");
$exist = strpos($text, "Already exist:\n");
$warn = strpos($text, "Warnings:\n");
$t->check(
    'the sections come in order: failed, already exist, warnings, got ' . json_encode($text),
    false !== $fail && false !== $exist && false !== $warn && $fail < $exist && $exist < $warn
);
$t->check(
    'the bad MAC row is under Failed rows',
    false !== $fail && false !== $exist
        && false !== strpos(substr($text, $fail, $exist - $fail), 'Row #5:')
);
$t->check(
    'both existing rows are under Already exist',
    false !== $exist && false !== $warn
        && false !== strpos(substr($text, $exist, $warn - $exist), 'Row #3:')
        && false !== strpos(substr($text, $exist, $warn - $exist), 'Row #4:')
);
$t->check(
    'the warning on the imported row is under Warnings',
    false !== $warn && false !== strpos(substr($text, $warn), 'Row #2:')
        && false !== strpos(substr($text, $warn), 'No Such Scope')
);
$hosts = (int)$pdo->query(
    "SELECT COUNT(*) FROM `hosts` WHERE `hostName` LIKE 'cnt3165%'"
)->fetchColumn();
$t->check('two hosts in all: the clean one and the new mixed row, got ' . $hosts, 2 === $hosts);

// A too-wide row fails that row only. It used to abort the import with no
// counts, after the rows before it were saved.
$body = $import(
    "primac,name\n02:00:00:00:66:11,cnt3165w1\n02:00:00:00:66:12,cnt3165w2,extra\n"
    . "02:00:00:00:66:13,cnt3165w3\n"
);
$text = (string)($body['warning'] ?? '');
$t->check(
    'a too-wide row is one failed row and the rows around it import, got ' . json_encode($body),
    0 === strpos($text, 'Imported: 2. Already exist: 0. Failed: 1.')
        && false !== strpos($text, "Failed rows:\nRow #3: Invalid data being parsed")
);

// An extra MAC that another host holds is a conflict, not a host that is
// already here: the row's name and primary MAC are new.
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`)"
    . " SELECT `hostID`, '02:00:00:00:66:21', 0, 0 FROM `hosts` WHERE `hostName` = 'cnt3165a'"
);
$body = $import("primac,name\n02:00:00:00:66:22|02:00:00:00:66:21,cnt3165x\n");
$t->check(
    'an owned extra MAC counts as failed, not already exist, got ' . json_encode($body),
    0 === strpos((string)($body['warning'] ?? ''), 'Imported: 0. Already exist: 0. Failed: 1.')
);

// A taken primary MAC is a host already here, even when an extra MAC is
// another host's primary. The all-MAC lookup alone threw "Unable to
// determine the suspected true host" there, and the row counted as failed.
$body = $import("primac,name\n02:00:00:00:66:01|02:00:00:00:66:02,cnt3165y\n");
$t->check(
    'a taken primary MAC beside another host\'s MAC counts as already exist, got ' . json_encode($body),
    0 === strpos((string)($body['warning'] ?? ''), 'Imported: 0. Already exist: 1. Failed: 0.')
);
$t->check(
    'nothing imported because the row already exists is a failed import (#3731), got ' . json_encode($body),
    'Import Failed' === ($body['title'] ?? '')
);

/**
 * Throws from the host import event, which runs after the row is saved.
 */
class ImportCountsThrowHook extends \FOG\Base\Hook
{
    public $name = 'ImportCountsThrowHook';
    public $description = 'Throws after an import row is saved';
    public $active = true;

    public function __construct()
    {
        parent::__construct();
        self::$HookManager->register('HOST_IMPORT', [$this, 'boom']);
    }

    /**
     * @param array $arguments the event arguments
     *
     * @return void
     */
    public function boom($arguments)
    {
        throw new \Exception('after the save');
    }
}
new ImportCountsThrowHook();
$body = $import("primac,name\n02:00:00:00:66:31,cnt3165s\n");
$text = (string)($body['warning'] ?? '');
$saved = (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'cnt3165s'")->fetchColumn();
$t->check(
    'a row that saved and then threw counts as imported, with the error as a warning, got ' . json_encode($body),
    1 === $saved
        && 0 === strpos($text, 'Imported: 1. Already exist: 0. Failed: 0.')
        && false !== strpos($text, "Warnings:\nRow #2: after the save")
);

// The database refuses the row of an association: the text of the driver
// names the database and the table (#4556).
$pdo->exec("INSERT IGNORE INTO `snapins` (`sName`) VALUES ('cnt3165snapin')");
FogTestHarness::setStatic('FOGPage', 'associationMaps', []);
$pdo->exec('RENAME TABLE `snapinAssoc` TO `snapinAssocAway`');
$body = $import("primac,name,associations\n02:00:00:00:66:41,cnt3165t,snapins:cnt3165snapin\n");
$pdo->exec('RENAME TABLE `snapinAssocAway` TO `snapinAssoc`');
$text = (string)($body['warning'] ?? '');
$t->check(
    'a refused association shows the sentence and the reference, got ' . json_encode($body),
    1 === preg_match('/Row #2: .*An internal error occurred\. .* Reference: [0-9a-f]{32}/', $text)
        && 0 === preg_match('/SQLSTATE|snapinAssoc|Failed to query/', $text)
);

$t->finish();
