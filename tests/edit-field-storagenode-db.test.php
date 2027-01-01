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
 *   change but the column the page's allowlist names (none on General since
 *   #2765: pass writes ngmPass and apikey writes ngmKey as declared, write-only
 *   secrets, and Redaction treats both model keys as redacted).
 *
 * The save checks that the node answers before it saves: it asks
 * FOGURLRequests::isAvailable($ip, 30, $sshPort), and a node that answers is
 * logged in to over SSH. This test seeds the node at 127.0.0.1 with an SSH port
 * nothing listens on, and posts only closed loopback addresses and ports, so
 * the probe fails at once and the page reports a warning. A counting stand-in
 * replaces FOGSSH, and the test asserts that no SSH connect happened.
 *
 * No case here makes the edited node an enabled master of its group, so the
 * sibling node keeps its row in each of them.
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
     * The password each attempt carried, in order.
     *
     * @var string[]
     */
    public static $passwords = [];
    /**
     * How many attempts have carried a password since the list was cleared.
     *
     * @return int
     */
    public static function sent()
    {
        return count(self::$passwords);
    }
    /**
     * @return object|false
     */
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$connects++;
        self::$passwords[] = (string)($this->password ?? '');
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
    'replicationIP' => 'replicationIP',
    'replicationFallback' => 'replicationFallback',
    'acceptUpload' => 'acceptUpload',
    'isExternal' => 'isExternal',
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
    // The two write-only secrets (#2765) are declared: each renders empty
    // and writes only its own column.
    'pass' => 'pass',
    'apikey' => 'key',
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
    'replicationIP' => '192.168.50.7',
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
            // A changed address, user, SSH port or FTP port needs the password typed
            // again; it is typed here at its stored value, so it writes nothing.
            array_merge(efdChanged($rows, $i, $known), in_array($r['name'], ['ip', 'user', 'sshport', 'ftpport'], true) ? ['pass' => 'efpass'] : [])
        );
        $shown = ' ['. ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if (null !== $tag) {
            $want = efdColumns([$tag], $map);
            $t->check("$label writes exactly " . implode(',', $want) . " ($tag)$shown", 202 === $status && $want === $changed);
            $t->check(
                "$label: the tag is the one this test expects for the name",
                (EFN_KEY[$r['name']] ?? null) === $tag
            );
        } else {
            // No General input opts out since #2765 (pass and apikey are
            // declared), so an opt-out here has no allowlisted column.
            $t->check("$label: an opt-out input on the General tab has no allowlist$shown", false);
        }
        // One changed element never makes the edited node an enabled master
        // here, so no other node loses its flag (#4582). The test
        // storage-group-one-master-pages-db covers the saves that do.
        $t->check(
            "$label: the sibling node is untouched" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === $sib
        );
        $t->check(
            "$label writes no other table but the audit row" . ($other ? ' [' . implode(',', $other) . ']' : ''),
            // Writing the node key also writes its audit header (auditLog).
            [] === array_diff($other, 'apikey' === $r['name'] ? array_merge(EFN_SIBLINGS, ['auditLog']) : EFN_SIBLINGS)
        );
        $t->check("$label opens no SSH connection (the probe fails first)", 0 === $connects);
    }
    foreach (array_keys(EFN_KEY) as $name) {
        $t->check("$state: the general form posts an element named $name", isset($seenNames[$name]));
    }
    // The disabled pin is not in the rows: it posts nothing.
    $t->check("$state: the general form posts no element named tlsPin", !isset($seenNames['tlsPin']));

    // 3. The dialog of the Addresses tab: every element opts out and the node row never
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
    foreach (['addressaction', 'address', 'interface'] as $name) {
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

// 7. Write-only secrets (#2765). pass (ngmPass) and apikey (ngmKey) are never
// rendered; an empty or blank post keeps them; a typed value replaces them.
efnEnsureClosed($seedPort, $otherPort);

/**
 * Post the General tab as rendered, with changes, on a fresh fixture, and read
 * the stored secrets back.
 *
 * @param \PDO  $pdo   the connection
 * @param array $extra fields that replace the rendered ones
 * @param array $other columns another admin sets after the page loaded
 *
 * @return array [status, error, ngmPass, ngmKey, ngmMemberDescription, body]
 */
function efnSecretPost(\PDO $pdo, array $extra, array $other = [])
{
    global $seedPort, $otherPort;
    efnEnsureClosed($seedPort, $otherPort);
    efnSeed($pdo, false, $seedPort);
    $stale = efdBaseline(EfnPage::class, 'storagenode');
    foreach ($other as $column => $value) {
        $pdo->prepare("UPDATE `nfsGroupMembers` SET `$column` = ? WHERE `ngmID` = 1")->execute([$value]);
    }
    $post = $extra + efdDefaults(efdElements(efnForms()['storagenode-general']));
    $post['fog_base'] = json_encode($stale);
    $GLOBALS['efd_last_body'] = '';
    list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost($post));
    $row = efdRow($pdo, 'nfsGroupMembers', 'ngmID');
    return [$status, $error, $row['ngmPass'], $row['ngmKey'], $row['ngmMemberDescription'], (string)$GLOBALS['efd_last_body']];
}

