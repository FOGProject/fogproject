<?php
/**
 * A saved POST body reaches only the page its own redirect names (#2522).
 *
 * THE BUG THIS EXISTS FOR. FOGPageManager::render() saved every POST body in
 * the session (setRequest()) and copied it into $_POST at the start of the
 * next GET (resetRequest()). The copy is for one case: a form POST that
 * redirects, so the page it lands on can refill the form. But the body was
 * cleared only at the end of dispatch, and nearly every POST handler ends
 * in jsonSend() or redirect(), which exit. So the body stayed, and the next
 * unrelated GET read it through requestParam(). In #2477 a grid POST of
 * VLAN 10 made a later "CSV (All)" GET for VLAN 30 export VLAN 10's filter.
 *
 * Each request below is one php-cgi child that drives the real
 * FOGPageManager::render(), all on one session, against a probe page. Only
 * the database and the signed-in user are faked. Pinned:
 *
 *   - an AJAX POST whose handler exits leaves nothing for the next GET;
 *   - a form POST whose handler exits WITHOUT a redirect (a download) leaves
 *     nothing either;
 *   - a body that a redirect saved, if no GET took it, does not outlive the
 *     next POST;
 *   - an AJAX POST whose handler redirects saves no body either;
 *   - a saved body reaches only the page the redirect named, contentOnly
 *     or not; a GET of any other page never sees it;
 *   - a POST the CSRF gate rejects still drops a saved body;
 *   - the purpose still works: a form POST that redirects refills the page
 *     it redirects to, once.
 *
 * Usage: php tests/post-replay-only-after-redirect.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Base\FOGPage;
use FOG\Base\FOGPageManager;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/** The session every child shares. */
const REPLAY_SESSION_ID = 't2522replayprobe';

// --- child mode: one request through FOGPageManager::render() --------------

if (isset($_GET['node']) && 'replayprobe' === $_GET['node']) {
    FogTestHarness::boot('post-replay-child');
    FogTestHarness::fakeDb();
    // FOGBase::_init() reads these through filter_input(INPUT_SERVER), which
    // php-cgi leaves empty, so they are set from $_SERVER as a server would.
    $reqMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $reqWith = (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $reqMethod);
    FogTestHarness::setStatic('FOGBase', 'httpreqwith', $reqWith);
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $reqMethod);
    FogTestHarness::setStatic(
        'FOGBase',
        'ajax',
        false !== stripos($reqWith, 'xmlhttprequest')
    );

    /**
     * The probe page. Its handlers end the way the real ones do.
     */
    class ReplayProbePage extends FOGPage
    {
        public $node = 'replayprobe';

        /**
         * FOGPage::__construct() builds menus against a live server. The
         * dispatcher only calls the handler, so the probe skips it.
         */
        public function __construct()
        {
        }

        /** Anchor for gridPost and downloadPost. */
        public function grid()
        {
        }

        /** An AJAX grid POST: answers JSON and exits, as jsonSend() does. */
        public function gridPost()
        {
            self::jsonSend(200, json_encode(['grid' => self::requestParam('vlan')]));
        }

        /** Anchor for downloadPost. */
        public function download()
        {
        }

        /** A native form POST that streams a file and exits (fogPostDownload). */
        public function downloadPost()
        {
            echo 'FILE';
            exit;
        }

        /** A GET export that reads its filter through requestParam(). */
        public function export()
        {
            echo 'VLAN=' . self::requestParam('vlan', 'none') . "\n";
        }

        /** A GET form that refills from the request. */
        public function form()
        {
            echo 'NAME=' . self::requestParam('name', 'none') . "\n";
        }

        /**
         * A form POST that fails validation and redirects back to the form.
         * 303, so the browser follows with a GET; the 308 default re-sends
         * the POST instead.
         */
        public function formPost()
        {
            self::redirect('?node=replayprobe&sub=form', 303);
        }
    }

    // One session for every child, as one browser would hold.
    ini_set('session.use_strict_mode', '0');
    session_save_path((string)getenv('T2522_SESSDIR'));
    session_id(REPLAY_SESSION_ID);
    session_start();
    $_SESSION[CSRF::SESSION_KEY] = (string)getenv('T2522_CSRF');

    // A signed-in user who holds every permission.
    $user = (new User())->set('id', 3)->set('name', 'admin');
    $GLOBALS['currentUser'] = $user;
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

    $GLOBALS['node'] = 'replayprobe';
    $GLOBALS['sub'] = (string)($_GET['sub'] ?? '');
    $GLOBALS['id'] = '';
    $manager = new FOGPageManager();
    $register = new \ReflectionMethod(FOGPageManager::class, '_register');
    $register->setAccessible(true);
    $register->invoke($manager, new ReplayProbePage());
    $manager->render();
    exit(0);
}

/**
 * Runs one request in a php-cgi child on the shared session.
 *
 * @param string $method 'GET' or 'POST'
 * @param string $query  the query string after node=replayprobe
 * @param array  $body   the form body of a POST
 * @param bool   $ajax   send X-Requested-With: XMLHttpRequest
 * @param string|null $token CSRF token to send; null sends the session's
 *                           own
 *
 * @return string the child's output, headers included
 */
