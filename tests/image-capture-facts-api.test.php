<?php
/**
 * The API answers the partition facts of an image (#4032).
 *
 *  1. The three documents describe `captureFacts`, with the words left open and
 *     null for not known. Before v2 it is of a single read only. In v2 `fields`
 *     takes it, and `sort` and `filter` do not name it.
 *  2. GET of one image answers the facts on the unversioned path, v1 and v2.
 *     No facts, the facts of another generation, and a WIM image: not known.
 *  3. A v2 list answers the same facts, with one query for the page. An image
 *     inside a host, and each other list, has no key and runs no query for the
 *     facts. SNAP_RACE_MATCH sees the query that reads the column.
 *  4. v2 refuses a filter and a sort by the key. No write changes the stored
 *     facts, and v2 takes back the value that it answered, also when the same
 *     write makes the facts old.
 *
 * Part 1 needs no database. The rest needs FOG_TEST_DSN and php-cgi. The
 * scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-capture-facts-api.test.php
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
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();
FogTestHarness::boot('image-capture-facts-api');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-capture-facts-test');
}
\FOG\Base\FOGBase::$httpproto = 'https';
\FOG\Base\FOGBase::$httphost = 'fog.example.invalid';

// ---- the documents.
$documents = [
    'unversioned' => \FOG\Router\OpenAPI::document(false),
    'v1' => \FOG\Router\OpenAPI::document(true),
    'v2' => \FOG\Router\V2OpenAPI::document(),
];
foreach ($documents as $version => $document) {
    $document = json_decode((string)json_encode($document), true);
    $schemas = $document['components']['schemas'];
    /** A schema with its $ref resolved. What is beside the $ref stays. */
    $read = static function ($schema) use ($schemas) {
        $schema = (array)$schema;
        $name = substr((string)($schema['$ref'] ?? ''), strlen('#/components/schemas/'));

        return $schema + ($schemas[$name] ?? []);
    };
    $nullable = static function (array $schema) {
        return !empty($schema['nullable']) || in_array('null', (array)($schema['type'] ?? []), true);
    };
    $facts = $read($schemas['Image']['properties']['captureFacts'] ?? []);
    $disk = $read($read($facts['properties']['disks'] ?? [])['items'] ?? []);
    $partition = $read($read($disk['properties']['partitions'] ?? [])['items'] ?? []);
    $fields = array_map($read, $partition['properties'] ?? []);
    $t->check("$version: the key is a read-only object", 'object' === ($facts['type'] ?? '') && true === ($facts['readOnly'] ?? null));
    $t->check(
        "$version: of a single read only, but not in v2",
        ('v2' !== $version) === (false !== strpos($facts['description'] ?? '', 'Returned on a single GET only.'))
    );
    $t->check(
        "$version: a later version can add a fact, so no object of the answer is closed",
        !in_array(false, array_map(static function (array $object) {
            return $object['additionalProperties'] ?? null;
        }, [$facts, $disk, $partition]), true)
    );
    $t->check("$version: known and disks are always there", ['known', 'disks'] === ($facts['required'] ?? []) && !$nullable($facts));
    $t->check(
        "$version: a partition has its fields",
        ['number', 'size', 'fs', 'encryption', 'method', 'reason', 'resize', 'encrypted'] === array_keys($fields)
        && array_keys($fields) === ($partition['required'] ?? [])
    );
    $open = $unknown = [];
    foreach ($fields as $name => $field) {
        if (false !== strpos($field['description'] ?? '', 'must accept a word it does not know') && !isset($field['enum'])) {
            $open[] = $name;
        }
        if ($nullable($field) && false !== strpos($field['description'] ?? '', 'null is not known')) {
            $unknown[] = $name;
        }
    }
    $t->check("$version: the words are open: " . implode(',', $open), ['fs', 'encryption', 'method'] === $open);
    $t->check("$version: null is not known: " . implode(',', $unknown), ['size', 'fs', 'method', 'resize', 'encrypted'] === $unknown);
    $t->check(
        "$version: the reason is not trusted",
        1 === preg_match('/computer .*supplied this text.*not trusted/', $fields['reason']['description'] ?? '')
    );
}
$v2 = json_decode((string)json_encode($documents['v2']), true);
$schemas = $v2['components']['schemas'];
$t->check('v2: `fields` takes it', in_array('captureFacts', $schemas['ImageField']['enum'], true));
// The parameters of the list name the enum of `fields` by its $ref.
$t->check('v2: `sort` and `filter` do not name it', false === strpos((string)json_encode([$schemas['ImageSortField'], $v2['paths']['/images']['get']['parameters']]), 'captureFacts'));

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP the requests of image capture facts: FOG_TEST_DSN not set\n";
    $t->finish();
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the capture facts requests did not run');
    echo "SKIP: no php-cgi binary\n";
    $t->finish();
}

