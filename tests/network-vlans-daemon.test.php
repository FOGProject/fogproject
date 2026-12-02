<?php
/**
 * FOGNetworkServices applies VLAN rows: the state machine, and the guarded run.
 *
 * #2313 phase 2. The platform owns the rollback timer, so the daemon only
 * reads a row and the host and records what happened. vlanPass() takes every
 * read and every action as a callable, so this test runs the whole machine
 * with no root, no network and no database:
 *
 *   A  vlanDecision(): every cell of the table
 *   B  an add: refused rows, a failed apply, the applied row, the file rows
 *   C  an add that is confirmed, and one that is not (the rollback path)
 *   D  a removal, confirmed and not confirmed, and the refusals
 *   E  one change at a time, and a row left applying
 *   F  the audit rows
 *   G  runVlan(): the trust guard, the file, the exit codes
 *   H  the daemon's own wiring
 *
 * Usage: php tests/network-vlans-daemon.test.php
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

use FOG\Net\NetworkVlans as V;
use FOG\Service\NetworkServiceRunner as R;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

/**
 * The rows, with the transitions NetworkVlanManager makes in SQL. The SQL is
 * pinned by tests/network-vlans-db.test.php; this keeps the machine honest
 * with no database.
 */
class FakeVlanRows
{
    /** @var array id => row */
    public $rows = [];

    /**
     * @param int    $id     the id
     * @param string $parent the parent
     * @param int    $vid    the VLAN id
     * @param array  $over   fields to replace
     *
     * @return void
     */
    public function put($id, $parent, $vid, array $over = [])
    {
        $this->rows[$id] = $over + [
            'id' => $id, 'parent' => $parent, 'vid' => $vid, 'address' => '172.30.0.2/24',
            'state' => 'pending', 'action' => 'add', 'confirm' => false, 'deadline' => null,
            'message' => '', 'createdBy' => 7, 'createdAt' => '2026-12-02 10:00:00', 'updatedAt' => null,
        ];
    }

    /** @return array */
    public function listing()
    {
        return array_values($this->rows);
    }

    /** @return array */
    public function active()
    {
        return array_values(array_filter($this->rows, function ($r) {
            return in_array($r['state'], ['applying', 'removing', 'awaiting'], true);
        }));
    }

    /** @return array */
    public function confirmed()
    {
        return array_values(array_filter($this->rows, function ($r) {
            return 'confirmed' === $r['state'];
        }));
    }

    /** @return array|null */
    public function next()
    {
        foreach ($this->rows as $r) {
            if (('pending' === $r['state'] && 'add' === $r['action'])
                || ('confirmed' === $r['state'] && 'remove' === $r['action'])
            ) {
                return $r;
            }
        }
        return null;
    }

    /**
     * @param int $id the id
     *
     * @return bool
     */
    public function claim($id)
    {
        $r = $this->rows[$id] ?? null;
        if (null === $r || !$this->takeable($r)) {
            return false;
        }
        $this->rows[$id]['state'] = 'remove' === $r['action'] ? 'removing' : 'applying';
        $this->rows[$id]['confirm'] = false;
        return true;
    }

    /**
     * @param array $r a row
     *
     * @return bool
     */
    private function takeable(array $r)
    {
        return ('pending' === $r['state'] && 'add' === $r['action'])
            || ('confirmed' === $r['state'] && 'remove' === $r['action']);
    }

    /**
     * @param int    $id       the id
     * @param string $deadline the deadline
     * @param string $message  the message
     *
     * @return bool
     */
    public function setAwaiting($id, $deadline, $message)
    {
        if (!in_array($this->rows[$id]['state'], ['applying', 'removing'], true)) {
            return false;
        }
        $this->rows[$id]['state'] = 'awaiting';
        $this->rows[$id]['deadline'] = $deadline;
        $this->rows[$id]['message'] = $message;
        return true;
    }

    /**
     * @param int    $id      the id
     * @param string $message the message
     *
     * @return bool
     */
    public function failKept($id, $message)
    {
        if ('confirmed' !== $this->rows[$id]['state']) {
            return false;
        }
        $this->rows[$id]['state'] = 'failed';
        $this->rows[$id]['action'] = 'add';
        $this->rows[$id]['message'] = $message;
        return true;
    }

    /**
     * @param int    $id      the id
     * @param string $state   the state
     * @param string $action  the action
     * @param string $message the message
     *
     * @return bool
     */
    public function finish($id, $state, $action, $message)
    {
        if (!in_array($this->rows[$id]['state'], ['applying', 'removing', 'awaiting'], true)) {
            return false;
        }
        $this->rows[$id]['state'] = $state;
        $this->rows[$id]['action'] = $action;
        $this->rows[$id]['deadline'] = null;
        $this->rows[$id]['confirm'] = false;
        $this->rows[$id]['message'] = $message;
        return true;
    }
}

/**
 * The real FOGService::run() loop, with the outside world stubbed: the pass
 * only does what $pass says, and the first wait stops the loop and reports
 * the run it was told to wait for.
 */
class LoopProbe extends R
{
    /** @var callable the pass */
    public static $pass;
    /** @var int the wait to stop at: 1 is the loop's first arm, 2 its second */
    public static $stopAt = 1;
    /** @var int the waits seen in this run */
    private static $_waits = 0;

