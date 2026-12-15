<?php
/**
 * FOGController::save() of an EXISTING row writes only what changed.
 *
 * It used to write every column from the copy it loaded: two writers of two
 * different columns of one row undid each other, and so did a task daemon and
 * an admin. This drives the real save() against a real server:
 *
 * - two objects loaded from one row, each setting its own column, both stick;
 * - a save with nothing changed issues no statement and writes no history;
 * - the type edges of the "changed" test: '0' and 0, null and '', booleans,
 *   dates, and a NOT NULL column with no default that is never sent;
 * - an id with no row still INSERTs;
 * - userAuths.uaExpireDate (ON UPDATE CURRENT_TIMESTAMP) is not moved by an
 *   update of another column;
 * - the audit rows are the written columns, and a sensitive field is still
 *   redacted.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_savedirty_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/save-dirty-fields-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Db\PDODB;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\User;
use FOG\Items\UserAuth;
use FOG\Managers\ImageManager;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP save dirty fields DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('save-dirty-fields-db');

$database = 'fog_savedirty_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$admin = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$admin = null;

// The attributes PDODB::_connect() sets. A strict sql_mode is the server's
// default and is what makes a partial INSERT on a NOT NULL column an error.
$pdo = new \PDO(
    $dsn . ';dbname=' . $database,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
);
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
$db = new PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'dirty-tester', 'x')");
$acting = new User(1);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $acting);

$t = new FogChecks();
$t->check('premise: the acting user is valid, so logHistory() writes', $acting->isValid());

/**
 * How many statements of one kind this connection has run.
 *
 * @param PDO    $pdo  the connection PDODB uses
 * @param string $kind Com_update, Com_insert
 *
 * @return int
 */
function com(\PDO $pdo, $kind)
{
    $row = $pdo->query("SHOW SESSION STATUS LIKE '$kind'")->fetch(\PDO::FETCH_NUM);

    return (int)$row[1];
}

/**
 * @param PDO    $pdo the connection
 * @param string $sql a one-row query
 *
 * @return array the row
 */
