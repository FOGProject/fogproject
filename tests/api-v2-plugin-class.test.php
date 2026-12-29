<?php
/**
 * A plugin class on /api/v2: its typed schema, its secret field and the site
 * boundary, through the REAL router on a REAL database (ADR 0050).
 *
 * The class is made here and registered with the hooks a plugin uses.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-plugin-class.test.php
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

/** Registers the class in the process that answers. */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    eval(
        'class Widget extends \FOG\Base\FOGController {'
        . ' protected $databaseTable = "widget";'
        . ' protected $databaseFields = ["id" => "wID", "name" => "wName", "hostID" => "wHostID",'
        . ' "on" => "wOn", "secret" => "wSecret", "when" => "wWhen", "ratio" => "wRatio", "madeby" => "wMadeBy", "level" => "wLevel"];'
        . ' protected $databaseFieldsRequired = ["name", "ratio", "madeby"]; }'
        . ' class WidgetManager extends \FOG\Base\FOGManagerController { public $tablename = "widget"; }'
        . ' class WidgetBoxLink extends Widget {} class WidgetCopy extends Widget {}'
        . ' class WidgetKey extends Widget {} class WidgetAddress extends Widget {}'
    );
    $hook = new class extends \FOG\Base\Hook {
        public $name = 'widget';
        public $active = true;
        public function __construct()
        {
        }
        public function classes($arguments)
        {
            array_push($arguments['validClasses'], 'widget', 'widgetboxlink', 'widgetcopy', 'widgetkey', 'widgetaddress');
        }
        public function policy($arguments)
        {
            $arguments['policies']['widget'] = ['v2Fields' => ['ratio' => 'factor', 'madeby' => 'madeBy', 'on' => 'name', 'when' => 'When', 'id' => 'widgetId', 'level' => 'etag', 'hostID' => 'owner', 'secret' => 'owner'], 'v2Added' => ['madeBy'],
                'v2Values' => ['level' => ['one-level' => ['1', ''], 'subtree' => ['2']], 'name' => ['a' => '1'], 'madeby' => ['x' => [1 => 'fog']], 'ratio' => ['x' => ['1']]]];
            $arguments['policies']['widgetboxlink'] = ['v2Path' => 'box-links'];
            $arguments['policies']['widgetcopy'] = ['v2Path' => 'widgets'];
            $arguments['policies']['widgetkey'] = ['v2Path' => 'Widget_Key'];
        }
        public function secrets($arguments)
        {
            $arguments['always']['widget'][] = 'secret';
        }
    };
    $manager = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $manager->register('API_VALID_CLASSES', [$hook, 'classes']);
    $manager->register('API_SENSITIVE_FIELDS', [$hook, 'secrets']);
    $manager->register('API_CLASS_POLICY', [$hook, 'policy']);
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 plugin class: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('a plugin class on v2 was not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-plugin-class');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$pdo->exec(
    "CREATE TABLE `widget` (`wID` int AUTO_INCREMENT PRIMARY KEY, `wName` varchar(20) NOT NULL, `wHostID` int NULL, "
    . "`wOn` enum('0','1') NOT NULL DEFAULT '0', `wSecret` varchar(50) NOT NULL DEFAULT '', `wWhen` datetime NULL, "
    . "`wRatio` decimal(6,2) NOT NULL DEFAULT 0, `wMadeBy` varchar(20) NOT NULL DEFAULT 'fog', `wLevel` varchar(2) NOT NULL DEFAULT '')"
);
$pdo->exec(
    "INSERT INTO `widget` (`wName`, `wHostID`, `wOn`, `wSecret`, `wWhen`, `wRatio`) VALUES "
    . "('a', 1, '1', 'TOPSECRET', '2026-12-01 00:00:00', 1.5), ('b', 2, '0', 'TOPSECRET', NULL, 2.25)"
);
$call = static function ($method, $path, $body = null, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2' . $path,
        null === $body ? '' : json_encode($body),
        $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    $r['json'] = json_decode($r['body'], true);

    return $r;
};

