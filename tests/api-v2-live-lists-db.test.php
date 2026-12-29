<?php
/**
 * The v2 live lists: the kernels and initrds of the FOS releases and the log
 * files of a storage node (ADR 0050), through the REAL router on a REAL
 * database. GitHub and the node are a stub (tests/lib/v2-http-stub.php).
 *
 * The v1 rows are pinned in tests/fos-v1-rows.test.php.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-live-lists-db.test.php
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

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';
require_once __DIR__ . '/lib/v2-http-stub.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // Before the harness, which would give each child a cache of its own.
    define('FOG_CACHE_DIR', (string)getenv('V2F_CACHE'));
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 live lists: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v2 live lists were not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-live-lists');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
v2fSeed($pdo);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$node = (int)$pdo->query('SELECT MIN(`ngmID`) FROM `nfsGroupMembers`')->fetchColumn();
$other = (int)$pdo->query("SELECT MIN(`ngmID`) FROM `nfsGroupMembers` WHERE `ngmID` > $node")->fetchColumn();
$external = static function ($flag) use ($pdo, $node, $other) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsExternal` = '$flag' WHERE `ngmID` IN ($node, $other)");
};
$external('0');

$work = (string)tempnam(sys_get_temp_dir(), 'fog-v2f-');
unlink($work);
mkdir($work . '/cache', 0700, true);
register_shutdown_function(static function () use ($work) {
    array_map('unlink', array_merge(glob($work . '/cache/*') ?: [], glob($work . '/*.*') ?: []));
    @rmdir($work . '/cache');
    @rmdir($work);
});
$http = $work . '/http.json';
$listing = [
    '/var/log/httpd/error_log', '/var/log/httpd/access_log', '/var/log/httpd/Access_log',
    '/var/log/nginx/error.log', '/var/log/fog/fogimagesize.log', '/var/log/fog/fogimagesize.log',
    // Folders FOG knows, and a reserved name.
    '/var/log/fog', '/var/log/fog/plugins', '/var/log/fog/web', '/var/log/fog/root-web',
    '/var/log/httpd', '/var/log/fog/ssl',
];
$normal = [
    'online' => true,
    'github' => [200, v2fReleases()],
    'node' => [200, json_encode($listing)],
];
$serve = static function (array $with = []) use ($http, $normal) {
    file_put_contents($http, json_encode($with + $normal));
};
$clear = static function () use ($work, $http) {
    array_map('unlink', glob($work . '/cache/*') ?: []);
    @unlink($http . '.log');
};
$asked = static function () use ($http) {
    return is_file($http . '.log') ? file($http . '.log', FILE_IGNORE_NEW_LINES) : [];
};
$serve();

/** One v2 request. The Bearer token of user 1 goes with it. */
$call = static function ($path, array $env = [], $version = 'v2') use ($db, $http, $work) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'GET',
        "/fog/api/$version" . $path,
        '',
        $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'V2F_HTTP' => $http, 'V2F_CACHE' => $work . '/cache'],
        false
    );
    $r['json'] = json_decode($r['body'], true);
    $r['code'] = (string)($r['json']['code'] ?? '');

    return $r;
};
$ids = static function (array $r, $key = 'id') {
    return array_column((array)($r['json']['data'] ?? []), $key);
};
/** Checks a list: the status and the keys of its rows. */
$list = static function ($label, $path, array $want, $key = 'id') use ($t, $call, $ids) {
    $r = $call($path);
    $t->check(
        "$label: " . json_encode($want) . ', got ' . $r['status'] . ' ' . json_encode($ids($r, $key)) . ' ' . $r['code'],
        200 === $r['status'] && $want === $ids($r, $key) && count($want) <= ($r['json']['page']['total'] ?? -1)
    );

    return $r;
};
/** Checks a refusal. */
$refused = static function ($label, $r, $status, $code) use ($t) {
    $t->check(
        "$label: $status $code, got " . $r['status'] . ' ' . $r['code'] . ' ' . substr($r['body'], 0, 300),
        $status === $r['status'] && $code === $r['code']
    );
};

