<?php
/**
 * Sorting or comparing settings by value must not confirm a credential.
 *
 * Next to tests/setting-value-filter-oracle.test.php. A sensitive setting's
 * value is removed from the response, but its place in a sorted list, or its
 * presence in a [gt] / [lt] result, would tell a caller about the value. Three
 * doors, one rule:
 *
 *  - ?sort=value on the setting list is unknown, as a secret field is.
 *    ?fields=value stays allowed: the strip runs first, so the value is
 *    already gone for a sensitive row.
 *  - A DataTables order[] on the value column is skipped. That door was open
 *    before ?sort= existed.
 *  - An operator filter on value (value[gt]=x) drops every sensitive row, as
 *    the plain value=x filter does.
 *
 * The first two run the real route in php-cgi children (tests/lib/
 * api-route-cgi.php). The third runs the real listem() in this process on a
 * fake database that answers one sensitive and one ordinary setting.
 *
 * Usage: php tests/setting-value-sort-oracle.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    register_shutdown_function(
        static function () {
            $file = (string)getenv('API_SV_SQL_LOG');
            if ('' === $file) {
                return;
            }
            $db = FogTestHarness::getStatic('FOGBase', 'DB');
            file_put_contents($file, json_encode(['pdo' => $db->pdo->log, 'db' => $db->log]));
        }
    );
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the setting value oracle cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$script = __FILE__;
/**
 * One request, with the SQL it ran.
 *
 * @param string $uri  The request URI.
 * @param string $body The raw request body (a DataTables order).
 *
 * @return array apiRouteRun() answer plus json and sql.
 */
$run = static function ($uri, $body = '') use ($script) {
    $log = tempnam(sys_get_temp_dir(), 'fog-settingsort-');
    $r = apiRouteRun($script, 'GET', $uri, $body, true, ['API_SV_SQL_LOG' => $log]);
    $raw = json_decode((string)@file_get_contents($log), true);
    @unlink($log);
    $r['json'] = json_decode($r['body'], true);
    $r['sql'] = array_merge((array)($raw['pdo'] ?? []), (array)($raw['db'] ?? []));
    return $r;
};
$orderOf = static function (array $r) {
    foreach ($r['sql'] as $s) {
        if (1 === preg_match('/FROM\s+`globalSettings`.*?(ORDER BY[^\n]*)/s', (string)$s, $m)
            && false !== strpos((string)$s, 'LIMIT')
        ) {
            return $m[1];
        }
    }
    return '';
};

// ?sort=
$r = $run('/fog/setting?sort=value');
$t->check('sort=value on setting is 400 (got ' . $r['status'] . ')', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check(
    'the valid list offers name and not value',
    in_array('name', (array)($r['json']['valid'] ?? []), true) && !in_array('value', (array)($r['json']['valid'] ?? []), true)
);
$r = $run('/fog/api/v1/setting?sort=-value');
$t->check('sort=-value on setting is 422 on /api/v1', 422 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$r = $run('/fog/setting?sort=name');
$t->check('sort=name on setting still works', 200 === $r['status'] && false !== strpos($orderOf($r), '`globalSettings`.`settingKey` ASC'));
$r = $run('/fog/setting?fields=name,value');
$t->check('fields=value on setting stays allowed (the strip runs first)', 200 === $r['status']);

// DataTables order[] on the value column.
$dt = static function ($column) {
    return http_build_query(
        [
            'order' => [['column' => 1, 'dir' => 'desc']],
            'columns' => [
                ['data' => 'id', 'orderable' => 'true'],
                ['data' => $column, 'orderable' => 'true'],
            ],
        ]
    );
};
$r = $run('/fog/setting', $dt('name'));
$t->check('baseline: a DataTables order by name is applied', false !== strpos($orderOf($r), 'DESC'));
$r = $run('/fog/setting', $dt('value'));
$o = $orderOf($r);
$t->check('a DataTables order by value is not applied', '' !== $o && false === strpos($o, 'settingValue'));

// An operator filter on value drops sensitive rows, in this process.
FogTestHarness::boot('setting-value-sort-oracle');
$db = FogTestHarness::fakeDb();
$db->pdo->rowCount = 2;
$db->pdo->countValue = 2;
$db->pdo->rowFactory = static function (array $columns, $n) {
    $row = FogFakePdo::defaultRow($columns, $n);
    $row['settingKey'] = 1 === $n ? 'FOG_TFTP_FTP_PASSWORD' : 'FOG_TFTP_PXE_KERNEL';
    $row['settingValue'] = 'guess';
    return $row;
};
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
/**
 * The setting names a list returns for a filter.
 *
 * @param string|false $filter The filter text.
 *
 * @return array names
 */
$names = static function ($filter) {
    $out = [];
    Route::asValue(
        static function () use ($filter, &$out) {
            Route::listem('setting', $filter, true);
            $out = Route::$data;
        }
    );
    $names = [];
    foreach ((array)($out['data'] ?? []) as $row) {
        $names[] = ((array)$row)['name'] ?? '';
    }
    return $names;
};
$all = $names(false);
$t->check('baseline: with no filter the sensitive setting is listed', in_array('FOG_TFTP_FTP_PASSWORD', $all, true));
$t->check('baseline: value=guess drops the sensitive setting', !in_array('FOG_TFTP_FTP_PASSWORD', $names('value=guess'), true));
foreach (['gt', 'gte', 'lt', 'lte', 'ne', 'like'] as $op) {
    $got = $names("value[$op]=a");
    $t->check("value[$op] drops the sensitive setting", [] !== $got && !in_array('FOG_TFTP_FTP_PASSWORD', $got, true));
}
$t->check('value[gt] keeps an ordinary setting', in_array('FOG_TFTP_PXE_KERNEL', $names('value[gt]=a'), true));

$t->finish();
