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
 *     Route::_joiningCreate() on an existing group. Each refuses exactly as
 *     before (403, same message) and now writes the row. The "and hosts"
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

// ---- caller: Route::_joiningCreate() on an existing group -----------------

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
                'Route',
                '_joiningCreate',
                ['group', $existing, (object)['names' => ['lab'], 'hosts' => []]]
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

$t->finish();