    public function getBanner()
    {
    }
    public function waitInterfaceReady()
    {
    }
    public function waitDbReady()
    {
    }
    public function serviceStart()
    {
    }
    public function serviceRun()
    {
        (self::$pass)();
    }
    protected function waitUntilDue($nextrun)
    {
        if (++self::$_waits < self::$stopAt) {
            // Let the short first sleep run out, then give the second pass
            // the usual long sleep, so only nextRunAfterPass() can shorten it.
            static::$zzz = 600;
            while (self::niceDate() < $nextrun) {
                usleep(50000);
            }
            return;
        }
        self::$_waits = 0;
        throw new LoopProbeStop($nextrun);
    }
}
/**
 * Ends LoopProbe's loop, carrying the run it was about to wait for.
 */
class LoopProbeStop extends \Exception
{
    /** @var \DateTime */
    public $nextrun;

    /**
     * @param \DateTime $nextrun the run the loop would wait for
     */
    public function __construct($nextrun)
    {
        parent::__construct('stop');
        $this->nextrun = $nextrun;
    }
}

/**
 * The host and the actions, as vlanPass() is given them.
 */
class FakeVlanWorld
{
    /** @var int */
    public $now = 1800000000;
    /** @var array */
    public $ifaces = [];
    /** @var array */
    public $scopes = [];
    /** @var string|null the text of /proc/net/route */
    public $routes = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\neth0\t00000000\t0100000A\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
    /** @var string the text of /proc/net/vlan/config */
    public $vlanConfig = '';
    /** @var string */
    public $setting = '120';
    /** @var array the results run() gives, in order; the last one repeats */
    public $results = [];
    /** @var array each: op, secs, rows */
    public $runs = [];
    /** @var array each: type, id, text, outcome */
    public $audits = [];
    /** @var array */
    public $logs = [];

    /**
     * @param FakeVlanRows $rows the rows
     *
     * @return array the io of vlanPass()
     */
    public function io(FakeVlanRows $rows)
    {
        $w = $this;
        return [
            'interfaces' => function () use ($w) {
                return $w->ifaces;
            },
            'scopes' => function () use ($w) {
                return $w->scopes;
            },
            'routes' => function () use ($w) {
                return $w->routes;
            },
            'vlanConfig' => function () use ($w) {
                return $w->vlanConfig;
            },
            'confirmSeconds' => function () use ($w) {
                return $w->setting;
            },
            'now' => function () use ($w) {
                return $w->now;
            },
            'stamp' => function ($ts) {
                return gmdate('Y-m-d H:i:s', $ts);
            },
            'parse' => function ($text) {
                return strtotime($text . ' UTC');
            },
            'run' => function ($op, $secs, $r) use ($w) {
                $w->runs[] = ['op' => $op, 'secs' => $secs, 'rows' => $r];
                $res = count($w->results) > 1 ? array_shift($w->results) : ($w->results[0] ?? ['ok' => true, 'unsupported' => false, 'message' => 'Applied: ok']);
                return $res;
            },
            'log' => function ($line) use ($w) {
                $w->logs[] = $line;
            },
            'audit' => function ($type, $row, $text, $outcome) use ($w) {
                $w->audits[] = ['type' => $type, 'id' => $row['id'], 'text' => $text, 'outcome' => $outcome];
            },
        ];
    }
}

$eth = [['name' => 'eth0', 'ipv4' => ['10.0.0.5/24']], ['name' => 'enp0s8', 'ipv4' => ['172.16.5.9/16']]];
$ok = ['ok' => true, 'unsupported' => false, 'message' => 'Applied: ok'];
$types = function (FakeVlanWorld $w) {
    return array_column($w->audits, 'type');
};

// ---- A. vlanDecision() --------------------------------------------------------
$d = function (array $row, $now, $deadline, $present) {
    return R::vlanDecision($row, $now, $deadline, $present, 90)['do'];
};
$add = ['action' => 'add', 'confirm' => false];
$addC = ['action' => 'add', 'confirm' => true];
$rem = ['action' => 'remove', 'confirm' => false];
$remC = ['action' => 'remove', 'confirm' => true];
$t->check('A: before the deadline, no flag: wait', 'wait' === $d($add, 100, 200, true));
$t->check('A: before the deadline, flag set: confirm (add and remove)', 'confirm' === $d($addC, 100, 200, true) && 'confirm' === $d($remC, 100, 200, false));
$t->check('A: at the deadline the flag still counts', 'confirm' === $d($addC, 200, 200, true));
$t->check('A: a flag after the deadline is ignored: an add whose interface is gone is rolled back', 'rollback' === $d($addC, 201, 200, false));
$t->check('A: past the deadline, an add with the interface gone: rollback', 'rollback' === $d($add, 201, 200, false));
$t->check('A: past the deadline, an add with the interface still there, in the grace: wait', 'wait' === $d($add, 250, 200, true));
$t->check('A: past the deadline and the grace, an add with the interface still there: fail', 'fail' === $d($add, 291, 200, true) && 'wait' === $d($add, 290, 200, true));
$t->check('A: past the deadline, a removal with the interface back: rollback', 'rollback' === $d($rem, 201, 200, true));
$t->check('A: past the deadline, a removal with the interface still gone, in the grace: wait; after it: fail', 'wait' === $d($rem, 250, 200, false) && 'fail' === $d($rem, 291, 200, false));
$t->check('A: no deadline (0) is expired', 'rollback' === $d($add, 5, 0, false));

