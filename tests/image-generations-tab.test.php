<?php
/**
 * The archive tier, UI side (#2331, S4): the image Generations tab and the
 * archive status of each storage node.
 *
 * It checks:
 *
 *  1. ImageManagement::imageGenerations() draws the generations table and
 *     the restores table, empty. The generations table carries the
 *     permission flags (image.create shows Restore, image.delete shows
 *     Delete), whether IMAGEARCHIVEGENERATIONS is off, and every text the
 *     script shows in data-i18n.
 *  2. The edit page lists the tab after the Integrity tab, and the script
 *     loads the rows with $.ajax from the generations sub, not $.apiCall.
 *  3. StorageGroupManagement::overviewNodeIntegrity() gives each node an
 *     `archive` key: archived rows kept, their bytes summed and formatted,
 *     and pending rows. A node with no imageArchive row gets null. The
 *     counts come from real SQL against a scratch imageArchive table.
 *  4. StorageNodeManagement::overviewPane() prints the same line in the
 *     header of the images card for a node with rows, and none without.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it. The database is
 * fog_generations_tab_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/image-generations-tab.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\Image;
use FOG\Items\User;
use FOG\Pages\ImageManagement;
use FOG\Pages\StorageGroupManagement;
use FOG\Pages\StorageNodeManagement;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the generations tab test is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-generations-tab');
$fake = FogTestHarness::fakeDb();

// The scratch database. Its name carries the process id (#2532).
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$server = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)$dsn), ';');
$dbName = 'fog_generations_tab_' . getmypid();
$admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE `' . $dbName . '`');
register_shutdown_function(static function () use ($admin, $dbName) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
});
$pdo = new \PDO(
    $server . ';dbname=' . $dbName,
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['imageArchive']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['imageArchiveStats']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['nfsGroupMembers']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['storageNodePaths']['create']));

// Node 5 holds two archived generations (1 KiB and 2 KiB), one pending, one
// broken and one deleting; only the archived bytes count. Node 6 has only a
// pending row: kept 0, not null. Node 7 has no row at all. Node 8 has one
// archived row and no store statistics (S6).
$row = $pdo->prepare(
    'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`) '
    . 'VALUES (?, ?, ?, ?, ?)'
);
foreach (
    [
        [1, 1, 5, 'archived', 1024],
        [1, 2, 5, 'archived', 2048],
        [1, 3, 5, 'pending', 999999],
        [2, 1, 5, 'broken', 777777],
        [2, 2, 5, 'deleting', 555555],
        [3, 1, 6, 'pending', 0],
        [4, 1, 8, 'archived', 512]
    ] as $r
) {
    $row->execute($r);
}
// The store statistics (S6). Node 5: 1 KiB on disk for 4 KiB of full
// copies, a 75% saving. Node 6: more on disk than the full copies, so no
// saving is shown. Node 7: a row, but no archive row, so still no line.
$stat = $pdo->prepare(
    'INSERT INTO `imageArchiveStats` (`iasNodeID`, `iasChunks`, `iasBytes`, `iasLogical`, `iasAt`) '
    . 'VALUES (?, ?, ?, ?, 1700000000)'
);
foreach ([[5, 4, 1024, 4096], [6, 3, 2048, 1024], [7, 1, 10, 100]] as $r) {
    $stat->execute($r);
}

// Every statement on imageArchive runs for real; the rest answer like the
// fake does (no rows).
$archiveSql = [];
$fake->responder = function ($sql, $binds) use ($pdo, &$archiveSql) {
    if (false === strpos($sql, '`imageArchive`')) {
        return null;
    }
    $archiveSql[] = $sql;
    $st = $pdo->prepare($sql);
    $st->execute($binds);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
};

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

$actor = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $actor);
}

/**
 * Sets the acting user's permissions and IMAGEARCHIVEGENERATIONS, draws the
 * Generations tab, and answers its output.
 *
 * @param array       $perms       The permissions of user 1.
 * @param string      $generations The setting's value.
 * @param string|null $keep        The image's own keep number (S5); null
 *                                 inherits the setting.
 *
 * @return string
 */
