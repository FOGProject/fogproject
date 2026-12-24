<?php
/**
 * The sort and the cursor of a v2 list, through the REAL router on a REAL
 * database:
 *
 *  - every text and enum field that a list can sort by pages forward and back
 *    over each row once, in the order of the database;
 *  - a cursor belongs to its class, filter, sort and fields. On another query,
 *    or changed by one character, it is a 422. The limit can change.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-sort-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Router\Route;
use FOG\Router\V2Entity;
use FOG\Router\V2Routes;

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 sort: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the sort of v2 was not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-sort');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$get = static function ($path, $prefix = '/fog/api/v2') use ($db) {
    $r = wsafeRequest(__FILE__, $db, 'GET', $prefix . $path, '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
    $r['json'] = json_decode($r['body'], true);
    $r['code'] = (string)($r['json']['code'] ?? '');

    return $r;
};
/** Every id of a list in the order of the pages, forward and then back. */
$walk = static function ($path, $limit) use ($get) {
    $seen = [[], []];
    $cursor = $last = null;
    for ($i = 0; $i < 60; $i++) {
        $r = $get($path . "&limit=$limit" . (null === $cursor ? '' : '&cursor=' . $cursor));
        if (200 !== $r['status']) {
            return 'status ' . $r['status'] . ' ' . $r['body'];
        }
        $seen[0] = array_merge($seen[0], array_column($r['json']['data'], 'id'));
        $last = $r['json'];
        $cursor = $r['json']['page']['nextCursor'];
        if (null === $cursor) {
            break;
        }
    }
    $seen[1] = array_column($last['data'], 'id');
    for ($i = 0; $i < 60 && null !== ($cursor = $last['page']['prevCursor']); $i++) {
        $r = $get($path . "&limit=$limit&cursor=$cursor");
        if (200 !== $r['status']) {
            return 'back: status ' . $r['status'];
        }
        $last = $r['json'];
        $seen[1] = array_merge(array_column($last['data'], 'id'), $seen[1]);
    }

    return $seen;
};

// ---- rows that are hard to page: values that differ after the cut, equal
// values, an empty one, letters of more than one byte, and two cases.
$text = [];
$long = str_repeat('é', 100);
foreach ([$long . 'b', $long . 'a', 'same', 'same', '', "o'k", 'Zed', 'zed', 'ünder', '5', '10'] as $i => $value) {
    $text[9700 + $i] = $value;
}
$insert = $pdo->prepare('INSERT INTO `printers` (`pID`, `pAlias`, `pDesc`, `pPort`, `pDefFile`, `pConfig`) VALUES (?, ?, ?, ?, ?, ?)');
foreach ($text as $id => $value) {
    // One description is null: it sorts beside the empty one.
    $insert->execute([$id, 'sort-' . $id, 9705 === $id ? null : $value, $value, '', 0 === $id % 2 ? 'iPrint' : 'Network']);
}

// ---- every list that sorts by a text or an enum.
$fields = 0;
foreach (V2Routes::all() as $route) {
    if ('list' !== $route['op']) {
        continue;
    }
    $class = $route['class'];
    foreach (V2Entity::sortable($class) as $name) {
        $field = V2Entity::fields($class)[$name];
        $kind = V2Entity::sortKind($field['definition']);
        if ('' === $kind) {
            continue;
        }
        $fields++;
        $vars = \FOG\Router\RouteRead::_classVars($class);
        $all = array_column($get($route['path'] . '?fields=id&limit=1000')['json']['data'] ?? [], 'id');
        if (count($all) > 60) {
            $all = array_slice($all, 0, 60);
        }
        $filter = '&filter[id][lte]=' . (count($all) ? max($all) : 0);
        $column = $vars['databaseFields'][$field['key']];
        $sql = "COALESCE(" . ['text' => "LEFT(`$column`, 100)", 'name' => "CAST(`$column` AS CHAR)", 'blank' => "`$column`"][$kind] . ", '')";
        foreach (['' => 'ASC', '-' => 'DESC'] as $sign => $dir) {
            $want = $all
                ? array_map('intval', $pdo->query("SELECT `{$vars['databaseFields']['id']}` FROM `{$vars['databaseTable']}` WHERE `{$vars['databaseFields']['id']}` IN (" . implode(',', $all) . ") ORDER BY $sql $dir, 1 ASC")->fetchAll(\PDO::FETCH_COLUMN))
                : [];
            $got = $walk($route['path'] . '?fields=id&sort=' . $sign . $name . $filter, max(2, (int)ceil(count($all) / 5)));
            $t->check(
                "$route[path] by $sign$name: " . (is_string($got) ? $got : json_encode([$want, $got])),
                [$want, $want] === $got
            );
        }
    }
}
$t->check("text and enum fields were found: $fields", $fields > 5);

