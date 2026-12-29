<?php
/**
 * Groups -> Overview (#2379): the group list and the agent card.
 *
 * GroupManagement::overviewGroups() lists the groups for the left list, and
 * GroupManagement::overviewAgents() counts one group's agents. The rules
 * pinned:
 *
 *   - The group list carries the group scope fragment when there is one,
 *     and '1=0' lists nothing.
 *   - The search is a literal name match: % and _ are not wildcards.
 *   - The list is capped, and 'more' says so.
 *   - The agent census counts the group's members only, ANDed with the host
 *     scope, and an empty group runs no query.
 *   - The summary reads only the members the host scope reaches
 *     (overviewVisibleIds()), and the list's member count agrees.
 *
 * The scope checks run on a recording DB stub. The results run on MariaDB
 * when FOG_TEST_DSN is set (TEMPORARY tables from the manifest), else SKIP.
 * With no dbname in the DSN, a scratch database is created and dropped.
 *
 * Usage: php tests/group-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\GroupManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('group-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';
$manifest = include $root . '/commons/schema-expected.php';

/**
 * Records each statement and, with a PDO, runs it for real.
 */
class GroupOverviewDb
{
    public $pdo;
    /** @var string[] */
    public $sql = [];
    /** @var array[] */
    public $binds = [];
    private $rows = [];
    private $all = false;
    public function reset()
    {
        $this->sql = [];
        $this->binds = [];
    }
    public function query($sql, $data = [], $binds = [])
    {
        $this->sql[] = $sql;
        $this->binds[] = $binds;
        $this->rows = [];
        if ($this->pdo) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($binds);
            $this->rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $this;
    }
    public function fetch($mode = null, $how = null)
    {
        $this->all = ('fetch_all' === $how);
        return $this;
    }
    public function get($key = '')
    {
        if ($this->all) {
            // PDODB answers no rows with false.
            return $this->rows ?: false;
        }
        return $this->rows[0][$key] ?? null;
    }
}

$db = new GroupOverviewDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

// 1. Scope and search, on the stub.
$frag = '`groups`.`groupID` IN (SELECT 7)';
$out = GroupManagement::overviewGroups($frag, '');
$t->check('one query for the list', 1 === count($db->sql));
$t->check('the list carries the group scope', false !== strpos($db->sql[0], $frag));
$t->check('no rows is an empty list, not [false]', [] === $out['groups']);
$db->reset();
GroupManagement::overviewGroups(null, '');
$t->check('unscoped: no scope clause', false === strpos($db->sql[0], 'AND ('));
$db->reset();
GroupManagement::overviewGroups(null, '50%_a!');
$t->check(
    'the search is bound and its wildcards escaped',
    ['%50!%!_a!!%'] === array_values($db->binds[0])
        && false === strpos($db->sql[0], '50%')
);

$db->reset();
$a = GroupManagement::overviewAgents([], null);
$t->check('an empty group runs no query', [] === $db->sql && 0 === $a['total']);
GroupManagement::overviewAgents([3, '4', 0], '`hosts`.`hostID` <> 9');
$t->check(
    'the census is limited to the members, as ints',
    false !== strpos($db->sql[0], '`hosts`.`hostID` IN (3,4)')
);
$t->check(
    'the census carries the host scope',
    false !== strpos($db->sql[0], 'AND (`hosts`.`hostID` <> 9)')
);

$db->reset();
$t->check(
    'visible ids: no scope keeps the ids, runs no query',
    [3, 4] === GroupManagement::overviewVisibleIds([3, '4', 0], null) && [] === $db->sql
);
GroupManagement::overviewVisibleIds([3, 4], '`hosts`.`hostID` <> 9');
$t->check(
    'visible ids: the members ANDed with the host scope',
    false !== strpos($db->sql[0], 'IN (3,4)')
        && false !== strpos($db->sql[0], 'AND (`hosts`.`hostID` <> 9)')
);
$db->reset();
GroupManagement::overviewGroups(null, '', '`hosts`.`hostID` <> 9');
$t->check(
    'the list member count carries the host scope',
    false !== strpos($db->sql[0], '(`hosts`.`hostID` <> 9)')
);

