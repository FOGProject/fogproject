<?php
/**
 * Every X-XSS-Protection header FOG sends is `0` (#3216).
 *
 * `1; mode=block` turns on the legacy XSS auditor, which could be used to
 * detect and suppress page content. Modern browsers removed it. OWASP's
 * Secure Headers project recommends `0`.
 *
 * Usage: php tests/x-xss-protection-zero.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$root = dirname(__DIR__);
$found = 0;
foreach (['packages/web/commons', 'packages/web/src', 'packages/web/management', 'lib', 'bin'] as $dir) {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = (string)$file;
        if (!preg_match('/\.(php|sh|conf|inc)$/', $path) || false !== strpos($path, '/vendor/')) {
            continue;
        }
        foreach (file($path) as $n => $line) {
            if (false === stripos($line, 'X-XSS-Protection')) {
                continue;
            }
            if (0 === strpos(ltrim($line), '//') || 0 === strpos(ltrim($line), '*')) {
                continue;
            }
            $found++;
            $rel = substr($path, strlen($root) + 1) . ':' . ($n + 1);
            $t->check("$rel sends X-XSS-Protection: 0", 1 === preg_match('/X-XSS-Protection:\s*0[\'"]/i', $line));
        }
    }
}
$t->check("the scan finds the two senders (found $found)", $found >= 2);
$t->finish();
