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
$code = 'namespace FOG\Net; abstract class Stub {} class_alias("FOG\Net\Stub", "FOG\Base\FOGBase");'
    . ' require ' . var_export($ping, true) . '; echo Ping::errorText(110);';
$run = static function ($flags) use ($code) {
    return trim((string)shell_exec(escapeshellarg(PHP_BINARY) . " $flags -r " . escapeshellarg($code) . ' 2>&1'));
};
// A disabled function does not exist, the same as without the extension.
$without = $run('-d disable_functions=socket_strerror');
$t->check("the text has the number, got $without", 'Error 110' === $without);
if (function_exists('socket_strerror')) {
    $t->check('with sockets it is the system text', socket_strerror(110) === $run(''));
}
$route = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Route.php');
$t->check('the host list uses it', false === strpos($route, 'socket_strerror(') && 2 === substr_count($route, 'Ping::errorText('));

$t->finish();
