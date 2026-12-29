<?php
/**
 * The cards of the Network Overview page.
 *
 * #2267. NetworkOverview::cards() is a pure function, so every attention rule
 * runs here with plain arrays: the DHCP interface warning, the pool at 89 and
 * 90 percent, failed and in-progress rows, the VLAN precedence (failed, then
 * awaiting, then in flight), the VLANs card left out, and an empty input.
 * The wiring half reads the page and the two menu lists.
 *
 * Usage: php tests/network-overview.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Net\NetworkOverview as O;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/NetworkVlans.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/NetworkScopes.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/NetworkOverview.php';

FogTestHarness::boot('network-overview');
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * One card of the result, by its sub.
 *
 * @param array  $in  the input
 * @param string $sub the sub
 *
 * @return array|null the card
 */
$card = function (array $in, $sub) {
    foreach (O::cards($in) as $c) {
        if ($sub === $c['sub']) {
            return $c;
        }
    }
    return null;
};
$level = function (array $in, $sub) use ($card) {
    return $card($in, $sub)['level'];
};
$reason = function (array $in, $sub) use ($card) {
    return $card($in, $sub)['reason'];
};

// ---- the shape ---------------------------------------------------------------------
$all = ['vlans' => []];
$t->check(
    'the cards follow the menu order',
    ['netservices', 'netleases', 'netreservations', 'netscopes', 'netrelay',
        'netpxe', 'netvlans', 'netdns', 'netdnsrecords', 'netsettings', 'netprofiles']
    === array_column(O::cards($all), 'sub')
);
$empty = O::cards([]);
$t->check(
    'an empty input leaves the VLANs card out and flags nothing',
    10 === count($empty) && !in_array('netvlans', array_column($empty, 'sub'), true)
    && ['ok'] === array_values(array_unique(array_column($empty, 'level')))
    && null === $empty[0]['count'] && 'none' === $empty[0]['detail']['code']
);
$t->check(
    'a card with no source says none, and the Profiles card needs none',
    'none' === $card([], 'netleases')['detail']['code']
    && 'profiles' === $card([], 'netprofiles')['detail']['code']
    && null === $card([], 'netprofiles')['count']
);
$t->check(
    'vlans null omits the card; an empty list keeps it at zero',
    null === $card(['vlans' => null], 'netvlans')
    && 0 === $card(['vlans' => []], 'netvlans')['count']
);

// ---- Services ------------------------------------------------------------------------
$svc = ['interfaces' => 3, 'listening' => 4];
$c = $card($svc, 'netservices');
$t->check(
    'Services counts the listening services and says how many interfaces',
    4 === $c['count'] && 'interfaces_listening' === $c['detail']['code']
    && [3, 4] === $c['detail']['params'] && 'ok' === $c['level']
);
$t->check(
    'a DHCP interface problem warns',
    'warn' === $level($svc + ['dhcpProblem' => 'if_down'], 'netservices')
    && 'dhcp_interface' === $reason($svc + ['dhcpProblem' => 'if_down'], 'netservices')['code']
);
$t->check('an empty dhcpProblem does not warn', 'ok' === $level($svc + ['dhcpProblem' => ''], 'netservices'));

// ---- Leases: the pool at 89 and 90 -----------------------------------------------------
$pool = function ($percent) {
    return ['leases' => 5, 'pool' => [
        'start' => '10.0.0.1', 'end' => '10.0.0.100', 'size' => 100,
        'used' => $percent, 'percent' => $percent,
    ]];
};
$t->check('a pool at 89 percent does not warn', 'ok' === $level($pool(89), 'netleases'));
$t->check(
    'a pool at 90 percent warns, and the reason carries the percent',
    'warn' === $level($pool(90), 'netleases')
    && ['code' => 'pool_full', 'count' => 90] === $reason($pool(90), 'netleases')
);
$t->check(
    'no pool gives the plain leases detail and no flag',
    'leases' === $card(['leases' => 7, 'pool' => []], 'netleases')['detail']['code']
    && 7 === $card(['leases' => 7, 'pool' => []], 'netleases')['count']
    && 'ok' === $level(['leases' => 7, 'pool' => []], 'netleases')
);

