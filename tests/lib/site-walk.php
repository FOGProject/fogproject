<?php
/**
 * Two sites, one row of each kind in each site, and one web request at a
 * time as one of five people.
 *
 * The world. Site 10 (north) holds hosts 1, 3 and 4 and group 1. Site 11
 * (south) holds hosts 2 and 5 and group 2. Hosts 4 and 5 are pending. Host 99
 * is deleted. In each table row 1 is of the north and row 2 of the south; the
 * other rows are named where they are added.
 *
 * The people (see siteWalkPeople()):
 *  - admin: holds '*'.
 *  - member: a direct member of site 10.
 *  - role: reaches site 10 only through a role.
 *  - usergroup: reaches site 10 only through a user group.
 *  - nosites: the member's account, on an install with no sites.
 *
 * A request runs in a child process, because a page ends with exit. The child
 * writes the status, the body and the SQL it ran to a file.
 *
 * A test that requires this file must name FOG_TEST_DSN in its own source
 * and skip before requiring, and must call siteWalkChild() first.
 */

use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/edit-field-db.php';
require_once __DIR__ . '/pages-filter-input-array-fixture.php';
require_once __DIR__ . '/problem-cgi.php';

/**
 * A statement that notes its SQL text when it runs.
 */
class SiteWalkStatement extends \PDOStatement
{
    /** @var string[] */
    public static $log = [];
    /** @var string A statement that holds this text fails; '' for none. */
    public static $fail = '';

    protected function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        self::$log[] = (string)preg_replace('/\s+/', ' ', trim($this->queryString));
        if ('' !== self::$fail && false !== strpos($this->queryString, self::$fail)) {
            throw new \PDOException('this read fails');
        }
        return parent::execute($params);
    }
}

/**
 * The five people: name => user id.
 *
 * @return array
 */
function siteWalkPeople()
{
    return ['admin' => 1, 'member' => 2, 'role' => 3, 'usergroup' => 4, 'nosites' => 2];
}

/**
 * Puts the whole world back.
 *
 * @param \PDO $pdo   the connection
 * @param bool $sites false for an install with no sites
 *
 * @return void
 */
