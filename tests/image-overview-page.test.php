<?php
/**
 * Images -> Overview (#2399): the image list, the host count and the runs.
 *
 * ImageManagement::overviewImages() lists the images for the left list,
 * overviewAssigned() counts the hosts that have one image assigned, and
 * overviewActivity() reads the imaging runs of one image. The rules pinned:
 *
 *   - Every host count carries the host scope fragment when there is one,
 *     and none does when there is not. A count outside the user's sites
 *     tells them how much exists there (ADR 0019). The images themselves
 *     are not scoped.
 *   - The search is a literal name match: % and _ are not wildcards.
 *   - The list is capped, and 'more' says so.
 *   - The runs are one image's: every statement matches :imageID, and
 *     :image (the name) only for a row with no recorded id. getOverview()
 *     binds the page's own image id. A name without an id is refused. The
 *     dashboard's own call (no image) takes neither.
 *   - The runs carry the host scope on logHostID whenever one is given,
 *     with or without an image. The dashboard passes none, so its
 *     statement is unchanged.
 *   - The page needs image.view, as List All Images does, on all four subs.
 *   - Overview is first in the Images menu, and the pane polls with a
 *     setInterval that guards on its own element (ADR 0012).
 *   - The card Storage shows Enabled and Replicate, with one visible button
 *     each for a user with image.edit, and no Replicate button for an image
 *     that uses the WIM file of another image (#3843).
 *
 * Usage: php tests/image-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Audit\ImagingStats;
use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

/**
 * Records each statement and its binds. FogFakeDb answers with no rows, and
 * refuses a statement whose placeholders and binds disagree.
 */
class ImageOverviewDb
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
    }
}

$db = new ImageOverviewDb();

// 1. The image list: scope, search, cap.
$frag = '`hosts`.`hostID` IN (SELECT 7)';
$out = ImageManagement::overviewImages('', $frag);
$t->check('one query for the list', 1 === count($db->sql));
$t->check(
    'the list host count carries the host scope',
    false !== strpos($db->sql[0], 'AND (' . $frag . ')')
);
$t->check('no rows is an empty list, not [false]', [] === $out['images']);
$db->reset();
ImageManagement::overviewImages('');
$t->check(
    'unscoped: no scope clause on the host count',
    false === strpos($db->sql[0], 'AND (')
);
$t->check(
    'the images themselves have no scope clause',
    false === strpos($db->sql[0], 'imageID` IN')
);
$db->reset();
ImageManagement::overviewImages('', null, '`images`.`imageID` IN (3)');
$t->check(
    'an image scope from a plugin bounds the list',
    1 === substr_count($db->sql[0], 'AND (`images`.`imageID` IN (3))')
);
$db->reset();
ImageManagement::overviewImages('50%_a!');
$t->check(
    'the search is bound and its wildcards escaped',
    ['%50!%!_a!!%'] === array_values($db->binds[0])
        && false === strpos($db->sql[0], '50%')
);

// 2. Hosts assigned: scope and the image bind.
$db->reset();
ImageManagement::overviewAssigned(5, $frag);
$t->check(
    'hosts assigned carries the host scope',
    false !== strpos($db->sql[0], 'AND (' . $frag . ')')
);
$t->check(
    'hosts assigned counts the image given, bound',
    [':image' => 5] === $db->binds[0]
        && false !== strpos($db->sql[0], '`hostImage` = :image')
);
$db->reset();
ImageManagement::overviewAssigned(5);
$t->check(
    'hosts assigned unscoped: no scope clause',
    false === strpos($db->sql[0], 'AND (')
);

