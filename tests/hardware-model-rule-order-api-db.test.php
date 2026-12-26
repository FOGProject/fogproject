<?php
/**
 * `order` on a hardware model rule over REST (#3829), through the real router
 * against a real scratch database, on the three prefixes: unversioned, v1 and
 * v2.
 *
 * THE RISK. The first rule that matches gives a machine its model, and a model
 * can deploy an image with no login. REST sets fields directly and never sees
 * a page's checks. So:
 *  - a write of `order` must not leave two rules at one place, or a gap;
 *  - a value that is no place must be refused, not stored as 0, the top;
 *  - a caller with hardwaremodel.edit alone, or one bounded to sites, must not
 *    put a rule of a model with an image above a rule of another model;
 *  - a caller who may only create must not move the rules that exist;
 *  - a refused write must write nothing, the other fields included.
 *
 * WHAT THIS PINS: a read, a create, an edit and a bulk edit of `order`, the
 * bad values, the check of the right, two writers at once, and that a client
 * that reads the rules can make the same list again.
 *
 * The world: model 1 holds an image, models 2 and 3 hold nothing. Rules 11 and
 * 14 are of model 1, 12 of model 2, 13 of model 3.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-rule-order-api-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Called by apiRouteChild() before the request runs. ORDER_BOUND=1: the caller
 * is bounded to host 1, as an answer to API_SCOPE_IDS bounds one to a site.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    if ('1' !== (string)getenv('ORDER_BOUND')) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class () extends \FOG\Base\HookManager {
            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_IDS' === $event && 'host' === $arguments['classname']) {
                    $arguments['ids'] = [1];
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model rule order api db: FOG_TEST_DSN not set\n";
    exit(0);
}

const EDITOR = ['SNAP_PERMS' => 'hardwaremodel.view,hardwaremodel.edit'];

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Image'), (2, 'Plain'), (3, 'Other')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 900)');
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)')
    ->execute(['rules', hash('sha256', 'fog_order_v2')]);
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `hardwareModelRules`');
    $pdo->exec(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`) VALUES '
        . "(11, 1, 1, 'sysproduct', 'exact', 'P11', 1), (12, 2, 1, 'sysproduct', 'exact', 'P12', 2), "
        . "(13, 3, NULL, 'sysproduct', 'exact', 'P13', 3), (14, 1, 1, 'sysproduct', 'exact', 'P14', 4)"
    );
};
// The patterns in list order. Empty when the numbers are not 1, 2, 3.
$list = static function () use ($pdo) {
    $rows = $pdo->query(
        'SELECT `hwrPattern`, `hwrOrder` FROM `hardwareModelRules` ORDER BY `hwrOrder` IS NULL, `hwrOrder`, `hwrID`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);

    return array_map('intval', array_values($rows)) === range(1, count($rows))
        ? implode(' ', array_map('strval', array_keys($rows)))
        : 'numbers: ' . json_encode($rows);
};
const SEEDED = 'P11 P12 P13 P14';

/**
 * One request. v2 takes a Bearer token over HTTPS and names modelId.
 */
