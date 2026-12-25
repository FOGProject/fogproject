<?php
/**
 * Software -> Overview: the entry list, the targeted hosts and their status.
 *
 * SoftwareManagement::overviewSoftware() lists the entries for the left list,
 * overviewTargets() finds the hosts an entry targets, overviewStatuses()
 * reads what they reported and overviewSummary() turns both into the tiles,
 * the version spread and the host rows. The rules pinned:
 *
 *   - Every host count and host row carries the host scope fragment when
 *     there is one, and none does when there is not. Entries themselves are
 *     not scoped.
 *   - A host is targeted by a direct link (softwareAssoc) or by a group that
 *     links the entry (groupSoftwareAssoc), and then only if
 *     Resolver::resolveSoftwareDetail() still has the entry for it.
 *   - A targeted host with no status row is "not reported yet". Every host
 *     lands in exactly one bucket.
 *   - The version spread is most common first, ten at most. The host rows
 *     are problems first, then not reported, then successes, by name.
 *   - The search is a literal name match, and the list is capped with 'more'.
 *   - The page needs software.view on all four subs. Overview is first in the
 *     Software menu, and the pane polls with a setInterval that guards on its
 *     own element (ADR 0012).
 *
 * Usage: php tests/software-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Pages\SoftwareManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('software-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

/**
 * Records each statement and its binds. Answers with the rows $rows gives
 * for a statement, or none.
 */
class SoftwareOverviewDb
{
    /** @var FogFakeDb */
    public $db;
    /** @var string[] */
    public $sql = [];
    /** @var array[] */
    public $binds = [];
    /** @var callable|null fn(string $sql): array|null */
    public $rows = null;
    public function __construct()
    {
        $this->db = FogTestHarness::fakeDb();
        $this->db->responder = function ($sql, $binds) {
            $this->sql[] = $sql;
            $this->binds[] = $binds;
            return null === $this->rows ? null : ($this->rows)($sql);
        };
    }
    public function reset()
    {
        $this->sql = [];
        $this->binds = [];
        $this->rows = null;
    }
}

$db = new SoftwareOverviewDb();
// The columns of `hosts` are read once for each request. Read them here, so
// the statements below are the page's own.
\FOG\Items\Host::regularHostWhere('`hosts`.`hostID`');
$db->reset();

// 1. The entry list: scope, search, cap.
$frag = '`hosts`.`hostID` IN (SELECT 7)';
$out = SoftwareManagement::overviewSoftware('', $frag);
$t->check('one query for the list', 1 === count($db->sql));
$t->check(
    'the list host count carries the host scope',
    false !== strpos($db->sql[0], 'AND (' . $frag . ')')
);
$t->check('no rows is an empty list, not [false]', [] === $out['software']);
$t->check(
    'the badge counts direct links and group links',
    false !== strpos($db->sql[0], '`softwareAssoc` WHERE `swaSoftwareID` = `software`.`swID`')
        && false !== strpos($db->sql[0], '`groupMembers`')
        && false !== strpos($db->sql[0], '`groupSoftwareAssoc` WHERE `gswaSoftwareID` = `software`.`swID`')
);
$db->reset();
SoftwareManagement::overviewSoftware('');
$t->check(
    'unscoped: no scope clause on the host count',
    false === strpos($db->sql[0], ') AND (')
);
$t->check(
    'the entries themselves have no scope clause',
    false === strpos($db->sql[0], 'swID` IN')
);
$db->reset();
SoftwareManagement::overviewSoftware('50%_a!');
$t->check(
    'the search is bound and its wildcards escaped',
    ['%50!%!_a!!%'] === array_values($db->binds[0])
        && false === strpos($db->sql[0], '50%')
);
$db->reset();
$db->rows = function ($sql) {
    $rows = [];
    for ($i = 1; $i <= SoftwareManagement::OVERVIEW_SOFTWARE_ROWS + 1; $i++) {
        $rows[] = ['id' => (string)$i, 'name' => 'n' . $i, 'hosts' => '3'];
    }
    return $rows;
};
$out = SoftwareManagement::overviewSoftware('');
$t->check(
    'the list is capped at 200 and says there is more',
    200 === count($out['software']) && true === $out['more']
        && 3 === $out['software'][0]['hosts']
);
$t->check(
    'the list asks for one row past the cap',
    false !== strpos($db->sql[0], 'LIMIT 201')
);

