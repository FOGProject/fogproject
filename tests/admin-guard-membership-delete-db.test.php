<?php
/**
 * The last-administrator guard judges a membership or permission row delete
 * (#3346), against a real scratch database.
 *
 * THE RISK.
 *  - RouteEntityDelete::_assertDeleteGuards() returned early for a class not
 *    in its list, and the list held only user, role and usergroup. So
 *    DELETE /rolepermission/{id} on the last '*' row, or
 *    DELETE /roleuserassociation/{id} on the row that makes the last
 *    administrator one, answered 200, and no account could administer FOG.
 *    The two user group classes had the same gap. dev-branch calls the
 *    guard for every class.
 *  - Race: the guard read the rows outside any lock. Two deletes, of the
 *    last two administrators' rows, each saw the other administrator, and
 *    both landed.
 *  - Fails open: the guard read the rows it judged through Route::getIds(),
 *    which turns a rejected query into []. With no owner to judge, the
 *    delete went through. The same held for the read of the ids the delete
 *    removes: with no id to judge, the DELETE by the filter still ran.
 *
 * Each class is tried through the REST single delete (Route::delete()) and
 * through deletemass(): the row that holds the last administrator is
 * refused and stays; a row that does not is deleted. A filter that matches
 * no row of these classes still succeeds. Two processes then delete the
 * last two administrators' rows at once, and exactly one succeeds. Last, a
 * failed guard read, and a failed id read, each refuse the delete.
 *
 * FOG_TEST_SERIAL: two processes race for the named lock
 * fog_admin_guard_<md5 of the database>; CPU load from neighbors skews the
 * timing.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/admin-guard-membership-delete-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP admin guard membership delete db: FOG_TEST_DSN not set\n";
    exit(0);
}

define('AGM_MARKER', 'AGM-RESULT:');

/**
 * Signs in a caller who holds '*' but has no row in users, so it is not
 * counted as an administrator: the rows decide the answer.
 *
 * @return void
 */
function agmSignIn()
{
    $user = (new \FOG\Items\User())->set('id', 10)->set('name', 'u10');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [10 => ['*']]);
}

// Child: bind to the parent's database, wait at DELETEMASS_API for the other
// child, then delete one roleUserAssoc row and print the status.
if (false !== getenv('AGM_CHILD_DB')) {
    FogTestHarness::boot('admin-guard-membership-delete-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('AGM_CHILD_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    agmSignIn();
    $dir = (string)getenv('AGM_BARRIER');
    $me = (string)getenv('AGM_ME');
    $other = (string)getenv('AGM_OTHER');
    // DELETEMASS_API fires after the guard and before the DELETE. Each child
    // waits there for the other, for 4 seconds at most. Without the lock,
    // both pass the guard before either deletes.
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'DELETEMASS_API',
        static function () use ($dir, $me, $other) {
            touch($dir . '/' . $me);
            $until = microtime(true) + 4;
            while (!file_exists($dir . '/' . $other) && microtime(true) < $until) {
                usleep(50000);
            }
        }
    );
    $code = 0;
    try {
        Route::asValue(static function () {
            Route::deletemass('roleuserassociation', ['id' => [(int)getenv('AGM_ROW')]]);
        });
    } catch (\Throwable $e) {
        $code = (int)$e->getCode() ?: 1;
    }
    echo AGM_MARKER . $code . "\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('admin-guard-membership-delete-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
agmSignIn();

$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};

/*
 * One administrator, user 20, and one plain user, user 22.
 *  - Role 1 holds '*' (rpID 1) and 'host.view' (rpID 2). Role 2 holds
 *    'host.view' (rpID 3).
 *  - $viaGroup false: user 20 holds role 1 (ruaID 1), user 22 holds role 2
 *    (ruaID 2).
 *  - $viaGroup true: user 20 is in group 7 (ugmID 1), which holds role 1
 *    (rugID 1); user 22 is in group 8 (ugmID 2), which holds role 2
 *    (rugID 2).
 */
$reset = static function ($viaGroup) use ($pdo) {
    foreach ([
        'roleUserAssoc', 'roleUserGroupAssoc', 'userGroupMembers',
        'userGroups', 'rolePermissions', 'roles', 'users'
    ] as $table) {
        $pdo->exec('DELETE FROM `' . $table . '`');
    }
    $pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'Administrator'), (2, 'Viewer')");
    $pdo->exec(
        'INSERT INTO `rolePermissions` (`rpID`, `rpRoleID`, `rpName`) '
        . "VALUES (1, 1, '*'), (2, 1, 'host.view'), (3, 2, 'host.view')"
    );
    foreach ([20 => 'admin', 21 => 'admin-b', 22 => 'plain'] as $id => $name) {
        $pdo->exec(
            'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAuthSource`, `uAPIOnly`) '
            . "VALUES ($id, '$name', 'x', '', '0')"
        );
    }
    if (!$viaGroup) {
        $pdo->exec(
            'INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) '
            . "VALUES (1, 'a', 1, 20), (2, 'b', 2, 22)"
        );
        return;
    }
    $pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`, `ugDesc`) VALUES (7, 'admins', ''), (8, 'viewers', '')");
    $pdo->exec(
        'INSERT INTO `userGroupMembers` (`ugmID`, `ugmName`, `ugmGroupID`, `ugmUserID`) '
        . "VALUES (1, 'a', 7, 20), (2, 'b', 8, 22)"
    );
    $pdo->exec(
        'INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugName`, `rugGroupID`, `rugRoleID`) '
        . "VALUES (1, 'a', 7, 1), (2, 'b', 8, 2)"
    );
};