// ---- Reservations and Scopes -------------------------------------------------------------
foreach (['reservations' => 'netreservations', 'scopes' => 'netscopes'] as $key => $sub) {
    $row = function ($state) {
        return [
            'state' => $state, 'enabled' => true, 'kind' => 'direct',
            'rangeStart' => '10.0.0.10', 'rangeEnd' => '10.0.0.20'
        ];
    };
    $t->check("$key: applied rows do not flag", 'ok' === $level([$key => [$row('applied')]], $sub));
    $t->check(
        "$key: a pending row is info, with the count",
        'info' === $level([$key => [$row('applied'), $row('pending')]], $sub)
        && ['code' => 'in_progress', 'count' => 1] === $reason([$key => [$row('applied'), $row('pending')]], $sub)
    );
    $t->check(
        "$key: a pending row that is off does not flag",
        'ok' === $level([$key => [$row('applied'), ['enabled' => false] + $row('pending')]], $sub)
    );
    $t->check(
        "$key: failed is danger and beats pending",
        'danger' === $level([$key => [$row('pending'), $row('failed'), $row('failed')]], $sub)
        && ['code' => 'failed', 'count' => 2] === $reason([$key => [$row('pending'), $row('failed'), $row('failed')]], $sub)
    );
}
$t->check(
    'Reservations counts the rows and the enabled ones',
    3 === $card(['reservations' => [
        ['state' => 'applied', 'enabled' => true],
        ['state' => 'applied', 'enabled' => false],
        ['state' => 'applied', 'enabled' => true],
    ]], 'netreservations')['count']
    && [2] === $card(['reservations' => [
        ['state' => 'applied', 'enabled' => true],
        ['state' => 'applied', 'enabled' => false],
        ['state' => 'applied', 'enabled' => true],
    ]], 'netreservations')['detail']['params']
);
$range = ['rangeStart' => '10.0.0.10', 'rangeEnd' => '10.0.0.20'];
$scopes = ['scopes' => [
    ['state' => 'applied', 'kind' => 'relay'] + $range,
    ['state' => 'applied', 'kind' => 'direct'] + $range,
    ['state' => 'failed', 'kind' => 'relay'] + $range,
]];
$t->check(
    'Scopes counts every scope; Routing and Relay counts the relay scopes and never flags',
    3 === $card($scopes, 'netscopes')['count'] && [2, 1, 0] === $card($scopes, 'netscopes')['detail']['params']
    && 2 === $card($scopes, 'netrelay')['count'] && 'ok' === $level($scopes, 'netrelay')
);
// A site-only scope is stored as a pending relay scope with no range.
$sites = ['scopes' => [
    ['state' => 'pending', 'kind' => 'relay', 'rangeStart' => '', 'rangeEnd' => ''],
    ['state' => 'applied', 'kind' => 'relay'] + $range,
]];
$t->check(
    'a site-only scope counts on its own, is no relay scope and is never in progress',
    2 === $card($sites, 'netscopes')['count'] && [1, 0, 1] === $card($sites, 'netscopes')['detail']['params']
    && 'ok' === $level($sites, 'netscopes') && 1 === $card($sites, 'netrelay')['count']
);

