<?php
/**
 * PUT /{class}/join takes whole-number ids only (#2843).
 *
 * What broke: RouteJoining::_joiningUpdate() passed the body's `ids` to
 * Route::listem(['id' => ...]) unchecked. _buildSql() compiles a '%' in a
 * scalar filter value to LIKE, so {"ids":"%"} resolved to every row of the
 * class and the bulk edit wrote them all. (A list compiled to IN, so
 * {"ids":["%"]} matched nothing; it is refused now too.)
 *
 * What this pins, driving _joiningUpdate() against a fake database:
 *
 *   1. A value that is not a whole number is refused with a 400: ["%"],
 *      ["*"], ["1a"], ["-1"], [" 1"], [1, "%"], "%", [1.5], 1.5, a bool, a
 *      null element and a nested array.
 *   2. A refusal reads and writes nothing: no SELECT on `users` and no write.
 *   3. Every input that worked before still works. Absent, [], "" and null
 *      match nothing (`1=0`, no write). [0] and [-1] bind 0 and -1. [1, "2"],
 *      ["007"], 5, "5" and [7.0] are accepted and write.
 *   4. Group::addImage() refuses "%" and clears the image for false.
 *   5. POST /group/join looks a name up with IN, never LIKE.
 *
 * DB-free. FogTestHarness::fakeDb() logs every prepared statement.
 *
 * Usage: php tests/join-ids-must-be-integers.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Managers\GroupManager;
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
$db->pdo->rowFactory = function ($columns, $n) use ($cols, $db) {
    // prepare() logs the statement before it builds the rows. A statement
    // that matches nothing (`WHERE 1=0`) answers no row, as a real server.
    if (false !== strpos((string)end($db->pdo->log), '1=0')) {
        return null;
    }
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
$writes = new \ArrayObject();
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

$classVars = FogTestHarness::callStatic('RouteRead', '_classVars', ['User']);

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
                    'RouteJoining',
                    '_joiningUpdate',
                    [new \FOG\Router\ReadScope(), 'user', $classVars, (object)$body]
                );
            }
        );
        $code = 0;
    } catch (\Throwable $e) {
        $msg = (string)$e->getMessage();
        $code = (int)$e->getCode();
    }
    $reads = 0;
    $noMatch = 0;
    foreach (array_slice($db->pdo->log, $from) as $sql) {
        if (false !== strpos($sql, '`users`')) {
            $reads++;
        }
        if (false !== strpos($sql, '1=0')) {
            $noMatch++;
        }
    }
    return [
        $msg,
        $code,
        $reads,
        count($writes),
        $noMatch,
        implode("\n", array_slice($db->pdo->log, $from))
    ];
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
    'ids 1.5 (a scalar)' => ['ids' => 1.5, 'display' => 'x'],
    'ids true (a scalar)' => ['ids' => true, 'display' => 'x'],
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

// Absent, empty, '' and null keep the old answer: no error, nothing matches
// (the empty IN compiles to `1=0`), nothing is written.
foreach ([
    'ids absent' => ['display' => 'x'],
    'ids []' => ['ids' => [], 'display' => 'x'],
    'ids ""' => ['ids' => '', 'display' => 'x'],
    'ids null' => ['ids' => null, 'display' => 'x'],
] as $label => $body) {
    list($msg, $code, , $nWrites, $noMatch) = $join($body);
    $t->check("$label is not refused (code $code, '$msg')", 0 === $code);
    $t->check("$label matches nothing (1=0 in $noMatch statements)", $noMatch > 0);
    $t->check("$label writes nothing (writes $nWrites)", 0 === $nWrites);
}

// Ints of 0 or less are kept and bound as given: they match no row.
foreach ([
    'ids [0]' => [0, 0],
    'ids [-1]' => [-1, -1],
] as $label => $pair) {
    list($msg, $code, , , , $sqlText) = $join(['ids' => [$pair[0]], 'display' => 'x']);
    $t->check("$label is not refused (code $code, '$msg')", 0 === $code);
    $t->check(
        "$label reads with IN ('{$pair[1]}')",
        false !== strpos($sqlText, "IN ('{$pair[1]}')")
    );
}

// Control: whole numbers run the join and write. A bare whole id is a list
// of one; a whole float is that int.
foreach ([
    'ids [1, "2"]' => [1, '2'],
    'ids ["007"]' => ['007'],
    'ids 5' => 5,
    'ids "5"' => '5',
    'ids [7.0]' => [7.0],
    'ids 7.0' => 7.0,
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
// false cleared the image before, as null and '' do. It is not refused.
$falseRefused = '';
try {
    (new FOG\Items\Group())->addImage(false);
} catch (\Throwable $e) {
    $falseRefused = $e->getMessage();
}
$t->check(
    "Group::addImage(false) is not refused (got '$falseRefused')",
    false === strpos($falseRefused, 'Select a valid image')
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
                'RouteJoining',
                '_joiningCreate',
                [new \FOG\Router\ReadScope(), 'group', new GroupManager(), (object)['names' => ['%']]]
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
