<?php
/**
 * A plugin that hides one record, for the tests of the storage groups of an
 * image and a snapin (#4165). The page methods run in the test process, and the
 * requests of the API in php-cgi children, on one database.
 *
 * Include it before the SNAP_CHILD branch of the test: the child of a request
 * calls apiRouteRigHook().
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/api-write-safety-db.php';
require_once __DIR__ . '/edit-field-db.php';
require_once __DIR__ . '/pages-filter-input-array-fixture.php';
require_once __DIR__ . '/base-filter-input-array-fixture.php';

/**
 * The plugin that hides records: `class:id`, or `class:id:lists` when it filters
 * lists too. A comma stands between two records.
 */
class HiddenGroupPlugin
{
    const PERMS = ['image.*', 'snapin.*', 'storagegroup.*', 'storagenode.*'];
    /** Storage group 1 or its master node. */
    const FIRST = ['storagenode:71', 'storagegroup:1', 'storagenode:71:lists', 'storagegroup:1:lists'];
    /** Storage group 2 or its master node. */
    const SECOND = ['storagenode:72', 'storagegroup:2', 'storagenode:72:lists', 'storagegroup:2:lists'];
    /** The same restricted user, with no plugin. For hiddenGroupApi() only. */
    const NO_PLUGIN = 'none:0';
    /** @var string */
    public static $what = '';

    public static function set(string $what): void
    {
        self::$what = $what;
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => '' === $what ? ['*'] : self::PERMS]);
    }

    public static function register(): void
    {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
            foreach (explode(',', self::$what) as $one) {
                if (0 === strpos($one . ':', $arguments['node'] . ':' . $arguments['id'] . ':')) {
                    $arguments['allowed'] = false;
                }
            }
        });
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_SCOPE_WHERE', static function ($arguments) {
            foreach (explode(',', self::$what) as $one) {
                list($class, $id, $lists) = explode(':', $one . '::');
                if ('lists' === $lists && $class === $arguments['classname']) {
                    $arguments['where'] = $arguments['idExpr'] . ' <> ' . (int)$id;
                }
            }
        });
    }
}

/** A read of a storage group asks whether its nodes answer: no. */
class HiddenGroupOffline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [false];
    }
}

/** The child of a request calls this before the route runs. */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
    if (!in_array((string)getenv('GROUP_HIDE'), ['', HiddenGroupPlugin::NO_PLUGIN], true)) {
        HiddenGroupPlugin::$what = (string)getenv('GROUP_HIDE');
        HiddenGroupPlugin::register();
    }
    // The list delete of a page answers and exits, so it needs a process too.
    $ids = (string)getenv('GROUP_DELETE');
    if ('' !== $ids) {
        efdRequest('storagegroup', '', []);
        $GLOBALS['sub'] = 'deletemulti';
        $GLOBALS['filter_input_array_fixture'] = ['remitems' => explode(',', $ids)];
        $page = new class extends \FOG\Pages\StorageGroupManagement {
            use EfdPageStub;
        };
        try {
            $page->deletemulti();
        } catch (EfdSent $e) {
            http_response_code((int)$e->status);
            echo json_encode($e->body);
        }
        exit;
    }
}

/**
 * The database of the test, with the storage groups 1 to 3 and their master
 * nodes 71 to 73. Group 1 is the default one: an item in no group uses it. The
 * node of a group has another number, so an answer that names it is found.
 *
 * @param string $label The name of the test.
 *
 * @return array{0: string, 1: \PDO} the name of the database, and a connection
 */
function hiddenGroupBoot(string $label): array
{
    FogTestHarness::boot($label);
    $db = wsafeSetup();
    $pdo = wsafePdo($db);
    $pdo->exec("SET SESSION sql_mode = ''");
    $own = efdConnect($db);
    $own->exec("SET SESSION sql_mode = ''");
    efdBind($own, $db);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenGroupOffline());
    HiddenGroupPlugin::register();
    $pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second'), (3, 'third')");
    foreach ([71 => 1, 72 => 2, 73 => 3] as $id => $group) {
        $pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath,'
            . ' ngmFTPPath, ngmSnapinPath, ngmUser, ngmPass, ngmMaxClients)'
            . " VALUES ($id, 'store$id', $group, '1', '1', '192.0.2.$id', '/images', '/images', '/snapins', 'fog', 'x', 10)");
    }
    // The foreign keys that a real database has.
    foreach (\FOG\Db\SchemaReconciler::constraints() as $key) {
        if (in_array($key['child'], ['imageGroupAssoc', 'snapinGroupAssoc'], true)) {
            $pdo->exec("ALTER TABLE `{$key['child']}` ADD CONSTRAINT `fk_{$key['child']}_{$key['column']}` FOREIGN KEY (`{$key['column']}`)"
                . " REFERENCES `{$key['parent']}` (`{$key['pcolumn']}`) ON DELETE {$key['action']}");
        }
    }
    return [$db, $pdo];
}

/**
 * Does the body of this write name the group, on v1 or the unversioned routes?
 * A hidden group then gets the answer of a group that does not exist.
 */
function hiddenGroupIsNamed(string $name): bool
{
    return 1 === preg_match('/^(unversioned|v1) .*(a group more|another group|POST of an association|bulk update)$/', $name);
}

/** The status of a create that names a hidden group, or one with a hidden node. */
function hiddenGroupCreateStatus(string $version, string $what): int
{
    $isGroup = 0 === strpos($what, 'storagegroup');
    if ('v2' === $version || ('v1' === $version && $isGroup)) {
        return 422;
    }
    return $isGroup ? 400 : 404;
}

/**
 * Sends a request as a user from whom the plugin hides $what.
 *
 * @param string            $db      The database.
 * @param string            $method  The method.
 * @param string            $path    The path, without `/fog/`.
 * @param string|array|null $body    The body: a list of fields is sent as JSON.
 * @param string            $what    As HiddenGroupPlugin, or '' for a user who sees all.
 * @param array             $headers More of the environment.
 *
 * @return array [status, body as text]
 */
function hiddenGroupApi(string $db, string $method, string $path, $body, string $what, array $headers = []): array
{
    $r = wsafeRequest(
        $_SERVER['SCRIPT_FILENAME'],
        $db,
        $method,
        '/fog/' . $path,
        is_array($body) ? (string)json_encode($body) : (string)$body,
        $headers + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER]
        + ('' === $what ? [] : ['GROUP_HIDE' => $what, 'SNAP_PERMS' => implode(',', HiddenGroupPlugin::PERMS)]),
        false
    );
    return [$r['status'], $r['body']];
}

/**
 * Posts one tab of a page, or calls another method of it.
 *
 * @param callable $page   Makes a page with EfdPageStub.
 * @param string   $node   Its node.
 * @param int      $id     The object, 0 for a new one.
 * @param string   $tab    The tab.
 * @param array    $fields The fields.
 * @param string   $what   As hiddenGroupApi().
 * @param string   $method The method.
 *
 * @return array [status, body as text]
 */
function hiddenGroupPost(callable $page, string $node, int $id, string $tab, array $fields, string $what, string $method = 'editPost'): array
{
    HiddenGroupPlugin::set($what);
    efdRequest($node, $tab, $fields);
    $GLOBALS['filter_input_array_fixture'] = $fields;
    $GLOBALS['id'] = $id;
    if ($id < 1) {
        // A page of a missing object redirects.
        $GLOBALS['sub'] = 'add';
        $GLOBALS['id'] = null;
    }
    $object = $page();
    try {
        $object->$method();
    } catch (EfdSent $e) {
        return [$e->status, (string)json_encode($e->body)];
    }
    return [0, ''];
}
