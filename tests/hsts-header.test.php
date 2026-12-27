<?php
/**
 * Every sender of Strict-Transport-Security sends it over HTTPS only, with a
 * value that a browser can read (RFC 6797 sections 6.1 and 7.2).
 *
 * The value `"max-age=15768000"`, quotes included, is one unknown directive
 * and no max-age, so a browser ignores the whole header. FOGBase::redirect()
 * sent that, over plain HTTP too.
 *
 *  1. redirect() and commons/base.inc.php, run under php-cgi.
 *  2. Every PHP sender in the source: no quotes, the same max-age, and inside
 *     a test of HTTPS.
 *  3. The installer's vhost lines: no quotes, and only with the redirect to
 *     HTTPS. tests/vhost-netboot-exclusion.test.sh pins the server block.
 *
 * Usage: php tests/hsts-header.test.php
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
require_once __DIR__ . '/lib/problem-cgi.php';

$web = dirname(__DIR__) . '/packages/web';
$sender = (string)getenv('HSTS_CHILD');
if ('base' === $sender) {
    require $web . '/commons/base.inc.php';
    exit(0);
}
if ('redirect' === $sender) {
    FogTestHarness::boot('hsts-header');
    \FOG\Base\FOGBase::redirect('/fog/management/index.php');
    exit(0);
}

$t = new FogChecks();

// ---- 1. what is sent.
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the HSTS header was not tested');
    echo "SKIP the php-cgi leg: no php-cgi binary\n";
} else {
    $sent = static function ($sender, $https) {
        $env = [
            'HSTS_CHILD' => $sender, 'REDIRECT_STATUS' => '200', 'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_URI' => '/fog/management/index.php',
            'HTTP_HOST' => 'fog.example', 'REMOTE_ADDR' => '192.0.2.10', 'PATH' => (string)getenv('PATH'),
        ] + (null === $https ? [] : ['HTTPS' => $https]);
        $pipes = [];
        $proc = proc_open(
            [problemCgiBinary(), '-q', '-d', 'display_errors=0'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);

        return $out;
    };
    foreach (['redirect', 'base'] as $sender) {
        foreach ([[null, false], ['off', false], ['on', true]] as list($https, $wanted)) {
            $out = $sent($sender, $https);
            $n = preg_match_all('/^Strict-Transport-Security:[ ]*(.*?)\r?$/mi', $out, $m);
            $label = "$sender with HTTPS " . var_export($https, true);
            $t->check("$label ran", false !== stripos($out, 'X-Content-Type-Options: nosniff'));
            $t->check(
                "$label sends " . ($wanted ? 'max-age=31536000' : 'no HSTS') . ', got ' . json_encode($m[1]),
                $wanted ? ['max-age=31536000'] === $m[1] : 0 === $n
            );
        }
    }
}

// ---- 2. every PHP sender in the source.
$senders = 0;
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = substr($file->getPathname(), strlen($web) + 1);
    if ('php' !== $file->getExtension() || 0 === strpos($path, 'vendor/') || 0 === strpos($path, 'lib/plugins/')) {
        continue;
    }
    $lines = file($file->getPathname());
    foreach ($lines as $i => $line) {
        if (1 !== preg_match('/^\s*[^*\/#\s].*Strict-Transport-Security/i', $line)) {
            continue;
        }
        $senders++;
        $where = $path . ':' . ($i + 1);
        $t->check("$where sends max-age=31536000 with no quotes", 1 === preg_match('/\(\'Strict-Transport-Security: max-age=31536000\'\)/', $line));
        $t->check("$where is inside a test of HTTPS", 1 === preg_match('/^\s*if \(!empty\(\$_SERVER\[\'HTTPS\'\]\).*\'off\'/', $lines[$i - 1]));
    }
}
$t->check("the scan found the senders: $senders", $senders >= 2);

// ---- 3. the vhosts of the installer.
$lines = file(dirname(__DIR__) . '/lib/common/functions.sh');
$vhosts = 0;
foreach ($lines as $i => $line) {
    if (1 !== preg_match('/^\s*[^#\s].*Strict-Transport-Security/', $line)) {
        continue;
    }
    $vhosts++;
    $where = 'lib/common/functions.sh:' . ($i + 1);
    $t->check("$where has no quotes in the value", 1 === preg_match('/Strict-Transport-Security max-age=\d+;/', $line));
    $t->check("$where follows the redirect to HTTPS", false !== strpos($lines[$i - 1], '${WEB_https_redirect} == yes'));
}
$t->check("the scan found the vhost lines: $vhosts", $vhosts >= 2);

$t->finish();
