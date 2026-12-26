<?php
/**
 * Snapins -> Overview: the snapin list, the host count and the runs.
 *
 * SnapinManagement::overviewSnapins() lists the snapins for the left list,
 * overviewAssigned() counts the hosts that have one snapin assigned,
 * overviewGroups() lists its storage groups, and overviewActivity() reads
 * the runs of one snapin through SnapinStats. The rules pinned:
 *
 *   - Every host count carries the host scope fragment when there is one,
 *     and none does when there is not. A count outside the user's sites
 *     tells them how much exists there (ADR 0019). A snapinAssoc row whose
 *     host was deleted does not count.
 *   - The search is a literal name match: % and _ are not wildcards.
 *   - The list is capped, and 'more' says so. Core does not scope snapins,
 *     so the list has no snapin clause unless a plugin supplies one.
 *   - The runs are one snapin's. A success is a return code of 0 and a
 *     failure is any other (SnapinStats), never the task state. A run
 *     counts on its completion date.
 *   - The runs carry the host scope on snapinJobs.sjHostID, whenever one is
 *     given. The fleet-wide SnapinStats statements are unchanged.
 *   - The page needs snapin.view, as List All Snapins does, on all four subs.
 *   - Overview is first in the Snapins menu, and the pane polls with a
 *     setInterval that guards on its own element (ADR 0012).
 *   - The card Storage shows Enabled and Replicate, with one visible button
 *     each for a user with snapin.edit (#3843).
 *
 * Usage: php tests/snapin-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Audit\SnapinStats;
use FOG\Pages\SnapinManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

/**
 * Records each statement and its binds. FogFakeDb answers with no rows, and
 * refuses a statement whose placeholders and binds disagree.
 */
class SnapinOverviewDb
{
    /** @var FogFakeDb */
    public $db;
    /** @var string[] */
    public $sql = [];
    /** @var array[] */
    public $binds = [];
    public function __construct()
    {
        $this->db = FogTestHarness::fakeDb();
        $this->record();
    }
    public function record()
    {
        $this->db->responder = function ($sql, $binds) {
            $this->sql[] = $sql;
            $this->binds[] = $binds;
            return null;
        };
    }
    public function reset()
    {
        $this->sql = [];
        $this->binds = [];
        $this->record();
    }
}

$db = new SnapinOverviewDb();

// 1. The snapin list: scope, search, cap.
$frag = '`hosts`.`hostID` IN (SELECT 7)';
$out = SnapinManagement::overviewSnapins('', $frag);
$t->check('one query for the list', 1 === count($db->sql));
$t->check(
    'the list host count carries the host scope',
    false !== strpos($db->sql[0], 'AND (' . $frag . ')')
);
$t->check(
    'the host count joins hosts, so a deleted host does not count',
    false !== strpos(
        $db->sql[0],
        'JOIN `hosts` ON `hosts`.`hostID` = `snapinAssoc`.`saHostID`'
    )
);
$t->check('no rows is an empty list, not [false]', [] === $out['snapins']);
$db->reset();
SnapinManagement::overviewSnapins('');
$t->check(
    'unscoped: no scope clause on the host count',
    false === strpos($db->sql[0], 'AND (')
);
$t->check(
    'the snapins themselves have no scope clause in core',
    false === strpos($db->sql[0], 'sID` IN')
);
$db->reset();
SnapinManagement::overviewSnapins('', null, '`snapins`.`sID` IN (3)');
$t->check(
    'a snapin scope from a plugin bounds the list',
    1 === substr_count($db->sql[0], 'AND (`snapins`.`sID` IN (3))')
);
$db->reset();
SnapinManagement::overviewSnapins('50%_a!');
$t->check(
    'the search is bound and its wildcards escaped',
    ['%50!%!_a!!%'] === array_values($db->binds[0])
        && false === strpos($db->sql[0], '50%')
        && false !== strpos($db->sql[0], "ESCAPE '!'")
);
$db->reset();
$db->db->responder = function ($sql, $binds) {
    $rows = [];
    for ($i = 1; $i <= SnapinManagement::OVERVIEW_SNAPIN_ROWS + 1; $i++) {
        $rows[] = ['id' => (string)$i, 'name' => 'S' . $i, 'hosts' => '2'];
    }
    return $rows;
};
$full = SnapinManagement::overviewSnapins('');
$t->check(
    'a list over the cap is cut to the cap and says there is more',
    SnapinManagement::OVERVIEW_SNAPIN_ROWS === count($full['snapins'])
        && true === $full['more']
        && 2 === $full['snapins'][0]['hosts']
        && 1 === $full['snapins'][0]['id']
);
$db->reset();
$t->check(
    'the row limit is the cap plus one, in the query',
    (function () use ($db) {
        SnapinManagement::overviewSnapins('');
        return 1 === preg_match(
            '/LIMIT 201$/',
            $db->sql[0]
        );
    })()
);

