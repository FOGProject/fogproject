<?php
/**
 * FOGBase::nodeAddressForClient(): the storage node address a client images
 * from over NFS (#4182).
 *
 * The network of the client is the scope that holds its address. The primary
 * address wins when it is in that scope, else the extra address with the
 * lowest ID that is in it, else the primary again. A failed read gives the
 * primary and one log line. A node with no extra address causes no read of the
 * scopes.
 *
 * The scopes and the extra addresses come from the fake database. The host
 * names are `localhost` and an `.invalid` name, which answer the same on any
 * box.
 *
 * Usage: php tests/node-address-for-client.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('node-address-for-client');
$db = FogTestHarness::fakeDb();

// logFault() never creates its directory; the installer does.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);

/**
 * How many lines the fault log has.
 *
 * @return int
 */
function faultLines()
{
    $lines = 0;
    foreach (glob(FOG_LOG_DIR . '/faults/*') ?: [] as $file) {
        $lines += count((array)file($file));
    }
    return $lines;
}

/**
 * Asks the rule about node 5, with these extra addresses.
 *
 * @param string        $primary  the primary address
 * @param string        $clientIP the client address
 * @param array         $rows     naID => extra address of node 5
 * @param callable|null $fail     fn(string $sql): void, breaks a read
 *
 * @return string
 */
function clientAddress($primary, $clientIP, array $rows, ?callable $fail = null)
{
    global $db;
    $db->log = [];
    $db->error = false;
    $db->responder = function ($sql, $params) use ($rows, $fail) {
        global $db;
        if (null !== $fail) {
            $fail($sql);
            if (false !== $db->error) {
                return [];
            }
        }
        if (false !== strpos($sql, 'nodeAddresses')) {
            if (false !== strpos($sql, 'ORDER BY `naID`')) {
                ksort($rows);
            }
            $out = [];
            foreach (5 === (int)reset($params) ? $rows : [] as $address) {
                $out[] = ['naAddress' => $address];
            }
            return $out;
        }
        if (false === strpos($sql, 'FROM `networkScopes`')) {
            return null;
        }
        $out = [];
        foreach ([['10.0.1.0', 24], ['10.0.2.0', 24], ['2001:db8::', 64], ['127.0.0.0', 8]] as $i => $net) {
            $out[] = ['nsID' => $i + 1, 'nsName' => 'S' . $i, 'nsNetwork' => $net[0], 'nsPrefix' => $net[1]]
                + array_fill_keys(
                    ['nsDescription', 'nsVLAN', 'nsKind', 'nsInterface', 'nsRangeStart', 'nsRangeEnd', 'nsRouter',
                        'nsDNS', 'nsLeaseTime', 'nsEnabled', 'nsState', 'nsMessage', 'nsUpdatedAt', 'nsRegProfileID'],
                    null
                );
        }
        return $out;
    };
    $res = \FOG\Base\FOGBase::nodeAddressForClient(5, $primary, $clientIP);
    $db->responder = null;
    $db->error = false;
    return $res;
}

/**
 * Whether the last question read the scopes.
 *
 * @return bool
 */
function readScopes()
{
    global $db;
    return false !== strpos(implode("\n", $db->log), 'networkScopes');
}

$t = new FogChecks();
$nas = [1 => '10.0.2.5'];

// The three clients of the example.
$t->check('a client in the network of the extra address gets it', '10.0.2.5' === clientAddress('10.0.1.5', '10.0.2.77', $nas));
$t->check('a client in the network of the primary gets the primary', '10.0.1.5' === clientAddress('10.0.1.5', '10.0.1.77', $nas));
$t->check('a client in no scope gets the primary', '10.0.1.5' === clientAddress('10.0.1.5', '10.0.9.77', $nas));
$t->check('an IPv4-mapped client address is the IPv4 address', '10.0.2.5' === clientAddress('10.0.1.5', '::ffff:10.0.2.77', $nas));

// Which extra address.
$t->check(
    'of two extra addresses in the scope, the one with the lowest ID',
    '10.0.2.9' === clientAddress('10.0.1.5', '10.0.2.77', [8 => '10.0.2.5', 3 => '10.0.2.9'])
);
$t->check(
    'an extra address outside the scope is skipped',
    '10.0.2.5' === clientAddress('10.0.1.5', '10.0.2.77', [1 => '10.0.3.5', 2 => '10.0.2.5'])
);
$t->check('no extra address in the scope: the primary', '10.0.1.5' === clientAddress('10.0.1.5', '10.0.2.77', [1 => '10.0.3.5']));
$t->check('the primary in the scope wins over an extra address', '10.0.2.4' === clientAddress('10.0.2.4', '10.0.2.77', $nas));
$t->check(
    'an IPv6 client gets the IPv6 extra address',
    '2001:db8::10' === clientAddress('10.0.1.5', '2001:db8::77', [1 => '10.0.2.5', 2 => '2001:db8::10'])
);
$t->check(
    'a primary stored in brackets is in its scope, and comes back unchanged',
    '[2001:db8::5]' === clientAddress('[2001:db8::5]', '2001:db8::77', [1 => '2001:db8::10'])
);

// A primary that is a host name.
$t->check(
    'a host name that resolves into the scope stays, as a name',
    'localhost' === clientAddress('localhost', '127.0.0.77', [1 => '127.0.0.9'])
);
$t->check(
    'a host name that resolves outside the scope: the extra address',
    '10.0.2.5' === clientAddress('localhost', '10.0.2.77', $nas)
);
$t->check(
    'a host name that does not resolve: the extra address',
    '10.0.2.5' === clientAddress('no-such-host.invalid', '10.0.2.77', $nas)
);

// No client address.
foreach (['', 'unknown', '10.0.2'] as $none) {
    $t->check(
        'the client address ' . json_encode($none) . ': the primary',
        '10.0.1.5' === clientAddress('10.0.1.5', $none, $nas)
    );
}

// What is read.
clientAddress('10.0.1.5', '10.0.2.77', $nas);
$t->check('control: a node with an extra address reads the scopes', readScopes());
$t->check(
    'a node with no extra address: the primary, and no read of the scopes',
    'nas.invalid' === clientAddress('nas.invalid', '10.0.2.77', []) && !readScopes()
);
$t->check('nothing so far is a fault', 0 === faultLines());

// A failed read: the primary and one log line, whichever read fails and
// however it is reported.
$lines = 0;
foreach (['nodeAddresses', 'networkScopes'] as $table) {
    $reported = function ($sql) use ($table) {
        global $db;
        // As PDODB: the last statement decides ->error.
        $db->error = false !== strpos($sql, $table) ? 'the read failed' : false;
    };
    $thrown = function ($sql) use ($table) {
        if (false !== strpos($sql, $table)) {
            throw new \PDOException('the read failed');
        }
    };
    foreach (['reported' => $reported, 'thrown' => $thrown] as $how => $fail) {
        $address = clientAddress('10.0.1.5', '10.0.2.77', $nas, $fail);
        $t->check("a failed read of $table, $how: the primary", '10.0.1.5' === $address);
        $t->check("a failed read of $table, $how: one log line", ++$lines === faultLines());
    }
}

$t->finish();
