<?php
/**
 * A multicast session sent in one IP family boots FOS at that family (#2152).
 *
 * A session's msFamily is 0 (Auto), 4 or 6. On 4 or 6 the kernel line's
 * storage=, storageip= and ftp= all carry the storage node's literal of that
 * family, and mcastrdv= is judged against it. On 0 they carry the node's
 * primary address, as before; the golden in bootmenu-ipxe-output.test.php
 * pins that byte for byte. A node with no address in the family boots no
 * task. Both emitters are covered:
 *
 *   BootMenuBase   a host's multicast task (and hostinfo.php's reply)
 *   IpxeBootMenu   falseTasking($session), an unregistered host's join
 *
 * The node's literal per family comes from the harness's fixture for
 * FOGBase::nodeAddressForFamily(); tests/node-address-family.test.php covers
 * the real lookup.
 *
 * Usage: php tests/multicast-family-boot-args.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new \FogChecks();

/**
 * A host's multicast task whose session has this family.
 *
 * @param int   $family the session's msFamily
 * @param array $extra  scenario keys added
 *
 * @return array
 */
function hostTask($family, array $extra = [])
{
    return parityScenario(
        PARITY_MULTICAST,
        [],
        ['imageID' => 1],
        array_merge(
            [
                'mcastAssoc' => [[
                    'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1,
                    'port' => 53000, 'maxwait' => 7, 'family' => $family,
                ]],
            ],
            $extra
        )
    );
}

/**
 * An unregistered host joining a session of this family.
 *
 * @param int   $family the session's msFamily
 * @param array $extra  scenario keys added
 *
 * @return array
 */
function falseJoin($family, array $extra = [])
{
    return array_merge(
        [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
            'falseTasking' => parityImage(),
            'falseTaskingSession' => [
                'id' => 1, 'port' => 53000, 'family' => $family,
            ],
        ],
        $extra
    );
}

/**
 * Renders a scenario.
 *
 * @param array $scenario the scenario
 *
 * @return array [kernel vars, hostinfo fields or null, raw output]
 */
function render(array $scenario)
{
    list(, $fields, $out) = renderParity($scenario);
    // The task's kernel line is the one that carries mac=. A false tasking
    // renders the constructor's menu ahead of it, whose kernel lines do not.
    $kernel = '';
    if (preg_match_all('/^kernel .* mac=.*$/m', $out, $m)) {
        $kernel = end($m[0]);
    }
    return [kernelVars($kernel), $fields, $out];
}

/**
 * Whether the kernel vars carry this node address for all three keys.
 *
 * @param array  $vars    kernel vars
 * @param string $ip      the literal
 * @param string $storage the expected storage= value
 *
 * @return bool
 */
function carries(array $vars, $ip, $storage)
{
    return ($vars['storageip'] ?? null) === $ip
        && ($vars['ftp'] ?? null) === $ip
        && ($vars['storage'] ?? null) === $storage;
}

$both = ['familyAddresses' => [4 => '192.0.2.5', 6 => 'fd00::2']];
$rdv6 = ['settings' => ['FOG_MULTICAST_RENDEZVOUS' => 'ff15::9']];
$rdv4 = ['settings' => ['FOG_MULTICAST_RENDEZVOUS' => '239.0.0.9']];

foreach (['host task' => 'hostTask', 'false tasking' => 'falseJoin'] as $label => $make) {
    // Auto: the primary address, whatever the node's other addresses are.
    list($vars) = render($make(0, $both));
    $t->check(
        "$label, Auto: the primary address",
        carries($vars, '10.0.0.1', '10.0.0.1:/images/')
    );

    // IPv6 session on an IPv4 primary: the IPv6 literal, bracketed in
    // storage=, and an IPv6 rendezvous address kept.
    list($vars, $fields) = render($make(6, $both + $rdv6));
    $t->check(
        "$label, IPv6: storage=, storageip=, ftp= carry the IPv6 literal",
        carries($vars, 'fd00::2', '[fd00::2]:/images/')
    );
    $t->check(
        "$label, IPv6: the IPv6 rendezvous address is kept",
        ($vars['mcastrdv'] ?? null) === 'ff15::9'
    );
    list($vars) = render($make(6, $both + $rdv4));
    $t->check(
        "$label, IPv6: an IPv4 rendezvous address is dropped",
        !isset($vars['mcastrdv'])
    );

    // IPv4 session on an IPv6 primary.
    list($vars) = render(
        $make(4, $both + $rdv4 + ['storageNodeIp' => 'fd00::9'])
    );
    $t->check(
        "$label, IPv4 on an IPv6 node: the IPv4 literal",
        carries($vars, '192.0.2.5', '192.0.2.5:/images/')
    );
    $t->check(
        "$label, IPv4: the IPv4 rendezvous address is kept",
        ($vars['mcastrdv'] ?? null) === '239.0.0.9'
    );

    // No address in the family: no task boot, and a message.
    list($vars, , $out) = render(
        $make(6, ['familyAddresses' => [4 => '192.0.2.5']])
    );
    $t->check(
        "$label, IPv6 with no IPv6 address: no task kernel line",
        !isset($vars['storageip'])
    );
    $t->check(
        "$label, IPv6 with no IPv6 address: the message names IPv6",
        false !== strpos($out, 'no IPv6 address for this multicast session')
    );
}

// hostinfo.php builds the same variables from the same session.
list($vars, $fields) = render(hostTask(6, $both));
$t->check(
    'hostinfo.php sends the IPv6 literal too',
    is_array($fields)
    && ($fields['storageip'] ?? null) === 'fd00::2'
    && ($fields['ftp'] ?? null) === 'fd00::2'
);

$t->finish();
