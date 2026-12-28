<?php
/**
 * The buttons Enable, Disable, Replicate on and Replicate off against a
 * scratch database (#3843).
 *
 * The REAL pages (image, snapin and storage sync), the REAL models, the REAL
 * audit log and the REAL database. tests/item-switch-permission.test.php holds
 * the CSRF gate, the permissions, the 405 and the buttons, through the real
 * dispatch.
 *
 * THE RISK. One request writes a setting of many items. It must keep the rules
 * of the model, change nothing else, and say which items it did not change:
 *
 *  - who asks: an item out of scope refuses the whole request;
 *  - two at once: the same value twice, a save of the name on the edit page,
 *    and a delete before and during the save. The last three run as a second
 *    process that waits for a row lock;
 *  - an error: an image that waits for its first pull, and a save that the
 *    database refuses. The other items are saved. A failed read, and a model
 *    that throws;
 *  - edge input: an image that uses the WIM file of another image, no item, an
 *    item that is not an ID, the same ID twice, another field, and a value
 *    that is not 0 or 1.
 *
 * And: only the one column changes, each changed item gets one audit change,
 * and no edit hook runs.
 *
 * FOG_TEST_SERIAL: it holds a row lock in one connection until another one
 * waits for it.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_itemswitch_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/item-switch-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP item switch DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

/** The arguments of a child: the database, the hidden image ID, node, post. */
$child = isset($argv[1]) ? (array)json_decode((string)base64_decode($argv[1]), true) : [];
if ($child) {
    FogTestHarness::boot('item-switch-db-child');
    $pdo = efdConnect($child['database']);
    efdBind($pdo, $child['database']);
} else {
    $pdo = efdBoot('itemswitch');
}
// The seed rows name only the columns the tests read.
$pdo->exec("SET SESSION sql_mode = ''");
// Some writes fail on purpose, and each one is logged.
ini_set('error_log', '/dev/null');
@mkdir(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);
FogTestHarness::setStatic('FOGBase', 'ajax', true);

/** The real pages, with the auth gate off and the answer captured. */
class IswImagePage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}
/** @see IswImagePage */
class IswSnapinPage extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;
}
/** @see IswImagePage */
class IswSyncPathPage extends \FOG\Pages\SyncPathManagement
{
    use EfdPageStub;
}
/** A model whose save() throws. */
class IswThrows
{
    /** @var \Throwable */
    public static $thrown;
    public function wasFound()
    {
        return true;
    }
    public function get($key)
    {
        return 'name' === $key ? 'probe' : 1;
    }
    public function set($key, $value)
    {
        return $this;
    }
    public function save()
    {
        throw self::$thrown;
    }
}
/** The image page with that model: the helper loads the class of the node. */
class IswThrowsPage extends IswImagePage
{
    public $node = 'iswthrows';
}
const ISW_PAGES = [
    'image' => IswImagePage::class,
    'snapin' => IswSnapinPage::class,
    'syncpath' => IswSyncPathPage::class,
    'iswthrows' => IswThrowsPage::class,
];

/**
 * One post to sub=itemswitch.
 *
 * @param string $node the page's node
 * @param array  $post the POST fields
 *
 * @return array [int status, array body]
 */
