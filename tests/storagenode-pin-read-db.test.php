<?php
/**
 * The storage node page's "Read the current pin" and "Confirm pin" (#2880).
 *
 * The REAL page (FOG\Pages\StorageNodeManagement) and the REAL database. Its
 * two outside calls are replaced: the key a node presents comes from a static
 * the test sets (FosTlsPin::remotePin() has its own tests), and the check
 * "is this node this server" passes through to the real FosTlsPin unless the
 * test overrides it.
 *
 * THE RISK. The pin decides which key the HTTPS content paths trust for a
 * node. A pin the admin never saw, one that is not the live key, or a write by
 * a user without storagenode.edit would each point those paths at a key nobody
 * checked. This pins:
 *
 *  - readpin answers the live pin and saves nothing;
 *  - confirmpin saves the pin only when it equals the live key, and replaces
 *    an older pin (key rotation) the same way;
 *  - a mismatched, empty, malformed or newline-padded pin gets 409 and saves
 *    nothing; an unreadable key gets 502 and saves nothing;
 *  - a node that is this server is refused on both subs;
 *  - a GET of either sub does nothing (405, no read, no save);
 *  - both subs need the permission the node's edit needs (storagenode.edit),
 *    and a user without it is refused;
 *  - the edit page shows both buttons and the new placeholder.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/storagenode-pin-read-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node pin read DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Items\User;

// A GET to a sub ends the request (the page sends its answer and exits), so
// each runs in a child that answers on its own. The child binds to the
// PARENT's scratch database (named in SNP_DB), so "saved nothing" is read
// from the database the child could have written.
$snpChild = (string)getenv('SNP_CHILD');
if ('' !== $snpChild) {
    FogTestHarness::boot('edit-field-snpin-child-db');
    $snpDsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $snpPdo = new \PDO(
        $snpDsn . ';dbname=' . getenv('SNP_DB'),
        false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
        false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    efdBind($snpPdo, (string)getenv('SNP_DB'));
    $pdo = $snpPdo;
} else {
    $pdo = efdBoot('snpin');
}
$pdo->exec("SET SESSION sql_mode = ''");
// The page's render reads a node's online state through this probe.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());

/**
 * The real page, with its outside calls stubbed.
 */
class SnpPage extends \FOG\Pages\StorageNodeManagement
{
    use EfdPageStub;

    /** @var string what the node presents as its key's pin */
    public static $pin = '';
    /** @var int how many times the key was read */
    public static $reads = 0;
    /** @var string the URL the last read asked for */
    public static $lastUrl = '';

    /**
     * Forget the reads so far.
     *
     * @return void
     */
    public static function resetReads(): void
    {
        self::$reads = 0;
    }
    /**
     * @return int how many times the key was read
     */
    public static function reads(): int
    {
        return self::$reads;
    }

    /** @var string[] addresses this stub says belong to this server, besides the real ones */
    public static $localIps = [];

    protected static function currentPin(array $checked): string
    {
        self::$reads++;
        self::$lastUrl = 'https://' . $checked['host'] . '/';
        self::$lastIp = (string)$checked['ip'];
        return self::$pin;
    }

    /** @var string the address the last read connected to */
    public static $lastIp = '';

    protected static function isThisServer(string $host): bool
    {
        return in_array($host, self::$localIps, true) || parent::isThisServer($host);
    }
}

// The child: call one sub DIRECTLY with a GET, as FOGPageManager does for a
// named method. The guard must end the request before any read or save.
if ('' !== $snpChild) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    SnpPage::$pin = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';
    efdRequest('storagenode', '', ['pin' => SnpPage::$pin]);
    $GLOBALS['id'] = 1;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['pin' => SnpPage::$pin];
    $GLOBALS['filter_input_fixture'][INPUT_GET] = ['pin' => SnpPage::$pin];
    // The handler may end the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    try {
        (new SnpPage())->{$snpChild}();
        echo 'REACHED_THE_END';
    } catch (EfdSent $sent) {
        echo 'REACHED_THE_HANDLER status=' . $sent->status . ' reads=' . SnpPage::reads();
    }
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

const SNP_PIN_A = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
const SNP_PIN_B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';
const SNP_OLD = 'OOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOOO=';

/**
 * One storage node row with a pin, and one on this machine.
 *
 * @param \PDO   $pdo the connection
 * @param string $pin the stored pin of node 1
 *
 * @return void
 */