// 2. Targeted hosts: the link step, the host scope, then the Resolver.
$db->reset();
$db->rows = function ($sql) {
    if (0 === strpos($sql, 'SELECT `hosts`.`hostID` AS `id`')) {
        return [
            ['id' => '1', 'name' => 'direct'],
            ['id' => '2', 'name' => 'by-group'],
            ['id' => '3', 'name' => 'shadowed']
        ];
    }
    if (false !== strpos($sql, 'FROM `softwareAssoc` WHERE `swaHostID` IN')) {
        return [['swaHostID' => '1', 'swaSoftwareID' => '9', 'swaState' => '']];
    }
    if (false !== strpos($sql, 'FROM `groupMembers` WHERE `gmHostID` IN')) {
        return [
            ['gmHostID' => '2', 'gmGroupID' => '5'],
            ['gmHostID' => '3', 'gmGroupID' => '5']
        ];
    }
    if (false !== strpos($sql, 'FROM `groupSoftwareAssoc` WHERE `gswaGroupID` IN')) {
        return [['gswaGroupID' => '5', 'gswaSoftwareID' => '9', 'gswaState' => '']];
    }
    if (false !== strpos($sql, 'FROM `groups` WHERE')) {
        return [['groupID' => '5']];
    }
    if (false !== strpos($sql, '`swEnabled` = 1 OR `swID` = :software')) {
        // Entry 7 is a sibling: same backend and package, enabled.
        return [
            ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '1'],
            ['swID' => '7', 'swBackend' => '', 'swPackage' => 'X', 'swEnabled' => '1']
        ];
    }
    if (false !== strpos($sql, 'FROM `software` WHERE `swID` IN')) {
        // Only entry 9 is known, so the Resolver keeps it for every host.
        return [
            ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x',
                'swEnabled' => '1', 'swState' => 'present']
        ];
    }
    return null;
};
$hosts = SoftwareManagement::overviewTargets(9, $frag);
$t->check(
    'the link step is scoped to the entry and carries the host scope once',
    false !== strpos($db->sql[0], '`swaSoftwareID` = 9')
        && false !== strpos($db->sql[0], '`gswaSoftwareID` = 9')
        && 1 === substr_count($db->sql[0], 'AND (' . $frag . ')')
);
$t->check(
    'a host linked directly and a host linked through a group are both targeted',
    [1, 2, 3] === array_column($hosts, 'id')
        && ['direct', 'by-group', 'shadowed'] === array_column($hosts, 'name')
);
// A bundle that holds the entry as software, granted to a host, to a group
// (#2707) or to the host's hardware model (#3178), targets the same way. The
// fake DB cannot run the statement, so the checks read it: the three grants
// reach `bundleItems` by type and entry, and the parentheses balance so the
// OR chain stays inside the one fragment.
$t->check(
    'a bundle granted to the host, to its group or to its model targets the host',
    false !== strpos($db->sql[0], 'SELECT `baHostID` FROM `bundleAssoc`')
        && false !== strpos($db->sql[0], 'SELECT `gbaGroupID` FROM `groupBundleAssoc`')
        && false !== strpos($db->sql[0], 'FROM `hardwareModelBundleAssoc` `hma`')
        && 3 === substr_count(
            $db->sql[0],
            '`bundleItems` WHERE `biType` = \'software\' AND `biItemID` = 9'
        )
        && substr_count($db->sql[0], '(') === substr_count($db->sql[0], ')')
);
// The model arm reads the host's image for its OS. A grant that names an OS
// compares it with that image's OS, so a host with no image never matches.
$t->check(
    'a model grant that names an OS is compared with the OS of the host image',
    false !== strpos($db->sql[0], '`hma`.`hmbaModelID` = `hosts`.`hostHardwareModelID`')
        && false !== strpos($db->sql[0], '`hma`.`hmbaOSID` IS NULL OR `hma`.`hmbaOSID` = (SELECT `hmi`.`imageOSID` FROM `images` `hmi` WHERE `hmi`.`imageID` = `hosts`.`hostImage`)')
);
// Host 3's direct link points at entry 8, which holds the same package as 9
// and comes first, so the Resolver does not send 9 to it.
$db->reset();
$db->rows = function ($sql) {
    if (0 === strpos($sql, 'SELECT `hosts`.`hostID` AS `id`')) {
        return [['id' => '1', 'name' => 'a'], ['id' => '3', 'name' => 'c']];
    }
    if (false !== strpos($sql, 'FROM `softwareAssoc` WHERE `swaHostID` IN')) {
        return [
            ['swaHostID' => '1', 'swaSoftwareID' => '9', 'swaState' => ''],
            ['swaHostID' => '3', 'swaSoftwareID' => '8', 'swaState' => ''],
            ['swaHostID' => '3', 'swaSoftwareID' => '9', 'swaState' => '']
        ];
    }
    if (false !== strpos($sql, '`swEnabled` = 1 OR `swID` = :software')) {
        return [
            ['swID' => '8', 'swBackend' => 'choco', 'swPackage' => 'X', 'swEnabled' => '1'],
            ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '1']
        ];
    }
    if (false !== strpos($sql, 'FROM `software` WHERE `swID` IN')) {
        return [
            ['swID' => '8', 'swBackend' => 'choco', 'swPackage' => 'X',
                'swEnabled' => '1', 'swState' => 'present'],
            ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x',
                'swEnabled' => '1', 'swState' => 'present']
        ];
    }
    return null;
};
$hosts = SoftwareManagement::overviewTargets(9);
$t->check(
    'a host the Resolver does not send the entry to is not targeted',
    [1] === array_column($hosts, 'id')
);
$t->check(
    'unscoped: no scope clause on the link step',
    false === strpos($db->sql[0], ') AND (')
);
$db->reset();
$t->check(
    'no host found: no Resolver query, an empty list',
    [] === SoftwareManagement::overviewTargets(9, '1=0') && 1 === count($db->sql)
        && false !== strpos($db->sql[0], 'AND (1=0)')
);