function iswAsk($node, array $post)
{
    efdRequest($node, '', $post);
    $GLOBALS['sub'] = 'itemswitch';
    unset($GLOBALS['id']);
    // The permission gate of a request writes this row first.
    Audit::record(['type' => 'route.gate', 'permission' => $node . '.edit']);
    $class = ISW_PAGES[$node];
    ob_start();
    try {
        (new $class())->itemswitchPost();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (array)$sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
}

if ($child) {
    // A user with the edit permission and no other.
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => [$child['node'] . '.edit']]);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(1));
    }
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use ($child) {
            if ((int)$child['hidden'] === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
    // The refusal of an item out of scope ends the process.
    $GLOBALS['isw_answer'] = null;
    register_shutdown_function(static function () {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        echo 'MARKER ' . json_encode($GLOBALS['isw_answer'] ?? [http_response_code(), []]) . "\n";
    });
    FogTestHarness::markVerdict();
    $GLOBALS['isw_answer'] = iswAsk($child['node'], $child['post']);
    exit(0);
}

$t = new FogChecks();
// The edit form of an image joins these.
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')");
$database = 'fog_editfield_itemswitch_' . getmypid();

/** Puts the world back: images 1 to 5, snapins 1 and 2, sync items 1 and 2. */
$seed = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    efdClear($pdo, ['images', 'imageGroupAssoc', 'remoteImages', 'snapins', 'snapinGroupAssoc', 'syncPaths', 'auditLog', 'auditChange', 'history']);
    // Image 3 waits for its first pull. Image 5 uses the WIM file of image 4.
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEnabled`, `imageReplicate`, `imageEngine`, `imageWimSourceID`) VALUES'
        . " (1, 'one', 'one', 1, 1, 1, 1, 1, 'partclone', NULL), (2, 'two', 'two', 1, 1, 1, 1, 1, 'partclone', NULL),"
        . " (3, 'pull', 'pull', 1, 1, 1, 0, 0, 'partclone', NULL), (4, 'wim', 'wim', 1, 1, 1, 1, 1, 'wim', NULL),"
        . " (5, 'edition', 'edition', 1, 1, 1, 1, 0, 'wim', 4)"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (1, 2, 0)');
    $pdo->exec('INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`) VALUES (1, 1, 1, 3)');
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'snap one', 'a.msi'), (2, 'snap two', 'b.msi')");
    $pdo->exec("INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (1, 'drivers', 'drivers-x'), (2, 'tools', 'tools-x')");
    Audit::restoreCurrent(null);
};
/** The first column of a query, joined with commas. */
$one = static function ($sql) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
};
/** Enabled and Replicate of every image. */
$images = static function () use ($one) {
    return $one('SELECT CONCAT(`imageEnabled`, `imageReplicate`) FROM `images` ORDER BY `imageID`');
};
const ISW_START = '11,11,00,11,10';
/** The audit changes: subject, ID, field, old, new. */
$changes = static function () use ($one) {
    return $one(
        "SELECT CONCAT_WS(':', `acSubjectType`, `acSubjectID`, `acField`, `acOldValue`, `acNewValue`)"
        . " FROM `auditChange` WHERE `acSubjectType` IN ('image', 'snapin', 'syncpath') ORDER BY `acID`"
    );
};
/** The audit row of the last request. */
$outcome = static function () use ($one) {
    return $one("SELECT CONCAT(`alOutcome`, ':', `alText`) FROM `auditLog` WHERE `alType` = 'route.gate' ORDER BY `alID` DESC LIMIT 1");
};
$post = static function (array $items, $field, $value) {
    return ['items' => $items, 'field' => $field, 'value' => $value];
};
/** Every column of the images but the two settings. */
$rest = static function () use ($pdo) {
    return array_map(static function (array $row) {
        unset($row['imageEnabled'], $row['imageReplicate']);
        return $row;
    }, $pdo->query('SELECT * FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_ASSOC));
};

// --------------------------------------------------------------- 1. it works

$hooks = [];
foreach (['IMAGE_EDIT_POST', 'SNAPIN_EDIT_POST', 'SYNCPATH_EDIT_POST'] as $event) {
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register($event, static function () use (&$hooks, $event) {
        $hooks[] = $event;
    });
}
$seed();
$before = $rest();
$got = iswAsk('image', $post(['1', '2'], 'isEnabled', '0'));
$t->check('Disable: 202, and it names the images: ' . json_encode($got), 202 === $got[0] && 'Changed: one, two.' === ($got[1]['msg'] ?? ''));
$t->check('Disable: only the two images change: ' . $images(), '01,01,00,11,10' === $images());
$t->check('Disable: no other column changes', $before === $rest());
$t->check('Disable: the storage groups stay', '1:1,2:0' === $one("SELECT CONCAT(`igaStorageGroupID`, ':', `igaPrimary`) FROM `imageGroupAssoc` ORDER BY `igaStorageGroupID`"));
$t->check('Disable: one audit change for each image: ' . $changes(), 'image:1:isEnabled:1:0,image:2:isEnabled:1:0' === $changes());
$t->check(
    'Disable: the audit row of the request says how many: ' . $outcome(),
    'allowed:set isEnabled to 0: changed 2, no change needed 0, not changed 0' === $outcome()
);
// It sets a value and is no toggle: the second person changes nothing.
$got = iswAsk('image', $post(['1', '2'], 'isEnabled', '0'));
$t->check(
    'a second click changes nothing, and says so: ' . json_encode($got),
    202 === $got[0] && 'No change was needed: one, two.' === ($got[1]['msg'] ?? '')
    && '01,01,00,11,10' === $images() && 2 === substr_count($changes(), 'image:')
);
$got = iswAsk('image', $post(['1', '4'], 'isEnabled', '1'));
$t->check(
    'mixed rows get one value: ' . json_encode($got),
    202 === $got[0] && "Changed: one.\nNo change was needed: wim." === ($got[1]['msg'] ?? '') && '11,01,00,11,10' === $images()
);
foreach ([
    ['image', 'images', 'imageReplicate', 'imageID'],
    ['snapin', 'snapins', 'sReplicate', 'sID'],
    ['syncpath', 'syncPaths', 'spToReplicate', 'spID'],
] as list($node, $table, $column, $idColumn)) {
    $seed();
    $stored = "SELECT `$column` FROM `$table` WHERE `$idColumn` < 3 ORDER BY `$idColumn`";
    $got = iswAsk($node, $post(['2'], 'toReplicate', '0'));
    $t->check("$node: Replicate off changes the one item: " . json_encode($got), 202 === $got[0] && '1,0' === $one($stored));
    $got = iswAsk($node, $post(['2'], 'toReplicate', '1'));
    $t->check("$node: Replicate on changes it back: " . json_encode($got), 202 === $got[0] && '1,1' === $one($stored));
    $t->check("$node: one audit change for each request: " . $changes(), "$node:2:toReplicate:1:0,$node:2:toReplicate:0:1" === $changes());
    $got = iswAsk($node, $post(['1', '2'], 'isEnabled', '0'));
    $t->check("$node: Disable: " . json_encode($got), 202 === $got[0] && 4 === substr_count($changes(), "$node:"));
}
$t->check('no edit hook runs: ' . implode(',', $hooks), [] === $hooks);

// ------------------------------------------------------------- 2. edge input

foreach ([
    'no item' => ['field' => 'isEnabled', 'value' => '0'],
    'an empty list' => $post([], 'isEnabled', '0'),
    'one item that is no list' => ['items' => '1', 'field' => 'isEnabled', 'value' => '0'],
    'an item that is no ID beside one that is' => $post(['1', '2x'], 'isEnabled', '0'),
    'the ID 0' => $post(['1', '0'], 'isEnabled', '0'),
    'a list in the list' => $post(['1', ['2']], 'isEnabled', '0'),
    'another field' => $post(['1'], 'protected', '0'),
    'the column name' => $post(['1'], 'imageEnabled', '0'),
    'a list of fields' => $post(['1'], ['isEnabled'], '0'),
    'no field' => ['items' => ['1'], 'value' => '0'],
    'the value 2' => $post(['1'], 'isEnabled', '2'),
    'the value -1' => $post(['1'], 'isEnabled', '-1'),
    'an empty value' => $post(['1'], 'isEnabled', ''),
    'a value that is a word' => $post(['1'], 'isEnabled', 'off'),
    'no value' => ['items' => ['1'], 'field' => 'isEnabled'],
] as $what => $posted) {
    $seed();
    $got = iswAsk('image', $posted);
    $t->check("$what: 400 and a reason (got " . json_encode($got) . ')', 400 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), 'Nothing was changed.'));
    $t->check("$what: nothing changed", ISW_START === $images() && '' === $changes());
    $t->check("$what: the audit row says failed", 0 === strpos($outcome(), 'failed:'));
}
$seed();
$got = iswAsk('image', $post(['1', '1', '2', '1'], 'isEnabled', '0'));
$t->check(
    'the same ID twice counts once: ' . json_encode($got),
    202 === $got[0] && 'Changed: one, two.' === ($got[1]['msg'] ?? '') && 2 === substr_count($changes(), 'image:')
);

