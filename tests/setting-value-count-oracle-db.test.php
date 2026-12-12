<?php
/**
 * A filter on a setting's value must not count a sensitive setting.
 *
 * maskSensitiveSetting() removes the value of FOG_TFTP_FTP_PASSWORD and its
 * kin from a response, and _applySettingValueScope() drops those rows from a
 * list a value filter matched. But /setting/count asks the database for a
 * count and never builds rows, and a list's recordsFiltered comes from the
 * database too. So `value=<guess>` or `value[gte]=m` still changed a number the
 * caller could read: a yes/no answer about a value the response hides.
 *
 * The exclusion is in the SQL now (listem(), _sensitiveSettingExclusion()), so
 * the rows, recordsFiltered and the count agree. This needs a real database
 * to prove it, because a count only means something there.
 *
 * Needs FOG_TEST_DSN (SKIP without it). Creates its own database per process
 * (tests/lib/api-write-safety-db.php) and drops it.
 *
 * Usage: FOG_TEST_DSN=... php tests/setting-value-count-oracle-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP setting value count oracle: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$insert = $pdo->prepare(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (?, '', ?, 'Test')"
);
$insert->execute(['FOG_TFTP_FTP_PASSWORD', 'guess-secret-1']);
$insert->execute(['FOG_ORDINARY_TEST_SETTING', 'guess-ordinary-1']);

/**
 * The count and the list's recordsFiltered for one filter.
 *
 * @param string $filter The filter text.
 *
 * @return array [count total, list recordsFiltered, list names]
 */
$ask = static function ($filter) use ($db) {
    $q = '?filter=' . rawurlencode($filter);
    $count = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count' . $q)['body'], true);
    $list = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting' . $q)['body'], true);
    $names = array_map(static function ($row) {
        return $row['name'] ?? '';
    }, (array)($list['data'] ?? []));
    return [$count['total'] ?? null, $list['recordsFiltered'] ?? null, $names];
};

$forms = [
    'equality' => 'value=guess-secret-1',
    'a wildcard' => 'value=guess-secret*',
    'a list' => 'value=nope,guess-secret-1',
    'gte' => 'value[gte]=guess-secret',
    'lte' => 'value[lte]=guess-secret-1',
    'gt' => 'value[gt]=guess-secre',
    'like' => 'value[like]=guess-secret*',
    'ne' => 'value[ne]=zzz',
];
foreach ($forms as $label => $filter) {
    list($count, $filtered, $names) = $ask($filter);
    // lte and ne also match the settings the seed made, so for them the
    // count must equal the rows listed, which exclude the sensitive ones. The
    // other forms match only the sensitive setting, so the answer is 0.
    $expected = in_array($label, ['lte', 'ne'], true) ? count($names) : 0;
    $t->check("$label: the list does not hold it", !in_array('FOG_TFTP_FTP_PASSWORD', $names, true));
    $t->check("$label: /count agrees with the rows (got " . json_encode($count) . ", want $expected)", $count === $expected);
    $t->check("$label: recordsFiltered agrees with the rows (got " . json_encode($filtered) . ")", $filtered === $expected);
}
// A DataTables search in the request body reaches the same oracle: the body
// searches the value column with LIKE, and nothing about it is a ?filter=.
$bodies = [
    'a column search on value' => [
        'columns' => [['data' => 'value', 'searchable' => 'true', 'search' => ['value' => 'guess-secret']]],
        'search' => ['value' => '']
    ],
    'a global search with value searchable' => [
        'columns' => [['data' => 'value', 'searchable' => 'true', 'search' => ['value' => '']]],
        'search' => ['value' => 'guess-secret']
    ],
];
foreach ($bodies as $label => $body) {
    $form = http_build_query($body);
    $count = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $form)['body'], true);
    $list = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting', $form)['body'], true);
    $listNames = array_map(static function ($row) {
        return $row['name'] ?? '';
    }, (array)($list['data'] ?? []));
    $t->check("$label: /count does not count the sensitive setting (got " . json_encode($count['total'] ?? null) . ')', 0 === ($count['total'] ?? null));
    $t->check("$label: recordsFiltered is the SQL count, 0 (got " . json_encode($list['recordsFiltered'] ?? null) . ')', 0 === ($list['recordsFiltered'] ?? null));
    $t->check("$label: the list does not hold it", !in_array('FOG_TFTP_FTP_PASSWORD', $listNames, true));
    $cursor = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting?cursor=', $form)['body'], true);
    $t->check("$label in cursor mode: recordsFiltered is still the SQL count (got " . json_encode($cursor['recordsFiltered'] ?? null) . ')', 0 === ($cursor['recordsFiltered'] ?? null));
}
// Searching the KEY still finds the sensitive setting: the value column is
// searched as CASE WHEN key IN (sensitive keys) THEN NULL ELSE value END, so
// a sensitive row matches on its key and never on its value.
$keySearch = http_build_query([
    'columns' => [
        ['data' => 'name', 'searchable' => 'true', 'search' => ['value' => '']],
        ['data' => 'value', 'searchable' => 'true', 'search' => ['value' => '']]
    ],
    'search' => ['value' => 'FTP_PASSWORD']
]);
$count = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $keySearch)['body'], true);
$list = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting', $keySearch)['body'], true);
$listNames = array_map(static function ($row) {
    return $row['name'] ?? '';
}, (array)($list['data'] ?? []));
$t->check('a global search for the key finds the sensitive setting on the list', in_array('FOG_TFTP_FTP_PASSWORD', $listNames, true));
$t->check('and /count counts it (got ' . json_encode($count['total'] ?? null) . ')', ($count['total'] ?? 0) >= 1 && ($count['total'] ?? null) === ($list['recordsFiltered'] ?? -1));
$cursor = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting?cursor=', $keySearch)['body'], true);
$t->check('and cursor recordsFiltered agrees', ($cursor['recordsFiltered'] ?? null) === ($count['total'] ?? -1));

