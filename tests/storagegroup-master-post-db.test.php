<?php
/**
 * The Storage Nodes tab of a storage group: the list that says which node is the
 * master, the post that changes it, and the post that adds nodes (#4223).
 *
 * FOG_TEST_SERIAL: holds a row lock between two connections
 *
 * Checks that:
 *  - the list marks the masters of this group, and no master of another group;
 *  - Make master leaves one master, and an empty choice leaves none;
 *  - a post with a node of another group is refused and changes nothing;
 *  - a node that is moved arrives as a normal member, and only one node alone
 *    that moves into an empty group keeps its flag;
 *  - after a database error nothing is changed, the answer has no SQL, and the
 *    log has it;
 *  - a post waits for the lock of the group, and then judges the rows as they
 *    are;
 *  - two posts at the same moment leave one master.
 *
 * Needs FOG_TEST_DSN. The scratch database is per run: wsafeSetup() names it
 * with getmypid(), and a child process gets that name.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/storagegroup-master-post-db.test.php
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
    echo "SKIP storage group master post: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/hidden-group-rig.php';

use FOG\Items\StorageGroup;
use FOG\Pages\StorageGroupManagement;

/** Makes the page. */
$page = static function () {
    return new class extends StorageGroupManagement {
        use EfdPageStub;
    };
};
/** Posts the tab of group 1: [status, body as text]. */
$post = static function (array $fields) use ($page): array {
    return hiddenGroupPost($page, 'storagegroup', 1, 'storagegroup-storagenode', $fields, '');
};

// A child: --child <database> <fields as JSON>. With no fields it answers the
// list, which ends its process.
if ('--child' === ($argv[1] ?? '')) {
    list(, , $name, $fields) = $argv;
    FogTestHarness::boot('storagegroup-master-post-child');
    $own = efdConnect($name);
    $own->exec("SET SESSION sql_mode = ''");
    efdBind($own, $name);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
    // markVerdict(): the parent checks this process.
    FogTestHarness::markVerdict();
    if ('[]' === $fields) {
        efdRequest('storagegroup', '', []);
        while (ob_get_level()) {
            ob_end_clean();
        }
        echo 'ANSWER';
        $page()->getStorageNodesList();
        exit(0);
    }
    $answer = $post((array)json_decode($fields, true));
    while (ob_get_level()) {
        ob_end_clean();
    }
    echo 'ANSWER' . json_encode($answer);
    exit(0);
}

$t = new FogChecks();
list($db, $pdo) = hiddenGroupBoot('storagegroup-master-post-db');
// The foreign key that a real database has.
$pdo->exec('ALTER TABLE `nfsGroupMembers` ADD CONSTRAINT `fk_test_group` FOREIGN KEY (`ngmGroupID`)'
    . ' REFERENCES `nfsGroups` (`ngID`) ON DELETE RESTRICT');

/** Starts a child. stderr is a file: a full pipe would stop the child. */
$start = static function (array $fields) use ($db): array {
    $errors = (string)tempnam(sys_get_temp_dir(), 'fog-sgm-');
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--child', $db, (string)json_encode($fields)],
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

const REFUSED = 'This storage node is not in this storage group. Nothing was changed.';
const NO_CHOICE = 'Choose a storage node. Nothing was changed.';
$say = static function ($got): string {
    return ', got ' . substr((string)json_encode($got), 0, 400);
};
/** The nodes: id => [group, is it a master]. */
$reset = static function (array $nodes) use ($pdo): void {
    $pdo->exec('DELETE FROM nfsGroupMembers');
    foreach ($nodes as $id => list($group, $master)) {
        $pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath,'
            . ' ngmFTPPath, ngmSnapinPath, ngmUser, ngmPass, ngmMaxClients)'
            . " VALUES ($id, 'n$id', $group, '$master', '1', '192.0.2.$id', '/images', '/images', '/snapins', 'fog', 'x', 10)");
    }
};
$nodes = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT ngmID, ngmGroupID, IF(ngmIsMasterNode = '1', 1, 0) FROM nfsGroupMembers ORDER BY ngmID")->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[(int)$row[0]] = [(int)$row[1], (int)$row[2]];
    }
    return $out;
};
$make = static function (string $id): array {
    return ['confirmmaster' => '1', 'master' => $id];
};
$add = static function (string ...$ids): array {
    return ['confirmadd' => '1', 'additems' => $ids];
};
$isRefused = static function (array $got, string $why = REFUSED): bool {
    return 400 === $got[0] && $why === (json_decode($got[1], true)['error'] ?? '');
};