// ---- DNS Records (#2267): the enabled records, by type ---------------------------------------
$dr = function ($type, $state, $enabled = true) {
    return ['type' => $type, 'state' => $state, 'enabled' => $enabled];
};
$t->check('DNS Records with no source says none', 'none' === $card([], 'netdnsrecords')['detail']['code'] && null === $card([], 'netdnsrecords')['count']);
$t->check(
    'DNS Records counts the enabled rows, and says how many are hosts, aliases and forwarders',
    4 === $card(['dnsRecords' => [
        $dr('host', 'applied'), $dr('host', 'applied'), $dr('cname', 'applied'), $dr('forward', 'applied'), $dr('host', 'applied', false),
    ]], 'netdnsrecords')['count']
    && [2, 1, 1] === $card(['dnsRecords' => [
        $dr('host', 'applied'), $dr('host', 'applied'), $dr('cname', 'applied'), $dr('forward', 'applied'), $dr('host', 'applied', false),
    ]], 'netdnsrecords')['detail']['params']
    && 'dnsrecords' === $card(['dnsRecords' => []], 'netdnsrecords')['detail']['code']
    && 0 === $card(['dnsRecords' => []], 'netdnsrecords')['count']
);
$t->check('DNS Records: applied rows do not flag', 'ok' === $level(['dnsRecords' => [$dr('host', 'applied')]], 'netdnsrecords'));
$t->check(
    'DNS Records: a pending row is info, with the count',
    'info' === $level(['dnsRecords' => [$dr('host', 'applied'), $dr('cname', 'pending')]], 'netdnsrecords')
    && ['code' => 'in_progress', 'count' => 1] === $reason(['dnsRecords' => [$dr('host', 'applied'), $dr('cname', 'pending')]], 'netdnsrecords')
);
$t->check(
    'DNS Records: failed is danger and beats pending',
    'danger' === $level(['dnsRecords' => [$dr('host', 'pending'), $dr('host', 'failed'), $dr('forward', 'failed')]], 'netdnsrecords')
    && ['code' => 'failed', 'count' => 2] === $reason(['dnsRecords' => [$dr('host', 'pending'), $dr('host', 'failed'), $dr('forward', 'failed')]], 'netdnsrecords')
);
$t->check(
    'DNS Records: a DISABLED row never flags, whatever its state (the daemon does not write it)',
    'ok' === $level(['dnsRecords' => [$dr('host', 'failed', false), $dr('host', 'pending', false)]], 'netdnsrecords')
);

// ---- PXE Health: the local checks only ----------------------------------------------------------
$pxe = function ($pass, $warn, $fail) {
    return ['pxe' => ['pass' => $pass, 'warn' => $warn, 'fail' => $fail, 'unknown' => 3,
        'notchecked' => 2, 'worst' => 'unknown']];
};
$t->check(
    'PXE Health has no count, and says passed, warnings and failed',
    null === $card($pxe(9, 1, 2), 'netpxe')['count']
    && 'pxe' === $card($pxe(9, 1, 2), 'netpxe')['detail']['code']
    && [9, 1, 2] === $card($pxe(9, 1, 2), 'netpxe')['detail']['params']
);
$t->check('PXE Health with all passed does not flag', 'ok' === $level($pxe(12, 0, 0), 'netpxe'));
$t->check(
    'PXE Health with a warning is warn, and the reason carries the count',
    'warn' === $level($pxe(9, 2, 0), 'netpxe')
    && ['code' => 'warnings', 'count' => 2] === $reason($pxe(9, 2, 0), 'netpxe')
);
$t->check(
    'PXE Health with a failure is danger and beats a warning',
    'danger' === $level($pxe(9, 2, 1), 'netpxe')
    && ['code' => 'failed', 'count' => 1] === $reason($pxe(9, 2, 1), 'netpxe')
);
$t->check(
    'PXE Health with unknown rows and no warning or failure does not flag',
    'ok' === $level($pxe(5, 0, 0), 'netpxe')
);
$t->check(
    'no PXE input gives a none card',
    'none' === $card([], 'netpxe')['detail']['code'] && null === $card([], 'netpxe')['reason']
);