// 2. Hosts assigned: scope and the snapin bind.
$db->reset();
SnapinManagement::overviewAssigned(5, $frag);
$t->check(
    'hosts assigned carries the host scope',
    false !== strpos($db->sql[0], 'AND (' . $frag . ')')
);
$t->check(
    'hosts assigned counts the snapin given, bound, over existing hosts',
    [':snapin' => 5] === $db->binds[0]
        && false !== strpos($db->sql[0], '`saSnapinID` = :snapin')
        && false !== strpos($db->sql[0], 'JOIN `hosts`')
);
$db->reset();
SnapinManagement::overviewAssigned(5);
$t->check(
    'hosts assigned unscoped: no scope clause',
    false === strpos($db->sql[0], 'AND (')
);

// 3. The storage groups: shape, no credential column.
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    if (false === strpos($sql, 'snapinGroupAssoc')) {
        return null;
    }
    $db->sql[] = $sql;
    return [
        ['gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'master' => 'a1'],
        ['gid' => '2', 'gname' => 'B', 'isprimary' => '0', 'master' => null]
    ];
};
$groups = SnapinManagement::overviewGroups(5);
$t->check(
    'groups answer name, primary and the enabled master node name',
    2 === count($groups) && 'A' === $groups[0]['name'] && $groups[0]['primary']
        && 'a1' === $groups[0]['master'] && !$groups[1]['primary']
        && '' === $groups[1]['master']
);
$t->check(
    'the group query selects no node credential and only an enabled master',
    1 === count($db->sql)
        && 1 !== preg_match('/ngm(User|Pass|Key)/', $db->sql[0])
        && false !== strpos($db->sql[0], "`ngmIsEnabled` = '1'")
        && false !== strpos($db->sql[0], "`ngmIsMasterNode` = '1'")
);

