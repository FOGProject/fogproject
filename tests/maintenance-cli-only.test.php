<?php
/**
 * GH-2529: nothing in packages/web/maintenance/ is a web endpoint.
 *
 * The installer-only scripts used to be web pages behind a same-machine check.
 * A local user, or a reverse proxy on the same box, passed that check. Now:
 *
 *   - check_node_exists.php, create_update_node.php and main_node_key.php
 *     refuse every SAPI but the command line, and do it before anything loads;
 *   - backup_db.php (an unauthenticated dump of the whole database) is gone,
 *     and nothing still lists it;
 *   - installfog.sh no longer removes maintenance/ at the end of an install,
 *     so a finished install can still register a node and a re-run still
 *     finds the scripts;
 *   - every web server block for maintenance/ denies everyone. nginx answers
 *     404 and hands nothing to PHP, Apache says "Require all denied".
 *
 * The refusal is run, not grepped: each REAL script is requested from php's
 * built-in web server (PHP_SAPI is "cli-server") and must answer 404 with an
 * empty body. Run where it stands, a script that skipped the guard would try
 * to boot FOG and could not answer 404 with nothing.
 *
 * Usage: php tests/maintenance-cli-only.test.php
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

$root = dirname(__DIR__);
$web = "$root/packages/web";
$results = [];
/**
 * Prints one result and returns it.
 *
 * @param string $label What the assertion proves.
 * @param bool   $cond  Whether it held.
 *
 * @return bool
 */
function check($label, $cond)
{
    echo ($cond ? '  ok    ' : '  FAIL  '), $label, "\n";
    return $cond;
}
/**
 * The lines of a file with the comment lines dropped.
 *
 * @param string $path The file.
 *
 * @return string[]
 */
function codeLines($path)
{
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    return false === $lines ? [] : array_values(array_filter($lines, function ($l) {
        return 1 !== preg_match('/^\s*#/', $l);
    }));
}

// 1. The scripts refuse a web SAPI.
// A free port from the kernel: bind to port 0, read the port, close it.
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (false === $probe) {
    fwrite(STDERR, "FAIL  cannot find a free port: $errstr\n");
    exit(1);
}
$port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
fclose($probe);
$server = proc_open(
    sprintf(
        'exec %s -S 127.0.0.1:%d -t %s',
        escapeshellarg(PHP_BINARY),
        $port,
        escapeshellarg($web)
    ),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $sp
);
foreach (['check_node_exists.php', 'create_update_node.php', 'main_node_key.php'] as $script) {
    $answer = false;
    $headers = [];
    for ($i = 0; $i < 50 && false === $answer; $i++) {
        usleep(100000);
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'ignore_errors' => true,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => 'listGroups&fogverified&ip=127.0.0.1',
            'timeout' => 2,
        ]]);
        // fopen, not file_get_contents: the response headers come from the
        // stream's own metadata, not from the magic $http_response_header.
        $fp = @fopen("http://127.0.0.1:$port/maintenance/$script", 'r', false, $ctx);
        if (false !== $fp) {
            $answer = (string) stream_get_contents($fp);
            $meta = stream_get_meta_data($fp);
            $headers = (array) ($meta['wrapper_data'] ?? []);
            fclose($fp);
        }
    }
    if (false === $answer) {
        fwrite(STDERR, "FAIL  the php -S server on port $port never answered\n");
        proc_terminate($server);
        exit(1);
    }
    $statusLine = $headers[0] ?? '?';
    $results[] = check("$script answers a web request 404 (got $statusLine)", false !== strpos($statusLine, ' 404'));
    $results[] = check("$script answers a web request with an empty body", '' === $answer);

    // The guard has to come before the boot, or a web request does the work
    // first and refuses after.
    $code = (string) file_get_contents("$web/maintenance/$script");
    $guard = strpos($code, "PHP_SAPI !== 'cli'");
    $boot = strpos($code, 'commons/base.inc.php');
    $results[] = check(
        "$script refuses a non-CLI SAPI before it loads the application",
        false !== $guard && false !== $boot && $guard < $boot
    );
    $results[] = check(
        "$script loads the application by __DIR__, not by the working directory",
        1 === preg_match("#require __DIR__ \. '/\.\./commons/base\.inc\.php';#", $code)
    );
    // Comments dropped: the scripts' own prose names what they no longer do.
    $bare = '';
    foreach (token_get_all($code) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $bare .= is_array($token) ? $token[1] : $token;
    }
    $results[] = check(
        "$script does not read the web request or the same-machine addresses",
        1 !== preg_match('/\$_POST|\$_SERVER|REMOTE_ADDR|SERVER_ADDR|fogverified|base64_decode/', $bare)
    );
}
proc_terminate($server);
proc_close($server);

// 2. backup_db.php is gone, and nothing still names it as a web page.
$results[] = check('maintenance/backup_db.php is gone', !file_exists("$web/maintenance/backup_db.php"));
$dm = (string) file_get_contents("$web/src/Db/DatabaseManager.php");
$results[] = check(
    "the stale-schema allowlist no longer names backup_db.php",
    1 !== preg_match("/'backup_db\.php'/", $dm)
);
$fn = implode("\n", codeLines("$root/lib/common/functions.sh"));
$results[] = check(
    'the installer does not fetch backup_db.php',
    false === strpos($fn, 'backup_db.php')
);

// 3. installfog.sh leaves maintenance/ in place.
$inst = implode("\n", codeLines("$root/bin/installfog.sh"));
$results[] = check(
    'installfog.sh does not remove maintenance/',
    1 !== preg_match('#rm\s+-[a-zA-Z]*\s+[^\n]*maintenance#', $inst)
);

// 4. Every web server block for maintenance/ denies everyone.
$lines = codeLines("$root/lib/common/functions.sh");
$nginx = 0;
$apache = 0;
$badBlocks = [];
foreach ($lines as $i => $line) {
    if (false !== strpos($line, 'location ~ ^${webrootre}maintenance/')) {
        $nginx++;
        $block = implode("\n", array_slice($lines, $i, 4));
        $closed = strpos($block, 'echo "    }"');
        $inside = false === $closed ? $block : substr($block, 0, $closed);
        if (false === strpos($inside, 'return 404;')
            || 1 === preg_match('/allow|fastcgi|emitNginxPhpBody|deny all/', $inside)
        ) {
            $badBlocks[] = "nginx block at line " . ($i + 1);
        }
    }
    if (false !== strpos($line, '<LocationMatch \"^${webrootre}maintenance/\">')) {
        $apache++;
        if (false === strpos($lines[$i + 1] ?? '', 'Require all denied')) {
            $badBlocks[] = "apache block at line " . ($i + 1);
        }
    }
}
$results[] = check("the nginx maintenance/ blocks exist ($nginx)", $nginx >= 1);
$results[] = check("the Apache maintenance/ blocks exist ($apache)", $apache >= 1);
$results[] = check(
    'every maintenance/ block denies everyone and hands nothing to PHP'
    . ($badBlocks ? ' -- ' . implode(', ', $badBlocks) : ''),
    [] === $badBlocks
);
$results[] = check(
    'no maintenance/ block still allows the machine itself (Require local, allow)',
    false === strpos(implode("\n", $lines), 'Require local')
);

$failed = count(array_filter($results, function ($r) {
    return !$r;
}));
printf("\n%d passed, %d failed\n", count($results) - $failed, $failed);
exit($failed > 0 ? 1 : 0);