function snpSeed(\PDO $pdo, $pin)
{
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec('DELETE FROM `nfsGroups`');
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
    $q = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`, `ngmTlsPin`, `ngmServeHttps`)'
        . " VALUES (?, ?, '1', 1, '/images', '/images', ?, '1', 'u', 'p', ?, 1)"
    );
    $q->execute([1, 'peer', '10.254.254.5', $pin]);
    $q->execute([2, 'self', '127.0.0.1', '']);
    // A name whose address (see $resolver below) is this server's own.
    $q->execute([3, 'twoface', 'twoface.example.test', '']);
    // A name that answers a peer first and this server after (round-robin).
    $q->execute([4, 'rotor', 'rotor.example.test', '']);
}

// The resolver the read's address check uses: no lookup leaves the box.
// An object, so the count the resolver keeps is visible to the checks.
$snpRotor = new \ArrayObject(['lookups' => 0]);
\FOG\Service\RemotePull::$resolver = function ($host) use ($snpRotor) {
    if ('rotor.example.test' === $host) {
        return 0 === $snpRotor['lookups']++ ? ['10.254.254.7'] : ['198.51.100.9'];
    }
    return 'twoface.example.test' === $host ? ['198.51.100.9'] : [];
};

/**
 * The stored pin of a node.
 *
 * @param \PDO $pdo the connection
 * @param int  $id  the node
 *
 * @return string
 */
function snpStored(\PDO $pdo, $id = 1)
{
    return (string)$pdo->query("SELECT `ngmTlsPin` FROM `nfsGroupMembers` WHERE `ngmID` = $id")->fetchColumn();
}

/**
 * Calls a page method with a request, as the dispatcher would.
 *
 * @param string $method the page method
 * @param array  $post   the POST fields
 * @param int    $id     the node
 *
 * @return array status, body
 */
function snpCall($method, array $post = [], $id = 1)
{
    efdRequest('storagenode', '', $post);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = [];
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $GLOBALS['filter_input_fixture'][INPUT_GET] = [];
    ob_start();
    try {
        (new SnpPage())->{$method}();
        ob_end_clean();
        return [0, []];
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [(int)$sent->status, $sent->body];
    }
}

// ---------------------------------------------------------------------------
// readpin saves nothing.
// ---------------------------------------------------------------------------
snpSeed($pdo, '');
SnpPage::$pin = SNP_PIN_A;
list($status, $body) = snpCall('readpinPost');
$t->check('readpin answers 202 with the live pin', 202 === $status && SNP_PIN_A === ($body['pin'] ?? null));
$t->check('readpin saves nothing', '' === snpStored($pdo));
$t->check(
    'readpin reads the https root of the node address',
    'https://10.254.254.5/' === SnpPage::$lastUrl
);
// One name lookup: the read connects to the address the local check saw,
// even when a second lookup would answer this server.
$snpRotor['lookups'] = 0;
SnpPage::$localIps = ['198.51.100.9'];
list($status, $body) = snpCall('readpinPost', [], 4);
$t->check(
    'the read connects to the address the local check resolved',
    202 === $status && '10.254.254.7' === SnpPage::$lastIp && 1 === $snpRotor->offsetGet('lookups')
);
SnpPage::$localIps = [];

// ---------------------------------------------------------------------------
// confirmpin saves only the live key.
// ---------------------------------------------------------------------------
list($status, $body) = snpCall('confirmpinPost', ['pin' => SNP_PIN_A]);
$t->check('confirmpin of the live pin answers 202', 202 === $status);
$t->check('confirmpin of the live pin saves it', SNP_PIN_A === snpStored($pdo));

snpSeed($pdo, SNP_OLD);
SnpPage::$pin = SNP_PIN_B;
list($status) = snpCall('confirmpinPost', ['pin' => SNP_PIN_B]);
$t->check('confirmpin replaces an older pin (key rotation)', 202 === $status && SNP_PIN_B === snpStored($pdo));

// A posted pin the node does not present, and a pin that is not a pin.
$refused = [
    'a pin that is not the live key' => SNP_PIN_A,
    'an empty pin' => '',
    'a malformed pin' => 'not-a-pin',
    'the live pin with a trailing newline' => SNP_PIN_B . "\n",
    'the live pin with a leading space' => ' ' . SNP_PIN_B,
];
foreach ($refused as $label => $posted) {
    snpSeed($pdo, SNP_OLD);
    SnpPage::$pin = SNP_PIN_B;
    list($status, $body) = snpCall('confirmpinPost', ['pin' => $posted]);
    $t->check("confirmpin refuses $label with 409", 409 === $status);
    $t->check("confirmpin saves nothing for $label", SNP_OLD === snpStored($pdo));
}

// A live key that cannot be read: nothing to confirm against.
snpSeed($pdo, SNP_OLD);
SnpPage::$pin = '';
list($status) = snpCall('confirmpinPost', ['pin' => SNP_PIN_A]);
$t->check('an unreadable key makes confirmpin answer 502', 502 === $status);
$t->check('an unreadable key saves nothing', SNP_OLD === snpStored($pdo));
list($status) = snpCall('readpinPost');
$t->check('an unreadable key makes readpin answer 502', 502 === $status);

// ---------------------------------------------------------------------------
// The server does not pin itself this way (node 2 is 127.0.0.1, really local).
// ---------------------------------------------------------------------------
snpSeed($pdo, '');
SnpPage::$pin = SNP_PIN_A;
SnpPage::resetReads();
list($status) = snpCall('readpinPost', [], 2);
$t->check('readpin refuses a node that is this server', 400 === $status);
list($status) = snpCall('confirmpinPost', ['pin' => SNP_PIN_A], 2);
$t->check('confirmpin refuses a node that is this server', 400 === $status);
$t->check('a node that is this server saves nothing', '' === snpStored($pdo, 2));
$t->check('a node that is this server is not read', 0 === SnpPage::reads());

// A name that does not look local, but resolves to an address that is the
// server's own: the read would connect there, so it is refused too.
SnpPage::$localIps = ['198.51.100.9'];
SnpPage::resetReads();
list($status) = snpCall('readpinPost', [], 3);
$t->check('readpin refuses a name that resolves to this server', 400 === $status);
list($status) = snpCall('confirmpinPost', ['pin' => SNP_PIN_A], 3);
$t->check('confirmpin refuses a name that resolves to this server', 400 === $status);
$t->check('a name that resolves to this server saves nothing', '' === snpStored($pdo, 3));
$t->check('a name that resolves to this server is not read', 0 === SnpPage::reads());
SnpPage::$localIps = [];
list($status) = snpCall('readpinPost', [], 3);
$t->check('the same name is read when its address is not this server', 202 === $status && 1 === SnpPage::reads());

// ---------------------------------------------------------------------------
// A GET does nothing.
// ---------------------------------------------------------------------------
snpSeed($pdo, SNP_OLD);
SnpPage::$pin = SNP_PIN_B;
// The anchors (the bare names) and the handlers (the Post names) that the
// dispatcher can reach with a GET.
foreach (['readpin', 'confirmpin', 'readpinPost', 'confirmpinPost'] as $method) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SNP_CHILD' => $method, 'SNP_DB' => 'fog_editfield_snpin_' . getmypid()])
    );
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $t->check(
        "a GET of $method is refused with 405 and ends there: $out",
        (false !== strpos($out, 'This endpoint accepts POST only.') || false !== strpos($out, 'Method Not Allowed'))
        && false === strpos($out, 'REACHED_THE_')
    );
}
$t->check('a GET saves nothing', SNP_OLD === snpStored($pdo));

// ---------------------------------------------------------------------------
// Permission: the one the node's edit takes.
// ---------------------------------------------------------------------------
$editPerm = Authorization::resolvePagePermission('storagenode', 'edit', true);
$t->check('the edit post of a node needs storagenode.edit', 'storagenode.edit' === $editPerm);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
$setPerms = function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $perms]);
};
foreach (['readpin', 'confirmpin'] as $sub) {
    $got = Authorization::resolvePagePermission('storagenode', $sub, true);
    $t->check("the $sub post needs the permission edit needs", $editPerm === $got);
    foreach ([[], ['storagenode.view', 'storagenode.create', 'storagenode.delete']] as $perms) {
        $setPerms($perms);
        $t->check("a user without storagenode.edit is refused on $sub", !Authorization::can($got, 2));
    }
    $setPerms(['storagenode.edit']);
    $t->check("a user with storagenode.edit reaches $sub", Authorization::can($got, 2));
}

// ---------------------------------------------------------------------------
// The page.
// ---------------------------------------------------------------------------
snpSeed($pdo, '');
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = efdRender(SnpPage::class, 'storagenode');
$t->check('the edit page has the Read the current pin button', false !== strpos($html, 'id="read-node-pin"'));
$t->check('the edit page has the Confirm pin button', false !== strpos($html, 'id="confirm-node-pin"'));
$t->check(
    'the placeholder names the storage node install and the button',
    false !== strpos($html, 'A storage node install records the pin when it requests its web certificate.')
    && false !== strpos($html, 'use Read the current pin.')
);

$t->finish();