// 4. The series, through a fake connection that applies the statement's own
// rules: the snapin bind, the window binds and the return code test. Dates are
// stored UTC; the window is UTC.
$utc = new \DateTimeZone('UTC');
$runs = [
    // [snapin, completed, code]
    [5, '2026-03-02 09:00:00', 0],
    [5, '2026-03-02 10:00:00', 0],
    [5, '2026-03-02 11:00:00', 1],
    [5, '2026-03-03 09:00:00', -1],
    [5, '2026-02-28 09:00:00', 1],  // before the window
    [5, '2026-03-06 09:00:00', 0],  // after the window
    [6, '2026-03-02 09:00:00', 0],  // another snapin
    [6, '2026-03-02 09:30:00', 1],
    [6, '2026-03-04 09:30:00', 1]
];
$sim = function ($sql, $binds) use ($runs) {
    if (false === strpos($sql, 'FROM `snapinTasks`')) {
        return null;
    }
    $rows = [];
    foreach ($runs as $run) {
        if ($run[0] !== $binds[':snapinID']
            || $run[1] < $binds[':start'] || $run[1] > $binds[':end']
        ) {
            continue;
        }
        $rows[] = $run;
    }
    if (false !== strpos($sql, 'MAX(')) {
        $last = null;
        foreach ($rows as $r) {
            $last = null === $last || $r[1] > $last ? $r[1] : $last;
        }
        return [['last' => $last]];
    }
    if (false !== strpos($sql, '`stReturnCode` <> 0')) {
        $rows = array_filter($rows, function ($r) {
            return 0 !== $r[2];
        });
    } elseif (false !== strpos($sql, '`stReturnCode` = 0')) {
        $rows = array_filter($rows, function ($r) {
            return 0 === $r[2];
        });
    }
    if (false !== strpos($sql, 'LIMIT')) {
        usort($rows, function ($a, $b) {
            return strcmp($b[1], $a[1]);
        });
        $out = [];
        foreach (array_slice($rows, 0, 2) as $r) {
            $out[] = ['hostID' => '7', 'hostName' => 'h', 'completed' => $r[1],
                'code' => (string)$r[2]];
        }
        return $out;
    }
    $by = [];
    foreach ($rows as $r) {
        $slot = substr($r[1], 0, 13) . ':'
            . str_pad((string)(floor((int)substr($r[1], 14, 2) / 15) * 15), 2, '0', STR_PAD_LEFT);
        $by[$slot] = ($by[$slot] ?? 0) + 1;
    }
    $res = [];
    foreach ($by as $slot => $n) {
        $res[] = ['d' => $slot, 'c' => (string)$n];
    }
    return $res;
};
$db->reset();
$db->db->responder = $sim;
$start = new \DateTimeImmutable('2026-03-01 00:00:00', $utc);
$end = new \DateTimeImmutable('2026-03-05 23:59:59', $utc);
$series = SnapinStats::runsPerDayOfSnapin(5, $start, $end);
$t->check(
    'the per-snapin series has a success and a failed list',
    ['success', 'failed'] === array_keys($series)
);
$t->check(
    'success is a return code of 0',
    [0, 2, 0, 0, 0] === array_column($series['success'], 'count')
);
$t->check(
    'failed is any other code, a negative one included',
    [0, 1, 1, 0, 0] === array_column($series['failed'], 'count')
);
$t->check(
    'one point per day, zero filled, window bounds included and nothing outside',
    5 === count($series['success'])
        && '2026-03-01' === $series['success'][0]['date']
        && '2026-03-05' === $series['success'][4]['date']
        && array_column($series['success'], 'date')
            === array_column($series['failed'], 'date')
);
$other = SnapinStats::runsPerDayOfSnapin(6, $start, $end);
$t->check(
    'the snapin filter isolates: snapin 6 sees only its own runs',
    [0, 1, 0, 0, 0] === array_column($other['success'], 'count')
        && [0, 1, 0, 1, 0] === array_column($other['failed'], 'count')
);
$t->check(
    'the last run is the newest in the window, for this snapin only',
    '2026-03-03 09:00:00' === SnapinStats::lastRunOfSnapin(5, $start, $end)
        && '2026-03-04 09:30:00' === SnapinStats::lastRunOfSnapin(6, $start, $end)
);
$t->check(
    'no run in the window is null',
    null === SnapinStats::lastRunOfSnapin(
        9,
        $start,
        $end
    )
);
$recent = SnapinStats::recentRunsOfSnapin(5, $start, $end, 10);
$t->check(
    'the recent runs are the snapin\'s own, newest first',
    2 === count($recent) && '2026-03-03 09:00:00' === $recent[0]['completed']
        && '-1' === $recent[0]['code']
);
$db->reset();
$t->check(
    'no recent run is an empty list, not [false]',
    [] === SnapinStats::recentRunsOfSnapin(5, $start, $end, 10)
);

// 4a. The statements: the outcome rule, the bound snapin, the scope.
$ok = FogTestHarness::callStatic(
    'FOG\Audit\SnapinStats',
    '_snapinRunsPerDaySql',
    [false, null]
);
$bad = FogTestHarness::callStatic(
    'FOG\Audit\SnapinStats',
    '_snapinRunsPerDaySql',
    [true, null]
);
$t->check(
    'a success is stReturnCode = 0 and a failure <> 0, never a task state',
    false !== strpos($ok, '`st`.`stReturnCode` = 0')
        && false !== strpos($bad, '`st`.`stReturnCode` <> 0')
        && false === strpos($ok . $bad, 'stState')
);
$scopeFrag = '`snapinJobs`.`sjHostID` IN (SELECT 7)';
$statements = [
    'per day, success' => ['_snapinRunsPerDaySql', [false, $scopeFrag]],
    'per day, failed' => ['_snapinRunsPerDaySql', [true, $scopeFrag]],
    'last run' => ['_snapinLastRunSql', [$scopeFrag]],
    'recent runs' => ['_snapinRecentRunsSql', [10, $scopeFrag]]
];
foreach ($statements as $label => $call) {
    $sql = FogTestHarness::callStatic('FOG\Audit\SnapinStats', $call[0], $call[1]);
    $t->check(
        "$label: bound on one snapin, the completion date and the scope",
        false !== strpos($sql, '`st`.`stSnapinID` = :snapinID')
            && false !== strpos($sql, '`stCompleteDate` BETWEEN :start AND :end')
            && 1 === substr_count($sql, 'AND (' . $scopeFrag . ')')
            && false !== strpos($sql, 'LEFT OUTER JOIN `snapinJobs`')
    );
}
$t->check(
    'recent runs are bounded in the query',
    1 === preg_match(
        '/ORDER BY `st`.`stCompleteDate` DESC, `st`.`stID` DESC\s+LIMIT 10$/',
        FogTestHarness::callStatic(
            'FOG\Audit\SnapinStats',
            '_snapinRecentRunsSql',
            [10, null]
        )
    )
);