// (a) The stored secrets are not in the page, and the inputs say they are
// write-only. The baseline carries keyed hashes only.
efnSeed($pdo, false, $seedPort);
$html = efdRender(EfnPage::class, 'storagenode');
$t->check('write-only: the page holds no stored password', false === strpos($html, 'efpass'));
$t->check('write-only: the page holds no stored node key', false === strpos($html, 'efkey'));
$doc = efdParse($html);
foreach (['pass', 'apikey'] as $name) {
    $el = $doc->getElementById($name);
    $t->check(
        "write-only: the $name input is empty and its placeholder says it is unchanged",
        null !== $el && '' === $el->getAttribute('value')
        && 'Unchanged - type to replace' === $el->getAttribute('placeholder')
    );
    $t->check(
        "write-only: the $name input asks the browser not to fill a saved login (new-password)",
        null !== $el && 'new-password' === $el->getAttribute('autocomplete')
    );
}

// (b) An empty post, and a post of spaces only, keep both secrets while
// another field saves.
foreach (['empty' => '', 'blank' => '   '] as $label => $blank) {
    list($status, $error, $pass, $key, $desc) = efnSecretPost(
        $pdo,
        ['pass' => $blank, 'apikey' => $blank, 'description' => "desc $label"]
    );
    $t->check("write-only: an $label post saves the other field [$status $error]", 202 === $status && "desc $label" === $desc);
    $t->check("write-only: an $label post keeps the stored password and node key", 'efpass' === $pass && 'efkey' === $key);
}

// (c) A typed value replaces the secret.
list($status, $error, $pass, $key) = efnSecretPost($pdo, ['pass' => 'efpass-new', 'apikey' => 'efkey-new']);
$t->check("write-only: typed values replace both [$status $error]", 202 === $status && 'efpass-new' === $pass && 'efkey-new' === $key);

// (d) Two at once: another admin sets new secrets after this page loaded, and
// this user saves with both blank. The blank save is no change, so it does
// not wipe or revert theirs, and no 409 is raised.
list($status, $error, $pass, $key, $desc) = efnSecretPost(
    $pdo,
    ['pass' => '', 'apikey' => '', 'description' => 'desc blank-after-other'],
    ['ngmPass' => 'efpass-by-other', 'ngmKey' => 'efkey-by-other']
);
$t->check(
    "write-only: a blank save after another admin set new secrets keeps theirs [$status $error]",
    202 === $status && 'efpass-by-other' === $pass && 'efkey-by-other' === $key && 'desc blank-after-other' === $desc
);