// 1b. Deploy and Multi-Cast start from the Overview. Before the DB skip
// below: these pins read source and need no database.
//
// The pane used to link to the edit page. It now renders the same
// .fog-quicktask buttons as the info card, which carry data-open-form (pinned
// for the rendered buttons in tests/info-card-quick-tasks.test.php), and
// overview() prints the task modal once. These pins read source text: the
// repo has no JS runner and the pane needs a loaded group.

$groupSrc = (string)file_get_contents($root . '/src/Pages/GroupManagement.php');
$method = function ($name) use ($groupSrc) {
    return 1 === preg_match(
        '#function ' . $name . '\(\)\s*\{(.*?)\n    \}\n#s',
        $groupSrc,
        $m
    ) ? $m[1] : '';
};
$paneBody = $method('groupOverview');
$overviewBody = $method('overview');
$t->check(
    'the pane renders Deploy and Multi-Cast through renderQuickTaskActions',
    1 === preg_match(
        '#renderQuickTaskActions\(\s*\'group\',\s*\$groupID,\s*\[[^\]]*'
        . 'TaskType::DEPLOY,\s*TaskType::MULTICAST#',
        $paneBody
    )
);
$t->check(
    'the pane no longer links Deploy or Multi-Cast to the edit page',
    '' !== $paneBody
    && false === strpos($paneBody, 'Deploy or Multi-Cast')
    && false === strpos($paneBody, 'sub=edit')
);
$t->check(
    'overview() prints the task modal once, outside the pane',
    '' !== $overviewBody
    && 1 === substr_count($overviewBody, '$this->_groupTaskModal()')
    && false === strpos($paneBody, '_groupTaskModal')
);
$t->check(
    'groupTasks() builds the modal from the same method',
    1 === substr_count($method('groupTasks'), '$this->_groupTaskModal()')
    && 1 === substr_count($groupSrc, "'task-modal',")
);

$overviewJs = (string)file_get_contents(
    $root . '/management/js/fog/group/fog.group.overview.js'
);
$editJs = (string)file_get_contents(
    $root . '/management/js/fog/group/fog.group.edit.js'
);
$commonJs = (string)file_get_contents(
    $root . '/management/js/fog/fog.common.js'
);
$t->check(
    'the Overview script binds [data-open-form] by delegation on its root',
    1 === preg_match(
        '#\$\(ROOT\)\.on\(\'click\', \'\#group-overview-card '
        . '\.fog-quicktask\[data-open-form\]\', function\(e\) \{(.*?)\n    \}\);#s',
        $overviewJs,
        $bind
    )
    && false !== strpos($bind[1], '$.openGroupQuickTask(this)')
    && 1 === preg_match(
        '#\$\.openGroupQuickTask = function\(btn\) \{(.*?)\n\s*\};#s',
        $commonJs,
        $quick
    )
    && false !== strpos($quick[1], '$.groupTaskFormUrl(')
    && false !== strpos($commonJs, "'?node=group&sub=deploy&id='")
);
// The multicast page and the group task form call it with no quick-task click
// first, so it is defined when the file loads, not inside another function.
$t->check(
    '$.bindMulticastGeneration is defined at the top level of fog.common.js',
    1 === preg_match_all('#^\$\.bindMulticastGeneration = function\(form\) \{$#m', $commonJs)
    && 1 === substr_count($commonJs, 'bindMulticastGeneration = ')
    && false === strpos($quick[1] ?? '', 'bindMulticastGeneration')
);
$t->check(
    'the edit page script holds no copy of the loader',
    false === strpos($editJs, 'openTaskForm')
    && false === strpos($editJs, 'Pace.track')
    && false === strpos($editJs, 'groupDeployForm')
    && 1 === substr_count($commonJs, '$.openGroupTaskForm = function(')
);

$dsn = getenv('FOG_TEST_DSN');
if (false === $dsn || '' === $dsn) {
    echo "SKIP  no FOG_TEST_DSN set; SQL semantics not executed\n";
    $t->finish();
}