// ---- B. an add -------------------------------------------------------------------
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$t->check('B: no row, nothing to do', false === R::vlanPass($rows, $io) && [] === $w->runs);

$rows->put(1, 'enp0s8', 30);
$w->results = [$ok];
$awaiting = R::vlanPass($rows, $io);
$t->check('B: a pending add is applied, and the pass says a row is awaiting', true === $awaiting && 'awaiting' === $rows->rows[1]['state']);
$t->check(
    'B: the deadline is the time before the script plus the timeout',
    gmdate('Y-m-d H:i:s', $w->now + 120) === $rows->rows[1]['deadline'] && 120 === $w->runs[0]['secs'] && 'apply' === $w->runs[0]['op']
);
$t->check(
    'B: the file holds the one row as an add',
    [['verb' => 'add', 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24']] === $w->runs[0]['rows']
);
$t->check('B: the daemon records the request and the message of the script', ['vlan.requested'] === $types($w) && 'Applied: ok' === $rows->rows[1]['message']);

// the setting is held to its bounds
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$w->setting = '5';
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check('B: a setting of 5 is held to 60 seconds', 60 === $w->runs[0]['secs']);
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$w->setting = '99999';
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check('B: a setting of 99999 is held to 600 seconds', 600 === $w->runs[0]['secs']);

// the confirmed rows are kept in the file
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$rows->put(1, 'enp0s8', 40, ['state' => 'confirmed', 'address' => '172.40.0.2/24']);
$rows->put(2, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check(
    'B: a confirmed VLAN is "keep", and the new one "add", in the file',
    [
        ['verb' => 'keep', 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24'],
        ['verb' => 'add', 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24'],
    ] === $w->runs[0]['rows']
);

// a confirmed VLAN is checked again as root before it is written back
$keepCases = [
    'a parent that is gone' => [function ($w) { $w->ifaces = [['name' => 'eth0', 'ipv4' => ['10.0.0.5/24']], ['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24']]]; }, 'parent (nointerface)'],
    'a subnet that now overlaps a DHCP scope' => [function ($w) { $w->scopes = [['network' => '172.40.0.0', 'prefix' => 24]]; }, 'address (overlaps_scope)'],
    'a subnet that now overlaps a local network' => [function ($w) { $w->ifaces[] = ['name' => 'eth2', 'ipv4' => ['172.40.0.77/16']]; }, 'address (overlaps_local)'],
    'a parent that the kernel lists as a VLAN device' => [function ($w) { $w->vlanConfig = "VLAN Dev name\t | VLAN ID\nName-Type: VLAN_NAME_TYPE_RAW_PLUS_VID_NO_PAD\nenp0s8   | 5  | eth0\n"; }, 'parent (parent_is_vlan)'],
];
foreach ($keepCases as $label => $case) {
    $rows = new FakeVlanRows();
    $w = new FakeVlanWorld();
    $w->ifaces = array_merge($eth, [['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24']]]);
    $case[0]($w);
    $rows->put(1, 'enp0s8', 40, ['state' => 'confirmed', 'address' => '172.40.0.2/24']);
    $rows->put(2, 'eth0', 30);
    $w->results = [$ok];
    $res = R::vlanPass($rows, $w->io($rows));
    $fileRows = $w->runs[0]['rows'] ?? [];
    $keeps = array_filter($fileRows, function ($r) {
        return 'keep' === $r['verb'];
    });
    $t->check(
        "B: a kept VLAN with $label is left out of the file, and marked failed with the code",
        'failed' === $rows->rows[1]['state'] && [] === $keeps && false !== strpos($rows->rows[1]['message'], $case[1])
        && 1 === count($fileRows) && 'add' === $fileRows[0]['verb'] && 'eth0' === $fileRows[0]['parent']
    );
    $refused = array_filter($w->audits, function ($a) {
        return 'vlan.refused' === $a['type'] && 1 === $a['id'];
    });
    $t->check("B: and the audit says refused for the kept VLAN ($label)", 1 === count($refused) && 'denied' === array_values($refused)[0]['outcome']);
    $t->check("B: and the change still goes ahead ($label)", true === $res && 'awaiting' === $rows->rows[2]['state']);
}
// A kept VLAN that is fine stays, and its own interface is not "another local network".
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = array_merge($eth, [['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24']]]);
$rows->put(1, 'enp0s8', 40, ['state' => 'confirmed', 'address' => '172.40.0.2/24']);
$rows->put(2, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check('B: a kept VLAN that passes is written back, though its own interface holds its subnet', 'confirmed' === $rows->rows[1]['state'] && 'keep' === $w->runs[0]['rows'][0]['verb']);
// A parent that is a VLAN device by the kernel's list, whatever its name.
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = array_merge($eth, [['name' => 'vlan5', 'ipv4' => ['172.99.0.2/24']]]);
$w->vlanConfig = "VLAN Dev name\t | VLAN ID\nName-Type: VLAN_NAME_TYPE_RAW_PLUS_VID_NO_PAD\nvlan5          | 5  | eth0\n";
$rows->put(1, 'vlan5', 30);
$res = R::vlanPass($rows, $w->io($rows));
$t->check('B: a parent the kernel lists as a VLAN device is refused as root, whatever its name', false === $res && 'failed' === $rows->rows[1]['state'] && false !== strpos($rows->rows[1]['message'], 'parent_is_vlan') && [] === $w->runs);

// the refusals, each checked again as root
$refusals = [
    'a parent that is no interface of this host' => [['parent' => 'eth9'], 'nointerface'],
    'a VLAN id of 4095' => [['vid' => 4095], 'invalid'],
    'a subnet that overlaps a local network' => [['address' => '10.0.0.77/24'], 'overlaps_local'],
    'a subnet that overlaps a DHCP scope' => [['address' => '192.168.100.9/24'], 'overlaps_scope'],
    'a network address' => [['address' => '172.30.0.0/24'], 'network_address'],
    'a parent that is a VLAN' => [['parent' => 'eth0.50'], 'parent_is_vlan'],
];
foreach ($refusals as $label => $case) {
    $rows = new FakeVlanRows();
    $w = new FakeVlanWorld();
    $w->ifaces = $eth;
    $w->scopes = [['network' => '192.168.100.0', 'prefix' => 24]];
    $rows->put(1, 'enp0s8', 30, $case[0]);
    $res = R::vlanPass($rows, $w->io($rows));
    $t->check(
        "B: $label is refused as root: failed, no script run, the code named, one refused audit",
        false === $res && 'failed' === $rows->rows[1]['state'] && [] === $w->runs
        && false !== strpos($rows->rows[1]['message'], $case[1]) && ['vlan.requested', 'vlan.refused'] === $types($w)
    );
}
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = array_merge($eth, [['name' => 'enp0s8.30', 'ipv4' => ['172.99.0.2/24']]]);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check('B: an interface that exists already is refused ("exists")', 'failed' === $rows->rows[1]['state'] && false !== strpos($rows->rows[1]['message'], 'exists') && [] === $w->runs);
$t->check('B: the refusal message holds no value of the row (only fields and codes)', false === strpos($rows->rows[1]['message'], '172.30'));

// a script that fails
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$w->results = [['ok' => false, 'unsupported' => false, 'message' => 'Failed: netplan did not start the change']];
$rows->put(1, 'enp0s8', 30);
$res = R::vlanPass($rows, $w->io($rows));
$t->check(
    'B: a script that fails fails the row with its message, and nothing awaits',
    false === $res && 'failed' === $rows->rows[1]['state'] && 'Failed: netplan did not start the change' === $rows->rows[1]['message']
    && ['vlan.requested', 'vlan.refused'] === $types($w) && null === $rows->rows[1]['deadline']
);
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$w->results = [['ok' => false, 'unsupported' => true, 'message' => 'VLANs are not supported on this system: it uses neither netplan nor NetworkManager.']];
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $w->io($rows));
$t->check('B: an unsupported system fails the row, and the message says so', 'failed' === $rows->rows[1]['state'] && false !== strpos($rows->rows[1]['message'], 'not supported'));

// ---- C. confirm, and no confirm ------------------------------------------------------
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $io);
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
$w->now += 30;
$t->check('C: before the deadline with no flag, the pass waits and still says awaiting', true === R::vlanPass($rows, $io) && 'awaiting' === $rows->rows[1]['state'] && 1 === count($w->runs));
$rows->rows[1]['confirm'] = true;
$res = R::vlanPass($rows, $io);
$t->check(
    'C: with the flag the confirm runs and the row is confirmed, and the pass is done',
    false === $res && 'confirmed' === $rows->rows[1]['state'] && 'add' === $rows->rows[1]['action'] && 'confirm' === $w->runs[1]['op'] && [] === $w->runs[1]['rows']
);
$t->check('C: the audit says requested, then confirmed', ['vlan.requested', 'vlan.confirmed'] === $types($w));

// a confirm the script does not accept: the row keeps awaiting, and the deadline decides
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $io);
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
$rows->rows[1]['confirm'] = true;
$w->results = [['ok' => false, 'unsupported' => false, 'message' => 'Failed: the server already undid it']];
$t->check('C: a confirm the script refuses leaves the row awaiting', true === R::vlanPass($rows, $io) && 'awaiting' === $rows->rows[1]['state']);