// (e) The other way round: this user types a value after another admin
// changed it. 409; each entry names its field and is a secret with no value.
list($status, $error, $pass, $key, , $body) = efnSecretPost(
    $pdo,
    ['pass' => 'efpass-mine', 'apikey' => 'efkey-mine'],
    ['ngmPass' => 'efpass-by-other', 'ngmKey' => 'efkey-by-other']
);
$t->check("write-only conflict: 409 [$status $error]", 409 === $status);
$t->check(
    'write-only conflict: the other admin\'s secrets stay',
    'efpass-by-other' === $pass && 'efkey-by-other' === $key
);
$fields = efdConflictFields($body);
$t->check('write-only conflict: conflicts[] names pass and key [' . implode(',', $fields) . ']', in_array('pass', $fields, true) && in_array('key', $fields, true));
$entries = array_filter(
    (array)(json_decode($body, true)['conflicts'] ?? []),
    function ($c) {
        return in_array($c['field'] ?? '', ['pass', 'key'], true);
    }
);
$noValue = 2 === count($entries);
foreach ($entries as $c) {
    $noValue = $noValue && true === ($c['secret'] ?? null)
        && !array_key_exists('yours', $c) && !array_key_exists('theirs', $c);
}
$t->check('write-only conflict: each entry is a secret with no yours and no theirs', $noValue);
foreach (['efpass-mine', 'efkey-mine', 'efpass-by-other', 'efkey-by-other', 'efpass', 'efkey'] as $secret) {
    $t->check("write-only conflict: the body does not hold '$secret'", false === strpos($body, $secret));
}

// (f) A failed save leaves the stored secrets as they were: no name is an
// error before anything is written.
list($status, $error, $pass, $key) = efnSecretPost(
    $pdo,
    ['storagenode' => '', 'pass' => 'efpass-lost', 'apikey' => 'efkey-lost']
);
$t->check("write-only: a refused save is not 202 [$status $error]", 202 !== $status && '' !== $error);
$t->check('write-only: a refused save leaves both stored secrets', 'efpass' === $pass && 'efkey' === $key);