// ---- the rows.
$clear();
$r = $list('the kernels', '/available-kernels', [101, 102, 103, 201, 301, 401]);
$t->check(
    'a kernel row: ' . json_encode($r['json']['data'][0] ?? null),
    [
        'id' => 101,
        'name' => 'bzImage',
        'version' => '6.6.1',
        'architecture' => 'x86_64',
        'type' => 'release',
        'releaseName' => 'FOG 1.5.10 kernels',
        'tagName' => '20260101-000001',
        'createdTime' => '2026-01-01T10:00:00Z',
        'size' => 1000,
        'downloadUrl' => 'https://github.com/FOGProject/fos/releases/download/20260101-000001/bzImage',
    ] === ($r['json']['data'][0] ?? null)
);
$t->check('the architectures', ['x86_64', 'arm64', 'i386', 'x86_64', 'x86_64', 'x86_64'] === $ids($r, 'architecture'));
$t->check('the types are plain names', ['release', 'release', 'release', 'development', 'experimental', 'other'] === $ids($r, 'type'));
$t->check('no HTML in a type', false === strpos($r['body'], '<span'));
$t->check(
    'it asks for the newest 100 releases, with a 10 s timeout: ' . json_encode($asked()),
    ['GET https://api.github.com/repos/FOGProject/fos/releases?per_page=100 10'] === $asked()
);
$call('/available-kernels');
$t->check('a good answer is kept', 1 === count($asked()));
$r = $list('the initrds', '/available-initrds', [104, 202, 302, 402]);
$t->check('an initrd has the Buildroot version', ['2025.02', '2025.02', '2025.02', '2025.02'] === $ids($r, 'version'));
$clear();
$serve(['routerRead' => true]);
$list('a client that reads the router data', '/available-kernels', [101, 102, 103, 201, 301, 401]);
$serve();
$clear();
$r = $call('/availablekernels', [], 'v1');
$t->check(
    'v1 asks for 100 releases too: ' . json_encode($asked()),
    200 === $r['status'] && ['GET https://api.github.com/repos/FOGProject/fos/releases?per_page=100 false'] === $asked()
);
$clear();

// ---- the filters.
$q = '/available-kernels?';
$list('a text is equal without case', $q . 'filter[releaseName]=latest', [201]);
$list('ne on a text', $q . 'filter[releaseName][ne]=LATEST', [101, 102, 103, 301, 401]);
$list('like', $q . 'filter[releaseName][like]=*KERNEL*', [101, 102, 103]);
$list('a % and a _ in a like are literal', $q . 'filter[releaseName][like]=*%25_test', [301]);
$list('a like with no * is equal', $q . 'filter[releaseName][like]=Nightly', []);
$list('gt on a text', $q . 'filter[version][gt]=6.6', [101, 102, 103]);
$list('gte and lte on an integer', $q . 'filter[size][gte]=2000&filter[size][lte]=4000', [102, 103, 301]);
$list('lt and gt', $q . 'filter[id][gt]=101&filter[id][lt]=201', [102, 103]);
$list('an id', $q . 'filter[id]=301', [301]);
$list('a date and time is an instant', $q . 'filter[createdTime]=2026-02-02T11:00:00%2B01:00', [201]);
$list('after an instant', $q . 'filter[createdTime][gt]=2026-03-03T10:00:00Z', [401]);
$list('an open enum', $q . 'filter[type]=release', [101, 102, 103]);
$list('ne on an enum', $q . 'filter[architecture][ne]=x86_64', [102, 103]);
foreach (
    [
        'an unknown enum value' => 'filter[type]=stable',
        'an enum value in another case' => 'filter[architecture]=ARM64',
        'an unknown filter field' => 'filter[nope]=1',
        'an operator the kind does not take' => 'filter[size][like]=1*',
        'a text for a number' => 'filter[size]=big',
        'a date with no zone' => 'filter[createdTime]=2026-01-01',
        'an unknown sort field' => 'sort=nope',
        'a sort field twice' => 'sort=size,-size',
        'too many sort fields' => 'sort=id,size,name,version,type,tagName',
        'an unknown field' => 'fields=nope',
        'a limit of 0' => 'limit=0',
        'an unknown parameter' => 'start=1',
    ] as $what => $query
) {
    $r = $call($q . $query);
    $t->check("$what is a 422: " . $r['status'] . ' ' . $r['body'], 422 === $r['status']);
}

