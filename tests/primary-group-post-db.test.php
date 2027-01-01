<?php
/**
 * The Storage Groups tab of an image and of a snapin: the list that says which
 * group is the primary one, and the post that changes it (#4222).
 *
 * FOG_TEST_SERIAL: holds a row lock between two connections
 *
 * Checks, for both, that:
 *  - the list marks the group that FOG uses, also with no flag and with two, it
 *    marks none for an item in no group, and it writes nothing;
 *  - the list sends the number of associated groups;
 *  - a post leaves one flag, and an empty choice leaves none;
 *  - a post with a group that is not associated is refused and changes nothing;
 *  - after a database error nothing is changed, and the answer has no SQL;
 *  - a post waits for the other one, and then judges the rows as they are, also
 *    when a plugin that hides groups made the transaction start before the wait.
 *
 * Needs FOG_TEST_DSN. The scratch database is per run: wsafeSetup() names it
 * with getmypid(), and a child process gets that name.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/primary-group-post-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP primary group post: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/hidden-group-rig.php';

use FOG\Pages\ImageManagement;
use FOG\Pages\SnapinManagement;

/** Makes the page of an image or a snapin. */
$pageOf = static function (string $class): callable {
    return static function () use ($class) {
        return 'image' === $class
            ? new class extends ImageManagement {
                use EfdPageStub;
            }
        : new class extends SnapinManagement {
            use EfdPageStub;
        };
    };
};
/** Posts the tab: [status, body as text]. */
$post = static function (string $class, array $fields, string $hidden = '') use ($pageOf): array {
    return hiddenGroupPost($pageOf($class), $class, 1, "$class-storagegroup", $fields, $hidden);
};

// A child: --child <database> <class> <hidden> <fields as JSON>. With no fields
// it answers the list, which ends its process.
if ('--child' === ($argv[1] ?? '')) {
    list(, , $name, $class, $hidden, $fields) = $argv;
    FogTestHarness::boot('primary-group-post-child');
    $own = efdConnect($name);
    $own->exec("SET SESSION sql_mode = ''");
    efdBind($own, $name);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
    if ('' !== $hidden) {
        HiddenGroupPlugin::register();
    }
    if ('[]' === $fields) {
        FogTestHarness::markVerdict();
        HiddenGroupPlugin::set($hidden);
        efdRequest($class, '', []);
        while (ob_get_level()) {
            ob_end_clean();
        }
        echo 'ANSWER';
        $pageOf($class)()->getStoragegroupsList();
        exit(0);
    }
    $answer = $post($class, (array)json_decode($fields, true), $hidden);
    while (ob_get_level()) {
        ob_end_clean();
    }
    echo 'ANSWER' . json_encode($answer);
    // markVerdict(): the parent checks this process.
    FogTestHarness::markVerdict();
    exit(0);
}

$t = new FogChecks();
list($db, $pdo) = hiddenGroupBoot('primary-group-post-db');
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')");

/** Starts a child. stderr is a file: a full pipe would stop the child. */
$start = static function (string $class, string $hidden, array $fields) use ($db): array {
    $errors = (string)tempnam(sys_get_temp_dir(), 'fog-pgp-');
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--child', $db, $class, $hidden, (string)json_encode($fields)],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $errors, 'w']],
        $pipes
    );
    return [$process, $pipes[1], $errors];
};
/** The answer of a child, or its output when it gave none. */
$finish = static function (array $child): array {
    list($process, $pipe, $errors) = $child;
    $out = (string)stream_get_contents($pipe);
    fclose($pipe);
    proc_close($process);
    $answer = json_decode((string)substr((string)strstr($out, 'ANSWER'), 6), true);
    if (!is_array($answer)) {
        $answer = [0, $out . file_get_contents($errors)];
    }
    unlink($errors);
    return $answer;
};

// How often a race looks for the post that waits. After one that never came, the
// next ones look only a few times.
$looks = 250;
const REFUSED = 'This storage group is not associated. Nothing was changed.';
$tables = [
    'image' => ['images', 'imageID', 'imageGroupAssoc', 'igaImageID', 'igaStorageGroupID', 'igaPrimary'],
    'snapin' => ['snapins', 'sID', 'snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID', 'sgaPrimary']
];
$say = static function ($got): string {
    return ', got ' . substr((string)json_encode($got), 0, 400);
};