$request = static function ($method, $path, $body, array $more = []) {
    $v2 = 0 === strpos($path, 'api/v2/');
    if ($v2 && is_array($body)) {
        $keys = preg_replace('/ID$/', 'Id', array_map('strval', array_keys($body)));
        $body = array_combine($keys, array_values($body));
    }

    return [
        $method,
        '/fog/' . $path,
        null === $body ? '' : (string)json_encode($body),
        $more + ($v2 ? ['HTTP_AUTHORIZATION' => 'Bearer fog_order_v2', 'HTTPS' => 'on'] : [])
    ];
};
$call = static function ($method, $path, $body = null, array $more = []) use ($db, $request) {
    list(, $uri, $raw, $headers) = $request($method, $path, $body, $more);
    $r = wsafeRequest(__FILE__, $db, $method, $uri, $raw, $headers, 0 !== strpos($path, 'api/v2/'));
    $r['json'] = json_decode($r['body'], true);

    return $r;
};
$ok = static function ($r) {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$said = static function ($r) use ($list) {
    return ', got ' . $r['status'] . ' ' . $list() . ' ' . substr($r['body'], 0, 200);
};
$rule = static function ($pattern, array $more = [], $model = 2) {
    return $more + [
        'modelID' => $model,
        'manufacturerID' => 1,
        'source' => 'sysproduct',
        'mode' => 'exact',
        'pattern' => $pattern
    ];
};

foreach (
    [
        'unversioned' => 'hardwaremodelrule',
        'v1' => 'api/v1/hardwaremodelrule',
        'v2' => 'api/v2/hardware-model-rules'
    ] as $version => $path
) {
    $v2 = 'v2' === $version;
    $edit = $v2 ? 'PATCH' : 'PUT';
    $seed();

    // --- read ---
    $r = $call('GET', "$path/13");
    $read = $r['json']['data'] ?? $r['json'];
    $t->check(
        "$version: GET answers the place of a rule, got " . substr($r['body'], 0, 200),
        $ok($r) && 3 === ('unversioned' === $version ? (int)($read['order'] ?? 0) : ($read['order'] ?? null))
    );

    $call($edit, "$path/14", ['order' => 1]);
    $r = $call('GET', "$path?sort=order");
    preg_match_all('/"pattern":\s*"(P\d+)"/', $r['body'], $sorted);
    if ($v2) {
        $t->check('v2: a list cannot sort by order, whose column can be NULL' . $said($r), $r['status'] >= 400);
    } else {
        $t->check(
            "$version: a list can sort by order, got " . $r['status'] . ' ' . implode(' ', $sorted[1]),
            $ok($r) && 'P14 P11 P12 P13' === implode(' ', $sorted[1])
        );
    }
    $seed();

    // --- create ---
    $r = $call('POST', $path, $rule('NEW-END'));
    $t->check("$version: a new rule goes to the end" . $said($r), $ok($r) && SEEDED . ' NEW-END' === $list());
    $r = $call('POST', $path, $rule('NEW-2', ['order' => 2]));
    $t->check(
        "$version: a create with order 2 moves the others down" . $said($r),
        $ok($r) && 'P11 NEW-2 P12 P13 P14 NEW-END' === $list()
    );
    $r = $call('POST', $path, $rule('NEW-99', ['order' => 99]));
    $t->check(
        "$version: a create past the end goes to the end" . $said($r),
        $ok($r) && 'P11 NEW-2 P12 P13 P14 NEW-END NEW-99' === $list()
    );

    // --- edit ---
    $seed();
    $r = $call($edit, "$path/13", ['order' => 1]);
    $t->check("$version: an edit to 1 puts a rule at the top" . $said($r), $ok($r) && 'P13 P11 P12 P14' === $list());
    $r = $call($edit, "$path/13", ['order' => 3]);
    $t->check("$version: an edit to 3 puts it at the third place" . $said($r), $ok($r) && 'P11 P12 P13 P14' === $list());
    $r = $call($edit, "$path/12", ['pattern' => 'P12B']);
    $t->check("$version: an edit without order keeps the place" . $said($r), $ok($r) && 'P11 P12B P13 P14' === $list());
    $seed();
    $r = $call($edit, "$path/12", ['order' => null]);
    // A null in an edit is no answer on the two old prefixes, as for every field.
    $t->check(
        "$version: an edit to null " . ($v2 ? 'is the end' : 'keeps the place') . $said($r),
        $ok($r) && ($v2 ? 'P11 P13 P14 P12' : SEEDED) === $list()
    );
    if ($v2) {
        $seed();
        $whole = $rule('P12', ['order' => 4, 'conditions' => null]);
        $r = $call('PUT', "$path/12", $whole);
        $t->check('v2: PUT takes order with the other fields' . $said($r), $ok($r) && 'P11 P13 P14 P12' === $list());
        unset($whole['order']);
        $r = $call('PUT', "$path/12", $whole);
        $t->check('v2: PUT without order is refused, as without any field' . $said($r), 422 === $r['status']);
    } else {
        $seed();
        $r = $call('PUT', "$path/join", ['ids' => [13, 14], 'order' => 1]);
        $t->check(
            "$version: a bulk edit leaves every rule at a place of its own" . $said($r),
            $ok($r) && 'P14 P13 P11 P12' === $list()
        );
    }

    // --- a value that is no place ---
    $seed();
    foreach ([0, -1, 1.5, 'top', true, [1], '1 OR 1'] as $bad) {
        $label = json_encode($bad);
        $r = $call($edit, "$path/14", ['order' => $bad, 'pattern' => 'CHANGED']);
        $t->check(
            "$version: an edit to $label is refused and writes nothing" . $said($r),
            in_array($r['status'], [400, 422], true) && SEEDED === $list()
        );
        $r = $call('POST', $path, $rule('BAD', ['order' => $bad]));
        $t->check(
            "$version: a create with order $label is refused" . $said($r),
            in_array($r['status'], [400, 422], true) && SEEDED === $list()
        );
    }

    // --- who may ---
    $r = $call($edit, "$path/14", ['order' => 2], EDITOR);
    $t->check(
        "$version: a rule of a model with an image does not go up without the right to give images" . $said($r),
        403 === $r['status'] && SEEDED === $list()
    );
    // P12 goes below P14, so model 1 gains by a write to a rule of model 2.
    $r = $call($edit, "$path/12", ['order' => 4], EDITOR);
    $t->check(
        "$version: nor does another rule go down below it" . $said($r),
        403 === $r['status'] && SEEDED === $list()
    );
    $r = $call($edit, "$path/13", ['order' => 2], EDITOR);
    $t->check(
        "$version: a move that gives a model with an image nothing is allowed" . $said($r),
        $ok($r) && 'P11 P13 P12 P14' === $list()
    );
    $seed();
    $r = $call($edit, "$path/13", ['order' => 1], ['SNAP_PERMS' => 'hardwaremodel.view']);
    $t->check("$version: view alone does not move a rule" . $said($r), 403 === $r['status'] && SEEDED === $list());
    $both = ['SNAP_PERMS' => EDITOR['SNAP_PERMS'] . ',image.edit'];
    $r = $call($edit, "$path/12", ['order' => 4], $both + ['ORDER_BOUND' => '1']);
    $t->check(
        "$version: a caller bounded to sites does not put a model with an image higher" . $said($r),
        403 === $r['status'] && SEEDED === $list()
    );
    $r = $call($edit, "$path/12", ['order' => 4], $both);
    $t->check(
        "$version: the same caller with no bounds does" . $said($r),
        $ok($r) && 'P11 P13 P14 P12' === $list()
    );
    $seed();
    if (!$v2) {
        // P13 may go to 2, and P14 may not.
        $r = $call('PUT', "$path/join", ['ids' => [13, 14], 'order' => 2], EDITOR);
        $t->check(
            "$version: a bulk edit that is refused for its second rule writes nothing" . $said($r),
            403 === $r['status'] && SEEDED === $list()
        );
    }
    $creator = ['SNAP_PERMS' => 'hardwaremodel.view,hardwaremodel.create'];
    $r = $call('POST', $path, $rule('NEW', ['order' => 4]), $creator);
    $t->check(
        "$version: a create before the end needs the right to edit" . $said($r),
        403 === $r['status'] && SEEDED === $list()
    );
    foreach (['with no order' => [], 'at the end' => ['order' => 5]] as $label => $more) {
        $seed();
        $r = $call('POST', $path, $rule('NEW', $more), $creator);
        $t->check(
            "$version: a create $label does not" . $said($r),
            $ok($r) && SEEDED . ' NEW' === $list()
        );
    }

    // --- what a client reads, it can write back ---
    $seed();
    $call($edit, "$path/14", ['order' => 2]);
    $order = $list();
    $kept = [];
    foreach ([11, 12, 13, 14] as $id) {
        $r = $call('GET', "$path/$id");
        $read = $r['json']['data'] ?? $r['json'];
        $body = [];
        foreach (['modelID', 'manufacturerID', 'source', 'mode', 'pattern', 'order'] as $field) {
            $body[$field] = $read[$v2 ? preg_replace('/ID$/', 'Id', $field) : $field] ?? null;
        }
        $kept[(int)$body['order']] = $body;
    }
    ksort($kept);
    $pdo->exec('DELETE FROM `hardwareModelRules`');
    foreach ($kept as $body) {
        $call('POST', $path, $body);
    }
    $t->check(
        "$version: the rules that GET answered make the same list again, got " . $list(),
        'P11 P14 P12 P13' === $order && $order === $list()
    );

    // --- two at once ---
    $seed();
    foreach (
        [
            'two creates at the top' => [
                ['POST', $path, $rule('RACE-A', ['order' => 1])],
                ['POST', $path, $rule('RACE-B', ['order' => 1])]
            ],
            'two moves' => [[$edit, "$path/13", ['order' => 1]], [$edit, "$path/12", ['order' => 1]]],
            'a create and a delete' => [['POST', $path, $rule('RACE-C')], ['DELETE', "$path/11", null]]
        ] as $label => $pair
    ) {
        $results = wsafeConcurrent(
            __FILE__,
            $db,
            array_map(static function (array $one) use ($request) {
                return $request(...$one);
            }, $pair),
            // The versioned prefixes take a credential only over HTTPS.
            'unversioned' === $version ? [] : ['HTTPS' => 'on']
        );
        $codes = array_column($results, 'status');
        $t->check(
            "$version: $label leave one list with no gap, got " . json_encode($codes) . ' ' . $list(),
            2 === count(array_filter($results, $ok)) && 0 !== strpos($list(), 'numbers')
        );
    }
}

$t->finish();
