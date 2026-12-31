<?php
/**
 * The firmware identity decision is deterministic and never guesses (#198).
 *
 * A booting machine reports its SMBIOS UUID, system serial, board serial and
 * chassis asset tag. SmbiosIdentity::pick() turns those plus the
 * inventory rows that share any of them into ONE host id or null, and
 * getHostItem() falls back to the MAC on null. The first attempt at this
 * (2018) had no such decision: it took the UUID's first hit, met MSI boards
 * that all report FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF, re-identified every
 * one of them as the same host, and was reverted wholesale.
 *
 * What this pins, each rule with the failure it prevents:
 *
 *   1. A placeholder is not an identity -- empty, a known firmware default,
 *      or one character repeated. That is the MSI case and the '0' board
 *      serial VirtualBox ships.
 *   2. Canonicalization is applied to BOTH sides before comparing, and case
 *      is ignored, so iPXE's rendering and dmidecode's are the same value.
 *   3. Fields score independently and per field: a system serial cannot
 *      satisfy a board-serial match, and a vendor that writes one string
 *      into both serials scores once.
 *   4. The winner must hold the top score alone. A tie is "no opinion".
 *   5. The asset tag breaks a tie but cannot win by itself.
 *   6. Registration acts on the firmware only in enforce mode and only when
 *      the MAC found nothing; a known MAC is never overruled, and log mode
 *      never attaches.
 *   7. A usable serial that differs on both sides means another machine
 *      booted with this host's MAC (a shared USB adapter, forum 18319), so
 *      boot records nothing. The system serial outranks the board serial,
 *      so a board swap that keeps the service tag still updates the UUID.
 *
 * DB-free: SmbiosIdentity is pure by design so this file can drive it
 * with arrays. HostManager::resolveHostBySmbios() only adds the query and
 * the pending check around it.
 *
 * Usage: php tests/smbios-host-identity.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('smbios-identity');

use FOG\Base\SmbiosIdentity;

$t = new FogChecks();

// 1. Placeholders.
foreach ([
    '',
    ' ',
    '0',
    '000000000',
    'FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF',
    'ffffffff-ffff-ffff-ffff-ffffffffffff',
    '00000000-0000-0000-0000-000000000000',
    '/0000000/',
    'Not Specified',
    'not specified',
    'To be filled by O.E.M.',
    'To Be Set By OEM',
    'Enter Serial',
    'None',
    'N/A',
    'Default string',
    'No Asset Tag',
    'Asset-1234567890',
    'asset-1234567890',
    // #2625: a listed UUID in the other SMBIOS byte order. AMI's
    // unprogrammed UUID, as a pre-2.6 reader prints it, and the second
    // listed UUID swapped the same way.
    '03000200-0400-0500-0006-000700080009',
    '78563412-3412-7856-90ab-cddeefaabbcc',
] as $bad) {
    $t->check(
        "placeholder rejected: '$bad'",
        !SmbiosIdentity::isUsable($bad)
    );
}
foreach ([
    '4c4c4544-0031-4a10-8052-b2c04f4a3733',
    'ABC1234',
    '/ABC1234/CNWS2008B4004F/',
    'VirtualBox-95274a9a-3a76-4573-8db1-255950c35eb0',
    '70638948',
    'f0900000-0000-1000-8000-1a2b3c4d5e6f',
    // #2625: a real UUID in the other byte order is still a real UUID.
    '4445344c-3100-104a-8052-b2c04f4a3733',
] as $good) {
    $t->check(
        "real value accepted: '$good'",
        SmbiosIdentity::isUsable($good)
    );
}
// The administrator's list (FOG_HOST_IDENTIFY_SMBIOS_IGNORE, #2323). The
// reader runs on first use, not on registration.
$reads = 0;
SmbiosIdentity::ignoreFrom(function () use (&$reads) {
    $reads++;
    return "Site-Default\r\n   ACME  CORP  \n\n";
});
$t->check('admin list: not read on registration', $reads === 0);
$t->check('admin list: value rejected', !SmbiosIdentity::isUsable('Site-Default'));
$t->check('admin list: case ignored', !SmbiosIdentity::isUsable('SITE-DEFAULT'));
$t->check(
    'admin list: entry canonicalized',
    !SmbiosIdentity::isUsable(SmbiosIdentity::canonicalize('acme corp'))
);
$t->check('admin list: other values still usable', SmbiosIdentity::isUsable('ABC1234'));
$t->check('admin list: read once per request', $reads === 1);
// #2625: an administrator's UUID covers its other byte order too.
SmbiosIdentity::ignoreFrom(function () {
    return "11223344-5566-7788-99aa-bbccddeeff00\n";
});
$t->check(
    'admin list: UUID rejected in the other byte order',
    !SmbiosIdentity::isUsable('44332211-6655-8877-99aa-bbccddeeff00')
);
SmbiosIdentity::ignoreFrom(null);
$t->check('admin list: removed reader, value usable again', SmbiosIdentity::isUsable('Site-Default'));

// 2. Canonicalization and case.
$filter = SmbiosIdentity::usable([
    'sysuuid' => "  4C4C4544-0031-4A10-8052-B2C04F4A3733 ",
    'sysserial' => "ABC  1234",
    'mbserial' => '0',
    'caseasset' => 'Not Specified',
]);
$t->check(
    'usable filter keeps only real values, canonicalized',
    $filter === [
        'sysuuid' => '4C4C4544-0031-4A10-8052-B2C04F4A3733',
        'sysserial' => 'ABC 1234',
    ]
);

$rows = [
    ['hostID' => 1, 'sysuuid' => '4c4c4544-0031-4a10-8052-b2c04f4a3733',
        'sysserial' => 'abc 1234', 'mbserial' => '/ABC1234/X/', 'caseasset' => ''],
    ['hostID' => 2, 'sysuuid' => 'ffffffff-ffff-ffff-ffff-ffffffffffff',
        'sysserial' => 'ZZZ9999', 'mbserial' => '', 'caseasset' => ''],
];
$t->check(
    'case and whitespace differences still match (host 1)',
    SmbiosIdentity::pick($filter, $rows) === 1
);

// 3. Per-field scoring.
$want = ['sysserial' => 'SAME', 'mbserial' => 'OTHER'];
$crossed = [
    // The wanted system serial appears in this row's BOARD serial column.
    ['hostID' => 5, 'sysuuid' => '', 'sysserial' => 'nope',
        'mbserial' => 'SAME', 'caseasset' => ''],
];
$t->check(
    'a value in the wrong field does not score',
    SmbiosIdentity::pick($want, $crossed) === null
);
$doubled = [
    ['hostID' => 6, 'sysuuid' => '', 'sysserial' => 'SAME',
        'mbserial' => 'SAME', 'caseasset' => ''],
    ['hostID' => 7, 'sysuuid' => '', 'sysserial' => 'SAME',
        'mbserial' => 'DIFF', 'caseasset' => ''],
];
$t->check(
    'one string in two columns scores once, so two one-field hits tie',
    SmbiosIdentity::pick(['sysserial' => 'SAME'], $doubled) === null
);

// 4. Unique winner.
$tie = [
    ['hostID' => 10, 'sysuuid' => 'aaaa1111-0000-0000-0000-000000000001',
        'sysserial' => '', 'mbserial' => '', 'caseasset' => ''],
    ['hostID' => 11, 'sysuuid' => 'aaaa1111-0000-0000-0000-000000000001',
        'sysserial' => '', 'mbserial' => '', 'caseasset' => ''],
];
$uuidOnly = ['sysuuid' => 'aaaa1111-0000-0000-0000-000000000001'];
$t->check(
    'two hosts sharing the only matching field is no answer',
    SmbiosIdentity::pick($uuidOnly, $tie) === null
);
$broken = $tie;
$broken[1]['sysserial'] = 'SER-11';
$t->check(
    'a second field breaks the tie',
    SmbiosIdentity::pick(
        $uuidOnly + ['sysserial' => 'SER-11'],
        $broken
    ) === 11
);
$t->check(
    'a single matching row wins on one field',
    SmbiosIdentity::pick($uuidOnly, [$tie[0]]) === 10
);
$t->check(
    'no rows is no answer',
    SmbiosIdentity::pick($uuidOnly, []) === null
);

// 5. Asset tag.
$assetOnly = [
    ['hostID' => 20, 'sysuuid' => '', 'sysserial' => '', 'mbserial' => '',
        'caseasset' => 'TAG-1'],
];
$t->check(
    'the asset tag cannot identify a host by itself',
    SmbiosIdentity::pick(['caseasset' => 'TAG-1'], $assetOnly) === null
);
$tagged = $tie;
$tagged[0]['caseasset'] = 'TAG-A';
$tagged[1]['caseasset'] = 'TAG-B';
$t->check(
    'the asset tag breaks a tie between hosts sharing a firmware field',
    SmbiosIdentity::pick(
        $uuidOnly + ['caseasset' => 'TAG-B'],
        $tagged
    ) === 11
);
// #2323: some firmware ships 'Asset-1234567890' as the chassis asset tag on
// many machines. Hosts that share a firmware field and that default tag must
// stay a tie. The tag must not break the tie toward one of them.
$amiTagged = $tie;
$amiTagged[0]['caseasset'] = 'Asset-1234567890';
$t->check(
    'a firmware-default asset tag does not break a tie (#2323)',
    SmbiosIdentity::pick(
        SmbiosIdentity::usable($uuidOnly + ['caseasset' => 'Asset-1234567890']),
        $amiTagged
    ) === null
);
// A tag that two stored hosts hold cannot tell machines apart, even when it
// is on no list. Host 30 matches no firmware field; it is in the rows
// because the callers search the asset tag with OR.
$siteTagged = $tie;
$siteTagged[0]['caseasset'] = 'ACME-IT';
$siteTagged[] = ['hostID' => 30, 'sysuuid' => '', 'sysserial' => '',
    'mbserial' => '', 'caseasset' => 'acme-it'];
$t->check(
    'an asset tag two hosts hold does not break a tie',
    SmbiosIdentity::pick($uuidOnly + ['caseasset' => 'ACME-IT'], $siteTagged) === null
);
$t->check(
    'the same tag on one host still breaks the tie',
    SmbiosIdentity::pick(
        $uuidOnly + ['caseasset' => 'ACME-IT'],
        array_slice($siteTagged, 0, 2)
    ) === 10
);

// 6. Registration gating.
foreach ([
    ['enforce', 0, 7, 'attach', 'enforce, MAC unknown, firmware unique: attach'],
    ['log', 0, 7, 'log', 'log mode never attaches'],
    ['off', 0, 7, 'none', 'off says nothing'],
    ['', 0, 7, 'none', 'missing setting is off'],
    ['enforce', 3, 7, 'log', 'a known MAC is never overruled, even in enforce'],
    ['enforce', 7, 7, 'none', 'agreement is silence'],
    ['enforce', 0, 0, 'none', 'no firmware match is silence'],
    ['log', 3, 7, 'log', 'log mode logs a disagreement'],
] as [$mode, $macID, $smbiosID, $want, $label]) {
    $t->check(
        "registration: $label",
        SmbiosIdentity::registrationAction($mode, $macID, $smbiosID) === $want
    );
}

// 7. A differing serial both sides know means another machine booted with
//    this host's MAC (a shared USB adapter, forum 18319). Boot must not
//    record that machine's UUID onto the host.
foreach ([
    [['sysserial' => '7XPOC01'], ['sysserial' => '9ABCD02'], 'sysserial', 'differing system serial'],
    [['mbserial' => '/7XPOC01/CN12/'], ['mbserial' => '/9ABCD02/CN34/'], 'mbserial', 'differing board serial'],
    [['sysserial' => '7XPOC01'], ['sysserial' => ' 7xpoc01 '], null, 'same serial, other case and spacing'],
    [['sysserial' => ''], ['sysserial' => '9ABCD02'], null, 'nothing stored: no contradiction'],
    [['sysserial' => '7XPOC01'], ['sysserial' => ''], null, 'nothing reported: no contradiction'],
    [['sysserial' => 'To Be Set By OEM'], ['sysserial' => '9ABCD02'], null, 'stored placeholder is not a serial'],
    [['sysserial' => '7XPOC01'], ['sysserial' => '000000000'], null, 'reported placeholder is not a serial'],
    [['sysserial' => '7XPOC01', 'mbserial' => '/7XPOC01/CN12/'], ['sysserial' => '7XPOC01', 'mbserial' => '/7XPOC01/CN99/'], null, 'board swap with a kept service tag still updates'],
    [['sysserial' => '7XPOC01', 'mbserial' => '/7XPOC01/CN12/'], ['sysserial' => '9ABCD02', 'mbserial' => '/7XPOC01/CN12/'], 'sysserial', 'system serial outranks a matching board serial'],
    [['sysserial' => 'To Be Set By OEM', 'mbserial' => '/7XPOC01/CN12/'], ['sysserial' => 'To Be Set By OEM', 'mbserial' => '/9ABCD02/CN34/'], 'mbserial', 'board serial decides when no system serial'],
    [['sysuuid' => '01234567-89ab-cdef-0123-456789abcdef'], ['sysuuid' => '11234567-89ab-cdef-0123-456789abcdef'], null, 'a UUID alone never contradicts'],
    [['caseasset' => 'A1'], ['caseasset' => 'B2'], null, 'an asset tag never contradicts'],
] as [$stored, $reported, $want, $label]) {
    $t->check(
        "contradicts: $label",
        SmbiosIdentity::contradicts($stored, $reported) === $want
    );
}

// 8. Register mode (forum 18319): a machine whose serial contradicts the
//    host its MAC belongs to is not that host. It is the host the firmware
//    names, or a new one. Without a contradiction it is enforce.
foreach ([
    ['register', 3, 0, true, 'new', 'contradicted, firmware names nobody: new host'],
    ['register', 3, 7, true, 'other', 'contradicted, firmware names another host: that host'],
    ['register', 3, 0, false, 'none', 'no contradiction: the MAC host, as enforce'],
    ['register', 3, 7, false, 'log', 'no contradiction: a known MAC is not overruled'],
    ['register', 0, 7, false, 'attach', 'MAC unknown, firmware unique: attach, as enforce'],
    ['register', 7, 7, true, 'none', 'firmware agrees with the MAC: the MAC host'],
    ['enforce', 3, 0, true, 'none', 'enforce ignores the contradiction'],
    ['log', 3, 0, true, 'none', 'log ignores the contradiction'],
    ['off', 3, 0, true, 'none', 'off ignores the contradiction'],
] as [$mode, $macID, $smbiosID, $clash, $want, $label]) {
    $t->check(
        "registration ($mode): $label",
        SmbiosIdentity::registrationAction($mode, $macID, $smbiosID, $clash) === $want
    );
}
$t->check('enforces: register', SmbiosIdentity::enforces('register'));
$t->check('enforces: enforce', SmbiosIdentity::enforces('enforce'));
$t->check('enforces: not log', !SmbiosIdentity::enforces('log'));

// 9. The generated MAC: locally administered, from the firmware, stable.
$laptop = ['sysuuid' => '4C4C4544-0042-3510-8051-B4C04F4B4D32', 'sysserial' => '4BQ5KM2'];
$mac = SmbiosIdentity::syntheticMac($laptop);
$t->check('syntheticMac: locally administered shape', (bool)preg_match('/^02(:[0-9a-f]{2}){5}$/', (string)$mac));
$t->check('syntheticMac: same firmware, same MAC', $mac === SmbiosIdentity::syntheticMac(['sysserial' => ' 4bq5km2 '] + $laptop));
$t->check('syntheticMac: other firmware, other MAC', $mac !== SmbiosIdentity::syntheticMac(['sysserial' => '7XPOC01'] + $laptop));
$t->check('syntheticMac: the asset tag is not used', $mac === SmbiosIdentity::syntheticMac(['caseasset' => 'LAB-12'] + $laptop));
$t->check('syntheticMac: no firmware, no MAC', null === SmbiosIdentity::syntheticMac(['sysserial' => 'To Be Set By OEM', 'caseasset' => 'LAB-12']));

// 10. What registration may store from an unauthenticated request.
$kept = SmbiosIdentity::storable([
    'sysuuid' => 'not-a-uuid',
    'sysserial' => '4BQ5KM2',
    'mbserial' => "/4BQ5KM2/CN\x01/",
    'caseasset' => 'None',
]);
$t->check('storable: a malformed UUID is dropped', !isset($kept['sysuuid']));
$t->check('storable: a serial is kept', ($kept['sysserial'] ?? null) === '4BQ5KM2');
$t->check('storable: a control character drops the field', !isset($kept['mbserial']));
$t->check('storable: a placeholder is dropped', !isset($kept['caseasset']));
$t->check('storable: a UUID is kept', isset(SmbiosIdentity::storable($laptop)['sysuuid']));
$fp = SmbiosIdentity::memoryFingerprint(['A1B2C3D4', 'E5F6A7B8']);
$t->check('storable: a 40-hex fingerprint is kept', (SmbiosIdentity::storable(['memserials' => $fp])['memserials'] ?? null) === $fp);
foreach ([
    'a serial', 'not hex', substr($fp, 0, 39), $fp . '0', strtoupper($fp), str_repeat('g', 40),
] as $bad) {
    $t->check('storable: memserials rejects "' . $bad . '"', !isset(SmbiosIdentity::storable(['memserials' => $bad])['memserials']));
}

// 11. The memory-module fingerprint (#2329).
$t->check('memoryFingerprint: 40 hex characters', (bool)preg_match('/^[0-9a-f]{40}$/', $fp));
$t->check('memoryFingerprint: order does not matter', $fp === SmbiosIdentity::memoryFingerprint(['E5F6A7B8', 'A1B2C3D4']));
$t->check('memoryFingerprint: case does not matter', $fp === SmbiosIdentity::memoryFingerprint(['a1b2c3d4', 'e5f6a7b8']));
$t->check('memoryFingerprint: a repeat counts once', $fp === SmbiosIdentity::memoryFingerprint(['A1B2C3D4', 'a1b2c3d4', 'E5F6A7B8']));
$t->check('memoryFingerprint: another set, another value', $fp !== SmbiosIdentity::memoryFingerprint(['A1B2C3D4', '99887766']));
$t->check(
    'memoryFingerprint: placeholders and empty slots are dropped',
    $fp === SmbiosIdentity::memoryFingerprint(['A1B2C3D4', 'Not Specified', '00000000', 'NO DIMM', '', ' ', 'E5F6A7B8'])
);
$t->check('memoryFingerprint: all placeholders, no fingerprint', '' === SmbiosIdentity::memoryFingerprint(['Not Specified', '00000000', 'NO DIMM', '']));
$t->check('memoryFingerprint: no serials, no fingerprint', '' === SmbiosIdentity::memoryFingerprint([]));
$t->check('memoryFingerprint: a string with CRLF lines', $fp === SmbiosIdentity::memoryFingerprint("A1B2C3D4\r\nE5F6A7B8\r\n"));
$t->check('memoryFingerprint: a string with LF lines', $fp === SmbiosIdentity::memoryFingerprint("E5F6A7B8\nA1B2C3D4"));
$t->check('memoryFingerprint: an empty string', '' === SmbiosIdentity::memoryFingerprint(''));
$eight = ['A1', 'B2', 'C3', 'D4', 'E5', 'F6', 'G7', 'H8'];
$t->check(
    'memoryFingerprint: 12 entries hash the same as their first 8',
    SmbiosIdentity::memoryFingerprint($eight) === SmbiosIdentity::memoryFingerprint(array_merge($eight, ['I9', 'J10', 'K11', 'L12']))
);
$t->check(
    'memoryFingerprint: the cap counts entries before the unusable are dropped',
    SmbiosIdentity::memoryFingerprint(['Not Specified', 'A1', 'B2', 'C3', 'D4', 'E5', 'F6', 'G7', 'H8'])
        === SmbiosIdentity::memoryFingerprint(['Not Specified', 'A1', 'B2', 'C3', 'D4', 'E5', 'F6', 'G7'])
);
$t->check('memoryFingerprint: a string of 12 lines is capped too', SmbiosIdentity::memoryFingerprint($eight) === SmbiosIdentity::memoryFingerprint(implode("\n", array_merge($eight, ['I9', 'J10', 'K11', 'L12']))));
$t->check(
    'memoryFingerprint: a non-printable byte and a dot hash the same',
    SmbiosIdentity::memoryFingerprint(["AB\x01CD"]) === SmbiosIdentity::memoryFingerprint(['AB.CD'])
        && SmbiosIdentity::memoryFingerprint(["AB\xC3\xA9"]) === SmbiosIdentity::memoryFingerprint(['AB..'])
);
$t->check('reported: memserials becomes the fingerprint', $fp === SmbiosIdentity::reported('memserials', ['A1B2C3D4', 'E5F6A7B8']));
$t->check('reported: memserials from a string', $fp === SmbiosIdentity::reported('memserials', "A1B2C3D4\nE5F6A7B8"));
$t->check('reported: another field is unchanged', ' ab ' === SmbiosIdentity::reported('sysserial', ' ab '));

// 12. A fingerprint is a tiebreaker only (#1902): it scores beside a UUID or
// a serial, never alone.
$other = SmbiosIdentity::memoryFingerprint(['99887766']);
$rows = [
    ['hostID' => 1, 'memserials' => $fp],
    ['hostID' => 2, 'memserials' => $other],
];
$t->check('pick: a unique fingerprint alone picks nothing', null === SmbiosIdentity::pick(SmbiosIdentity::usable(['memserials' => $fp]), $rows));
$shared = [['hostID' => 1, 'memserials' => $fp], ['hostID' => 2, 'memserials' => strtoupper($fp)]];
$t->check(
    'pick: a fingerprint two hosts share is a tie',
    null === SmbiosIdentity::pick(SmbiosIdentity::usable(['memserials' => $fp]), $shared)
);
// Positive control for the tie: the same rows, one host holds the fingerprint
// beside a matching board serial, so it picks that host.
$shared[0]['mbserial'] = 'BOARD-1';
$shared[1]['memserials'] = $other;
$t->check(
    'pick: the same rows, one holder of the fingerprint and the board serial, picks that host',
    1 === SmbiosIdentity::pick(SmbiosIdentity::usable(['memserials' => $fp, 'mbserial' => 'BOARD-1']), $shared)
);
// #1902: the fingerprint breaks a tie between hosts that share a serial.
$t->check(
    'pick: the fingerprint breaks a system-serial tie',
    1 === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['memserials' => $fp, 'sysserial' => 'SN-SHARED']),
        [
            ['hostID' => 1, 'sysserial' => 'SN-SHARED', 'memserials' => $fp],
            ['hostID' => 2, 'sysserial' => 'SN-SHARED', 'memserials' => $other],
        ]
    )
);
// #1902: the fingerprint and an asset tag together are still no identity.
$t->check(
    'pick: a fingerprint and an asset tag with no UUID or serial pick nothing',
    null === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['memserials' => $fp, 'caseasset' => 'TAG-ONE']),
        [['hostID' => 1, 'memserials' => $fp, 'caseasset' => 'TAG-ONE']]
    )
);
$uuidA = '4C4C4544-0042-3510-8051-B4C04F4B4D32';
$rows = [
    ['hostID' => 1, 'sysuuid' => $uuidA],
    ['hostID' => 2, 'sysuuid' => $uuidA, 'memserials' => $fp],
];
$t->check('pick: the UUID alone is a tie', null === SmbiosIdentity::pick(SmbiosIdentity::usable(['sysuuid' => $uuidA]), $rows));
$t->check('pick: fingerprint plus UUID beats the UUID alone', 2 === SmbiosIdentity::pick(SmbiosIdentity::usable(['sysuuid' => $uuidA, 'memserials' => $fp]), $rows));

// 13. Moved memory modules. The DIMMs of host 1 sit in a new machine B. The
// fingerprint then matches host 1, but B's serial is not host 1's, so the
// fingerprint scores nothing for host 1. Without this, B's agent with a valid
// token would auto-bind to host 1.
$reportB = SmbiosIdentity::usable(['memserials' => $fp, 'sysserial' => 'SERIAL-B']);
$t->check(
    'pick: moved modules, a differing stored system serial, pick nothing',
    null === SmbiosIdentity::pick($reportB, [['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'SERIAL-A']])
);
$t->check(
    'pick: moved modules, a differing stored board serial, pick nothing',
    null === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['memserials' => $fp, 'mbserial' => 'BOARD-B']),
        [['hostID' => 1, 'memserials' => $fp, 'mbserial' => 'BOARD-A']]
    )
);
// A shared system serial with a differing board serial is still another
// machine: hosts 1 and 3 share SN-X; B reports SN-X, its own board and host
// 1's modules. Under contradicts() the system serial decides alone, so host 1
// would score 2 against host 3's 1 and B would bind to host 1.
$t->check(
    'pick: moved modules, a shared system serial and a differing board serial, pick nothing',
    null === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['memserials' => $fp, 'sysserial' => 'SN-X', 'mbserial' => 'BOARD-B']),
        [
            ['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'SN-X', 'mbserial' => 'BOARD-A'],
            ['hostID' => 3, 'sysserial' => 'SN-X', 'mbserial' => 'BOARD-C'],
        ]
    )
);
// primaryMatch(): only a row that matches the UUID or a serial is a candidate,
// so MachineIdentity::resolve() does not call the answer ambiguous for a row
// found through the fingerprint or the asset tag alone (#1902).
$t->check(
    'primaryMatch: a row found only by moved modules is no candidate',
    false === SmbiosIdentity::primaryMatch($reportB, ['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'SERIAL-A'])
);
$t->check(
    'primaryMatch: a row found only by the fingerprint, with a blank stored serial, is no candidate',
    false === SmbiosIdentity::primaryMatch($reportB, ['hostID' => 1, 'memserials' => $fp, 'sysserial' => ''])
);
$t->check(
    'primaryMatch: a row found only by the asset tag is no candidate',
    false === SmbiosIdentity::primaryMatch(SmbiosIdentity::usable(['caseasset' => 'TAG-T']), ['hostID' => 1, 'caseasset' => 'TAG-T'])
);
$t->check(
    'primaryMatch: a matching serial makes the row a candidate, in any case',
    true === SmbiosIdentity::primaryMatch($reportB, ['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'serial-b'])
);
$t->check(
    'primaryMatch: a matching UUID makes the row a candidate',
    true === SmbiosIdentity::primaryMatch(
        SmbiosIdentity::usable(['sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-B']),
        ['hostID' => 1, 'sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-A']
    )
);
$t->check(
    'primaryMatch: a matching board serial makes the row a candidate',
    true === SmbiosIdentity::primaryMatch(SmbiosIdentity::usable(['mbserial' => 'BOARD-1']), ['hostID' => 1, 'mbserial' => 'BOARD-1'])
);
// pick() sees every row, so it counts every holder of the reported asset tag:
// a tag that two hosts hold scores nothing. Host 1 matches only the tag and
// the fingerprint, and still counts as a holder, so host 2's tag does not
// break the UUID tie with host 3.
$tagReport = SmbiosIdentity::usable(['sysuuid' => $uuidA, 'sysserial' => 'SER-B', 'caseasset' => 'TAG-T', 'memserials' => $fp]);
$tagRows = [
    ['hostID' => 1, 'sysserial' => 'SER-A', 'caseasset' => 'TAG-T', 'memserials' => $fp],
    ['hostID' => 2, 'sysuuid' => $uuidA, 'caseasset' => 'TAG-T'],
    ['hostID' => 3, 'sysuuid' => $uuidA],
];
$t->check(
    'pick: a tag two hosts hold breaks no UUID tie, though one holder is no candidate',
    null === SmbiosIdentity::pick($tagReport, $tagRows)
        && false === SmbiosIdentity::primaryMatch($tagReport, $tagRows[0])
);
$t->check(
    'pick: the serial comparison ignores case, so a case-only difference still picks',
    1 === SmbiosIdentity::pick($reportB, [['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'serial-b']])
);
// #1902: with a placeholder or empty stored serial, nothing proves a move,
// but the fingerprint is then the only match, and it never picks alone.
$t->check(
    'pick: the same fingerprint, a placeholder stored serial, picks nothing',
    null === SmbiosIdentity::pick($reportB, [['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'To Be Filled By O.E.M.']])
);
$t->check(
    'pick: the same fingerprint, an empty stored serial, picks nothing',
    null === SmbiosIdentity::pick($reportB, [['hostID' => 1, 'memserials' => $fp, 'sysserial' => '']])
);
$t->check(
    'pick: the same fingerprint, a matching serial, still picks',
    1 === SmbiosIdentity::pick($reportB, [['hostID' => 1, 'memserials' => $fp, 'sysserial' => 'SERIAL-B']])
);
// The four existing fields keep their behavior: a UUID match scores although
// the stored serial differs, and it still identifies the host alone.
$t->check(
    'pick: a UUID-only match is unaffected by a serial mismatch',
    1 === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['sysuuid' => $uuidA, 'sysserial' => 'SERIAL-B']),
        [['hostID' => 1, 'sysuuid' => $uuidA, 'sysserial' => 'SERIAL-A']]
    )
);
// UUID plus fingerprint with a serial mismatch: the UUID still scores one,
// the fingerprint scores nothing, so a host holding only the UUID ties it.
$t->check(
    'pick: only the fingerprint is withheld, the UUID still scores',
    1 === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-B']),
        [['hostID' => 1, 'sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-A']]
    )
);
$t->check(
    'pick: a withheld fingerprint leaves the UUID host tied with another UUID host',
    null === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-B']),
        [
            ['hostID' => 1, 'sysuuid' => $uuidA, 'memserials' => $fp, 'sysserial' => 'SERIAL-A'],
            ['hostID' => 2, 'sysuuid' => $uuidA, 'sysserial' => 'SERIAL-C']
        ]
    )
);

// #4546: an earlier version stored the HTML-escaped form. It is the same
// value as the plain one that a machine reports, in that direction only.
foreach ([
    ['A&B', 'A&B', true, 'plain'],
    ['A&amp;B', 'A&B', true, 'escaped by an earlier version'],
    ['a&amp;b', 'A&B', true, 'escaped, in another case'],
    ['&quot;1&#039; &lt;2&gt;', '"1\' <2>', true, 'every escaped character'],
    ['A&B', 'A&amp;B', false, 'the machine reports the escaped text'],
    ['A&amp;C', 'A&B', false, 'escaped, another serial'],
    ['A&amp;amp;B', 'A&B', false, 'escaped twice'],
    ['A&amp;B&amp;C', 'A&amp;B&C', true, 'an earlier version did not escape an entity again'],
    ["A&amp;\u{FFFD}", "A&\xFF", false, 'a byte that is not UTF-8'],
] as list($stored, $reported, $want, $label)) {
    $t->check("same: $label", $want === SmbiosIdentity::same($stored, $reported));
    $t->check(
        "contradicts: $label",
        $want === (null === SmbiosIdentity::contradicts(['sysserial' => $stored], ['sysserial' => $reported]))
    );
}
$t->check(
    'pick: an asset tag that two hosts hold, in two forms, breaks no tie',
    null === SmbiosIdentity::pick(
        SmbiosIdentity::usable(['sysuuid' => $uuidA, 'caseasset' => 'T&G']),
        [
            ['hostID' => 1, 'sysuuid' => $uuidA, 'caseasset' => 'T&G'],
            ['hostID' => 2, 'caseasset' => 'T&amp;G'],
            ['hostID' => 3, 'sysuuid' => $uuidA]
        ]
    )
);
// The inventory holds the plain text, so the host page and the report charts
// escape it.
$bad = '"><img src=x onerror=alert(1)>';
$t->check(
    'makeInput() escapes the value',
    false !== strpos(
        \FOG\Base\FOGPage::makeInput('form-control', 'sysserial', '', 'text', 'sysserial', $bad),
        'value="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;"'
    )
);
$chart = (string)\FOG\Base\FOGPage::renderChartPanel('c', 'T', ['labels' => [$bad]]);
$t->check(
    'renderChartPanel() puts no markup of a label in the page',
    false === strpos($chart, '<img') && false !== strpos($chart, '\u003Cimg')
);
$t->check(
    'pick: one serial on two hosts, plain and escaped, is a tie',
    null === SmbiosIdentity::pick(
        ['sysserial' => 'A&B'],
        [['hostID' => 1, 'sysserial' => 'A&B'], ['hostID' => 2, 'sysserial' => 'A&amp;B']]
    )
);
$t->check(
    'primaryMatch: an escaped serial is a match',
    SmbiosIdentity::primaryMatch(['sysserial' => 'A&B'], ['sysserial' => 'A&amp;B'])
    && !SmbiosIdentity::primaryMatch(['sysserial' => 'A&B'], ['sysserial' => 'A&amp;C'])
);
$t->check(
    'movedModules: an escaped serial is the same machine',
    !SmbiosIdentity::movedModules(['mbserial' => 'A&amp;B'], ['mbserial' => 'A&B'])
    && SmbiosIdentity::movedModules(['mbserial' => 'A&amp;C'], ['mbserial' => 'A&B'])
);
$t->check(
    'storedForms: both forms only where they differ',
    ['sysserial' => ['A&B', 'A&amp;B'], 'mbserial' => 'M1']
        === SmbiosIdentity::storedForms(['sysserial' => 'A&B', 'mbserial' => 'M1'])
);

$t->finish();