// (g) Remove node key: clearapikey empties the key on purpose, wins over a
// typed key, and leaves the password alone. A blank save still keeps the key
// (checked above). The button shows only while a key is stored. Who asks:
// clearapikey is read in the same storagenodeGeneralPost() as the apikey
// field, behind the same editPost() gate (checkAuthAndCSRF and the node's
// edit permission), so it adds no path for a user who cannot edit the node.
efnSeed($pdo, false, $seedPort);
$btn = efdParse(efdRender(EfnPage::class, 'storagenode'))->getElementById('clear-node-key');
$t->check(
    'remove key: the button is drawn, type=button, outline-danger, and visible while a key is stored',
    null !== $btn && 'button' === $btn->getAttribute('type')
    && false !== strpos($btn->getAttribute('class'), 'btn-outline-danger')
    && false === strpos($btn->getAttribute('style'), 'display:none')
);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmKey` = \'\' WHERE `ngmID` = 1');
$btn = efdParse(efdRender(EfnPage::class, 'storagenode'))->getElementById('clear-node-key');
$t->check(
    'remove key: the button is hidden when no key is stored',
    null !== $btn && false !== strpos($btn->getAttribute('style'), 'display:none')
);
list($status, $error, $pass, $key) = efnSecretPost($pdo, ['clearapikey' => '1', 'apikey' => '']);
$t->check("remove key: clearapikey empties the stored key and keeps the password [$status $error]", 202 === $status && '' === $key && 'efpass' === $pass);
list($status, $error, $pass, $key) = efnSecretPost($pdo, ['clearapikey' => '1', 'apikey' => 'efkey-typed']);
$t->check("remove key: clearapikey wins over a typed key [$status $error]", 202 === $status && '' === $key);

// (h) The stored password never goes to a changed target. A listener makes
// the probe on the new SSH port succeed, so the save reaches the SSH client
// when it is allowed to. Blank password + changed port: refused (400), and no
// attempt carries the stored password. Typed password + changed port: the
// attempt carries the typed one. Blank password + same target: unchanged.
$listener = stream_socket_server('tcp://127.0.0.1:0', $lerrno, $lerrstr);
$listenPort = (int)substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
EfnCountingSsh::$passwords = [];
list($status, $error, $pass) = efnSecretPost($pdo, ['sshport' => (string)$listenPort, 'pass' => '']);
$t->check("target guard: a blank password with a changed SSH port is refused (400) [$status $error]", 400 === $status && '' !== $error);
$t->check('target guard: the stored password never reached the SSH client', 0 === EfnCountingSsh::sent());
$t->check('target guard: the stored password is unchanged', 'efpass' === $pass);
EfnCountingSsh::$passwords = [];
list($status, $error) = efnSecretPost($pdo, ['sshport' => (string)$listenPort, 'pass' => 'efpass-typed']);
$t->check(
    "target guard: a typed password with a changed SSH port saves and is the one sent [$status $error]",
    202 === $status && ['efpass-typed'] === array_values(array_unique(EfnCountingSsh::$passwords))
);
foreach (['ip' => '127.0.0.2', 'user' => 'efuser-other', 'ftpport' => '2199'] as $name => $value) {
    EfnCountingSsh::$passwords = [];
    list($status, $error) = efnSecretPost($pdo, [$name => $value, 'pass' => '']);
    $t->check("target guard: a blank password with a changed $name is refused (400) [$status $error]", 400 === $status && 0 === EfnCountingSsh::sent());
}
list($status, $error) = efnSecretPost($pdo, ['description' => 'same target', 'pass' => '']);
$t->check("target guard: a blank password with the same target still saves [$status $error]", 202 === $status);
fclose($listener);

// (i) Regenerate node key and the key audit header. regeneratekey rides the
// normal edit post. The server makes the key; the body carries it once as
// nodekey; the success hook's $msg never holds it (the hook is in-process
// server code and can still read the key from the StorageNode it is handed,
// as it can read a typed key); the audit header names the action and no
// value; and save() writes a redacted change row.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'STORAGENODE_EDIT_SUCCESS',
    function ($arguments) {
        $GLOBALS['efn_hook_saw'] = (string)$arguments['msg'];
    }
);
/**
 * The key audit headers, newest last, with the change rows' text joined on,
 * so a test can look for a value anywhere in them.
 */
function efnKeyAudit(\PDO $pdo)
{
    $rows = $pdo->query("SELECT `alID`, `alText`, `alOutcome`, `alPermission`, `alSubjectID` FROM `auditLog` WHERE `alType` = 'storagenode.key' ORDER BY `alID`")->fetchAll(\PDO::FETCH_ASSOC);
    $changes = $pdo->query("SELECT `acField`, `acOldValue`, `acNewValue`, `acRedacted` FROM `auditChange` WHERE `acSubjectType` LIKE 'storagenode%'")->fetchAll(\PDO::FETCH_ASSOC);
    return [$rows, $changes];
}
efnSeed($pdo, false, $seedPort);
$pdo->exec('DELETE FROM `auditLog`');
$pdo->exec('DELETE FROM `auditChange`');
$GLOBALS['efn_hook_saw'] = '';
list($status, $error, $pass, $key, , $body) = efnSecretPost($pdo, ['regeneratekey' => '1', 'apikey' => 'efkey-typed']);
$sent = (array)json_decode($body, true);
$t->check("regenerate: 202 [$status $error]", 202 === $status);
$t->check('regenerate: the stored key is a new 64-hex key, not the old or the typed one', 1 === preg_match('/^[0-9a-f]{64}$/', $key) && !in_array($key, ['efkey', 'efkey-typed'], true));
$t->check('regenerate: the body carries the new key once, as nodekey', ($sent['nodekey'] ?? null) === $key);
$t->check('regenerate: the success hook saw a message without the key', '' !== $GLOBALS['efn_hook_saw'] && false === strpos($GLOBALS['efn_hook_saw'], $key) && false === strpos($GLOBALS['efn_hook_saw'], 'nodekey'));
$t->check('regenerate: the password is kept', 'efpass' === $pass);
list($rows, $changes) = efnKeyAudit($pdo);
$t->check(
    'regenerate: one storagenode.key header, "node key regenerated", allowed, no value',
    1 === count($rows) && 'node key regenerated' === $rows[0]['alText'] && 'allowed' === $rows[0]['alOutcome']
    && 'storagenode.edit' === $rows[0]['alPermission'] && false === strpos(json_encode([$rows, $changes]), $key)
);
// save() hangs a change row off the request's gate header, and this harness
// writes none, so a key change row is only checked when one exists.
$t->check('regenerate: any change row for key is redacted', [] === array_filter($changes, function ($c) {
    return 'key' === $c['acField'] && '1' !== (string)$c['acRedacted'];
}));
// A page that does not post regeneratekey never reveals a key.
$GLOBALS['efn_hook_saw'] = '';
list($status, $error, $pass, $key, , $body) = efnSecretPost($pdo, ['description' => 'plain save']);
$t->check("regenerate: a plain save has no nodekey in the body [$status $error]", 202 === $status && !array_key_exists('nodekey', (array)json_decode($body, true)));
list($rows) = efnKeyAudit($pdo);
$t->check('regenerate: a plain save writes no key header', 1 === count($rows));

// (j) A stale key baseline: another admin changed the key after this page
// loaded. A plain 409, the key stays, and no header is written.
efnSeed($pdo, false, $seedPort);
$pdo->exec('DELETE FROM `auditLog`');
$pdo->exec('DELETE FROM `auditChange`');
list($status, $error, $pass, $key, , $body) = efnSecretPost($pdo, ['regeneratekey' => '1'], ['ngmKey' => 'efkey-by-other']);
$sent = (array)json_decode($body, true);
$t->check("regenerate conflict: 409 [$status $error]", 409 === $status);
$t->check('regenerate conflict: the other admin\'s key stays', 'efkey-by-other' === $key);
$t->check(
    'regenerate conflict: a plain 409, with the message and no conflicts[]',
    0 === strpos($error, 'The node key changed since this page loaded.') && !isset($sent['conflicts']) && !isset($sent['nodekey'])
);
list($rows) = efnKeyAudit($pdo);
$t->check('regenerate conflict: no key header', 0 === count($rows));

// (k) Typed and cleared keys write one header each, and no value.
efnSeed($pdo, false, $seedPort);
$pdo->exec('DELETE FROM `auditLog`');
efnSecretPost($pdo, ['apikey' => 'efkey-typed-audit']);
efnSecretPost($pdo, ['clearapikey' => '1']);
list($rows, $changes) = efnKeyAudit($pdo);
$t->check(
    'key audit: a typed key writes "set", and Remove writes "cleared"',
    2 === count($rows) && 'node key set' === $rows[0]['alText'] && 'node key cleared' === $rows[1]['alText']
    && false === strpos(json_encode([$rows, $changes]), 'efkey-typed-audit')
);
// A blank save writes none.
efnSeed($pdo, false, $seedPort);
$pdo->exec('DELETE FROM `auditLog`');
efnSecretPost($pdo, ['description' => 'no key change']);
list($rows) = efnKeyAudit($pdo);
$t->check('key audit: a save that leaves the key alone writes no header', 0 === count($rows));

// (l) The page draws the Regenerate button and both modals, and the reveal
// modal is empty on load.
efnSeed($pdo, false, $seedPort);
$doc = efdParse(efdRender(EfnPage::class, 'storagenode'));
$btn = $doc->getElementById('regenerate-node-key');
$t->check('regenerate: the button is drawn, type=button', null !== $btn && 'button' === $btn->getAttribute('type'));
$t->check('regenerate: the confirm modal names the standalone step and the 5 minutes', null !== $doc->getElementById('node-key-confirm-modal')
    && false !== strpos($doc->getElementById('node-key-confirm-modal')->textContent, 'fog-node-key.php --set')
    && false !== strpos($doc->getElementById('node-key-confirm-modal')->textContent, 'within 5 minutes'));
$t->check('regenerate: the reveal modal holds no key on load', null !== $doc->getElementById('node-key-reveal') && '' === trim($doc->getElementById('node-key-reveal')->getElementsByTagName('code')->item(0)->textContent));

// One confirm, a title, a body and a button for each action. Remove says the
// server-wide key, not "the new key".
$xp = new \DOMXPath($doc);
$confirm = $doc->getElementById('node-key-confirm-modal');
$t->check(
    'confirm: a danger-type modal, built by makeModal',
    null !== $confirm && false !== strpos($confirm->getAttribute('class'), 'modal-danger')
);
foreach (['regenerate' => 'Regenerate the node key', 'remove' => 'Remove the node key', 'set' => 'Change the node key'] as $action => $title) {
    $h = $xp->query('.//h5[@data-action="' . $action . '"]', $confirm);
    $b = $xp->query('.//button[@data-action="' . $action . '"]', $confirm);
    $p = $xp->query('.//p[@data-action="' . $action . '"]', $confirm);
    $t->check("confirm $action: the title is '$title'", 1 === $h->length && $title === trim($h->item(0)->textContent));
    $btnNode = $b->item(0);
    $btnClass = $btnNode instanceof \DOMElement ? $btnNode->getAttribute('class') : '';
    $t->check(
        "confirm $action: the button reads '$title' and is btn-outline-secondary float-end",
        1 === $b->length && $title === trim((string)$btnNode->textContent)
        && false !== strpos($btnClass, 'btn-outline-secondary')
        && false !== strpos($btnClass, 'float-end')
    );
    // Remove names two commands (--set and --show); the others name --set only.
    $codes = 1 === $p->length ? $xp->query('.//code', $p->item(0)) : null;
    $want = 'remove' === $action ? 2 : 1;
    $t->check("confirm $action: the body names $want command(s) in <code>", null !== $codes && $want === $codes->length);
}
$removeBody = $xp->query('.//p[@data-action="remove"]', $confirm)->item(0)->textContent;
$setBody = $xp->query('.//p[@data-action="set"]', $confirm)->item(0)->textContent;
$t->check('confirm remove: the body names the server-wide key', false !== strpos($removeBody, 'server-wide key') && false === strpos($removeBody, 'new key'));
$t->check('confirm set: the body names the new key', false !== strpos($setBody, 'the new key'));
$cancel = $doc->getElementById('node-key-confirm-cancel');
$t->check('confirm: Cancel is btn-outline-secondary float-start', null !== $cancel && false !== strpos($cancel->getAttribute('class'), 'btn-outline-secondary') && false !== strpos($cancel->getAttribute('class'), 'float-start'));
$reveal = $doc->getElementById('node-key-reveal-modal');
$close = $doc->getElementById('node-key-reveal-close');
$t->check('reveal: built by makeModal (modal-default), Close is btn-outline-secondary float-start', null !== $reveal && false !== strpos($reveal->getAttribute('class'), 'modal-default')
    && null !== $close && false !== strpos($close->getAttribute('class'), 'btn-outline-secondary') && false !== strpos($close->getAttribute('class'), 'float-start'));

// (m) No baseline posted (an API client, an old page): a regenerate goes
// through by design, because there is nothing to compare.
efnSeed($pdo, false, $seedPort);
efnEnsureClosed($seedPort, $otherPort);
$post = ['regeneratekey' => '1'] + efdDefaults(efdElements(efnForms()['storagenode-general']));
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost($post));
$stored = (string)efdRow($pdo, 'nfsGroupMembers', 'ngmID')['ngmKey'];
$t->check("regenerate: with no baseline posted it succeeds by design [$status $error]", 202 === $status && 1 === preg_match('/^[0-9a-f]{64}$/', $stored));

// (n) A user without full access saves the form as shown with a new name, and
// is refused a new path (StorageNode::assertAssignable()).
efnSeed($pdo, false, $seedPort);
efnEnsureClosed($seedPort, $otherPort);
$form = efdDefaults(efdElements(efnForms()['storagenode-general']));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['storagenode.view', 'storagenode.edit']]);
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['storagenode' => 'limited'] + $form));
$t->check("limited user: a new name is saved [$status $error]", 202 === $status && 'limited' === efdRow($pdo, 'nfsGroupMembers', 'ngmID')['ngmMemberName']);
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['path' => '/images9'] + $form));
$t->check("limited user: a new path is a 403 [$status $error]", 403 === $status && '/images' === efdRow($pdo, 'nfsGroupMembers', 'ngmID')['ngmRootPath']);
// A refused address or a refused new node opens no connection.
$probe = new class extends \FOG\Net\FOGURLRequests {
    public $probes = 0;
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        $this->probes++;
        return [false];
    }
};
// A call, so that phpstan does not take the last assigned value as the answer.
$probes = static function () use ($probe): int {
    return $probe->probes;
};
$real = FogTestHarness::getStatic('FOGBase', 'FOGURLRequests');
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $probe);
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['ip' => '192.0.2.9', 'pass' => 'typed'] + $form));
$t->check("limited user: a new address is a 403 and is not contacted [$status $error, {$probes()} probes]", 403 === $status && 0 === $probes());
// The refusal is the same when another node uses the address (#4688).
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`)'
    . " VALUES (77, 'othernode', 1, '192.0.2.77', '/images', '/images', 'u', 'p')"
);
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['ip' => '192.0.2.77', 'pass' => 'typed'] + $form));
$t->check("limited user: the address of another node is a 403 that does not name it [$status $error]", 403 === $status && false === strpos($error, 'othernode'));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 77');
// A posted baseline that matches the posted address makes save() skip it. The
// address is still not contacted. The stored one is.
$base = efdBaseline(EfnPage::class, 'storagenode');
foreach (['ip' => '192.0.2.9', 'pass' => 'typed'] as $key => $value) {
    $base['fields'][$key] = \FOG\Base\FOGController::editHash($value);
}
$probe->probes = 0;
list($status) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['ip' => '192.0.2.9', 'pass' => 'typed', 'fog_base' => json_encode($base)] + $form));
$t->check("limited user: an address the save skips is not contacted [$status, {$probes()} probes]", 202 === $status && 0 === $probes());
// The answer is the same when another node uses that address (#4688).
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`)'
    . " VALUES (77, 'othernode', 1, '192.0.2.9', '/images', '/images', 'u', 'p')"
);
list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost(['ip' => '192.0.2.9', 'pass' => 'typed', 'fog_base' => json_encode($base)] + $form));
$t->check("limited user: a used address the save skips reads the same [$status $error]", 202 === $status && '192.0.2.9' !== efdRow($pdo, 'nfsGroupMembers', 'ngmID')['ngmHostname']);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 77');
efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost($form));
$t->check("limited user: the stored node is contacted [{$probes()} probes]", $probes() > 0);
$probe->probes = 0;
$new = ['storagenode' => 'made', 'ip' => '192.0.2.10', 'user' => 'u', 'pass' => 'typed'] + $form;
$add = static function () use ($new) {
    efdRequest('storagenode', '', $new);
    try {
        (new EfnPage())->addPost();
    } catch (EfdSent $sent) {
        return $sent->status;
    }
    return 0;
};
$status = $add();
$t->check("limited user: a new node is a 403 and is not contacted [$status, {$probes()} probes]", 403 === $status && 0 === $probes());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$status = $add();
$t->check("full access: the same new node is contacted [$status, {$probes()} probes]", 403 !== $status && $probes() > 0);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $real);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// 8. The replication address (ADR 0076).
/**
 * Post the General tab of node 1 as rendered, with changes, on a fresh fixture.
 *
 * @param \PDO     $pdo   the connection
 * @param array    $extra fields that replace the rendered ones
 * @param string[] $sql   statements to run on the fixture first
 *
 * @return array [status, error, the node row]
 */
function efnReplicationPost(\PDO $pdo, array $extra, array $sql = [])
{
    global $seedPort, $otherPort;
    efnEnsureClosed($seedPort, $otherPort);
    efnSeed($pdo, false, $seedPort);
    foreach ($sql as $statement) {
        $pdo->exec($statement);
    }
    $post = $extra + efdDefaults(efdElements(efnForms()['storagenode-general']));
    list($status, $error) = efdPost(EfnPage::class, 'storagenode', 'storagenode-general', efdBrowserPost($post));
    return [$status, $error, efdRow($pdo, 'nfsGroupMembers', 'ngmID')];
}
$stored = "UPDATE `nfsGroupMembers` SET `ngmReplicationIP` = '192.168.50.2', `ngmReplicationFallback` = 1 WHERE `ngmID` = 1";

// (a) Saved, shown and cleared.
list($status, $error, $row) = efnReplicationPost($pdo, ['replicationIP' => ' 192.168.50.7 ', 'replicationFallback' => 'on']);
$t->check(
    "replication: both fields save [$status $error]",
    202 === $status && '192.168.50.7' === $row['ngmReplicationIP'] && 1 === (int)$row['ngmReplicationFallback']
);
$shown = efdParse(efdRender(EfnPage::class, 'storagenode'));
$address = $shown->getElementById('replicationIP');
$box = $shown->getElementById('replicationFallback');
$t->check(
    'replication: the page shows both',
    null !== $address && '192.168.50.7' === $address->getAttribute('value') && null !== $box && $box->hasAttribute('checked')
);
list($status, $error, $row) = efnReplicationPost($pdo, ['replicationIP' => '', 'replicationFallback' => null], [$stored]);
$t->check(
    "replication: both fields clear [$status $error]",
    202 === $status && '' === $row['ngmReplicationIP'] && 0 === (int)$row['ngmReplicationFallback']
);
list($status, $error, $row) = efnReplicationPost($pdo, ['replicationIP' => '2001:0DB8:0:0::0050']);
$t->check(
    "replication: an IPv6 address is stored in one spelling [$status $error {$row['ngmReplicationIP']}]",
    202 === $status && '2001:db8::50' === $row['ngmReplicationIP']
);

// (b) Addresses that are refused, with the message of each. Node 2 has another
// registered address, so it is another machine.
$hostname = 'not a hostname';
$own = 'registered with';
$taken = 'Another storage node already uses this address.';
$other = "UPDATE `nfsGroupMembers` SET `ngmHostname` = '192.0.2.50' WHERE `ngmID` = 2";
$refused = [
    'a hostname' => ['node.example.test', $hostname],
    'a network' => ['192.168.50.0/24', $hostname],
    'two addresses' => ['192.168.50.2, 192.168.50.3', $hostname],
    'an address with a zone' => ['fe80::1%eth0', $hostname],
    'an IPv4 loopback address' => ['127.0.0.9', ''],
    'an IPv6 loopback address' => ['::1', ''],
    'the unspecified address' => ['0.0.0.0', ''],
    'a multicast address' => ['224.0.0.5', ''],
    'an IPv4 link-local address' => ['169.254.1.1', ''],
    'an IPv6 link-local address' => ['fe80::1', ''],
    'the registered address of the node' => ['192.0.2.40', $own, ["UPDATE `nfsGroupMembers` SET `ngmHostname` = '192.0.2.40' WHERE `ngmID` = 1"]],
    'the registered address of another node' => ['192.0.2.50', $taken, [$other]],
    'the replication address of another node' => [
        '192.168.50.9', $taken, [$other, "UPDATE `nfsGroupMembers` SET `ngmReplicationIP` = '192.168.50.9' WHERE `ngmID` = 2"]
    ],
    'an extra address of another node' => [
        '2001:DB8::0077', $taken, [$other, "INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (2, '2001:db8::77', 6)"]
    ],
];
foreach ($refused as $what => $case) {
    EfnCountingSsh::$passwords = [];
    list($status, $error, $row) = efnReplicationPost(
        $pdo,
        ['replicationIP' => $case[0], 'description' => 'must not be saved'],
        array_merge([$stored], $case[2] ?? [])
    );
    $t->check(
        "replication: $what is refused (400) [$status $error]",
        400 === $status && '' !== $error && ('' === $case[1] || false !== strpos($error, $case[1]))
    );
    $t->check(
        "replication: $what writes nothing and opens no SSH connection",
        '192.168.50.2' === $row['ngmReplicationIP'] && 'original description' === $row['ngmMemberDescription']
        && 0 === EfnCountingSsh::sent()
    );
}

// (c) What is allowed: an extra address of this node, and an address of a
// record with the same registered address, which is the same machine.
list($status, $error, $row) = efnReplicationPost($pdo, ['replicationIP' => '2001:db8::10']);
$t->check("replication: an extra address of this node saves [$status $error]", 202 === $status && '2001:db8::10' === $row['ngmReplicationIP']);
list($status, $error, $row) = efnReplicationPost(
    $pdo,
    ['replicationIP' => '192.168.50.9'],
    ["UPDATE `nfsGroupMembers` SET `ngmReplicationIP` = '192.168.50.9' WHERE `ngmID` = 2"]
);
$t->check("replication: two records of one machine share an address [$status $error]", 202 === $status && '192.168.50.9' === $row['ngmReplicationIP']);

// (d) Only a changed address is checked. A stored one that is no longer valid,
// or that another node took, does not stop a save of another field.
foreach (['not-an-address' => [], '192.0.2.50' => [$other]] as $invalid => $sql) {
    list($status, $error, $row) = efnReplicationPost(
        $pdo,
        ['description' => 'changed'],
        array_merge(["UPDATE `nfsGroupMembers` SET `ngmReplicationIP` = '$invalid' WHERE `ngmID` = 1"], $sql)
    );
    $t->check(
        "replication: a stored '$invalid' does not stop a save of the description [$status $error]",
        202 === $status && 'changed' === $row['ngmMemberDescription'] && $invalid === $row['ngmReplicationIP']
    );
}

$t->finish();