// 4b. The page's activity: scope on every statement, the failure rate.
$db->reset();
SnapinManagement::overviewActivity(12, $scopeFrag);
$taskIdx = array_keys(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, 'FROM `snapinTasks`');
        }
    )
);
$allScoped = 4 === count($taskIdx);
foreach ($taskIdx as $i) {
    $allScoped = $allScoped
        && 1 === substr_count($db->sql[$i], 'AND (' . $scopeFrag . ')')
        && 12 === ($db->binds[$i][':snapinID'] ?? null);
}
$t->check(
    'scoped user: all four runs statements carry the scope and the snapin id',
    $allScoped
);
$db->reset();
SnapinManagement::overviewActivity(12);
$noneScoped = true;
foreach ($db->sql as $sql) {
    $noneScoped = $noneScoped && false === strpos($sql, 'AND (');
}
$t->check('unscoped user: no scope on any runs statement', $noneScoped);
$db->reset();
SnapinManagement::overviewActivity(12, '1=0');
$t->check(
    'a user who reaches no site gets the deny-all fragment in the runs',
    false !== strpos(implode("\n", $db->sql), 'AND (1=0)')
);
$db->reset();
$act = SnapinManagement::overviewActivity(12);
$t->check(
    'no runs: two kinds, an empty last run, no rate',
    ['success', 'failed'] === array_column($act['kinds'], 'key')
        && '' === $act['last'] && null === $act['failureRate']
        && [] === $act['runs']
        && SnapinManagement::OVERVIEW_CHART_DAYS === count($act['kinds'][0]['data'])
);
$today = gmdate('Y-m-d H:i');
$db->reset();
$db->db->responder = function ($sql, $binds) use ($today) {
    if (false === strpos($sql, 'FROM `snapinTasks`')) {
        return null;
    }
    if (false !== strpos($sql, 'MAX(') || false !== strpos($sql, 'LIMIT')) {
        return null;
    }
    // Three successes and one failure today.
    return [[
        'd' => substr($today, 0, 14) . '00',
        'c' => false !== strpos($sql, '<> 0') ? '1' : '3'
    ]];
};
$act = SnapinManagement::overviewActivity(12);
$t->check(
    'the failure rate is failed over runs, as a percent',
    25.0 === $act['failureRate']
        && 3 === $act['kinds'][0]['total'] && 1 === $act['kinds'][1]['total']
);

// 4b2. A run whose job is gone has no host: the id stays null, not 0.
$db->reset();
$db->db->responder = function ($sql, $binds) {
    if (false === strpos($sql, 'LIMIT')) {
        return null;
    }
    return [
        ['hostID' => null, 'hostName' => '', 'completed' => '2026-03-03 09:00:00',
            'code' => '0'],
        ['hostID' => '7', 'hostName' => '', 'completed' => '2026-03-02 09:00:00',
            'code' => '1']
    ];
};
$act = SnapinManagement::overviewActivity(12);
$t->check(
    'a run with no job has a null host id, a deleted host keeps its id',
    2 === count($act['runs']) && null === $act['runs'][0]['hostID']
        && 7 === $act['runs'][1]['hostID']
        && true === $act['runs'][0]['ok'] && false === $act['runs'][1]['ok']
);