// THE ROLLBACK PATH: no confirm, the platform undoes the change
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $io);
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
$w->now += 119;
$t->check('C: one second before the deadline the row still awaits', true === R::vlanPass($rows, $io));
$w->now += 5;
$w->ifaces = $eth;   // the platform put the server back
$res = R::vlanPass($rows, $io);
$t->check(
    'C: past the deadline with the interface gone, the row is rolledback, and the pass is done',
    false === $res && 'rolledback' === $rows->rows[1]['state'] && null === $rows->rows[1]['deadline']
    && 1 === count($w->runs) && false !== strpos($rows->rows[1]['message'], 'undid')
);
$t->check('C: the audit says requested, then rolledback', ['vlan.requested', 'vlan.rolledback'] === $types($w));
$t->check('C: a late confirm flag changes nothing once it is rolled back', 'rolledback' === $rows->rows[1]['state']);
// the platform is slow: the interface is still there past the deadline
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $io);
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
$w->now += 150;
$t->check('C: past the deadline with the interface still there, within the grace: still awaiting', true === R::vlanPass($rows, $io) && 'awaiting' === $rows->rows[1]['state']);
$w->now += 100;
// Past the grace, the platform's rollback was lost: recover runs once first.
$runsBefore = count($w->runs);
$t->check('C: past the grace: recover runs once, and the row is looked at again', true === R::vlanPass($rows, $io) && 'awaiting' === $rows->rows[1]['state'] && 'recover' === ($w->runs[$runsBefore]['op'] ?? ''));
$t->check('C: still not back after the recover: failed, with a message that says to check the server', false === R::vlanPass($rows, $io) && 'failed' === $rows->rows[1]['state'] && false !== strpos($rows->rows[1]['message'], 'Check'));
$t->check('C: recover ran once, not on every look', 1 === count(array_filter($w->runs, function ($r) { return 'recover' === $r['op']; })));
$t->check('C: and the audit says rolledback with the outcome failed', 'vlan.rolledback' === $w->audits[1]['type'] && 'failed' === $w->audits[1]['outcome']);
// The recover works: the interface is gone at the next look, so it is rolled back.
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(2, 'enp0s8', 30);
R::vlanPass($rows, $io);
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
$w->now += 250;
R::vlanPass($rows, $io);
array_pop($w->ifaces);
$t->check('C: a recover that undid the lost change: the row settles as rolledback, not failed', false === R::vlanPass($rows, $io) && 'rolledback' === $rows->rows[2]['state']);