// An image that uses the WIM file of another image.
$seed();
$got = iswAsk('image', $post(['5'], 'isEnabled', '0'));
$t->check('an edition can be disabled: ' . json_encode($got), 202 === $got[0] && '11,11,00,11,00' === $images());
$got = iswAsk('image', $post(['5'], 'isEnabled', '1'));
$t->check('an edition can be enabled: ' . json_encode($got), 202 === $got[0] && ISW_START === $images());
$got = iswAsk('image', $post(['5', '3'], 'toReplicate', '1'));
$t->check(
    'an edition refuses Replicate on, and the other image is saved: ' . json_encode($got),
    400 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), "Changed: pull.\nNot changed: edition. ")
    && false !== strpos((string)$got[1]['error'], 'uses the WIM file of another image')
    && '11,11,01,11,10' === $images()
);

// --------------------------------------------------------------- 3. an error

$seed();
$pdo->exec('UPDATE `images` SET `imageEnabled` = 0');
$got = iswAsk('image', $post(['1', '3', '2'], 'isEnabled', '1'));
$t->check(
    'an image that waits for its first pull refuses Enable, and the others are saved: ' . json_encode($got),
    400 === $got[0]
    && "Changed: one, two.\nNot changed: pull. This image stays disabled until its first pull finishes, and while its files move."
        === ($got[1]['error'] ?? '')
    && '11,11,00,01,00' === $images()
);
$t->check(
    'the audit row says partial: ' . $outcome(),
    'partial:set isEnabled to 1: changed 2, no change needed 0, not changed 1 (ID 3)' === $outcome()
    && 2 === substr_count($changes(), 'image:')
);
foreach ([
    'one save fails' => ['NEW.`imageID` = 1', ['1', '2'], "Changed: two.\nNot changed: one. ", '11,01,00,11,10', 'partial:'],
    'every save fails' => ['1 = 1', ['1', '2'], "Not changed: one. ", ISW_START, 'failed:'],
] as $what => list($when, $items, $text, $want, $mark)) {
    $seed();
    $pdo->exec(
        "CREATE TRIGGER `refuse` BEFORE UPDATE ON `images` FOR EACH ROW IF $when "
        . "THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'secret text'; END IF"
    );
    $got = iswAsk('image', $post($items, 'isEnabled', '0'));
    $t->check(
        "$what: 500, and it names the image: " . json_encode($got),
        500 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), $text) && $want === $images()
    );
    $t->check("$what: the text of the database is not in the answer", false === strpos((string)json_encode($got), 'secret text'));
    $t->check("$what: the audit row says so: " . $outcome(), 0 === strpos($outcome(), $mark));
}