// ---- The list. Node 9 is always the master of group 2.
foreach ([
    'one master' => [[1 => [1, 1], 2 => [1, 0], 9 => [2, 1]], [1]],
    'two masters' => [[1 => [1, 1], 2 => [1, 1], 9 => [2, 1]], [1, 2]],
    'no master' => [[1 => [1, 0], 9 => [2, 1]], []],
    'no node' => [[9 => [2, 1]], []]
] as $name => list($before, $want)) {
    $reset($before);
    $answer = $finish($start([]));
    $rows = $answer['data'] ?? [];
    $marked = [];
    foreach ($rows as $row) {
        if (false !== $row['master']) {
            $marked[] = (int)$row['id'];
        }
    }
    sort($marked);
    $t->check("the list with $name marks the masters of this group only" . $say($rows ? $marked : $answer), $rows && $want === $marked);
}

// ---- Make master.
foreach (['one master' => [1, 0], 'no master' => [0, 0], 'two masters' => [1, 1], 'the master itself' => [0, 1]] as $name => list($one, $two)) {
    $reset([1 => [1, $one], 2 => [1, $two], 3 => [1, 0], 9 => [2, 1]]);
    $got = $post($make('2'));
    $t->check("Make master with $name leaves one master" . $say([$got, $nodes()]), 202 === $got[0]
        && [1 => [1, 0], 2 => [1, 1], 3 => [1, 0], 9 => [2, 1]] === $nodes());
}
$before = [1 => [1, 1], 2 => [1, 0], 9 => [2, 1], 10 => [2, 0]];
foreach (['the master of another group' => '9', 'a member of another group' => '10', 'a node that does not exist' => '99', 'a text' => '2x', 'zero' => '0'] as $name => $choice) {
    $reset($before);
    $got = $post($make($choice));
    $t->check("$name is refused, and nothing changes" . $say([$got, $nodes()]), $isRefused($got, preg_match('/^[1-9][0-9]*$/', $choice) ? REFUSED : NO_CHOICE) && $before === $nodes());
}
$reset($before);
$got = $post($add('10') + $make('9'));
$t->check('a refused choice also undoes the add of the same post' . $say([$got, $nodes()]), $isRefused($got) && $before === $nodes());
$got = $post($make(''));
$t->check('an empty choice leaves no master, and other groups keep theirs' . $say([$got, $nodes()]), 202 === $got[0]
    && [1 => [1, 0], 2 => [1, 0], 9 => [2, 1], 10 => [2, 0]] === $nodes());