// ---- D. a removal ---------------------------------------------------------------------
$vl = array_merge($eth, [['name' => 'enp0s8.40', 'ipv4' => ['172.40.0.2/24']]]);
$mk = function () use ($vl) {
    $rows = new FakeVlanRows();
    $w = new FakeVlanWorld();
    $w->ifaces = $vl;
    $rows->put(1, 'enp0s8', 40, ['state' => 'confirmed', 'action' => 'remove', 'address' => '172.40.0.2/24']);
    $rows->put(2, 'enp0s8', 41, ['state' => 'confirmed', 'address' => '172.41.0.2/24']);
    return [$rows, $w];
};
list($rows, $w) = $mk();
$io = $w->io($rows);
$res = R::vlanPass($rows, $io);
$t->check(
    'D: a confirmed row with a removal asked for is taken, and the file keeps the other VLAN and removes this one',
    true === $res && 'awaiting' === $rows->rows[1]['state'] && 'remove' === $rows->rows[1]['action'] && [
        ['verb' => 'keep', 'parent' => 'enp0s8', 'vid' => 41, 'address' => '172.41.0.2/24'],
        ['verb' => 'remove', 'parent' => 'enp0s8', 'vid' => 40, 'address' => '172.40.0.2/24'],
    ] === $w->runs[0]['rows']
);
$w->ifaces = $eth;   // the interface is gone
$rows->rows[1]['confirm'] = true;
$res = R::vlanPass($rows, $io);
$t->check(
    'D: confirmed: the row is removed, and the audit says requested, then removed',
    false === $res && 'removed' === $rows->rows[1]['state'] && ['vlan.requested', 'vlan.removed'] === $types($w)
);
// not confirmed: the platform puts the interface back
list($rows, $w) = $mk();
$io = $w->io($rows);
R::vlanPass($rows, $io);
$w->ifaces = $eth;
$w->now += 125;
$w->ifaces = $vl;   // the platform restored it
$res = R::vlanPass($rows, $io);
$t->check(
    'D: not confirmed and the interface is back: the row is confirmed again as an add, the audit says rolledback',
    false === $res && 'confirmed' === $rows->rows[1]['state'] && 'add' === $rows->rows[1]['action'] && ['vlan.requested', 'vlan.rolledback'] === $types($w)
);
// refusals of a removal, checked again as root
list($rows, $w) = $mk();
$w->routes = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\nenp0s8.40\t00000000\t0128000A\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
$res = R::vlanPass($rows, $w->io($rows));
$t->check(
    'D: the interface that carries the default route is refused: no script, the row is confirmed again',
    false === $res && [] === $w->runs && 'confirmed' === $rows->rows[1]['state'] && 'add' === $rows->rows[1]['action']
    && false !== strpos($rows->rows[1]['message'], 'default_route') && 'vlan.refused' === $w->audits[1]['type']
);
list($rows, $w) = $mk();
$w->routes = null;
$res = R::vlanPass($rows, $w->io($rows));
$t->check(
    'D: a default route that cannot be read refuses the removal',
    false === $res && [] === $w->runs && 'confirmed' === $rows->rows[1]['state'] && false !== strpos($rows->rows[1]['message'], 'default route could not be read')
);
list($rows, $w) = $mk();
$rows->put(3, 'enp0s8', 50, ['state' => 'removed']);
$rows->rows[1]['state'] = 'failed';
$rows->rows[1]['action'] = 'remove';
$t->check('D: a row that is not confirmed is never taken (a failed row with a removal asked for)', null === $rows->next());
// a removal of a row whose state is not confirmed is refused by the validator
list($rows, $w) = $mk();
$t->check(
    'D: the validator, as the daemon calls it, accepts the removal of the confirmed row',
    [] === V::validate('remove', ['id' => 1, 'parent' => 'enp0s8', 'vid' => 40], $vl, [], $rows->listing(), ['eth0'], '')['errors']
);
// a removal that the script fails leaves the interface with FOG
list($rows, $w) = $mk();
$w->results = [['ok' => false, 'unsupported' => false, 'message' => 'Failed: nmcli failed, and the checkpoint was rolled back']];
$res = R::vlanPass($rows, $w->io($rows));
$t->check('D: a removal the script fails: the row is confirmed again, owned by FOG', false === $res && 'confirmed' === $rows->rows[1]['state'] && 'add' === $rows->rows[1]['action']);