// ---- the sort and the fields.
$list('sort up', $q . 'sort=size', [101, 103, 102, 301, 401, 201]);
$list('sort down', $q . 'sort=-size', [201, 401, 301, 102, 103, 101]);
$list('two keys', $q . 'sort=-architecture,-id', [401, 301, 201, 101, 103, 102]);
$r = $call($q . 'fields=size&limit=1');
$t->check('fields keeps the id: ' . $r['body'], [['id' => 101, 'size' => 1000]] === ($r['json']['data'] ?? null));

// ---- paging meets every row once, both ways.
$walk = static function ($path, $key) use ($call, $ids) {
    $seen = $back = [];
    $next = $path;
    $last = null;
    for ($i = 0; $i < 20 && null !== $next; $i++) {
        $r = $call($next);
        $seen = array_merge($seen, $ids($r, $key));
        $link = $r['json']['links']['next'] ?? null;
        $next = null === $link ? null : substr($link, strlen('/fog/api/v2'));
        $last = $r;
    }
    $back = $ids($last, $key);
    $prev = $last['json']['links']['prev'] ?? null;
    for ($i = 0; $i < 20 && null !== $prev; $i++) {
        $r = $call(substr($prev, strlen('/fog/api/v2')));
        $back = array_merge($ids($r, $key), $back);
        $prev = $r['json']['links']['prev'] ?? null;
    }

    return [$seen, $back, $last];
};
foreach (['' => [101, 102, 103, 201, 301, 401], '&sort=-size' => [201, 401, 301, 102, 103, 101], '&sort=type' => [201, 301, 401, 101, 102, 103], '&sort=-createdTime' => [401, 301, 201, 101, 102, 103]] as $sort => $want) {
    list($seen, $back) = $walk('/available-kernels?limit=2' . $sort, 'id');
    $t->check("pages$sort: " . json_encode($seen), $want === $seen);
    $t->check("pages$sort, the way back: " . json_encode($back), $want === $back);
}
$r = $call($q . 'limit=2');
$t->check(
    'the envelope: ' . json_encode($r['json']['page'] ?? null),
    ['limit' => 2, 'returned' => 2, 'total' => 6] === array_intersect_key((array)$r['json']['page'], ['limit' => 0, 'returned' => 0, 'total' => 0])
    && null === $r['json']['page']['prevCursor'] && null === $r['json']['links']['prev']
);
$t->check('the Link header names next', false !== strpos(json_encode($r['headers']), 'rel=\\"next\\"'));
$cursor = rawurlencode((string)$r['json']['page']['nextCursor']);
$list('the limit can change', $q . 'limit=3&cursor=' . $cursor, [103, 201, 301]);
foreach (
    [
        'another filter' => $q . 'filter[type]=release&cursor=' . $cursor,
        'other fields' => $q . 'fields=size&cursor=' . $cursor,
        'another sort' => $q . 'sort=-size&cursor=' . $cursor,
        'another list' => '/available-initrds?cursor=' . $cursor,
        'the log files' => "/storage-nodes/$node/log-files?cursor=" . $cursor,
        'no cursor of FOG' => $q . 'cursor=abc',
    ] as $what => $path
) {
    $refused("a cursor of $what", $call($path), 422, 'validation.invalid');
}