// ---- Nodes that move into group 1.
foreach ([
    'a master into a group with a master' => [[1 => [1, 0], 2 => [1, 1], 9 => [2, 1], 10 => [2, 0]], ['9'], [1 => [1, 0], 2 => [1, 1], 9 => [1, 0], 10 => [2, 0]]],
    'a master into a group with no master' => [[1 => [1, 0], 9 => [2, 1]], ['9'], [1 => [1, 0], 9 => [1, 0]]],
    'one master into an empty group' => [[9 => [2, 1], 10 => [2, 0]], ['9'], [9 => [1, 1], 10 => [2, 0]]],
    'one member into an empty group' => [[9 => [2, 1], 10 => [2, 0]], ['10'], [9 => [2, 1], 10 => [1, 0]]],
    'one master, named twice, into an empty group' => [[9 => [2, 1]], ['9', '9'], [9 => [1, 1]]],
    'two masters into an empty group' => [[8 => [3, 1], 9 => [2, 1]], ['8', '9'], [8 => [1, 0], 9 => [1, 0]]],
    'a master and a member into an empty group' => [[9 => [2, 1], 10 => [2, 0]], ['9', '10'], [9 => [1, 0], 10 => [1, 0]]],
    'the master that is already there' => [[1 => [1, 1], 2 => [1, 0]], ['1'], [1 => [1, 1], 2 => [1, 0]]],
    'the only node of the group and another master' => [[1 => [1, 1], 9 => [2, 1]], ['1', '9'], [1 => [1, 1], 9 => [1, 0]]],
    'a node that does not exist' => [[1 => [1, 1]], ['99'], [1 => [1, 1]]]
] as $name => list($before, $ids, $want)) {
    $reset($before);
    $got = $post($add(...$ids));
    $t->check("move: $name" . $say([$got, $nodes()]), 202 === $got[0] && $want === $nodes());
}
// The answer names a master that is a normal node now (#4582).
foreach (['' => 'because a moved node arrives as a normal node: n9.', '9' => 'because a storage group can have only one: n1.'] as $master => $want) {
    $reset([1 => [1, 1], 9 => [2, 1]]);
    $got = $post($add('9') + ('' === $master ? [] : $make((string)$master)));
    $warning = (string)(json_decode($got[1], true)['warning'] ?? '');
    $t->check("the answer for a moved master, made the master again: '$master'" . $say($got), 202 === $got[0]
        && 1 === substr_count($warning, 'No longer a master') && false !== strpos($warning, $want));
}
// addNode() alone, as another caller uses it.
$reset([1 => [1, 1], 9 => [2, 1]]);
$group = new StorageGroup(1);
$first = array_map('intval', array_values($group->get('allnodes')));
// By reflection: PHPStan reads a stub of this class from another test.
$same = $group === (new \ReflectionMethod($group, 'addNode'))->invoke($group, [9]);
$t->check('addNode() alone keeps the rule, and the object knows the new node' . $say([$nodes(), $group->get('allnodes')]), $same && [1] === $first
    && [1 => [1, 1], 9 => [1, 0]] === $nodes() && [1, 9] === array_map('intval', array_values($group->get('allnodes'))));