// ---- VLANs: failed, then awaiting, then in flight ---------------------------------------------
$v = function (array $states) {
    // Oldest first: each row is created a second after the one before.
    $rows = [];
    foreach (array_values($states) as $i => $s) {
        $rows[] = [
            'id' => $i + 1, 'state' => $s, 'action' => 'add',
            'createdAt' => sprintf('2026-01-01 00:00:%02d', $i),
            'updatedAt' => null,
        ];
    }
    return ['vlans' => $rows];
};
$t->check('a confirmed VLAN does not flag', 'ok' === $level($v(['confirmed']), 'netvlans'));
$t->check(
    'an applying VLAN is info',
    'info' === $level($v(['confirmed', 'applying']), 'netvlans')
    && ['code' => 'in_progress', 'count' => 1] === $reason($v(['confirmed', 'applying']), 'netvlans')
);
$t->check(
    'a VLAN that waits for confirmation is warn and beats in flight',
    'warn' === $level($v(['applying', 'awaiting']), 'netvlans')
    && ['code' => 'awaiting', 'count' => 1] === $reason($v(['applying', 'awaiting']), 'netvlans')
);
$t->check(
    'a VLAN whose newest row failed is danger and beats awaiting',
    'danger' === $level($v(['applying', 'awaiting', 'failed']), 'netvlans')
    && ['code' => 'failed', 'count' => 1] === $reason($v(['applying', 'awaiting', 'failed']), 'netvlans')
);
$t->check(
    'an old failed row followed by a newer confirmed row does not flag',
    'ok' === $level($v(['failed', 'confirmed']), 'netvlans')
);
$t->check(
    'an old failed row does not hide a newer row that waits for confirmation',
    'warn' === $level($v(['failed', 'awaiting']), 'netvlans')
);
$t->check('a rolled back newest row does not flag', 'ok' === $level($v(['confirmed', 'rolledback']), 'netvlans'));
$failedFirst = $v(['failed', 'confirmed']);
$failedFirst['vlans'][0]['updatedAt'] = '2026-02-01 00:00:00';
$t->check(
    'the newest row is by updatedAt, falling back to createdAt',
    'danger' === $level($failedFirst, 'netvlans')
);
$tie = $v(['confirmed', 'failed']);
$tie['vlans'][1]['createdAt'] = $tie['vlans'][0]['createdAt'];
$t->check('a tie in time goes to the higher id', 'danger' === $level($tie, 'netvlans'));
$t->check(
    'unreadable VLANs give a none card, not zero, and unreadable wins over rows',
    'none' === $card(['vlansUnreadable' => true], 'netvlans')['detail']['code']
    && null === $card(['vlansUnreadable' => true], 'netvlans')['count']
    && 'ok' === $level(['vlansUnreadable' => true, 'vlans' => null], 'netvlans')
    && null === $card(['vlansUnreadable' => true], 'netvlans')['reason']
);
$t->check(
    'a confirmed row with a remove request is in flight',
    'info' === $level(['vlans' => [['state' => 'confirmed', 'action' => 'remove']]], 'netvlans')
);
$t->check(
    'the VLAN count leaves out the finished rows',
    1 === $card($v(['confirmed', 'removed', 'failed', 'rolledback']), 'netvlans')['count']
);

// ---- DNS Names and Settings ---------------------------------------------------------------------
foreach (
    [
        'netdns' => ['names' => 2, 'namesLatest' => '%s'],
        'netsettings' => ['settingsLatest' => '%s'],
    ] as $sub => $base
) {
    $with = function ($state) use ($base) {
        return array_map(function ($v) use ($state) {
            return '%s' === $v ? $state : $v;
        }, $base);
    };
    $t->check("$sub: no request does not flag", 'ok' === $level($with(''), $sub));
    $t->check("$sub: an applied request does not flag", 'ok' === $level($with('applied'), $sub));
    $t->check(
        "$sub: pending and applying are info",
        'info' === $level($with('pending'), $sub) && 'info' === $level($with('applying'), $sub)
    );
    $t->check(
        "$sub: failed is danger",
        'danger' === $level($with('failed'), $sub)
        && ['code' => 'failed', 'count' => 1] === $reason($with('failed'), $sub)
    );
}
$t->check(
    'DNS Names counts the names; Settings has no count',
    2 === $card(['names' => 2, 'namesLatest' => ''], 'netdns')['count']
    && null === $card(['settingsLatest' => ''], 'netsettings')['count']
);