// 2a. The Resolver runs only when a sibling can shadow the entry: another
// enabled entry with the same backend and package. Each case answers the
// sibling query with $siblings and reports whether the Resolver ran.
$resolverRuns = function (array $siblings) use ($db) {
    $db->reset();
    $db->rows = function ($sql) use ($siblings) {
        if (0 === strpos($sql, 'SELECT `hosts`.`hostID` AS `id`')) {
            return [['id' => '1', 'name' => 'a'], ['id' => '2', 'name' => 'b']];
        }
        if (false !== strpos($sql, '`swEnabled` = 1 OR `swID` = :software')) {
            return $siblings;
        }
        if (false !== strpos($sql, 'FROM `softwareAssoc` WHERE `swaHostID` IN')) {
            // The Resolver drops entry 9 from host 2.
            return [['swaHostID' => '1', 'swaSoftwareID' => '9', 'swaState' => '']];
        }
        return null;
    };
    $hosts = SoftwareManagement::overviewTargets(9);
    $ran = false;
    foreach ($db->sql as $sql) {
        $ran = $ran
            || false !== strpos($sql, 'FROM `softwareAssoc` WHERE `swaHostID` IN');
    }
    return [$ran, array_column($hosts, 'id')];
};
$self = ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '1'];
$t->check(
    'no sibling: the Resolver is not called and the link step is the answer',
    [false, [1, 2]] === $resolverRuns([$self])
);
$t->check(
    'a sibling with the same package under another backend is no sibling',
    [false, [1, 2]] === $resolverRuns([
        $self,
        ['swID' => '4', 'swBackend' => 'flatpak', 'swPackage' => 'x', 'swEnabled' => '1']
    ])
);
$t->check(
    'a disabled sibling is no sibling',
    [false, [1, 2]] === $resolverRuns([
        $self,
        ['swID' => '4', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '0']
    ])
);
$t->check(
    'a disabled entry skips the Resolver: it keeps a disabled entry in the set',
    [false, [1, 2]] === $resolverRuns([
        ['swID' => '9', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '0'],
        ['swID' => '4', 'swBackend' => 'choco', 'swPackage' => 'x', 'swEnabled' => '1']
    ])
);
$t->check(
    'a Chocolatey sibling that differs in case is a sibling: the Resolver filters',
    [true, [1]] === $resolverRuns([
        $self,
        ['swID' => '4', 'swBackend' => '', 'swPackage' => 'X', 'swEnabled' => '1']
    ])
);
$t->check(
    'a sibling whose package ends in a tab is a sibling: the key trims it',
    [true, [1]] === $resolverRuns([
        $self,
        ['swID' => '4', 'swBackend' => 'choco', 'swPackage' => "x\t", 'swEnabled' => '1']
    ])
);
$db->reset();
$db->rows = function ($sql) {
    if (0 === strpos($sql, 'SELECT `hosts`.`hostID` AS `id`')) {
        return [['id' => '1', 'name' => 'a']];
    }
    return [];
};
SoftwareManagement::overviewTargets(9);
$siblingSql = '';
foreach ($db->sql as $sql) {
    if (false !== strpos($sql, 'FROM `software` WHERE `swEnabled`')) {
        $siblingSql = $sql;
    }
}
$t->check(
    'the sibling query does not match the package in SQL; the key decides',
    '' !== $siblingSql && false === strpos($siblingSql, 'swPackage`)')
        && false === strpos($siblingSql, '`swPackage` =')
);
$t->check(
    'the Overview keys a package with the Resolver\'s own rule, not a copy',
    false !== strpos(
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/SoftwareManagement.php'),
        'Resolver::packageKey('
    ) && false === strpos(
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/SoftwareManagement.php'),
        '_overviewPackageKey'
    )
);
$t->check(
    'a Flatpak sibling that differs in case is no sibling: the id is exact',
    [false, [1, 2]] === $resolverRuns([
        ['swID' => '9', 'swBackend' => 'flatpak', 'swPackage' => 'x', 'swEnabled' => '1'],
        ['swID' => '4', 'swBackend' => 'flatpak', 'swPackage' => 'X', 'swEnabled' => '1']
    ])
);

