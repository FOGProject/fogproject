<?php
/**
 * Storage node create and edit diagnostics (#2841).
 *
 * Drives the real page against a scratch database. Network and SSH results
 * are deterministic, except for a closed local TCP port checked by the real
 * availability probe. The generated password is never printed.
 */

use FOG\Auth\CSRF;
use FOG\Net\FOGSSH;
use FOG\Net\FOGURLRequests;
use FOG\Pages\StorageNodeManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node connection DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('storagenode_connection');
$t = new FogChecks();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = CSRF::token();

class SncPage extends StorageNodeManagement
{
    use EfdPageStub;
}

class SncProbe extends FOGURLRequests
{
    public $available = true;
    private $ports = [];

    public function resetPorts(): void
    {
        $this->ports = [];
    }

    public function ports(): array
    {
        return $this->ports;
    }

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        $this->ports[] = $port;
        return [$this->available];
    }
}

class SncSsh extends FOGSSH
{
    public static $keyAvailable = false;
    public static $keyAccepted = true;
    public static $failure = '';
    public static $passwordHash = '';
    private static $attempts = [];
    private static $closed = [];

    public static function resetAttempts(): void
    {
        self::$attempts = self::$closed = [];
    }

    public static function attempts(): array
    {
        return self::$attempts;
    }

    public static function closed(): array
    {
        return self::$closed;
    }

    public function usePriorSettings(): void
    {
        $this->data = [
            'host' => 'prior.invalid',
            'username' => 'prior-user',
            'password' => '',
            'port' => 2220,
            'timeout' => 90,
            'usekey' => false,
        ];
    }

    public function settings(): array
    {
        return $this->data;
    }

    public static function hasKey()
    {
        return self::$keyAvailable;
    }

    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$attempts[] = [
            $port,
            $this->data['usekey'],
            hash('sha256', $this->data['password']) === self::$passwordHash,
        ];
        return '' === self::$failure ? $this : false;
    }

    public function lastFailure()
    {
        return self::$failure;
    }

    public function authMethod()
    {
        return $this->data['usekey'] && self::$keyAccepted ? 'key' : 'password';
    }

    public function disconnect()
    {
        self::$closed[] = spl_object_id($this);
        return true;
    }
}

function sncAdd(array $post): array
{
    // A create refuses an address another node holds (#2965), so each node
    // gets its own. The first keeps 127.0.0.1, which the edit case below sends.
    static $n = 0;
    $post['ip'] = '127.0.0.' . (++$n);
    efdRequest('storagenode', '', $post);
    $GLOBALS['sub'] = 'add';
    unset($GLOBALS['id']);
    try {
        (new SncPage())->addPost();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
}

$probe = new SncProbe();
$ssh = new SncSsh();
$ssh->usePriorSettings();
$priorSettings = $ssh->settings();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
$post = [
    'ip' => '127.0.0.1',
    'user' => 'fixture-user',
    'pass' => bin2hex(random_bytes(12)) . '>&+"\'%',
    'storagegroupID' => '1',
    'sshport' => '2244',
    'ftpport' => '2121',
    'maxClients' => '10',
    'path' => '/images',
    'ftppath' => '/images',
];
SncSsh::$passwordHash = hash('sha256', $post['pass']);
$cases = [
    'success' => [true, '', false, true, '', [[2244, false, true]]],
    'unreachable' => [false, '', false, true, 'The node did not answer on the network', []],
    'transport' => [true, 'connect', false, true, 'Could not open an SSH connection to', [[2244, false, true]]],
    'login' => [true, 'login', true, true, 'The node refused the SSH login for', [[2244, false, true]]],
    'key-installed' => [true, '', true, true, '', [[2244, false, true], [2244, true, true]]],
    'key-rejected' => [
        true, '', true, false, 'The node accepted the password but not the FOG SSH key',
        [[2244, false, true], [2244, true, true]]
    ],
];
foreach ($cases as $name => [$available, $failure, $hasKey, $keyAccepted, $warning, $attempts]) {
    $probe->available = $available;
    $probe->resetPorts();
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $probe);
    SncSsh::$failure = $failure;
    SncSsh::$keyAvailable = $hasKey;
    SncSsh::$keyAccepted = $keyAccepted;
    SncSsh::resetAttempts();
    [$status, $body] = sncAdd(['storagenode' => $name] + $post);
    $t->check("$name: create keeps HTTP 201 and the response envelope", 201 === $status
        && ('' === $warning ? isset($body['msg']) && !isset($body['warning']) : isset($body['warning'], $body['title'])));
    $t->check("$name: create reports the stage that failed", '' === $warning
        ? !isset($body['warning'])
        : strpos((string)($body['warning'] ?? ''), $warning) !== false);
    $t->check("$name: probe port and SSH credential order", [2244] === $probe->ports() && $attempts === SncSsh::attempts());
    $t->check("$name: create response keeps the password private",
        strpos(implode(' ', array_values($body)), $post['pass']) === false);
    $row = $pdo->query("SELECT * FROM nfsGroupMembers WHERE ngmMemberName = " . $pdo->quote($name))->fetch();
    $t->check("$name: creation persists both ports and the password exactly", is_array($row)
        && 2244 === (int)$row['ngmSshPort'] && 2121 === (int)$row['ngmFtpPort'] && $post['pass'] === $row['ngmPass']);
    $t->check("$name: the shared SSH client is untouched",
        $priorSettings === $ssh->settings() && !in_array(spl_object_id($ssh), SncSsh::closed(), true));
    $t->check("$name: each SSH attempt is cleaned up", count($attempts) === count(SncSsh::closed()));
    // Reset so the next baseline case is independent of changes made by the unpatched page.
    $ssh->usePriorSettings();
}