// Nothing was written, though one of the two has the value already.
$seed();
$got = iswAsk('image', $post(['1', '3', '99'], 'isEnabled', '1'));
$t->check(
    'nothing written and two refusals: the audit row says failed and names the IDs: ' . $outcome(),
    400 === $got[0] && ISW_START === $images()
    && 'failed:set isEnabled to 1: changed 0, no change needed 1, not changed 2 (ID 3, 99)' === $outcome()
);

// A failed read is not a deleted image.
$seed();
$pdo->exec('RENAME TABLE `images` TO `away`');
try {
    $got = iswAsk('image', $post(['1'], 'isEnabled', '0'));
} finally {
    $pdo->exec('RENAME TABLE `away` TO `images`');
}
$t->check(
    'a failed read answers 500, and not that the image is gone: ' . json_encode($got),
    500 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), 'Not changed: ID 1. The database could not read it.')
);

// A model that throws: the text can hold SQL or a path.
foreach ([new \PDOException('secret text'), new \TypeError('secret text')] as $thrown) {
    IswThrows::$thrown = $thrown;
    $got = iswAsk('iswthrows', $post(['1'], 'isEnabled', '0'));
    $t->check(
        get_class($thrown) . ' answers 500 with a general text: ' . json_encode($got),
        500 === $got[0] && 'Not changed: probe. The server reported an error. The fault log has the details.' === ($got[1]['error'] ?? '')
    );
}

// ------------------------------------------------------------ 4. two at once

// An item that is deleted before the click makes no row.
$seed();
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
$got = iswAsk('image', $post(['2', '1'], 'isEnabled', '0'));
$t->check(
    'a deleted image is named by its ID, and the other one is saved: ' . json_encode($got),
    400 === $got[0] && "Changed: one.\nNot changed: ID 2. It no longer exists." === ($got[1]['error'] ?? '')
    && '1,3,4,5' === $one('SELECT `imageID` FROM `images` ORDER BY `imageID`')
);