// 2b. A link to a deleted group counts no host, in the badge and the pane.
$db->reset();
SoftwareManagement::overviewSoftware('');
$orphanSql = $db->sql[0];
$db->reset();
SoftwareManagement::overviewTargets(9);
$t->check(
    'the group link step joins groups, in the badge and in the pane',
    false !== strpos($orphanSql, 'JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID`')
        && false !== strpos($db->sql[0], 'JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID`')
);

// 3. Statuses: one bound entry, ints in the IN list, nothing without hosts.
$db->reset();
$db->rows = function ($sql) {
    return [
        ['host' => '1', 'status' => 'failed', 'version' => '1.0',
            'code' => '5', 'checked' => '2026-12-01 10:00:00']
    ];
};
$stat = SoftwareManagement::overviewStatuses(9, [1, '2', 'x', 0, 1]);
$t->check(
    'statuses bind the entry and list each host id once as an int',
    [':software' => 9] === $db->binds[0]
        && false !== strpos($db->sql[0], '`sstHostID` IN (1,2)')
        && 'failed' === $stat[1]['status'] && 5 === $stat[1]['code']
);
$db->reset();
$t->check(
    'statuses of no host run no query',
    [] === SoftwareManagement::overviewStatuses(9, []) && [] === $db->sql
);

