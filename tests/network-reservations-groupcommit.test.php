<?php
/**
 * "Reserve a group", driven through the real page code.
 *
 * #2267 slice 4. tests/network-reservations-groupwiring.test.php reads the
 * source. This test runs it: the gate and the loader of the plan
 * (_reservationGroupLoad()), and the commit loop (_reservationGroupCommit()),
 * on a fake database and a fake reservation manager. Only the outside world
 * is faked: the database answers, the response writer throws instead of
 * exiting, and the manager records what it is told to add.
 *
 *   A  no query is issued for a user who lacks settings.edit or group.view
 *   B  a group that does not exist stops the load before any host is read
 *   C  a pending MAC is not read as the host's MAC
 *   D  the commit: a conflict row that shares a MAC does not hide the add
 *      row, a forged MAC is not added, the stored address is the lease the
 *      preview showed and an ISC in-pool lease is never stored, and skipped
 *      is every posted MAC that was not added (no longer "add", another
 *      address than the preview showed, refused now, or no row any more)
 *
 * Usage: php tests/network-reservations-groupcommit.test.php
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

use FOG\Items\User;
use FOG\Managers\NetworkReservationManager;
use FOG\Net\NetworkReservations;
use FOG\Net\NetworkServices;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-reservations-groupcommit');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$user = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
$grant = function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
};

/** The response writer, as an exception: the real one exits. */
class GroupExit extends \RuntimeException
{
    public $payload = [];
}
/** The page, with its response writer replaced. */
class GroupPage extends NetworkManagement
{
    protected function _jsonExit($code, array $payload)
    {
        $e = new GroupExit('exit ' . $code, $code);
        $e->payload = $payload;
        throw $e;
    }
}
/** A reservation manager with no database: it holds rows in memory. */
class GroupManagerDouble extends NetworkReservationManager
{
    public $rows = [];
    public $added = [];
    public $refuse = [];
    public function all()
    {
        return $this->rows;
    }
    public function add(array $values, $hostID, $userId, $now = null)
    {
        if (isset($this->refuse[$values['client']])) {
            // The shape of the driver's refusal: SQLSTATE 23000, code 1062.
            $e = new \PDOException('Duplicate entry');
            $e->errorInfo = ['23000', 1062, "Duplicate entry for key 'nrClient'"];
            throw $e;
        }
        $this->added[] = $values;
        $this->rows[] = $values;
        return count($this->added);
    }
}
$page = (new \ReflectionClass(GroupPage::class))->newInstanceWithoutConstructor();
$call = function ($method, array $args) use ($page) {
    $m = new \ReflectionMethod(NetworkManagement::class, $method);
    $m->setAccessible(true);
    return $m->invokeArgs($page, $args);
};
$manager = function () {
    return (new \ReflectionClass(GroupManagerDouble::class))->newInstanceWithoutConstructor();
};
$ns = (new \ReflectionClass(NetworkServices::class))->newInstanceWithoutConstructor();
$config = [
    'NET_interface' => 'eth0',
    'NET_fog_server_ip' => '192.0.2.10',
    'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes',
    'DHCP_engine' => 'dnsmasq',
    'DHCP_proxy' => '',
    'DHCP_router' => '192.0.2.1',
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200',
];
/**
 * Runs the loader and returns the exit it ended in, or null.
 *
 * @return GroupExit|null
 */
$load = function () use ($call, $ns, $config, $manager) {
    try {
        $call('_reservationGroupLoad', [$ns, $config, $manager(), 'title']);
    } catch (GroupExit $e) {
        return $e;
    }
    return null;
};
/** The reads of a group, a host, a MAC, a lease or a reservation in the log. */
$reads = function ($pattern = '/groups|groupMembers|hosts|hostMAC|networkLeases|networkReservations/') use ($db) {
    return array_values(array_filter($db->log, function ($sql) use ($pattern) {
        return 1 === preg_match($pattern, $sql);
    }));
};

// ---- A: the gate ----------------------------------------------------------
$_POST = ['group' => '5'];
foreach ([
    'no group.view' => ['settings.edit'],
    'no settings.edit' => ['group.view'],
    'neither' => [],
] as $label => $perms) {
    $grant($perms);
    $db->log = [];
    $exit = $load();
    $t->check(
        "$label: the load ends in 403",
        null !== $exit && 403 === $exit->getCode()
    );
    $t->check(
        "$label: no group, host, MAC, lease or reservation query was issued",
        [] === $reads()
    );
}

