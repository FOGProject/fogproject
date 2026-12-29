<?php
/**
 * The Certificates page is one card with tabs, and its table is a table.
 *
 * Three things are pinned, and they fail in three different ways.
 *
 * NOTHING SHIPS BEHIND A COLLAPSE. This page briefly rendered its longest
 * section as an AdminLTE `.collapsed-card`, and the content was unreachable:
 * AdminLTE binds the collapse toggle with
 * `document.querySelectorAll(...).forEach(el => el.addEventListener(...))`
 * once at DOMContentLoaded, it is NOT delegated, and FOG replaces the content
 * by AJAX on every sidebar click -- so a card arriving by navigation has no
 * handler on its toggle at all. It works only on a hard reload, which is
 * exactly what a static snapshot of the page is, which is how it passed
 * review. Bootstrap's own tab toggle IS delegated, which is why the house
 * pattern works where that did not. This asserts on the rendered page rather
 * than on a call site, so re-introducing it any other way still fails.
 *
 * THE EXPIRY BADGE is the only thing on the page that reads a certificate and
 * reaches a conclusion, so it is the only thing that can be silently wrong.
 * openssl's notAfter is GMT and the cell renders it with gmdate(); swapping
 * that for date() would relabel every row into FOG_TZ_INFO's zone -- the zone
 * rows are STORED in -- and, within a few hours of midnight, name the wrong
 * day. The zone check below runs from a zone BEHIND UTC so the two answers
 * land on different calendar days and a swap cannot pass.
 *
 * THE TABLE is pinned by the rows that the page hands to its script, not by
 * grepping for a <table>. The
 * page used to show the root's subject and fingerprint as prose in one card,
 * the imported root's in a second, and the other six slots in a table
 * carrying neither -- so "every present slot is one row, and every row
 * carries the fingerprint" is exactly the property that was missing. What the
 * script does with the rows is in certificate-table-js.test.sh.
 *
 * Usage: php tests/certificate-table.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('certificate-table');

$t = new FogChecks();

$expiry = new \ReflectionMethod(
    'FOG\\Pages\\FOGConfigurationPage',
    '_certExpiry'
);
$expiry->setAccessible(true);

/*
 * 1. The badge, at each of the three thresholds plus the unparseable case.
 *    30 days is the window every ACME client renews inside.
 */
$far = $expiry->invoke(null, ['not_after' => gmdate('M j H:i:s Y', time() + 400 * 86400) . ' GMT']);
$t->check(
    'a certificate a year out carries no badge',
    false === strpos($far, 'badge')
);

$soon = $expiry->invoke(null, ['not_after' => gmdate('M j H:i:s Y', time() + 10 * 86400) . ' GMT']);
$t->check(
    'one inside 30 days is amber',
    false !== strpos($soon, 'badge text-bg-warning')
);
$t->check(
    'and says how many days are left',
    false !== strpos($soon, '10 days left')
);

$gone = $expiry->invoke(null, ['not_after' => gmdate('M j H:i:s Y', time() - 86400) . ' GMT']);
$t->check(
    'an expired one is red',
    false !== strpos($gone, 'badge text-bg-danger')
);
$t->check(
    'and says so rather than showing a negative count',
    false !== strpos($gone, 'Expired')
        && false === strpos($gone, 'days left')
);

$junk = $expiry->invoke(null, ['not_after' => 'not a date at all']);
$t->check(
    'a date strtotime cannot read is shown verbatim, not dropped',
    false !== strpos($junk, 'not a date at all')
        && false === strpos($junk, 'badge')
);

/*
 * 2. The date is UTC. Run from a zone eight hours behind it against a
 *    notAfter half an hour after midnight, so date() and gmdate() disagree
 *    about the calendar day and only one of them can pass.
 */
$tz = date_default_timezone_get();
date_default_timezone_set('America/Los_Angeles');
$boundary = $expiry->invoke(null, ['not_after' => 'Jan  1 00:30:00 2030 GMT']);
date_default_timezone_set($tz);
$t->check(
    'the expiry date is rendered in UTC, not the server\'s display zone',
    false !== strpos($boundary, '2030-01-01')
        && false === strpos($boundary, '2029-12-31')
);

/*
 * 3. The table. A fixture in the helper's own shape: seven present slots,
 *    one absent, three self-signed.
 */