// 4. Buckets and counting.
$buckets = SoftwareManagement::overviewBuckets();
$t->check(
    'the buckets are the stored statuses plus not reported and other',
    ['not_reported', 'converged', 'installed', 'upgraded', 'removed', 'reboot',
        'retry', 'failed', 'timeout', 'cannot_run', 'other']
        === array_keys($buckets)
);
$namedKeys = true;
foreach ($buckets as $bucket) {
    $namedKeys = $namedKeys && ['label', 'tone', 'rank'] === array_keys($bucket);
}
$t->check('each bucket has the named keys label, tone and rank', $namedKeys);
$panePage = new class extends SoftwareManagement {
    public function __construct()
    {
    }
    public function useObj($obj)
    {
        $this->obj = $obj;
    }
};
$panePage->useObj(
    new class {
        public function isValid()
        {
            return true;
        }
        public function get($key)
        {
            return ['id' => 9, 'name' => 'App', 'backend' => 'choco',
                'package' => 'x', 'state' => 'present', 'isEnabled' => 1][$key] ?? '';
        }
    }
);
ob_start();
$panePage->overviewPane();
$paneHtml = (string)ob_get_clean();
$t->check(
    'the pane has a tile for every bucket but other, and none for other',
    false !== strpos($paneHtml, 'id="software-overview-tile-failed"')
        && false !== strpos($paneHtml, 'id="software-overview-tile-not_reported"')
        && false !== strpos($paneHtml, 'id="software-overview-tile-targeted"')
        && false === strpos($paneHtml, 'software-overview-tile-other')
);
$t->check(
    'every status the agent can store has a bucket of its own',
    [] === array_diff(
        array_merge(\FOG\Agent\SoftwareSet::STATUSES, ['failed', 'retry', 'reboot']),
        array_keys($buckets)
    )
);
$t->check(
    'an empty or missing status is not reported; an unknown one is other',
    'not_reported' === SoftwareManagement::overviewBucket('')
        && 'not_reported' === SoftwareManagement::overviewBucket(null)
        && 'other' === SoftwareManagement::overviewBucket('weird')
        && 'other' === SoftwareManagement::overviewBucket('not_reported')
        && 'cannot_run' === SoftwareManagement::overviewBucket('cannot_run')
);
$hostsIn = [
    ['id' => 1, 'name' => 'zeta'],
    ['id' => 2, 'name' => 'Alpha'],
    ['id' => 3, 'name' => 'beta'],
    ['id' => 4, 'name' => 'gamma'],
    ['id' => 5, 'name' => 'delta'],
    ['id' => 6, 'name' => 'eps'],
    ['id' => 7, 'name' => 'blank']
];
$statIn = [
    1 => ['status' => 'converged', 'version' => '2.0', 'code' => 0, 'checked' => 'c1'],
    2 => ['status' => 'failed', 'version' => '1.0', 'code' => 5, 'checked' => 'c2'],
    3 => ['status' => 'converged', 'version' => '2.0', 'code' => 0, 'checked' => 'c3'],
    4 => ['status' => 'cannot_run', 'version' => '', 'code' => 0, 'checked' => 'c4'],
    // A status row for a host that is not targeted is ignored.
    99 => ['status' => 'failed', 'version' => '9', 'code' => 1, 'checked' => 'c9'],
    6 => ['status' => 'weird', 'version' => '2.0', 'code' => 7, 'checked' => 'c6'],
    7 => ['status' => '', 'version' => '', 'code' => 0, 'checked' => '']
];
$sum = SoftwareManagement::overviewSummary($hostsIn, $statIn);
$t->check('targeted counts the hosts given', 7 === $sum['targeted']);
$t->check(
    'every host is in exactly one bucket, none lost',
    array_sum($sum['buckets']) === $sum['targeted']
        && array_keys($buckets) === array_keys($sum['buckets'])
);
$t->check(
    'the counts: not reported (no row, empty status), converged, failed, '
    . 'cannot run, other',
    2 === $sum['buckets']['not_reported'] && 2 === $sum['buckets']['converged']
        && 1 === $sum['buckets']['failed'] && 1 === $sum['buckets']['cannot_run']
        && 1 === $sum['buckets']['other'] && 0 === $sum['buckets']['timeout']
);
$byName = array_column($sum['rows'], null, 'name');
$t->check(
    'the not-reported host has no version, no code, and the not-reported label',
    'not_reported' === $byName['delta']['bucket']
        && null === $byName['delta']['code'] && '' === $byName['delta']['version']
        && $buckets['not_reported']['label'] ===$byName['delta']['label']
);
$t->check(
    'an unknown status shows its own text as the label',
    'weird' === $byName['eps']['label'] && 'other' === $byName['eps']['bucket']
);

// 5. Version spread.
$t->check(
    'versions: most common first, empty ignored, only targeted hosts',
    [['version' => '2.0', 'count' => 3], ['version' => '1.0', 'count' => 1]]
        === $sum['versions']
);
$many = [];
$manyStat = [];
for ($i = 1; $i <= 14; $i++) {
    $many[] = ['id' => $i, 'name' => 'h' . $i];
    // v14 has 1 host, v13 has 2 ... ties order by version text.
    $manyStat[$i] = ['status' => 'converged', 'version' => 'v' . (15 - $i),
        'code' => 0, 'checked' => ''];
}
$many[] = ['id' => 20, 'name' => 'h20'];
$manyStat[20] = ['status' => 'converged', 'version' => 'v14', 'code' => 0,
    'checked' => ''];
$spread = SoftwareManagement::overviewSummary($many, $manyStat)['versions'];
$t->check(
    'versions: the top ten, a tie ordered by version',
    10 === count($spread)
        && ['version' => 'v14', 'count' => 2] === $spread[0]
        && 'v1' === $spread[1]['version'] && 'v10' === $spread[2]['version']
);

// 6. Host row order: problems, then not reported, then successes, by name.
$t->check(
    'rows: problems first, then not reported, then successes, each by name',
    ['Alpha', 'eps', 'gamma', 'blank', 'delta', 'beta', 'zeta']
        === array_column($sum['rows'], 'name')
);