function siteWalkSeed(\PDO $pdo, $sites = true)
{
    $pdo->exec("SET sql_mode = ''");
    foreach ([
        'users', 'hosts', 'groups', 'groupMembers', 'sites', 'siteUserMembers', 'siteHostMembers',
        'siteGroupMembers', 'siteRoleGrants', 'siteUserGroupGrants', 'roles', 'roleUserAssoc',
        'userGroups', 'userGroupMembers', 'hostMAC', 'userTracking', 'inventory', 'software',
        'softwareStatus', 'tasks', 'taskLog', 'taskStates', 'taskTypes', 'scheduledTasks',
        'powerManagement', 'agentEnrollment', 'hostAgents',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $rows = [
        "INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'admin', 'x'), (2, 'member', 'x'), "
            . "(3, 'byrole', 'x'), (4, 'bygroup', 'x'), (5, 'southerner', 'x')",
        "INSERT INTO `roles` (`rID`, `rName`) VALUES (5, 'north role'), (6, 'south role')",
        'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaRoleID`, `ruaUserID`) VALUES (1, 5, 3), (2, 6, 5)',
        "INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (7, 'north people'), (8, 'south people')",
        'INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (1, 7, 4), (2, 8, 5)',
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (1, 'north-1', 0), (2, 'south-1', 0), "
            . "(3, 'north-2', 0), (4, 'north-new', 1), (5, 'south-new', 1)",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'north'), (2, 'south')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 2)',
        // 3 has no host. 4 is not pending.
        'INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES '
            . "(1, 1, '02:00:00:00:00:01', 1, 0), (2, 2, '02:00:00:00:00:02', 1, 0), "
            . "(3, 0, '02:00:00:00:00:03', 1, 0), (4, 1, '02:00:00:00:00:04', 0, 1)",
        "INSERT INTO `userTracking` (`utID`, `utHostID`, `utUserName`, `utAction`) VALUES (1, 1, 'ann', '1'), (2, 2, 'bob', '1')",
        'INSERT INTO `inventory` (`iID`, `iHostID`) VALUES (1, 1), (2, 2)',
        "INSERT INTO `software` (`swID`, `swName`) VALUES (1, 'sw')",
        'INSERT INTO `softwareStatus` (`sstID`, `sstHostID`, `sstSoftwareID`) VALUES (1, 1, 1), (2, 2, 1)',
        "INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued')",
        "INSERT INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')",
        // Task 3 has no host.
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES '
            . "(1, 'n', 1, 1, 1), (2, 's', 2, 1, 1), (3, 'none', NULL, 1, 1)",
        // 3: a north host whose task is gone. 4: a deleted south host. 5: a
        // task with no host. 6: no task and no host.
        'INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logType`, `logHostID`, `logHostName`) VALUES '
            . "(1, 1, 1, 'error', 1, 'north-1'), (2, 2, 1, 'error', 2, 'south-1'), "
            . "(3, 77, 1, 'error', 1, 'north-1'), (4, 88, 1, 'error', 99, 'south-gone'), "
            . "(5, 3, 1, 'error', NULL, ''), (6, 0, 1, 'error', NULL, '')",
        // 3 and 4 are group tasks.
        'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stGroupHostID`, `stActive`, `stIsGroup`) VALUES '
            . "(1, 'n', 1, '1', '0'), (2, 's', 2, '1', '0'), (3, 'ng', 1, '1', '1'), (4, 'sg', 2, '1', '1')",
        // 3 is of host 3, the other north host.
        "INSERT INTO `powerManagement` (`pmID`, `pmHostID`, `pmAction`) VALUES (1, 1, 'wol'), (2, 2, 'wol'), (3, 3, 'wol')",
        // 3 has no host.
        'INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`) VALUES '
            . "(1, 1, 'f1', 'csr', '{}', 'pending'), (2, 2, 'f2', 'csr', '{}', 'pending'), (3, NULL, 'f3', 'csr', '{}', 'pending')",
        "INSERT INTO `hostAgents` (`haID`, `haHostID`, `haOS`, `haFingerprint`) VALUES (1, 1, 'linux', 'a1'), (2, 2, 'linux', 'a2')",
    ];
    if ($sites) {
        $rows[] = "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north'), (11, 'south')";
        $rows[] = 'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2), (11, 5)';
        $rows[] = 'INSERT INTO `siteRoleGrants` (`srgSiteID`, `srgRoleID`) VALUES (10, 5), (11, 6)';
        $rows[] = 'INSERT INTO `siteUserGroupGrants` (`suggSiteID`, `suggGroupID`) VALUES (10, 7), (11, 8)';
        $rows[] = 'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1), (10, 3), (10, 4), (11, 2), (11, 5)';
        $rows[] = 'INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (10, 1), (11, 2)';
    }
    foreach ($rows as $sql) {
        $pdo->exec($sql);
    }
}

/**
 * The rows the bulk actions write: "table:id" => value.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function siteWalkState(\PDO $pdo)
{
    $out = [];
    foreach ([
        'hosts' => ['hostID', 'hostPending'], 'hostMAC' => ['hmID', 'hmPending'],
        'agentEnrollment' => ['aeID', 'aeState'], 'powerManagement' => ['pmID', 'pmAction'],
        'hostAgents' => ['haID', 'haFingerprint'],
    ] as $table => list($id, $value)) {
        foreach ($pdo->query("SELECT `$id`, `$value` FROM `$table` ORDER BY `$id`")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $out[$table . ':' . $row[0]] = (string)$row[1];
        }
    }
    return $out;
}

/**
 * Runs one request in a child process.
 *
 * @param string $file    the test file, which calls siteWalkChild()
 * @param \PDO   $pdo     the connection
 * @param int    $userID  the signed-in user, 0 for none
 * @param array  $request kind (page, route, call, get, owners), and its fields.
 *                        refuse: a host a plugin listener refuses. fail: the
 *                        text of a statement that fails. log: the error log
 *                        file. without: the
 *                        permissions the person does not hold. with: more
 *                        permissions they hold. where: [class, template], the
 *                        limit of a plugin listener, with %s for the id.
 *                        perms: the permissions the person holds, in place of
 *                        the usual.
 *                        zone: the display time zone, else UTC. gets: a list of
 *                        `get` fields. The page method runs once for each in
 *                        one child, and the body is the list of its answers.
 *                        args: what a page method is called with. open: the
 *                        node, sub, id and tab of a page that is built by its
 *                        constructor. cgi: run under php-cgi, because
 *                        Route::ids() has no site rule in a CLI process.
 *                        body: the JSON body of a POST, which needs cgi.
 *                        memory: the memory_limit of the request, which then
 *                        prints its answer as a real one does. web: answer
 *                        200 by default and show no errors, as the web server
 *                        does, so an uncaught error is a 500
 * @param bool   $machine declare FOG_MACHINE_REQUEST, as a daemon does
 *
 * @return array status, body, sql, ids (the row ids of a list), total (its
 *               count query), whole (its recordsTotal)
 */