$cert = function ($slot, $selfSigned = false, $present = true) {
    return [
        'slot' => $slot,
        'present' => $present,
        'subject' => 'CN = subject-' . $slot,
        'issuer' => $selfSigned ? 'CN = subject-' . $slot : 'CN = issuer-' . $slot,
        'not_after' => 'Jul 30 09:12:44 2035 GMT',
        'sha256' => 'AA:FINGERPRINT:' . strtoupper($slot),
        'self_signed' => $selfSigned,
        'count' => 1
    ];
};
$status = [
    'certificates' => [
        $cert('root', true),
        $cert('webca'),
        $cert('webchain'),
        $cert('anchor', true),
        $cert('vhost'),
        $cert('commleaf'),
        $cert('sbca', false, false),
        $cert('externalroot', true)
    ]
];

// FOGPage's constructor fires PAGES_WITH_OBJECTS, which reaches
// Route::getIds() and dereferences FOGBase::$DB. Nothing below queries
// anything -- the fake exists only so the page can be constructed.
FogTestHarness::fakeDb();
$page = new \FOG\Pages\FOGConfigurationPage();

$invoke = function ($method, array $args) use ($page) {
    $m = new \ReflectionMethod('FOG\\Pages\\FOGConfigurationPage', $method);
    $m->setAccessible(true);
    return (string) $m->invokeArgs($page, $args);
};

$html = $invoke('_certificateChain', [$status]);

$t->check(
    'the present slots render as one table',
    1 === substr_count($html, '<table')
);
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
$table = $dom->getElementById('certificate-table');
$rows = json_decode($table ? $table->getAttribute('data-rows') : '', true) ?: [];
$t->check(
    'each present slot is one row, in the order of the page, and the absent one is not a row',
    ['root', 'webca', 'webchain', 'anchor', 'vhost', 'commleaf', 'externalroot'] === array_column($rows, 'slot')
);
$t->check(
    'one Download button for the whole table, and it starts off',
    1 === substr_count($html, '<button')
        && 1 === preg_match(
            '/<button id="certificate-download" class="btn btn-primary float-end"[^>]*'
            . ' disabled="disabled" data-hint="Select a certificate first">Download</',
            $html
        )
);
$t->check(
    'and no link, in the page or in a row',
    false === strpos($html, '<a ')
        && false === strpos($html . json_encode($rows, JSON_UNESCAPED_SLASHES), 'certificatedownload')
);
foreach ($rows as $row) {
    $t->check(
        'the ' . $row['slot'] . ' row carries its fingerprint, its subject, its name and its description',
        'AA:FINGERPRINT:' . strtoupper($row['slot']) === $row['sha256']
            && 'CN = subject-' . $row['slot'] === $row['subject']
            && '' !== $row['name'] && '' !== $row['about']
    );
    $t->check(
        'the ' . $row['slot'] . ' row says who signed it, or that it signed itself',
        [in_array($row['slot'], ['root', 'anchor', 'externalroot'], true)
            ? 'Self-signed' : 'Issued by CN = issuer-' . $row['slot']] === $row['notes']
    );
    $t->check(
        'the ' . $row['slot'] . ' row has the cell of _certExpiry() and its time',
        '<small class="text-nowrap">2035-07-30</small>' === $row['expires']
            && gmmktime(9, 12, 44, 7, 30, 2035) === $row['expiresAt']
    );
}

// A subject comes from a file that somebody made. e() keeps an entity that is
// there already, so without JSON_HEX_AMP the &quot; would end the JSON string.
$odd = 'CN = <b>x</b> &quot;&amp;" \'\\';
$hostile = $invoke('_certificateChain', [[
    'certificates' => [
        ['subject' => $odd, 'issuer' => $odd, 'not_after' => 'no date', 'count' => 3] + $cert('webchain')
    ]
]]);
@$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $hostile . '</body>');
$row = json_decode($dom->getElementById('certificate-table')->getAttribute('data-rows'), true)[0] ?? [];
$t->check(
    'a subject and an issuer with tags, quotes and entities arrive unchanged',
    $odd === ($row['subject'] ?? null)
        && ['Issued by ' . $odd, '3 certificates in this file'] === ($row['notes'] ?? null)
        && false === strpos($hostile, '<b>')
);
$t->check(
    'a date that FOG cannot read has no time to sort by',
    array_key_exists('expiresAt', $row) && null === $row['expiresAt'] && '<small>no date</small>' === $row['expires']
);
$t->check(
    'with the helper but no certificate there is no table and no button',
    '' === $invoke('_certificateChain', [['certificates' => [$cert('sbca', false, false)]]])
);

