<?php
/**
 * An empty list in a filter of a manager matches no row (#4500).
 *
 * FOGManagerController::update() and distinct() turned an empty list into ''.
 * On an int column that is 0, so update(['timeout' => []]) changed each
 * snapin with timeout 0. In a strict sql_mode the server refused it instead.
 * RouteQuery::_buildSql() answers such a filter with 1=0, with OR too, and
 * the manager now agrees: true and 0, with no SQL sent.
 *
 * update() with no data built an UPDATE with no SET. It is refused now,
 * before any SQL, and an empty set in a list of sets refuses the whole list.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_emptylist_<pid>, and
 * drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/manager-empty-list-filter-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Managers\SnapinManager;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP manager empty list filter DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('emptylist');
$t = new FogChecks();

/**
 * The real database class, which also keeps each statement it is given.
 */
class MelDb extends \FOG\Db\PDODB
{
    /** @var string[] */
    private $_sent = [];

    /**
     * How many statements came in since the last call.
     *
     * @return int
     */
    public function takeSent(): int
    {
        $sent = count($this->_sent);
        $this->_sent = [];
        return $sent;
    }

    public function query($sql, $data = [], $paramvals = [])
    {
        $this->_sent[] = $sql;
        return parent::query($sql, $data, $paramvals);
    }
}
$db = new MelDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
// The object that $db replaced closed the shared link when it went.
FogTestHarness::setStatic(\FOG\Db\PDODB::class, '_link', $pdo);

/**
 * Run a call on three snapins: 1 and 3 have timeout 0, and 2 has 30.
 *
 * The harness gives FOG no folder for its fault log, so a fault goes to the
 * PHP log.
 *
 * @param callable $call what to run
 *
 * @return array [the answer, the ids whose args changed, the number of
 *               statements sent, the fault lines]
 */
$run = static function (callable $call) use ($pdo, $db) {
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec(
        'INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`, `sTimeout`)'
        . " VALUES (1, 'one', 'a', 'old', 0), (2, 'two', 'b', 'old', 30), (3, 'three', 'c', 'old', 0)"
    );
    $answer = null;
    $db->takeSent();
    $lines = FogTestHarness::errorLogOf(static function () use ($call, &$answer) {
        $answer = $call();
    });
    $sent = $db->takeSent();
    $changed = $pdo->query("SELECT `sID` FROM `snapins` WHERE `sArgs` <> 'old' ORDER BY `sID`")
        ->fetchAll(\PDO::FETCH_COLUMN);
    $faults = array_values(array_filter($lines, static function ($line) {
        return false !== strpos($line, 'Mass update failed');
    }));
    return [$answer, array_map('intval', $changed), $sent, $faults];
};
$update = static function ($filter, $operator, $data = ['args' => 'new']) use ($run) {
    return $run(static function () use ($filter, $operator, $data) {
        return (new SnapinManager())->update($filter, $operator, $data);
    });
};
$distinct = static function ($filter, $operator) use ($run) {
    return $run(static function () use ($filter, $operator) {
        return (new SnapinManager())->distinct('id', $filter, $operator);
    });
};

$empty = [
    'alone' => ['timeout' => []],
    'before a list' => ['timeout' => [], 'id' => [1, 2]],
    'after a list' => ['id' => [1, 2], 'timeout' => []],
    'before a value' => ['timeout' => [], 'id' => 2],
    'after a value' => ['id' => 2, 'timeout' => []],
    'on a text column' => ['description' => []],
];
// The filter, and the ids it matches with AND and with OR.
$whole = [
    'a list' => [['timeout' => [30]], [2], [2]],
    'a list with 0' => [['timeout' => [0]], [1, 3], [1, 3]],
    'the value 0' => [['timeout' => 0], [1, 3], [1, 3]],
    'two lists' => [['timeout' => [0], 'id' => [1, 2]], [1], [1, 2, 3]],
    'no filter' => [[], [1, 2, 3], [1, 2, 3]],
];

foreach (['relaxed' => '', 'strict' => 'STRICT_TRANS_TABLES'] as $mode => $sqlMode) {
    $pdo->exec("SET SESSION sql_mode = '$sqlMode'");
    foreach (['AND', 'OR'] as $operator) {
        foreach ($empty as $name => $filter) {
            $case = "$mode, $operator, an empty list $name";
            list($answer, $changed, $sent, $faults) = $update($filter, $operator);
            $t->check("$case: update() answers true", true === $answer);
            $t->check("$case: update() changes no row [" . implode(',', $changed) . ']', [] === $changed);
            $t->check("$case: update() sends no SQL [$sent]", 0 === $sent);
            $t->check("$case: update() writes no fault", [] === $faults);
            list($answer, , $sent) = $distinct($filter, $operator);
            $t->check("$case: distinct() answers 0 [" . var_export($answer, true) . ']', 0 === $answer);
            $t->check("$case: distinct() sends no SQL [$sent]", 0 === $sent);
        }
        foreach ($whole as $name => list($filter, $and, $or)) {
            $case = "$mode, $operator, $name";
            $want = 'OR' === $operator ? $or : $and;
            list($answer, $changed) = $update($filter, $operator);
            $t->check(
                "$case: update() changes the matching rows [" . implode(',', $changed) . ']',
                true === $answer && $want === $changed
            );
            list($answer) = $distinct($filter, $operator);
            $t->check("$case: distinct() counts them [$answer]", count($want) === $answer);
        }
    }

    // No data. The filter would match rows, except in the last two.
    $refused = [
        'no data' => [['id' => [1]], []],
        'null data' => [['id' => [1]], null],
        'no data and no filter' => [[], []],
        'an empty set after a set' => [['id' => [1]], [['args' => 'new'], []]],
        'an empty set before a set' => [['id' => [1]], [[], ['args' => 'new']]],
        'no data beside an empty list' => [['id' => []], []],
        'an empty set beside an empty list' => [['id' => []], [['args' => 'new'], []]],
    ];
    foreach ($refused as $name => list($filter, $data)) {
        list($answer, $changed, $sent, $faults) = $update($filter, '', $data);
        $t->check("$mode, $name: refused", false === $answer);
        $t->check("$mode, $name: no row changes", [] === $changed);
        $t->check("$mode, $name: no SQL is sent [$sent]", 0 === $sent);
        $t->check(
            "$mode, $name: one fault line that names the table [" . implode(' | ', $faults) . ']',
            1 === count($faults) && false !== strpos($faults[0], 'snapins')
        );
    }
    // A list of sets still writes each one.
    list($answer, $changed) = $update(['id' => [1]], '', [['args' => 'first'], ['args' => 'second']]);
    $t->check("$mode, two sets: both are written", true === $answer && [1] === $changed);
    $t->check(
        "$mode, two sets: the last one stays",
        'second' === $pdo->query('SELECT `sArgs` FROM `snapins` WHERE `sID` = 1')->fetchColumn()
    );
}

$t->finish();