// 4c. getOverview() itself, with a stub snapin of id 12. jsonSend() exits, so
// a subclass captures the body and ends the call with an exception.
$page = new class extends SnapinManagement {
    public static $body = '';
    public function __construct()
    {
    }
    protected static function jsonSend($code, $body)
    {
        self::$body = $body;
        throw new \RuntimeException('sent');
    }
    public function useObj($obj)
    {
        $this->obj = $obj;
    }
};
$page->useObj(
    new class {
        public function get($key)
        {
            return ['id' => 12, 'name' => 'Chrome'][$key] ?? '';
        }
    }
);
$db->reset();
$sent = false;
try {
    $page->getOverview();
} catch (\RuntimeException $e) {
    // Only the stub's own exception is the expected way out; any other
    // RuntimeException is a real fault and must fail the run.
    if ('sent' !== $e->getMessage()) {
        throw $e;
    }
    $sent = true;
}
$t->check('getOverview() reached jsonSend()', $sent);
$idBinds = [];
foreach ($db->sql as $i => $sql) {
    if (false !== strpos($sql, 'FROM `snapinTasks`')) {
        $idBinds[] = $db->binds[$i][':snapinID'] ?? null;
    }
}
$t->check(
    'getOverview binds the id of its own snapin on every runs statement',
    [12, 12, 12, 12] === $idBinds
);
$body = json_decode((string)$page::$body, true);
$t->check(
    'getOverview answers hosts, lastRun, failureRate, kinds, groups and runs',
    is_array($body)
        && [] === array_diff(
            ['hosts', 'lastRun', 'failureRate', 'kinds', 'groups', 'runs'],
            array_keys($body)
        )
);

// 5. Permission: snapin.view on all four subs, as List All Snapins.
foreach (['overview', 'overviewPane', 'getOverview', 'getOverviewSnapins'] as $sub) {
    $t->check(
        "GET $sub needs snapin.view",
        'snapin.view' === Authorization::resolvePagePermission('snapin', $sub, false)
    );
}
$t->check(
    'List All Snapins needs the same permission',
    Authorization::resolvePagePermission('snapin', 'list', false)
        === Authorization::resolvePagePermission('snapin', 'overview', false)
);

