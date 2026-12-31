<?php
/**
 * The script history table and its manager (#2322, schema step 504).
 *
 * Every write of the script editor stores a revision. This pins the schema
 * step, the manifest that describes it, the model's field map, and the
 * manager against an in-memory table (tests/lib/revision-store.php): a
 * record stores one row, the newest 50 of a script in a group are kept and
 * another script or group is never pruned, a refused insert prunes nothing,
 * and a purge deletes only the rows its audit row named.
 *
 * The table holds root-run script text, so the model is not a REST class.
 *
 * Usage: php tests/storage-script-revisions.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/revision-store.php';

FogTestHarness::boot('storage-script-revisions');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web';

// ---------------------------------------------------------------------------
// Schema step 504 and FOG_SCHEMA.
// ---------------------------------------------------------------------------
$schema = (string)file_get_contents($web . '/commons/schema.php');
$system = (string)file_get_contents($web . '/src/Base/System.php');
preg_match_all('/^\/\/ (\d+)$/m', $schema, $labels);
$highest = max(array_map('intval', $labels[1]));
$t->check(
    'FOG_SCHEMA is the highest step label of schema.php, and that step is 504 or later',
    1 === preg_match("/define\\('FOG_SCHEMA', $highest\\);/", $system) && $highest >= 504
);
$t->check(
    'step 504 exists once',
    1 === preg_match_all('/^\/\/ 504$/m', $schema)
);
$step = [];
if (preg_match('/\n\/\/ 504\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    $step = eval('return ' . $m[1] . ';');
}
$create = $step[0] ?? '';
$t->check(
    'step 504 creates storageScriptRevisions',
    0 === strpos($create, 'CREATE TABLE IF NOT EXISTS `storageScriptRevisions`')
);
$t->check(
    'the history table has no foreign key, so it outlives a storage group',
    false === stripos($create, 'FOREIGN KEY') && false === stripos($create, 'REFERENCES')
);
$t->check(
    'the table uses the charset and format of the other #2322 tables (step 502)',
    false !== strpos($create, 'DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC')
);
$t->check(
    'root and name are utf8mb3_bin, so custom.sh and Custom.sh are two scripts',
    false !== strpos($create, '`ssrRoot` varchar(64) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin NOT NULL')
        && false !== strpos($create, '`ssrName` varchar(128) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin NOT NULL')
);
$t->check(
    'the content is MEDIUMBLOB, the bytes as written, so a 4-byte character is stored whole',
    false !== strpos($create, '`ssrContent` mediumblob NOT NULL,')
);
$t->check(
    'step 504 inserts the retention setting, 0 (forever) by default, once',
    1 === count($step) - 1
        && false !== strpos($step[1], "INSERT IGNORE INTO `globalSettings`")
        && false !== strpos($step[1], "'FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS'")
        && 1 === preg_match("/ before it takes effect\\.','0','Logging Settings'\\)/", $step[1])
);

// ---------------------------------------------------------------------------
// The manifest, the model and the foreign key map.
// ---------------------------------------------------------------------------
$manifest = require $web . '/commons/schema-expected.php';
$table = $manifest['tables']['storageScriptRevisions'] ?? [];
$t->check('the manifest has the table', [] !== $table);
$t->check(
    'the manifest create is the text of step 504',
    ($table['create'] ?? '') === $create
);
$ref = new \ReflectionProperty('FOG\Items\StorageScriptRevision', 'databaseFields');
$ref->setAccessible(true);
$fields = $ref->getValue(
    (new \ReflectionClass('FOG\Items\StorageScriptRevision'))->newInstanceWithoutConstructor()
);
$t->check(
    'the fields of the model are the columns of the manifest, in order',
    array_values($fields) === array_keys($table['columns'] ?? [])
);
$t->check(
    'the model has the nine fields the plan names',
    ['id', 'root', 'name', 'storagegroupID', 'action', 'hash', 'content', 'createdBy', 'createdTime']
        === array_keys($fields)
);
$constraints = require $web . '/commons/schema-constraints.php';
$mine = array_filter(
    $constraints,
    function ($c) {
        return 'storageScriptRevisions' === ($c['child'] ?? '');
    }
);
$t->check(
    'the model lists content as required, as a BLOB column has no DEFAULT',
    in_array('content', (new \ReflectionClass('FOG\Items\StorageScriptRevision'))->getDefaultProperties()['databaseFieldsRequired'], true)
);
$t->check(
    'the group column is classified audit with no action',
    1 === count($mine)
        && 'audit' === reset($mine)['class']
        && 'none' === reset($mine)['action']
);
$t->check(
    'the model is not a REST class',
    !in_array('storagescriptrevision', array_map('strtolower', \FOG\Router\Route::$validClasses), true)
);

// ---------------------------------------------------------------------------
// The manager.
// ---------------------------------------------------------------------------
$store = new RevisionStore();
$store->install($db);
$mgr = new \FOG\Managers\StorageScriptRevisionManager();
$t->check('the keep count is 50', 50 === (new \ReflectionClass($mgr))->getConstant('KEEP'));

// The actor is the signed-in user, and the time is now.
$signedIn = (new FOG\Items\User())->set('id', 1)->set('name', 'alice');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $signedIn);
$before = time();
$stored = $mgr->record('postdownload', 'a.sh', 2, 'save', "echo 1\n", str_repeat('a', 64));
$after = time();
$t->check(
    'record stores one row with the content, hash, the signed-in user and the current time',
    true === $stored
        && 1 === count($store->rows)
        && "echo 1\n" === $store->rows[0]['ssrContent']
        && 'alice' === $store->rows[0]['ssrCreatedBy']
        && strtotime($store->rows[0]['ssrCreatedTime'] . ' UTC') >= $before - 86400
        && strtotime($store->rows[0]['ssrCreatedTime'] . ' UTC') <= $after + 86400
        && 2 === $store->rows[0]['ssrStorageGroupID']
);
$t->check('hasAny sees it, in that group only', $mgr->hasAny('postdownload', 'a.sh', 2)
    && !$mgr->hasAny('postdownload', 'a.sh', 3)
    && !$mgr->hasAny('postinit', 'a.sh', 2)
    && !$mgr->hasAny('postdownload', 'b.sh', 2));

// Prune: 55 more of the same script, and bystanders in another group, another
// name and another root.
$mgr->record('postdownload', 'a.sh', 3, 'save', 'other group', 'h');
$mgr->record('postdownload', 'b.sh', 2, 'save', 'other name', 'h');
$mgr->record('postinit', 'a.sh', 2, 'save', 'other root', 'h');
for ($i = 1; $i <= 54; $i++) {
    $mgr->record('postdownload', 'a.sh', 2, 'save', "v$i", 'h' . $i);
}
$own = $store->of('postdownload', 'a.sh', 2);
$t->check('the newest 50 of a script in a group are kept', 50 === count($own));
$t->check(
    'the oldest are the ones that went, and the newest stays',
    'v54' === end($own)['ssrContent'] && 'v5' === $own[0]['ssrContent']
);
$t->check(
    'another group, another name and another root are not pruned',
    1 === count($store->of('postdownload', 'a.sh', 3))
        && 1 === count($store->of('postdownload', 'b.sh', 2))
        && 1 === count($store->of('postinit', 'a.sh', 2))
);

// The prune cannot read its boundary: the row is stored all the same.
$pruneStore = new RevisionStore();
$pruneStore->install($db);
$answer = $db->responder;
$db->responder = function ($sql, $params) use ($answer) {
    if (false !== strpos($sql, 'OFFSET')) {
        \FOG\Db\PDODB::$failedQueries++;
        return [];
    }
    return $answer($sql, $params);
};
$t->check(
    'a failed read in the prune does not say that the revision was not stored',
    true === $mgr->record('postdownload', 'a.sh', 2, 'save', 'x', 'h') && 1 === count($pruneStore->rows)
);
$store->install($db);

$history = $mgr->history('postdownload', 'a.sh', 2);
$t->check(
    'history lists newest first and carries no content',
    50 === count($history)
        && $history[0]['ssrID'] > $history[1]['ssrID']
        && !array_key_exists('ssrContent', $history[0])
        && 'v54' === $store->rows[array_search($history[0]['ssrID'], array_column($store->rows, 'ssrID'), true)]['ssrContent']
);
$one = $mgr->one($history[0]['ssrID']);
$t->check(
    'one() returns the row with its content, and null for an unknown id',
    'v54' === $one['ssrContent'] && null === $mgr->one(999999)
);

// A refused insert stores nothing and prunes nothing.
$before = count($store->rows);
$store->failInsert = true;
$t->check(
    'a refused insert answers false and removes nothing',
    false === $mgr->record('postdownload', 'a.sh', 2, 'save', 'x', 'h')
        && $before === count($store->rows)
);
$store->failInsert = false;

// Purge: only the listed script and group, only up to the listed id.
$targets = $mgr->purgeTargets('postdownload', 'a.sh', 2);
$t->check(
    'purgeTargets lists the ids and hashes of that script in that group only',
    50 === count($targets) && isset($targets[0]['ssrHash']) && !isset($targets[0]['ssrContent'])
);
$late = $mgr->record('postdownload', 'a.sh', 2, 'save', 'late', 'hl');
$mgr->purge('postdownload', 'a.sh', 2, (int)end($targets)['ssrID']);
$left = $store->of('postdownload', 'a.sh', 2);
$t->check(
    'purge all deletes the listed rows, and not a row written after the list',
    1 === count($left) && 'late' === $left[0]['ssrContent']
);
$t->check(
    'purge does not touch another group, name or root',
    1 === count($store->of('postdownload', 'a.sh', 3))
        && 1 === count($store->of('postdownload', 'b.sh', 2))
        && 1 === count($store->of('postinit', 'a.sh', 2))
);
$id3 = $store->of('postdownload', 'a.sh', 3)[0]['ssrID'];
$mgr->purge('postdownload', 'a.sh', 2, $id3, $id3);
$t->check(
    'purge of one id from the wrong group deletes nothing',
    1 === count($store->of('postdownload', 'a.sh', 3))
);
$mgr->purge('postdownload', 'a.sh', 3, $id3, $id3);
$t->check(
    'purge of one id deletes that row',
    0 === count($store->of('postdownload', 'a.sh', 3))
);

// ---------------------------------------------------------------------------
// Two names that differ only in case are two scripts. The store compares
// under the collation of the shipped step 504 (tests/lib/revision-store.php),
// so a _ci column here would make every check below fail.
// ---------------------------------------------------------------------------
$store->rows = [];
$store->nextId = 1;
for ($i = 1; $i <= 52; $i++) {
    $mgr->record('postdownload', 'custom.sh', 2, 'save', "lower $i", 'h');
}
$mgr->record('postdownload', 'Custom.sh', 2, 'save', 'upper 1', 'h');
$mgr->record('postdownload', 'Custom.sh', 2, 'save', 'upper 2', 'h');
$t->check(
    'the prune of custom.sh does not take a row of Custom.sh',
    2 === count($store->of('postdownload', 'Custom.sh', 2))
        && 50 === count($store->of('postdownload', 'custom.sh', 2))
);
$t->check(
    'history lists the rows of one of the two names only',
    2 === count($mgr->history('postdownload', 'Custom.sh', 2))
        && 50 === count($mgr->history('postdownload', 'custom.sh', 2))
);
$t->check(
    'hasAny of a name that has no row of its own is false',
    false === $mgr->hasAny('postdownload', 'CUSTOM.sh', 2)
        && true === $mgr->hasAny('postdownload', 'Custom.sh', 2)
);
$upper = $mgr->purgeTargets('postdownload', 'Custom.sh', 2);
$t->check('the purge list of Custom.sh holds only its two rows', 2 === count($upper));
$mgr->purge('postdownload', 'Custom.sh', 2, (int)end($upper)['ssrID']);
$t->check(
    'purge all of Custom.sh leaves every row of custom.sh',
    0 === count($store->of('postdownload', 'Custom.sh', 2))
        && 50 === count($store->of('postdownload', 'custom.sh', 2))
);
$only = (int)current(array_column($store->of('postdownload', 'custom.sh', 2), 'ssrID'));
$mgr->purge('postdownload', 'Custom.sh', 2, $only, $only);
$t->check(
    'purge of one id by the other name deletes nothing',
    50 === count($store->of('postdownload', 'custom.sh', 2))
);

// ---------------------------------------------------------------------------
// The bytes as written: a 4-byte character and a line that is not UTF-8.
// ---------------------------------------------------------------------------
$bytes = "#!/bin/bash\n# \xF0\x9F\x98\x80 emoji\nprintf '\xff\xfe\x01'\n";
$hash = hash('sha256', $bytes);
$wideStore = new RevisionStore();
$wideStore->install($db);
$mgr->record('postdownload', 'wide.sh', 2, 'save', $bytes, $hash);
$back = $mgr->one($wideStore->rows[0]['ssrID']);
$t->check(
    'a revision with a 4-byte character and invalid UTF-8 reads back byte for byte, with a matching hash',
    $bytes === $back['ssrContent'] && $hash === hash('sha256', $back['ssrContent'])
);

$t->finish();
