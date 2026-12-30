<?php
/**
 * The printer list of the Remote FOG Servers page, and the map, create and
 * unlink of a printer, through the page handlers against a scratch
 * FOG_TEST_DSN. The source server answers at ImagePull::$fetcher (#3089).
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote printer page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-rpp-key-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
mkdir($keyRoot . '/secrets', 0700, true);
file_put_contents($keyRoot . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
register_shutdown_function(static function () use ($keyRoot): void {
    @unlink($keyRoot . '/secrets/remote.key');
    @rmdir($keyRoot . '/secrets');
    @rmdir($keyRoot);
});
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Service\ImagePull;
use FOG\Service\NodeWrites;
use FOG\Service\RemoteApplySchedule;
use FOG\Util\RemoteSecret;

$ctx = rpfBoot('rppage');
require_once __DIR__ . '/lib/remote-server-page-classes.php';
// A failed check also prints what came back.
$t = new class extends FogChecks {
    public function check($label, $cond, string $why = '')
    {
        return parent::check($label . ('' === $why ? '' : ': ' . $why), $cond);
    }
};
$pdo = $ctx['pdo'];
FogTestHarness::setStatic('FOGBase', 'ips', ['10.254.254.1']);

/** A source that answers what it holds, and can do something before it answers. */
final class RppSource
{
    /** @var string */
    public $server = '';
    /** @var array[] */
    public $printers = [];
    /** @var int|null the cursor of the next page */
    public $next = null;
    /** @var int the status of a refusal, or 0 */
    public $status = 0;
    /** @var callable|null */
    public $before = null;
    /** @var string[] the paths that were asked for */
    private $asked = [];

    /** @return string[] the paths since the last call */
    public function taken(): array
    {
        [$asked, $this->asked] = [$this->asked, []];
        return $asked;
    }

    public function answer(string $url, callable $body): array
    {
        $this->asked[] = (string)strstr($url, '/api/');
        if (null !== $this->before) {
            ($this->before)();
        }
        if ($this->status) {
            $body('{}', $this->status);
            return ['status' => $this->status, 'error' => '', 'errno' => 0, 'headers' => []];
        }
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $rows = array_values(array_filter($this->printers, static function (array $row) use ($query): bool {
            return !isset($query['printer']) || $row['id'] === (int)$query['printer'];
        }));
        $body((string)json_encode(['serverId' => $this->server, 'data' => $rows, 'next' => $this->next]), 200);
        return ['status' => 200, 'error' => '', 'errno' => 0, 'headers' => []];
    }
}

/** Records the events, and hides the printers of $hidden from every user. */
final class RppHooks
{
    /** @var int[] */
    public $hidden = [];
    /** @var int[]|null the printers that a plugin allows by API_SCOPE_IDS, or null for no plugin */
    public $only = null;
    /** @var array[] event name, arguments */
    private $events = [];

    /** @return array[] the events since the last call */
    public function taken(): array
    {
        [$events, $this->events] = [$this->events, []];
        return $events;
    }

    public function processEvent($event, $args = [])
    {
        if ('OBJECT_SCOPE_CHECK' === $event && 'printer' === $args['node'] && in_array((int)$args['id'], $this->hidden, true)) {
            $args['allowed'] = false;
        }
        if ('API_SCOPE_IDS' === $event && 'printer' === $args['classname']) {
            $args['ids'] = $this->only;
        }
        if (0 === strpos((string)$event, 'PRINTER_ADD')) {
            $this->events[] = [$event, $args];
        }
        return $this;
    }

    public function hasListeners($event)
    {
        return 'OBJECT_SCOPE_CHECK' === $event || ('API_SCOPE_IDS' === $event && null !== $this->only);
    }

    public function listenerCount($event): int
    {
        return (int)$this->hasListeners($event);
    }
}

