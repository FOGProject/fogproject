<?php
/**
 * A Post handler runs only for a POST (#2882).
 *
 * THE BUG THIS EXISTS FOR. FOGPageManager::render() appends "Post" to the sub
 * on a POST, but a request that NAMES the handler (?sub=editPost, or
 * ?sub=EDITPOST, since method_exists() ignores case) passes method_exists()
 * on its own. On a GET the CSRF check returns early by design, and the
 * permission gate lowercases the sub and resolves it to "view". So a
 * view-only user, or a cross-site <img>, ran the handler. render() now
 * answers 405 for a Post handler on any method but POST, as it already does
 * for delete and deletemulti.
 *
 * Each request below is one php-cgi child that drives the real
 * FOGPageManager::render() against a probe page. Only the database and the
 * signed-in user are faked (a user holding every permission, so the 405 is
 * the dispatcher's, not the permission gate's). Pinned:
 *
 *   - GET sub=<x>Post answers 405 and the handler does not run;
 *   - the same with a case variant (sub=<X>POST);
 *   - HEAD and PUT answer 405 too;
 *   - POST sub=<x> still reaches <x>Post;
 *   - a GET to a plain sub still renders.
 *
 * Usage: php tests/post-handler-needs-post.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Base\FOGPage;
use FOG\Base\FOGPageManager;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/** The session every child shares. */
const PHN_SESSION_ID = 't2882postprobe';

// --- child mode: one request through FOGPageManager::render() --------------

if (isset($_GET['node']) && 'phnprobe' === $_GET['node']) {
    FogTestHarness::boot('post-handler-needs-post-child');
    FogTestHarness::fakeDb();
    // FOGBase::_init() reads these through filter_input(INPUT_SERVER), which
    // php-cgi leaves empty, so they are set from $_SERVER as a server would.
    $reqMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $reqMethod);
    FogTestHarness::setStatic('FOGBase', 'httpreqwith', '');
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $reqMethod);
    FogTestHarness::setStatic('FOGBase', 'ajax', false);

    /**
     * The probe page. Its handlers print a marker the test looks for.
     */
    class PhnProbePage extends FOGPage
    {
        public $node = 'phnprobe';

        /**
         * FOGPage::__construct() builds menus against a live server. The
         * dispatcher only calls the handler, so the probe skips it.
         */
        public function __construct()
        {
        }

        /** A plain GET sub, and the anchor for widgetPost. */
        public function widget()
        {
            echo 'RENDERED';
        }

        /** The state-changing handler. */
        public function widgetPost()
        {
            echo 'HANDLER-RAN';
        }
    }

    ini_set('session.use_strict_mode', '0');
    session_save_path((string)getenv('T2882_SESSDIR'));
    session_id(PHN_SESSION_ID);
    session_start();
    $_SESSION[CSRF::SESSION_KEY] = (string)getenv('T2882_CSRF');

    // A signed-in user who holds every permission.
    $user = (new User())->set('id', 3)->set('name', 'admin');
    $GLOBALS['currentUser'] = $user;
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

    $GLOBALS['node'] = 'phnprobe';
    $GLOBALS['sub'] = (string)($_GET['sub'] ?? '');
    $GLOBALS['id'] = '';
    $manager = new FOGPageManager();
    $register = new \ReflectionMethod(FOGPageManager::class, '_register');
    $register->setAccessible(true);
    $register->invoke($manager, new PhnProbePage());
    $manager->render();
    exit(0);
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param string $method the HTTP method
 * @param string $sub    the sub
 *
 * @return string the child's output, headers included
 */
function phnRequest($method, $sub)
{
    global $sessDir, $csrf, $cgiBin;
    $payload = 'POST' === $method ? 'x=1' : '';
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'QUERY_STRING' => 'node=phnprobe&sub=' . rawurlencode($sub),
        'HTTP_X_CSRF_TOKEN' => $csrf,
        'T2882_SESSDIR' => $sessDir,
        'T2882_CSRF' => $csrf,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    if ('POST' === $method) {
        $env['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $env['CONTENT_LENGTH'] = (string)strlen($payload);
    }
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'phn-err-');
    $proc = proc_open(
        array_merge([$cgiBin], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    @unlink($errFile);
    return (string)$out;
}

FogTestHarness::boot('post-handler-needs-post');
$t = new FogChecks();

$cgiBin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if ('' === $cgiBin) {
    FogTestHarness::failIfCiLacksCgi('the request cases did not run');
    $t->skip("no php-cgi binary");
}

// A unique name from tempnam(), turned into a directory, so two runs at once
// never share a session store.
$sessDir = tempnam(sys_get_temp_dir(), 'fog-post-needs-post-sess-');
if (false === $sessDir || !unlink($sessDir) || !mkdir($sessDir, 0700)) {
    fwrite(STDERR, "FAIL: cannot create a session directory\n");
    exit(1);
}
register_shutdown_function(
    function () use ($sessDir) {
        array_map('unlink', (array)glob($sessDir . '/*'));
        @rmdir($sessDir);
    }
);
$csrf = bin2hex(random_bytes(16));

// Refused: 405 and the handler never ran.
foreach ([
    ['GET', 'widgetPost'],
    ['GET', 'WIDGETPOST'],
    ['HEAD', 'widgetPost'],
    ['PUT', 'widgetPost'],
] as list($method, $sub)) {
    $out = phnRequest($method, $sub);
    $t->check(
        "$method sub=$sub answers 405 (" . json_encode(substr($out, 0, 160)) . ')',
        1 === preg_match('/^(Status: 405|HTTP\/\S+ 405)/mi', $out)
    );
    $t->check(
        "$method sub=$sub does not run the handler",
        false === strpos($out, 'HANDLER-RAN')
    );
}
$out = phnRequest('GET', 'widgetPost');
$t->check(
    'the 405 is JSON with the method-not-allowed error',
    false !== strpos($out, '"error":"Method Not Allowed"')
);
$t->check(
    'the 405 names the method it accepts (Allow: POST)',
    1 === preg_match('/^Allow: POST\r?$/mi', $out)
);

// Allowed: a POST to the bare sub reaches the Post handler.
$out = phnRequest('POST', 'widget');
$t->check(
    'POST sub=widget reaches widgetPost (' . json_encode(substr($out, 0, 160)) . ')',
    false !== strpos($out, 'HANDLER-RAN')
);

// Allowed: a GET to a plain sub renders.
$out = phnRequest('GET', 'widget');
$t->check(
    'GET sub=widget still renders (' . json_encode(substr($out, 0, 160)) . ')',
    false !== strpos($out, 'RENDERED') && false === strpos($out, '405')
);

$t->finish();