// ---- A database error. The log goes to a file, to read it.
$log = (string)tempnam(sys_get_temp_dir(), 'fog-sgm-');
$oldLog = ini_set('error_log', $log);
$before = [1 => [1, 1], 2 => [1, 0], 9 => [2, 1]];
foreach (['Make master' => [$make('2'), 2], 'an add' => [$add('9'), 9]] as $name => list($fields, $id)) {
    $reset($before);
    $pdo->exec("CREATE TRIGGER sgm_fail BEFORE UPDATE ON nfsGroupMembers FOR EACH ROW
        IF NEW.ngmID = $id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sgm broken'; END IF");
    file_put_contents($log, '');
    $got = $post($fields);
    $pdo->exec('DROP TRIGGER sgm_fail');
    $t->check("$name: after a database error nothing is changed, and the answer has no SQL" . $say([$got, $nodes()]), 500 === $got[0]
        && 'Storage Group Update Failed' === (json_decode($got[1], true)['error'] ?? '') && $before === $nodes());
    $t->check("$name: ...and the log has it", false !== strpos((string)file_get_contents($log), 'sgm broken'));
}
ini_set('error_log', (string)$oldLog);
unlink($log);

// ---- Two at once. This connection holds the row of group 1.
// How often a race looks for the posts that wait. After one that never came, the
// next ones look only a few times.
$looks = 250;
/** Do so many posts wait for a row of this table? */
$wait = static function (string $table, int $posts) use ($pdo, &$looks): bool {
    $waits = false;
    for ($i = 0; $i < $looks && !$waits; $i++) {
        usleep(20000);
        $waits = $posts === (int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
            WHERE INFO LIKE 'SELECT%FROM `$table`%FOR UPDATE' AND ID <> CONNECTION_ID() AND DB = DATABASE()")->fetchColumn();
    }
    $looks = $waits ? $looks : 15;
    return $waits;
};
$race = static function (array $before, string $change, array ...$posts) use ($reset, $pdo, $start, $finish, $wait): array {
    $reset($before);
    $pdo->beginTransaction();
    $pdo->query('SELECT 1 FROM nfsGroups WHERE ngID = 1 FOR UPDATE')->fetchAll();
    $children = array_map($start, $posts);
    $waits = $wait('nfsGroups', count($posts));
    if ('' !== $change) {
        $pdo->exec($change);
    }
    $pdo->commit();
    return [$waits, array_map($finish, $children)];
};
$group = [1 => [1, 1], 2 => [1, 0], 3 => [1, 0], 9 => [2, 1]];
foreach ([
    'the node moved away in the wait: refused, and the old master stays' => [
        $group, 'UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 2', $make('2'), 400,
        [1 => [1, 1], 2 => [2, 0], 3 => [1, 0], 9 => [2, 1]]
    ],
    'the node arrived in the wait: accepted' => [
        [1 => [1, 1], 2 => [2, 0]], 'UPDATE nfsGroupMembers SET ngmGroupID = 1 WHERE ngmID = 2', $make('2'), 202,
        [1 => [1, 0], 2 => [1, 1]]
    ],
    'another node became the master in the wait: one master' => [
        $group, 'UPDATE nfsGroupMembers SET ngmIsMasterNode = IF(ngmID = 3, 1, 0) WHERE ngmGroupID = 1', $make('2'), 202,
        [1 => [1, 0], 2 => [1, 1], 3 => [1, 0], 9 => [2, 1]]
    ],
    'an add of a master into a group that got a node in the wait: a member' => [
        [1 => [3, 1], 9 => [2, 1]], 'UPDATE nfsGroupMembers SET ngmGroupID = 1 WHERE ngmID = 1', $add('9'), 202,
        [1 => [1, 1], 9 => [1, 0]]
    ],
    'an add of a master into a group that lost its node in the wait: the master' => [
        [1 => [1, 0], 9 => [2, 1]], 'UPDATE nfsGroupMembers SET ngmGroupID = 3 WHERE ngmID = 1', $add('9'), 202,
        [1 => [3, 0], 9 => [1, 1]]
    ]
] as $name => list($before, $change, $fields, $status, $want)) {
    list($waited, list($got)) = $race($before, $change, $fields);
    $t->check("$name: the post waited", $waited);
    $t->check($name . $say([$got, $nodes()]), $status === $got[0] && $want === $nodes() && (400 !== $status || $isRefused($got)));
}
// The tab of group 2 takes the node: it locks group 2 and the node, not group 1.
$reset($group);
$pdo->beginTransaction();
$pdo->query('SELECT 1 FROM nfsGroups WHERE ngID = 2 FOR UPDATE')->fetchAll();
$pdo->exec("UPDATE nfsGroupMembers SET ngmGroupID = 2, ngmIsMasterNode = '0' WHERE ngmID = 2");
$child = $start($make('2'));
$waited = $wait('nfsGroupMembers', 1);
$pdo->commit();
$got = $finish($child);
$t->check('another group takes the node: the post waited for the node', $waited);
$t->check('...and is refused, and the old master stays' . $say([$got, $nodes()]), $isRefused($got)
    && [1 => [1, 1], 2 => [2, 0], 3 => [1, 0], 9 => [2, 1]] === $nodes());

list($waited, $got) = $race($group, '', $make('2'), $make('3'));
$masters = array_keys(array_filter($nodes(), static function (array $node): bool {
    return [1, 1] === $node;
}));
$t->check('two Make master posts at the same moment both wait', $waited);
$t->check('...both succeed, and one node is the master' . $say([$got, $masters]), [202, 202] === array_column($got, 0)
    && 1 === count($masters) && in_array($masters[0], [2, 3], true));

$t->finish();