$row = ['id' => 1, 'name' => 'a', 'hostId' => 1, 'on' => true, 'when' => '2026-12-01T00:00:00Z', 'factor' => 1.5, 'madeBy' => 'fog', 'level' => 'one-level'];
$r = $call('GET', '/ext/widgets/1');
$t->check('one object is typed and has no secret: ' . $r['body'], $row === array_diff_key($r['json'], ['etag' => 1]) && $r['json']['etag'] === $r['headers']['etag']);
$r = $call('GET', '/ext/widgets');
$t->check('so is a list', $row === array_diff_key((array)($r['json']['data'][0] ?? []), ['etag' => 1]) && isset($r['json']['data'][0]['etag']) && 2 === $r['json']['page']['total']);
$t->check('a filter on the secret is a 422', 422 === $call('GET', '/ext/widgets?filter[secret]=TOPSECRET')['status']);
$r = $call('PUT', '/ext/widgets/1', ['factor' => 1.75] + $row);
$t->check('a PUT works', 200 === $r['status'] && 1.75 === $r['json']['factor'] && '1.75' === $pdo->query('SELECT `wRatio` FROM `widget` WHERE `wID` = 1')->fetchColumn());
$t->check('and keeps the secret it left out', 'TOPSECRET' === $pdo->query('SELECT `wSecret` FROM `widget` WHERE `wID` = 1')->fetchColumn());
// A field that a later release of the plugin added (ADR 0050, the freeze).
$r = $call('PUT', '/ext/widgets/1', array_diff_key($row, ['madeBy' => 1]));
$t->check('a PUT may leave out a field added later, and keeps it: ' . $r['body'], 200 === $r['status'] && 'fog' === ($r['json']['madeBy'] ?? null));
$r = $call('PUT', '/ext/widgets/1', array_diff_key($row, ['factor' => 1]));
$t->check('but no other field', 422 === $r['status'] && ['factor'] === array_column($r['json']['errors'] ?? [], 'field'));
$r = $call('POST', '/ext/widgets', ['name' => 'c', 'madeBy' => 'fog']);
$t->check('a refusal names the v2 field: ' . $r['status'] . $r['body'], 422 === $r['status'] && ['factor'] === array_column($r['json']['errors'] ?? [], 'field') && false === strpos($r['body'], '"ratio"'));
// The write service refuses a blank, by the model's key (V2Entity::renameProblem()).
$r = $call('POST', '/ext/widgets', ['name' => 'c', 'factor' => 1, 'madeBy' => ' ']);
$t->check('a refusal of the write service too: ' . $r['status'] . $r['body'], 422 === $r['status'] && ['madeBy'] === array_column($r['json']['errors'] ?? [], 'field') && false === strpos($r['body'], 'madeby'));
$r = $call('GET', '/ext/widgets?fields=ratio');
$t->check('and so does a refused field list: ' . $r['status'] . $r['body'], 422 === $r['status'] && false !== strpos($r['body'], 'factor'));
$r = $call('POST', '/ext/widgets', ['name' => 'c', 'secret' => 'TOPSECRET', 'factor' => 1, 'madeBy' => 'fog']);
$t->check('a create works', 201 === $r['status'] && '/fog/api/v2/ext/widgets/3' === ($r['headers']['location'] ?? ''));
// A column that holds a code (v2Values). A map of another shape is not used.
$r = $call('PATCH', '/ext/widgets/2', ['level' => 'subtree']);
$t->check('a code is written by its name: ' . $r['body'], 200 === $r['status'] && 'subtree' === ($r['json']['level'] ?? null));
$t->check('and stored as the code', '2' === (string)$pdo->query('SELECT `wLevel` FROM `widget` WHERE `wID` = 2')->fetchColumn());
$t->check('the code itself is a 422', 422 === $call('PATCH', '/ext/widgets/2', ['level' => '2'])['status']);
$r = $call('GET', '/ext/widgets?filter[level]=one-level');
$t->check('a filter finds every stored text of a name: ' . $r['body'], [1, 3] === array_column($r['json']['data'] ?? [], 'id'));
$r = $call('GET', '/ext/widgets/99');
$t->check('a missing one is named as the document names it: ' . $r['body'], 404 === $r['status'] && 'ext_widget.not_found' === ($r['json']['code'] ?? ''));
$doc = $call('GET', '/openapi')['json'];
$t->check('and the document has the code', in_array('ext_widget.not_found', $doc['components']['schemas']['ProblemCode']['enum'], true));
$schema = $doc['components']['schemas']['ExtWidget']['properties'] ?? [];
foreach (['/ext/box-links' => 'the declared path', '/ext/widget-copies' => 'a taken path is refused', '/ext/widget-keys' => 'a path that is not kebab-case is refused', '/ext/widget-addresses' => 'the default has word breaks'] as $path => $what) {
    $t->check("$what: $path", isset($doc['paths'][$path]));
}
// ratio is a number: the type check below fails if its map is used.
$t->check('a declared name can be another word', isset($schema['factor']) && !isset($schema['ratio']));
$t->check('but not the name of another field, and only camelCase', isset($schema['on'], $schema['when']) && !isset($schema['When']) && 'string' === ($schema['name']['type'] ?? ''));
$t->check('nor of the tag, nor one name twice, and the id keeps its own', isset($schema['id'], $schema['level'], $schema['hostId']) && !isset($schema['widgetId']) && !isset($schema['owner']));
$r = $call('GET', '/ext/widgets?filter[factor][gt]=2&sort=-factor');
$t->check('a filter and a sort take the declared name: ' . $r['body'], [2] === array_column($r['json']['data'] ?? [], 'id'));
$t->check(
    'the document says the same of a PUT',
    ['name', 'hostId', 'on', 'when', 'factor', 'level'] === ($doc['components']['schemas']['ExtWidgetReplace']['required'] ?? null)
);
$level = $schema['level'] ?? [];
$level = isset($level['$ref']) ? $doc['components']['schemas'][basename($level['$ref'])] : $level;
$t->check('the document has the names: ' . json_encode($level), ['one-level', 'subtree'] === ($level['enum'] ?? null));
$t->check('a map of another shape leaves the field a text', [] === preg_grep('/enum|ref/', array_merge(array_keys($schema['name']), array_keys($schema['madeBy']))));
$t->check('the document has the path', isset($doc['paths']['/ext/widgets/{id}']['patch']));
$t->check(
    'and the types',
    'number' === ($schema['factor']['type'] ?? '') && 'boolean' === ($schema['on']['type'] ?? '')
    && !isset($schema['secret']) && true === ($doc['components']['schemas']['ExtWidgetPatch']['properties']['secret']['writeOnly'] ?? null)
);

$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'v2 site')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('DELETE FROM `siteHostMembers`');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 1)');
$scoped = ['SNAP_PERMS' => 'unmapped.widget,widget.view,widget.edit,widget.delete,host.view'];
foreach ([['GET', null], ['PATCH', ['name' => 'x']], ['DELETE', null]] as $case) {
    $t->check($case[0] . ' of a row on another site is a 404', 404 === $call($case[0], '/ext/widgets/2', $case[1], $scoped)['status']);
}
$t->check('the caller reads its own', 200 === $call('GET', '/ext/widgets/1', null, $scoped)['status']);
$t->check('no permission is a 403', 403 === $call('GET', '/ext/widgets', null, ['SNAP_PERMS' => 'host.view'])['status']);
$t->finish();