// ---- the wiring: permission, redirect, menus, page ----------------------------------------------
$t->check(
    'a GET of netoverview resolves to settings.view, like the other pages',
    'settings.view' === Authorization::resolvePagePermission('network', 'netoverview', false)
);
$web = dirname(__DIR__) . '/packages/web/src/';
$page = (string)file_get_contents($web . 'Pages/NetworkManagement.php');
$t->check(
    'index() redirects to netoverview and the page has the method',
    false !== strpos($page, "self::redirect('?node=network&sub=netoverview');")
    && 1 === preg_match('/public\s+function\s+netoverview\(\)/', $page)
);
$t->check(
    'the VLANs card is read only for network.vlan',
    false !== strpos($page, "if (Authorization::can('network.vlan')) {")
);

// ---- the two code sets: what the class emits, what the page can say ------------------------------
// The class returns codes and the page turns them into sentences. A code with
// no case would print the fallback text, so each code must have its case.
$classSrc = (string)file_get_contents($web . 'Net/NetworkOverview.php');
preg_match_all("/_card\(\s*'(\w+)',[^,]+,\s*'(\w+)'/s", $classSrc, $cardCalls);
preg_match_all("/_flag\(\s*'\w+',\s*'(\w+)'/", $classSrc, $flagCalls);
$subsEmitted = array_unique($cardCalls[1]);
$detailsEmitted = array_unique($cardCalls[2]);
$reasonsEmitted = array_unique($flagCalls[1]);
$caseOf = function ($method) use ($page) {
    $from = strpos($page, 'function ' . $method . '(');
    $to = false === $from ? false : strpos($page, "\n    /**", $from);
    if (false === $from || false === $to) {
        return [];
    }
    preg_match_all("/case '(\w+)':/", substr($page, $from, $to - $from), $m);
    return $m[1];
};
// Every call must match a regex. A call the regex cannot read, such as a
// count with a comma in it, would otherwise drop its codes from the checks.
$t->check(
    'the regexes read every _card() and _flag() call in the class',
    count($cardCalls[0]) === substr_count($classSrc, 'self::_card(')
    && count($flagCalls[0]) === substr_count($classSrc, 'self::_flag(')
);
$t->check(
    'the extraction found the codes (a broken regex would pass every check below)',
    11 === count($subsEmitted) && count($detailsEmitted) >= 12 && count($reasonsEmitted) >= 5
    && [] !== $caseOf('_overviewDetail') && [] !== $caseOf('_overviewReason')
);
// 'none' is the fallback of _overviewDetail(), and has no case on purpose.
$noDetail = array_diff($detailsEmitted, ['none'], $caseOf('_overviewDetail'));
$t->check(
    // FogChecks::check() takes two arguments, so the missing codes go in the
    // label to show on a failure.
    'every detail code the class emits has a case in _overviewDetail() '
    . 'missing: [' . implode(',', $noDetail) . ']',
    [] === $noDetail
);
$noReason = array_diff($reasonsEmitted, $caseOf('_overviewReason'));
$t->check(
    'every reason code the class emits has a case in _overviewReason() '
    . 'missing: [' . implode(',', $noReason) . ']',
    [] === $noReason
);
$from = strpos($page, 'function _overviewCard(');
$cardSrc = substr($page, (int)$from, (int)strpos($page, '$colors = [', (int)$from) - (int)$from);
$noLabel = array_filter(
    $subsEmitted,
    function ($sub) use ($cardSrc) {
        return false === strpos($cardSrc, "'$sub' => [_(");
    }
);
$t->check(
    'every card sub has a label and icon in _overviewCard() '
    . 'missing: [' . implode(',', $noLabel) . ']',
    [] === $noLabel
);

foreach (['Base/FOGPage.php', 'Hooks/SubMenuData.php'] as $file) {
    $t->check(
        "$file lists Overview first in the network menu",
        1 === preg_match(
            "/'netoverview' => _\('Overview'\),\s*'netservices' => _\('Services'\)/",
            (string)file_get_contents($web . $file)
        )
    );
}

$t->finish();