function drawGenerations(array $perms, $generations, $keep = null)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        ['IMAGEARCHIVEGENERATIONS' => ['value' => $generations, 'ts' => time()]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    $page = new class extends ImageManagement {
        public function __construct()
        {
        }
        public function useObj($obj)
        {
            $this->obj = $obj;
        }
    };
    $page->useObj((new Image())->set('archiveKeep', $keep));
    ob_start();
    $page->imageGenerations();
    return (string)ob_get_clean();
}

/**
 * The attributes of the element with one id.
 *
 * @param string $html The markup.
 * @param string $id   The id.
 *
 * @return array name => decoded value; empty when there is no such element
 */
function attrsOf($html, $id)
{
    $doc = new \DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<html><body>' . $html . '</body></html>');
    libxml_clear_errors();
    $el = $doc->getElementById($id);
    $out = [];
    if (null === $el) {
        return $out;
    }
    foreach ($el->attributes as $a) {
        $out[$a->name] = $a->value;
    }
    return $out;
}

// 1. The tab, for a user with every image permission and history on.
$full = drawGenerations(['image.view', 'image.create', 'image.delete'], '3');
$gen = attrsOf($full, 'image-generations-table');
$t->check('the generations table is drawn', [] !== $gen);
$t->check(
    'the restores table is drawn',
    [] !== attrsOf($full, 'image-restores-table')
);
$t->check(
    'both tables are drawn empty: the script fills them',
    2 === substr_count($full, '<thead></thead><tbody></tbody></table>')
);
$t->check(
    'image.create and image.delete set both permission flags',
    '1' === ($gen['data-can-restore'] ?? null)
        && '1' === ($gen['data-can-delete'] ?? null)
);
$t->check(
    'history on: the off flag is 0',
    '0' === ($gen['data-history-off'] ?? null)
);
$i18n = json_decode((string)($gen['data-i18n'] ?? ''), true);
$t->check('data-i18n is JSON', is_array($i18n));
$i18n = is_array($i18n) ? $i18n : [];
$t->check(
    'the four generation states carry their labels',
    'Waiting to be chunked (full size)' === ($i18n['states']['pending'] ?? null)
        && isset($i18n['states']['archived'], $i18n['states']['broken'], $i18n['states']['deleting'])
);
$t->check(
    'checked against: recorded manifest and no recorded manifest',
    ['manifest' => 'recorded manifest', 'ingest' => 'no recorded manifest']
        === ($i18n['checked'] ?? null)
);
$t->check(
    'every restore state carries a label',
    [] === array_diff(
        ['queued', 'running', 'placing', 'done', 'failed'],
        array_keys($i18n['restoreStates'] ?? [])
    )
);
$t->check(
    'the empty, off and confirm texts',
    'No archived generations.' === ($i18n['empty'] ?? null)
        && 'Generation history is off. Set IMAGEARCHIVEGENERATIONS under FOG Configuration.'
            === ($i18n['off'] ?? null)
        && 'Delete generation {generation} of this image? It cannot be restored afterward.'
            === ($i18n['confirmDelete'] ?? null)
);
$t->check(
    'the column headings of both tables',
    ['Generation', 'State', 'Size', 'Checked against', 'Created', 'Label', '']
        === ($i18n['generationHeadings'] ?? null)
        && ['Generation', 'New image', 'State', 'Checked against', 'Message', 'Created']
            === ($i18n['restoreHeadings'] ?? null)
);
$t->check(
    'the button labels',
    'Restore' === ($i18n['restore'] ?? null) && 'Delete' === ($i18n['delete'] ?? null)
);
$t->check(
    'the restore confirm texts: with the size, and the first sentence only (S6)',
    'Restore generation {generation} as a new image? It needs about {size} free on the storage node.'
        === ($i18n['confirmRestore'] ?? null)
        && 'Restore generation {generation} as a new image?' === ($i18n['confirmRestoreNoSize'] ?? null)
);

