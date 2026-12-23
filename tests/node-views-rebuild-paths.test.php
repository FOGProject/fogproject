<?php
/**
 * Every schema change rebuilds the storage node views, and a rebuild that
 * fails fails the deploy (#2998, ADR 0063).
 *
 * The rebuild is written in one place for the plugin paths (Plugin::installdb(),
 * which the install button, the upgrade button and the API install route all
 * call), and in the core schema deploy. A rebuild that fails reports through
 * the same channel as a failed schema step: the errors list and the update
 * log. Textual for the call sites, behavioral for the error text.
 *
 * Needs no database.
 *
 * Usage: php tests/node-views-rebuild-paths.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('node-views-rebuild-paths');

use FOG\Db\NodeReadSchema;

$root = dirname(__DIR__) . '/packages/web/src/';
$read = static function (string $file) use ($root): string {
    return (string)file_get_contents($root . $file);
};
$fails = [];

// 1. The error text survives, and a clean call clears it.
$broken = new class extends \PDO {
    public function __construct()
    {
    }
    #[\ReturnTypeWillChange]
    public function query($query, $fetchMode = null, ...$args)
    {
        throw new \PDOException('CREATE command denied to user');
    }
};
if (true === NodeReadSchema::rebuildQuietly($broken)) {
    $fails[] = 'a rebuild that throws answers true';
}
if (false === strpos(NodeReadSchema::lastError(), 'CREATE command denied')) {
    $fails[] = 'lastError() does not carry the error text: ' . NodeReadSchema::lastError();
}
NodeReadSchema::rebuildQuietly(null);
if ('' !== NodeReadSchema::lastError()) {
    $fails[] = 'lastError() is not cleared by the next call';
}

// 2. The core deploy fails on a failed rebuild, through the step channel.
$page = $read('Pages/SchemaUpdaterPage.php');
if (1 !== preg_match(
    '#if \(!NodeReadSchema::rebuildQuietly\(self::\$DB->link\(\)\)\) \{.*?\$errors\[\] = \$viewError;.*?self::_updateLog\(\$viewError\);#s',
    $page
)) {
    $fails[] = 'SchemaUpdaterPage does not add a failed rebuild to $errors and the update log';
}
if (false === strpos($page, 'NodeReadSchema::lastError()')) {
    $fails[] = 'SchemaUpdaterPage does not show the rebuild error text';
}

// 2b. An update with no new step rebuilds the views too: a new release can
// change NodeReadSchema::SETTINGS alone. The installer sends its token in the
// header on every run, and the page rebuilds before it answers "up to date".
if (1 !== preg_match(
    '#if \(self::validSchemaBootstrap\(\)\) \{(?:(?!\bexit;).)*?NodeReadSchema::rebuildQuietly\(self::\$DB->link\(\)\);(?:(?!\bexit;).)*?Database schema is already up to date#s',
    $page
)) {
    $fails[] = 'SchemaUpdaterPage does not rebuild the views for an installer run on a current schema';
}
$installer = (string)file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
if (1 !== preg_match('#curl [^\n]*-X POST -H "X-Fog-Install-Token: \$\{installToken\}"[^\n]*index\.php\?node=schema#', $installer)) {
    $fails[] = 'the installer does not send its schema deploy with the token header';
}

// 3. The plugin paths rebuild in installdb() once, not in each caller.
$plugin = $read('Items/Plugin.php');
if (!preg_match('#function installdb\(\).*?applyUpdates.*?NodeReadSchema::rebuildQuietly#s', $plugin)) {
    $fails[] = 'Plugin::installdb() does not rebuild the views after the schema steps';
}
if (!preg_match('#function installdb\(\).*?\(bool\)\$manager->install\(\).*?NodeReadSchema::rebuildQuietly#s', $plugin)) {
    $fails[] = 'Plugin::installdb() does not rebuild the views after a legacy install()';
}
foreach (['Router/Route.php'] as $file) {
    if (false !== strpos(fogRouteSource(), 'NodeReadSchema')) {
        $fails[] = "$file rebuilds the views itself; installdb() does it";
    }
}
$mgmt = $read('Pages/PluginManagement.php');
if (1 !== preg_match('#^use FOG\\\\Db\\\\NodeReadSchema;$#m', $mgmt)) {
    $fails[] = 'PluginManagement does not import NodeReadSchema with use';
}
if (substr_count($mgmt, 'NodeReadSchema::rebuildQuietly') !== 1
    || !preg_match('#PLUGIN_UNINSTALL_SUCCESS#', $mgmt)
) {
    $fails[] = 'PluginManagement rebuilds in more than the uninstall path';
}
// Every caller of installdb() is one that installdb() covers.
$callers = 0;
foreach (['Pages/PluginManagement.php', 'Router/Route.php'] as $file) {
    $callers += substr_count(
        'Router/Route.php' === $file ? fogRouteSource() : $read($file),
        '->installdb()'
    );
}
if ($callers < 3) {
    $fails[] = 'fewer than three installdb() callers: the list of schema paths changed, check this test';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}
echo "ok: the views are rebuilt after every schema change, and a failed rebuild fails the deploy\n";
FogTestHarness::verdict(0);
