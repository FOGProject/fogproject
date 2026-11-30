<?php
// The shape net_get_interfaces() returns, with documentation addresses
// (RFC 5737, RFC 3849) in place of a real box's.
return [
    'lo' => [
        'unicast' => [
            ['flags' => 65609, 'family' => 17],
            ['flags' => 65609, 'family' => 2, 'address' => '127.0.0.1', 'netmask' => '255.0.0.0'],
            ['flags' => 65609, 'family' => 10, 'address' => '::1', 'netmask' => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
        ],
        'up' => true,
    ],
    'eth0' => [
        'unicast' => [
            ['flags' => 69699, 'family' => 17],
            ['flags' => 69699, 'family' => 2, 'address' => '192.0.2.10', 'netmask' => '255.255.255.0', 'broadcast' => '192.0.2.255'],
            ['flags' => 69699, 'family' => 2, 'address' => '192.0.2.11', 'netmask' => '255.255.255.0', 'broadcast' => '192.0.2.255'],
            ['flags' => 69699, 'family' => 10, 'address' => '2001:db8:0:1::10', 'netmask' => 'ffff:ffff:ffff:ffff::'],
            ['flags' => 69699, 'family' => 10, 'address' => 'fe80::200:ff:fe00:1', 'netmask' => 'ffff:ffff:ffff:ffff::'],
        ],
        'up' => true,
    ],
    'eth1' => [
        'unicast' => [
            ['flags' => 69699, 'family' => 17],
            ['flags' => 69699, 'family' => 2, 'address' => '198.51.100.20', 'netmask' => '255.255.255.0', 'broadcast' => '198.51.100.255'],
        ],
        'up' => false,
    ],
    // No sys/class/net/eth2 directory: the MAC is read as empty.
    'eth2' => [
        'unicast' => [
            ['flags' => 69699, 'family' => 17],
        ],
        'up' => true,
    ],
];