// 7. getOverview() through its real caller, with a stub entry.
$page = new class extends SoftwareManagement {
    public $sent = null;
    public function __construct()
    {
    }
    protected static function jsonSend($code, $body)
    {
        throw new \RuntimeException($body);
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
            return ['id' => 9, 'name' => 'App'][$key] ?? '';
        }
    }
);
$db->reset();
$db->rows = function ($sql) {
    if (0 === strpos($sql, 'SELECT `hosts`.`hostID` AS `id`')) {
        $rows = [];
        for ($i = 1; $i <= 201; $i++) {
            $rows[] = ['id' => (string)$i, 'name' => sprintf('h%03d', $i)];
        }
        return $rows;
    }
    if (false !== strpos($sql, 'FROM `softwareAssoc` WHERE `swaHostID` IN')) {
        $rows = [];
        for ($i = 1; $i <= 201; $i++) {
            $rows[] = ['swaHostID' => (string)$i, 'swaSoftwareID' => '9',
                'swaState' => ''];
        }
        return $rows;
    }
    if (false !== strpos($sql, 'FROM `softwareStatus`')) {
        // The last host alone has a problem; it must still come first.
        return [
            ['host' => '201', 'status' => 'failed', 'version' => '1',
                'code' => '3', 'checked' => null],
            ['host' => '1', 'status' => 'converged', 'version' => '1',
                'code' => '0', 'checked' => null]
        ];
    }
    return null;
};
$body = null;
try {
    $page->getOverview();
} catch (\RuntimeException $e) {
    $body = json_decode($e->getMessage(), true);
}
$t->check(
    'getOverview sends the counts, the version spread and the host rows',
    is_array($body) && 201 === $body['targeted']
        && 1 === $body['buckets']['failed'] && 1 === $body['buckets']['converged']
        && 199 === $body['buckets']['not_reported']
        && [['version' => '1', 'count' => 2]] === $body['versions']
);
$t->check(
    'getOverview caps the host rows at 200, problems first, and says more',
    is_array($body) && 200 === count($body['hosts']) && true === $body['more']
        && 'h201' === $body['hosts'][0]['name']
);

// 8. Permission: software.view on all four subs, as List All Software.
foreach (['overview', 'overviewPane', 'getOverview', 'getOverviewSoftware'] as $sub) {
    $t->check(
        "GET $sub needs software.view",
        'software.view' === Authorization::resolvePagePermission('software', $sub, false)
    );
}
$t->check(
    'List All Software needs the same permission',
    Authorization::resolvePagePermission('software', 'list', false)
        === Authorization::resolvePagePermission('software', 'overview', false)
);

// 9. The menu: Overview first.
$menu = FogTestHarness::callStatic('FOG\Base\FOGPage', '_nodeMenuStrings', ['software']);
$t->check(
    'Overview is the first Software menu entry',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 10. The script: guarded poll on its own element, one setInterval.
$js = file_get_contents($root . '/management/js/fog/software/fog.software.overview.js');
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadSoftwareOverview\(\) \{.*?querySelector\('#software-overview-card'\)"
        . ".*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the pane refreshes on setInterval every 10 seconds, not a setTimeout chain',
    1 === preg_match('/setInterval\(loadSoftwareOverview,/', $js)
        && 1 === preg_match('/PANE_POLL_MS = 10000/', $js)
        && false === strpos($js, 'setTimeout(loadSoftwareOverview')
);
$t->check(
    'an answer for another entry is dropped',
    false !== strpos($js, 'id === overview.selectedId()')
);
$t->check(
    'the script uses the shared shell and escapes every server string',
    false !== strpos($js, '$.fogOverview(')
        && false !== strpos($js, "ROOT = '#software-overview'")
        && false !== strpos($js, "$.escapedColumn('version')")
        && false !== strpos($js, "$.escapedColumn('code')")
        && substr_count($js, '$.escapeHtml(data)') >= 2
        && false !== strpos($js, '$.escapeHtml(v.version)')
);

// 11. The page source.
$src = file_get_contents($root . '/src/Pages/SoftwareManagement.php');
$t->check(
    'the shell is the software slug, node and list sub the script expects',
    false !== strpos($src, "'slug' => 'software'")
        && false !== strpos($src, "'listSub' => 'getOverviewSoftware'")
        && false !== strpos($src, "'itemsKey' => 'software'")
        && false !== strpos($src, "'badgeKey' => 'hosts'")
);
$t->check(
    'getOverview sends the JSON content type',
    1 === preg_match(
        "/function getOverview\(\)\s*\{\s*header\('Content-type: application\/json'\)/",
        $src
    )
);

$t->finish();
