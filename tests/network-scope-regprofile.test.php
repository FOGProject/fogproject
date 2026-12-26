<?php
/**
 * A DHCP scope names a registration profile (#2313).
 *
 * An unregistered client on a scope's network registers with the profile the
 * scope names, and a profile that any scope names is for the clients of those
 * scopes only. What this pins:
 *
 *   A  NetworkScopes::scopeForAddress(): inside, outside, the edge of the
 *      prefix, an IPv4-mapped IPv6 address, a plain IPv6 address, garbage,
 *      and a disabled scope (it counts)
 *   B  NetworkScopes::profileAllowed(): an unnamed profile is open, a named
 *      one is for its scopes
 *   C  NetworkScopes::regProfile(): none, 0, an existing id, a missing id
 *   D  Registration::_quickRegAuto(): no slug in a scope uses the scope's
 *      profile; a slug from outside the scopes that name it is refused; an
 *      unbound slug is allowed from anywhere; a disabled scope profile falls
 *      back to the global settings
 *   E  IpxeBootMenu::_visibleMenus(): the entry of a bound profile is hidden
 *      from a client outside its scopes and shown to one inside
 *   F  the root daemon's file text ignores the column
 *
 * DB-free: the harness's fake connection answers the three tables.
 *
 * Usage: php tests/network-scope-regprofile.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\NetworkScopes as N;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-scope-regprofile');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// ---- A: the matcher -------------------------------------------------------
$rows = [
    ['network' => '10.9.8.0', 'prefix' => 24, 'regProfileID' => 7],
    ['network' => '172.16.4.0', 'prefix' => 22, 'regProfileID' => 8],
];
$hit = function ($ip) use ($rows) {
    $row = N::scopeForAddress($ip, $rows);
    return null === $row ? null : $row['network'];
};
$t->check('an address inside a scope finds it', '10.9.8.0' === $hit('10.9.8.77'));
$t->check('the first address of the prefix is inside', '10.9.8.0' === $hit('10.9.8.0'));
$t->check('the last address of the prefix is inside', '10.9.8.0' === $hit('10.9.8.255'));
$t->check('one address before the prefix is outside', null === $hit('10.9.7.255'));
$t->check('one address after the prefix is outside', null === $hit('10.9.9.0'));
$t->check('a /22 holds its third block', '172.16.4.0' === $hit('172.16.7.9'));
$t->check('a /22 does not hold the next block', null === $hit('172.16.8.1'));
$t->check('an IPv4-mapped IPv6 address is the IPv4 address', '10.9.8.0' === $hit('::ffff:10.9.8.5'));
$t->check('an IPv4-mapped address outside is outside', null === $hit('::ffff:10.9.9.5'));
$t->check('a plain IPv6 address is in no scope', null === $hit('2001:db8::1'));
$t->check('IPv6 loopback is in no scope', null === $hit('::1'));
foreach (['', 'garbage', '10.9.8', '10.9.8.256', '10.9.8.5/24', ' 10.9.8.5'] as $bad) {
    $t->check('garbage ' . json_encode($bad) . ' is in no scope', null === $hit($bad));
}
$t->check('no scopes, no match', null === N::scopeForAddress('10.9.8.5', []));
$t->check(
    'a row with a bad prefix is skipped, not matched',
    null === N::scopeForAddress('10.9.8.5', [['network' => '10.9.8.0', 'prefix' => 0]])
);

// ---- B: whether a profile may be used from an address --------------------
$t->check('an unnamed profile is open from anywhere', N::profileAllowed(9, '203.0.113.5', $rows));
$t->check('a named profile is open inside its scope', N::profileAllowed(7, '10.9.8.5', $rows));
$t->check('a named profile is closed outside its scopes', !N::profileAllowed(7, '203.0.113.5', $rows));
$t->check('a named profile is closed inside ANOTHER scope', !N::profileAllowed(7, '172.16.4.5', $rows));
$t->check('a named profile is closed to IPv6', !N::profileAllowed(7, '2001:db8::1', $rows));
$t->check('a named profile is closed to garbage', !N::profileAllowed(7, 'garbage', $rows));
// IPv6 scopes (#2313): a /64, matched by an IPv6 address and never by IPv4.
$rows6 = array_merge($rows, [
    ['network' => '2001:db8:50::', 'prefix' => 64, 'regProfileID' => 11, 'family' => 'v6'],
    ['network' => '2001:db8:51::', 'prefix' => 64, 'regProfileID' => 12, 'family' => 'v6'],
]);
$hit6 = function ($ip) use ($rows6) {
    $row = N::scopeForAddress($ip, $rows6);
    return null === $row ? null : $row['network'];
};
$t->check('an IPv6 address inside an IPv6 scope finds it', '2001:db8:50::' === $hit6('2001:db8:50::77'));
$t->check('the second IPv6 scope is found by its own address', '2001:db8:51::' === $hit6('2001:DB8:51:0:0:0:0:9'));
$t->check('the last address of the /64 is inside', '2001:db8:50::' === $hit6('2001:db8:50:0:ffff:ffff:ffff:ffff'));
$t->check('the next /64 is outside', null === $hit6('2001:db8:52::1'));
$t->check('one /64 before is outside', null === $hit6('2001:db8:4f:ffff::1'));
$t->check('an IPv6 address in no scope stays outside', null === $hit6('2001:db8::1'));
$t->check('IPv4 still finds the IPv4 scope with IPv6 rows in the list', '10.9.8.0' === $hit6('10.9.8.5'));
$t->check('an IPv4 address never matches an IPv6 scope', null === $hit6('50.1.13.184'));
$t->check('an IPv4-mapped address is IPv4, not the IPv6 scope', null === $hit6('::ffff:20.1.13.184') && '10.9.8.0' === $hit6('::ffff:10.9.8.5'));
$t->check('IPv6 with a zone is no address', null === $hit6('fe80::1%eth0'));
$t->check('an IPv6 row whose prefix is not 64 is skipped', null === N::scopeForAddress('2001:db8:50::1', [['network' => '2001:db8:50::', 'prefix' => 48]]));
$t->check('an IPv6 row with an IPv4 network text is skipped', null === N::scopeForAddress('2001:db8:50::1', [['network' => '10.0.0.0', 'prefix' => 64]]));
$t->check('a profile named by an IPv6 scope is open inside it', N::profileAllowed(11, '2001:db8:50::5', $rows6));
$t->check('...closed inside the other IPv6 scope', !N::profileAllowed(11, '2001:db8:51::5', $rows6));
$t->check('...closed to IPv4 and to an IPv6 address in no scope', !N::profileAllowed(11, '10.9.8.5', $rows6) && !N::profileAllowed(11, '2001:db8::5', $rows6));
$t->check('a profile named by an IPv4 scope is closed to the IPv6 scope', !N::profileAllowed(7, '2001:db8:50::5', $rows6));
$two = array_merge($rows, [['network' => '192.0.2.0', 'prefix' => 24, 'regProfileID' => 7]]);
$t->check(
    'one profile in two scopes is open in both',
    N::profileAllowed(7, '192.0.2.9', $two) && N::profileAllowed(7, '10.9.8.9', $two)
);

// ---- C: the profile id of a scope ---------------------------------------
$existing = [7, 8, 9];
$id = function ($v) use ($existing) {
    return N::regProfile($v, $existing);
};
foreach ([null, '', '0'] as $none) {
    $r = $id($none);
    $t->check('no profile ' . json_encode($none) . ' is stored as NULL', null === $r['id'] && '' === $r['error']);
}
$t->check('an existing id is kept as an int', 8 === $id('8')['id'] && '' === $id('8')['error']);
$t->check('the last existing id is kept', 9 === $id('9')['id']);
$t->check('an int is not posted text, so it is refused', 'invalid' === $id(9)['error']);
$t->check('a missing id is refused', 'invalid' === $id('99')['error'] && null === $id('99')['id']);
foreach (['abc', '-1', '7.5', '07', '7 or 1', [7], '99999999999'] as $bad) {
    $t->check('the id ' . json_encode($bad) . ' is refused', 'invalid' === $id($bad)['error']);
}

// ---- the fake world for D and E ------------------------------------------
$world = new class {
    /** @var array id => profile row */
    public $profiles = [];
    /** @var array the networkScopes rows, in table shape */
    public $scopes = [];
    /** @var array pxeID => pxeMenu row */
    public $menu = [];
    /** @var string[] every claiming UPDATE */
    public $claims = [];
    /** @var int what LAST_INSERT_ID() answers */
    public $lastId = 0;
};
$profile = function ($id, $slug, $enabled, $menuID) {
    return [
        'rpID' => $id, 'rpName' => 'P ' . $slug, 'rpSlug' => $slug,
        'rpMask' => strtoupper($slug) . '-***', 'rpImageID' => 3,
        'rpDeploy' => 1, 'rpProductKey' => 0, 'rpEnabled' => $enabled,
        'rpNextNumber' => 1, 'rpDesc' => '',
        'rpCreatedTime' => '2026-01-01 00:00:00', 'rpCreatedBy' => 'test',
        'rpManageMenu' => 1, 'rpMenuID' => $menuID
    ];
};
$scopeRow = function ($id, $network, $prefix, $profileID, $enabled = 1) {
    return [
        'nsID' => $id, 'nsName' => 'S' . $id, 'nsDescription' => '',
        'nsVLAN' => null, 'nsKind' => 'relay', 'nsInterface' => '',
        'nsNetwork' => $network, 'nsPrefix' => $prefix,
        'nsRangeStart' => '', 'nsRangeEnd' => '', 'nsRouter' => '',
        'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => $enabled,
        'nsState' => 'applied', 'nsMessage' => '', 'nsUpdatedAt' => null,
        'nsRegProfileID' => $profileID
    ];
};
$world->profiles = [
    7 => $profile(7, 'lab-a', 1, 20),
    8 => $profile(8, 'lab-off', 0, 21),
    9 => $profile(9, 'lab-free', 1, 22),
];
// Scope 1 holds lab-a, scope 2 holds the disabled lab-off. The second scope
// is itself disabled: a disabled scope still counts.
$world->scopes = [
    $scopeRow(1, '10.9.8.0', 24, 7),
    $scopeRow(2, '10.9.9.0', 24, 8, 0),
    $scopeRow(3, '10.9.10.0', 24, null),
];
$menuRow = function ($id, $name) {
    return [
        'pxeID' => $id, 'pxeName' => $name, 'pxeDesc' => '',
        'pxeParams' => '', 'pxeRegOnly' => 0, 'pxeArgs' => 'mode=autoreg',
        'pxeDefault' => 0, 'pxeHotKeyEnable' => 0, 'pxeKeySequence' => '',
        'pxeOrder' => $id, 'pxeSubmenu' => 0, 'pxeParentID' => null
    ];
};
$world->menu = [
    5 => $menuRow(5, 'fog.reg'),
    20 => $menuRow(20, 'fog.reg.lab-a'),
    21 => $menuRow(21, 'fog.reg.lab-off'),
    22 => $menuRow(22, 'fog.reg.lab-free'),
];

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    if (false !== strpos($sql, 'UPDATE `regProfiles`')) {
        $world->claims[] = $sql;
        $world->lastId = 1;
        $db->affected = 1;
        return [];
    }
    if (false !== strpos($sql, 'SELECT LAST_INSERT_ID()')) {
        return [['claimed' => (string) $world->lastId]];
    }
    if (false !== strpos($sql, 'COUNT(') && false !== strpos($sql, '`hosts`')) {
        return [];
    }
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        $rows = $world->scopes;
        if (false !== strpos($sql, '`nsRegProfileID` IS NOT NULL')) {
            $rows = array_values(array_filter($rows, function ($r) {
                return null !== $r['nsRegProfileID'];
            }));
        }
        return $rows;
    }
    if (false !== strpos($sql, 'SELECT `rpID`,`rpMenuID` FROM `regProfiles`')) {
        $out = [];
        foreach ($world->profiles as $p) {
            if (null !== $p['rpMenuID']
                && 1 === preg_match('/[( ,]' . $p['rpID'] . '[,)]/', $sql)
            ) {
                $out[] = ['rpID' => $p['rpID'], 'rpMenuID' => $p['rpMenuID']];
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `regProfiles`')) {
        foreach ($world->profiles as $p) {
            // load() by slug or by id: one flat row.
            foreach ($params as $value) {
                if ((string) $value === (string) $p['rpSlug']
                    || (is_numeric($value) && (int) $value === (int) $p['rpID'])
                ) {
                    return $p;
                }
            }
        }
        return [];
    }
    if (false !== strpos($sql, 'FROM `pxeMenu`')) {
        return array_values($world->menu);
    }
    return null;
};

// ---- D: _quickRegAuto() ---------------------------------------------------
/**
 * Runs _quickRegAuto() for a slug from an address.
 *
 * It ends at a refusal, or goes on to claim the profile's counter and stops at
 * the host save, which needs a live request. So the observable parts are the
 * output and the counter claims.
 *
 * @return array [output, claims made]
 */
$auto = function ($slug, $remote) use ($world) {
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $remote);
    $_POST = ['regprofile' => $slug];
    $ref = new \ReflectionClass(FOG\Boot\Registration::class);
    $reg = $ref->newInstanceWithoutConstructor();
    $m = $ref->getMethod('_quickRegAuto');
    $m->setAccessible(true);
    $before = count($world->claims);
    $level = ob_get_level();
    ob_start();
    try {
        $m->invoke($reg);
    } catch (\Throwable $e) {
        // The host save needs a live request. The claim was made before it.
    }
    $out = '';
    while (ob_get_level() > $level) {
        $out .= ob_get_clean();
    }
    $_POST = [];
    return [$out, count($world->claims) - $before];
};
$refusal = 'is not available on this network';