// ---- B: an unknown group ----------------------------------------------------
$grant(['settings.edit', 'group.view']);
$db->log = [];
$db->responder = function ($sql) {
    return null;
};
$exit = $load();
$t->check('a group the lookup does not find ends in 404', null !== $exit && 404 === $exit->getCode());
$t->check(
    'and no member, host or MAC was read after it',
    [] === $reads('/groupMembers|hostMAC/')
);

// ---- C: the loader's reads --------------------------------------------------
$m1 = 'aa:bb:cc:dd:ee:01';
$m2 = 'aa:bb:cc:dd:ee:02';
$m3 = 'aa:bb:cc:dd:ee:03';
$db->responder = function ($sql) use ($m1, $m2, $m3) {
    if (false !== strpos($sql, 'FROM `groups`')) {
        return [['groupID' => 5, 'groupName' => 'g']];
    }
    if (false !== strpos($sql, 'FROM `groupMembers`')) {
        return [['gmHostID' => 7], ['gmHostID' => 8]];
    }
    if (false !== strpos($sql, 'AS `id`')) {
        return [['id' => 7], ['id' => 8]];
    }
    if (false !== strpos($sql, 'FROM `hosts`')) {
        return [['hostID' => 7, 'hostName' => 'pc-a'], ['hostID' => 8, 'hostName' => 'pc-b']];
    }
    if (false !== strpos($sql, 'FROM `hostMAC`')) {
        return [
            ['hmHostID' => 7, 'hmMAC' => strtoupper($m1), 'hmPending' => 0],
            ['hmHostID' => 7, 'hmMAC' => $m2, 'hmPending' => 1],
            ['hmHostID' => 8, 'hmMAC' => $m3, 'hmPending' => 0],
        ];
    }
    return null;
};
// Prepared reads (scopes, leases, current lease addresses) answer no row.
$db->link()->rowFactory = function ($columns, $n) {
    return null;
};
$db->log = [];
$loaded = $call('_reservationGroupLoad', [$ns, $config, $manager(), 'title']);
$t->check(
    'the loader reads the group, then its members, hosts and MACs',
    4 <= count($reads())
);
$t->check(
    'a pending MAC is left out, and the others are in the plan in canonical form',
    [$m1, $m3] === array_column($loaded['plan'], 'mac')
);

// ---- D: the commit loop ---------------------------------------------------
$audits = new \ArrayObject();
$audit = function ($type, $id, $text) use ($audits) {
    $audits->append([$type, $text]);
};
$host = function ($id, $name, array $macs) {
    return ['id' => $id, 'name' => $name, 'macs' => $macs];
};
$lease = function ($mac, $address) {
    return ['family' => 'v4', 'mac' => $mac, 'address' => $address];
};
/**
 * The real plan, then the real commit loop, on a fresh manager.
 *
 * $posted lists the MACs the browser posts. Each is posted with the address
 * the preview showed, as the script does: the preview is the plan of
 * $previewStored (the stored rows when the user previewed), and the commit
 * plans again from $stored (the rows at commit time). A posted MAC that was
 * not an "add" row of the preview is posted with ''.
 *
 * @return array [added, skipped, the manager, the commit plan]
 */
$commit = function (array $hosts, array $leases, array $posted, ?array $cfg = null, array $stored = [], $mgr = null, ?array $previewStored = null) use ($call, $config, $manager, $audit) {
    $cfg = $cfg ?? $config;
    $mgr = $mgr ?? $manager();
    $mgr->rows = $stored;
    $want = array_fill_keys($posted, '');
    $preview = NetworkReservations::groupPlan($hosts, $leases, $previewStored ?? $stored, $cfg, [], []);
    foreach (array_reverse($preview) as $row) {
        if ('add' === $row['verdict'] && isset($want[$row['mac']])) {
            $want[$row['mac']] = $row['address'];
        }
    }
    $plan = NetworkReservations::groupPlan($hosts, $leases, $stored, $cfg, [], []);
    list($added, $skipped) = $call(
        '_reservationGroupCommit',
        [$plan, $want, $cfg, [], [], $mgr, 1, $audit]
    );
    return [$added, $skipped, $mgr, $plan];
};

