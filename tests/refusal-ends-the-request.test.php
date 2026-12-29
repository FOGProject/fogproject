<?php
/**
 * A page refusal ends the request, and only a real client request is a
 * service request.
 *
 * GHSA-vxpq-fhqw-cff2. FOGBase set FOGBase::$service when the raw query
 * string contained `sub=requestClientInfo` anywhere, so an extra parameter
 * such as `x=sub=requestClientInfo` turned it on while the real sub stayed
 * `settings`. In service mode redirect() returns instead of exiting. The
 * page gates refused by calling redirect('?node=home') and relied on it to
 * end the request, so the dispatcher went on to run the handler it had just
 * refused. The idle timeout did the same: it redirected to logout, then fell
 * through and accepted the session.
 *
 * Each case runs in a php-cgi child, because the flag is computed from
 * filter_input(INPUT_SERVER) and a refusal ends the process -- neither is
 * possible in this CLI process. The child sends the real query string, runs
 * the real FOGBase initialization, calls the real gate, then prints a marker
 * on the line after it. That line is where the dispatcher calls the handler.
 *
 * Usage: php tests/refusal-ends-the-request.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\User;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * Runs one case in a php-cgi child and returns its marker lines.
 *
 * @param string $case  the case name
 * @param string $extra the rest of the query string
 *
 * @return array the lines the child printed that start with ##
 */
function refusalChild($case, $extra)
{
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'SCRIPT_NAME' => '/fog/management/index.php',
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => 'case=' . rawurlencode($case) . '&' . $extra,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        // stderr goes to the null device: an unread pipe that fills with
        // warnings would block the child forever.
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['SPAWN FAILED'];
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $lines = [];
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (0 === strpos(trim($line), '##')) {
            $lines[] = trim($line);
        }
    }
    return $lines ?: ['NO MARKER: ' . trim(str_replace("\n", ' | ', $out))];
}

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    // Initiator::startInit() fills these globals from the request before
    // FOGBase first initializes, and FOGBase reads $sub from them.
    foreach (['node', 'sub'] as $var) {
        $GLOBALS[$var] = filter_input(INPUT_GET, $var);
    }
    FogTestHarness::boot('refusal-ends-the-request-child');
    FogTestHarness::fakeDb();
    // A user holding no permission at all: the "Legacy Restricted" user of
    // the report, minus even its task permissions.
    $user = new class extends User {
        public function sessionPermittedHere()
        {
            return true;
        }
    };
    $user->set('id', 5)->set('name', 'no-perms');
    $GLOBALS['currentUser'] = $user;
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    FogTestHarness::setStatic('Authorization', '_permCache', [5 => []]);
    echo '## SERVICE ' . (FOGBase::$service ? '1' : '0') . "\n";
    switch ((string)($_GET['case'] ?? '')) {
        case 'gate':
            echo "## GATE\n";
            Authorization::requirePagePermission('about', 'settings');
            echo "## HANDLER RAN\n";
            break;
        case 'idle':
            FogTestHarness::setStatic('FOGBase', '_settingsCache', [
                'FOG_ALWAYS_LOGGED_IN' => ['value' => '0'],
                'FOG_INACTIVITY_TIMEOUT' => ['value' => '1'],
                'FOG_REGENERATE_TIMEOUT' => ['value' => '9999'],
            ]);
            FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
            session_save_path(sys_get_temp_dir());
            session_start();
            // Two hours idle against a one-hour timeout.
            $_SESSION['sessioncreated'] = time();
            $_SESSION['lastactivity'] = time() - 7200;
            $valid = $user->isLoggedIn()->isValid();
            echo '## LOGGED IN ' . ($valid ? '1' : '0') . "\n";
            echo '## IDLE RESET ' . (
                $_SESSION['lastactivity'] > time() - 60 ? '1' : '0'
            ) . "\n";
            session_destroy();
            break;
    }
    exit(0);
}

// ---------------------------------------------------------------- parent mode

FogTestHarness::boot('refusal-ends-the-request');
$t = new FogChecks();
// FogChecks prints only the label, so a failing case carries what its
// child printed in the label.
$check = function ($label, $cond, $detail = '') use ($t) {
    $t->check($cond || '' === $detail ? $label : "$label -- child: $detail", $cond);
};

// Structural: every page refusal in Authorization goes through the one
// helper that ends the request. A new bare redirect() there would refuse
// and then fall through again.
$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Auth/Authorization.php'
);
$check(
    'Authorization calls redirect() only inside _redirectHomeAndEnd()',
    1 === substr_count($src, 'self::redirect(')
        && 1 === preg_match(
            '/function _redirectHomeAndEnd\(\)\s*\{\s*self::redirect\(/',
            $src
        )
);
$check(
    'requirePagePermission, requirePageObjectScope and the impersonation '
        . 'gate all end through the helper',
    3 <= substr_count($src, 'self::_redirectHomeAndEnd();')
);

// Structural: the service flag. filter_input(INPUT_SERVER) is NULL under
// php-cgi with an environment-supplied request (it works under Apache and
// php-fpm), so the original substring test on self::$querystring cannot
// fire in the children below. Without this check, restoring it would pass.
$base = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Base/FOGBase.php'
);
$check(
    'FOGBase does not set the service flag from a substring of the query string',
    0 === preg_match('/stripos\([^;]*querystring[^;]*requestClientInfo/i', $base)
        && false === strpos($base, "'sub=requestClientInfo'")
);

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request-level cases did not run');
    echo "SKIP: no php-cgi binary, so the request-level cases were not run\n";
    $t->finish();
}

// 1. The report's request: an extra parameter that carries the marker.
$lines = refusalChild(
    'gate',
    'node=about&sub=settings&x=sub=requestClientInfo'
);
$check(
    'x=sub=requestClientInfo does not make a request a service request',
    in_array('## SERVICE 0', $lines, true),
    implode(' / ', $lines)
);
$check(
    'the refused handler does not run for the report\'s request',
    in_array('## GATE', $lines, true)
        && !in_array('## HANDLER RAN', $lines, true),
    implode(' / ', $lines)
);

// 2. A real service request that the gate refuses. redirect() still returns
// here by design, so this is the case the refusal itself has to end.
$lines = refusalChild('gate', 'node=about&sub=requestClientInfo');
$check(
    'sub=requestClientInfo itself is still a service request',
    in_array('## SERVICE 1', $lines, true),
    implode(' / ', $lines)
);
$check(
    'a refusal ends a service request too',
    in_array('## GATE', $lines, true)
        && !in_array('## HANDLER RAN', $lines, true),
    implode(' / ', $lines)
);

// 3. The idle timeout, on a service request, where redirect() returns.
$lines = refusalChild('idle', 'node=about&sub=requestClientInfo');
$check(
    'an idle session is not logged in when the logout redirect returns',
    in_array('## SERVICE 1', $lines, true)
        && in_array('## LOGGED IN 0', $lines, true),
    implode(' / ', $lines)
);
$check(
    'an idle session does not get its lastactivity reset',
    in_array('## IDLE RESET 0', $lines, true),
    implode(' / ', $lines)
);

$t->finish();
