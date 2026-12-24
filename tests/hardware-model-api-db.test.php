<?php
/**
 * The hardware model REST classes, through the real router against a real
 * scratch database (#2651, ADR 0056 D6, D10).
 *
 * THE RISK. The catalog (manufacturers, aliases, models, rules) and the model
 * of a host are written over the REST API, which sets fields directly and
 * never sees a page's checks. Without the checks in the models and in
 * Route::deletemass():
 *  - a rule with a 3 character wildcard, an unknown source or mode, or an
 *    empty pattern is stored, and it matches a whole fleet;
 *  - a manufacturer a rule names is deleted, or refused with no reason;
 *  - a deleted model leaves its hosts pinned to "no model" (the Manual flag
 *    stays at 1);
 *  - a PUT that sets the model of a host leaves the Manual flag at 0, so the
 *    next inventory post overwrites the choice;
 *  - a model id that names nothing reaches the foreign key and answers 500.
 *
 * Every request builds the REAL router in a php-cgi child, with the legacy
 * token pair of user 1 (tests/lib/api-write-safety-db.php). The scratch
 * database gets the foreign keys this feature declares (hosts.hostHardwareModelID
 * SET NULL), because the manifest creates tables without them.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-api-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model api db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The foreign keys a model delete leans on, read from the reconciler's own
// declaration (schema-constraints.php, group 23): the model's rules go by
// CASCADE and its hosts' model id by SET NULL.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if (23 !== ($fk['group'] ?? null) || 'hardwareModels' !== $fk['parent']) {
        continue;
    }
    $pdo->exec(
        'ALTER TABLE `' . $fk['child'] . '` ADD CONSTRAINT `fk_' . $fk['child'] . '_' . $fk['column'] . '` '
        . 'FOREIGN KEY (`' . $fk['column'] . '`) REFERENCES `' . $fk['parent'] . '` (`' . $fk['pcolumn'] . '`) '
        . 'ON DELETE ' . $fk['action']
    );
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'lab-1')");

/**
 * One request as user 1 with the legacy token pair.
 *
 * @param string $method the verb
 * @param string $path   the path after the webroot
 * @param array  $body   the JSON body, or null for none
 *
 * @return array as apiRouteRun(), plus `json` (the decoded body)
 */
$call = static function ($method, $path, $body = null) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        []
    );
    $r['json'] = json_decode($r['body'], true);

    return $r;
};
$ok = static function ($r) {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$one = static function ($sql, array $args = []) use ($pdo) {
    $q = $pdo->prepare($sql);
    $q->execute($args);

    return $q->fetchColumn();
};
$host = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `hostHardwareModelID` AS m, `hostHardwareModelManual` AS f FROM `hosts` WHERE `hostID` = 1'
    )->fetch(\PDO::FETCH_ASSOC);
};