// ---- the hard rows, one at a time, with two keys.
$hard = '/printers?fields=id&filter[id][gte]=9700&filter[id][lte]=9710&sort=';
foreach (['description', '-description', 'config,-description', '-config,port,name'] as $sort) {
    $a = $walk($hard . $sort, 1);
    $b = array_column($get($hard . $sort . '&limit=1000')['json']['data'] ?? [], 'id');
    $t->check("the hard rows by $sort: " . json_encode([$a, $b]), 11 === count($b) && [$b, $b] === $a);
}

// ---- a cursor belongs to one query.
$base = '/printers?limit=2&filter[id][gte]=9700&filter[name][like]=sort*&sort=description&fields=name,config';
$first = $get($base);
$cursor = (string)($first['json']['page']['nextCursor'] ?? '');
$t->check('the first page has a cursor: ' . $first['status'], '' !== $cursor);
$same = $get($base . '&cursor=' . $cursor);
$t->check('the same query takes it', 200 === $same['status'] && 2 === $same['json']['page']['returned']);
$t->check('in another order too', $same['json']['data'] === ($get('/printers?sort=description&fields=config,name&filter[name][like]=sort*&filter[id][gte]=9700&limit=2&cursor=' . $cursor)['json']['data'] ?? null));
$t->check('with another limit too', 3 === ($get(str_replace('limit=2', 'limit=3', $base) . '&cursor=' . $cursor)['json']['page']['returned'] ?? 0));
$json = (string)base64_decode(strtr($cursor, '-_', '+/'), true);
// v1 has it in `links`.
$v1 = json_decode($get('/printer?sort=name&cursor=&length=2', '/fog/api/v1')['body'], true);
parse_str((string)parse_url((string)($v1['links']['next'] ?? ''), PHP_URL_QUERY), $v1);
foreach (
    [
        'another filter value' => [str_replace('9700', '9701', $base), $cursor],
        'one filter less' => [str_replace('&filter[id][gte]=9700', '', $base), $cursor],
        'another sort' => [str_replace('sort=description', 'sort=-description', $base), $cursor],
        'other fields' => [str_replace('fields=name,config', 'fields=name', $base), $cursor],
        'no fields' => [str_replace('&fields=name,config', '', $base), $cursor],
        'another class' => ['/images?limit=2&sort=description', $cursor],
        'a changed value' => [$base, rtrim(strtr(base64_encode(str_replace('"d":"n"', '"d":"p"', $json)), '+/', '-_'), '=')],
        'no signature' => [$base, rtrim(strtr(base64_encode(substr($json, 16)), '+/', '-_'), '=')],
        'a cursor of v1' => ['/printers?limit=2&sort=name', (string)($v1['cursor'] ?? 'none')],
        'no base64' => [$base, '%21%21'],
        'a short one' => [$base, 'AAAA'],
        'a long one' => [$base, str_repeat('A', Route::CURSOR_MAX_BYTES + 23)],
    ] as $what => list($path, $with)
) {
    $r = $get($path . '&cursor=' . $with);
    $t->check("$what is a 422: " . $r['status'] . ' ' . $r['code'], 422 === $r['status'] && 'validation.invalid' === $r['code']);
}
$plain = json_decode((string)base64_decode(strtr((string)($v1['cursor'] ?? ''), '-_', '+/')), true);
$t->check('the cursor of v1 is as it was: ' . json_encode($plain), ['v', 's', 'k', 'd'] === array_keys((array)$plain));

$t->finish();