// 6. The menu: Overview first.
$menu = FogTestHarness::callStatic('FOG\Base\FOGPage', '_nodeMenuStrings', ['snapin']);
$t->check(
    'Overview is the first Snapins menu entry',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 7. The script: guarded poll on its own element, one setInterval, tooltip
// disposed before the chart is redrawn.
$js = file_get_contents($root . '/management/js/fog/snapin/fog.snapin.overview.js');
$t->check(
    'the script calls the shared $.fogOverview and keeps no copy of the list',
    false !== strpos($js, '$.fogOverview({')
        && false === strpos($js, 'function renderList')
);
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadSnapinOverview\(\) \{.*?querySelector\('#snapin-overview-card'\)"
        . ".*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the pane refreshes on setInterval, not a setTimeout chain',
    1 === preg_match('/setInterval\(loadSnapinOverview,/', $js)
        && false === strpos($js, 'setTimeout(loadSnapinOverview')
);
$t->check(
    'an answer for a snapin the user has left is dropped',
    1 === preg_match(
        '/if \(id === overview\.selectedId\(\)\) \{\s*renderSnapinOverview\(d\)/',
        $js
    )
);
$t->check(
    'the chart and the tiles are the shared ones, with no copy here',
    false !== strpos($js, '$.fogOverview.renderStackedChart(')
        && false !== strpos($js, '$.fogOverview.setTile(')
        && false === strpos($js, 'function renderChart')
        && false === strpos($js, 'function overviewTile')
);
$t->check(
    'the recent-runs grid links live hosts and renders the server fallback as text',
    false !== strpos($js, 'return row.hostExists')
        && false !== strpos($js, "var text = \$.escapeHtml(data || '');")
);

// 8. Text and headers.
$src = file_get_contents($root . '/src/Pages/SnapinManagement.php');
$t->check(
    'the chart days come from OVERVIEW_CHART_DAYS, not a hardcoded 30',
    false === strpos($src, 'last 30 days')
        && false === strpos($src, 'Last 30 Days')
);
$t->check(
    'getOverview sends the JSON content type',
    1 === preg_match(
        "/function getOverview\(\)\s*\{\s*header\('Content-type: application\/json'\)/",
        $src
    )
);
$t->check(
    'the page has no snapinTasks query of its own: SnapinStats owns the rule',
    false === strpos($src, 'FROM `snapinTasks`')
        && false === strpos($src, 'stReturnCode')
        && false !== strpos($src, 'SnapinStats::recentRunGridSource(')
);
$t->check(
    'an empty last run says "None in the last year", not a dash',
    false !== strpos($src, "_('None in the last year')")
        && false !== strpos($js, 'i18n.noRun')
        && false === strpos($js, "|| '—'")
);
$t->check(
    'the pane title links to the edit page, escaped',
    false !== strpos($src, "'<a href=\"?node=snapin&sub=edit&id=' . \$snapinID")
        && false !== strpos($src, "\\Initiator::e((string)\$this->obj->get('name'))")
);
$t->check(
    'the script escapes the host name and every cell it writes',
    false !== strpos($js, "$.escapedColumn('completed')")
        && false !== strpos($js, "$.escapedColumn('code')")
        && false !== strpos($js, '$.escapeHtml(g.name)')
);

// 9. Enabled and Replicate in the card Storage (#3843).
$switchObj = static function (array $values) {
    return new class($values) {
        private $_values;
        public function __construct(array $values)
        {
            $this->_values = $values + ['id' => 12, 'name' => 'probe'];
        }
        public function isValid()
        {
            return true;
        }
        public function get($key)
        {
            return $this->_values[$key] ?? '';
        }
    };
};
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
/** The labels of the item switch buttons of a pane: [visible ones, hidden ones]. */
$switches = static function (array $values, array $perms) use ($page, $switchObj, $t) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $page->useObj($switchObj($values));
    ob_start();
    $page->overviewPane();
    $html = (string)ob_get_clean();
    $t->check('the pane has a place for each setting', false !== strpos($html, 'id="snapin-overview-enabled"') && false !== strpos($html, 'id="snapin-overview-replicate"'));
    preg_match_all('/<button id="itemswitch-[^>]*class="([^"]*)"[^>]*>([^<]*)/', $html, $m, PREG_SET_ORDER);
    $out = [[], []];
    foreach ($m as $button) {
        $t->check('a switch is secondary and can be clicked: ' . $button[0], 0 === strpos($button[1], 'btn btn-secondary ') && false === strpos($button[0], ' disabled>'));
        $out[false === strpos($button[1], 'd-none') ? 0 : 1][] = $button[2];
    }
    $t->check('the pane has at most one primary button', 1 >= substr_count($html, 'btn-primary'));
    return $out;
};
$edit = ['snapin.view', 'snapin.edit'];
foreach (
    [
        'both on' => [['isEnabled' => '1', 'toReplicate' => '1'], $edit, [['Disable', 'Replicate off'], ['Enable', 'Replicate on']]],
        'both off' => [['isEnabled' => '0', 'toReplicate' => '0'], $edit, [['Enable', 'Replicate on'], ['Disable', 'Replicate off']]],
        'view alone' => [['isEnabled' => '1', 'toReplicate' => '1'], ['snapin.view'], [[], []]],
        'the edit right of another page' => [['isEnabled' => '1', 'toReplicate' => '1'], ['snapin.view', 'syncpath.edit'], [[], []]],
    ] as $what => list($values, $perms, $want)
) {
    $got = $switches($values, $perms);
    $t->check("the switches of the pane, $what: " . json_encode($got), $want === $got);
}
foreach ([['1', '0'], ['0', '1']] as list($enabled, $replicate)) {
    $page->useObj($switchObj(['isEnabled' => $enabled, 'toReplicate' => $replicate]));
    $db->reset();
    try {
        $page->getOverview();
    } catch (\RuntimeException $e) {
        if ('sent' !== $e->getMessage()) {
            throw $e;
        }
    }
    $body = (array)json_decode((string)$page::$body, true);
    $t->check(
        "getOverview answers both settings, $enabled and $replicate",
        ('1' === $enabled) === ($body['enabled'] ?? null) && ('1' === $replicate) === ($body['replicate'] ?? null)
    );
}
$t->check(
    'the refresh draws both settings, and the click is delegated',
    false !== strpos($js, "$.itemSwitchState('#snapin-overview', d, i18n)")
        && false !== strpos($js, "$(ROOT).on('click', '.item-switch'")
);

$t->finish();
