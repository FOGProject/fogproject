<?php
/**
 * The kernel and init download handlers check the method and CSRF (#3904).
 *
 * THE RISK. kernelfetch() and initrdfetch() write files: `dl` writes the
 * temporary file and `tftp` replaces the boot file. Neither name ends in Post
 * or Ajax, so FOGPageManager::render() ran no CSRF check for them. A page on
 * another site could finish a download that the user had started.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() with the real
 * permission and CSRF gates, in a php-cgi child per case. The request has no
 * node, as the Kernels & Inits scripts send it. The session holds a started
 * download. The HTTP client and the SSH connection are doubles that record
 * each call.
 *
 *  - GET: 405. POST with no token or a wrong token: 403. Each one leaves the
 *    temporary file, the session, the HTTP client and the SSH connection
 *    untouched.
 *  - POST with the token in X-CSRF-Token, as bootstrap-csrf.js sends it:
 *    `dl` writes the temporary file, `tftp` installs it.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/boot-file-fetch-needs-csrf.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const BFF_USER = 31;
const BFF_TOKEN = 'bff-token';
const BFF_SENTINEL = 'not touched';

/**
 * Stands in for the HTTP client: answers 200 with a kernel-shaped file.
 */
class BffUrlClient
{
    /** @var int how many downloads were asked for */
    public $calls = 0;

    /**
     * Writes the file and reports status 200, as FOGURLRequests does.
     *
     * @return void
     */
    public function process($url, $method, $data, $json, $auth, $callback, $file)
    {
        $this->calls++;
        fwrite($file, 'MZ' . str_repeat("\0", 1048576));
        fflush($file);
        $callback('', 200);
    }
}

/**
 * Stands in for the SSH connection: records each call.
 */
class BffSsh
{
    /** @var array[] each call: name, then its arguments */
    public $calls = [];

    /** @var string|null */
    public $username;

    /** @var string|null */
    public $password;

    /** @var string|null */
    public $host;

    /**
     * Records a call. exec and fetch_stream answer an empty stream.
     *
     * @param string $name the method
     * @param array  $args its arguments
     *
     * @return resource|bool
     */
    public function __call($name, $args)
    {
        $this->calls[] = array_merge([$name], array_filter($args, 'is_scalar'));
        if (in_array($name, ['exec', 'fetch_stream'], true)) {
            return fopen('php://temp', 'r+');
        }
        return true;
    }
}

/**
 * Child: one request, `<role>`. The message comes in the POST body.
 *
 * @param string $role kernel or initrd
 *
 * @return void
 */
function bffChild($role)
{
    if (!defined('SSH2_STREAM_STDERR')) {
        define('SSH2_STREAM_STDERR', 1);
    }
    FogTestHarness::boot('boot-file-fetch-child');
    FogTestHarness::fakeDb();
    $isPost = 'POST' === $_SERVER['REQUEST_METHOD'];
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $_SERVER['REQUEST_METHOD']);
    FogTestHarness::setStatic('FOGBase', 'post', $isPost);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new \FOG\Items\User())->set('id', BFF_USER)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [BFF_USER => ['settings.edit']]);
    $http = new BffUrlClient();
    $ssh = new BffSsh();
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $http);
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);

    $tmp = tempnam(sys_get_temp_dir(), 'bff-');
    if ('1' === getenv('BFF_FRESH')) {
        // A download that has not run yet: _downloadBootFile() refuses to
        // replace a finished one.
        unlink($tmp);
    } else {
        file_put_contents($tmp, BFF_SENTINEL);
    }
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = BFF_TOKEN;
    $_SESSION['kernel' === $role ? 'allow_ajax_kdl' : 'allow_ajax_idl'] = true;
    $_SESSION["dest-$role-file"] = 'bffboot';
    $_SESSION["tmp-$role-file"] = $tmp;
    $_SESSION["dl-$role-file"] = 'https://github.com/FOGProject/fos/releases/download/1/x';

    unset($GLOBALS['node'], $GLOBALS['id']);
    $GLOBALS['sub'] = $role . 'fetch';
    ob_start();
    register_shutdown_function(function () use ($tmp, $role, $http, $ssh) {
        $body = (string)ob_get_clean();
        clearstatcache();
        $size = file_exists($tmp) ? filesize($tmp) : -1;
        $same = $size === strlen(BFF_SENTINEL) && BFF_SENTINEL === file_get_contents($tmp);
        @unlink($tmp);
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($body, 0, 200),
            'http' => $http->calls,
            'ssh' => array_values(array_filter($ssh->calls, function ($call) {
                return 'exec' !== $call[0];
            })),
            'size' => $size,
            'same' => $same,
            'session' => isset($_SESSION["dest-$role-file"]),
            'tmp' => $tmp,
        ]) . "\n";
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if (isset($_GET['case'])) {
    bffChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one request under php-cgi.
 *
 * @param string      $role   kernel or initrd
 * @param string      $method the request method
 * @param string      $msg    dl or tftp
 * @param string|null $token  the X-CSRF-Token header, or null for none
 * @param bool        $fresh  true when the download has not run yet
 *
 * @return array what the child reported; code 0 when it did not report
 */
function bffRun($role, $method, $msg, $token, $fresh = false)
{
    $env = [
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'BFF_FRESH' => $fresh ? '1' : '0',
    ];
    if (null !== $token) {
        $env['HTTP_X_CSRF_TOKEN'] = $token;
    }
    $r = problemCgi(__FILE__, $role, $env, "msg=$msg&buildroot=1&tag_name=2");
    if (1 === preg_match('/^MARKER (.*)$/m', $r['body'], $m)) {
        return (array)json_decode($m[1], true);
    }
    return ['code' => 0, 'body' => 'NO MARKER: ' . $r['raw'] . $r['log']];
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the boot file fetch cases did not run');
    $t->skip('no php-cgi binary; the boot file fetch cases cannot be driven');
}

foreach (['kernel', 'initrd'] as $role) {
    foreach (['dl', 'tftp'] as $msg) {
        foreach ([
            ['GET', BFF_TOKEN, 405, 'a GET'],
            ['POST', null, 403, 'a POST with no token'],
            ['POST', 'wrong', 403, 'a POST with a wrong token'],
        ] as list($method, $token, $code, $label)) {
            $r = bffRun($role, $method, $msg, $token);
            $t->check(
                "{$role}fetch $msg, $label: $code and nothing written (" . json_encode($r) . ')',
                $code === ($r['code'] ?? 0)
                    && 0 === ($r['http'] ?? null)
                    && [] === ($r['ssh'] ?? null)
                    && true === ($r['same'] ?? null)
                    && true === ($r['session'] ?? null)
            );
        }
    }

    $r = bffRun($role, 'POST', 'dl', BFF_TOKEN, true);
    $t->check(
        "{$role}fetch dl with the token: downloads to the temporary file (" . json_encode($r) . ')',
        200 === ($r['code'] ?? 0) && 1 === ($r['http'] ?? null) && 1048578 === ($r['size'] ?? null)
    );

    $r = bffRun($role, 'POST', 'tftp', BFF_TOKEN);
    $puts = array_values(array_filter((array)($r['ssh'] ?? []), function ($call) {
        return 'put' === $call[0];
    }));
    $t->check(
        "{$role}fetch tftp with the token: installs the file (" . json_encode($r) . ')',
        200 === ($r['code'] ?? 0)
            && 1 === count($puts)
            && $r['tmp'] === $puts[0][1]
            && 'bffboot' === basename((string)$puts[0][2])
            && false === $r['session']
    );
}

$t->finish();
