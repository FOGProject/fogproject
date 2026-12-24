<?php
/**
 * Schema step 568 adds FOG_API_ALLOW_HTTP and FOG_API_TRUSTED_PROXIES.
 *
 * THE RISK. A new globalSettings row needs its schema step AND a FOG_SCHEMA
 * bump, or no install ever gets the row. FOG_API_ALLOW_HTTP must default to
 * 0: that is the secure side, and Route reads only an exact '1' as on. A
 * plain INSERT or an UPDATE would reset an administrator's value when the
 * step runs again. A setting that is not a checkbox in the settings page
 * lets a stray text value be saved.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * src/Base/System.php, src/Pages/FOGConfigurationPage.php and
 * src/Router/Route.php as text. No database, never skipped.
 *   - step 568 is INSERT IGNORE into globalSettings, with no plain INSERT
 *     and no UPDATE;
 *   - FOG_API_ALLOW_HTTP is value 0, FOG_API_TRUSTED_PROXIES is empty, both
 *     in API System, and no description holds an apostrophe;
 *   - FOG_SCHEMA is at least 568;
 *   - the settings page lists the first key as a checkbox with a warning,
 *     normalizes the second on save and refuses a /0 entry;
 *   - Route reads both keys in its one getSetting() call.
 *
 * Usage: php tests/schema-568-api-allow-http.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('schema-568-api-allow-http');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 568);
$t->check('schema.php carries a step 568', '' !== $step);
$t->check(
    'the step is INSERT IGNORE into globalSettings',
    false !== strpos($step, 'INSERT IGNORE INTO `globalSettings`')
);
$t->check(
    'the step has no plain INSERT INTO',
    0 === preg_match('/INSERT\s+INTO/i', $step)
);
$t->check(
    'the step has no UPDATE',
    0 === preg_match('/\bUPDATE\b/i', $step)
);
$t->check(
    'FOG_API_ALLOW_HTTP is value 0 in API System',
    1 === preg_match(
        "/\('FOG_API_ALLOW_HTTP','(.*?)',\s*'0',\s*'API System'\)/s",
        $step,
        $one
    )
);
$t->check(
    'FOG_API_TRUSTED_PROXIES is empty in API System',
    1 === preg_match(
        "/\('FOG_API_TRUSTED_PROXIES','(.*?)',\s*'',\s*'API System'\)/s",
        $step,
        $two
    )
);
$t->check(
    'no description holds an apostrophe',
    isset($one[1], $two[1]) && false === strpos($one[1] . $two[1], "'")
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 568 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 568
);

$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders FOG_API_ALLOW_HTTP as a checkbox',
    false !== strpos($page, "'FOG_API_ALLOW_HTTP' => true")
);
$t->check(
    'the settings page warns under FOG_API_ALLOW_HTTP',
    false !== strpos($page, "'FOG_API_ALLOW_HTTP' === \$key")
    && false !== strpos($page, 'cross the network in clear text')
);
$at = strpos($page, "case 'FOG_API_TRUSTED_PROXIES':");
$save = false === $at ? '' : substr($page, $at, 1200);
$t->check(
    'the save normalizes FOG_API_TRUSTED_PROXIES with Role::normalizeNetworks',
    false !== strpos($save, 'Role::normalizeNetworks(')
);
$t->check(
    'the save refuses a /0 entry',
    false !== strpos($save, '0 === (int)$prefix')
);

$route = fogRouteSource();
$t->check(
    'Route reads both keys',
    false !== strpos($route, "'FOG_API_ALLOW_HTTP',")
    && false !== strpos($route, "'FOG_API_TRUSTED_PROXIES'")
);
$t->check(
    'Route lifts the refusal only for an exact 1',
    false !== strpos($route, "'1' !== (string)\$allowHttp")
);

$t->finish();