// A conflict row that shares the MAC sorts first: a_b is not a host name.
list($added, $skipped, $mgr, $plan) = $commit(
    [$host(1, 'a_b', [$m1]), $host(2, 'ab', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [$m1]
);
$t->check(
    'the plan is [conflict, add] for a MAC two hosts share',
    ['conflict', 'add'] === array_column($plan, 'verdict')
);
$t->check(
    'a conflict row that shares the MAC does not use it up: the add row below it is committed',
    1 === $added && 0 === $skipped && 1 === count($mgr->added) && 'ab' === $mgr->added[0]['hostname']
);

// A forged MAC, and a MAC that is in the plan but was not posted.
list($added, $skipped, $mgr) = $commit(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.51')],
    [$m1, 'de:ad:be:ef:00:01']
);
$t->check(
    'a forged MAC is not added, only counted as skipped, and a MAC that was not posted is not added',
    1 === $added && 1 === $skipped && [$m1] === array_column($mgr->added, 'client')
);
list($added, $skipped, $mgr) = $commit(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2]), $host(3, 'pc-c', [$m3])],
    [$lease($m2, '192.0.2.51')],
    [$m1, $m2, $m3],
    null,
    [['family' => 'v4', 'client' => $m3, 'address' => '192.0.2.77']]
);
$t->check(
    'a posted MAC whose row is not "add" (no lease, or already reserved) is not added, and is counted as skipped',
    1 === $added && 2 === $skipped && [$m2] === array_column($mgr->added, 'client')
);

// The real order: preview, then another user reserves the address, then
// commit. The commit plans again, so the row comes back as a conflict.
list($added, $skipped, $mgr) = $commit(
    [$host(1, 'pc-a', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [$m1],
    null,
    [['family' => 'v4', 'client' => $m2, 'address' => '192.0.2.50']],
    null,
    []
);
$t->check(
    'a row previewed as "add" whose address was reserved before the commit is skipped and counted',
    0 === $added && 1 === $skipped && [] === $mgr->added
);

// Skipped: a previewed "add" row that now fails the unique key.
$mgr = $manager();
$mgr->refuse = [$m2 => true];
list($added, $skipped, $mgr) = $commit(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.51')],
    [$m1, $m2],
    null,
    [],
    $mgr
);
$t->check(
    'an add row that hits the unique key is skipped and counted',
    1 === $added && 1 === $skipped && [$m1] === array_column($mgr->added, 'client')
);

// ISC: a lease inside the pool is a conflict, so nothing is stored for it,
// at that address or any other. Posted anyway, it is only a skip.
$isc = ['DHCP_engine' => 'isc'] + $config;
list($added, $skipped, $mgr) = $commit(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.150'), $lease($m2, '192.0.2.151')],
    [$m1, $m2],
    $isc
);
$t->check(
    'on ISC a host whose lease is inside the pool is never reserved, and so never moved',
    0 === $added && 2 === $skipped && [] === $mgr->added
);

// The stored address is the address the preview showed: the lease.
$audits->exchangeArray([]);
list($added, $skipped, $mgr, $plan) = $commit(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.51')],
    [$m1, $m2]
);
$stored = array_column($mgr->added, 'address');
$t->check(
    'the commit stores each host at its current lease address',
    2 === $added && ['192.0.2.50', '192.0.2.51'] === $stored
);

// The real order: preview, then the host's lease moves, then commit. The
// commit would store an address the user never saw, so the row is skipped.
$preview = NetworkReservations::groupPlan([$host(1, 'pc-a', [$m1])], [$lease($m1, '192.0.2.50')], [], $config, [], []);
$mgr2 = $manager();
$mgr2->rows = [];
list($added2, $skipped2) = $call(
    '_reservationGroupCommit',
    [
        NetworkReservations::groupPlan([$host(1, 'pc-a', [$m1])], [$lease($m1, '192.0.2.60')], [], $config, [], []),
        [$m1 => $preview[0]['address']],
        $config, [], [], $mgr2, 1, $audit
    ]
);
$t->check(
    'a row whose address changed after the preview is skipped and counted, not stored at an address the user did not see',
    '192.0.2.50' === $preview[0]['address'] && 0 === $added2 && 1 === $skipped2 && [] === $mgr2->added
);
$t->check(
    'each added row writes one netreservation.added audit row with the stored address',
    [['netreservation.added', true], ['netreservation.added', true]] === array_map(
        function ($i, $a) use ($stored) {
            return [$a[0], false !== strpos($a[1], $stored[$i])];
        },
        [0, 1],
        $audits->getArrayCopy()
    )
);

// Skipped: validate() refuses at commit time, because a row appeared.
$mgr = $manager();
$mgr->rows = [];
$plan = NetworkReservations::groupPlan(
    [$host(1, 'pc-a', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [],
    $config,
    [],
    []
);
$mgr->rows = [['family' => 'v4', 'client' => $m2, 'address' => '192.0.2.50']];
list($added, $skipped) = $call(
    '_reservationGroupCommit',
    [$plan, [$m1 => '192.0.2.50'], $config, [], [], $mgr, 1, $audit]
);
$t->check(
    'an add row that validate() now refuses (the address was taken after the preview) is skipped and counted',
    0 === $added && 1 === $skipped && [] === $mgr->added
);

$t->finish();
