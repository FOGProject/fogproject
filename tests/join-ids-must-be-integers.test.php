<?php
/**
 * PUT /{class}/join takes whole-number ids only (#2843).
 *
 * What broke: Route::_joiningUpdate() passed the body's `ids` to
 * Route::listem(['id' => ...]) unchecked. listem() compiles a '%' or '*' in a
 * scalar filter value to LIKE, so {"ids":["%"]} resolved to every row of the
 * class and the bulk edit wrote them all.
 *
 * What this pins, driving _joiningUpdate() against a fake database:
 *
 *   1. ids of ["%"], ["*"], [], ["1a"], [0], [-1], a bare string "%", a
 *      number and an absent ids are refused with a 400.
 *   2. A refusal reads and writes nothing: no SELECT on `users` and no write.
 *   3. [1, "2"] is accepted and the join runs (control: the guard is not a
 *      blanket refusal).
 *
 * DB-free. FogTestHarness::fakeDb() logs every prepared statement.
 *
 * Usage: php tests/join-ids-must-be-integers.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('join-ids-integers');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$userVars = FOGCore::getClass('User', '', true);
$cols = $userVars['databaseFields'];

// listem() reads through the PDO layer. Name the id so the row survives.
$db->pdo->rowCount = 1;
$db->pdo->countValue = 0;
$db->pdo->rowFactory = function ($columns, $n) use ($cols) {
    $row = [];
    foreach ($columns as $col) {
        $row[$col] = '';
    }
    $row[$cols['id']] = 1;
    $row[$cols['name']] = 'probe';
    return $row;
};

// The load by id, through query(). Every column, so nothing reads as unset.
$userRow = [];
foreach ($cols as $column) {
    $userRow[$column] = '';
}
$userRow[$cols['id']] = 1;
$userRow[$cols['name']] = 'probe';

// Every write to `users`.
$writes = new ArrayObject();
$db->responder = function ($sql, $params) use ($userRow, $writes) {
    if (preg_match('/^\s*(INSERT|UPDATE|REPLACE)\b[^(]*`users`/i', $sql)) {
        $writes[] = $params;
    }
    if (false !== strpos($sql, 'FROM `users`')
        && false !== strpos($sql, ':id')
    ) {
        return $userRow;
    }
    return null;
};

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$classVars = FogTestHarness::callStatic('Route', '_classVars', ['User']);

/**
 * Run one join body. Returns [message, code, number of users SELECTs, writes].
 */
$join = function ($body) use ($classVars, $db, $writes) {
    $writes->exchangeArray([]);
    $from = count($db->pdo->log);
    $msg = '';
    $code = -1;
    try {
        Route::asValue(
            function () use ($classVars, $body) {
                FogTestHarness::callStatic(
                    'Route',
                    '_joiningUpdate',
                    ['user', $classVars, (object)$body]
                );
            }
        );
        $code = 0;
    } catch (\Throwable $e) {
        $msg = (string)$e->getMessage();
        $code = (int)$e->getCode();
    }
    $reads = 0;
    foreach (array_slice($db->pdo->log, $from) as $sql) {
        if (false !== strpos($sql, '`users`')) {
            $reads++;
        }
    }
    return [$msg, $code, $reads, count($writes)];
};

// A value that is not a whole number is refused before any read or write.
$refused = [
    'ids ["%"]' => ['ids' => ['%'], 'display' => 'x'],
    'ids ["*"]' => ['ids' => ['*'], 'display' => 'x'],
    'ids ["1a"]' => ['ids' => ['1a'], 'display' => 'x'],
    'ids ["-1"] (a string)' => ['ids' => ['-1'], 'display' => 'x'],
    'ids [" 1"]' => ['ids' => [' 1'], 'display' => 'x'],
    'ids [1, "%"]' => ['ids' => [1, '%'], 'display' => 'x'],
    'ids "%" (a string)' => ['ids' => '%', 'display' => 'x'],
    'ids 5 (a number)' => ['ids' => 5, 'display' => 'x'],
    'ids [1.5]' => ['ids' => [1.5], 'display' => 'x'],
    'ids [true]' => ['ids' => [true], 'display' => 'x'],
    'ids [null]' => ['ids' => [null], 'display' => 'x'],
    'ids [[1]]' => ['ids' => [[1]], 'display' => 'x'],
];
foreach ($refused as $label => $body) {
    list($msg, $code, $reads, $nWrites) = $join($body);
    $t->check("$label is refused with 400 (code $code, '$msg')", 400 === $code);
    $t->check("$label reads no user row (reads $reads)", 0 === $reads);
    $t->check("$label writes nothing (writes $nWrites)", 0 === $nWrites);
}

// Absent, empty and non-positive ints keep the old answer: no error. The
// fake database answers id 1 to any read, so only the code is pinned here.
foreach ([
    'ids absent' => ['display' => 'x'],
    'ids []' => ['ids' => [], 'display' => 'x'],
    'ids [0]' => ['ids' => [0], 'display' => 'x'],
    'ids [-1]' => ['ids' => [-1], 'display' => 'x'],
] as $label => $body) {
    list($msg, $code) = $join($body);
    $t->check("$label is not refused (code $code, '$msg')", 0 === $code);
}

// Control: whole numbers, as int or digit string, run the join and write.
foreach ([
    'ids [1, "2"]' => [1, '2'],
    'ids ["007"]' => ['007'],
] as $label => $ids) {
    list($msg, $code, $reads, $nWrites) = $join(['ids' => $ids, 'display' => 'Whole']);
    $t->check("$label is accepted (code $code, '$msg')", 0 === $code && '' === $msg);
    $t->check("$label reads the users (reads $reads)", $reads > 0);
    $t->check("$label writes (writes $nWrites)", 0 < $nWrites);
}

// A non-whole imageID is refused, as a numeric invalid id already is. It
// threw only for numeric input, so '%' was written as the imageID.
$groupRefused = '';
try {
    (new FOG\Items\Group())->addImage('%');
} catch (\Throwable $e) {
    $groupRefused = $e->getMessage();
}
$t->check(
    "Group::addImage('%') is refused (got '$groupRefused')",
    false !== strpos($groupRefused, 'Select a valid image')
);

// POST /group/join looks an existing name up exactly. A scalar '%' compiled
// to LIKE and matched every group, so the hosts joined all of them.
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'AS `total`')) {
        return ['total' => 1];
    }
    return null;
};
$from = count($db->log);
try {
    Route::asValue(
        function () {
            FogTestHarness::callStatic(
                'Route',
                '_joiningCreate',
                ['group', FOGCore::getClass('GroupManager'), (object)['names' => ['%']]]
            );
        }
    );
} catch (\Throwable $e) {
    // What happens after the lookup is not under test.
    $e = null;
}
$groupSelects = [];
foreach (array_slice($db->log, $from) as $sql) {
    if (false !== strpos($sql, 'FROM `groups`')) {
        $groupSelects[] = $sql;
    }
}
$t->check('the group name lookup ran', count($groupSelects) > 0);
$likes = 0;
$ins = 0;
foreach ($groupSelects as $sql) {
    $likes += substr_count($sql, 'LIKE');
    $ins += substr_count($sql, ' IN (');
}
$t->check("the name '%' is not compiled to LIKE (LIKE $likes)", 0 === $likes);
$t->check("the name '%' is matched with IN (IN $ins)", $ins > 0);

$t->finish();
