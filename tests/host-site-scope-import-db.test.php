<?php
/**
 * A host import and export carry the site scope pin by name (#2959), through
 * the real FOGPage::importText() against a real scratch database.
 *
 * THE RISK. The pin is a network scope id, and ids differ between servers.
 * The export writes the scope by NAME (siteScopeID). Without the entry in
 * FOGPage::getFkConfig('Host'):
 *  - the export writes a bare id that names another scope on the next server;
 *  - the import takes a name as an id, stores 0 or a wrong scope, or fails
 *    the foreign key for the whole row;
 *  - the column is appended last, so a file exported before it existed must
 *    still line up on its other columns, and leave the pin NULL.
 * An unknown name warns and the row still imports with no pin.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-site-scope-import-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host site scope import db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('host-site-scope-import-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$pdo->exec(
    "INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`,"
    . " `nsRangeStart`, `nsRangeEnd`, `nsEnabled`) VALUES"
    . " (4, 'Branch Office', 'site', '10.31.0.0', 24, '', '', 0)"
);

/**
 * Imports one host row and reads back its pin and description.
 *
 * @param string $header the CSV header, or '' for a headerless file
 * @param string $row    the CSV row
 * @param string $name   the host name in the row
 *
 * @return array [pin id or null, description, body], or null when no host row
 */
$import = static function ($header, $row, $name) use ($pdo) {
    $page = Route::importExportPage('host', 'import');
    $res = $page->importText(('' === $header ? '' : $header . "\n") . $row . "\n", false);
    $q = $pdo->prepare('SELECT `hostSiteScopeID`, `hostDesc` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);
    $r = $q->fetch(\PDO::FETCH_NUM);

    return false === $r ? null : [null === $r[0] ? null : (int)$r[0], (string)$r[1], json_encode($res[1])];
};

$r = $import('primac,name,siteScopeID', '02:00:00:00:61:01,imp61a,Branch Office', 'imp61a');
$t->check('a scope name: the host holds the scope, got ' . json_encode($r), is_array($r) && 4 === $r[0]);
$r = $import('primac,name,siteScopeID', '02:00:00:00:61:02,imp61b,branch office', 'imp61b');
$t->check('a scope name in another case: the host holds the scope, got ' . json_encode($r), is_array($r) && 4 === $r[0]);
$r = $import('primac,name,siteScopeID', '02:00:00:00:61:03,imp61c,4', 'imp61c');
$t->check('a scope id: the host holds the scope, got ' . json_encode($r), is_array($r) && 4 === $r[0]);
$r = $import('primac,name,siteScopeID', '02:00:00:00:61:04,imp61d,No Such Scope', 'imp61d');
$t->check(
    'an unknown name: the row imports with no pin, got ' . json_encode($r),
    is_array($r) && null === $r[0]
);
$t->check(
    'and the answer warns about the value',
    is_array($r) && false !== strpos($r[2], 'siteScopeID') && false !== strpos($r[2], 'No Such Scope')
);
$r = $import('primac,name,siteScopeID', '02:00:00:00:61:05,imp61e,', 'imp61e');
$t->check('an empty cell: the row imports with no pin, got ' . json_encode($r), is_array($r) && null === $r[0]);
$r = $import('primac,name,siteScopeID', '02:00:00:00:61:06,imp61f,0', 'imp61f');
$t->check('a 0 cell: the row imports with no pin, got ' . json_encode($r), is_array($r) && null === $r[0]);
$r = $import('primac,name', '02:00:00:00:61:07,imp61g', 'imp61g');
$t->check('a file with no siteScopeID column: the row imports with no pin, got ' . json_encode($r), is_array($r) && null === $r[0]);

// A headerless file exported before the column existed: every column up to
// the last one the old export wrote, in the field order, and none for the
// pin. The pin is appended last, so each earlier slot must still line up.
$fields = (new \ReflectionClass(\FOG\Items\Host::class))
    ->getDefaultProperties()['databaseFields'];
unset($fields['id']);
$keys = array_keys($fields);
$t->check('premise: siteScopeID is the last host field, so an old file is a prefix', 'siteScopeID' === end($keys));
array_pop($keys);
$cells = ['02:00:00:00:61:08'];
foreach ($keys as $key) {
    $cells[] = 'name' === $key ? 'imp61h' : ('description' === $key ? 'old file row' : '');
}
$fh = fopen('php://memory', 'w+b');
fputcsv($fh, $cells);
rewind($fh);
$line = rtrim((string)stream_get_contents($fh), "\n");
$r = $import('', $line, 'imp61h');
$t->check(
    'an old headerless file lines up on description and leaves the pin NULL, got ' . json_encode($r),
    is_array($r) && null === $r[0] && 'old file row' === $r[1]
);

// #2975: the same old headerless file, exported WITH its trailing
// associations cell. That cell now sits where siteScopeID is, so it must
// still be read as the associations, and the pin stays NULL.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (75, 'Lab 2975')");
$cells[0] = '02:00:00:00:61:09';
foreach ($keys as $i => $key) {
    if ('name' === $key) {
        $cells[$i + 1] = 'imp61i';
    }
}
$cells[] = 'groups:Lab 2975';
$fh = fopen('php://memory', 'w+b');
fputcsv($fh, $cells);
rewind($fh);
$line = rtrim((string)stream_get_contents($fh), "\n");
$r = $import('', $line, 'imp61i');
$member = (int)$pdo->query(
    "SELECT COUNT(*) FROM `groupMembers` JOIN `hosts` ON `gmHostID` = `hostID`"
    . " WHERE `hostName` = 'imp61i' AND `gmGroupID` = 75"
)->fetchColumn();
$t->check(
    'an old headerless file with associations: the host joins the group, got ' . json_encode($r),
    is_array($r) && 1 === $member
);
$t->check(
    'and the associations cell is not read as the pin, and warns nothing about it',
    is_array($r) && null === $r[0] && false === strpos($r[2], 'siteScopeID')
);
$page = \FOG\Base\FOGPage::class;
$cfg = ['groups' => [], 'snapins' => []];
$t->check(
    'a short row whose last cell is a field value with a colon is not associations',
    9 === $page::positionalAssocIndex(['m', 'n', 'note: x'], 9, $cfg)
        && 9 === $page::positionalAssocIndex(['m', 'n', 'groups:a;nope:b'], 9, $cfg)
);
$t->check(
    'a short row ending in groups/snapins cells reads them there; a full row does not move',
    2 === $page::positionalAssocIndex(['m', 'n', 'groups:a;SNAPINS:b'], 9, $cfg)
        && 9 === $page::positionalAssocIndex(array_fill(0, 10, 'groups:a'), 9, $cfg)
);

// The export writes the name, not the id.
$fk = (new \ReflectionMethod(\FOG\Base\FOGPage::class, 'fkIdToName'));
if (PHP_VERSION_ID < 80100) {
    $fk->setAccessible(true);
}
$config = \FOG\Base\FOGPage::getFkConfig('Host');
$t->check(
    'getFkConfig(Host) maps siteScopeID to NetworkScope by name',
    ['class' => 'NetworkScope', 'namefield' => 'name'] === ($config['siteScopeID'] ?? null)
);
$t->check(
    'the export of a pin writes the scope name, got ' . json_encode($fk->invoke(null, 'NetworkScope', 'name', 4)),
    'Branch Office' === $fk->invoke(null, 'NetworkScope', 'name', 4)
);
$t->check('the export of no pin writes an empty cell', '' === $fk->invoke(null, 'NetworkScope', 'name', ''));

$t->finish();
