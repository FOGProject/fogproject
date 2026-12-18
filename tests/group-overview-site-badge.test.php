<?php
/**
 * The Groups Overview site badge (#2400).
 *
 * GroupManagement::getOverview() sends one of two site facts:
 *
 *   - a user with no site boundary gets siteCount, the number of distinct
 *     sites the members belong to (a host in no site is not a site). The
 *     pane shows the badge only for two or more;
 *   - a site-limited user gets outsideSites, a yes/no from
 *     Group::hasMembersOutsideScope(), and the JSON holds NO siteCount key
 *     at all, so no count of hidden hosts or sites leaves the server.
 *
 * The real getOverview() runs in a child process (it ends in jsonSend(),
 * which exits), with only the database faked and the real SiteScope and
 * Authorization answering the scope. The script and the markup are pinned
 * last.
 *
 * Usage: php tests/group-overview-site-badge.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\GroupManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('group-overview-site-badge');
$db = FogTestHarness::fakeDb();

/** The fixture the responder reads. */
// A stdClass, so the analyzer reads each property as mixed: the child
// process fills it in, which the analyzer cannot see.
$siteBadgeWorld = new \stdClass();
$siteBadgeWorld->siteCount = 0;
$siteBadgeWorld->inScope = [];
$siteBadgeWorld->hostSites = [];

$db->responder = function ($sql, $params) use (&$siteBadgeWorld) {
    $sql = preg_replace('/\s+/', ' ', trim($sql));
    if (false !== strpos($sql, 'COUNT(DISTINCT `shmSiteID`)')) {
        $sites = [];
        preg_match('/`shmHostID` IN \(([\d,]+)\)/', $sql, $m);
        foreach (explode(',', $m[1]) as $hid) {
            if (isset($siteBadgeWorld->hostSites[(int)$hid])) {
                $sites[$siteBadgeWorld->hostSites[(int)$hid]] = true;
            }
        }
        return ['cnt' => count($sites)];
    }
    if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
        return ['cnt' => 0];
    }
    if (false !== strpos($sql, 'FROM `sites`')) {
        return ['cnt' => (int)$siteBadgeWorld->siteCount];
    }
    if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
        return [['siteID' => 7]];
    }
    // SiteScope::allInScopeIDs().
    if (false !== strpos($sql, 'AS `oid`')) {
        $out = [];
        foreach ($siteBadgeWorld->inScope as $oid) {
            $out[] = ['oid' => $oid];
        }
        return $out;
    }
    // GroupManagement::overviewVisibleIds(): the members the scope keeps.
    if (false !== strpos($sql, 'SELECT `hosts`.`hostID` AS `id` FROM `hosts`')) {
        $out = [];
        foreach ($siteBadgeWorld->inScope as $oid) {
            $out[] = ['id' => $oid];
        }
        return $out;
    }
    return null;
};

$user = new User();
$user->set('id', 3)->set('name', 'scoped');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
$GLOBALS['currentUser'] = $user;
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [3 => ['group.view', 'host.view']]
);

/**
 * Sets the fixture: whether sites are in use, what the user reaches and
 * which site each host is in.
 *
 * @param bool  $scoped    true puts the user behind a site boundary
 * @param array $inScope   the host ids the user's sites hold
 * @param array $hostSites host id => site id
 *
 * @return void
 */
function siteBadgeWorld($scoped, array $inScope, array $hostSites)
{
    global $siteBadgeWorld;
    $siteBadgeWorld->siteCount = $scoped ? 2 : 0;
    $siteBadgeWorld->inScope = $inScope;
    $siteBadgeWorld->hostSites = $hostSites;
    SiteScope::forgetCaches();
}

// --- child mode: the real getOverview() -------------------------------------

// argv: 'overview', scoped (0|1), in-scope ids, "host:site" pairs. Prints the
// JSON the page sends and nothing else.
if ('overview' === ($argv[1] ?? '')) {
    $ints = function ($s) {
        return array_values(array_filter(array_map('intval', explode(',', $s))));
    };
    $pairs = [];
    foreach (array_filter(explode(',', (string)($argv[4] ?? ''))) as $p) {
        list($h, $s) = explode(':', $p);
        $pairs[(int)$h] = (int)$s;
    }
    siteBadgeWorld('1' === $argv[2], $ints((string)$argv[3]), $pairs);
    $page = new GroupManagement();
    $group = new Group();
    $group->set('id', 9)->set('name', 'lab')->set('hosts', [1, 2, 3, 4]);
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $p->setValue($page, $group);
    // getOverview() ends this child with its own exit; that is the child's
    // expected end, not a test verdict.
    FogTestHarness::markVerdict();
    $page->getOverview();
    exit(0);
}