// SearchBuilder on value, on a real server. '!=', 'null', '!null' and
// '!contains' write the column expression twice. The expression must hold no
// placeholder, or the prepare fails with HY093 (emulation off) and the
// request answers 500. 'contains' on the sensitive value must match nothing.
$sb = static function ($condition, array $values) {
    return http_build_query([
        'columns' => [['data' => 'value', 'searchable' => 'true', 'search' => ['value' => '']]],
        'searchBuilder' => [
            'logic' => 'AND',
            'criteria' => [[
                'condition' => $condition,
                'data' => 'value',
                'origData' => 'value',
                'type' => 'string',
                'value' => $values
            ]]
        ]
    ]);
};
foreach (['!=' => ['x'], 'null' => [], '!null' => [], '!contains' => ['zzz']] as $cond => $vals) {
    $res = wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $sb($cond, $vals));
    $body = json_decode($res['body'], true);
    $t->check(
        "SearchBuilder '$cond' on value prepares on a real server (got " . substr((string)$res['body'], 0, 120) . ')',
        is_array($body) && isset($body['total'])
    );
}
$count = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $sb('contains', ['guess-secret']))['body'], true);
$t->check('SearchBuilder contains the sensitive value counts nothing (got ' . json_encode($count['total'] ?? null) . ')', 0 === ($count['total'] ?? null));
// '!=' reads a sensitive row's value as NULL, so the row matches whatever
// the guess is. What must hold: the count does not depend on the guess.
$right = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $sb('!=', ['guess-secret-1']))['body'], true);
$wrong = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $sb('!=', ['not-the-secret']))['body'], true);
$t->check(
    "SearchBuilder != on value gives the same count for a right and a wrong guess (got "
        . json_encode($right['total'] ?? null) . ' and ' . json_encode($wrong['total'] ?? null) . ')',
    is_int($right['total'] ?? null) && ($right['total'] ?? null) === ($wrong['total'] ?? -1)
);

// An ordinary setting is still found by a body search on its value.
$form = http_build_query([
    'columns' => [['data' => 'value', 'searchable' => 'true', 'search' => ['value' => 'guess-ordinary']]],
    'search' => ['value' => '']
]);
$count = json_decode(wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/count', $form)['body'], true);
$t->check('a body search on value still counts an ordinary setting', 1 === ($count['total'] ?? null));

list($count, $filtered, $names) = $ask('value=guess-ordinary-1');
$t->check('an ordinary setting is still counted by value', 1 === $count && 1 === $filtered && ['FOG_ORDINARY_TEST_SETTING'] === $names);
list($count, $filtered, $names) = $ask('value[gte]=guess-ordinary');
$t->check('an ordinary setting is still found by an operator', 1 === $count && 1 === $filtered);

$t->finish();