$source = new RppSource();
$source->server = str_repeat('a', 32);
$printer = static function (int $id, string $name, string $type): array {
    return ['id' => $id, 'name' => $name, 'type' => $type, 'hasDriver' => true, 'hasConfig' => false];
};
$source->printers = [
    $printer(5, 'Office', 'Network'), $printer(6, ' Edge ', 'Local'), $printer(7, 'Future', 'Teleport'), $printer(8, 'Second', 'Cups'),
];
ImagePull::$fetcher = static function ($url, $options, $onBody) use ($source): array {
    return $source->answer((string)$url, $onBody);
};
$hooks = new RppHooks();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);

$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'g1')");
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$pdo->prepare("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsPendingPin,rsTokenCipher,rsStorageGroupID,rsEnabled)
    VALUES (1,'Source A','https://src.example.test/fog',?,'',?,1,1)")->execute([$pin, RemoteSecret::encrypt('pair-token')]);
$pdo->exec("INSERT INTO printers (pID,pAlias,pConfig) VALUES (21,'Local one','Network'),(22,'Local two','Network'),(23,'Hidden','Network')");
$pdo->exec("INSERT INTO users (uId,uName,uPass) VALUES (2,'operator','x')");
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (2,'Printer operator')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (2,2)');
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
/** The permissions of the user, in the database: map() reads them again. */
$allow = static function (array $names) use ($pdo): void {
    $pdo->exec('DELETE FROM rolePermissions');
    $add = $pdo->prepare('INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (2,?)');
    foreach ($names as $name) {
        $add->execute([$name]);
    }
    Authorization::resetCache();
};
$all = ['remoteserver.edit', 'printer.view', 'printer.create'];
$allow($all);

$call = static function (string $method, array $post = [], array $get = []): array {
    efdRequest('remoteserver', '', $post);
    $_GET = $get;
    ob_start();
    try {
        (new RspPage())->{$method}();
        ob_end_clean();
        return [0, []];
    } catch (RspSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
};
$links = static function () use ($pdo): array {
    return $pdo->query('SELECT rprSourceID,rprLocalID FROM remotePrinters ORDER BY rprSourceID')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$printers = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM printers')->fetchColumn();
};
$audits = static function () use ($pdo): array {
    return $pdo->query("SELECT alType,alSubjectID,alSubjectLabel,alCreatedBy,alText FROM auditLog WHERE alType LIKE 'remote.printer.%' ORDER BY alID")
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$seen = static function (int $id, string $name, string $type, array $more = []) use ($source): array {
    return $more + ['id' => 1, 'serverId' => $source->server, 'source' => $id, 'sourceName' => trim($name), 'sourceType' => $type, 'expected' => 0];
};
$office = $seen(5, 'Office', 'Network', ['target' => 21]);
/** A refusal with this code that changed no link and no printer and wrote no audit row. */
$refused = static function (string $method, array $post, int $code) use ($call, $links, $printers, $audits): string {
    $before = [$links(), $printers(), count($audits())];
    [$status, $body] = $call($method, $post);
    $same = $before === [$links(), $printers(), count($audits())];
    return $code === $status && $same && '' !== (string)($body['error'] ?? '') ? '' : "got $status " . json_encode($body) . ($same ? '' : ', and something was written');
};

// 1. The list.
[$status, $list] = $call('getRemotePrinters', [], ['id' => 1]);
$rows = array_column($list['data'] ?? [], null, 'id');
$t->check('the list holds the printers of the source with their type names: ' . json_encode($list), 200 === $status
    && [5, 6, 7, 8] === array_keys($rows) && 'Network Printer' === $rows[5]['typeName'] && $source->server === $rows[5]['serverId']);
$t->check('a printer of a type that this server does not know is listed, with the text of the source',
    '' === $rows[7]['knownType'] && 'Teleport' === $rows[7]['typeName'] && 'Network' === $rows[5]['knownType']);
$t->check('a row says that it has no local printer', false === $rows[5]['linked'] && 0 === $rows[5]['localID']);
$t->check('the list names the local printers', ['Hidden', 'Local one', 'Local two'] === array_column($list['local'], 'name'));

// 2. Map.
[$status, $body] = $call('mapRemotePrinterPost', $office);
$t->check('a map is saved: ' . json_encode($body), 202 === $status && [5 => 21] === $links() && 3 === $printers());
$row = $audits()[0] ?? [];
$t->check('the map writes an audit row with the source, the old and the new local printer: ' . json_encode($row),
    'remote.printer.map' === ($row['alType'] ?? '') && 1 === (int)$row['alSubjectID'] && 'Source A' === $row['alSubjectLabel']
    && 'operator' === $row['alCreatedBy'] && "source printer 5 of server {$source->server}: local printer 21, before 0" === $row['alText']);
[$status, $list] = $call('getRemotePrinters', [], ['id' => 1]);
$rows = array_column($list['data'] ?? [], null, 'id');
$t->check('the list shows the local printer', true === $rows[5]['linked'] && 21 === $rows[5]['localID'] && 'Local one' === $rows[5]['localName']);
$hooks->hidden = [21];
$rows = array_column($call('getRemotePrinters', [], ['id' => 1])[1]['data'] ?? [], null, 'id');
$t->check('a link to a printer that the user may not see gives no ID and no name',
    true === $rows[5]['linked'] && 0 === $rows[5]['localID'] && '' === $rows[5]['localName']);
$t->check('and that user cannot change it', '' === ($why = $refused('mapRemotePrinterPost', ['target' => 22, 'expected' => 21] + $office, 404)), $why);
$t->check('or remove it', '' === ($why = $refused('unlinkRemotePrinterPost', ['expected' => 21] + $office, 404)), $why);
foreach (['mapRemotePrinterPost' => ['target' => 22], 'unlinkRemotePrinterPost' => []] as $method => $post) {
    $right = $call($method, $post + ['expected' => 21] + $office);
    $wrong = $call($method, $post + ['expected' => 22] + $office);
    $t->check("$method answers the ID of a hidden printer and a wrong ID alike: " . json_encode($wrong), 404 === $wrong[0] && $right === $wrong);
}
$hooks->hidden = [];
$hooks->only = [22];
[, $list] = $call('getRemotePrinters', [], ['id' => 1]);
$t->check('a plugin that lists the allowed printers limits the local list and the link: ' . json_encode($list),
    ['Local two'] === array_column($list['local'] ?? [], 'name') && 0 === array_column($list['data'] ?? [], null, 'id')[5]['localID']);
$hooks->only = null;
$hooks->hidden = [23];
$t->check('a hidden printer is no target', '' === ($why = $refused('mapRemotePrinterPost', $seen(8, 'Second', 'Cups', ['target' => 23]), 404)), $why);
$t->check('a hidden printer is not in the local list',
    ['Local one', 'Local two'] === array_column($call('getRemotePrinters', [], ['id' => 1])[1]['local'] ?? [], 'name'));
$hooks->hidden = [];
$t->check('a map for a list that is out of date is refused', '' === ($why = $refused('mapRemotePrinterPost', ['target' => 22] + $office, 409)), $why);

// 3. The source printer is not the one that the administrator saw.
foreach ([
    'another name' => ['sourceName' => 'Reception'],
    'no name' => ['sourceName' => ''],
    'another type' => ['sourceType' => 'Cups'],
    'another server ID' => ['serverId' => str_repeat('b', 32)],
    'a printer that the source has not' => ['source' => 99],
] as $what => $change) {
    $t->check("$what is refused", '' === ($why = $refused('mapRemotePrinterPost', $change + ['expected' => 21, 'target' => 22] + $office, 409)), $why);
}
$why = $refused('mapRemotePrinterPost', $seen(8, 'Second', 'Cups', ['target' => 22, 'serverId' => str_repeat('b', 32)]), 409);
$t->check('another server ID is refused for a row with no local printer too', '' === $why, $why);
$why = $refused('mapRemotePrinterPost', $seen(7, 'Future', 'Teleport', ['target' => 22]), 409);
$t->check('a printer of an unknown type cannot be mapped', '' === $why, $why);
$create = ['create' => '1', 'printer' => 'Made here', 'printertype' => 'Network'];
$why = $refused('mapRemotePrinterPost', $seen(7, 'Future', 'Teleport', $create), 409);
$t->check('or get a new local printer', '' === $why, $why);
$t->check('the refusal says to update this server',
    false !== strpos((string)($call('mapRemotePrinterPost', $seen(7, 'Future', 'Teleport', ['target' => 22]))[1]['error'] ?? ''), 'Update this FOG server'));

// 4. One permission away at a time.
$other = $seen(8, 'Second', 'Cups', ['target' => 22]);
foreach ([
    'remoteserver.edit' => [['mapRemotePrinterPost', $other], ['mapRemotePrinterPost', $create + $other], ['unlinkRemotePrinterPost', ['expected' => 21] + $office]],
    'printer.view' => [['mapRemotePrinterPost', $other], ['mapRemotePrinterPost', $create + $other], ['unlinkRemotePrinterPost', ['expected' => 21] + $office]],
    'printer.create' => [['mapRemotePrinterPost', $create + $other]],
] as $lost => $requests) {
    foreach ($requests as [$method, $post]) {
        $allow(array_diff($all, [$lost]));
        $source->before = null;
        $what = $method . (isset($post['create']) ? ' with a create' : '');
        $t->check("$what without $lost is refused", '' === ($why = $refused($method, $post, 403)), $why);
        if ('mapRemotePrinterPost' === $method) {
            // The user loses the permission after the first check.
            $allow($all);
            $source->before = static function () use ($pdo, $lost): void {
                $pdo->exec("DELETE FROM rolePermissions WHERE rpName='$lost'");
            };
            $t->check("$what is refused when $lost goes during the request", '' === ($why = $refused($method, $post, 403)), $why);
            $source->before = null;
        }
    }
    if ('printer.create' !== $lost) {
        $allow(array_diff($all, [$lost]));
        $t->check("the list without $lost is refused", 403 === $call('getRemotePrinters', [], ['id' => 1])[0]);
    }
}
$allow($all);

// 5. The pairing and the locks.
$cipher = $pdo->query('SELECT rsTokenCipher FROM remoteServers WHERE rsID=1')->fetchColumn();
foreach ([
    'the token' => ["rsTokenCipher='another'", 'rsTokenCipher=' . $pdo->quote((string)$cipher)],
    'the address' => ["rsURL='https://new.example.test/fog'", "rsURL='https://src.example.test/fog'"],
    'the pin' => ["rsPin='" . str_repeat('B', 43) . "='", "rsPin='$pin'"],
    'the switch' => ['rsEnabled=0', 'rsEnabled=1'],
] as $what => [$change, $undo]) {
    $source->before = static function () use ($pdo, $change): void {
        $pdo->exec("UPDATE remoteServers SET $change WHERE rsID=1");
    };
    $t->check("a map is refused when $what of the server changes during the request", '' === ($why = $refused('mapRemotePrinterPost', $other, 409)), $why);
    $pdo->exec("UPDATE remoteServers SET $undo WHERE rsID=1");
    $text = (string)($call('mapRemotePrinterPost', $other)[1]['error'] ?? '');
    $t->check("and the text gives the next step: $text", false !== strpos($text, 'Reload the page') && false === strpos($text, 'pull'));
    $pdo->exec("UPDATE remoteServers SET $undo WHERE rsID=1");
}
$source->before = static function () use ($pdo): void {
    $pdo->query('SELECT RELEASE_ALL_LOCKS()')->fetchAll();
};
$t->check('a map is refused when the lock is lost during the request', '' === ($why = $refused('mapRemotePrinterPost', $other, 503)), $why);
$source->before = null;
$name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$second = efdConnect($name);
$held = $second->prepare('SELECT GET_LOCK(?,0)');
$held->execute(['fog-apply:' . sha1($name . '/peer:1')]);
$held->closeCursor();
foreach (['mapRemotePrinterPost' => $other, 'unlinkRemotePrinterPost' => ['expected' => 21] + $office] as $method => $post) {
    $t->check("$method waits for no other change", '' === ($why = $refused($method, $post, 423)), $why);
    $text = (string)($call($method, $post)[1]['error'] ?? '');
    $t->check("$method does not speak of an Apply: $text", false === strpos($text, 'Apply') && false !== strpos($text, 'try again'));
}
$second->query('SELECT RELEASE_ALL_LOCKS()')->fetchAll();
// A save of the server holds its row.
$pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
$second->beginTransaction();
$second->query('SELECT rsID FROM remoteServers WHERE rsID=1 FOR UPDATE')->fetchAll();
$why = $refused('unlinkRemotePrinterPost', ['expected' => 21] + $office, 500);
$t->check('an unlink does not pass a save of the server', '' === $why, $why);
$second->rollBack();
NodeWrites::useForTest(null, true);
foreach (['mapRemotePrinterPost' => $other, 'unlinkRemotePrinterPost' => ['expected' => 21] + $office, 'getRemotePrinters' => ['id' => 1]] as $method => $post) {
    $why = $refused($method, $post, 403);
    $t->check("$method is refused on a storage node", '' === $why
        && false !== strpos((string)$call($method, $post)[1]['error'], 'main server') && false === strpos((string)$call($method, $post)[1]['error'], 'Apply'), $why);
}
foreach (['map' => [1, $source->server, 8, 0, 22, null], 'unlink' => [1, $source->server, 5, 21]] as $method => $args) {
    $code = 0;
    try {
        \FOG\Service\RemotePrinterCatalog::$method(...array_merge($args, [static function (): void {
        }]));
    } catch (\Exception $error) {
        $code = $error->getCode();
    }
    $t->check("$method() itself refuses a storage node", 403 === $code && [5 => 21] === $links());
}
NodeWrites::useForTest();

// 6. A new local printer.
$hooks->taken();
[$status, $body] = $call('mapRemotePrinterPost', $seen(6, ' Edge ', 'Local', [
    'create' => '1', 'printer' => 'Edge here', 'description' => 'By the door', 'printertype' => 'Local', 'ip' => '192.0.2.7', 'port' => '',
    'model' => 'M1', 'inf' => 'C:\secret.inf', 'configFile' => 'C:\secret.cfg', 'expected' => 0,
]));
$made = $pdo->query("SELECT * FROM printers WHERE pAlias='Edge here'")->fetch(\PDO::FETCH_ASSOC) ?: [];
// Not $id: efdRequest() sets that global.
$newID = (int)($made['pID'] ?? 0);
$t->check('the fields of the printer page make a local printer, also for a source name with spaces around it: ' . json_encode($body),
    202 === $status && $newID > 0 && $newID === ($body['localId'] ?? 0) && [5 => 21, 6 => $newID] === $links()
    && ['By the door', 'Local', '192.0.2.7', '9100', 'M1', 'C:\secret.inf', 'C:\secret.cfg']
        === [$made['pDesc'], $made['pConfig'], $made['pIP'], $made['pPort'], $made['pModel'], $made['pDefFile'], $made['pConfigFile']]);
$row = $audits()[1] ?? [];
$t->check('the audit row says that the printer was created, and holds no path: ' . json_encode($row),
    "source printer 6 of server {$source->server}: local printer $newID, before 0, created here" === ($row['alText'] ?? '')
    && false === strpos((string)json_encode($audits()), 'secret'));
$fired = $hooks->taken();
$events = array_column($fired, 0);
$args = $fired[1][1] ?? [];
$t->check('a create runs the hooks of the printer page: ' . implode(',', $events), ['PRINTER_ADD_POST', 'PRINTER_ADD_SUCCESS'] === $events
    && isset($args['Printer'], $args['hook'], $args['code'], $args['msg'], $args['serverFault']) && $newID === (int)$args['Printer']->get('id'));
$why = $refused('mapRemotePrinterPost', ['printer' => 'Edge here'] + $create + $other, 409);
$t->check('a name that exists here is refused', '' === $why, $why);
$t->check('and a refused create runs no success hook', ['PRINTER_ADD_POST'] === array_column($hooks->taken(), 0));
$why = $refused('mapRemotePrinterPost', ['printer' => 'No address', 'printertype' => 'Local'] + $create + $other, 400);
$t->check('a TCP/IP printer needs an address', '' === $why, $why);
$text = (string)($call('mapRemotePrinterPost', ['printer' => 'Long', 'port' => str_repeat('9', 256)] + $create + $other)[1]['error'] ?? '');
$t->check("a value that is too long is refused with the field and the limit: $text",
    4 === $printers() && false !== strpos($text, 'Printer Port') && false !== strpos($text, '255'));
// A plugin that allows printers by a list does not know the new one yet.
$hooks->only = [21, 22];
[$status, $body] = $call('mapRemotePrinterPost', ['printer' => 'By a limited user'] + $create + $other);
$limited = (int)$pdo->query("SELECT pID FROM printers WHERE pAlias='By a limited user'")->fetchColumn();
$t->check('a create by a user with a limit keeps the printer and its link: ' . json_encode($body),
    202 === $status && $limited > 0 && $limited === ($links()[8] ?? 0));
$t->check('and that user can still not map to a printer outside the limit',
    '' === ($why = $refused('mapRemotePrinterPost', $seen(5, 'Office', 'Network', ['target' => 23, 'expected' => 21]), 404)), $why);
$hooks->only = null;
$pdo->exec("DELETE FROM remotePrinters WHERE rprSourceID=8");
$pdo->exec("DELETE FROM printers WHERE pID=$limited");

// The header row of the request names the server and says what was done.
$header = static function (string $method, array $post) use ($call, $pdo): array {
    \FOG\Audit\Audit::record(['type' => 'test.header', 'outcome' => \FOG\Audit\Audit::ALLOWED]);
    $call($method, $post);
    \FOG\Audit\Audit::restoreCurrent(null);
    return $pdo->query("SELECT alSubjectLabel,alOutcome,alText FROM auditLog WHERE alType='test.header' ORDER BY alID DESC LIMIT 1")->fetch(\PDO::FETCH_NUM);
};
foreach ([
    'a map' => ['mapRemotePrinterPost', $other, ['Source A', 'allowed', 'mapped source printer 8 to local printer 22']],
    'an unlink' => ['unlinkRemotePrinterPost', ['expected' => 22] + $other, ['Source A', 'allowed', 'unlinked source printer 8']],
    'a refused unlink' => ['unlinkRemotePrinterPost', $other, ['Source A', 'failed', 'This printer has no local printer. Select Refresh.']],
] as $what => [$method, $post, $want]) {
    $got = $header($method, $post);
    $t->check("the request row of $what: " . json_encode($got), $want === $got);
}
$got = $header('mapRemotePrinterPost', ['sourceName' => 'Reception'] + $other);
$t->check('the request row of a refused map: ' . json_encode($got),
    ['Source A', 'failed'] === array_slice($got, 0, 2) && false !== strpos($got[2], 'changed on the source'));

// 7. The audit row and the change are one transaction.
$pdo->exec('RENAME TABLE auditLog TO auditLogAway');
$t->check('a map with no audit row is not saved', 500 === $call('mapRemotePrinterPost', $other)[0] && !isset($links()[8]));
$t->check('and a create leaves no printer', 500 === $call('mapRemotePrinterPost', $create + $other)[0] && 4 === $printers());
$t->check('and an unlink keeps the link', 500 === $call('unlinkRemotePrinterPost', ['expected' => 21] + $office)[0] && isset($links()[5]));
$pdo->exec('RENAME TABLE auditLogAway TO auditLog');

// 8. Unlink.
$t->check('an unlink for a list that is out of date is refused', '' === ($why = $refused('unlinkRemotePrinterPost', ['expected' => 22] + $office, 409)), $why);
$t->check('an unlink of a row with no local printer is refused', '' === ($why = $refused('unlinkRemotePrinterPost', $other, 400)), $why);
$source->taken();
$source->status = 500;
[$status, $body] = $call('unlinkRemotePrinterPost', ['expected' => 21] + $office);
$t->check('an unlink removes the link only, also when the source is away: ' . json_encode($body),
    202 === $status && [6 => $newID] === $links() && 4 === $printers() && [] === $source->taken());
$source->status = 0;
$all8 = $audits();
$t->check('the unlink writes an audit row',
    'remote.printer.unlink' === end($all8)['alType'] && "source printer 5 of server {$source->server}: no local printer, before 21" === end($all8)['alText']);

// 8b. A link whose source printer is not on the source any more.
$whole = $source->printers;
$b = str_repeat('b', 32);
$pdo->exec("INSERT INTO remotePrinters VALUES (1,'{$source->server}',2,21),(1,'{$source->server}',9,22),(1,'{$source->server}',10,23),(1,'$b',5,22)");
$hooks->hidden = [23];
$page = static function (int $after = 0) use ($call): array {
    return $call('getRemotePrinters', [], ['id' => 1, 'after' => $after]);
};
$gone = static function (array $answer): array {
    $rows = array_filter($answer[1]['data'] ?? [], static fn (array $row): bool => $row['gone'] ?? false);
    return array_map(static fn (array $row): array => [$row['serverId'], $row['id'], $row['localID'], $row['localName']], array_values($rows));
};
$answer = $page();
$t->check('the list shows each link whose source printer is gone, and none to a hidden printer: ' . json_encode($gone($answer)),
    [[$source->server, 2, 21, 'Local one'], [$source->server, 9, 22, 'Local two'], [$b, 5, 22, 'Local two']] === $gone($answer));
$row = array_column($answer[1]['data'], null, 'id')[2] ?? ['name' => ''];
$t->check('such a row has a name, and no type that could be mapped',
    'Source printer 2' === $row['name'] && true === $row['linked'] && '' === $row['knownType']);
// The source gives two pages: 5 and 6, then 7 and 8.
[$source->printers, $source->next] = [array_slice($whole, 0, 2), 6];
$t->check('a page that is not the last marks only what it covers: ' . json_encode($gone($page())), [[$source->server, 2, 21, 'Local one']] === $gone($page()));
[$source->printers, $source->next] = [array_slice($whole, 2), null];
$t->check('the last page marks the rest once: ' . json_encode($gone($page(6))),
    [[$source->server, 9, 22, 'Local two'], [$b, 5, 22, 'Local two']] === $gone($page(6)));
$source->printers = $whole;
$source->status = 500;
$t->check('a failed answer shows no row', 200 !== $page()[0] && !isset($page()[1]['data']));
$source->status = 0;
$source->before = static function () use ($pdo, $source): void {
    $pdo->exec("INSERT IGNORE INTO remotePrinters VALUES (1,'{$source->server}',11,21)");
};
$t->check('a link that is made while the source answers is not marked', !in_array(11, array_column($gone($page()), 1), true));
$source->before = null;
$why = $refused('mapRemotePrinterPost', $seen(2, 'Source printer 2', '', ['target' => 22, 'expected' => 21]), 409);
$t->check('a printer that is gone cannot be mapped', '' === $why, $why);
$t->check('and its link can be removed, also one of an earlier server ID',
    202 === $call('unlinkRemotePrinterPost', $seen(2, '', '', ['expected' => 21]))[0]
    && 202 === $call('unlinkRemotePrinterPost', ['serverId' => $b] + $seen(5, '', '', ['expected' => 22]))[0]
    && [[$source->server, 9, 22, 'Local two'], [$source->server, 11, 21, 'Local one']] === $gone($page()));
$hooks->hidden = [];
$pdo->exec('DELETE FROM remotePrinters WHERE rprSourceID>8');

// 9. What a refusal of the source says.
foreach ([
    401 => ['(HTTP 401)', 'revoked, expired or disabled, or its user is disabled', 'save a new token'],
    403 => ['(HTTP 403)', 'printercatalog.export', 'scope *', 'printer.view', 'Replace token'],
    404 => ['Update FOG on the source server'],
] as $code => $parts) {
    $source->status = $code;
    [$status, $body] = $call('getRemotePrinters', [], ['id' => 1]);
    $text = (string)($body['error'] ?? '');
    $missing = array_filter($parts, static fn (string $part): bool => false === strpos($text, $part));
    $t->check("a source that answers $code gives the next step: $text", 409 === $status && [] === $missing);
    $t->check("only a 403 speaks of the scope, not a $code", (403 === $code) === (false !== strpos($text, 'scope')));
}
$source->status = 0;
// The button of the list is named Refresh.
$t->check('a refused map says Refresh',
    false !== strpos((string)$call('mapRemotePrinterPost', ['sourceName' => 'Reception'] + $other)[1]['error'], 'Select Refresh'));

// 9b. A new token for a server that has one (#4405).
$saveToken = static function (string $token) use ($call): array {
    // The page reads a token as it was sent, from filter_input().
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['token' => $token];
    return $call('settokenPost', ['id' => 1, 'token' => $token]);
};
$pairing = static function () use ($pdo): array {
    $row = $pdo->query('SELECT * FROM remoteServers WHERE rsID=1')->fetch(\PDO::FETCH_ASSOC);
    $token = RemoteSecret::decrypt($row['rsTokenCipher']);
    // What each contact with the source writes.
    unset($row['rsTokenCipher'], $row['rsLastContact'], $row['rsUnreachableSince'], $row['rsLastError']);
    return [$token, $row];
};
[, $kept] = $pairing();
$linked = $links();
$source->status = 401;
[$status, $body] = $saveToken('refused-token');
$t->check('a new token that the source refuses leaves the old one: ' . json_encode($body), 409 === $status
    && ['pair-token', $kept] === $pairing() && $linked === $links());
$source->status = 0;
[$status, $body] = $saveToken('');
$t->check('an empty token is refused, and the old one stays: ' . json_encode($body), 400 === $status && ['pair-token', $kept] === $pairing());
[$status, $body] = $saveToken('second-token');
$t->check('a new token replaces the old one, and the pin, the settings and the links stay: ' . json_encode($body),
    202 === $status && ['second-token', $kept] === $pairing() && [] !== $linked && $linked === $links());

// 10. Another server answers at the address.
$pdo->exec("INSERT INTO remoteApplyPeers (rapServerID,rapRemoteID,rapPin) VALUES (REPEAT('c',32),1,'')");
$t->check('the list of another server ID is refused', 409 === $call('getRemotePrinters', [], ['id' => 1])[0]);
$t->check('and its map', '' === ($why = $refused('mapRemotePrinterPost', $other, 409)), $why);
$pdo->exec("UPDATE remoteApplyPeers SET rapServerID='{$source->server}'");
$t->check('the expected server ID is served', 200 === $call('getRemotePrinters', [], ['id' => 1])[0]);

// 11. A new address removes the links of this pairing only.
$pdo->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsEnabled) VALUES (2,'Source B','https://b.example.test/fog',1)");
$pdo->exec("INSERT INTO remotePrinters VALUES (2,'{$source->server}',5,22)");
RspPage::$pin = $pin;
$save = ['id' => 1, 'name' => 'Source A', 'groupid' => 1, 'enabled' => 1];
[$status, $body] = $call('editserverPost', ['url' => 'https://src.example.test/fog'] + $save);
$t->check('a save with the same address keeps the links: ' . json_encode($body), 202 === $status && isset($links()[6])
    && false === strpos((string)$body['msg'], 'printer links'));
\FOG\Service\RemotePull::$resolver = static function (): array {
    return ['198.51.100.7'];
};
[$status, $body] = $call('editserverPost', ['url' => 'https://moved.example.test/fog'] + $save);
$kept = $pdo->query('SELECT rprPeerID,rprLocalID FROM remotePrinters')->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check('a new address removes them, says so, and keeps the printers: ' . json_encode($body),
    202 === $status && [2 => 22] === $kept && 4 === $printers() && false !== strpos((string)$body['msg'], 'printer links'));
[$status, $body] = $call('editserverPost', ['url' => 'https://again.example.test/fog'] + $save);
$t->check('a new address with no links does not speak of them', 202 === $status && false === strpos((string)$body['msg'], 'printer links'));
$t->finish();
