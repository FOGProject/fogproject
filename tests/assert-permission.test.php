<?php
/**
 * An inline permission refusal writes a DENIED audit row (#2559).
 *
 * Authorization::assertPermission() is the "may this user also do X" check
 * inside a handler, after the route gate has passed. It used to be can(),
 * then a throw, and wrote nothing, so the audit log could not show that
 * somebody tried.
 *
 * Pinned here:
 *
 *   - allowed: nothing is thrown and no audit row is written;
 *   - denied: one auditLog INSERT, outcome denied, type access.inline,
 *     the permission named; then \Exception with code 403 and the
 *     caller's message, or the generic one when none is given;
 *   - the REAL callers, each driven with only the database faked:
 *     BootPin::issueForImage(), BootPin::issueForSession() and
 *     RouteJoining::_joiningCreate() on an existing group, and Route::task() on a
 *     group with conflicts=replace (in a php-cgi child, with the exact body
 *     checked). Each refuses exactly as before (403, same message) and now
 *     writes the row. The "and hosts"
 *     caller, FOGPage::_deleteHostsByID(), exits through jsonSend(), so it
 *     is driven in its child process by tests/group-target-hosts.test.php.
 *
 * Usage: php tests/assert-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\BootPin;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// Route::task() reads its body from php://input, which the CLI SAPI does
// not fill, so that caller runs in a php-cgi child (the method of
// api-bad-request-statuses.test.php).
if (isset($_GET['case']) && 'taskreplace' === $_GET['case']) {
    runTaskReplaceChild();
    exit(0);
}

/**
 * POST /group/9/task with conflicts=replace, for a user who may start the
 * task type but holds no task.task. Prints the status and body the route
 * answered, and the number of DENIED task.task audit rows.
 *
 * @return void
 */
function runTaskReplaceChild()
{
    FogTestHarness::boot('assert-permission-child');
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    $db = FogTestHarness::fakeDb();
    $denied = 0;
    $db->responder = function ($sql, $params) use (&$denied) {
        if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
            $values = array_values((array)$params);
            if (in_array('denied', $values, true)
                && in_array('task.task', $values, true)
            ) {
                ++$denied;
            }
            return [];
        }
        if (false !== strpos($sql, 'FROM `groups`')) {
            return [
                'groupID' => 9, 'groupName' => 'lab', 'groupBuilding' => 0,
                'groupCreateBy' => '', 'groupDateTime' => '',
                'groupDesc' => '', 'groupExpectedHosts' => 0,
                'groupAutoSpeedSplit' => 0,
                'groupInit' => '', 'groupKernel' => '',
                'groupKernelArgs' => '', 'groupOrder' => '',
                'groupPrimaryDisk' => ''
            ];
        }
        return null;
    };
    $user = (new User())->set('id', 7)->set('name', 'operator');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [7 => ['group.task', 'tasktype.*']]
    );
    try {
        Route::asValue(
            function () {
                Route::task('group', 9);
            }
        );
        echo "ALLOWED\n";
    } catch (\Throwable $e) {
        echo 'STATUS ' . $e->getCode() . ' '
            . str_replace("\n", ' ', $e->getMessage()) . "\n";
    }
    echo 'DENIED=' . $denied . "\n";
}

FogTestHarness::boot('assert-permission');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Every auditLog INSERT the fake database saw, as [sql, params].
 *
 * A class rather than a by-reference array, so static analysis does not
 * read the array as always empty: the responder fills it out of its sight.
 */
class AuditSink
{
    /** @var array */
    private $_rows = [];

    /**
     * Records one INSERT.
     *
     * @param string $sql    the statement
     * @param array  $params its bound values
     *
     * @return void
     */
    public function add($sql, array $params)
    {
        $this->_rows[] = [$sql, $params];
    }

    /**
     * Forgets every row recorded so far.
     *
     * @return void
     */
    public function reset()
    {
        $this->_rows = [];
    }

    /**
     * The rows recorded since the last reset().
     *
     * @return array
     */
    public function rows()
    {
        return $this->_rows;
    }
}
$sink = new AuditSink();
$db->responder = function ($sql, $params) use ($sink) {
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $sink->add($sql, (array)$params);
        return [];
    }
    return null;
};

$user = (new User())->set('id', 7)->set('name', 'operator');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
$GLOBALS['currentUser'] = $user;

/**
 * Gives user 7 exactly these permissions.
 *
 * @param array $perms the permission strings
 *
 * @return void
 */
function grant(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
}

/**
 * The denied rows among the given audit INSERTs that name a permission.
 *
 * @param array  $rows the [sql, params] pairs
 * @param string $perm the permission
 *
 * @return array the matching params
 */
function deniedFor(array $rows, $perm)
{
    $out = [];
    foreach ($rows as $row) {
        $values = array_values($row[1]);
        if (in_array('denied', $values, true)
            && in_array($perm, $values, true)
            && in_array('access.inline', $values, true)
        ) {
            $out[] = $row[1];
        }
    }
    return $out;
}

/**
 * Runs $fn and answers what it threw.
 *
 * @param callable $fn the call
 *
 * @return array [message, code], or ['', 0] when nothing was thrown
 */
