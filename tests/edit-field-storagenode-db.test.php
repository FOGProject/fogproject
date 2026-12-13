<?php
/**
 * Every tag on a storage node edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time. For
 * each tab form of the storage node edit page, on two fixtures (every box
 * checked and the node the group's master, and every box unchecked):
 *
 * - the form as rendered is posted: it writes nothing, to the node row, to the
 *   sibling node or to any other table;
 * - for each element that carries data-fog-field, the form is posted with that
 *   one element changed, and the raw SQL of the edited row must show that
 *   exactly the tagged column changed;
 * - for each element that carries data-fog-no-field, the same, and nothing may
 *   change but the column the page's allowlist names (pass writes ngmPass and
 *   apikey writes ngmKey; they are secrets, and Redaction treats both model
 *   keys as redacted).
 *
 * The save checks that the node answers before it saves: it asks
 * FOGURLRequests::isAvailable($ip, 30, $sshPort), and a node that answers is
 * logged in to over SSH. This test seeds the node at 127.0.0.1 with an SSH port
 * nothing listens on, and posts only closed loopback addresses and ports, so
 * the probe fails at once and the page reports a warning. A counting stand-in
 * replaces FOGSSH, and the test asserts that no SSH connect happened.
 *
 * Making a node the master also clears the master flag of its group's other
 * nodes. That is a write to the SIBLING row, not to the edited row, so the
 * edited row is checked on its own and the sibling write is asserted apart.
 *
 * The Addresses tab writes nodeAddresses rows, not the node: each of its
 * elements opts out, and none may change the node row.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_storagenode_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-storagenode-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Redaction;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field storagenode DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('storagenode');
$t = new FogChecks();

/**
 * The real storage node page, stubbed as EfdPageStub says.
 */
class EfnPage extends \FOG\Pages\StorageNodeManagement
{
    use EfdPageStub;
}

/**
 * An SSH client that never connects: it counts the attempt and fails. The
 * save must not reach it, because the probe before it fails.
 */
class EfnCountingSsh extends \FOG\Net\FOGSSH
{
    public static $connects = 0;
    /**
     * @return object|false
     */
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$connects++;
        return false;
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new EfnCountingSsh());
// The real probe, as the page runs it: a node's online state and the save's
// reachability check both call isAvailable(), which opens a socket. Every
// address in this test is a closed loopback port, so each answer is a refusal.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());

/**
 * A loopback TCP port nothing listens on: bind port 0, read it, close it.
 *
 * @return int
 */
function efnClosedPort()
{
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}

/**
 * Keep a port closed: if something listens on it now, pick another.
 *
 * Another test running in parallel can bind a port this one freed, so a port
 * that was closed when it was picked may not be closed at the post. The
 * check is the one the page's probe makes: a connection to it is refused.
 *
 * @param int $port the port, replaced when it is no longer closed
 * @param int $not  a port the new one must differ from, or 0
 *
 * @return void
 */
function efnEnsureClosed(&$port, $not = 0)
{
    for ($try = 0; $try < 20; $try++) {
        $client = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 1);
        if (false === $client && $port !== $not) {
            return;
        }
        if (false !== $client) {
            fclose($client);
        }
        $port = efnClosedPort();
    }
    throw new \RuntimeException('no closed loopback port found');
}
$seedPort = efnClosedPort();
$otherPort = efnClosedPort();
efnEnsureClosed($otherPort, $seedPort);

// The model key each input name must declare on the General tab.
const EFN_KEY = [
    'storagenode' => 'name',
    'description' => 'description',
    'storagegroupID' => 'storagegroupID',
    'ip' => 'ip',
    'webroot' => 'webroot',
    'maxClients' => 'maxClients',
    'sshport' => 'sshport',
    'ftpport' => 'ftpport',
    'isMaster' => 'isMaster',
    'isEnabled' => 'isEnabled',
    'isGraphEnabled' => 'isGraphEnabled',
    'serveHttps' => 'serveHttps',
    'pullHttps' => 'pullHttps',
    'graphcolor' => 'graphcolor',
    'interface' => 'interface',
    'bandwidth' => 'bandwidth',
    'imagingBudget' => 'imagingBudget',
    'bitrate' => 'bitrate',
    'helloInterval' => 'helloInterval',
    'path' => 'path',
    'ftppath' => 'ftppath',
    'snapinpath' => 'snapinpath',
    'sslpath' => 'sslpath',
    'user' => 'user',
];
// The opt-outs on the General tab: input name => the keys a change may write.
// Both are secrets, and each writes only its own column.
const EFN_OPTOUT = [
    'pass' => ['pass'],
    'apikey' => ['key'],
];
// The sibling tables a node edit may write, apart from the node row: the
// audit row of a write. Nothing else. The Addresses tab may also write its own.
const EFN_SIBLINGS = ['history'];
const EFN_ADDRESS_SIBLINGS = ['history', 'nodeAddresses'];