function dirtyRow(\PDO $pdo, $sql)
{
    return (array)$pdo->query($sql)->fetch(\PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// 1. Two writers, two columns: both stick.
// ---------------------------------------------------------------------------
$pdo->exec(
    "INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) "
    . "VALUES (1, 'orig-name', 'orig-desc')"
);
$a = new Group(1);
$b = new Group(1);
$t->check('premise: both objects loaded the row', $a->wasFound() && $b->wasFound());
$a->set('name', 'name-from-A');
$b->set('description', 'desc-from-B');
$t->check('A saves', (bool)$a->save());
$t->check('B saves', (bool)$b->save());
$r = dirtyRow($pdo,'SELECT * FROM `groups` WHERE `groupID` = 1');
$t->check('A column persists after B saved from a stale copy', 'name-from-A' === $r['groupName']);
$t->check('B column persists', 'desc-from-B' === $r['groupDesc']);

// The same race on a host, the object the brief names. Host::save() adds MAC
// and association work after parent::save(); none of it touches these columns.
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`) VALUES (1, 'race-host', 'h-orig')"
);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:55', '1')"
);
$ha = new Host(1);
$hb = new Host(1);
$t->check('premise: both hosts loaded', $ha->wasFound() && $hb->wasFound());
$ha->set('name', 'host-a');
$hb->set('description', 'host-b-desc');
$t->check('host A saves', (bool)$ha->save());
$t->check('host B saves', (bool)$hb->save());
$r = dirtyRow($pdo,'SELECT `hostName`, `hostDesc` FROM `hosts` WHERE `hostID` = 1');
$t->check('host: A column persists after B saved from a stale copy', 'host-a' === $r['hostName']);
$t->check('host: B column persists', 'host-b-desc' === $r['hostDesc']);

// A nullable *id column can be cleared: '' is NULL, and NULL is written.
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec("UPDATE `hosts` SET `hostImage` = 5 WHERE `hostID` = 1");
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$hc = new Host(1);
$t->check('premise: the host holds an image id', 5 === (int)$hc->get('imageID'));
$hc->set('imageID', '');
$hc->save();
$r = dirtyRow($pdo,'SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1');
$t->check('a nullable *id column set to empty is cleared to NULL', null === $r['hostImage']);

// ---------------------------------------------------------------------------
// 2. A no-op save issues no statement and writes no history, and succeeds.
// ---------------------------------------------------------------------------
$g = new Group(1);
$updates = com($pdo, 'Com_update');
$inserts = com($pdo, 'Com_insert');
$result = $g->save();
$t->check('a save with nothing set succeeds', $result === $g);
$g->set('name', 'name-from-A');
$result = $g->save();
$t->check('a save of a column set to what it already held succeeds', $result === $g);
$g->set('description', 'desc-from-B ');
$result = $g->save();
$t->check('a trimmed-equal value is no change, and succeeds', $result === $g);
$t->check('no UPDATE ran for a no-op', com($pdo, 'Com_update') === $updates);
$t->check('no INSERT (history, audit) ran for a no-op', com($pdo, 'Com_insert') === $inserts);

// A row another writer deleted after the load: the UPDATE matches nothing.
// That is not a success: false, no history row, no audit row. A row whose
// values were all equal also matches nothing in MySQL's row count, and is
// still a success (the no-op above, and the equal-value write below).
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) VALUES (30, 'doomed', 'd')");
$gone = new Group(30);
$t->check('premise: the doomed group loaded', $gone->wasFound());
$pdo->exec('DELETE FROM `groups` WHERE `groupID` = 30');
$inserts = com($pdo, 'Com_insert');
$gone->set('description', 'edited after the delete');
$t->check('a save of a deleted row reports failure', false === @$gone->save());
$t->check('and wrote no history and no audit row', com($pdo, 'Com_insert') === $inserts);
$t->check(
    'and did not make the row again',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `groups` WHERE `groupID` = 30')->fetchColumn()
);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) VALUES (31, 'same', 'd')");
$same = new Group(31);
$same->set('description', 'x');
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'x' WHERE `groupID` = 31");
$t->check('a write of a value the row already holds (0 rows changed) is still a success', (bool)$same->save());

// A dirty flag is cleared by a successful save, so a second save is a no-op.
$g->set('name', 'second-name');
$g->save();
$updates = com($pdo, 'Com_update');
$g->save();
$t->check('the dirty mark is cleared after a write', com($pdo, 'Com_update') === $updates);
$r = dirtyRow($pdo,'SELECT `groupName` FROM `groups` WHERE `groupID` = 1');
$t->check('the write itself landed', 'second-name' === $r['groupName']);

// A clean object that reads the row again takes that read as its baseline. If
// it kept the first one, setting a column back to the first read's value
// would look like no change and be skipped.
$g = new Group(1);
$first = (string)$g->get('name');
$pdo->exec("UPDATE `groups` SET `groupName` = 'changed-by-someone' WHERE `groupID` = 1");
$g->load();
$g->set('name', $first);
$g->save();
$r = dirtyRow($pdo,'SELECT `groupName` FROM `groups` WHERE `groupID` = 1');
$t->check('a value equal to the stale first read is still written after a re-read', $first === $r['groupName']);

// ---------------------------------------------------------------------------
// 3. Type edges. images: a NOT NULL no-default column (imagePath), nullable
//    columns (imageOSID, imageFormat, imageLastDeploy, imageCompress), a
//    tinyint boolean (imageEnabled) and a longtext (imageDesc).
// ---------------------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
// Image's relationships join these; without a row, a join column loads empty.
$pdo->exec("INSERT INTO `imageTypes` VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (5, 'Linux')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageOSID`, `imageFormat`, `imageLastDeploy`, "
    . "`imageCompress`, `imageEnabled`, `imageDesc`, `imageProtect`) "
    . "VALUES (7, 'img', '/images/img', 1, 1, 5, '1', '2026-01-02 03:04:05', 6, 1, 'd', 0)"
);
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$img = new Image(7);
$t->check('premise: the image loaded', $img->wasFound());
$updates = com($pdo, 'Com_update');
$img->set('isEnabled', '1');
$img->set('protected', '0');
$img->set('compress', '6');
$img->set('format', '1');
$img->set('osID', '5');
$img->save();
$t->check(
    "1 vs '1', '0' vs 0 and 6 vs '6' are no change (no UPDATE)",
    com($pdo, 'Com_update') === $updates
);

$img->set('isEnabled', true);
$img->save();
$t->check('true on a tinyint boolean holding 1 is no change', com($pdo, 'Com_update') === $updates);

$img->set('isEnabled', 0);
$img->save();
$t->check('1 to 0 writes', com($pdo, 'Com_update') === $updates + 1);
$r = dirtyRow($pdo,'SELECT * FROM `images` WHERE `imageID` = 7');
$t->check('the boolean is 0', '0' === (string)$r['imageEnabled']);
$t->check('the NOT NULL no-default column kept its value', '/images/img' === $r['imagePath']);
$t->check('an untouched column kept its value', '2026-01-02 03:04:05' === $r['imageLastDeploy']);

$img->set('isEnabled', false);
$updates = com($pdo, 'Com_update');
$img->save();
$t->check('false on a boolean holding 0 is no change', com($pdo, 'Com_update') === $updates);

// null vs '' on a nullable column IS a change; '' on a nullable datetime
// clears it (GH-1245), and a second '' is then no change.
$img->set('format', '');
$img->save();
$r = dirtyRow($pdo,'SELECT `imageFormat` FROM `images` WHERE `imageID` = 7');
$t->check("'1' to '' on a nullable char writes", '' === (string)$r['imageFormat']);

$img->set('deployed', '');
$img->save();
$r = dirtyRow($pdo,'SELECT `imageLastDeploy` FROM `images` WHERE `imageID` = 7');
$t->check("'' on a nullable datetime clears it to NULL", null === $r['imageLastDeploy']);
$updates = com($pdo, 'Com_update');
$img->set('deployed', '');
$img->save();
$t->check("'' on a datetime that is NULL is no change", com($pdo, 'Com_update') === $updates);

$img->set('deployed', '2026-02-03 04:05:06');
$img->save();
$r = dirtyRow($pdo,'SELECT `imageLastDeploy` FROM `images` WHERE `imageID` = 7');
$t->check('a datetime is written', '2026-02-03 04:05:06' === $r['imageLastDeploy']);
$updates = com($pdo, 'Com_update');
$img->set('deployed', '2026-02-03 04:05:06');
$img->save();
$t->check('the same datetime is no change', com($pdo, 'Com_update') === $updates);

// A nullable column holding NULL: setting '' is a no-change in the audit and
// the write (both normalize to NULL on an int); setting 7 is a change.
$pdo->exec('UPDATE `images` SET `imageCompress` = NULL WHERE `imageID` = 7');
$img2 = new Image(7);
$updates = com($pdo, 'Com_update');
$img2->set('compress', '');
$img2->save();
$t->check("'' on a nullable int holding NULL is no change", com($pdo, 'Com_update') === $updates);
$img2->set('compress', '9');
$img2->save();
$t->check('9 on a nullable int holding NULL writes', com($pdo, 'Com_update') === $updates + 1);
$r = dirtyRow($pdo,'SELECT `imageCompress` FROM `images` WHERE `imageID` = 7');
$t->check('and is stored', '9' === (string)$r['imageCompress']);

// A column nobody set is not read or validated. An image whose required path
// is empty (written by another tool) can still be renamed; a full-row write
// would refuse it for a column the edit never touched.
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageOSID`) VALUES (8, 'nopath', '', 1, 1, 5)"
);
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$np = new Image(8);
$np->set('description', 'renamed anyway');
$t->check('an untouched empty required column does not refuse the save', (bool)$np->save());
$r = dirtyRow($pdo,'SELECT `imageDesc` FROM `images` WHERE `imageID` = 8');
$t->check('and the edit landed', 'renamed anyway' === $r['imageDesc']);

// ---------------------------------------------------------------------------
// 3b. A host on a DISABLED image keeps it through an unrelated edit.
//
// The host General tab renders an image select and posts imageID on every
// save. buildSelectBox() used to drop a disabled image, so the select showed
// "Please select" (an empty value), the form posted '' and the write of an
// emptied nullable *id (3a above) cleared hostImage on a description edit.
// The select now keeps the selected item, marked as disabled.
// ---------------------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageOSID`, `imageEnabled`) "
    . "VALUES (9, 'off-img', '/images/off', 1, 1, 5, 0), (10, 'other-off', '/images/o2', 1, 1, 5, 0)"
);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 9 WHERE `hostID` = 1');
$pdo->exec('UPDATE `images` SET `imageEnabled` = 1 WHERE `imageID` = 7');
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$html = (new ImageManager())->buildSelectBox(9, 'image');
$posted = preg_match('/<option value="([^"]*)"[^>]* selected/', $html, $m) ? $m[1] : '';
$t->check('the select keeps the selected disabled image, as selected', '9' === $posted);
$t->check('and marks it as disabled', false !== strpos($html, 'off-img - (9) (disabled)'));
$t->check('a disabled image that is not selected is still not offered', false === strpos($html, 'other-off'));
$t->check(
    'an enabled image is offered without the mark',
    1 === preg_match('/<option value="7"[^>]*>[^<]*\(7\)<\/option>/', $html)
);
$h = new Host(1);
$h->set('description', 'edited with a disabled image')->set('imageID', $posted);
$t->check('the host saves', (bool)$h->save());
$r = dirtyRow($pdo, 'SELECT `hostDesc`, `hostImage` FROM `hosts` WHERE `hostID` = 1');
$t->check('the description changed', 'edited with a disabled image' === $r['hostDesc']);
$t->check('the host stays on its disabled image', '9' === (string)$r['hostImage']);