function thrown(callable $fn)
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return [$e->getMessage(), (int)$e->getCode()];
    }
    return ['', 0];
}

// ---- assertPermission() itself -------------------------------------------

grant(['host.delete']);
$sink->reset();
list($msg, $code) = thrown(function () {
    Authorization::assertPermission('host.delete', 'refused');
});
$t->check('allowed: nothing is thrown', '' === $msg && 0 === $code);
$t->check('allowed: no audit row is written', [] === $sink->rows());

grant(['host.view']);
$sink->reset();
list($msg, $code) = thrown(function () {
    Authorization::assertPermission('host.delete', 'No hosts for you.');
});
$t->check('denied: throws code 403', 403 === $code);
$t->check('denied: throws the caller\'s message', 'No hosts for you.' === $msg);
$t->check(
    'denied: one auditLog row, denied, access.inline, host.delete ('
    . json_encode($sink->rows()) . ')',
    1 === count($sink->rows()) && 1 === count(deniedFor($sink->rows(), 'host.delete'))
);

$sink->reset();
list($msg, $code) = thrown(function () {
    Authorization::assertPermission('host.delete');
});
$t->check(
    'denied with no message: the generic refusal, code 403',
    'You do not have permission to perform this action.' === $msg
    && 403 === $code
);
$t->check('denied with no message: one row', 1 === count($sink->rows()));

// ---- refuses() ------------------------------------------------------------

grant(['host.view']);
$sink->reset();
$answer = Authorization::refuses('host.delete');
$t->check('refuses() without the permission: true', true === $answer);
$t->check(
    'refuses() without the permission: exactly one DENIED host.delete row ('
    . json_encode($sink->rows()) . ')',
    1 === count($sink->rows()) && 1 === count(deniedFor($sink->rows(), 'host.delete'))
);

grant(['host.delete']);
$sink->reset();
$answer = Authorization::refuses('host.delete');
$t->check('refuses() with the permission: false', false === $answer);
$t->check('refuses() with the permission: no audit row', [] === $sink->rows());

// ---- caller: BootPin::issueForImage() and issueForSession() ---------------

$pinRefusal = 'You do not have permission to request a PIN.';
foreach (['issueForImage', 'issueForSession'] as $method) {
    grant(['image.view']);
    $sink->reset();
    list($msg, $code) = thrown(function () use ($method) {
        BootPin::$method(5, 7, 10);
    });
    $t->check(
        "$method() without task.task: 403 with the PIN refusal ($code, $msg)",
        403 === $code && $pinRefusal === $msg
    );
    $t->check(
        "$method() without task.task: one DENIED task.task row",
        1 === count(deniedFor($sink->rows(), 'task.task'))
    );
    // With task.task the refusal is not this one, and no row is written
    // for task.task. What fails next on the fake database does not matter.
    grant(['task.task']);
    $sink->reset();
    list($msg, $code) = thrown(function () use ($method) {
        BootPin::$method(5, 7, 10);
    });
    $t->check(
        "$method() with task.task: not refused for it",
        $pinRefusal !== $msg && [] === deniedFor($sink->rows(), 'task.task')
    );
}

// ---- caller: RouteJoining::_joiningCreate() on an existing group -----------------

$existing = new class {
    public function exists($name)
    {
        return true;
    }
};
$join = function () use ($existing) {
    Route::asValue(
        function () use ($existing) {
            FogTestHarness::callStatic(
                'RouteJoining',
                '_joiningCreate',
                [new \FOG\Router\ReadScope(), 'group', $existing, (object)['names' => ['lab'], 'hosts' => []]]
            );
        }
    );
};
grant(['group.create']);
$sink->reset();
list($msg, $code) = thrown($join);
$t->check(
    "join on an existing group without group.edit: 403 with the refusal ($code)",
    403 === $code
    && 'You do not have permission to edit an existing group' === $msg
);
$t->check(
    'join on an existing group without group.edit: one DENIED group.edit row',
    1 === count(deniedFor($sink->rows(), 'group.edit'))
);
grant(['group.create', 'group.edit']);
$sink->reset();
list($msg, $code) = thrown($join);
$t->check(
    'join on an existing group with group.edit: no DENIED row',
    [] === deniedFor($sink->rows(), 'group.edit')
);

// ---- caller: Route::task() on a group with conflicts=replace --------------

$cgi = trim((string)shell_exec('command -v php-cgi 2>/dev/null'));
$out = '';
if ('' !== $cgi) {
    $body = '{"taskTypeID":1,"conflicts":"replace"}';
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ap-err-');
    $proc = proc_open(
        array_merge([$cgi, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string)strlen($body),
            'QUERY_STRING' => 'case=taskreplace',
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]
    );
    if (is_resource($proc)) {
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
    }
    @unlink($errFile);
}
$t->check('php-cgi is available to drive Route::task()', '' !== $cgi);
$t->check(
    'task replace without task.task: 403 with the unchanged body ('
    . trim($out) . ')',
    1 === preg_match(
        '/^STATUS 403 \{"error":"You may not cancel tasks"\}$/m',
        $out
    )
);
$t->check(
    'task replace without task.task: one DENIED task.task row',
    1 === preg_match('/^DENIED=1$/m', $out)
);

$t->finish();