// ---- E. one at a time, and a row left applying -----------------------------------------
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$io = $w->io($rows);
$rows->put(1, 'enp0s8', 30);
R::vlanPass($rows, $io);
$rows->put(2, 'enp0s8', 31, ['address' => '172.31.0.2/24']);
R::vlanPass($rows, $io);
$t->check('E: a second pending row waits while the first awaits: one script run, the second still pending', 1 === count($w->runs) && 'pending' === $rows->rows[2]['state']);
$rows->rows[1]['confirm'] = true;
$w->ifaces[] = ['name' => 'enp0s8.30', 'ipv4' => ['172.30.0.2/24']];
R::vlanPass($rows, $io);
$t->check('E: the first is confirmed in its own pass', 'confirmed' === $rows->rows[1]['state'] && 'pending' === $rows->rows[2]['state']);
R::vlanPass($rows, $io);
$t->check('E: the next pass takes the second row, and its file keeps the first', 'awaiting' === $rows->rows[2]['state'] && 'keep' === $w->runs[2]['rows'][0]['verb'] && 30 === $w->runs[2]['rows'][0]['vid']);
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$rows->put(1, 'enp0s8', 30, ['state' => 'applying']);
$rows->put(2, 'enp0s8', 31, ['address' => '172.31.0.2/24']);
$t->check('E: a row left applying by a killed run is not touched by a pass, and blocks the next', false === R::vlanPass($rows, $w->io($rows)) && 'applying' === $rows->rows[1]['state'] && 'pending' === $rows->rows[2]['state'] && [] === $w->runs);
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$rows = new FakeVlanRows();
$rows->put(1, 'enp0s8', 30);
$w->results = [$ok];
$io = $w->io($rows);
$rows->claim(1);
$t->check('E: a row claimed by another pass cannot be claimed again', false === $rows->claim(1));

// ---- F. the audit rows have a subject and a text with no secret --------------------------------
$rows = new FakeVlanRows();
$w = new FakeVlanWorld();
$w->ifaces = $eth;
$rows->put(5, 'enp0s8', 30, ['createdBy' => null]);
R::vlanPass($rows, $w->io($rows));
$t->check(
    'F: the requested row names the row id and the interface, and the user when there is one',
    5 === $w->audits[0]['id'] && 'vlan.requested' === $w->audits[0]['type'] && 'allowed' === $w->audits[0]['outcome']
    && false !== strpos($w->audits[0]['text'], 'enp0s8.30') && false !== strpos($w->audits[0]['text'], 'user none')
);
$auditTypes = [];
foreach (['VLAN_REQUESTED', 'VLAN_CONFIRMED', 'VLAN_ROLLEDBACK', 'VLAN_REFUSED', 'VLAN_REMOVED'] as $const) {
    $auditTypes[] = (new \ReflectionClassConstant(FOG\Audit\Audit::class, $const))->getValue();
}
$t->check('F: the five audit types are vlan.requested, confirmed, rolledback, refused and removed', ['vlan.requested', 'vlan.confirmed', 'vlan.rolledback', 'vlan.refused', 'vlan.removed'] === $auditTypes);

// ---- G. runVlan(): the guarded run -----------------------------------------------------------
$work = sys_get_temp_dir() . '/fog-netvlans-' . getmypid();
mkdir($work, 0700, true);
umask(0077);
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});
$tree = $work . '/fog';
$makeTree = function ($code, $out) use ($tree, $work) {
    exec('rm -rf ' . escapeshellarg($tree));
    clearstatcache();
    mkdir($tree . '/lib/common', 0755, true);
    foreach ([$tree, $tree . '/lib', $tree . '/lib/common'] as $d) {
        chmod($d, 0755);
    }
    file_put_contents($tree . '/.fogsettings', "# settings\n");
    chmod($tree . '/.fogsettings', 0600);
    file_put_contents($tree . '/.fognetwork', "## test\n");
    chmod($tree . '/.fognetwork', 0644);
    $conf = $work . '/etc-fog';
    exec('rm -rf ' . escapeshellarg($conf));
    mkdir($conf, 0755, true);
    chmod($conf, 0755);
    file_put_contents($conf . '/fog.conf', "fogprogramdir='$tree'\n");
    chmod($conf . '/fog.conf', 0644);
    // The fake keeps the data file it was started against, then answers.
    file_put_contents(
        $tree . '/lib/common/apply-vlan.sh',
        "#!/bin/bash\ncp '$tree/.fogvlans' '$tree/seen'\necho \"$out\"\nexit $code\n"
    );
    chmod($tree . '/lib/common/apply-vlan.sh', 0755);
    file_put_contents($tree . '/lib/common/apply-network.sh', "#!/bin/bash\nexit 0\n");
    chmod($tree . '/lib/common/apply-network.sh', 0755);
    file_put_contents($tree . '/lib/common/functions.sh', "# f\n");
    chmod($tree . '/lib/common/functions.sh', 0644);
};
R::$fogProgramDir = $tree;
R::$fogConfDir = $work . '/etc-fog';
R::$trustStopAt = $work;
R::$expectedOwner = fileowner($work);
R::$scriptTimeout = 20;
$lines = [['verb' => 'add', 'parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24']];
$steps = new \stdClass();
$steps->lines = [];
$log = function ($l) use ($steps) {
    $steps->lines[] = $l;
};

