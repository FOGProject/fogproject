<?php
/**
 * Exercise the test harness in child processes so each case has its own exit.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

if (isset($argv[1])) {
    register_shutdown_function(
        static function (): void {
            echo "first cleanup ran\n";
        }
    );
    // A test that boots the harness and never builds FogChecks ends with
    // FogTestHarness::verdict().
    if (0 === strpos($argv[1], 'boot-')) {
        FogTestHarness::boot('test-completion');
        register_shutdown_function(
            static function (): void {
                echo "second cleanup ran\n";
            }
        );
        echo 'temp: ' . dirname(FOG_CACHE_DIR) . "\n";
        switch ($argv[1]) {
            case 'boot-pass':
                FogTestHarness::verdict(0);
            case 'boot-fail':
                FogTestHarness::verdict(1);
            case 'boot-exit-zero':
                exit(0);
            case 'boot-fall-through':
                return;
        }
    }
    $checks = new FogChecks();
    register_shutdown_function(
        static function (): void {
            echo "second cleanup ran\n";
        }
    );
    switch ($argv[1]) {
        case 'pass':
            $checks->check('passing assertion', true);
            $checks->finish();
            break;
        case 'assertion':
            $checks->check('failed assertion', false);
            $checks->finish();
            break;
        case 'skip':
            $checks->skip('fixture is unavailable');
            break;
        case 'failed-skip':
            $checks->check('failed assertion', false);
            $checks->skip('fixture is unavailable');
            break;
        case 'exit':
            exit;
        case 'exit-zero':
            exit(0);
        case 'exit-one':
            exit(1);
        case 'exception':
            throw new \RuntimeException('uncaught fixture exception');
        case 'fatal':
            eval('function fogCompletionFatal() {} function fogCompletionFatal() {}');
            break;
        case 'cleanup':
            FogTestHarness::boot('test-completion');
            echo 'temp: ' . dirname(FOG_CACHE_DIR) . "\n";
            exit(0);
        case 'fall-through':
            return;
    }
}

$checks = new FogChecks();
$premature = 'FAIL: ' . basename(__FILE__) . ' exited before FogChecks::finish()';
$bootPremature = 'FAIL: ' . basename(__FILE__) . ' exited before FogTestHarness::verdict()';
$cases = [
    'pass' => [0, 'ok  1 checks passed'],
    'assertion' => [1, 'failed assertion'],
    'skip' => [0, 'SKIP: fixture is unavailable'],
    'failed-skip' => [1, 'failed assertion'],
    'exit' => [1, $premature],
    'exit-zero' => [1, $premature],
    'exit-one' => [1, $premature],
    'exception' => [null, $premature, 'uncaught fixture exception'],
    'fatal' => [null, $premature, 'fogCompletionFatal()'],
    'cleanup' => [1, $premature],
    'fall-through' => [1, $premature],
    'boot-pass' => [0, 'temp: '],
    'boot-fail' => [1, 'temp: '],
    'boot-exit-zero' => [1, $bootPremature],
    'boot-fall-through' => [1, $bootPremature],
];
foreach ($cases as $case => $expected) {
    [$status, $message] = $expected;
    $stream = tmpfile();
    if (!$checks->check("$case: open temporary output file", is_resource($stream))) {
        continue;
    }
    $process = proc_open(
        [PHP_BINARY, __FILE__, $case],
        [1 => $stream, 2 => $stream],
        $pipes
    );
    if (!$checks->check("$case: start child process", is_resource($process))) {
        fclose($stream);
        continue;
    }
    $actualStatus = proc_close($process);
    // PHP 7.4 retains the engine's exit status on fatal errors.
    $checks->check(
        "$case: expected exit status",
        null === $status ? $actualStatus > 0 : $status === $actualStatus
    );
    rewind($stream);
    $output = (string)stream_get_contents($stream);
    fclose($stream);
    $checks->check("$case: reports $message", false !== strpos($output, $message));
    if (isset($expected[2])) {
        $checks->check("$case: PHP reports the error", false !== strpos($output, $expected[2]));
    }
    $checks->check("$case: first cleanup ran", false !== strpos($output, 'first cleanup ran'));
    $checks->check("$case: second cleanup ran", false !== strpos($output, 'second cleanup ran'));
    if ('cleanup' === $case || 0 === strpos($case, 'boot-')) {
        $checks->check(
            "$case: harness removed its temp directory",
            1 === preg_match('/^temp: (.+)$/m', $output, $match) && !is_dir($match[1])
        );
    }
}
$checks->finish();