// A filter limits what is offered, not what is selected: the same failure
// for any select built with a pick list.
$html = (new ImageManager())->buildSelectBox(8, 'image', 'name', [7]);
$t->check(
    'a filtered select still holds the selected item',
    1 === preg_match('/<option value="8"[^>]* selected/', $html)
);
$html = (new ImageManager())->buildSelectBox('', 'image', 'name', [7]);
$t->check('and offers only the pick list when nothing is selected', false === strpos($html, 'value="8"'));

// ---------------------------------------------------------------------------
// 4. An id with no row still INSERTs.
// ---------------------------------------------------------------------------
$ghost = new Group(4242);
$t->check('premise: no row, not found', !$ghost->wasFound());
$ghost->set('name', 'ghost');
$t->check('the save succeeds', (bool)$ghost->save());
$r = dirtyRow($pdo,'SELECT `groupID`, `groupName` FROM `groups` WHERE `groupID` = 4242');
$t->check('the row was INSERTed with the given id', 'ghost' === ($r['groupName'] ?? null));

// A brand new object INSERTs too.
$new = (new Group())->set('name', 'brand-new');
$t->check('a new object saves', (bool)$new->save());
$t->check('and gets an id', (int)$new->get('id') > 0);

// ---------------------------------------------------------------------------
// 5. userAuths.uaExpireDate is not bumped by an update of another column.
// ---------------------------------------------------------------------------
$pdo->exec(
    "INSERT INTO `userAuths` (`uaID`, `uaUserID`, `uaExpireDate`, `uaIsExpired`) "
    . "VALUES (1, 1, '2030-01-01 00:00:00', 0)"
);
$ua = new UserAuth(1);
$t->check('premise: the token loaded', $ua->wasFound());
$ua->set('isExpired', 1);
$t->check('the token saves', (bool)$ua->save());
$r = dirtyRow($pdo,'SELECT * FROM `userAuths` WHERE `uaID` = 1');
$t->check('isExpired was written', '1' === (string)$r['uaIsExpired']);
$t->check('the expiry did not move to now', '2030-01-01 00:00:00' === $r['uaExpireDate']);