function replayRequest(
    $method,
    $query,
    array $body = [],
    $ajax = false,
    $token = null
) {
    global $sessDir, $csrf, $cgiBin;
    $payload = http_build_query($body);
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'QUERY_STRING' => 'node=replayprobe&' . $query,
        'HTTP_X_CSRF_TOKEN' => $token ?? $csrf,
        'T2522_SESSDIR' => $sessDir,
        'T2522_CSRF' => $csrf,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    if ('POST' === $method) {
        $env['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $env['CONTENT_LENGTH'] = (string)strlen($payload);
    }
    if ($ajax) {
        $env['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'proar-err-');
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

/**
 * Starts each case from an empty session.
 *
 * @return void
 */
function replayFreshSession()
{
    global $sessDir;
    @unlink($sessDir . '/sess_' . REPLAY_SESSION_ID);
}

FogTestHarness::boot('post-replay-only-after-redirect');
$t = new FogChecks();

// Looked up once; every replayRequest() child runs this binary.
$cgiBin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if ('' === $cgiBin) {
    FogTestHarness::failIfCiLacksCgi('the request cases did not run');
    $t->skip("no php-cgi binary");
}

// A unique name from tempnam(), turned into a directory, so two runs at once
// never share a session store.
$sessDir = tempnam(sys_get_temp_dir(), 'fog-post-replay-sess-');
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

// --- 1. An AJAX POST that exits, then a GET export -------------------------

replayFreshSession();
$out = replayRequest('POST', 'sub=grid', ['vlan' => '10'], true);
$t->check(
    'the AJAX grid POST reached its handler',
    false !== strpos($out, '{"grid":"10"}')
);
$out = replayRequest('GET', 'sub=export&vlan=30');
$t->check(
    'a GET export after an AJAX POST reads its own vlan, not the POST\'s',
    false !== strpos($out, 'VLAN=30')
);
replayFreshSession();
replayRequest('POST', 'sub=grid', ['vlan' => '10'], true);
$out = replayRequest('GET', 'sub=export');
$t->check(
    'a GET export after an AJAX POST sees no vlan at all',
    false !== strpos($out, 'VLAN=none')
);

// --- 2. A form POST that exits without a redirect --------------------------

replayFreshSession();
$out = replayRequest('POST', 'sub=download', ['vlan' => '10']);
$t->check('the download POST reached its handler', false !== strpos($out, 'FILE'));
$out = replayRequest('GET', 'sub=export&vlan=30');
$t->check(
    'a GET export after a download POST reads its own vlan',
    false !== strpos($out, 'VLAN=30')
);

// --- 3. The purpose: a form POST that redirects refills its form, once -----

replayFreshSession();
$out = replayRequest('POST', 'sub=form', ['name' => 'bad name']);
$t->check(
    'the form POST redirects to the form',
    1 === preg_match('/^Location: \?node=replayprobe&sub=form/mi', $out)
);
$out = replayRequest('GET', 'sub=form');
$t->check(
    'the page the redirect names refills from the POST',
    false !== strpos($out, 'NAME=bad name')
);
$out = replayRequest('GET', 'sub=form');
$t->check(
    'the refill happens once; the next GET does not see it',
    false !== strpos($out, 'NAME=none')
);

// --- 4. A saved body that no GET took does not outlive the next POST -------

replayFreshSession();
replayRequest('POST', 'sub=form', ['name' => 'bad name']);
replayRequest('POST', 'sub=grid', ['vlan' => '10'], true);
$out = replayRequest('GET', 'sub=form');
$t->check(
    'a later POST drops a saved body that no GET replayed',
    false !== strpos($out, 'NAME=none')
);

// --- 5. An AJAX POST that redirects saves nothing --------------------------

replayFreshSession();
$out = replayRequest('POST', 'sub=form', ['name' => 'bad name'], true);
$t->check(
    'the AJAX POST reached the redirecting handler',
    1 === preg_match('/^Location: \?node=replayprobe&sub=form/mi', $out)
);
$out = replayRequest('GET', 'sub=form');
$t->check(
    'a GET after an AJAX POST that redirected sees no saved body',
    false !== strpos($out, 'NAME=none')
);

// --- 6. A saved body reaches only the page the redirect named ---------------

replayFreshSession();
replayRequest('POST', 'sub=form', ['name' => 'bad name', 'vlan' => '10']);
$out = replayRequest('GET', 'sub=export');
$t->check(
    'a GET of another page (a poll from another tab) sees no saved body',
    false !== strpos($out, 'VLAN=none')
);
$out = replayRequest('GET', 'sub=form&contentOnly=1');
$t->check(
    'the named page still refills after that GET, contentOnly or not',
    false !== strpos($out, 'NAME=bad name')
);

// --- 7. A POST the CSRF gate rejects still drops a saved body ---------------

replayFreshSession();
replayRequest('POST', 'sub=form', ['name' => 'bad name']);
$out = replayRequest('POST', 'sub=grid', ['vlan' => '10'], true, 'wrong-token');
$t->check(
    'the POST with a wrong CSRF token never reached its handler',
    false === strpos($out, '{"grid":"10"}')
);
$out = replayRequest('GET', 'sub=form');
$t->check(
    'a GET after a rejected POST sees no saved body',
    false !== strpos($out, 'NAME=none')
);

$t->finish();
