<?php
/**
 * A master writes the pin of its own web key to its storage node records
 * (ADR 0046, step 2).
 *
 * MasterPin::refresh() writes the live pin to a master record only when the
 * record's ip is an IP literal, is not a loopback address, is on this
 * machine, and the live pin has the shape of a pin. It does not write a pin
 * that is already stored. It logs one line when a stored pin changes.
 *
 * The four seams (isLocal, livePin, write, log) are driven here. The default
 * write is one UPDATE of ngmTlsPin, checked against the fake database. The
 * replicator's pinOwnMasters() is lifted from FOGService.php: it logs through
 * the daemon log and keeps the cycle going when the write throws.
 *
 * Usage: php tests/master-self-pin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('master-self-pin');

use FOG\Service\MasterPin;

$t = new FogChecks();

$pin = str_repeat('Q', 43) . '=';
$old = str_repeat('R', 43) . '=';
$local = ['10.0.0.5', 'fd00::5', '192.168.1.5'];
$asked = [];
$writes = [];
$logs = [];
$livePin = $pin;
$accept = true;
$io = [
    'isLocal' => function (string $ip) use (&$local): bool {
        return in_array($ip, $local, true);
    },
    'livePin' => function (string $url) use (&$asked, &$livePin): string {
        $asked[] = $url;
        return $livePin;
    },
    'write' => function (int $id, string $p) use (&$writes, &$accept): bool {
        $writes[] = [$id, $p];
        return $accept;
    },
    'log' => function (string $line) use (&$logs): void {
        $logs[] = $line;
    },
];
$node = function ($id, $ip, $tlsPin = '', $webroot = 'fog') {
    return (object)['id' => $id, 'name' => "Master$id", 'ip' => $ip, 'webroot' => $webroot, 'tlsPin' => $tlsPin];
};
$run = function (array $nodes) use (&$asked, &$writes, &$logs, &$io) {
    $asked = $writes = $logs = [];
    return MasterPin::refresh($nodes, $io);
};

$n = $run([$node(5, '10.0.0.5')]);
$t->check('a local IPv4 literal with no pin is written', [[5, $pin]] === $writes && 1 === $n);
$t->check('the live pin is read at the record address and webroot', ['https://10.0.0.5/fog/service/content.php'] === $asked);
$t->check('a first pin writes no log line', [] === $logs);

$run([$node(6, 'fd00::5', '', '/fog/')]);
$t->check('a local IPv6 literal is written', [[6, $pin]] === $writes);
$t->check('an IPv6 address is bracketed in the URL', ['https://[fd00::5]/fog/service/content.php'] === $asked);

$run([$node(5, 'fog.lab.local')]);
$t->check('a host name is not written, nor asked', [] === $writes && [] === $asked);
// The host-name gate alone: isLocal says yes for the name, so only the IP
// literal check stands between the name and a pin.
$local[] = 'fog.lab.local';
$run([$node(5, 'fog.lab.local')]);
$t->check('a host name that isLocal accepts is still not written, nor asked', [] === $writes && [] === $asked);
array_pop($local);
foreach (['127.0.0.1', '127.1.2.3', '::1'] as $lo) {
    $local[] = $lo;
    $run([$node(5, $lo)]);
    $t->check("a loopback address $lo is not written", [] === $writes && [] === $asked);
}
$run([$node(5, '10.0.0.99')]);
$t->check('an address not on this machine is not written', [] === $writes && [] === $asked);
$run([$node(5, '')]);
$t->check('an empty ip is not written', [] === $writes);

foreach (['' => 'an empty live pin', 'not-a-pin' => 'a live pin of the wrong shape'] as $bad => $label) {
    $livePin = $bad;
    $run([$node(5, '10.0.0.5', $old)]);
    $t->check("$label is not written, and the stored pin stays", [] === $writes && [] === $logs);
}
$livePin = $pin;

$n = $run([$node(5, '10.0.0.5', $pin)]);
$t->check('an equal pin is not rewritten', [] === $writes && [] === $logs && 0 === $n);

$run([$node(5, '10.0.0.5', $old)]);
$t->check('a changed pin is written', [[5, $pin]] === $writes);
$t->check('a changed pin logs one line naming the record', ['Pin of Master5 updated'] === $logs);

$n = $run([$node(5, '10.0.0.5', $old), $node(7, '10.0.0.99'), $node(8, '192.168.1.5')]);
$t->check('each qualifying record of the list is written', [[5, $pin], [8, $pin]] === $writes && 2 === $n);

// A write the main server refused (or never got) is not counted and not logged
// as updated; the refusal is logged instead.
$accept = false;
$n = $run([$node(5, '10.0.0.5', $old)]);
$t->check(
    'a refused pin write is not counted, and is not logged as updated',
    [[5, $pin]] === $writes && 0 === $n && ['Pin of Master5 not updated'] === $logs
);
$n = $run([$node(5, '10.0.0.5', $old), $node(8, '192.168.1.5')]);
$t->check('a refusal does not stop the next record', 2 === count($writes) && 0 === $n);
$accept = true;

// The default write: one UPDATE of the one column, by id.
$fake = FogTestHarness::fakeDb();
$defaults = MasterPin::defaultIo();
$wrote = $defaults['write'](5, $pin);
$t->check('the default write answers true when the UPDATE ran', true === $wrote);
$t->check(
    'the default write updates only ngmTlsPin, by ngmID',
    ['UPDATE `nfsGroupMembers` SET `ngmTlsPin` = ? WHERE `ngmID` = ?'] === $fake->pdo->log
);

// The replicator's call: lifted from FOGService.php.
$svcFile = dirname(__DIR__) . '/packages/web/src/Service/FOGService.php';
// MasterPin here is a stand-in in the lifted namespace: it records the
// seams it was handed, or throws, as the test says.
eval(
    "namespace FOGMasterPinTest;\n"
    . "class MasterPin {\n"
    . "    public static \$throw = null;\n"
    . "    public static \$nodes = null;\n"
    . "    public static \$io = null;\n"
    . "    public static function refresh(array \$n, array \$io = []) {\n"
    . "        self::\$nodes = \$n;\n"
    . "        self::\$io = \$io;\n"
    . "        if (self::\$throw) { throw self::\$throw; }\n"
    . "        return 1;\n"
    . "    }\n"
    . "}\n"
    . "class Svc {\n"
    . "    public static \$out = [];\n"
    . "    public static function outall(\$l) { self::\$out[] = \$l; }\n"
    . "    public function pin(array \$n) { \$this->pinOwnMasters(\$n); }\n"
    . FogTestHarness::liftMethod($svcFile, 'pinOwnMasters')
    . "}\n"
);
$masters = [(object)['id' => 5]];
$svc = new \FOGMasterPinTest\Svc();
$svc->pin($masters);
$t->check(
    'pinOwnMasters() hands the cycle master records to refresh()',
    $masters === \FOGMasterPinTest\MasterPin::$nodes
);
$t->check(
    'pinOwnMasters() passes no seams: the default log of MasterPin::defaultIo() stands',
    [] === \FOGMasterPinTest\MasterPin::$io && [] === \FOGMasterPinTest\Svc::$out
);
\FOGMasterPinTest\Svc::$out = [];
\FOGMasterPinTest\MasterPin::$throw = new \PDOException("db gone\nsecond line");
$svc->pin($masters);
$t->check(
    'pinOwnMasters() catches a failure and logs it on one line',
    [' * Could not record the pin of this master: db gone\\nsecond line'] === \FOGMasterPinTest\Svc::$out
);

$t->finish();