// And a real change of the expiry is still written.
$ua->set('expire', '2031-02-03 04:05:06');
$ua->save();
$r = dirtyRow($pdo,'SELECT `uaExpireDate` FROM `userAuths` WHERE `uaID` = 1');
$t->check('an explicit new expiry is written', '2031-02-03 04:05:06' === $r['uaExpireDate']);

// ---------------------------------------------------------------------------
// 6. Audit: the written columns, none for a no-op, redaction still applied.
// ---------------------------------------------------------------------------
$audit = Audit::record(['type' => 'test', 'subjectType' => 'group', 'subjectID' => 1]);
$t->check('premise: an audit header exists', (bool)$audit);
$pdo->exec('DELETE FROM `auditChange`');

$g = new Group(1);
$g->set('name', 'audited-name');
$g->set('description', 'desc-from-B');   // same value, so not a change
$g->save();
$rows = $pdo->query('SELECT `acField`, `acOldValue`, `acNewValue` FROM `auditChange` ORDER BY `acField`')
    ->fetchAll(\PDO::FETCH_ASSOC);
$fields = array_column($rows, 'acField');
$t->check('one audit row, for the one column that changed', ['name'] === $fields);
$t->check(
    'with the old and the new value',
    'second-name' === ($rows[0]['acOldValue'] ?? null) && 'audited-name' === ($rows[0]['acNewValue'] ?? null)
);