function siteWalkRun($file, \PDO $pdo, $userID, array $request, $machine = false)
{
    $out = (string)tempnam(sys_get_temp_dir(), 'sitewalk-');
    $env = array_merge(getenv(), [
        'SITE_WALK' => json_encode([
            'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
            'user' => $userID, 'request' => $request, 'machine' => $machine, 'out' => $out,
        ]),
    ]);
    $command = empty($request['cgi'])
        ? [PHP_BINARY, $file]
        : array_merge(['php-cgi', '-q'], problemCgiCacheOptions(), [$file]);
    $in = $out . '.in';
    $body = (string)($request['body'] ?? '');
    file_put_contents($in, $body);
    if ('' !== $body) {
        // php-cgi gives php://input its standard input only for a real POST,
        // which names the file in the environment.
        array_pop($command);
        $env = [
            'REDIRECT_STATUS' => '200', 'SCRIPT_FILENAME' => $file, 'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string)strlen($body),
        ] + $env;
    }
    $proc = proc_open(
        $command,
        [0 => ['file', $in, 'r'], 1 => ['file', $out . '.raw', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    proc_close($proc);
    $got = json_decode((string)file_get_contents($out), true);
    // A download drops the output buffers, so its text is on stdout.
    $raw = (string)file_get_contents($out . '.raw');
    @unlink($out);
    @unlink($out . '.raw');
    @unlink($in);
    if (is_array($got) && '' === $got['body']) {
        $got['body'] = $raw;
    }
    if (!is_array($got)) {
        return ['status' => -1, 'body' => 'the child wrote no answer', 'sql' => [], 'ids' => null];
    }
    $body = json_decode($got['body'], true);
    $rows = is_array($body) ? ($body['data'] ?? null) : null;
    $got['ids'] = null;
    if (is_array($rows)) {
        $got['ids'] = array_map(static function ($row) {
            return (int)(is_array($row) ? ($row['id'] ?? 0) : $row);
        }, $rows);
        sort($got['ids']);
    }
    $got['total'] = is_array($body) ? ($body['recordsFiltered'] ?? null) : null;
    $got['whole'] = is_array($body) ? ($body['recordsTotal'] ?? null) : null;
    return $got;
}

/**
 * In a child process: runs the request the parent named, and ends. In the
 * parent: does nothing.
 *
 * @return void
 */
function siteWalkChild()
{
    $spec = json_decode((string)getenv('SITE_WALK'), true);
    if (!is_array($spec)) {
        return;
    }
    if (isset($spec['request']['memory'])) {
        ini_set('memory_limit', $spec['request']['memory']);
    }
    FogTestHarness::boot('site-walk-child');
    if (isset($spec['request']['web'])) {
        ini_set('display_errors', '0');
        http_response_code(200);
    }
    if ($spec['machine']) {
        define('FOG_MACHINE_REQUEST', true);
    }
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $pdo = new \PDO(
        $dsn . ';dbname=' . $spec['database'],
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            \PDO::ATTR_STATEMENT_CLASS => [SiteWalkStatement::class],
        ]
    );
    $pdo->exec("SET sql_mode = ''");
    efdBind($pdo, $spec['database']);
    $some = $spec['request']['perms']
        ?? ['host.view', 'host.edit', 'host.delete', 'task.view', 'usertracking.view'];
    $some = array_values(array_diff($some, $spec['request']['without'] ?? []));
    $some = array_merge($some, $spec['request']['with'] ?? []);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $some, 3 => $some, 4 => $some]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $spec['user'] > 0 ? new User($spec['user']) : null);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);

    $request = $spec['request'];
    if (isset($request['zone'])) {
        FogTestHarness::setStatic('FOGBase', 'TimeZone', $request['zone']);
        FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone($request['zone']));
    }
    $get = $request['get'] ?? [];
    $post = $request['post'] ?? [];
    $GLOBALS['filter_input_fixture'] = [INPUT_GET => $get, INPUT_POST => $post];
    $GLOBALS['filter_input_array_fixture'] = $request['lists'] ?? [];
    $_POST = $post;
    // Route::queryParam() reads the query string.
    $_SERVER['QUERY_STRING'] = http_build_query($get);
    FogTestHarness::setStatic('FOGBase', 'post', count($post) > 0);
    if (isset($request['body'])) {
        FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    }
    if (isset($request['refuse'])) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function ($arguments) use ($request) {
                if ('host' === $arguments['node'] && $request['refuse'] === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    if (isset($request['where'])) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'API_SCOPE_WHERE',
            static function ($arguments) use ($request) {
                if ($request['where'][0] === $arguments['classname']) {
                    $arguments['where'] = sprintf($request['where'][1], $arguments['idExpr']);
                }
            }
        );
    }

    SiteWalkStatement::$fail = $request['fail'] ?? '';
    if (isset($request['log'])) {
        ini_set('log_errors', '1');
        ini_set('error_log', $request['log']);
    }
    // The caller compares the SQL of the request.
    FogTestHarness::holdStorageEpochRead();
    SiteWalkStatement::$log = [];
    // With a memory limit, one buffer with a callback, as base.inc.php has.
    // Its text goes to stdout, so no copy of the test counts.
    $printed = isset($request['memory']);
    ob_start($printed ? static function ($text) {
        return $text;
    } : null);
    $base = ob_get_level();
    register_shutdown_function(static function () use ($spec, $base, $printed) {
        while (ob_get_level() > $base - (int)$printed) {
            ob_end_flush();
        }
        $body = $printed ? '' : (string)ob_get_clean();
        $last = error_get_last();
        if (null !== $last && in_array($last['type'], [E_ERROR, E_COMPILE_ERROR], true)) {
            $body .= ' FATAL ' . $last['message'];
        }
        file_put_contents($spec['out'], json_encode([
            'status' => (int)http_response_code(), 'body' => $body, 'sql' => SiteWalkStatement::$log,
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    });
    if ('route' === $request['kind']) {
        // What the constructor of Route does.
        Route::$apiRequest = isset($request['api']);
        // A direct call: a list answers in Route::$data, a wrapper returns.
        $answer = Route::{$request['method']}(...$request['args']);
        if ($printed && null === $answer) {
            Route::printer(Route::$data);
        }
        echo null === $answer ? Route::getData() : json_encode(['data' => $answer]);
    } elseif ('call' === $request['kind']) {
        // A static method that decides something: done, or its refusal.
        try {
            $request['class']::{$request['method']}(...$request['args']);
            echo json_encode(['code' => 0, 'error' => '']);
        } catch (\RuntimeException $e) {
            echo json_encode(['code' => (int)$e->getCode(), 'error' => $e->getMessage()]);
        }
    } elseif ('owners' === $request['kind']) {
        // The site rule of each class that has one: class => SQL. The API
        // has no agentenrollment class of its own.
        $rules = [];
        foreach (array_merge(Route::$validClasses, ['agentenrollment']) as $class) {
            $rules[$class] = Route::visibleWhere($class);
        }
        echo json_encode(['rules' => array_filter($rules, 'is_string')]);
    } elseif ('get' === $request['kind']) {
        // GET /<class>/<id>, as the dispatcher calls it.
        Route::captureOwnerScopeRead('indiv', $request['class']);
        Route::indiv($request['class'], $request['id']);
        echo Route::getData();
    } else {
        $class = $request['class'];
        if (isset($request['open'])) {
            foreach (['node', 'sub', 'id', 'tab'] as $i => $name) {
                $GLOBALS[$name] = $request['open'][$i] ?? null;
            }
            $page = new $class();
        } else {
            $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        }
        if (isset($request['host'])) {
            $obj = new \ReflectionProperty($class, 'obj');
            $obj->setAccessible(true);
            $obj->setValue($page, new Host($request['host']));
        }
        if (isset($request['storagenode'])) {
            $obj = new \ReflectionProperty($class, 'obj');
            $obj->setAccessible(true);
            $obj->setValue($page, new StorageNode($request['storagenode']));
        }
        if (isset($request['storagegroup'])) {
            $obj = new \ReflectionProperty($class, 'obj');
            $obj->setAccessible(true);
            $obj->setValue($page, new \FOG\Items\StorageGroup($request['storagegroup']));
        }
        $method = new \ReflectionMethod($class, $request['method']);
        $method->setAccessible(true);
        if (isset($request['gets'])) {
            $answer = [];
            foreach ($request['gets'] as $get) {
                $GLOBALS['filter_input_fixture'][INPUT_GET] = $get;
                $answer[] = $method->invoke($page);
            }
        } else {
            $answer = $method->invoke($page, ...($request['args'] ?? []));
        }
        if (null !== $answer) {
            echo json_encode($answer);
        }
    }
    exit(0);
}