// 2. Real SQL.
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$pdo = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
// A DSN with no database: a TEMPORARY table still needs one.
if (!preg_match('/dbname=/i', $dsn)) {
    $scratch = 'fog_groupoverview_test_' . getmypid();
    $pdo->exec("DROP DATABASE IF EXISTS `$scratch`");
    $pdo->exec("CREATE DATABASE `$scratch`");
    register_shutdown_function(static function () use ($pdo, $scratch) {
        $pdo->exec("DROP DATABASE IF EXISTS `$scratch`");
    });
    $pdo->exec("USE `$scratch`");
}
$pdo->exec("SET SESSION sql_mode = ''");
foreach (['groups', 'groupMembers', 'hosts'] as $table) {
    $create = preg_replace(
        '/^CREATE TABLE IF NOT EXISTS /i',
        'CREATE TEMPORARY TABLE ',
        (string)($manifest['tables'][$table]['create'] ?? '')
    );
    if (0 !== stripos($create, 'CREATE TEMPORARY TABLE')) {
        fwrite(STDERR, "FAIL: refusing a non-TEMPORARY CREATE for $table.\n");
        exit(1);
    }
    $pdo->exec(portableCreate($pdo, $create));
}
$db->pdo = $pdo;

$groups = [];
for ($i = 1; $i <= GroupManagement::OVERVIEW_GROUP_ROWS + 2; $i++) {
    $groups[] = sprintf("(%d, 'lab%03d')", $i, $i);
}
$groups[] = "(900, '50%off')";
$groups[] = "(901, '50xoff')";
$pdo->exec('INSERT INTO `groups` (`groupID`, `groupName`) VALUES ' . implode(', ', $groups));
$pdo->exec(
    'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES '
    // Host 99 does not exist: a row a deleted host left behind.
    . '(1, 1), (2, 1), (3, 1), (4, 2), (99, 2)'
);
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostAgentFingerprint`, '
    . "`hostAgentVersion`) VALUES (1, 'h1', 'fp', '0.1.40'), "
    . "(2, 'h2', 'fp', '0.1.39'), (3, 'h3', '', ''), (4, 'h4', 'fp', '0.1.40')"
);

$out = GroupManagement::overviewGroups(null, '');
$t->check('the list is capped', GroupManagement::OVERVIEW_GROUP_ROWS === count($out['groups']));
$t->check('more is reported past the cap', true === $out['more']);
$t->check('sorted by name', '50%off' === $out['groups'][0]['name']);
$byId = array_column($out['groups'], 'members', 'id');
$t->check('member counts', 3 === $byId[1] && 1 === $byId[2] && 0 === $byId[3]);

$out = GroupManagement::overviewGroups(null, '50%');
$t->check(
    "'50%' finds the literal name only",
    ['50%off'] === array_column($out['groups'], 'name') && false === $out['more']
);
$out = GroupManagement::overviewGroups('`groups`.`groupID` IN (2, 3)', '');
$t->check('scoped list', [2, 3] === array_column($out['groups'], 'id'));
$out = GroupManagement::overviewGroups('1=0', '');
$t->check("'1=0' lists nothing", [] === $out['groups']);

$a = GroupManagement::overviewAgents([1, 2, 3], null);
$t->check('group 1: two enrolled agents', 2 === $a['total']);
$a = GroupManagement::overviewAgents([1, 2, 3], '`hosts`.`hostID` <> 2');
$t->check('a member outside the host scope is not counted', 1 === $a['total']);

$t->check(
    'visible ids drop a member outside the host scope',
    [1, 3] === GroupManagement::overviewVisibleIds([1, 2, 3], '`hosts`.`hostID` <> 2')
);
$t->check(
    "visible ids under '1=0' is empty",
    [] === GroupManagement::overviewVisibleIds([1, 2, 3], '1=0')
);
$out = GroupManagement::overviewGroups('`groups`.`groupID` = 1', '', '`hosts`.`hostID` <> 2');
$t->check('the list member count skips an out-of-scope member', 2 === $out['groups'][0]['members']);

$t->finish();