/**
 * The fixtures: two groups, the edited node (id 1) and a sibling node (id 2)
 * in the same group, and one stored extra address of the edited node.
 *
 * @param \PDO $pdo     the connection
 * @param bool $checked true: every box checked and the node the master, the
 *                      sibling not; false: every box unchecked, the sibling
 *                      the master
 * @param int  $sshPort the closed port the node is seeded with
 *
 * @return void
 */
function efnSeed(\PDO $pdo, $checked, $sshPort)
{
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec('DELETE FROM `nfsGroups`');
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'efgroup1'), (2, 'efgroup2')");
    $q = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmMemberDescription`, `ngmIsMasterNode`,'
        . ' `ngmGroupID`, `ngmRootPath`, `ngmSSLPath`, `ngmFTPPath`, `ngmMaxBitrate`, `ngmHelloInterval`,'
        . ' `ngmGraphColor`, `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmMaxClients`,'
        . ' `ngmBandwidthLimit`, `ngmUser`, `ngmPass`, `ngmKey`, `ngmInterface`, `ngmGraphEnabled`,'
        . ' `ngmWebroot`, `ngmSshPort`, `ngmFtpPort`, `ngmImagingBudget`, `ngmTlsPin`, `ngmServeHttps`,'
        . ' `ngmPullHttps`) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $on = $checked ? 1 : 0;
    $q->execute([
        1, 'efnode', 'original description', (string)$on, '/images', '/opt/fog/pki/client', '/images',
        '100m', '300', 'FFFFFF', '/opt/fog/snapins', (string)$on, '127.0.0.1', 10, 100, 'efuser',
        'efpass', 'efkey', 'eth0', $on, '/fog', $sshPort, 2121, 5, 'tlspin-abc', $on, $on
    ]);
    // The sibling: the group's master when the edited node is not.
    $q->execute([
        2, 'efsibling', 'sibling', (string)(1 - $on), '/images', '/opt/fog/pki/client', '/images',
        '100m', '300', 'FFFFFF', '/opt/fog/snapins', '1', '127.0.0.1', 10, 100, 'efuser',
        'efpass', '', 'eth0', 1, '/fog', $sshPort, 21, 0, '', 0, 0
    ]);
    $pdo->exec(
        "INSERT INTO `nodeAddresses` (`naID`, `naStorageNodeID`, `naAddress`, `naFamily`, `naInterface`)"
        . " VALUES (1, 1, '2001:db8::10', 6, 'eth0')"
    );
}

/**
 * One row of the sibling node, raw.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function efnSiblingRow(\PDO $pdo)
{
    $row = $pdo->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 2')->fetch(\PDO::FETCH_ASSOC);
    return false === $row ? [] : $row;
}

/**
 * Run one post on a fresh fixture and read what changed.
 *
 * @param \PDO   $pdo     the connection
 * @param bool   $checked the fixture
 * @param string $tab     the tab id
 * @param array  $post    the POST fields
 *
 * @return array [status, error, changed node columns, changed sibling-node
 *               columns, changed other tables, ssh connects]
 */
function efnPost(\PDO $pdo, $checked, $tab, array $post)
{
    global $seedPort, $otherPort;
    // Re-checked before every post group (see efnEnsureClosed()).
    efnEnsureClosed($seedPort, $otherPort);
    efnSeed($pdo, $checked, $seedPort);
    $before = efdRow($pdo, 'nfsGroupMembers', 'ngmID');
    $sibling = efnSiblingRow($pdo);
    $others = efdSiblings($pdo, 'nfsGroupMembers');
    EfnCountingSsh::$connects = 0;
    list($status, $error) = efdPost(EfnPage::class, 'storagenode', $tab, efdBrowserPost($post));
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'nfsGroupMembers', 'ngmID')),
        efdChangedColumns($sibling, efnSiblingRow($pdo)),
        efdSiblingDiff($others, efdSiblings($pdo, 'nfsGroupMembers')),
        EfnCountingSsh::$connects
    ];
}

/**
 * The tab forms of the rendered page.
 *
 * @return array tab id => \DOMElement form
 */
function efnForms()
{
    $out = [];
    foreach (efdForms(efdParse(efdRender(EfnPage::class, 'storagenode')), 'storagenode') as list($tab, $form)) {
        $out[$tab] = $form;
    }
    return $out;
}

$map = efdKeys('StorageNode');
// One throwaway post first, so the first request's own writes are not an
// edit's (see the printer test).
efnSeed($pdo, true, $seedPort);
$warm = efnForms();
foreach ($warm as $warmTab => $warmForm) {
    efnPost($pdo, true, $warmTab, efdDefaults(efdElements($warmForm)));
}

// A value the page accepts, per name. Every ip and port is closed on loopback.
$known = [
    'storagenode' => 'efnode-changed',
    'description' => 'changed description',
    'ip' => '127.0.0.2',
    'webroot' => '/fog2',
    'maxClients' => function ($current) {
        return (string)((int)$current + 1);
    },
    'sshport' => function () use (&$otherPort, &$seedPort) {
        efnEnsureClosed($otherPort, $seedPort);
        return (string)$otherPort;
    },
    'ftpport' => '2122',
    'graphcolor' => 'AABBCC',
    'interface' => 'eth1',
    'bandwidth' => function ($current) {
        return (string)((int)$current + 1);
    },
    'imagingBudget' => function ($current) {
        return (string)((int)$current + 1);
    },
    'bitrate' => '200m',
    'helloInterval' => function ($current) {
        return (string)((int)$current + 1);
    },
    'path' => '/images2/',
    'ftppath' => '/images2/',
    'snapinpath' => '/opt/fog/snapins2/',
    'sslpath' => '/opt/fog/pki/client2/',
    'user' => 'efuser2',
    // No edge spaces: pass is trimmed on save.
    'pass' => 'efpass2',
    'apikey' => 'efkey2',
];

foreach ([true, false] as $checked) {
    $state = $checked ? 'checked' : 'unchecked';
    efnSeed($pdo, $checked, $seedPort);
    $forms = efnForms();
    $t->check("$state: the page has a general form and an addresses form", isset($forms['storagenode-general'], $forms['storagenode-addresses']));
    $t->check(
        "$state: the page has no form for the unrendered tabs",
        !isset($forms['storagenode-info']) && !isset($forms['storagenode-version'])
    );

    // The disabled TLS pin is shown, never posted, and opts out.
    $doc = efdParse(efdRender(EfnPage::class, 'storagenode'));
    $pin = $doc->getElementById('tlsPin');
    $t->check(
        "$state: the TLS pin is disabled and carries the opt-out and no key",
        null !== $pin && $pin->hasAttribute('disabled') && $pin->hasAttribute('data-fog-no-field')
        && !$pin->hasAttribute('data-fog-field')
    );

    // 1. Every form as rendered writes nothing, to the node, the sibling or
    // another table. The general form saves (202) and warns that the node
    // did not answer; the addresses form is a create form, refused empty.
    foreach ($forms as $tab => $form) {
        $rows = efdElements($form);
        list($status, $error, $changed, $sib, $other, $connects) = efnPost($pdo, $checked, $tab, efdDefaults($rows));
        $isGeneral = 'storagenode-general' === $tab;
        $t->check(
            "$state $tab: the form as rendered " . ($isGeneral ? 'saves (202) and ' : '') . 'writes nothing'
            . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '')
            . ('' !== $error ? " [$status $error]" : ''),
            [] === $changed && ($isGeneral ? 202 === $status : true)
        );
        $t->check(
            "$state $tab: the form as rendered writes no sibling node and no other table"
            . ($sib ? ' [sibling ' . implode(',', $sib) . ']' : '')
            . ($other ? ' [' . implode(',', $other) . ']' : ''),
            [] === $sib && [] === array_diff($other, EFN_SIBLINGS)
        );
        $t->check("$state $tab: the form as rendered opens no SSH connection", 0 === $connects);
    }

    // 2. Each element of the General form.
    $rows = efdElements($forms['storagenode-general']);
    $seenNames = [];
    foreach ($rows as $i => $r) {
        $el = $r['el'];
        $seenNames[$r['name']] = true;
        $tag = $el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : null;
        $optout = $el->hasAttribute('data-fog-no-field');
        $label = "$state: changing " . $r['name'];
        if (null === $tag && !$optout) {
            $t->check("$label: the element carries neither tag", false);
            continue;
        }
        list($status, $error, $changed, $sib, $other, $connects) = efnPost(
            $pdo,
            $checked,
            'storagenode-general',
            efdChanged($rows, $i, $known)
        );
        $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if (null !== $tag) {
            $want = efdColumns([$tag], $map);
            $t->check("$label writes exactly " . implode(',', $want) . " ($tag)$shown", 202 === $status && $want === $changed);
            $t->check(
                "$label: the tag is the one this test expects for the name",
                (EFN_KEY[$r['name']] ?? null) === $tag
            );
        } else {
            $allowed = isset(EFN_OPTOUT[$r['name']]) ? efdColumns(EFN_OPTOUT[$r['name']], $map) : null;
            $t->check(
                "$label (opt-out) writes only its allowlisted column$shown",
                null !== $allowed && 202 === $status && $allowed === $changed
            );
        }
        // The sibling node: only the master box, turned on, clears the
        // group's other master. Nothing else touches it.
        $wantSibling = ('isMaster' === $r['name'] && !$checked) ? ['ngmIsMasterNode'] : [];
        $t->check(
            "$label: the sibling node " . ($wantSibling ? 'loses its master flag, and only that' : 'is untouched')
            . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            $wantSibling === $sib
        );
        $t->check(
            "$label writes no other table but the audit row" . ($other ? ' [' . implode(',', $other) . ']' : ''),
            [] === array_diff($other, EFN_SIBLINGS)
        );
        $t->check("$label opens no SSH connection (the probe fails first)", 0 === $connects);
    }
    foreach (array_merge(array_keys(EFN_KEY), array_keys(EFN_OPTOUT)) as $name) {
        $t->check("$state: the general form posts an element named $name", isset($seenNames[$name]));
    }
    // The disabled pin is not in the rows: it posts nothing.
    $t->check("$state: the general form posts no element named tlsPin", !isset($seenNames['tlsPin']));

    // 3. The Addresses tab: every element opts out and the node row never
    // changes. A new address, posted whole, writes a nodeAddresses row only.
    $arows = efdElements($forms['storagenode-addresses']);
    $aSeen = [];
    foreach ($arows as $i => $r) {
        $aSeen[$r['name']] = true;
        $el = $r['el'];
        $t->check(
            "$state addresses: " . $r['name'] . ' carries the opt-out and no key',
            $el->hasAttribute('data-fog-no-field') && !$el->hasAttribute('data-fog-field')
        );
        $post = efdChanged($arows, $i, ['address' => '2001:db8::99']);
        list($status, $error, $changed, $sib, $other, $connects) = efnPost($pdo, $checked, 'storagenode-addresses', $post);
        $t->check(
            "$state addresses: changing " . $r['name'] . ' writes nothing to the node'
            . ($changed ? ' [' . implode(',', $changed) . ']' : ''),
            [] === $changed && [] === $sib
        );
        $t->check(
            "$state addresses: changing " . $r['name'] . ' writes no table but nodeAddresses and the audit row'
            . ($other ? ' [' . implode(',', $other) . ']' : ''),
            [] === array_diff($other, EFN_ADDRESS_SIBLINGS)
        );
    }
    foreach (['addressaction', 'address', 'interface', 'removeaddresses[]'] as $name) {
        $t->check("$state addresses: the form posts an element named $name", isset($aSeen[$name]));
    }
}

// 4. The two secrets: each is redacted by name, and a change to each writes
// only its own column (proved element by element above).
$node = new \FOG\Items\StorageNode();
foreach (['pass', 'key'] as $secret) {
    $t->check(
        "Redaction treats the StorageNode $secret key as redacted",
        1 === Redaction::values($node, $secret, 'old', 'new')['redacted']
    );
}

// 5. The Addresses tab writes only its own rows: add one, then remove it.
efnSeed($pdo, true, $seedPort);
list($status, $error, $changed, , $other) = efnPost(
    $pdo,
    true,
    'storagenode-addresses',
    ['addressaction' => 'add', 'address' => '2001:db8::99', 'interface' => 'eth9']
);
$t->check(
    'addresses: a new address saves (202) and changes no column of the node' . ('' !== $error ? " [$status $error]" : ''),
    202 === $status && [] === $changed
);
$t->check(
    'addresses: a new address writes the nodeAddresses table',
    in_array('nodeAddresses', $other, true)
);
$t->check(
    'addresses: a new address writes no table but nodeAddresses and its audit row [' . implode(',', $other) . ']',
    [] === array_diff($other, EFN_ADDRESS_SIBLINGS)
);
// A throwaway remove first: the first delete registers its hook event row.
efnPost($pdo, true, 'storagenode-addresses', ['addressaction' => 'remove', 'removeaddresses[]' => ['1']]);
list($status, $error, $changed, , $other) = efnPost(
    $pdo,
    true,
    'storagenode-addresses',
    ['addressaction' => 'remove', 'removeaddresses[]' => ['1']]
);
$t->check(
    'addresses: removing an address writes only the nodeAddresses table'
    . ('' !== $error ? " [$status $error]" : '') . ' [' . $status . ' ' . implode(',', $changed) . ' / ' . implode(',', $other) . ']',
    202 === $status && [] === $changed && in_array('nodeAddresses', $other, true)
    && [] === array_diff($other, EFN_ADDRESS_SIBLINGS)
);

// 6. A refused save leaves the group's master alone (the GH-1830 pattern).
// The page loads, another user then changes the client limit, and this user
// turns the master box on and changes the same limit to another value: the
// save is refused with a 409. The old code demoted the sibling master before
// the save, so the group was left with no master.
efnEnsureClosed($seedPort, $otherPort);
efnSeed($pdo, false, $seedPort);
$staleBase = efdBaseline(EfnPage::class, 'storagenode');
$maxCol = $map['maxClients'];
$pdo->exec("UPDATE `nfsGroupMembers` SET `$maxCol` = `$maxCol` + 5 WHERE `ngmID` = 1");
$general = efnForms()['storagenode-general'];
$conflictPost = [
    'maxClients' => '99',
    'isMaster' => 'on',
    'pass' => 'efpass-posted',
    'apikey' => 'efkey-posted',
    'fog_base' => json_encode($staleBase)
] + efdDefaults(efdElements($general));
$nodeBefore = efdRow($pdo, 'nfsGroupMembers', 'ngmID');
$siblingBefore = efnSiblingRow($pdo);
$othersBefore = efdSiblings($pdo, 'nfsGroupMembers');
EfnCountingSsh::$connects = 0;
$GLOBALS['efd_last_body'] = '';
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost($conflictPost));
$body = (string)$GLOBALS['efd_last_body'];
$t->check("conflict: a stale baseline with the master box on answers 409 [$status $error]", 409 === $status);
$t->check(
    'conflict: the node row is unchanged',
    [] === efdChangedColumns($nodeBefore, efdRow($pdo, 'nfsGroupMembers', 'ngmID'))
);
$t->check(
    'conflict: the sibling master row is unchanged',
    [] === efdChangedColumns($siblingBefore, efnSiblingRow($pdo))
);
$t->check(
    'conflict: the sibling is still the master of the group',
    '1' === (string)efnSiblingRow($pdo)[$map['isMaster']]
);
$othersWritten = efdSiblingDiff($othersBefore, efdSiblings($pdo, 'nfsGroupMembers'));
$t->check(
    'conflict: no table is written but the activity log and the failure hook event [' . implode(',', $othersWritten) . ']',
    [] === array_diff($othersWritten, ['history', 'hookEvents'])
);
$t->check('conflict: the response names the client limit', false !== strpos($body, 'maxClients'));
foreach (['efpass-posted', 'efkey-posted', 'efpass', 'efkey'] as $secret) {
    $t->check("conflict: the response body does not hold the secret '$secret'", false === strpos($body, $secret));
}

$t->finish();
