<?php
/**
 * The host list answers when PHP has no sockets extension (#3416).
 *
 * Usage: php tests/ping-text-without-sockets.test.php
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
$t = new FogChecks();

$ping = dirname(__DIR__) . '/packages/web/src/Net/Ping.php';
// The PHP under test may have no gettext either, so _() is a stub.
$code = 'namespace FOG\Net; function _($s) { return $s; } abstract class Stub {} class_alias("FOG\Net\Stub", "FOG\Base\FOGBase");'
    . ' require ' . var_export($ping, true) . '; echo %s;';
$run = static function ($flags, $call) use ($code) {
    return trim((string)shell_exec(escapeshellarg(PHP_BINARY) . " $flags -r " . escapeshellarg(sprintf($code, $call)) . ' 2>&1'));
};
// A disabled function does not exist, the same as without the extension.
$without = $run('-d disable_functions=socket_strerror', 'Ping::errorText(110)');
$t->check("the text has the number, got $without", 'Error 110' === $without);
if (function_exists('socket_strerror')) {
    $t->check('with sockets it is the system text', socket_strerror(110) === $run('', 'Ping::errorText(110)'));
}
// Without php.ini, PHP has only its built-in extensions. A PHP that has
// sockets built in cannot run this check.
if ('0' === $run('-n', "(int)extension_loaded('sockets')")) {
    $alive = $run('-n', 'implode(",", array_map("intval", [Ping::isAlive(0), Ping::isAlive(111), Ping::isAlive(110), Ping::isAlive(null)]))');
    $t->check("a refused connection still means alive, got $alive", '1,1,0,0' === $alive);
}
$route = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/RouteRead.php');
$t->check('the host list uses it', false === strpos($route, 'socket_strerror(') && 2 === substr_count($route, 'Ping::errorText('));

$t->finish();