foreach ($tables as $class => list($items, $key, $assoc, $item, $group, $flag)) {
    /** The item, in these groups: id => flag. */
    $reset = static function (array $groups) use ($pdo, $class, $items, $assoc, $item, $group, $flag): void {
        $pdo->exec("DELETE FROM `$assoc`");
        $pdo->exec("DELETE FROM `$items`");
        $pdo->exec(
            'image' === $class
            ? "INSERT INTO images (imageID, imageName, imagePath, imageOSID, imageTypeID, imagePartitionTypeID, imageEnabled)
                VALUES (1, 'Win11', 'Win11', 1, 1, 1, 1)"
            : "INSERT INTO snapins (sID, sName, sFilePath, sArgs) VALUES (1, 'Tool', 'tool.ps1', '')"
        );
        foreach ($groups as $id => $primary) {
            $pdo->exec("INSERT INTO `$assoc` (`$item`, `$group`, `$flag`) VALUES (1, $id, '$primary')");
        }
    };
    /** The groups as stored: id => flag. */
    $links = static function () use ($pdo, $assoc, $group, $flag): array {
        return array_map('intval', $pdo->query("SELECT `$group`, IF(`$flag` = '1', 1, 0) FROM `$assoc` ORDER BY `$group`")
            ->fetchAll(\PDO::FETCH_KEY_PAIR));
    };
    /** The list: [the groups with the badge, recordsAssociated]. */
    $list = static function () use ($start, $finish, $class): array {
        $answer = $finish($start($class, '', []));
        $marked = [];
        foreach ($answer['data'] ?? [['id' => 'no list', 'primary' => true]] as $row) {
            if ($row['primary']) {
                $marked[] = $row['id'];
            }
        }
        return [array_map('intval', $marked), $answer['recordsAssociated'] ?? 'not sent'];
    };

    // ---- The list.
    foreach ([
        'no flag: the lowest associated group' => [[2 => 0, 3 => 0], [[2], 2]],
        'one flag' => [[2 => 0, 3 => 1], [[3], 2]],
        'two flags: the lowest of them' => [[1 => 0, 2 => 1, 3 => 1], [[2], 3]],
        'one group' => [[3 => 0], [[3], 1]],
        'no group' => [[], [[], 0]]
    ] as $name => list($before, $want)) {
        $reset($before);
        $got = $list();
        $t->check("$class: the list with $name" . $say($got), $want === $got);
        $t->check("$class: the list with $name writes nothing" . $say($links()), $before === $links());
    }

    // ---- The post.
    $fields = ['confirmprimary' => '1', 'primary' => '3'];
    foreach (['one flag' => [2 => 1, 3 => 0], 'no flag' => [2 => 0, 3 => 0], 'two flags' => [1 => 1, 2 => 1, 3 => 0]] as $name => $before) {
        $reset($before);
        $got = $post($class, $fields);
        $want = array_fill_keys(array_keys($before), 0);
        $want[3] = 1;
        $t->check("$class: Make primary from $name leaves one flag" . $say([$got, $links()]), 202 === $got[0] && $want === $links());
        $t->check("$class: ...and the badge is there" . $say($list()), [3] === $list()[0]);
    }
    foreach (['another one' => '1', 'one that does not exist' => '99', 'a text' => '3x'] as $name => $id) {
        foreach (['', 'storagenode:71'] as $hidden) {
            $reset([2 => 1, 3 => 0]);
            $got = $post($class, ['primary' => $id] + $fields, $hidden);
            $t->check("$class: a group that is not associated ($name, hidden: $hidden) is refused" . $say([$got, $links()]), 400 === $got[0]
                && false !== strpos($got[1], REFUSED) && [2 => 1, 3 => 0] === $links());
        }
    }
    $reset([2 => 0, 3 => 1]);
    $got = $post($class, ['primary' => ''] + $fields);
    $t->check("$class: an empty choice clears the flag" . $say([$got, $links(), $list()]), 202 === $got[0]
        && [2 => 0, 3 => 0] === $links() && [2] === $list()[0]);

    // ---- The primary group is removed.
    $reset([1 => 0, 2 => 0, 3 => 1]);
    $got = $post($class, ['confirmdel' => '1', 'remitems' => ['3']]);
    $t->check("$class: the primary group is removed, and the lowest one that is left has the badge" . $say([$got, $list()]), 202 === $got[0]
        && [1, 2] === array_keys($links()) && [[1], 2] === $list());
    $reset([3 => 1]);
    $got = $post($class, ['confirmdel' => '1', 'remitems' => ['3']]);
    $t->check("$class: the only group is removed, and no row has the badge" . $say([$got, $list()]), 202 === $got[0]
        && [] === $links() && [[], 0] === $list());

    // ---- A database error.
    foreach (['', 'storagenode:71'] as $hidden) {
        $reset([2 => 1, 3 => 0]);
        $pdo->exec("CREATE TRIGGER pgp_fail BEFORE UPDATE ON `$assoc` FOR EACH ROW
            IF NEW.`$group` = 3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'pgp broken'; END IF");
        $got = $post($class, $fields, $hidden);
        $pdo->exec('DROP TRIGGER pgp_fail');
        $t->check("$class: after a database error (hidden: $hidden) nothing is changed, and the answer has no SQL" . $say([$got, $links()]), 500 === $got[0]
            && ucfirst($class) . ' update failed!' === (json_decode($got[1], true)['error'] ?? '') && [2 => 1, 3 => 0] === $links());
    }

    // ---- Two at once. This connection holds the row, and changes the groups.
    $race = static function (array $before, string $change, array $fields, string $hidden) use ($reset, $pdo, $start, $finish, $items, $key, $class, &$looks): array {
        $reset($before);
        $pdo->beginTransaction();
        $pdo->query("SELECT 1 FROM `$items` WHERE `$key` = 1 FOR UPDATE")->fetchAll();
        $child = $start($class, $hidden, $fields);
        $waits = false;
        for ($i = 0; $i < $looks && !$waits; $i++) {
            usleep(20000);
            $waits = 0 < (int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE INFO LIKE '%FROM `$items`%FOR UPDATE' AND ID <> CONNECTION_ID() AND DB = DATABASE()")->fetchColumn();
        }
        $looks = $waits ? $looks : 15;
        $pdo->exec($change);
        $pdo->commit();
        return [$waits, $finish($child)];
    };
    $move = static function (int $id) use ($assoc, $group, $flag): string {
        return "UPDATE `$assoc` SET `$flag` = IF(`$group` = $id, '1', '0')";
    };
    foreach ([
        'the group was removed in the wait: refused' => [
            [2 => 1, 3 => 0], "DELETE FROM `$assoc` WHERE `$group` = 3", $fields, 400, [2 => 1]
        ],
        'the group was added in the wait: accepted' => [
            [2 => 1], "INSERT INTO `$assoc` (`$item`, `$group`, `$flag`) VALUES (1, 3, '0')", $fields, 202, [2 => 0, 3 => 1]
        ],
        'another group became the primary one in the wait: one flag' => [
            [1 => 1, 2 => 0, 3 => 0], $move(2), $fields, 202, [1 => 0, 2 => 0, 3 => 1]
        ],
        'the primary group was removed in the wait: one flag' => [
            [1 => 1, 3 => 0], "DELETE FROM `$assoc` WHERE `$group` = 1", $fields, 202, [3 => 1]
        ],
        'an add keeps the primary group that was set in the wait' => [
            [2 => 1, 3 => 0], $move(3), ['confirmadd' => '1', 'additems' => ['1']], 202, [1 => 0, 2 => 0, 3 => 1]
        ],
        'a remove keeps the primary group that was set in the wait' => [
            [1 => 0, 2 => 1, 3 => 0], $move(3), ['confirmdel' => '1', 'remitems' => ['1']], 202, [2 => 0, 3 => 1]
        ]
    ] as $name => list($before, $change, $sent, $status, $want)) {
        foreach (['', 'storagenode:71:lists'] as $hidden) {
            // A hidden group 1 cannot be added.
            $hidden = $hidden && isset($want[1]) ? 'storagenode:99' : $hidden;
            list($waited, $got) = $race($before, $change, $sent, $hidden);
            $label = "$class: $name" . ($hidden ? ', with a plugin' : '');
            $t->check("$label: the post waited", $waited);
            $t->check($label . $say([$got, $links()]), $status === $got[0] && $want === $links()
                && (400 !== $status || false !== strpos($got[1], REFUSED)));
        }
    }
}

$t->finish();