// ---- GitHub does not answer.
foreach (
    [
        // A good list, so that the status alone decides.
        'a 503' => [503, v2fReleases()],
        'a 403 of its rate limit' => [403, '{"message":"API rate limit exceeded"}'],
        'no answer' => [0, ''],
        'bad JSON' => [200, '[{'],
        'an object' => [200, '{"message":"x"}'],
    ] as $what => $answer
) {
    $serve(['github' => $answer]);
    $clear();
    $refused("GitHub with $what", $call('/available-kernels'), 503, 'upstream.unavailable');
    $t->check("GitHub with $what was asked", 1 === count($asked()));
    $refused("GitHub with $what again", $call('/available-initrds'), 503, 'upstream.unavailable');
    $t->check("a failure of GitHub ($what) is not kept", 2 === count($asked()));
}
$serve(['github' => [200, '[]']]);
$clear();
$list('no release is an empty list', '/available-kernels', []);
$serve();
$clear();

// ---- the log files.
$logs = "/storage-nodes/$node/log-files";
$paths = [
    '/var/log/fog/fogimagesize.log', '/var/log/httpd/Access_log', '/var/log/httpd/access_log',
    '/var/log/httpd/error_log', '/var/log/nginx/error.log',
];
$r = $list('the log files', $logs, $paths, 'path');
$t->check('a log file is a path and its name: ' . json_encode($r['json']['data'][0] ?? null), ['path' => $paths[0], 'name' => 'fogimagesize.log'] === ($r['json']['data'][0] ?? null));
$t->check('the node was asked, with a 10 s timeout: ' . json_encode($asked()), 1 === count(preg_grep('#^GET https://.*/fog/status/getfiles\.php\?path=\S* 10$#', $asked())));
$list('a filter on the name, without case', $logs . '?filter[name]=ACCESS_LOG', [$paths[1], $paths[2]], 'path');
$list('a like on the path', $logs . '?filter[path][like]=/var/log/httpd/*', [$paths[1], $paths[2], $paths[3]], 'path');
$list('sort by name, the path last', $logs . '?sort=name', [$paths[1], $paths[2], $paths[4], $paths[3], $paths[0]], 'path');
$list('sort down', $logs . '?sort=-path', array_reverse($paths), 'path');
foreach (['', '&sort=name', '&sort=-path'] as $sort) {
    list($seen, $back) = $walk($logs . '?limit=2' . $sort, 'path');
    $all = $call($logs . '?limit=100' . $sort);
    $t->check("log pages$sort: " . json_encode($seen), $ids($all, 'path') === $seen && $seen === $back && 5 === count(array_unique($seen)));
}
$r = $call($logs . '?fields=name&limit=1');
$t->check('fields keeps the path: ' . $r['body'], [['path' => $paths[0], 'name' => 'fogimagesize.log']] === ($r['json']['data'] ?? null));
$r = $call($logs . '?limit=1');
$cursor = rawurlencode((string)$r['json']['page']['nextCursor']);
$refused('a cursor of another node', $call("/storage-nodes/$other/log-files?cursor=" . $cursor), 422, 'validation.invalid');
$r = $call($logs . '?filter[size]=1');
$t->check('a log file has no size: ' . $r['status'], 422 === $r['status']);