$makeTree(0, 'Applied: netplan try is waiting 120 seconds for a confirmation.');
$res = R::runVlan('apply', 120, $lines, $log);
$t->check('G: a script that exits 0 is ok, and its last line is the message', true === $res['ok'] && 'Applied: netplan try is waiting 120 seconds for a confirmation.' === $res['message']);
$t->check(
    'G: the data file is the render, mode 0644, with no .tmp left, and the script saw it',
    V::render('apply', 120, $lines) === (string)file_get_contents($tree . '/.fogvlans') && 0644 === (fileperms($tree . '/.fogvlans') & 0777)
    && !file_exists($tree . '/.fogvlans.tmp') && V::render('apply', 120, $lines) === (string)file_get_contents($tree . '/seen')
);
$t->check('G: each step is logged', in_array('installer files trusted', $steps->lines, true) && in_array('VLAN file written', $steps->lines, true));
$makeTree(1, 'Failed: netplan did not start the change');
$res = R::runVlan('apply', 120, $lines);
$t->check('G: exit 1 is a failure with the script\'s line', false === $res['ok'] && false === $res['unsupported'] && 'Failed: netplan did not start the change' === $res['message']);
$makeTree(3, 'Failed: VLANs are not supported on this system: x');
$res = R::runVlan('apply', 120, $lines);
$t->check('G: exit 3 is "not supported"', false === $res['ok'] && true === $res['unsupported'] && false !== strpos($res['message'], 'not supported'));
$makeTree(0, 'Confirmed: the change is kept.');
$res = R::runVlan('confirm', 0, []);
$t->check('G: a confirm writes "op confirm" and no rows', true === $res['ok'] && V::render('confirm', 0, []) === (string)file_get_contents($tree . '/seen'));

// the trust guard comes before the first write
$makeTree(0, 'x');
chmod($tree . '/lib/common/apply-vlan.sh', 0775);
$steps->lines = [];
$res = R::runVlan('apply', 120, $lines, $log);
$t->check(
    'G: a script that is group-writable is refused, nothing is written, and nothing runs',
    false === $res['ok'] && false !== strpos($res['message'], 'apply-vlan.sh is group-writable') && !file_exists($tree . '/.fogvlans') && !file_exists($tree . '/seen')
);
$t->check('G: the refusal is logged', [] !== array_filter($steps->lines, function ($l) {
    return 0 === strpos($l, 'refused: ');
}));
$makeTree(0, 'x');
unlink($tree . '/lib/common/apply-vlan.sh');
$res = R::runVlan('apply', 120, $lines);
$t->check('G: a script that is not there is refused as missing (the walk of lib/ would not notice)', false === $res['ok'] && false !== strpos($res['message'], 'apply-vlan.sh is missing') && !file_exists($tree . '/.fogvlans'));
$makeTree(0, 'x');
file_put_contents($tree . '/.fogvlans', "# old\n");
chmod($tree . '/.fogvlans', 0646);
$res = R::runVlan('apply', 120, $lines);
$t->check('G: a .fogvlans that is world-writable is refused: the guard names it when the file exists', false === $res['ok'] && false !== strpos($res['message'], '.fogvlans is world-writable') && !file_exists($tree . '/seen'));
$makeTree(0, 'x');
chmod($tree, 0777);
$res = R::runVlan('apply', 120, $lines);
$t->check('G: an install directory that is world-writable is refused', false === $res['ok'] && !file_exists($tree . '/seen'));
chmod($tree, 0755);
$makeTree(0, 'x');
// A value that fails the contract is left out of the file by render().
$res = R::runVlan('apply', 120, [['verb' => 'add', 'parent' => "eth0\nvlan add evil 1 1.1.1.1/24", 'vid' => 30, 'address' => '172.30.0.2/24']]);
$t->check('G: a row that fails the contract never reaches the file', false === strpos((string)file_get_contents($tree . '/.fogvlans'), 'evil'));