// Reserve the endpoint without listening so no parallel process can take it.
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
if (false === $socket) {
    throw new \RuntimeException('Cannot allocate a loopback test port');
}
$address = stream_socket_get_name($socket, false);
$port = (int)parse_url('tcp://' . $address, PHP_URL_PORT);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new FOGURLRequests());
SncSsh::resetAttempts();
try {
    [$status, $body] = sncAdd(['storagenode' => 'closed-port', 'sshport' => (string)$port] + $post);
} finally {
    fclose($socket);
}
$t->check('closed SSH port: create warns before trying credentials', 201 === $status
    && [] === SncSsh::attempts() && strpos((string)($body['warning'] ?? ''), 'The node did not answer on the network') !== false);
// The toast sets its body with textContent, so markup shows literally (#2870).
$t->check('create: the warning is plain text, with a line break before the result',
    false === strpos((string)($body['warning'] ?? ''), '<')
    && false !== strpos((string)($body['warning'] ?? ''), "\n\nStorage Node created successfully"));

$probe->available = true;
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $probe);
SncSsh::$failure = 'login';
if (false === $pdo->query("SELECT ngmID FROM nfsGroupMembers WHERE ngmID = 1")->fetchColumn()) {
    $t->check('edit: a created node is available to edit', false);
    $t->finish();
}
[$status] = efdPost(SncPage::class, 'storagenode', 'storagenode-general',
    ['storagenode' => 'success', 'description' => 'edited'] + $post);
$t->check('edit: a refused password still allows the update with the existing warning',
    202 === $status && strpos($GLOBALS['efd_last_body'], 'The node refused the SSH login for') !== false
    && 'edited' === $pdo->query('SELECT ngmMemberDescription FROM nfsGroupMembers WHERE ngmID = 1')->fetchColumn());
$editBody = (array)json_decode((string)$GLOBALS['efd_last_body'], true);
$t->check('edit: the warning is plain text, with a line break before the result',
    false === strpos((string)($editBody['warning'] ?? ''), '<')
    && false !== strpos((string)($editBody['warning'] ?? ''), "\n\nStorage Node updated successfully"));

$needle = 'set STORAGE_image_share_path in /opt/fog/.fogsettings to the new path, and then run the FOG installer again';
$t->check('edit: the same image path gives no warning about the installer', false === strpos((string)$editBody['warning'], $needle));
foreach (['external' => ['isExternal' => '1'], 'own' => []] as $kind => $fields) {
    efdPost(SncPage::class, 'storagenode', 'storagenode-general',
        ['storagenode' => 'success', 'path' => '/images-' . $kind] + $fields + $post);
    $editBody = (array)json_decode((string)$GLOBALS['efd_last_body'], true);
    $t->check("edit: a new image path of an $kind node is stored",
        '/images-' . $kind === $pdo->query('SELECT ngmRootPath FROM nfsGroupMembers WHERE ngmID = 1')->fetchColumn());
    $t->check("edit: a new image path of an $kind node says " . ('own' === $kind ? 'to run the installer' : 'nothing about the installer'),
        ('own' === $kind) === (false !== strpos((string)($editBody['warning'] ?? ''), $needle)));
}

// A page that was open while another user changed the path (#4714).
$pdo->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images' WHERE ngmID = 1");
$base = efdBaseline(SncPage::class, 'storagenode');
$pdo->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images-own' WHERE ngmID = 1");
efdPost(SncPage::class, 'storagenode', 'storagenode-general',
    ['storagenode' => 'success', 'description' => 'from an old page', 'path' => '/images', 'fog_base' => json_encode($base)] + $post);
$editBody = (array)json_decode((string)$GLOBALS['efd_last_body'], true);
$t->check('edit: an old page keeps the new path: ' . $GLOBALS['efd_last_body'],
    '/images-own' === $pdo->query('SELECT ngmRootPath FROM nfsGroupMembers WHERE ngmID = 1')->fetchColumn());
$t->check('edit: an old page gives no warning about the installer', false === strpos((string)($editBody['warning'] ?? ''), $needle));

$t->finish();
