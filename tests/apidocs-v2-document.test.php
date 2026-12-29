<?php
/**
 * The version 2 document on the API Documentation page.
 *
 *  - The display form (V2OpenAPI::document(true)) describes the same API as
 *    the published document, in OpenAPI 3.0.3.
 *  - ?node=apidocs&sub=getV2Document sends it, with the web root and the
 *    plugin classes that an API request has, and leaves Route as it was.
 *  - With the API off it answers 503 and no document.
 *  - The addresses in the page follow the web root too.
 *  - The sub needs settings.view.
 *
 * jsonSend() ends the process, so each request runs in a child.
 *
 * Usage: php tests/apidocs-v2-document.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/openapi-schema-nodes.php';

use FOG\Auth\Authorization;
use FOG\Pages\ApiDocumentation;
use FOG\Router\Route;
use FOG\Router\V2OpenAPI;

$child = getenv('FOG_APIDOCS_CHILD');
$case = $child ? json_decode($child, true) : [];

FogTestHarness::boot('apidocs-v2-document');
$db = FogTestHarness::fakeDb();
\FOG\Base\FOGBase::$httpproto = $case['proto'] ?? 'https';
\FOG\Base\FOGBase::$httphost = 'fog.example.invalid';

/** Registers a plugin class, with the event that a plugin uses. */
function apidocsPluginClass()
{
    eval(
        'class Widget extends \FOG\Base\FOGController {'
        . ' protected $databaseTable = "widget";'
        . ' protected $databaseFields = ["id" => "wID", "name" => "wName"]; }'
        . ' class WidgetManager extends \FOG\Base\FOGManagerController { public $tablename = "widget"; }'
    );
    $hook = new class extends \FOG\Base\Hook {
        public $name = 'widget';
        public $active = true;
        public function __construct()
        {
        }
        public function classes($arguments)
        {
            $arguments['validClasses'][] = 'widget';
        }
    };
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_VALID_CLASSES', [$hook, 'classes']);
}

if ($child) {
    $db->responder = static function ($sql) use ($case) {
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        $rows = [];
        foreach ($case['settings'] as $key => $value) {
            $rows[] = ['settingKey' => $key, 'settingValue' => $value];
        }
        return $rows;
    };
    if (!empty($case['plugin'])) {
        apidocsPluginClass();
    }
    $before = [Route::$_webrootbase, Route::$validClasses];
    register_shutdown_function(static function () use ($before) {
        fwrite(STDERR, "\nCHILD " . json_encode([
            'status' => http_response_code(),
            'restored' => $before === [Route::$_webrootbase, Route::$validClasses]
        ]) . "\n");
    });
    FogTestHarness::markVerdict();
    $page = (new \ReflectionClass(ApiDocumentation::class))->newInstanceWithoutConstructor();
    $page->{$case['sub']}();
    exit(0);
}

/**
 * Runs one sub of the page in a child.
 *
 * @param string $sub      The method.
 * @param array  $settings What the globalSettings table holds.
 * @param array  $more     proto and plugin.
 *
 * @return array body, status and restored
 */
function apidocsRequest($sub, array $settings, array $more = [])
{
    $env = getenv();
    $env['FOG_APIDOCS_CHILD'] = json_encode(['sub' => $sub, 'settings' => $settings] + $more);
    // To files: a full stderr pipe would block a child that writes stdout.
    $files = [tempnam(sys_get_temp_dir(), 'apidocs'), tempnam(sys_get_temp_dir(), 'apidocs')];
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['file', $files[0], 'w'], 2 => ['file', $files[1], 'w']],
        $pipes,
        null,
        $env
    );
    proc_close($process);
    list($body, $errors) = array_map('file_get_contents', $files);
    array_map('unlink', $files);
    preg_match('/^CHILD (.*)$/m', $errors, $m);
    $state = json_decode($m[1] ?? '', true);
    if (!is_array($state)) {
        fwrite(STDERR, $errors);
    }

    // Without a session folder the bootstrap prints a warning first.
    return ['body' => $body, 'json' => json_decode((string)strstr($body, '{'), true)]
        + (array)$state + ['status' => null, 'restored' => null];
}