// A viewer: no button flag. History off: the flag is 1, for "0" and for a
// missing value alike.
$view = attrsOf(drawGenerations(['image.view'], '0'), 'image-generations-table');
$t->check(
    'image.view alone sets neither permission flag',
    '0' === ($view['data-can-restore'] ?? null)
        && '0' === ($view['data-can-delete'] ?? null)
);
$t->check(
    'IMAGEARCHIVEGENERATIONS 0: the off flag is 1',
    '1' === ($view['data-history-off'] ?? null)
);
$create = attrsOf(drawGenerations(['image.create'], ''), 'image-generations-table');
$t->check(
    'image.create alone shows Restore and not Delete',
    '1' === ($create['data-can-restore'] ?? null)
        && '0' === ($create['data-can-delete'] ?? null)
);
$t->check(
    'no settings value reads as off',
    '1' === ($create['data-history-off'] ?? null)
);
$delete = attrsOf(drawGenerations(['image.delete'], '2'), 'image-generations-table');
$t->check(
    'image.delete alone shows Delete and not Restore',
    '0' === ($delete['data-can-restore'] ?? null)
        && '1' === ($delete['data-can-delete'] ?? null)
);

// S5: the off flag follows the image. Global 0 with an own keep of 5 is on
// (no note); global 3 with an own keep of 0 is off, and the image does not
// inherit, so the script shows "off for this image" and no settings link.
$own5 = attrsOf(drawGenerations(['image.view'], '0', '5'), 'image-generations-table');
$t->check(
    'global 0 and image keep 5: the off flag is 0 and the image does not inherit',
    '0' === ($own5['data-history-off'] ?? null) && '0' === ($own5['data-inherits'] ?? null)
);
$own0 = attrsOf(drawGenerations(['image.view'], '3', '0'), 'image-generations-table');
$t->check(
    'global 3 and image keep 0: the off flag is 1 and the image does not inherit',
    '1' === ($own0['data-history-off'] ?? null) && '0' === ($own0['data-inherits'] ?? null)
);
$inh = attrsOf(drawGenerations(['image.view'], '0'), 'image-generations-table');
$t->check(
    'global 0 and no own number: the off flag is 1 and the image inherits',
    '1' === ($inh['data-history-off'] ?? null) && '1' === ($inh['data-inherits'] ?? null)
);
$t->check(
    'image.edit sets the edit flag, and image.view alone does not',
    '1' === (attrsOf(drawGenerations(['image.edit'], '3'), 'image-generations-table')['data-can-edit'] ?? null)
        && '0' === ($view['data-can-edit'] ?? null)
);
$t->check(
    'the off-for-this-image text is in data-i18n',
    'Generation history is off for this image.' === ($i18n['offImage'] ?? null)
);