// ---- the rows.
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$disks = '[{"number":1,"size":512110190592,"partitions":[{"number":3,"size":510000000000,"fs":null,'
    . '"encryption":"luks","method":"raw","reason":"it is LUKS version 1","resize":false,"encrypted":true}]}]';
$known = '{"known":true,"disks":' . $disks . '}';
$none = '{"known":false,"disks":[]}';
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
$add = $pdo->prepare(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
    . ' `imageGeneration`, `imageEngine`, `imageCaptureFacts`) VALUES (?, ?, ?, 1, 1, 1, 4, ?, ?)'
);
foreach ([1 => ['partclone', 4], 2 => ['partclone', null], 3 => ['wim', 4], 4 => ['partclone', 3]] as $id => list($engine, $generation)) {
    $add->execute([
        $id, "image$id", "path$id", $engine,
        null === $generation ? null : "{\"generation\":$generation,\"path\":\"path$id\",\"disks\":$disks}",
    ]);
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'one', 1)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '02:00:00:00:00:01', '1')");
$pdo->exec('CREATE TABLE `factReads` (`at` INT) ENGINE=MyISAM');

/** One request. `reads` is whether it asked for the stored facts more than $skip times. */
$send = static function ($method, $path, $body = null, $skip = 0) use ($db, $pdo) {
    $pdo->exec('DELETE FROM `factReads`');
    $r = wsafeRequest(__FILE__, $db, $method, '/fog/' . $path, null === $body ? '' : (string)json_encode($body), [
        'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'SNAP_RACE_MATCH' => '/`imageCaptureFacts`/',
        'SNAP_RACE_SQL' => 'INSERT INTO `factReads` VALUES (1)',
        'SNAP_RACE_SKIP' => (string)$skip,
    ], false);
    $r['json'] = json_decode($r['body'], true);
    $r['reads'] = (int)$pdo->query('SELECT COUNT(*) FROM `factReads`')->fetchColumn();

    return $r;
};
$stored = static function () use ($pdo) {
    return $pdo->query('SELECT `imageID`, `imageCaptureFacts` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$before = $stored();
$paths = ['unversioned' => ['image', 'host'], 'v1' => ['api/v1/image', 'api/v1/host'], 'v2' => ['api/v2/images', 'api/v2/hosts']];

// ---- one image.
foreach ($paths as $version => list($images)) {
    foreach ([1 => $known, 2 => $none, 3 => $none, 4 => $none] as $id => $want) {
        $r = $send('GET', "$images/$id");
        $got = json_encode($r['json']['captureFacts'] ?? null);
        $t->check("$version: image $id answers $want (got {$r['status']} $got)", 200 === $r['status'] && $want === $got);
        $t->check("$version: image $id reads the facts, and a WIM image never", (3 === $id ? 0 : 1) === $r['reads']);
        $t->check("$version: image $id does not read them twice", 0 === $send('GET', "$images/$id", null, 1)['reads']);
    }
}

// ---- a list of v2.
$all = [1 => $known, 2 => $none, 3 => $none, 4 => $none];
foreach (['' => $all, '?limit=2' => array_slice($all, 0, 2, true), '?fields=captureFacts' => $all] as $query => $want) {
    $r = $send('GET', "api/v2/images$query");
    $got = array_map('json_encode', array_column($r['json']['data'] ?? [], 'captureFacts', 'id'));
    $t->check("v2: the list '$query' answers the facts of each image (got {$r['status']} " . json_encode($got) . ')', 200 === $r['status'] && $want === $got);
    $t->check("v2: the list '$query' reads the facts", 1 === $r['reads']);
    $t->check("v2: the list '$query' reads them with one query", 0 === $send('GET', "api/v2/images$query", null, 1)['reads']);
}
$r = $send('GET', 'api/v2/images?fields=name&limit=1');
$t->check('v2: a list with ?fields=name: ' . $r['body'], [['id' => 1, 'name' => 'image1']] === ($r['json']['data'] ?? null));
$t->check('v2: and it does not read the facts', 0 === $r['reads']);

// ---- no other answer. The image is in it, so the check has something to miss.
foreach ($paths as $version => list($images, $hosts)) {
    $others = ["$hosts/1", $hosts];
    if ('v2' !== $version) {
        array_push($others, $images, "$images?length=2", "$images/search/image", "$images?expand=all", "$hosts/1?expand=image", "$hosts?expand=image");
    }
    foreach ($others as $path) {
        $r = $send('GET', $path);
        $t->check("GET $path answers 200 (got {$r['status']})", 200 === $r['status'] && '' !== $r['body']);
        $t->check("GET $path has no captureFacts", false === strpos($r['body'], 'captureFacts'));
        $t->check("GET $path runs no query for the facts", 0 === $r['reads']);
        $t->check(
            "GET $path has the image",
            false === strpos($path, 'expand=image') && 0 === strpos($path, $hosts) || false !== strpos($r['body'], 'image1')
        );
    }
}

// ---- v2 refuses a filter and a sort by the key.
foreach (['filter[captureFacts]=x', 'filter[captureFacts][ne]=x', 'sort=captureFacts', 'sort=-captureFacts'] as $query) {
    $r = $send('GET', 'api/v2/images?' . $query);
    $t->check("v2: ?$query is refused (got {$r['status']})", 422 === $r['status'] && 0 === $r['reads']);
}
$r = $send('GET', 'api/v2/images/1?fields=captureFacts');
$t->check('v2: ?fields=captureFacts of one image: ' . $r['body'], '{"id":1,"captureFacts":' . $known . '}' === $r['body']);
$r = $send('GET', 'api/v2/images/1?fields=name');
$t->check('v2: ?fields=name of one image: ' . $r['body'], ['id' => 1, 'name' => 'image1'] === $r['json']);

// ---- writes.
$forged = ['known' => true, 'disks' => []];
foreach (['unversioned', 'v1'] as $version) {
    $r = $send('PUT', $paths[$version][0] . '/1', ['description' => "by $version", 'captureFacts' => $forged]);
    $t->check(
        "$version: a PUT with facts changes the rest (got {$r['status']})",
        200 === $r['status'] && "by $version" === $pdo->query('SELECT `imageDesc` FROM `images` WHERE `imageID` = 1')->fetchColumn()
    );
    $t->check("$version: and it does not change the facts", $before === $stored());
    $r = $send('PUT', $paths[$version][0] . '/1', ['description' => "again by $version"]);
    $t->check(
        "$version: the answer of a PUT has the stored facts (got {$r['status']})",
        200 === $r['status'] && "again by $version" === $r['json']['description'] && $known === json_encode($r['json']['captureFacts'] ?? null)
    );
}
$image = $send('GET', 'api/v2/images/1')['json'];
$facts = $image['captureFacts'] ?? $forged;
foreach (
    [
        'other facts' => $forged,
        'one other value' => json_decode(str_replace('"resize":false', '"resize":null', $known), true),
        'one more member' => $facts + ['more' => 1],
        'null' => null,
        'a list' => [],
    ] as $what => $value
) {
    foreach (['PATCH' => ['captureFacts' => $value], 'PUT' => ['captureFacts' => $value] + $image] as $method => $body) {
        $r = $send($method, 'api/v2/images/1', $body);
        $t->check(
            "v2: a $method with $what is refused and names the field: {$r['status']}",
            422 === $r['status'] && ['captureFacts'] === array_column($r['json']['errors'] ?? [], 'field')
        );
    }
}
$r = $send('POST', 'api/v2/images', ['name' => 'forged', 'osId' => 1, 'imageTypeId' => 1, 'captureFacts' => $forged]);
$t->check("v2: a create with facts is refused (got {$r['status']})", 422 === $r['status'] && in_array('captureFacts', array_column($r['json']['errors'] ?? [], 'field'), true));
$r = $send('PUT', 'api/v2/images/1', $image);
$t->check("v2: a PUT of what was read answers it again (got {$r['status']} " . substr($r['body'], 0, 300) . ')', $image === $r['json']);
$turned = ['disks' => $facts['disks'], 'known' => true];
$r = $send('PATCH', 'api/v2/images/1', ['description' => 'by v2', 'captureFacts' => $turned]);
$t->check(
    "v2: the order of the members does not matter (got {$r['status']})",
    200 === $r['status'] && 'by v2' === $r['json']['description'] && $known === json_encode($r['json']['captureFacts'] ?? null)
);
// With no tag the server checks the body once more after the save, and the
// facts are those of the old path then.
$moved = ['path' => 'moved'] + array_diff_key((array)$send('GET', 'api/v2/images/1')['json'], ['etag' => 1]);
$r = $send('PUT', 'api/v2/images/1', $moved);
$t->check(
    "v2: a PUT of what was read, with another path, answers the new object (got {$r['status']} " . substr($r['body'], 0, 300) . ')',
    200 === $r['status'] && 'moved' === $r['json']['path'] && $none === json_encode($r['json']['captureFacts'] ?? null)
);
$t->check('no write changed the stored facts', $before === $stored());

$t->finish();
