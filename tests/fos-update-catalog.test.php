<?php
/**
 * The web boot-file catalog follows the native release sources.
 *
 * PHP version 7.4+
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\Route;
use FOG\Util\UpdateInformation;

FogTestHarness::boot('fos-update-catalog');
define('FOG_VERSION', '1.9.0-beta.154');

$t = new FogChecks();
$t->check('native release builds default to Release', UpdateInformation::defaultFosChannel('1.8.1') === 'release');
foreach (['1.8.1.30', '1.9.0-beta.154', '1.9.0-RC-4'] as $build) {
    $t->check("$build defaults to Latest", UpdateInformation::defaultFosChannel($build) === 'latest');
}
$t->check('an explicit Release on a release build uses its exact tag', UpdateInformation::fosReleaseTag('1.7.1') === '1.7.1');

$releaseTag = UpdateInformation::fosReleaseTag(FOG_VERSION);
$t->check('an explicit Release on a development build uses the shipped release base', UpdateInformation::defaultFosChannel($releaseTag) === 'release');
$release = static function (string $tag): array {
    $prefix = 'https://github.com/FOGProject/fos/releases/download/' . $tag . '/';
    return [
        'name' => 'FOS test build',
        'tag_name' => $tag,
        'body' => "Linux kernel 6.18.65\nBuildroot 2026.02.3\n",
        'assets' => [
            ['name' => 'bzImage', 'browser_download_url' => $prefix . 'bzImage'],
            ['name' => 'init.xz', 'browser_download_url' => $prefix . 'init.xz'],
            ['name' => 'arm_init.cpio.gz', 'browser_download_url' => $prefix . 'arm_init.cpio.gz'],
        ],
    ];
};
$latestTag = '20261219-124953';
$base = 'https://api.github.com/repos/FOGProject/fos/releases';
$fetcher = new class {
    public $routes = [];
    public $requests = [];

    public function process($url, $method = 'GET', $data = null, $json = false, $auth = false, $callback = null, $file = false, $timeout = false)
    {
        $this->requests[] = [$url, $method, $timeout];
        // The native client's proxy settings lookup consumes the router data.
        Route::getData();
        [$status, $response] = $this->routes[$url] ?? [0, null];
        if ($callback) {
            $callback($response, $status);
        }
        return [$response === null ? false : json_encode($response)];
    }
};
$fetcher->routes = [
    "$base/tags/$releaseTag" => [200, $release($releaseTag)],
    "$base/latest" => [200, $release($latestTag)],
    "$base?per_page=100" => [200, [$release($latestTag), $release($releaseTag)]],
];
FogTestHarness::setStatic(Route::class, 'FOGURLRequests', $fetcher);

$clearCache = static function () {
    array_map('unlink', glob(FOG_CACHE_DIR . '/update-information.*') ?: []);
};
if (!is_dir(FOG_CACHE_DIR)) {
    mkdir(FOG_CACHE_DIR, 0700, true);
}
Route::availablekernels('release');
$data = json_decode(Route::getData(), true);
$t->check('client settings reads cannot clear the catalog response', is_array($data) && isset($data['companions']));
$t->check(
    'Release requests its exact native tag once for both roles',
    $fetcher->requests === [["$base/tags/$releaseTag", 'GET', 10]]
    && $data['status'] === 'ready' && $data['tag'] === $releaseTag
    && $data['data'][0]['version'] === '6.18.65'
    && $data['companions'][0]['version'] === '2026.02.3'
);

Route::availableinitrds('latest');
$data = json_decode(Route::getData(), true);
$url = static function (array $row): string {
    parse_str((string)parse_url($row['download'], PHP_URL_QUERY), $query);
    return (string)base64_decode($query['file'], true);
};
$t->check(
    'Latest uses the upstream latest endpoint and resolves concrete same-tag asset URLs',
    $fetcher->requests[1] === ["$base/latest", 'GET', 10]
    && $data['data'][0]['tag_name'] === $latestTag && $data['companions'][0]['tag_name'] === $latestTag
    && $url($data['data'][0]) === "https://github.com/FOGProject/fos/releases/download/$latestTag/init.xz"
    && $url($data['companions'][0]) === "https://github.com/FOGProject/fos/releases/download/$latestTag/bzImage"
);
Route::availablekernels('all');
$data = json_decode(Route::getData(), true);
$t->check('the web release history keeps older assets',
    array_column($data['data'], 'tag_name') === [$latestTag, $releaseTag]
);
Route::availablekernels();
$data = json_decode(Route::getData(), true);
$t->check('existing list callers still get the historical data-only envelope', array_keys($data) === ['data']);

$past = count($fetcher->requests);
Route::availablekernels('release');
Route::availablekernels('release');
$t->check('a good release body is kept, so the repeat makes no upstream request', count($fetcher->requests) === $past);
$clearCache();
$past = count($fetcher->requests);
Route::availablekernels(['latest']);
$t->check('an unsupported selection makes no upstream request',
    json_decode(Route::getData(), true)['status'] === 'unavailable' && count($fetcher->requests) === $past
);
foreach ([
    [404, ['message' => 'Not Found'], 'missing'],
    [503, ['message' => 'busy'], 'unavailable'],
    [0, null, 'unavailable'],
    [200, $release($latestTag), 'unavailable'],
    [200, ['tag_name' => $releaseTag, 'assets' => []] + $release($releaseTag), 'empty'],
] as [$status, $body, $expected]) {
    $fetcher->routes["$base/tags/$releaseTag"] = [$status, $body];
    $clearCache();
    Route::availablekernels('release');
    $data = json_decode(Route::getData(), true);
    if ($status !== 200) {
        $t->check("Release status $status is not kept", glob(FOG_CACHE_DIR . '/update-information.*') === []);
    }
    $t->check("Release status $status: $expected without a fallback download",
        $data['status'] === $expected && $data['data'] === [] && $data['companions'] === []
    );
}
$broken = $release($latestTag);
$broken['assets'][1]['browser_download_url'] = 'https://github.com/FOGProject/fos/releases/latest/download/init.xz';
$fetcher->routes["$base/latest"] = [200, $broken];
$clearCache();
Route::availablekernels('latest');
$data = json_decode(Route::getData(), true);
$t->check('an unpinned companion cannot be offered for the same-tag pair', array_column($data['companions'], 'tag_name') === [$latestTag]
    && strpos($url($data['companions'][0]), '/arm_init.cpio.gz') !== false
);
$t->finish();
