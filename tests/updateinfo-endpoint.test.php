<?php
/**
 * status/updateinfo.php is refused without the about permission, and it
 * reports each Status column branch the version page shows.
 *
 * WHAT THIS PINS, by running the real endpoint source in a child php process:
 *
 *   - the page permission `about`/`version` resolves to settings.view, and a
 *     request from a user who does not hold it is refused with the JSON
 *     permission error and no rows;
 *   - "Update available": a published version newer than the installed one;
 *   - "Version comparison unavailable": no installed build to compare;
 *   - "Not published": a channel upstream has no release for, with no status;
 *   - a published version that is not newer carries no status.
 *
 * No network. The published versions are seeded into the cache file that
 * UpdateInformation::cached() reads, so fetchUpstream() is never called. The
 * child replaces FOG_VERSION, FOG_CHANNEL and hasLocalBuild() in the source
 * with literals, so the answer does not depend on whether this checkout has
 * the generated commons/version.php. The CSRF and session step is removed
 * from the source; the permission gate is kept for the refusal case.
 *
 * Usage: php tests/updateinfo-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$uieCase = getenv('FOG_UIE_CASE');

// ---------------------------------------------------------------- child mode

if (false !== $uieCase && '' !== $uieCase) {
    $case = json_decode($uieCase, true);
    FogTestHarness::boot('updateinfo-endpoint-child');
    FogTestHarness::fakeDb();
    error_reporting(E_ERROR | E_PARSE);
    // The same file name UpdateInformation::cached() builds.
    foreach ([
        'channel-versions' => $case['versions'],
        'channel-commits' => ['Stable' => str_repeat('a', 40), 'Beta' => str_repeat('b', 40)],
    ] as $key => $data) {
        $file = FOG_CACHE_DIR . '/update-information.' . hash('sha256', $key) . '.json';
        file_put_contents($file, json_encode(['ts' => time(), 'data' => $data]));
        chmod($file, 0600);
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/status/updateinfo.php');
    // Each line this test strips must match exactly once. A silent miss would
    // let an auth or CSRF refusal stand in for the permission gate, so a miss
    // answers a body with no rows and no error, and every check goes red.
    $strip = static function ($needle, $with, $src) {
        $n = 0;
        $out = str_replace($needle, $with, $src, $n);
        if (1 !== $n) {
            echo json_encode(['setupError' => $needle]);
            exit;
        }
        return $out;
    };
    $src = $strip("require '../commons/base.inc.php';", '', $src);
    $src = $strip('FOGCore::checkAuthAndCSRF();', '', $src);
    if (!empty($case['grant'])) {
        // A permitted user: the gate itself is exercised by the refusal case.
        $src = $strip("Authorization::requirePagePermission('about', 'version');", '', $src);
    }
    $src = $strip('UpdateInformation::hasLocalBuild()', $case['build'] ? 'true' : 'false', $src);
    $src = str_replace('FOG_VERSION', "'1.8.1.30'", $src);
    $src = str_replace('FOG_CHANNEL', "'Stable'", $src);
    // The page fetches this with getJSON, so a refusal is the JSON 403 arm.
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    // The endpoint exits; the parent reads the body, so the verdict is moot.
    FogTestHarness::markVerdict();
    eval('?>' . $src);
    exit;
}

// --------------------------------------------------------------- parent mode

$t = new FogChecks();

/**
 * Run the endpoint in a child.
 *
 * @param array $case versions and build
 *
 * @return array body (decoded) and the HTTP status
 */
function uieRun(array $case)
{
    $out = [];
    $env = 'FOG_UIE_CASE=' . escapeshellarg(json_encode($case));
    exec(
        $env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null',
        $out
    );
    // The harness may print a notice line first; the body is the JSON line.
    $body = null;
    foreach ($out as $line) {
        if ('{' === substr($line, 0, 1)) {
            $body = json_decode($line, true);
        }
    }
    return ['body' => $body];
}

FogTestHarness::boot('updateinfo-endpoint');
FogTestHarness::fakeDb();
$t->check(
    'about/version resolves to settings.view',
    \FOG\Auth\Authorization::resolvePagePermission('about', 'version', false) === 'settings.view'
);

$versions = ['Stable' => '1.8.1.40', 'Patches' => '1.8.1.30', 'Beta' => null];

// (a) A user without the permission is refused, and gets no rows.
// This case keeps requirePagePermission() in the source.
$refused = uieRun(['versions' => $versions, 'build' => true]);
$t->check(
    'without the permission the endpoint answers the permission error',
    is_array($refused['body']) && isset($refused['body']['error'])
);
$t->check(
    'without the permission no rows are sent',
    !is_array($refused['body']) || !isset($refused['body']['rows'])
);

// (b) Each Status column branch, as a permitted user.
$byChannel = static function ($result) {
    $rows = [];
    foreach ($result['body']['rows'] ?? [] as $row) {
        $rows[$row['channel']] = $row;
    }
    return $rows;
};
$rows = $byChannel(uieRun(['versions' => $versions, 'build' => true, 'grant' => true]));
$t->check('a newer published version is "Update available"', ($rows['Stable']['status'] ?? null) === 'Update available');
$t->check('a version that is not newer has no status', ($rows['Patches']['status'] ?? null) === '');
$t->check(
    'the version column shows the label and the commit, not the build number',
    ($rows['Stable']['version'] ?? null) === '1.8.1-Stable'
    && ($rows['Stable']['commit'] ?? null) === str_repeat('a', 40)
);
$t->check(
    'each channel has its own update command',
    array_column($rows, 'command', 'channel') === [
        'Stable' => './updatefog.sh --channel stable --fos-channel release -y',
        'Patches' => './updatefog.sh --channel patches --fos-channel latest -y',
        'Beta' => './updatefog.sh --channel beta --fos-channel latest -y',
    ]
);
$t->check('an unpublished channel has no commit', ($rows['Beta']['commit'] ?? null) === '');
$t->check('an unpublished channel reads "Not published"', ($rows['Beta']['version'] ?? null) === 'Not published');
$t->check('an unpublished channel has no status', ($rows['Beta']['status'] ?? null) === '');
$rows = $byChannel(uieRun(['versions' => $versions, 'build' => false, 'grant' => true]));
$t->check(
    'no installed build reads "Version comparison unavailable"',
    ($rows['Stable']['status'] ?? null) === 'Version comparison unavailable'
);
$t->check(
    'an unpublished channel stays without a status when no build is installed',
    ($rows['Beta']['status'] ?? null) === ''
);

$t->finish();