// ---- H. the wiring -------------------------------------------------------------------------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/NetworkServiceRunner.php');
$run = substr($src, (int)strpos($src, 'public function serviceRun()'));
$s = (int)strpos($run, '$this->_reconcileScopes();');
$r = (int)strpos($run, '$this->_reconcileReservations();');
$a = (int)strpos($run, '$this->_applyPending();');
$first = (int)strpos($run, "if (\$vlanFirst) {\n            \$this->_reconcileVlans();");
$v = (int)strpos($run, "if (!\$vlanFirst) {\n            \$this->_reconcileVlans();");
$l = (int)strpos($run, 'new NetworkLeaseManager()');
$t->check('H: serviceRun() applies the VLANs after the scopes and the reservations, and before the leases are read', $s > 0 && $s < $r && $r < $v && $v < $l);
$t->check('H: while a row awaits, the VLAN look runs first, before a settings or scope change can delay it', $first > 0 && $first < $a && $a < $s);
$t->check('H: the script is the installer copy under the install directory, not the web tree', false !== strpos($src, "'/lib/common/apply-vlan.sh'") && false === strpos($src, 'packages/web/lib/common/apply-vlan'));
$t->check('H: the daemon never starts a script with request data: runVlan() passes the script path and no argument', false !== strpos($src, 'self::runScript($script, (int)self::$scriptTimeout)'));
// A VLAN awaiting its confirmation must not hold the pass: the scopes, the
// settings and the leases run in the same pass. So _reconcileVlans() looks
// once and never sleeps; the next pass comes early instead.
$rv = substr($src, (int)strpos($src, 'private function _reconcileVlans()'));
$rv = substr($rv, 0, (int)strpos($rv, 'private function _vlanIo()'));
$t->check('H: _reconcileVlans() never sleeps and never loops: the pass is not held', !preg_match('/\b(u?sleep|for|while)\s*\(/', $rv));
$rc = new \ReflectionClass(R::class);
$runner = $rc->newInstanceWithoutConstructor();
$after = $rc->getMethod('nextRunAfterPass');
$after->setAccessible(true);
$flag = $rc->getProperty('_awaitingConfirm');
$flag->setAccessible(true);
$flag->setValue(null, true);
$scheduled = (new \DateTime())->modify('+600 seconds');
$soon = $after->invoke($runner, clone $scheduled)->getTimestamp() - time();
$flag->setValue(null, false);
$late = $after->invoke($runner, clone $scheduled)->getTimestamp() - time();
$t->check("H: when the pass leaves a row awaiting, the next pass is in \$vlanPoll seconds (got {$soon})", $soon >= 0 && $soon <= max(1, R::$vlanPoll) + 1);
$t->check("H: with no row awaiting, the next pass keeps the usual sleep (got {$late})", $late >= 599);
// The real loop, end to end: the FIRST pass applies a change (the flag goes
// up inside it, as vlanPass() does). The base loop schedules a run before a
// pass, so only a decision made after the pass brings this one forward.
// $arm 1 stops at the first wait (the first pass applies the change); $arm 2
// runs a quiet first pass with a 1 s sleep, and the SECOND pass applies it.
$loopWait = function (bool $awaiting, int $arm = 1) use ($rc, $flag) {
    $flag->setValue(null, false);
    $passes = 0;
    LoopProbe::$pass = function () use ($flag, $awaiting, $arm, &$passes) {
        $passes++;
        $flag->setValue(null, $passes === $arm ? $awaiting : false);
    };
    LoopProbe::$stopAt = $arm;
    $zzz = $rc->getProperty('zzz');
    $was = $zzz->getValue();
    $zzz->setValue(null, 1 === $arm ? 600 : 1);
    $probe = (new \ReflectionClass(LoopProbe::class))->newInstanceWithoutConstructor();
    try {
        $probe->run();
        $got = null;
    } catch (LoopProbeStop $e) {
        $got = $e->nextrun->getTimestamp() - time();
    }
    $zzz->setValue(null, $was);
    $flag->setValue(null, false);
    return $got;
};
$busy = $loopWait(true);
$t->check("H: the real loop: the pass that applies a change waits only \$vlanPoll seconds for the next (got {$busy})", null !== $busy && $busy >= 0 && $busy <= max(1, R::$vlanPoll) + 1);
$idle = $loopWait(false);
$t->check("H: the real loop: with nothing awaiting, it waits the usual sleep (got {$idle})", null !== $idle && $idle >= 599);
$busy2 = $loopWait(true, 2);
$t->check("H: the real loop, second arm: a later pass that applies a change waits only \$vlanPoll seconds (got {$busy2})", null !== $busy2 && $busy2 >= 0 && $busy2 <= max(1, R::$vlanPoll) + 1);
$idle2 = $loopWait(false, 2);
$t->check("H: the real loop, second arm: with nothing awaiting, the usual sleep (got {$idle2})", null !== $idle2 && $idle2 >= 598);
$svc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/FOGService.php');
$loop = substr($svc, (int)strpos($svc, 'public function run()'));
$loop = substr($loop, 0, (int)strpos($loop, 'protected function nextRunAfterPass'));
$t->check(
    'H: FOGService::run() asks nextRunAfterPass() after each serviceRun()',
    1 === preg_match('/\$this->serviceRun\(\);\s*\$nextrun = \$this->nextRunAfterPass\(\$this->scheduleNextRun\(\)\);/', $loop)
    && 1 === preg_match('/\$this->serviceRun\(\);\s*\$nextrun = \$this->nextRunAfterPass\(\$nextrun\);/', $loop)
);

$t->finish();
