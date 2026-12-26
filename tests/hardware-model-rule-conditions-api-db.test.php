<?php
/**
 * `conditions` on a hardware model rule over REST (#3828), through the real
 * router against a real scratch database, on the three prefixes: unversioned,
 * v1 and v2.
 *
 * THE RISK. A client that was written before #3828 knows source, mode and
 * pattern only. Its edit must not remove a condition it never saw, and a
 * condition less makes a rule match more machines. So:
 *  - a write without the field must leave the conditions as they are;
 *  - a list of a wrong shape must be refused whole, not stored in part;
 *  - a caller who may not give images must not widen a rule of a model that
 *    holds one by removing a condition;
 *  - two clients that send the same rule in two orders must not both store it;
 *  - the hash in the unique key must be neither readable nor writable.
 *
 * WHAT THIS PINS: each of these, a read, a list, a create, an edit and a bulk
 * edit, and that a client can send back what it read.
 *
 * The world: model 1 holds an image, model 2 holds nothing. Rule 11 is of model
 * 1 and has two conditions, rule 12 is of model 2 and has one.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-rule-conditions-api-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model rule conditions api db: FOG_TEST_DSN not set\n";
    exit(0);
}

const EDITOR = ['SNAP_PERMS' => 'hardwaremodel.view,hardwaremodel.edit'];
const TAG = ['source' => 'caseasset', 'mode' => 'prefix', 'pattern' => 'SALE'];
const TAG_TEXT = '[{"source":"caseasset","mode":"prefix","pattern":"SALE"}]';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'DELL INC.')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Image'), (2, 'Plain')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 900)');
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)')
    ->execute(['rules', hash('sha256', 'fog_cond_v2')]);
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `hardwareModelRules`');
    $pdo->prepare(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`, `hwrConditions`, `hwrConditionsKey`) VALUES '
        . "(11, 1, 1, 'sysproduct', 'exact', 'P11', 1, ?, ?), (12, 2, 1, 'sysproduct', 'exact', 'P12', 2, NULL, '')"
    )->execute([TAG_TEXT, hash('sha256', TAG_TEXT)]);
};
$stored = static function ($id) use ($pdo) {
    return $pdo->query("SELECT * FROM `hardwareModelRules` WHERE `hwrID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelRules`')->fetchColumn();
};
// One request. v2 takes a Bearer token over HTTPS and names modelId.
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
        $more + ($v2 ? ['HTTP_AUTHORIZATION' => 'Bearer fog_cond_v2', 'HTTPS' => 'on'] : [])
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
$said = static function ($r) {
    return ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 300);
};
$rule = static function (array $more = []) {
    return $more + ['modelID' => 2, 'manufacturerID' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'NEW'];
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
    $r = $call('GET', "$path/11");
    $read = $r['json'];
    $t->check(
        "$version: GET answers the list, and the first condition where it was" . $said($r),
        $ok($r) && [TAG] === ($read['conditions'] ?? null) && 'P11' === $read['pattern']
    );
    $t->check("$version: no answer has the hash" . $said($r), false === stripos($r['body'], 'conditionsKey'));
    $r = $call('GET', "$path/12");
    $t->check(
        "$version: one condition answers null" . $said($r),
        $ok($r) && array_key_exists('conditions', $r['json']) && null === $r['json']['conditions']
    );
    $r = $call('GET', $path);
    $rows = array_column((array)($r['json']['data'] ?? []), null, 'pattern');
    $t->check(
        "$version: a list answers the same" . $said($r),
        // The unversioned list names every column in _searchtypes, so look at the rows.
        $ok($r) && [TAG] === $rows['P11']['conditions'] && null === $rows['P12']['conditions']
            && !array_key_exists('conditionsKey', $rows['P11'])
    );
    $r = $call('GET', "$path?" . ($v2 ? 'filter[conditionsKey]=x' : 'conditionsKey=x'));
    $t->check(
        "$version: a filter on the hash finds nothing out" . $said($r),
        $r['status'] >= 400 || 2 === count((array)($r['json']['data'] ?? []))
    );
    $before = $stored(11);
    $r = $call('PUT', "$path/11", array_diff_key($read, ['id' => 0]));
    $t->check("$version: a client can send back what it read" . $said($r), $ok($r) && $before === $stored(11));

    // --- a write without the field ---
    $r = $call($edit, "$path/11", ['pattern' => 'P11B']);
    $row = $stored(11);
    $t->check(
        "$version: an edit without the field keeps the conditions" . $said($r),
        $ok($r) && 'P11B' === $row['hwrPattern'] && TAG_TEXT === $row['hwrConditions'] && $before['hwrConditionsKey'] === $row['hwrConditionsKey']
    );
    $r = $call('POST', $path, $rule());
    $t->check("$version: a create without the field has one condition" . $said($r), $ok($r) && null === $r['json']['conditions']);

    // --- a write with the field ---
    $seed();
    $r = $call('POST', $path, $rule(['conditions' => [
        ['pattern' => ' sale ', 'mode' => 'prefix', 'source' => 'caseasset'],
        ['source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'Gen 3']
    ]]));
    $t->check(
        "$version: a create answers the conditions sorted and normalized" . $said($r),
        $ok($r) && 'NEW' === $r['json']['pattern']
            && [['source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'GEN 3'], TAG] === $r['json']['conditions']
    );
    $r = $call('POST', $path, $rule(TAG + ['conditions' => [
        ['source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'gen 3'],
        ['source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'new']
    ]]));
    $t->check(
        "$version: the same rule in another order is 409, and the answer names no internal field" . $said($r),
        409 === $r['status'] && 3 === $count() && false === strpos($r['body'], 'conditionsKey')
    );
    $t->check(
        "$version: the text says that the rule exists, and the problem code stays (#3901)" . $said($r),
        false !== strpos($r['body'], 'This rule already exists for this manufacturer')
            && false === strpos($r['body'], 'The value of manufacturerID')
            && false !== strpos($r['body'], 'resource.duplicate')
    );
    $r = $call('POST', $path, $rule(['conditions' => [TAG]]));
    $t->check("$version: the same first condition with other extras is stored" . $said($r), $ok($r) && 4 === $count());
    $r = $call($edit, "$path/12", ['conditions' => [TAG]]);
    $t->check("$version: an edit adds a condition" . $said($r), $ok($r) && TAG_TEXT === $stored(12)['hwrConditions']);
    $r = $call($edit, "$path/12", ['conditions' => null]);
    // A null in an edit is no answer on the two old prefixes, as for every field.
    $t->check(
        "$version: an edit to null " . ($v2 ? 'removes them' : 'keeps them') . $said($r),
        $ok($r) && ($v2 ? null : TAG_TEXT) === $stored(12)['hwrConditions']
    );
    $call($edit, "$path/12", ['conditions' => [TAG]]);
    $r = $call($edit, "$path/12", ['conditions' => []]);
    $t->check(
        "$version: an edit to an empty list removes them" . $said($r),
        $ok($r) && null === $stored(12)['hwrConditions'] && '' === $stored(12)['hwrConditionsKey']
    );
    // The sort moves a condition between the three fields and the list. On v2 a
    // PUT looks again after its write, and must not take that for a change.
    foreach (
        [
            'other first' => [
                ['sysproduct', 'exact', 'AAAA'], ['sysversion', 'exact', 'BBBB'],
                ['caseasset', 'exact', 'AAAA'], ['sysversion', 'exact', 'BBBB'],
                ['sysversion', 'exact', 'BBBB'], ['caseasset', 'exact', 'AAAA']
            ],
            'one more' => [
                ['caseasset', 'prefix', 'SALE'], null,
                ['caseasset', 'prefix', 'SALE'], ['sysproduct', 'exact', 'P12'],
                ['sysproduct', 'exact', 'P12'], ['caseasset', 'prefix', 'SALE']
            ],
            'the last one goes' => [
                ['sysproduct', 'exact', 'P12'], ['caseasset', 'prefix', 'SALE'],
                ['caseasset', 'prefix', 'SALE'], null,
                ['caseasset', 'prefix', 'SALE'], null
            ]
        ] as $label => $six
    ) {
        $six = array_map(static function ($c) {
            return null === $c ? null : array_combine(['source', 'mode', 'pattern'], $c);
        }, $six);
        $r = $call('PUT', "$path/12", $six[0] + ['manufacturerID' => 1, 'modelID' => 2, 'order' => 2, 'conditions' => $six[1] ? [$six[1]] : []]);
        $was = $r['status'];
        $r = $call('PUT', "$path/12", $six[2] + ['manufacturerID' => 1, 'modelID' => 2, 'order' => 2, 'conditions' => $six[3] ? [$six[3]] : []]);
        $row = $stored(12);
        $t->check(
            "$version: PUT of all fields, $label, stores what it says ($was)" . $said($r) . ' ' . json_encode($row),
            200 === $was && $ok($r)
                && array_values($six[4]) === [$row['hwrSource'], $row['hwrMode'], $row['hwrPattern']]
                && ($six[5] ? [$six[5]] : null) === json_decode((string)$row['hwrConditions'], true)
                && ($six[5] ? [$six[5]] : null) === $r['json']['conditions']
        );
    }
    if ($v2) {
        $r = $call('PUT', "$path/12", $rule(['order' => 2]));
        $t->check('v2: PUT without the field is refused, as without any field' . $said($r), 422 === $r['status']);
    } else {
        $seed();
        $r = $call('PUT', "$path/join", ['ids' => [11, 12], 'conditions' => [TAG, ['source' => 'sysserial', 'mode' => 'exact', 'pattern' => 'S1']]]);
        $t->check(
            "$version: a bulk edit sets them on each rule" . $said($r),
            $ok($r) && $stored(11)['hwrConditions'] === $stored(12)['hwrConditions'] && false !== strpos((string)$stored(12)['hwrConditions'], '"S1"')
        );
    }

    // --- a list of a wrong shape ---
    $seed();
    $before = [$stored(11), $stored(12)];
    $six = [];
    foreach (['A', 'B', 'C', 'D', 'E'] as $serial) {
        $six[] = ['source' => 'sysserial', 'mode' => 'exact', 'pattern' => $serial];
    }
    foreach (
        [
            'text' => 'SALE',
            'empty text' => '',
            'JSON text' => TAG_TEXT,
            'true' => true,
            'a number' => 7,
            'one object' => TAG,
            'a list of text' => ['SALE'],
            'an unknown key' => [TAG + ['not' => true]],
            'a missing key' => [['source' => 'caseasset', 'mode' => 'prefix']],
            'a pattern that is a number' => [['pattern' => 1234] + TAG],
            'an unknown source' => [['source' => 'sysuuid'] + TAG],
            'a short pattern' => [['pattern' => 'SAL'] + TAG],
            'the same condition twice' => [TAG, TAG],
            'five after the first' => $six
        ] as $label => $bad
    ) {
        // v2 checks that the value is a list before the write, with a 422.
        $want = $v2 && (!is_array($bad) || TAG === $bad) ? 422 : 400;
        $r = $call($edit, "$path/12", ['conditions' => $bad, 'pattern' => 'CHANGED']);
        $t->check(
            "$version: an edit with $label is $want and writes nothing" . $said($r),
            $want === $r['status']
                && $before === [$stored(11), $stored(12)]
        );
        $r = $call('POST', $path, $rule(['conditions' => $bad]));
        $t->check(
            "$version: a create with $label is $want" . $said($r),
            $want === $r['status'] && 2 === $count()
        );
    }
    $r = $call($edit, "$path/12", ['conditionsKey' => str_repeat('a', 64)]);
    $t->check("$version: the hash cannot be written" . $said($r), $r['status'] >= 400 && $before === [$stored(11), $stored(12)]);

    // --- a stored list that cannot be read ---
    $pdo->exec("UPDATE `hardwareModelRules` SET `hwrConditions` = '[{' WHERE `hwrID` = 11");
    $r = $call('GET', "$path/11");
    $t->check("$version: a list that cannot be read answers null" . $said($r), $ok($r) && null === $r['json']['conditions']);
    $r = $call($edit, "$path/11", ['pattern' => 'P11C', 'conditions' => null]);
    $t->check(
        "$version: an edit that sends the null back does not make it a rule with one condition" . $said($r),
        400 === $r['status'] && ['P11', '[{'] === [$stored(11)['hwrPattern'], $stored(11)['hwrConditions']]
    );
    $r = $call('PUT', "$path/11", ['modelID' => 1, 'manufacturerID' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'P11C', 'order' => 1, 'conditions' => null]);
    $t->check(
        "$version: nor does a PUT of all fields" . $said($r),
        400 === $r['status'] && ['P11', '[{'] === [$stored(11)['hwrPattern'], $stored(11)['hwrConditions']]
    );
    $r = $call($edit, "$path/11", ['conditions' => []]);
    $t->check("$version: an empty list removes it" . $said($r), $ok($r) && null === $stored(11)['hwrConditions']);

    // --- who may ---
    $seed();
    $r = $call($edit, "$path/11", ['conditions' => []], EDITOR);
    $t->check(
        "$version: a condition does not go from a rule of a model with an image without the right to give images" . $said($r),
        403 === $r['status'] && $before[0] === $stored(11)
    );
    $r = $call($edit, "$path/12", ['conditions' => [TAG]], EDITOR);
    $t->check("$version: the same caller may change a rule of a model with nothing" . $said($r), $ok($r));
    $r = $call($edit, "$path/11", ['conditions' => []], ['SNAP_PERMS' => EDITOR['SNAP_PERMS'] . ',image.edit']);
    $t->check("$version: with that right the first one works too" . $said($r), $ok($r) && null === $stored(11)['hwrConditions']);

    // --- two writers at once ---
    $seed();
    $results = wsafeConcurrent(
        __FILE__,
        $db,
        [
            $request('POST', $path, $rule(['conditions' => [TAG]])),
            $request('POST', $path, $rule(TAG + ['conditions' => [['source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'NEW']]]))
        ],
        // The versioned prefixes take a credential only over HTTPS.
        'unversioned' === $version ? [] : ['HTTPS' => 'on']
    );
    $codes = array_column($results, 'status');
    sort($codes);
    $t->check(
        "$version: one rule in two orders at once is stored once, got " . json_encode($codes),
        409 === $codes[1] && $codes[0] < 300 && 3 === $count()
    );
    // One changes the first condition, so the sort moves it. The other adds one.
    // Whoever is second must read what the first one stored.
    $lost = [];
    foreach (range(1, 4) as $try) {
        $seed();
        $results = wsafeConcurrent(
            __FILE__,
            $db,
            [
                $request($edit, "$path/12", ['source' => 'sysserial', 'pattern' => 'S12']),
                $request($edit, "$path/12", ['conditions' => [['source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'GEN 3']]])
            ],
            'unversioned' === $version ? [] : ['HTTPS' => 'on']
        );
        $row = $stored(12);
        $got = [array_column($results, 'status'), $row['hwrSource'], $row['hwrPattern'], $row['hwrConditions']];
        if ([[200, 200], 'sysversion', 'GEN 3', '[{"source":"sysserial","mode":"exact","pattern":"S12"}]'] !== $got) {
            $lost[] = $got;
        }
    }
    $t->check("$version: two edits at once of one rule both land, lost " . json_encode($lost), [] === $lost);
}

$t->finish();
