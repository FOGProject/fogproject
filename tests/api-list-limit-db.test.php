<?php
/**
 * The lists of a REST request that hold no ids have a limit, on every version
 * of the REST API (tests/api-id-list-limit-db.test.php has the ones with ids).
 *
 *  - The `macs` of a host: Route::MACS_MAX_ITEMS. A create also merges a list
 *    in `mac` and `primac` into them, so each one has the limit.
 *  - The `names` of POST /group/join: Route::NAMES_MAX_ITEMS.
 *  - The `events` of a webhook: Endpoints::MAX_EVENTS.
 *  - The names of ?fields=: Route::FIELDS_MAX_KEYS, which is more than the
 *    fields of any class.
 *
 * Each case is one request through the real router (a php-cgi child) against
 * a scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - one item too many is a 400 on the unversioned routes and a 422 on /api/v1
 *    and /api/v2. errors[] names the field, and the text has the limit;
 *  - nothing is written then;
 *  - the most items are accepted;
 *  - a host that already has more MAC addresses can be sent back as it was read.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-list-limit-db.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // Before boot, so init.php's own defaults do not take the names.
    define('FOG_PKI_DIR', (string)getenv('LL_DIR'));
    define('FOG_BASE_DIR', (string)getenv('LL_DIR'));
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api list limit: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;
use FOG\Router\RouteQuery;
use FOG\Router\V2Entity;
use FOG\Router\V2LiveList;
use FOG\Router\V2Routes;
use FOG\Webhook\Endpoints;

// The webhook signing key of the child, and no .fognetwork.
$dir = (string)tempnam(sys_get_temp_dir(), 'fog-list-limit-');
unlink($dir);
mkdir($dir . '/secrets', 0700, true);
file_put_contents($dir . '/secrets/webhook.key', str_repeat('ab', 32));
register_shutdown_function(static function () use ($dir) {
    foreach (['secrets', 'sessions'] as $sub) {
        array_map('unlink', (array)glob("$dir/$sub/*"));
        @rmdir("$dir/$sub");
    }
    @rmdir($dir);
});

FogTestHarness::boot('api-list-limit');
FogTestHarness::fakeDb();
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$req = static function ($method, $uri, ?array $body = null) use ($db, $dir) {
    $v2 = 0 === strpos($uri, '/fog/api/v2/');
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        null === $body ? '' : (string)json_encode($body),
        ['LL_DIR' => $dir] + ($v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : []),
        !$v2
    );
    $r['json'] = json_decode($r['body'], true) ?: [];

    return $r;
};
$reset = static function () use ($pdo) {
    foreach (['hosts', 'hostMAC', 'groups', 'webhookEndpoints'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'one')");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '02:ff:00:00:00:01', '1')");
    $pdo->exec(
        "INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`)
        VALUES (1, 1, 'w', 'http://192.0.2.77:9/hook', '[]', 'h', 'e')"
    );
};
$dump = static function () use ($pdo) {
    $rows = [];
    foreach (['hosts', 'hostMAC', 'groups', 'webhookEndpoints'] as $table) {
        $rows[] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($rows);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM ' . $sql)->fetchColumn();
};
$macs = static function ($count) {
    return array_map(static function ($i) {
        return '02:00:' . implode(':', str_split(sprintf('%08x', $i), 2));
    }, range(1, $count));
};
$same = static function ($item) {
    return static function ($count) use ($item) {
        return array_fill(0, $count, $item);
    };
};
$object = static function (array $list) {
    return (object)array_combine(array_map(static function ($i) {
        return "k$i";
    }, array_keys($list)), $list);
};

// ---- the bodies. [method, path, field, the most, the items, the body, what
// is stored when the most items are sent]
$stored = [
    'macs' => ['`hostMAC` WHERE `hmMAC` LIKE \'02:00:%\'', Route::MACS_MAX_ITEMS],
    'names' => ['`groups` WHERE `groupName` = \'joined\'', 1],
    'made' => ['`webhookEndpoints` WHERE `wepID` > 1 AND `wepEvents` LIKE \'%host.created%\'', 1],
    'edited' => ['`webhookEndpoints` WHERE `wepID` = 1 AND `wepEvents` LIKE \'%host.created%\'', 1],
];
$event = $same('host.created');
$url = 'http://192.0.2.77:9/hook';
$old = [
    ['PUT', '/host/1/edit', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['description' => 'x', 'macs' => $list];
    }, 'macs'],
    ['PUT', '/host/1/edit', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) use ($object) {
        return ['description' => 'x', 'macs' => $object($list)];
    }, 'macs'],
    ['POST', '/host/create', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['name' => 'new', 'macs' => $list];
    }, 'macs'],
    ['POST', '/host/create', 'mac', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['name' => 'new', 'mac' => $list];
    }, 'macs'],
    ['POST', '/host/create', 'primac', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['name' => 'new', 'primac' => $list];
    }, 'macs'],
    ['PUT', '/host/join', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['ids' => [1], 'description' => 'x', 'macs' => $list];
    }, 'macs'],
    ['POST', '/group/join', 'names', Route::NAMES_MAX_ITEMS, $same('joined'), static function ($list) {
        return ['names' => $list];
    }, 'names'],
    ['POST', '/webhook', 'events', Endpoints::MAX_EVENTS, $event, static function ($list) use ($url) {
        return ['url' => $url, 'events' => $list];
    }, 'made'],
    ['PUT', '/webhook/1', 'events', Endpoints::MAX_EVENTS, $event, static function ($list) {
        return ['name' => 'x', 'events' => $list];
    }, 'edited'],
];
$new = [
    ['PATCH', '/hosts/1', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['description' => 'x', 'macs' => $list];
    }, 'macs'],
    ['PUT', '/hosts/1', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) use ($req) {
        return ['description' => 'x', 'macs' => $list] + $req('GET', '/fog/api/v2/hosts/1')['json'];
    }, 'macs'],
    ['POST', '/hosts', 'macs', Route::MACS_MAX_ITEMS, $macs, static function ($list) {
        return ['name' => 'new', 'macs' => $list];
    }, 'macs'],
    ['POST', '/webhooks', 'events', Endpoints::MAX_EVENTS, $event, static function ($list) use ($url) {
        return ['url' => $url, 'events' => $list];
    }, 'made'],
    ['PATCH', '/webhooks/1', 'events', Endpoints::MAX_EVENTS, $event, static function ($list) {
        return ['name' => 'x', 'events' => $list];
    }, 'edited'],
];
$refused = static function ($label, array $r, $status, $field, $says) use ($t) {
    $text = substr($r['body'], 0, 300);
    $t->check("$label: one too many is a $status, got {$r['status']} $text", $status === $r['status']);
    $t->check(
        "$label: errors[] names $field, with the limit: $text",
        [$field] === array_column($r['json']['errors'] ?? [], 'field')
        && 'validation.invalid' === ($r['json']['errors'][0]['code'] ?? '')
        && false !== strpos($r['json']['errors'][0]['message'] ?? '', $says)
    );
};
foreach (['/fog' => [400, $old], '/fog/api/v1' => [422, $old], '/fog/api/v2' => [422, $new]] as $prefix => list($status, $cases)) {
    foreach ($cases as list($method, $path, $field, $limit, $items, $body, $what)) {
        $label = "$method $prefix$path $field";
        $reset();
        $before = $dump();
        $r = $req($method, $prefix . $path, $body($items($limit + 1)));
        $refused($label, $r, $status, $field, "at most $limit items");
        $t->check("$label: nothing is written", $before === $dump());

        $r = $req($method, $prefix . $path, $body($items($limit)));
        list($from, $rows) = $stored[$what];
        $got = $count($from);
        $t->check(
            "$label: $limit items are accepted: {$r['status']}, $got stored, " . substr($r['body'], 0, 200),
            $r['status'] >= 200 && $r['status'] < 300 && $rows === $got
        );
    }
}

// ---- a host with more MAC addresses than that.
$reset();
$pdo->exec('DELETE FROM `hostMAC`');
foreach (array_chunk($macs(Route::MACS_MAX_ITEMS + 1), 500) as $i => $chunk) {
    $pdo->exec('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ' . implode(',', array_map(static function ($mac) {
        return "(1, '$mac', '" . ('02:00:00:00:00:01' === $mac ? 1 : 0) . "')";
    }, $chunk)));
}
foreach (['/fog/host/1' => 'PUT', '/fog/api/v1/host/1' => 'PUT', '/fog/api/v2/hosts/1' => 'PATCH'] as $path => $method) {
    $v2 = false !== strpos($path, 'v2');
    $list = $req('GET', $path)['json']['macs'] ?? [];
    $t->check("$path: the answer has every MAC address: " . count($list), Route::MACS_MAX_ITEMS + 1 === count($list));
    $edit = $method . ' ' . $path;
    $r = $req($method, $v2 ? $path : $path . ('/fog/host/1' === $path ? '/edit' : ''), ['description' => $edit, 'macs' => $list]);
    $t->check(
        "$edit: the stored list can be sent back: {$r['status']} " . substr($r['body'], 0, 200),
        200 === $r['status'] && Route::MACS_MAX_ITEMS + 1 === $count('`hostMAC`')
        && 1 === $count('`hosts` WHERE `hostDesc` = ' . $pdo->quote($edit))
    );
    $list[0] = '02:ee:00:00:00:01';
    $r = $req($method, $v2 ? $path : $path . ('/fog/host/1' === $path ? '/edit' : ''), ['macs' => $list]);
    $refused("$edit with another MAC address", $r, '/fog/host/1' === $path ? 400 : 422, 'macs', 'at most ' . Route::MACS_MAX_ITEMS . ' items');
    $t->check("$edit: and nothing is written", 0 === $count("`hostMAC` WHERE `hmMAC` LIKE '02:ee:%'"));
}

// ---- ?fields=
$reset();
$limit = Route::FIELDS_MAX_KEYS;
$fields = static function ($count) {
    return '?fields=' . implode(',', array_fill(0, $count, 'name'));
};
foreach (['/fog/host' => 400, '/fog/host/1' => 400, '/fog/api/v1/host' => 422, '/fog/api/v1/host/1' => 422, '/fog/api/v2/hosts' => 422, '/fog/api/v2/hosts/1' => 422] as $path => $status) {
    $refused("GET $path fields", $req('GET', $path . $fields($limit + 1)), $status, 'fields', "at most $limit names");
    $r = $req('GET', $path . $fields($limit));
    $row = $r['json']['data'][0] ?? $r['json'];
    $keys = array_keys($row);
    sort($keys);
    $t->check("GET $path: $limit names are accepted: {$r['status']} " . substr($r['body'], 0, 200), 200 === $r['status'] && ['id', 'name'] === $keys);
}

// A request can name every field of a class.
$sizes = [];
$keysOf = new \ReflectionMethod(RouteQuery::class, '_queryableKeys');
$keysOf->setAccessible(true);
foreach (Route::$validClasses as $class) {
    // One more: `pluginItems`.
    $sizes["v1 $class"] = count($keysOf->invoke(null, $class)) + 1;
}
foreach (V2Routes::all() as $route) {
    if ('list' === $route['op']) {
        $class = $route['class'];
        $sizes["v2 $class"] = count(V2Entity::readable($class)) + count(V2Entity::relations($class));
    }
}
foreach (array_keys(V2LiveList::LISTS) as $list) {
    $sizes["v2 $list"] = count(V2LiveList::fields($list));
}
arsort($sizes);
$t->check(
    'every field of ' . key($sizes) . ' (' . current($sizes) . ') is under the limit, of ' . count($sizes) . ' lists',
    count($sizes) > 100 && current($sizes) > 40 && current($sizes) < $limit
);

$t->finish();