$t = new FogChecks();

// ---- the display form.
/** The methods of each path. */
$operations = static function ($doc) {
    return array_map('array_keys', $doc['paths'] ?? []);
};
$full = V2OpenAPI::document();
$display = V2OpenAPI::document(true);
$t->check('the published document is OpenAPI 3.1.0 with webhooks', '3.1.0' === $full['openapi'] && [] !== $full['webhooks']);
$t->check('the display form is OpenAPI 3.0.3', '3.0.3' === $display['openapi']);
$t->check('it has the same paths and methods', $operations($full) === $operations($display));
$t->check('it has the same schema names', array_keys($full['components']['schemas']) === array_keys($display['components']['schemas']));
$t->check('it has no webhooks', !isset($display['webhooks']));
$t->check('it has the name of the license and no identifier', ['name' => 'GPL-3.0'] === $display['info']['license']);
$t->check('the rest of the information is the same', array_diff_key($full['info'], ['license' => 1]) === array_diff_key($display['info'], ['license' => 1]));

$count = static function (array $doc) {
    $found = ['const' => 0, 'list' => 0, 'beside $ref' => 0, 'null' => 0, 'nullable' => 0];
    openapi_each_schema($doc, static function ($node) use (&$found) {
        $found['const'] += array_key_exists('const', $node) ? 1 : 0;
        $found['list'] += is_array($node['type'] ?? null) ? 1 : 0;
        $found['beside $ref'] += isset($node['$ref']) && 1 < count($node) ? 1 : 0;
        $found['null'] += in_array('null', (array)($node['type'] ?? []), true) ? 1 : 0;
        $found['nullable'] += true === ($node['nullable'] ?? null) ? 1 : 0;
    });

    return $found;
};
$was = $count($full);
$now = $count($display);
$t->check('the published document has a const and a list of types to respell', 0 < $was['const'] && 0 < $was['list'] && 0 === $was['nullable']);
$t->check('the display form has no const', 0 === $now['const']);
$t->check('it has no type that is a list or null', 0 === $now['list'] && 0 === $now['null']);
$t->check('it has no keyword beside a $ref, which 3.0 ignores', 0 === $now['beside $ref']);
$t->check('it says nullable where the published one says null', 0 < $was['null'] && $was['null'] === $now['nullable']);
$t->check('a const is an enum with one value', ['type' => 'string', 'enum' => ['host.created']]
    === $display['components']['schemas']['EventHostCreated']['properties']['type']);

$filters = array_filter(
    $display['paths']['/hosts']['get']['parameters'],
    static function ($parameter) {
        return 'filter' === ($parameter['name'] ?? '');
    }
);
$t->check('the filter of a list starts empty, so a try finds rows', '[{}]' === json_encode(array_column($filters, 'example')));
// Each document is large, and the limit of the CLI can be 128 MB.
unset($full, $display);

// ---- the sub. The API gets the two values of Route before its document.
$on = ['FOG_API_ENABLED' => '1', 'FOG_WEB_ROOT' => 'fog', 'FOG_API_ALLOW_HTTP' => '0'];
$api = static function ($webroot) use ($operations) {
    $before = Route::$_webrootbase;
    Route::$_webrootbase = $webroot;
    $doc = V2OpenAPI::document();
    Route::$_webrootbase = $before;

    return ['paths' => $operations($doc), 'servers' => $doc['servers']];
};
$answer = apidocsRequest('getV2Document', $on);
$t->check('the sub answers 200', 200 === $answer['status']);
$t->check('its body is only the document', isset($answer['json']['paths']) && '3.0.3' === $answer['json']['openapi']);
$t->check('with the paths of the API', $api('/fog/')['paths'] === $operations($answer['json']));
$t->check('Route is as it was before', true === $answer['restored']);