// The edit page was open: it saves the name, and does not undo the setting.
$seed();
$general = null;
foreach (efdForms(efdParse(efdRender(IswImagePage::class, 'image')), 'image') as list($tab, $form)) {
    if ('image-general' === $tab) {
        $general = $form;
    }
}
$fields = efdDefaults(efdElements($general));
$fields['fog_base'] = json_encode(efdBaseline(IswImagePage::class, 'image'));
$fields['image'] = 'renamed';
$got = iswAsk('image', $post(['1'], 'toReplicate', '0'));
list($status, $error) = efdPost(IswImagePage::class, 'image', 'image-general', $fields);
$t->check(
    "an open edit page that saves the name keeps the setting ($status $error)",
    202 === $got[0] && 202 === $status
    && 'renamed:10' === $one("SELECT CONCAT(`imageName`, ':', `imageEnabled`, `imageReplicate`) FROM `images` WHERE `imageID` = 1")
);

/** Runs one post in a second process. */
$start = static function ($hidden, $node, array $posted) use ($database) {
    $case = base64_encode((string)json_encode(['database' => $database, 'hidden' => $hidden, 'node' => $node, 'post' => $posted]));
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, $case], [1 => ['pipe', 'w']], $pipes);
    return [$process, $pipes[1]];
};
/** Its answer: [status, body]. */
$answer = static function (array $run) {
    $out = (string)stream_get_contents($run[1]);
    fclose($run[1]);
    proc_close($run[0]);
    return preg_match('/^MARKER (.*)$/m', $out, $m) ? (array)json_decode($m[1], true) : ['no marker', $out];
};
$other = efdConnect($database);
foreach ([
    'the same value' => [
        'UPDATE `images` SET `imageEnabled` = 0 WHERE `imageID` = 1', 202, 'Changed: one.', 'one:01', 1
    ],
    'a new name' => [
        "UPDATE `images` SET `imageName` = 'renamed' WHERE `imageID` = 1", 202, 'Changed: one.', 'renamed:01', 1
    ],
    'a delete' => [
        'DELETE FROM `images` WHERE `imageID` = 1', 400, 'Not changed: one. It no longer exists.', '', 0
    ],
] as $what => list($sql, $code, $text, $want, $count)) {
    $seed();
    $other->beginTransaction();
    $other->exec($sql);
    // The second process reads the old row, then its UPDATE waits.
    $run = $start(0, 'image', $post(['1'], 'isEnabled', '0'));
    $waits = false;
    for ($i = 0; $i < 400 && !$waits; $i++) {
        usleep(50000);
        foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $waits = $waits || ($database === $row['db'] && 0 === strpos((string)$row['Info'], 'UPDATE `images`'));
        }
    }
    $other->commit();
    $got = $answer($run);
    $t->check("two at once, $what: the second save waited for the first", $waits);
    $t->check(
        "two at once, $what: " . json_encode($got),
        $code === $got[0] && $text === ($got[1]['msg'] ?? $got[1]['error'] ?? '')
        && $want === $one("SELECT CONCAT(`imageName`, ':', `imageEnabled`, `imageReplicate`) FROM `images` WHERE `imageID` = 1")
    );
    $t->check("two at once, $what: $count audit changes: " . $changes(), $count === substr_count($changes(), 'image:'));
}

// --------------------------------------------------------------- 5. who asks

foreach ([['image', $images], ['snapin', static function () use ($one) {
    return $one('SELECT CONCAT(`sEnabled`, `sReplicate`) FROM `snapins` ORDER BY `sID`');
}]] as list($node, $state)) {
    $seed();
    $before = $state();
    $got = $answer($start(2, $node, $post(['1', '2'], 'isEnabled', '0')));
    $t->check(
        "$node: one item out of scope refuses the whole request: " . json_encode($got),
        403 === $got[0] && $before === $state() && '' === $changes()
    );
    $got = $answer($start(2, $node, $post(['1'], 'isEnabled', '0')));
    $t->check("$node: the item in scope alone is saved: " . json_encode($got), 202 === $got[0] && $before !== $state());
}

$t->finish();