// 2. The wiring: the tab follows Integrity, and the script's load.
$src = (string)file_get_contents($root . '/src/Pages/ImageManagement.php');
$integrityAt = strpos($src, "'id' => 'image-integrity'");
$generationsAt = strpos($src, "'id' => 'image-generations'");
$t->check(
    'the Generations tab is listed after the Integrity tab',
    false !== $integrityAt && false !== $generationsAt
        && $generationsAt > $integrityAt
        && false !== strpos($src, '$this->imageGenerations();')
);
$js = (string)file_get_contents($root . '/management/js/fog/image/fog.image.edit.js');
$t->check(
    'the script loads on shown.bs.tab and from the #image-generations hash',
    false !== strpos($js, "genTab.on('shown.bs.tab', loadGenerations)")
        && false !== strpos($js, "window.location.hash === '#image-generations'")
);
$t->check(
    'the load is a $.ajax POST of imageid to the generations sub, as JSON',
    1 === preg_match(
        "/function loadGenerations\(\) \{.*?\\$\.ajax\(\{\s*type: 'POST',\s*"
        . "url: [^\\n]*'&sub=generations',\s*data: \{imageid: Common\.id\},\s*"
        . "dataType: 'json'/s",
        $js
    )
);
$t->check(
    'restore and delete post their subs through $.apiCall with the generation',
    false !== strpos($js, "generationAction('restoregeneration', btn)")
        && false !== strpos($js, "generationAction('deletegeneration', \$(this))")
        && false !== strpos($js, '{imageid: Common.id, generation: gen}')
);
// S6: Restore asks first. The size rides on the button, escaped, and the
// confirm names it only when there is one; a cancel posts nothing.
$restoreHandler = '';
if (preg_match("/genTable\\.on\\('click', '\\.image-generation-restore', function\\(e\\) \\{(.*?)\\n        \\}\\);/s", $js, $m)) {
    $restoreHandler = $m[1];
}
$t->check(
    'the Restore button carries the escaped restoreSize, and its click confirms before it posts',
    false !== strpos($js, "'data-restore-size=\"' + \$.escapeHtml(r.restoreSize || '') + '\">'")
        && 1 === preg_match(
            "/size === ''\\s*\\?\\s*String\\(genI18n\\.confirmRestoreNoSize \\|\\| ''\\)\\s*"
            . ":\\s*String\\(genI18n\\.confirmRestore \\|\\| ''\\)\\.replace\\('\\{size\\}', size\\)/",
            $restoreHandler
        )
        && 1 === preg_match(
            "/if \\(!window\\.confirm\\(text\\.replace\\('\\{generation\\}', gen\\)\\)\\) \\{\\s*return;\\s*\\}\\s*"
            . "generationAction\\('restoregeneration', btn\\);/",
            $restoreHandler
        )
);
$t->check(
    'Delete asks first; no timer reschedules the load',
    false !== strpos($js, 'window.confirm(')
        && 1 !== preg_match('/setTimeout\(\s*loadGenerations/', $js)
        && 1 !== preg_match('/setInterval\(\s*loadGenerations/', $js)
);
$t->check(
    'the script posts updategeneration for Protect and for the label, shows the off note by inheritance, and hides Delete on a protected row',
    1 === preg_match("/generationAction\\('updategeneration',\\s*btn,\\s*\\{\\s*protected:/", $js)
        && 1 === preg_match("/generationAction\\('updategeneration',\\s*btn,\\s*\\{\\s*label:/", $js)
        // The field reaches the post only through this merge.
        && false !== strpos($js, '$.extend({imageid: Common.id, generation: gen}, extra || {})')
        && false !== strpos($js, 'class="btn btn-secondary btn-sm image-generation-protect"')
        && false !== strpos($js, 'genOff && !genInherits')
        && false !== strpos($js, 'genCanDelete && !r.protected')
);
$t->check(
    'the buttons use the classes of the button table',
    false !== strpos($js, 'class="btn btn-primary btn-sm image-generation-restore"')
        && false !== strpos($js, 'class="btn btn-danger btn-sm image-generation-delete"')
);