list($out, $claims) = $auto('', '10.9.8.40');
$t->check('no slug in a scope: the scope profile is used (its counter is claimed)', $claims >= 1);
$t->check(
    'no slug in a scope: no refusal',
    false === strpos($out, 'does not exist') && false === strpos($out, $refusal)
);

list($out, $claims) = $auto('', '::ffff:10.9.8.40');
$t->check('no slug, IPv4-mapped address in a scope: the scope profile is used', $claims >= 1);

list($out, $claims) = $auto('', '203.0.113.5');
$t->check('no slug outside every scope: the global settings, no profile counter', 0 === $claims);

list($out, $claims) = $auto('', '10.9.10.5');
$t->check('no slug in a scope that names none: the global settings', 0 === $claims);

list($out, $claims) = $auto('', '10.9.9.5');
$t->check('no slug in a scope that names a DISABLED profile: the global settings', 0 === $claims);

list($out, $claims) = $auto('lab-a', '203.0.113.5');
$t->check(
    'a bound slug from outside its scopes is refused, with the slug named',
    false !== strpos($out, 'Registration profile "lab-a" ' . $refusal)
);
$t->check('a bound slug from outside its scopes claims no counter', 0 === $claims);

list($out, $claims) = $auto('lab-a', '10.9.10.5');
$t->check('a bound slug from ANOTHER scope is refused', false !== strpos($out, $refusal) && 0 === $claims);

