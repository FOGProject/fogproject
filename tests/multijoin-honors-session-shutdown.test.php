<?php
/**
 * A host that joins a multicast session takes the session's Shutdown setting.
 *
 * Multicast Image stores the Session Shutdown box in msShutdown
 * (MulticastSession 'shutdown'). Nothing read it: IpxeBootMenu::multijoin()
 * took $shutdown only from the menu's extra arguments, so every joined host
 * rebooted after the deploy however the box was set (fogproject#2213, part 3).
 *
 * This pins that multijoin() ORs the session's flag into the $shutdown it
 * passes to createImagePackage(), and that it still honors shutdown=1 from
 * the extra arguments.
 *
 * Usage: php tests/multijoin-honors-session-shutdown.test.php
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

$src = file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php'
);
$fails = [];

// The body of multijoin(), up to the next method.
if (!preg_match(
    '#public function multijoin\(\$msid\)\s*\{(.*?)\n    /\*\*#s',
    $src,
    $m
)) {
    fwrite(STDERR, "FAIL: multijoin() not found\n");
    exit(1);
}
$body = $m[1];

if (!preg_match(
    '#\$shutdown = self::_wantsShutdown\(self::_extraArgs\(\)\)\s*'
    . '\|\| \(bool\)\$MultiSess->get\(\'shutdown\'\);#',
    $body
)) {
    $fails[] = 'multijoin() does not take the session\'s shutdown setting';
}

// The value must reach the task: $shutdown is createImagePackage()'s third
// argument.
if (!preg_match(
    '#->createImagePackage\(\s*\$tasktype,\s*\$MultiSess->get\(\'name\'\),'
    . '\s*\$shutdown,#',
    $body
)) {
    $fails[] = 'multijoin() does not pass $shutdown to createImagePackage()';
}

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "PASS: a joined host takes the session's shutdown setting\n";
exit(0);