// 3. The runs are one image's.
$db->reset();
$act = ImageManagement::overviewActivity('Win 11 Lab', 12);
// The canceled-state lookup and the hooks run their own statements; the runs
// are the ones that read taskLog.
$runIdx = array_keys(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, 'FROM `taskLog`');
        }
    )
);
$t->check('the runs run two taskLog statements', 2 === count($runIdx));
$allByImage = count($runIdx) > 0;
foreach ($runIdx as $i) {
    $sql = $db->sql[$i];
    // Whitespace folded, so the clause is pinned and not its layout.
    $flat = preg_replace('/\s+/', ' ', $sql);
    $allByImage = $allByImage
        && false !== strpos(
            $flat,
            'AND (`logImageID` = :imageID OR (`logImageID` IS NULL '
            . 'AND `logImageName` = :image))'
        )
        && 'Win 11 Lab' === ($db->binds[$i][':image'] ?? null)
        && 12 === ($db->binds[$i][':imageID'] ?? null);
}
$t->check(
    'every runs statement matches by image id, then by name for rows with no id',
    $allByImage
);
$threw = false;
try {
    ImagingStats::runsPerDayByKind(
        new \DateTimeImmutable('2026-01-01 00:00:00'),
        new \DateTimeImmutable('2026-01-02 23:59:59'),
        'Win 11 Lab'
    );
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
$t->check('an image name without an image id is refused', $threw);
// getOverview() itself, with a stub image of id 12. jsonSend() exits, so a
// subclass turns it into an exception once the activity statements have run.
$page = new class extends ImageManagement {
    public function __construct()
    {
    }
    public static $body = '';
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
            return ['id' => 12, 'name' => 'Win 11 Lab'][$key] ?? '';
        }
    }
);
$db->reset();
$sentByStub = false;
try {
    $page->getOverview();
} catch (\RuntimeException $e) {
    // Only the stub's own exception is the expected way out; any other
    // RuntimeException is a real fault and must fail the run.
    if ('sent' !== $e->getMessage()) {
        throw $e;
    }
    $sentByStub = true;
}
$t->check('getOverview() reached jsonSend()', $sentByStub);
$idBinds = [];
foreach ($db->sql as $i => $sql) {
    if (false !== strpos($sql, 'FROM `taskLog`')) {
        $idBinds[] = $db->binds[$i][':imageID'] ?? null;
    }
}
$t->check(
    'getOverview binds the image id of its image, not only the name',
    [12, 12] === $idBinds
);
$t->check(
    'the runs answer one series per kind and an empty last run',
    ['deploy', 'capture', 'multicast', 'other']
        === array_column($act['kinds'], 'key')
        && ['capture' => '', 'deploy' => ''] === $act['last']
);
$db->reset();
$start = new \DateTimeImmutable('2026-01-01 00:00:00');
$end = new \DateTimeImmutable('2026-01-02 23:59:59');
ImagingStats::runsPerDayByKind($start, $end);
// The last statement: the task types are read before it (#3759).
$dashboardSql = (string)end($db->sql);
$dashboardBinds = (array)end($db->binds);
$t->check(
    'the dashboard call stays unscoped: no :image',
    false !== strpos($dashboardSql, 'FROM `taskLog`')
        && false === strpos($dashboardSql, ':image')
        && !array_key_exists(':image', $dashboardBinds)
);
$t->check(
    'the dashboard statement carries no image id clause or bind',
    false === strpos($dashboardSql, 'logImageID')
        && !array_key_exists(':imageID', $dashboardBinds)
);
$t->check(
    'the dashboard statement carries no host scope',
    false === strpos($dashboardSql, 'logHostID')
);
// A scope handed to the no-image call is applied, never dropped silently.
// The dashboard itself passes none, so its statement above is unchanged.
$scopeFrag = '`taskLog`.`logHostID` IN (SELECT 7)';
$db->reset();
ImagingStats::runsPerDayByKind($start, $end, null, null, $scopeFrag);
$t->check(
    'a scope given without an image is applied, not dropped',
    1 === substr_count((string)end($db->sql), 'AND (' . $scopeFrag . ')')
);

// 3a. The runs are scoped to the user's sites.
$scopeClause = 'AND (' . $scopeFrag . ')';
$db->reset();
ImageManagement::overviewActivity('Win 11 Lab', 12, $scopeFrag);
$runIdx = array_keys(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, 'FROM `taskLog`');
        }
    )
);
$allScoped = 2 === count($runIdx);
foreach ($runIdx as $i) {
    $sql = $db->sql[$i];
    // The scope is inside the fold, ahead of its GROUP BY, once.
    $allScoped = $allScoped
        && 1 === substr_count($sql, $scopeClause)
        && strpos($sql, $scopeClause) < strpos($sql, 'GROUP BY `taskID`')
        && strpos($sql, $scopeClause) > strpos($sql, '`logImageName` = :image');
}
$t->check(
    'scoped user: every per-image runs/last-run statement carries the scope',
    $allScoped
);
$db->reset();
ImageManagement::overviewActivity('Win 11 Lab', 12);
$noneScoped = true;
foreach ($db->sql as $sql) {
    $noneScoped = $noneScoped && false === strpos($sql, 'logHostID');
}
$t->check('unscoped user: no scope on any runs statement', $noneScoped);
$db->reset();
ImageManagement::overviewActivity('Win 11 Lab', 12, '1=0');
$t->check(
    'a user who reaches no site gets the deny-all fragment in the runs',
    false !== strpos(implode("\n", $db->sql), 'AND (1=0)')
);

