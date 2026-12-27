<?php
/**
 * A caller's own timeout ends with its request.
 *
 * One FOGURLRequests object serves every request of a process. process()
 * stored the caller's timeout in it and nothing put the setting back. So a
 * 3 second status check gave the next kernel or image download of the same
 * process 3 seconds too.
 *
 * Usage: php tests/url-requests-timeout-ends.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('url-requests-timeout-ends');
FogTestHarness::fakeDb();

use FOG\Net\FOGURLRequests;

$requests = new FOGURLRequests();
$class = new \ReflectionClass(FOGURLRequests::class);
$timeout = $class->getProperty('_timeout');
$timeout->setAccessible(true);

// The options of a request are read while it runs, from its own callback.
$seen = [];
$run = function ($own) use ($requests, $timeout, &$seen) {
    // Port 1 refuses at once, so nothing leaves the machine.
    $requests->process(
        'http://127.0.0.1:1/',
        'GET',
        null,
        false,
        false,
        function () use ($requests, $timeout, &$seen) {
            $seen[] = [$timeout->getValue($requests), $requests->options[CURLOPT_TIMEOUT] ?? null];
        },
        false,
        $own
    );
};
$setting = $timeout->getValue($requests);
$run(3);
$run(false);
$run(7);
$run(false);
$want = [[3, 3], [$setting, $setting], [7, 7], [$setting, $setting]];
$checks = new FogChecks();
$checks->check("the setting ($setting) is longer than the test's own timeouts", $setting > 7);
$checks->check(
    'timeouts of the four requests: ' . json_encode($seen)
    . ', wanted ' . json_encode($want),
    $seen === $want
);
$checks->finish();