// 3. The archive key of the group overview.
$nodes = StorageGroupManagement::overviewNodeIntegrity(
    1,
    [['id' => 5], ['id' => 6], ['id' => 7], ['id' => 8]]
);
$t->check(
    'node 5: two kept, 3 KiB, one waiting; broken and deleting are not counted; the store with a 75% saving (got ' . json_encode($nodes[0]['archive'] ?? false) . ')',
    [
        'kept' => 2,
        'size' => '3.00 KiB',
        'pending' => 1,
        'store' => ['bytes' => '1.00 KiB', 'chunks' => 4, 'saving' => 75],
        'text' => 'Archive: 2 kept, 3.00 KiB; 1 waiting; store 1.00 KiB on disk, 4 chunks, saving 75% against full copies'
    ] === ($nodes[0]['archive'] ?? false)
);
$t->check(
    'node 6: only a pending row is kept 0, not null; more on disk than the full copies shows no saving (got ' . json_encode($nodes[1]['archive'] ?? false) . ')',
    [
        'kept' => 0,
        'size' => '0.00 iB',
        'pending' => 1,
        'store' => ['bytes' => '2.00 KiB', 'chunks' => 3, 'saving' => null],
        'text' => 'Archive: 0 kept, 0.00 iB; 1 waiting; store 2.00 KiB on disk, 3 chunks'
    ] === ($nodes[1]['archive'] ?? false)
);
$t->check(
    'node 7: no archive row is null, even with a statistics row',
    array_key_exists('archive', $nodes[2]) && null === $nodes[2]['archive']
);
$t->check(
    'node 8: no statistics row: the S4 line alone (got ' . json_encode($nodes[3]['archive'] ?? false) . ')',
    [
        'kept' => 1,
        'size' => '512.00 iB',
        'pending' => 0,
        'store' => null,
        'text' => 'Archive: 1 kept, 512.00 iB; 0 waiting'
    ] === ($nodes[3]['archive'] ?? false)
);
$t->check(
    'one archive statement for every node of the group',
    1 === count($archiveSql)
);
// Node 9: a store with no full size (nothing kept): no saving either, and
// no division by zero.
$row->execute([5, 1, 9, 'pending', 0]);
$stat->execute([9, 0, 0, 0]);
$zero = (new \FOG\Managers\ImageArchiveManager())->nodeSummaries([9]);
$t->check(
    'a store with no full size ends at the chunk count (got ' . json_encode($zero) . ')',
    isset($zero[9]) && null === $zero[9]['store']['saving']
        && 'Archive: 0 kept, 0.00 iB; 1 waiting; store 0.00 iB on disk, 0 chunks'
            === \FOG\Managers\ImageArchiveManager::summaryText($zero[9])
);
$sgJs = (string)file_get_contents(
    $root . '/management/js/fog/storagegroup/fog.storagegroup.overview.js'
);
$t->check(
    'the group overview script draws the server\'s text, escaped',
    false !== strpos($sgJs, "\$.escapeHtml(String(a.text || ''))")
        && false !== strpos($sgJs, 'archiveSummary(n.archive)')
);

// 4. The node overview pane prints the line only for a node with rows.
/**
 * Draws the storage node overview pane of one node.
 *
 * @param int $nodeID The node.
 *
 * @return string
 */
function drawNodePane($nodeID)
{
    $page = new class extends StorageNodeManagement {
        public function __construct()
        {
        }
        public function useObj($obj)
        {
            $this->obj = $obj;
        }
    };
    $page->useObj(
        new class ($nodeID) {
            private $id;
            public function __construct($id)
            {
                $this->id = $id;
            }
            public function get($key)
            {
                return [
                    'id' => $this->id,
                    'name' => 'node' . $this->id,
                    'storagegroupID' => 1,
                    'isMaster' => '1',
                    'isEnabled' => '1',
                    'ip' => '192.0.2.5'
                ][$key] ?? '';
            }
            public function isValid()
            {
                return true;
            }
        }
    );
    ob_start();
    $page->overviewPane();
    return (string)ob_get_clean();
}
$pane5 = drawNodePane(5);
$t->check(
    'a node with rows shows the archive line, with its store statistics, in the images card header',
    1 === preg_match(
        '#<h4 class="card-title">Images in the Storage Group</h4>'
        . '<span[^>]*id="storagenode-overview-archive">'
        . 'Archive: 2 kept, 3\.00 KiB; 1 waiting; store 1\.00 KiB on disk, 4 chunks, '
        . 'saving 75% against full copies</span></div>#',
        $pane5
    )
);
$t->check(
    'a node with rows and no statistics row shows the S4 line alone',
    1 === preg_match(
        '#<span[^>]*id="storagenode-overview-archive">Archive: 1 kept, 512\.00 iB; 0 waiting</span>#',
        drawNodePane(8)
    )
);
$t->check(
    'a node with no row shows no archive line',
    false === strpos(drawNodePane(7), 'storagenode-overview-archive')
);

$t->finish();
