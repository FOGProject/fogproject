<?php
/**
 * Every client module has the json() that FOGClient calls (#4284).
 *
 * FOGClient::__construct() calls json() for every request. ServiceModule had
 * only send(), so service/servicemodule-active.php ended in HTTP 500 for every
 * registered host.
 *
 * Run: php tests/client-modules-answer.test.php
 */

use FOG\Client\FOGClient;
use FOG\Client\ServiceModule;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('client-modules-answer');

/**
 * The module with a fixed result of send().
 */
class FogModuleAnswer extends ServiceModule
{
    /** @var string the answer, or the text of the exception when $fails */
    public $word = '';

    /** @var bool */
    public $fails = false;

    public function __construct()
    {
    }

    public function send()
    {
        if ($this->fails) {
            throw new \Exception($this->word);
        }
        $this->send = $this->word;
    }

    public function sent(): string
    {
        return (string)$this->send;
    }
}

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$modules = 0;
foreach ((array)glob($web . '/service/*.php') as $file) {
    preg_match_all('/^use (FOG\\\\Client\\\\\w+);$/m', (string)file_get_contents((string)$file), $found);
    foreach ($found[1] as $class) {
        if (!is_subclass_of($class, FOGClient::class)) {
            continue;
        }
        $modules++;
        $t->check(basename((string)$file) . ": $class has json()", method_exists($class, 'json'));
    }
}
$t->check("the service scripts use client modules ($modules)", $modules > 5);

foreach ([["#!ok\n", false, '#!ok'], ["#!nh\n", true, '#!nh'], ['#!um', true, '#!um']] as list($word, $fails, $want)) {
    $module = new FogModuleAnswer();
    $module->word = $word;
    $module->fails = $fails;
    $said = 'no exception';
    try {
        $module->json();
    } catch (\Exception $e) {
        $said = $e->getMessage();
    }
    $t->check("$want is the answer [$said]", $want === $said);
    // FOGClient prints this one when only newService is set.
    $t->check("$want is stored to send [" . $module->sent() . ']', $want === $module->sent());
}

$t->finish();