/*
 * 4. Every section is a tab BODY, not a card it echoes for itself -- that is
 *    what lets certificates() drop a tab whose content is empty rather than
 *    render an empty pane. A storage node has no helper, so on one of those
 *    three of the four sections have nothing to say.
 */
$t->check(
    'the chain builder returns its body rather than echoing it',
    '' !== $html && false !== strpos($html, '<table')
);
foreach (
    [
        '_certificateChain' => [null],
        '_certificateExternalRoot' => [null, true],
        '_certificatePreferences' => [null, true]
    ] as $method => $args
) {
    $t->check(
        $method . ' has nothing to show without the helper',
        '' === $invoke($method, $args)
    );
}
$t->check(
    '_certificateOwnPki still does -- it needs no helper',
    '' !== $invoke('_certificateOwnPki', [null])
);

/*
 * 4b. The alarm. Its whole job is to fire when the web tier can open a key
 *     it must not, and to stay quiet for the two keys that are MEANT to be
 *     readable -- the client communication key, which certDecrypt() opens on
 *     every fog-client handshake, and the vhost key once an ACME renewal
 *     owns it. Flagging those would report a correct install as a breach,
 *     which is the failure that makes an alarm get ignored.
 */
$readable = __FILE__;
$t->check(
    'a readable key the installer should have locked down raises the alarm',
    false !== strpos(
        $invoke('_certificateKeyExposure', [[
            'private_keys' => [
                ['label' => 'Root CA private key', 'path' => $readable]
            ]
        ]]),
        'Private keys are readable by the web server'
    )
);
$t->check(
    'a key that is meant to be readable does not',
    '' === $invoke('_certificateKeyExposure', [[
        'private_keys' => [
            [
                'label' => 'Client communication key',
                'path' => $readable,
                'expect_readable' => true
            ]
        ]
    ]])
);
$t->check(
    'and a key that is not there at all does not',
    '' === $invoke('_certificateKeyExposure', [[
        'private_keys' => [
            ['label' => 'Root CA private key', 'path' => '/nonexistent/ca.key']
        ]
    ]])
);

/*
 * 5. The page itself, in whichever of its two shapes this host is in.
 *
 *    Which one is not a choice: _pkiStatus() returns null where the helper is
 *    absent -- no sudoers rule for whoever runs the suite, which is a bare CI
 *    runner and is also the storage-node shape -- and a status array on a
 *    server that has actually been installed, which is every FOG developer's
 *    own box. This block used to assert the absent shape unconditionally, so
 *    it passed on CI and reported two failures to anyone running the suite on
 *    a working install: no warning to find, and a chain tab that legitimately
 *    has content.
 *
 *    Branching rather than skipping. The card, the tab wiring and the
 *    collapse ban are the same either way and are asserted once; only the
 *    warning and the chain tab differ, and each shape is a real gate in the
 *    environment that produces it.
 */
$pkiStatus = new \ReflectionMethod(
    'FOG\\Pages\\FOGConfigurationPage',
    '_pkiStatus'
);
$pkiStatus->setAccessible(true);
$helperPresent = null !== $pkiStatus->invoke(null);

ob_start();
$page->certificates();
$rendered = (string) ob_get_clean();

$t->check(
    'the page is a card with tabs, like every other management page',
    false !== strpos($rendered, 'nav nav-tabs')
);
$t->check(
    'each section is a tab pane',
    false !== strpos($rendered, 'id="pki-own"')
        && false !== strpos($rendered, 'data-bs-toggle="tab"')
);
if ($helperPresent) {
    $t->check(
        'with the helper present the chain section has content, so it is a tab',
        false !== strpos($rendered, 'id="pki-chain"')
    );
    $t->check(
        'and the missing-helper warning is NOT rendered',
        false === strpos($rendered, 'helper is not installed')
    );
} else {
    $t->check(
        'a section with nothing to show is not an empty tab',
        false === strpos($rendered, 'id="pki-chain"')
    );
    $t->check(
        'the missing-helper warning is rendered',
        false !== strpos($rendered, 'helper is not installed')
    );
    $t->check(
        'and it is ABOVE the tabs, not behind one of them',
        strpos($rendered, 'helper is not installed')
            < strpos($rendered, 'nav nav-tabs')
    );
}
$t->check(
    'nothing on the page ships behind a collapse an AJAX visit cannot open',
    false === strpos($rendered, 'collapsed-card')
);