$pdo->exec('DELETE FROM `auditChange`');
$g->save();
$t->check(
    'a no-op writes no audit row',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `auditChange`')->fetchColumn()
);

$pdo->exec('DELETE FROM `auditChange`');
$g->set('name', 'audited-name-2');
$g->save();
$rows = $pdo->query('SELECT `acOldValue`, `acNewValue` FROM `auditChange`')->fetchAll(\PDO::FETCH_ASSOC);
$t->check(
    'a second save in the request audits against the first, not the load',
    1 === count($rows) && 'audited-name' === $rows[0]['acOldValue']
);

// One diff drives both. A value that differs only in what save() trims is no
// change: no UPDATE and no audit row. NULL to '' is a change in both.
$pdo->exec('UPDATE `images` SET `imageFormat` = NULL, `imageCompress` = 6 WHERE `imageID` = 7');
$pdo->exec('DELETE FROM `auditChange`');
$i3 = new Image(7);
$updates = com($pdo, 'Com_update');
$i3->set('compress', '6 ');
$i3->save();
$t->check('a value equal after trimming is no UPDATE', com($pdo, 'Com_update') === $updates);
$t->check(
    'and no audit row',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `auditChange`')->fetchColumn()
);
$i3->set('format', '');
$i3->save();
$t->check('NULL to empty is an UPDATE', com($pdo, 'Com_update') === $updates + 1);
$fields = $pdo->query('SELECT `acField` FROM `auditChange`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('and an audit row for that column only', ['format'] === $fields);

// A sensitive field keeps its redaction. users.password is the model's.
$pdo->exec('DELETE FROM `auditChange`');
$u = new User(1);
$u->set('password', 'a-new-secret-value');
$u->save();
$rows = $pdo->query('SELECT `acField`, `acOldValue`, `acNewValue`, `acRedacted` FROM `auditChange`')
    ->fetchAll(\PDO::FETCH_ASSOC);
$pw = array_values(array_filter($rows, static function ($x) {
    return 'password' === $x['acField'];
}));
$t->check('the password change was audited', 1 === count($pw));
$t->check(
    'and redacted: neither value stored',
    1 === count($pw) && '1' === (string)$pw[0]['acRedacted']
    && '' === (string)$pw[0]['acNewValue'] && '' === (string)$pw[0]['acOldValue']
);

$t->finish();