$answer = apidocsRequest('getV2Document', ['FOG_API_ENABLED' => '0'] + $on);
$t->check('with the API off the sub answers 503', 503 === $answer['status']);
$t->check('and only the error', ['error' => 'The API is turned off on this server.'] === $answer['json']);

apidocsPluginClass();
// The widget has no permission node, and the log says so for each path.
ini_set('error_log', '/dev/null');
foreach (['other', '/other/'] as $webroot) {
    $answer = null;
    $answer = apidocsRequest('getV2Document', ['FOG_WEB_ROOT' => $webroot] + $on, ['plugin' => true]);
    $classes = Route::$validClasses;
    Route::$validClasses[] = 'widget';
    $want = $api('/other/');
    Route::$validClasses = $classes;
    $t->check("web root $webroot: the address is the one of the API", [['url' => '/other/api/v2']] === $answer['json']['servers'] && $want['servers'] === $answer['json']['servers']);
    $t->check("web root $webroot: so is the token address", 'https://fog.example.invalid/other/api/v1/oauth/token'
        === $answer['json']['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['tokenUrl']);
    $t->check("web root $webroot: the plugin class is there", isset($answer['json']['paths']['/ext/widgets']));
    $t->check("web root $webroot: the paths are the ones of the API", $want['paths'] === $operations($answer['json']));
    $t->check("web root $webroot: Route is as it was before", true === $answer['restored']);
}

// ---- the page.
/** One attribute of the container, as the browser reads it. */
$attribute = static function ($html, $name) {
    return preg_match('/ data-' . $name . '="([^"]*)"/', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
};
$page = apidocsRequest('index', ['FOG_WEB_ROOT' => '/other/'] + $on);
$t->check(
    'the list has version 2, version 1 and the old addresses, on the web root',
    [
        ['name' => 'API v2 (newest)', 'url' => 'https://fog.example.invalid/other/management/index.php?node=apidocs&sub=getV2Document'],
        ['name' => 'API v1', 'url' => 'https://fog.example.invalid/other/api/v1/system/openapi/ui'],
        ['name' => 'Old addresses without a version (deprecated)', 'url' => 'https://fog.example.invalid/other/system/openapi'],
    ] === json_decode($attribute($page['body'], 'definitions'), true)
);
$t->check('so do the addresses of the full documents', 'https://fog.example.invalid/other/api/v1/system/openapi' === $attribute($page['body'], 'v1-url')
    && 'https://fog.example.invalid/other/api/v2/openapi' === $attribute($page['body'], 'v2-url'));
$t->check('the page leaves Route as it was', true === $page['restored']);
$text = html_entity_decode(strip_tags($page['body']));
$t->check('the card says what to do', false !== strpos($text, 'Choose a version, then click Authorize and enter a token before you try a call.')
    && false !== strpos($text, 'Version 2 takes an API token that starts with fog_. Make one on the API tab of your user account. It is shown one time.'));
$t->check('it has no line about HTTPS on an HTTPS page', false === strpos($text, 'over HTTPS'));
$https = 'Version 1 and version 2 take API tokens over HTTPS only on this server. Open this page over HTTPS to try a call.';
$t->check('it has one on an HTTP page', false !== strpos(apidocsRequest('index', $on, ['proto' => 'http'])['body'], $https));
$t->check('but not when HTTP is allowed', false === strpos(apidocsRequest('index', ['FOG_API_ALLOW_HTTP' => '1'] + $on, ['proto' => 'http'])['body'], $https));
$off = apidocsRequest('index', ['FOG_API_ENABLED' => '0'] + $on)['body'];
$t->check('with the API off the page has the notice and no console', false !== strpos($off, 'The API is disabled') && false === strpos($off, 'apidocs-container'));

// ---- who may read it.
$t->check('the sub needs settings.view', 'settings.view' === Authorization::resolvePagePermission('apidocs', 'getV2Document', false));

$t->finish();
