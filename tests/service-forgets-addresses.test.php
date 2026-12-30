<?php
/**
 * Each pass of a service looks up the names of the storage nodes again (#3128).
 *
 * NetworkScopes::addressesByNode() keeps an answer, also "no address". A web
 * request ends soon. A service lives for weeks, so FOGService::run() forgets
 * the answers before each pass. Runs the real loop. Needs no database.
 *
 * Usage: php tests/service-forgets-addresses.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('service-forgets-addresses');
FogTestHarness::fakeDb();

use FOG\Net\NetworkScopes;
use FOG\Service\FOGService;

final class ForgetProbe extends FOGService
{
    /** @var array<int, string[][]> the two answers of each pass */
    public $answers = [];

    public function __construct()
    {
    }
    public function getBanner()
    {
    }
    public function waitInterfaceReady()
    {
    }
    public function waitDbReady()
    {
    }
    public function serviceStart()
    {
    }
    protected function releaseDbWhileIdle()
    {
    }
    protected function scheduleNextRun()
    {
        return self::niceDate('-1 minute');
    }
    public function serviceRun()
    {
        $pass = count($this->answers);
        $look = static function (string $address): array {
            return NetworkScopes::addressesByNode([['address' => 'node.invalid']], static function () use ($address): array {
                return '' === $address ? [] : [$address];
            })[0];
        };
        // The name fails in the first pass, and gets an address, then another.
        $this->answers[] = [$look(['', '192.0.2.1', '192.0.2.2'][$pass]), $look('192.0.2.9')];
        if (2 === $pass) {
            throw new \LogicException('three passes');
        }
    }
}

$probe = new ForgetProbe();
try {
    $probe->run();
} catch (\LogicException $end) {
}
$want = [[[], []], [['192.0.2.1'], ['192.0.2.1']], [['192.0.2.2'], ['192.0.2.2']]];
$t = new FogChecks();
$t->check('each pass looks up the names again, and once: ' . json_encode($probe->answers), $want === $probe->answers);
$t->finish();
