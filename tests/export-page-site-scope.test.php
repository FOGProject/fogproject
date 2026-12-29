<?php
/**
 * The Export page applies the list page's site scope (#2282).
 *
 * THE BUG THIS GUARDS. The Hosts list narrows its grid to the caller's
 * sites. The Export page did not: its on-screen table (getExportList()) and
 * its "CSV (All)" and "JSON (All)" downloads (exportAll()) queried every
 * row, so a site-limited role saw and downloaded every host on the server.
 *
 * Both handlers end the request with exit, so each case runs in its own
 * process: `php <this file> --child=<scenario>:<handler>[:<node>]`. The child prints
 * the response on stdout and, from a shutdown function, the SQL the fake
 * database saw on stderr. The fake answers rows 1-3 whatever the SQL says,
 * so the row query is the evidence: the boundary must be IN it, before the
 * row cap.
 *
 * The iPXE list scopes by two names, its class (pxemenuoptions, in
 * Route::listem()) and its page node (ipxe). A plugin may bound either, so
 * the export must apply both.
 *
 * Gate: drop the scope argument from either handler and its "scoped" checks
 * fail. Scope by the page node alone and the iPXE plugin check fails.
 *
 * Usage: php tests/export-page-site-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\Route;

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--child=')) {
        $childCase = substr($arg, 8);
    }
}
if (null !== $childCase) {
    runChild($childCase);
    FogTestHarness::verdict(0);
}

/**
 * One export, in its own process.
 *
 * @param string $case `<scenario>:<handler>[:<node>]`. Scenario: `scoped`
 *                     (site 5 holds hosts 2 and 3), `nosite` (the caller is
 *                     in no site), `admin` (holds '*'), `plugin` (a plugin
 *                     bounds pxemenuoptions). Handler: `json`, `csv`
 *                     (exportAll()) or `list` (getExportList()). Node:
 *                     `host` (default) or `ipxe`.
 *
 * @return void
 */
function runChild($case)
{
    list($scenario, $handler, $node) = array_pad(explode(':', $case), 3, 'host');
    FogTestHarness::boot('export-page-site-scope-child');
    $db = FogTestHarness::fakeDb();
    $user = (new \FOG\Items\User())->set('id', 1)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $sites = ['scoped' => [5], 'nosite' => [], 'admin' => [],
        'plugin' => []][$scenario];
    $members = ['scoped' => [2, 3], 'nosite' => [], 'admin' => [],
        'plugin' => []][$scenario];
    $db->responder = function ($sql, $params) use ($sites, $members) {
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => 2];
        }
        if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
            return array_map(function ($s) {
                return ['siteID' => $s];
            }, $sites);
        }
        if (false !== stripos($sql, 'Members')) {
            return array_map(function ($o) {
                return ['oid' => $o];
            }, $members);
        }
        return null;
    };
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [1 => ('admin' === $scenario ? ['*'] : [$node . '.view'])]
    );
    \FOG\Auth\SiteScope::forgetCaches();
    $page = Route::importExportPage(
        'ipxe' === $node ? 'pxemenuoptions' : 'host',
        'export'
    );
    if ('plugin' === $scenario) {
        // A plugin that bounds the iPXE class name, as Route::listem() asks
        // it. Every other event goes to the real hook manager.
        $hooks = new class extends \FOG\Base\HookManager {
            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_WHERE' === $event
                    && 'pxemenuoptions' === $arguments['classname']
                ) {
                    $arguments['where'] = '/*plugin*/ '
                        . $arguments['idExpr'] . ' IN (7)';
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        };
        FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
    }
    register_shutdown_function(function () use ($db) {
        fwrite(STDERR, 'SQL:' . json_encode($db->pdo->log) . "\n");
    });
    // Both handlers end the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    if ('list' === $handler) {
        $page->getExportList();
    }
    $_GET['format'] = $handler;
    $page->exportAll();
}

/**
 * Runs one case and returns [stdout, the export row query or ''].
 *
 * The row query is the first query of the exported table with a row cap.
 *
 * @param string $case the case
 *
 * @return array
 */
function runExportCase($case)
{
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'eps-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--child=' . $case],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $log = [];
    if (preg_match('/^SQL:(.*)$/m', $err, $m)) {
        $log = (array)json_decode($m[1], true);
    }
    // The row query is the one with the row cap. The counts carry the
    // same WHERE; the rows are what the caller receives.
    $table = false !== strpos($case, ':ipxe') ? 'pxeMenu' : 'hosts';
    $rows = array_values(array_filter($log, function ($sql) use ($table) {
        return false !== stripos((string)$sql, 'FROM `' . $table . '`')
            && false !== stripos((string)$sql, 'LIMIT');
    }));
    return [$out, $rows ? (string)$rows[0] : ''];
}

$t = new FogChecks();
$boundary = '`hosts`.`hostID` IN (';

foreach (['json', 'csv', 'list'] as $handler) {
    list($out, $sql) = runExportCase('scoped:' . $handler);
    $t->check(
        "$handler: the export answered and ran a row query",
        '' !== $out && '' !== $sql
    );
    $t->check(
        "$handler: a site-scoped caller's row query holds the site boundary",
        false !== strpos($sql, $boundary)
    );
    list($out, $sql) = runExportCase('nosite:' . $handler);
    $t->check(
        "$handler: a caller in no site gets a deny-all row query",
        false !== strpos($sql, '(1=0)')
    );
    list($out, $sql) = runExportCase('admin:' . $handler);
    $t->check(
        "$handler: an unrestricted caller's row query is not narrowed",
        '' !== $sql && false === strpos($sql, $boundary)
        && false === strpos($sql, '1=0')
    );
}

// The iPXE page applies its class's plugin boundary, as its list does.
foreach (['json', 'list'] as $handler) {
    list(, $sql) = runExportCase('plugin:' . $handler . ':ipxe');
    $t->check(
        "$handler: the iPXE export applies a plugin's pxemenuoptions boundary",
        false !== strpos($sql, '/*plugin*/ `pxeMenu`.`pxeID` IN (7)')
    );
}

// The JSON download is still the fog-export document, scope or not.
list($out) = runExportCase('scoped:json');
$doc = json_decode($out, true);
$t->check(
    'the scoped JSON download is still a fog-export host document',
    is_array($doc) && 'fog-export' === ($doc['format'] ?? null)
    && 'host' === ($doc['type'] ?? null)
);
// The id column the scope adds for the API backstop is not a CSV column.
list($out) = runExportCase('scoped:csv');
$header = (string)strtok(ltrim($out, "\xEF\xBB\xBF"), "\n");
$t->check(
    'the scoped CSV header carries no extra id column',
    '' !== $header && !in_array('id', str_getcsv($header), true)
);

$t->finish();