/*
 * 6. The netboot transport row. A SWITCH, like the three above it, because the
 *    yes/no it actually asks is "forced to https, or left to derive" -- not
 *    which of two transports, which is what it used to render.
 *
 *    That distinction is the bug, not a preference. _resolveNetbootProto()
 *    derives the transport on every run UNLESS BOOT_url_proto_forced is yes,
 *    and both http and https set that flag when the installer reads them. So a
 *    control offering only those two was a one-way door: a server deriving
 *    https from a public certificate was pinned by the first interaction and
 *    never derived again. Off posts `auto`, which clears the force.
 *
 *    Checked state and displayed state are asserted SEPARATELY at each of the
 *    four combinations, because they are different facts that happen to
 *    coincide in one of them: derived-https and forced-https are the same
 *    transport and only one of them is a choice.
 */
$prefsOf = function (array $prefs, $mayEdit = true) use ($invoke) {
    return $invoke('_certificatePreferences', [['preferences' => $prefs], $mayEdit]);
};
// Scoped to the transport input's own tag. `checked` appears on whichever of
// the other three switches is on, so a substring test over the whole body
// would answer about the wrong control.
$switchOn = function ($html) {
    return 1 === preg_match('/id="BOOT_url_proto"[^>]*\schecked/', $html);
};

$derivedHttp = $prefsOf(['BOOT_url_proto' => 'http', 'BOOT_url_proto_forced' => 'no']);
$t->check(
    'the netboot transport is a switch, not a select or a radio group',
    false !== strpos($derivedHttp, 'id="BOOT_url_proto" data-key="BOOT_url_proto"')
        && false === strpos($derivedHttp, '<select')
        && false === strpos($derivedHttp, 'type="radio"')
);
$t->check(
    'it is the fourth switch, sharing the class the other three post through',
    4 === substr_count($derivedHttp, 'class="form-check-input pki-pref"')
        && 4 === substr_count($derivedHttp, 'form-check form-switch')
);
$t->check(
    'the setting is named for the force it performs',
    false !== strpos($derivedHttp, 'Force netboot over HTTPS')
);
$t->check(
    'a derived http is off, and says it was derived',
    !$switchOn($derivedHttp)
        && false !== strpos($derivedHttp, 'currently http (derived)')
);

// The case the old control could not express: https is in effect, and nobody
// chose it. A switch that read the transport alone would render this ON and
// then pin it the moment anyone touched it.
$derivedHttps = $prefsOf([
    'BOOT_url_proto' => 'https',
    'BOOT_url_proto_forced' => 'no',
    'PKI_web_cert_publicly_trusted' => 'yes'
]);
$t->check(
    'a DERIVED https is off, not on -- nobody forced it',
    !$switchOn($derivedHttps)
);
$t->check(
    'and it names the setting it was derived from',
    false !== strpos($derivedHttps, 'currently https (derived from the public CA setting above)')
);

$forcedHttps = $prefsOf(['BOOT_url_proto' => 'https', 'BOOT_url_proto_forced' => 'yes']);
$t->check(
    'a FORCED https is the only state that renders on',
    $switchOn($forcedHttps)
        && false !== strpos($forcedHttps, 'currently https (forced)')
);

// Reachable from the CLI, never from this page -- but it still has to render
// truthfully when the installer put it there.
$forcedHttp = $prefsOf(['BOOT_url_proto' => 'http', 'BOOT_url_proto_forced' => 'yes']);
$t->check(
    'a forced http renders off and says it was forced',
    !$switchOn($forcedHttp)
        && false !== strpos($forcedHttp, 'currently http (forced)')
);

$t->check(
    'a caller without system.pki gets all four switches disabled',
    4 === substr_count($prefsOf(['BOOT_url_proto' => 'http'], false), ' disabled')
);

$t->finish();