// A top-level delete. A refusal throws; answers [status, body], 0 for a
// delete that landed.
$attempt = static function (callable $delete) {
    try {
        Route::asValue($delete);
    } catch (\Throwable $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [0, ''];
};
$paths = [
    'single DELETE' => static function ($class, $id) {
        return static function () use ($class, $id) {
            Route::delete($class, $id);
        };
    },
    'deletemass' => static function ($class, $id) {
        return static function () use ($class, $id) {
            Route::deletemass($class, ['id' => [$id]]);
        };
    },
];

// class => [group scenario, table, id column, the last admin's row, a row
// that is not].
$cases = [
    'rolepermission' => [false, 'rolePermissions', 'rpID', 1, 2],
    'roleuserassociation' => [false, 'roleUserAssoc', 'ruaID', 1, 2],
    'usergroupmember' => [true, 'userGroupMembers', 'ugmID', 1, 2],
    'roleusergroupassociation' => [true, 'roleUserGroupAssoc', 'rugID', 1, 2],
];

foreach ($cases as $class => list($viaGroup, $table, $idCol, $lastRow, $otherRow)) {
    $has = static function ($id) use ($count, $table, $idCol) {
        return 1 === $count(
            'SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $idCol . '` = ' . (int)$id
        );
    };
    foreach ($paths as $path => $make) {
        $reset($viaGroup);
        list($code, $body) = $attempt($make($class, $lastRow));
        $t->check(
            "$class $path: the last administrator's row is refused, got $code $body",
            $code >= 400 && $has($lastRow) && $has($otherRow)
        );
        $reset($viaGroup);
        list($code, $body) = $attempt($make($class, $otherRow));
        $t->check(
            "$class $path: a row that is not the last administrator's is deleted, got $code $body",
            0 === $code && !$has($otherRow) && $has($lastRow)
        );
    }
    // A filter that matches no row deletes nothing, and keeps its success.
    $reset($viaGroup);
    list($code, $body) = $attempt($paths['deletemass']($class, 999));
    $t->check(
        "$class deletemass: a filter that matches no row succeeds, got $code $body",
        0 === $code && $has($lastRow) && $has($otherRow)
    );
}

// --- race: two processes delete the last two administrators' rows ----------
// Users 20 (ruaID 1) and 21 (ruaID 3) both hold role 1.
$reset(false);
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) VALUES (3, 'c', 1, 21)");
$barrier = tempnam(sys_get_temp_dir(), 'agm-barrier-');
unlink($barrier);
mkdir($barrier, 0700);
$running = [];
foreach ([['a', 'b', 1], ['b', 'a', 3]] as list($me, $other, $row)) {
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'agm-err-');
    $env = getenv();
    $env['AGM_CHILD_DB'] = $db;
    $env['AGM_BARRIER'] = $barrier;
    $env['AGM_ME'] = $me;
    $env['AGM_OTHER'] = $other;
    $env['AGM_ROW'] = (string)$row;
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        dirname(__DIR__),
        $env
    );
    $running[] = [$process, $pipes, $errFile];
}
$codes = [];
foreach ($running as list($process, $pipes, $errFile)) {
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    @unlink($errFile);
    $codes[] = preg_match('/' . AGM_MARKER . '(\d+)/', $out, $m) ? (int)$m[1] : -1;
}
foreach (['a', 'b'] as $f) {
    @unlink($barrier . '/' . $f);
}
@rmdir($barrier);
sort($codes);
$t->check(
    'race: of two deletes of the last two administrators, exactly one succeeds, got ' . json_encode($codes),
    0 === $codes[0] && $codes[1] >= 400
);
$t->check(
    'race: one administrator row is left',
    1 === $count('SELECT COUNT(*) FROM `roleUserAssoc` WHERE `ruaRoleID` = 1')
);

// --- fails closed: a failed guard read refuses the delete -------------------
/**
 * The real database, except that a query the test names reads as failed,
 * as PDODB answers a rejected query: get() gives false.
 */
class AgmFailingDb
{
    /** @var object the real PDODB */
    private $_inner;
    /** @var callable sql => bool, true to fail it */
    private $_fails;
    /** @var bool whether the last query failed */
    private $_failed = false;

    /**
     * @param object   $inner the real PDODB
     * @param callable $fails sql => bool
     */
    public function __construct($inner, callable $fails)
    {
        $this->_inner = $inner;
        $this->_fails = $fails;
    }

    /**
     * @param string $sql    the statement
     * @param array  $data   vsprintf data
     * @param array  $params bound values
     *
     * @return $this
     */
    public function query($sql, $data = [], $params = [])
    {
        $this->_failed = (bool)call_user_func($this->_fails, (string)$sql);
        if (!$this->_failed) {
            $this->_inner->query($sql, $data, $params);
        }
        return $this;
    }

    /**
     * @param mixed ...$args fetch() arguments
     *
     * @return $this
     */
    public function fetch(...$args)
    {
        if (!$this->_failed) {
            $this->_inner->fetch(...$args);
        }
        return $this;
    }

    /**
     * @param mixed ...$args get() arguments
     *
     * @return mixed
     */
    public function get(...$args)
    {
        return $this->_failed ? false : $this->_inner->get(...$args);
    }

    /**
     * @param string $name the method
     * @param array  $args its arguments
     *
     * @return mixed
     */
    public function __call($name, $args)
    {
        return $this->_inner->$name(...$args);
    }

    /**
     * @param string $name the property
     *
     * @return mixed
     */
    public function __get($name)
    {
        return $this->_inner->$name;
    }
}

// The guard's read of which user a roleUserAssoc row belongs to: it names
// ruaUserID and ruaID, and not ruaRoleID. adminExistsGiven()'s own read
// names ruaRoleID; the delete's id read names ruaID alone.
$realDb = FogTestHarness::getStatic('FOGBase', 'DB');
FogTestHarness::setStatic(
    'FOGBase',
    'DB',
    new AgmFailingDb(
        $realDb,
        static function ($sql) {
            return false !== strpos($sql, 'ruaUserID')
                && false !== strpos($sql, 'ruaID')
                && false === strpos($sql, 'ruaRoleID');
        }
    )
);
$reset(false);
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaID`, `ruaName`, `ruaRoleID`, `ruaUserID`) VALUES (3, 'c', 1, 21)");
list($code, $body) = $attempt($paths['deletemass']('roleuserassociation', 1));
FogTestHarness::setStatic('FOGBase', 'DB', $realDb);
$t->check(
    'fails closed: a failed guard read refuses the delete, got ' . $code . ' ' . $body,
    $code >= 400 && 1 === $count('SELECT COUNT(*) FROM `roleUserAssoc` WHERE `ruaID` = 1')
);

// The read of the ids the delete removes: it names ruaID and no other
// roleUserAssoc column. A failed read gave the guard no row to judge, and
// the DELETE by the same filter still ran.
FogTestHarness::setStatic(
    'FOGBase',
    'DB',
    new AgmFailingDb(
        $realDb,
        static function ($sql) {
            return 0 === stripos(ltrim($sql), 'SELECT')
                && false !== strpos($sql, 'ruaID')
                && false === strpos($sql, 'ruaUserID')
                && false === strpos($sql, 'ruaRoleID');
        }
    )
);
$reset(false);
list($code, $body) = $attempt($paths['deletemass']('roleuserassociation', 1));
FogTestHarness::setStatic('FOGBase', 'DB', $realDb);
$t->check(
    'fails closed: a failed id read refuses the delete, got ' . $code . ' ' . $body,
    $code >= 400 && 2 === $count('SELECT COUNT(*) FROM `roleUserAssoc`')
);

// --- the lock outlives an outer transaction's COMMIT ------------------------
// A join PUT saves every row in one transaction, and a save's assocSetter()
// deletes through deletemass() inside it. Released at the end of
// deletemass(), the lock let a second request read the uncommitted rows'
// old state and pass the guard too. $pdo is a second connection, so
// IS_USED_LOCK() there shows whether this request still holds the lock.
$lockHeld = static function () use ($pdo) {
    return null !== $pdo->query(
        "SELECT IS_USED_LOCK(CONCAT('fog_admin_guard_', MD5(DATABASE())))"
    )->fetchColumn();
};
$reset(false);
$heldInside = null;
$realDb->transaction(static function () use ($lockHeld, &$heldInside) {
    Route::asValue(static function () {
        Route::deletemass('roleuserassociation', ['id' => [2]]);
    });
    $heldInside = $lockHeld();
});
$t->check(
    'outer transaction: the lock is still held after deletemass() returns',
    true === $heldInside
);
$t->check(
    'outer transaction: the COMMIT releases the lock, and the row is gone',
    !$lockHeld() && 1 === $count('SELECT COUNT(*) FROM `roleUserAssoc`')
);

$t->finish();