list($out, $claims) = $auto('lab-a', '2001:db8::1');
$t->check('a bound slug from IPv6 is refused', false !== strpos($out, $refusal) && 0 === $claims);

list($out, $claims) = $auto('lab-a', '10.9.8.40');
$t->check(
    'a bound slug from inside its scope is not refused (its counter is claimed)',
    false === strpos($out, $refusal) && $claims >= 1
);

list($out, $claims) = $auto('lab-free', '203.0.113.5');
$t->check(
    'an unbound slug is allowed from anywhere (its counter is claimed)',
    false === strpos($out, $refusal) && $claims >= 1
);

list($out, $claims) = $auto('nope', '10.9.8.40');
$t->check('an unknown slug keeps its own refusal', false !== strpos($out, 'does not exist or is disabled'));

list($out, $claims) = $auto('lab-off', '10.9.9.5');
$t->check(
    'a disabled slug keeps its own refusal, even inside its scope',
    false !== strpos($out, 'does not exist or is disabled')
);

// ---- E: _visibleMenus() ----------------------------------------------------
/**
 * The names _visibleMenus() lists for a client at an address.
 *
 * @return string[]
 */
$listed = function ($remote) use ($db, $world) {
    // Route reads the menu through the raw handle, one row to a call.
    $ids = array_keys($world->menu);
    $db->link()->rowCount = count($ids);
    $db->link()->rowFactory = function ($columns, $n) use ($world, $ids) {
        return $world->menu[$ids[$n - 1]];
    };
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $remote);
    FogTestHarness::setStatic('FOGBase', 'Host', new FOG\Items\Host());
    $ref = new \ReflectionClass(FOG\Boot\IpxeBootMenu::class);
    $menu = $ref->newInstanceWithoutConstructor();
    $m = $ref->getMethod('_visibleMenus');
    $m->setAccessible(true);
    $names = [];
    foreach ($m->invoke($menu) as $Menu) {
        $names[] = $Menu->name;
    }
    return $names;
};
$inside = $listed('10.9.8.40');
$t->check('the menu lists fog.reg.lab-a to a client in its scope', in_array('fog.reg.lab-a', $inside, true));
$outside = $listed('203.0.113.5');
$t->check('the menu hides fog.reg.lab-a from a client outside its scopes', !in_array('fog.reg.lab-a', $outside, true));
$t->check(
    'the menu hides a DISABLED scope profile entry from a client outside its scope too',
    !in_array('fog.reg.lab-off', $outside, true)
);
$t->check(
    'the menu keeps fog.reg, which no profile owns, for every client',
    in_array('fog.reg', $outside, true) && in_array('fog.reg', $inside, true)
);
$t->check(
    'the menu keeps the entry of an unbound profile for every client',
    in_array('fog.reg.lab-free', $outside, true) && in_array('fog.reg.lab-free', $inside, true)
);
$t->check(
    'the menu hides fog.reg.lab-a from a client in ANOTHER scope',
    !in_array('fog.reg.lab-a', $listed('10.9.10.5'), true)
);
$t->check('the menu hides fog.reg.lab-a from an IPv6 client', !in_array('fog.reg.lab-a', $listed('2001:db8::1'), true));
// A site with no network (#3688). No writer binds a profile to one. If a row
// says so anyway, the profile is usable from nowhere, never from everywhere.
$world->scopes = [$scopeRow(1, null, null, 7)];
foreach (['10.9.8.40', '0.0.0.0', '::', '2001:db8::1'] as $from) {
    list($out, $claims) = $auto('lab-a', $from);
    $t->check("a profile bound to a site with no network is refused from $from", false !== strpos($out, $refusal) && 0 === $claims);
    list(, $claims) = $auto('', $from);
    $t->check("a site with no network never selects its profile from $from", 0 === $claims);
    $t->check("the menu hides the entry of that profile from $from", !in_array('fog.reg.lab-a', $listed($from), true));
}
$world->scopes = [];
$t->check(
    'with no scope naming a profile, the menu lists every entry',
    in_array('fog.reg.lab-a', $listed('203.0.113.5'), true)
);

// ---- F: the daemon's file ignores the column ---------------------------
$line = [
    'id' => 1, 'network' => '10.9.8.0', 'prefix' => 24,
    'rangeStart' => '10.9.8.10', 'rangeEnd' => '10.9.8.200',
    'router' => '10.9.8.1', 'dns' => '', 'leaseTime' => 3600, 'interface' => ''
];
$t->check(
    'render() writes the same text with or without a registration profile',
    N::render([$line]) === N::render([$line + ['regProfileID' => 7]])
);
$t->check(
    'FIELDS, which the daemon passes to validate(), does not name the column',
    [] === preg_grep('/^regProfileID$/', N::FIELDS)
);

$t->finish();