$t = new FogChecks();

/**
 * Runs the real getOverview() in a child and decodes its JSON.
 *
 * @param bool   $scoped    true for a site-limited user
 * @param string $inScope   comma list of the host ids the user reaches
 * @param string $hostSites comma list of host:site pairs
 *
 * @return array the decoded reply, or [] when it was not JSON
 */
function siteBadgeOverview($scoped, $inScope, $hostSites)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' overview ' . ($scoped ? '1' : '0') . ' '
        . escapeshellarg($inScope) . ' ' . escapeshellarg($hostSites)
        . ' 2>&1';
    $out = (string)shell_exec($cmd);
    $start = strpos($out, '{');
    $json = false === $start ? null : json_decode(substr($out, $start), true);
    if (!is_array($json)) {
        echo "child output: " . $out . "\n";
        return [];
    }
    return $json;
}

// Hosts 1-4 are the members. Unscoped: every member is in scope.
$all = '1,2,3,4';

$j = siteBadgeOverview(false, $all, '1:10,2:10,3:20,4:20');
$t->check(
    'unscoped, members in 2 sites: siteCount is 2',
    2 === ($j['siteCount'] ?? null)
);
$t->check(
    'unscoped: no outsideSites key',
    [] !== $j && !array_key_exists('outsideSites', $j)
);

$j = siteBadgeOverview(false, $all, '1:10,2:10,3:10,4:10');
$t->check(
    'unscoped, members in 1 site: siteCount is 1 (the pane shows no badge)',
    1 === ($j['siteCount'] ?? null)
);

$j = siteBadgeOverview(false, $all, '1:10,2:20');
$t->check(
    'unscoped, two members in sites, two in none: siteCount is 2',
    2 === ($j['siteCount'] ?? null)
);

$j = siteBadgeOverview(false, $all, '');
$t->check(
    'unscoped, no member in any site: siteCount is 0',
    0 === ($j['siteCount'] ?? null)
);

// Scoped: the user reaches hosts 1 and 2.
$j = siteBadgeOverview(true, '1,2', '1:10,2:10,3:20,4:30');
$t->check(
    'scoped, a member outside: outsideSites is true',
    true === ($j['outsideSites'] ?? null)
);
$t->check(
    'scoped, a member outside: the JSON has NO siteCount key',
    [] !== $j && !array_key_exists('siteCount', $j)
);
$t->check(
    'scoped, a member outside: no hidden count in the JSON at all',
    [] !== $j && false === stripos(json_encode($j), 'sitecount')
        && 4 !== ($j['members'] ?? null)
);

$j = siteBadgeOverview(true, $all, '1:10,2:10,3:10,4:10');
$t->check(
    'scoped, every member inside: outsideSites is false',
    [] !== $j && false === ($j['outsideSites'] ?? null)
);
$t->check(
    'scoped, every member inside: the JSON has NO siteCount key',
    [] !== $j && !array_key_exists('siteCount', $j)
);

// --- the script and the markup ----------------------------------------------

$web = dirname(__DIR__) . '/packages/web';
$js = (string)file_get_contents(
    $web . '/management/js/fog/group/fog.group.overview.js'
);
$src = (string)file_get_contents($web . '/src/Pages/GroupManagement.php');
$t->check(
    'the script shows the badge for outsideSites or a siteCount above 1',
    false !== strpos($js, 'd.outsideSites === true')
    && false !== strpos($js, 'parseInt(d.siteCount, 10) > 1')
);
$t->check(
    'the script resets one badge element, so a poll never stacks a second',
    false !== strpos($js, "\$('#group-overview-sites')")
    && false !== strpos(
        $js,
        ".removeClass('text-bg-info text-bg-warning d-none').text('')"
    )
);
$t->check(
    'both phrases are whole msgids and the markup has one badge element',
    false !== strpos($src, "'sites' => _('Hosts in %d sites')")
    && false !== strpos(
        $src,
        "'outsideSites' => _('This group has hosts outside your sites')"
    )
    && 1 === substr_count($src, 'id="group-overview-sites"')
);

$t->finish();