// --- manufacturers -----------------------------------------------------------
$r = $call('POST', 'hardwaremanufacturer', ['name' => 'Lenovo']);
$lenovo = (int)$one('SELECT `hwfID` FROM `hardwareManufacturers` WHERE `hwfName` = ?', ['Lenovo']);
$t->check('create a manufacturer: 2xx and a row, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && $lenovo > 0);
$r = $call('POST', 'hardwaremanufacturer', ['name' => 'LENOVO']);
$t->check('a manufacturer name that differs only in case is 409 (the unique key), got ' . $r['status'], 409 === $r['status']);
$r = $call('POST', 'hardwaremanufacturer', ['name' => '   ']);
$t->check('a blank manufacturer name is refused, got ' . $r['status'], $r['status'] >= 400 && $r['status'] < 500);
$t->check('no row came from the refused names', 1 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturers`'));

// --- aliases -----------------------------------------------------------------
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $lenovo, 'alias' => ' Lenovo   Group  limited ']);
$t->check('create an alias: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the alias is stored normalized',
    'LENOVO GROUP LIMITED' === $one('SELECT `hwaAlias` FROM `hardwareManufacturerAliases` WHERE `hwaManufacturerID` = ?', [$lenovo])
);
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $lenovo, 'alias' => 'lenovo group limited']);
$t->check('the same alias in another case is 409, got ' . $r['status'], 409 === $r['status']);
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $lenovo, 'alias' => 'lenovo']);
$t->check('an alias that is a manufacturer name is 400, got ' . $r['status'], 400 === $r['status']);
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $lenovo, 'alias' => '']);
$t->check('an empty alias is refused, got ' . $r['status'], $r['status'] >= 400 && $r['status'] < 500);

// --- models and rules --------------------------------------------------------
$r = $call('POST', 'hardwaremodel', ['name' => 'T580', 'description' => 'ThinkPad T580']);
$model = (int)$one('SELECT `hwmID` FROM `hardwareModels` WHERE `hwmName` = ?', ['T580']);
$t->check('create a model: 2xx and a row, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && $model > 0);
$r = $call('POST', 'hardwaremodel', ['name' => 't580']);
$t->check('a duplicate model name is 409, got ' . $r['status'], 409 === $r['status']);

// --- the firmware policy (ADR 0057) --------------------------------------------
$policy = static function () use ($one, $model) {
    return $one('SELECT `hwmFirmwarePolicy` FROM `hardwareModels` WHERE `hwmID` = ?', [$model]);
};
$t->check('a new model holds the policy "" (use the global setting)', '' === $policy());
$r = $call('GET', 'hardwaremodel/' . $model);
$t->check(
    'GET returns firmwarePolicy "", got ' . substr($r['body'], 0, 200),
    $ok($r) && '' === ($r['json']['firmwarePolicy'] ?? null)
);
foreach (['none', 'required', 'off', ''] as $value) {
    $r = $call('PUT', 'hardwaremodel/' . $model, ['firmwarePolicy' => $value]);
    $t->check(
        "PUT firmwarePolicy '$value': 2xx and stored, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $ok($r) && $value === $policy()
    );
}
$call('PUT', 'hardwaremodel/' . $model, ['firmwarePolicy' => 'required']);
$r = $call('GET', 'hardwaremodel/' . $model);
$t->check('GET returns the stored policy required', 'required' === ($r['json']['firmwarePolicy'] ?? null));
foreach (['bogus', 'None', ' none', 'disabled', 'notify'] as $value) {
    $r = $call('PUT', 'hardwaremodel/' . $model, ['firmwarePolicy' => $value]);
    $t->check(
        "PUT firmwarePolicy '$value' is 400 and changes nothing, got " . $r['status'],
        400 === $r['status'] && 'required' === $policy()
    );
}
$r = $call('POST', 'hardwaremodel', ['name' => 'PolicyBogus', 'firmwarePolicy' => 'bogus']);
$t->check(
    'POST with a bogus firmwarePolicy is 400 and creates no row, got ' . $r['status'],
    400 === $r['status'] && 0 === (int)$one('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmName` = ?', ['PolicyBogus'])
);
$call('PUT', 'hardwaremodel/' . $model, ['firmwarePolicy' => '']);

$rule = static function (array $over) use ($lenovo, $model) {
    return $over + [
        'modelID' => $model,
        'manufacturerID' => $lenovo,
        'source' => 'sysversion',
        'mode' => 'exact',
        'pattern' => 'ThinkPad T580',
    ];
};
$rows = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelRules`')->fetchColumn();
};
foreach ([
    'a 3 character prefix' => ['mode' => 'prefix', 'pattern' => 'Thi'],
    'a 3 character suffix' => ['mode' => 'suffix', 'pattern' => '580'],
    'a 3 character contains' => ['mode' => 'contains', 'pattern' => ' T5'],
    'an unknown source' => ['source' => 'sysserial'],
    'an unknown mode' => ['mode' => 'regex'],
    'an empty pattern' => ['pattern' => '  '],
    'a pattern over 250 characters' => ['pattern' => str_repeat('A', 251)],
] as $label => $over) {
    $r = $call('POST', 'hardwaremodelrule', $rule($over));
    $t->check("$label is 400, got " . $r['status'], 400 === $r['status']);
}
$t->check('no refused rule was stored', 0 === $rows());
$r = $call('POST', 'hardwaremodelrule', $rule(['pattern' => '  thinkpad   t580 ']));
$t->check('create an exact rule: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the pattern is stored normalized',
    'THINKPAD T580' === $one('SELECT `hwrPattern` FROM `hardwareModelRules` WHERE `hwrModelID` = ?', [$model])
);
$r = $call('POST', 'hardwaremodelrule', $rule(['pattern' => 'THINKPAD T580']));
$t->check('the same rule again is 409, got ' . $r['status'], 409 === $r['status']);
$r = $call('POST', 'hardwaremodelrule', $rule(['mode' => 'prefix', 'pattern' => 'ThinkPad T']));
$t->check('a 10 character prefix is stored, got ' . $r['status'], $ok($r) && 2 === $rows());
$r = $call('POST', 'hardwaremodelrule', $rule(['mode' => 'contains', 'pattern' => '100%_X']));
$t->check('% and _ are stored as they are, got ' . $r['status'], $ok($r) && 1 === (int)$one('SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrPattern` = ?', ['100%_X']));
$ruleID = (int)$one('SELECT `hwrID` FROM `hardwareModelRules` WHERE `hwrMode` = ?', ['prefix']);
$r = $call('PUT', 'hardwaremodelrule/' . $ruleID, ['pattern' => 'ab']);
$t->check('an edit to a 2 character wildcard pattern is 400, got ' . $r['status'], 400 === $r['status']);
$t->check('the stored pattern did not change', 'THINKPAD T' === $one('SELECT `hwrPattern` FROM `hardwareModelRules` WHERE `hwrID` = ?', [$ruleID]));

// --- the model of a host ------------------------------------------------------
$r = $call('PUT', 'host/1', ['hardwareModelID' => $model]);
$t->check('PUT a model on a host: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the host holds the model and the Manual flag is 1',
    [$model, 1] === array_map('intval', array_values((array)$host()))
);
// An empty string, not JSON null: RouteEntityWrite::_applyEditFields() skips a key whose
// value is null (isset()), for every class, so a null never reaches the model.
$r = $call('PUT', 'host/1', ['hardwareModelID' => '', 'hardwareModelManual' => 0]);
$t->check('PUT an empty id and Manual 0: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$h = $host();
$t->check('the host returns to automatic: no model, Manual 0', null === $h['m'] && 0 === (int)$h['f']);
$r = $call('PUT', 'host/1', ['hardwareModelID' => 999999]);
$t->check('a model id that names no model is 400, got ' . $r['status'], 400 === $r['status']);
$h = $host();
$t->check('the host did not change', null === $h['m'] && 0 === (int)$h['f']);
// A JSON true is no id: filter_var(true, FILTER_VALIDATE_INT) is 1.
$r = $call('PUT', 'host/1', ['hardwareModelID' => true]);
$h = $host();
$t->check('a boolean model id is 400 and stores nothing, got ' . $r['status'], 400 === $r['status'] && null === $h['m'] && 0 === (int)$h['f']);
$r = $call('PUT', 'host/1', ['hardwareModelID' => 'abc']);
$t->check('a model id that is not a number is refused, got ' . $r['status'], $r['status'] >= 400 && $r['status'] < 500);
$r = $call('PUT', 'host/1', ['description' => 'edited']);
$h = $host();
$t->check('an edit that does not touch the model leaves Manual alone', $ok($r) && 0 === (int)$h['f']);
$r = $call('PUT', 'host/1', ['hardwareModelID' => $model, 'hardwareModelManual' => 0]);
$h = $host();
$t->check('a caller that sends Manual 0 with the model decides the flag itself', $ok($r) && $model === (int)$h['m'] && 0 === (int)$h['f']);
$r = $call('PUT', 'host/1', ['hardwareModelID' => $model]);
$h = $host();
$t->check('a PUT of the model it already holds does not set Manual', $ok($r) && 0 === (int)$h['f']);
$r = $call('PUT', 'host/1', ['hardwareModelManual' => 1]);
$h = $host();
$t->check('a person can pin the host with Manual 1 alone', $ok($r) && 1 === (int)$h['f'] && $model === (int)$h['m']);

// --- deletes -----------------------------------------------------------------
$r = $call('DELETE', 'hardwaremanufacturer/' . $lenovo);
$t->check('delete a manufacturer a rule names: 409, got ' . $r['status'], 409 === $r['status']);
$t->check(
    'the 409 names the count of rules',
    false !== strpos($r['body'], '3 rule(s)')
);
$t->check(
    'the manufacturer and its alias are still there',
    1 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturers` WHERE `hwfID` = ?', [$lenovo])
        && 1 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturerAliases`')
);
$r = $call('DELETE', 'hardwaremodel/' . $model);
$t->check('delete a model: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$h = $host();
$t->check('the host held by the model has no model and Manual 0', null === $h['m'] && 0 === (int)$h['f']);
$t->check('the rules of the model are gone', 0 === $rows());
$r = $call('DELETE', 'hardwaremanufacturer/' . $lenovo);
$t->check('delete the manufacturer now no rule names: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the manufacturer and its alias are gone',
    0 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturers`')
        && 0 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturerAliases`')
);

// --- name length is in characters ---------------------------------------------
// The columns hold characters (utf8mb3). 100 characters of 3 bytes are 300
// bytes, and a byte count would refuse them.
$euro = "\u{20ac}";
$lira = "\u{20a4}";
$r = $call('POST', 'hardwaremodel', ['name' => str_repeat($euro, 100)]);
$t->check('a 100 character model name of 3-byte characters is accepted, got ' . $r['status'], $ok($r));
$r = $call('POST', 'hardwaremodel', ['name' => str_repeat($euro, 251)]);
$t->check('a 251 character model name is 400, got ' . $r['status'], 400 === $r['status']);
$r = $call('POST', 'hardwaremanufacturer', ['name' => str_repeat($euro, 100)]);
$t->check('a 100 character manufacturer name of 3-byte characters is accepted, got ' . $r['status'], $ok($r));
$wideMaker = (int)$one('SELECT `hwfID` FROM `hardwareManufacturers` LIMIT 1');
$r = $call('POST', 'hardwaremanufacturer', ['name' => str_repeat($lira, 251)]);
$t->check('a 251 character manufacturer name is 400, got ' . $r['status'], 400 === $r['status']);
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $wideMaker, 'alias' => str_repeat($lira, 100)]);
$t->check('a 100 character alias of 3-byte characters is accepted, got ' . $r['status'], $ok($r));
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => $wideMaker, 'alias' => str_repeat($lira, 251)]);
$t->check('a 251 character alias is 400, got ' . $r['status'], 400 === $r['status']);
$t->check(
    'one row each from the accepted names, none from the refused',
    1 === (int)$one('SELECT COUNT(*) FROM `hardwareModels`')
        && 1 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturers`')
        && 1 === (int)$one('SELECT COUNT(*) FROM `hardwareManufacturerAliases`')
);

// --- a model delete that fails releases nobody --------------------------------
$pinModel = (int)$one('SELECT `hwmID` FROM `hardwareModels` LIMIT 1');
$call('PUT', 'host/1', ['hardwareModelID' => $pinModel]);
$t->check('setup: the host is pinned to the model', [$pinModel, 1] === array_map('intval', array_values((array)$host())));
// The model holds a rule, so the test sees whether a refused delete keeps it.
$pdo->prepare(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . 'VALUES (?, (SELECT `hwfID` FROM `hardwareManufacturers` LIMIT 1), ?, ?, ?)'
)->execute([$pinModel, 'sysproduct', 'exact', 'KEEP ME ON A REFUSED DELETE']);
$modelRules = static function () use ($one, $pinModel) {
    return (int)$one('SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrModelID` = ?', [$pinModel]);
};
$t->check('setup: the model holds a rule', $modelRules() >= 1);
$rulesBefore = $modelRules();
// A BEFORE DELETE trigger on the scratch database makes the delete fail
// without a test hook in the production code.
$pdo->exec(
    'CREATE TRIGGER `hwm_block_delete` BEFORE DELETE ON `hardwareModels` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked'"
);
$r = $call('DELETE', 'hardwaremodel/' . $pinModel);
$t->check('a delete the database refuses is not 2xx, got ' . $r['status'], !$ok($r));
$t->check('the refused delete left the model', 1 === (int)$one('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = ?', [$pinModel]));
$t->check(
    'the refused delete left the host pinned (Manual 1), got ' . json_encode($host()),
    [$pinModel, 1] === array_map('intval', array_values((array)$host()))
);
$t->check('the refused delete left the model\'s rules, got ' . $modelRules(), $rulesBefore === $modelRules());
$pdo->exec('DROP TRIGGER `hwm_block_delete`');
$r = $call('DELETE', 'hardwaremodel/' . $pinModel);
$h = $host();
$t->check('the same delete without the trigger lands and releases the host', $ok($r) && null === $h['m'] && 0 === (int)$h['f']);
$t->check('the model\'s rules went with it (foreign key cascade)', 0 === $modelRules());

$t->finish();