// ---- case, and a row that goes away between two pages.
$cased = ['/var/log/nginx/a.log', '/var/log/nginx/Z.log', '/var/log/nginx/École.log'];
$serve(['node' => [200, json_encode(array_reverse($cased))]]);
$list('the default sort ignores case', $logs, $cased, 'path');
$list('the way down too', $logs . '?sort=-path', array_reverse($cased), 'path');
$list('gt agrees with the sort', $logs . '?filter[path][gt]=/var/log/nginx/B', [$cased[1], $cased[2]], 'path');
$list('an accented text is equal without case', $logs . '?filter[name]=' . rawurlencode('éCOLE.log'), [$cased[2]], 'path');
$list('and in a like', $logs . '?filter[name][like]=' . rawurlencode('éc*'), [$cased[2]], 'path');
foreach (['*' => $cased, '**' => $cased, 'z.LOG' => [$cased[1]], 'z.log*log' => [], '\\*' => []] as $like => $found) {
    $list("like $like", $logs . '?filter[name][like]=' . rawurlencode($like), $found, 'path');
}
$greek = '/var/log/nginx/ΑΣΑ.log';
$serve(['node' => [200, json_encode([$greek])]]);
$list('a like that ends a part in a sigma', $logs . '?filter[name][like]=' . rawurlencode('ΑΣ*'), [$greek], 'path');
// This one fails with mb_strtolower() on every PHP, the other from 8.3 on.
$list('both small sigmas are one letter', $logs . '?filter[name]=' . rawurlencode('αςα.log'), [$greek], 'path');
$serve(['node' => [200, json_encode(array_reverse($cased))]]);
$r = $call($logs . '?limit=1');
$cursor = rawurlencode((string)$r['json']['page']['nextCursor']);
$serve(['node' => [200, json_encode([$cased[1], $cased[2]])]]);
$list('the row of the cursor went away', $logs . '?limit=1&cursor=' . $cursor, [$cased[1]], 'path');
$long = '/var/log/httpd/aaab' . str_repeat('a', 80) . '.log';
$serve(['node' => [200, json_encode([$long])]]);
$list('a like with many parts', $logs . '?filter[path][like]=' . rawurlencode('*a*a*a*a*b*'), [$long], 'path');
$list('a like that has to end there', $logs . '?filter[path][like]=' . rawurlencode('*a*b'), [], 'path');
$serve();

foreach (
    [
        'a 401' => ['node' => [401, json_encode($listing)]],
        'no answer' => ['node' => [0, '']],
        'the word Invalid' => ['node' => [200, '"Invalid"']],
        'an object' => ['node' => [200, '{"0":"/var/log/fog/a.log"}']],
        'a list with a number' => ['node' => [200, '["/var/log/fog/a.log",1]']],
        'no JSON' => ['node' => [200, '<html>']],
        'no port' => ['online' => false],
    ] as $what => $with
) {
    $serve($with);
    $clear();
    $refused("a node with $what", $call($logs), 503, 'storagenode.unavailable');
    $t->check("a node with $what was asked: " . json_encode($asked()), 0 < count($asked()));
}
$serve(['node' => [200, '[]']]);
$list('a node with no log is an empty list', $logs, [], 'path');
$serve(['online' => false]);
$clear();
$external('1');
$r = $list('an external node that is offline', $logs, [], 'path');
$t->check('it is not probed or asked: ' . json_encode($asked()), [] === $asked() && 0 === ($r['json']['page']['total'] ?? null));
$external('0');
$serve();

// ---- who may read.
foreach (['/available-kernels', '/available-initrds', $logs] as $path) {
    $refused("$path without settings.view", $call($path, ['SNAP_PERMS' => 'storagenode.view']), 403, 'auth.forbidden');
    $t->check("$path with settings.view", 200 === $call($path, ['SNAP_PERMS' => 'settings.view'])['status']);
}
$clear();
$hidden = ['SNAP_HIDE' => "storagenode:$node", 'SNAP_PERMS' => 'settings.view,storagenode.view'];
$refused('a hidden node', $call($logs, $hidden), 404, 'storage_node.not_found');
$refused('a hidden node and a bad query', $call($logs . '?x=1', $hidden), 404, 'storage_node.not_found');
$t->check('a hidden node is not asked', [] === $asked());
$refused('a missing node', $call('/storage-nodes/999999/log-files'), 404, 'storage_node.not_found');

$t->finish();