// 3b. The storage nodes: grouped, no credential column, an empty group kept.
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    if (false === strpos($sql, 'imageGroupAssoc')) {
        return null;
    }
    $db->sql[] = $sql;
    return [
        ['gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'nid' => '10',
            'nname' => 'a1', 'master' => '1', 'enabled' => '1'],
        ['gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'nid' => '11',
            'nname' => 'a2', 'master' => '0', 'enabled' => '0'],
        ['gid' => '2', 'gname' => 'B', 'isprimary' => '0', 'nid' => null,
            'nname' => null, 'master' => null, 'enabled' => null]
    ];
};
$groups = ImageManagement::overviewNodes(5);
$t->check(
    'nodes group by storage group, an empty group has no nodes',
    2 === count($groups) && 2 === count($groups[0]['nodes'])
        && [] === $groups[1]['nodes'] && $groups[0]['primary']
        && $groups[0]['nodes'][0]['master'] && !$groups[0]['nodes'][1]['enabled']
);
$t->check(
    'the node query selects no node credential',
    1 === count($db->sql)
        && 1 !== preg_match('/ngm(User|Pass|Key)/', $db->sql[0])
);

// 4. Permission: image.view on all four subs, as List All Images.
foreach (['overview', 'overviewPane', 'getOverview', 'getOverviewImages'] as $sub) {
    $t->check(
        "GET $sub needs image.view",
        'image.view' === Authorization::resolvePagePermission('image', $sub, false)
    );
}
$t->check(
    'List All Images needs the same permission',
    Authorization::resolvePagePermission('image', 'list', false)
        === Authorization::resolvePagePermission('image', 'overview', false)
);

// 5. The menu: Overview first.
$menu = FogTestHarness::callStatic('FOG\Base\FOGPage', '_nodeMenuStrings', ['image']);
$t->check(
    'Overview is the first Images menu entry',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 6. The script: guarded poll on its own element, one setInterval.
$js = file_get_contents($root . '/management/js/fog/image/fog.image.overview.js');
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadImageOverview\(\) \{.*?querySelector\('#image-overview-card'\)"
        . ".*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the pane refreshes on setInterval, not a setTimeout chain',
    1 === preg_match('/setInterval\(loadImageOverview,/', $js)
        && false === strpos($js, 'setTimeout(loadImageOverview')
);

$t->check(
    'the chart and the tiles are the shared ones, with no copy here',
    false !== strpos($js, '$.fogOverview.renderStackedChart(')
        && false !== strpos($js, '$.fogOverview.setTile(')
        && false === strpos($js, 'function renderChart')
        && false === strpos($js, 'function overviewTile')
);

// 7. Text and headers.
$source = file_get_contents($root . '/src/Pages/ImageManagement.php');
$t->check(
    'the chart days come from OVERVIEW_CHART_DAYS, not a hardcoded 30',
    false === strpos($source, 'last 30 days')
        && false === strpos($source, 'Last 30 Days')
);
$t->check(
    'getOverview sends the JSON content type',
    1 === preg_match(
        "/function getOverview\(\)\s*\{\s*header\('Content-type: application\/json'\)/",
        $source
    )
);
$t->check(
    'an empty last run says "None in the last year", not a dash',
    false !== strpos($source, "_('None in the last year')")
        && false !== strpos($js, "i18n.noRun")
        && false === strpos($js, "|| '—'")
);

// 8. Enabled and Replicate in the card Storage (#3843).
// The node rows of section 3b have no integrity columns.
$db->db->responder = null;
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
    $t->check('the pane has a place for each setting', false !== strpos($html, 'id="image-overview-enabled"') && false !== strpos($html, 'id="image-overview-replicate"'));
    preg_match_all('/<button id="itemswitch-[^>]*class="([^"]*)"[^>]*>([^<]*)/', $html, $m, PREG_SET_ORDER);
    $out = [[], []];
    foreach ($m as $button) {
        $t->check('a switch is secondary and can be clicked: ' . $button[0], 0 === strpos($button[1], 'btn btn-secondary ') && false === strpos($button[0], ' disabled>'));
        $out[false === strpos($button[1], 'd-none') ? 0 : 1][] = $button[2];
    }
    $t->check('the pane has at most one primary button', 1 >= substr_count($html, 'btn-primary'));
    return $out;
};
$edit = ['image.view', 'image.edit'];
foreach (
    [
        'both on' => [['isEnabled' => '1', 'toReplicate' => '1'], $edit, [['Disable', 'Replicate off'], ['Enable', 'Replicate on']]],
        'both off' => [['isEnabled' => '0', 'toReplicate' => '0'], $edit, [['Enable', 'Replicate on'], ['Disable', 'Replicate off']]],
        'view alone' => [['isEnabled' => '1', 'toReplicate' => '1'], ['image.view'], [[], []]],
        'the edit right of another page' => [['isEnabled' => '1', 'toReplicate' => '1'], ['image.view', 'syncpath.edit'], [[], []]],
        'an image that uses the WIM file of another image' => [
            ['isEnabled' => '1', 'toReplicate' => '0', 'wimSourceID' => '4'], $edit, [['Disable'], ['Enable']]
        ],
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
    false !== strpos($js, "$.itemSwitchState('#image-overview', d, i18n)")
        && false !== strpos($js, "$(ROOT).on('click', '.item-switch'")
);

$t->finish();
