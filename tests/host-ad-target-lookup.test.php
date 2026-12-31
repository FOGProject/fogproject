<?php
/**
 * "Inspect target candidate" on the Active Directory tab of a host says why
 * the lookup gave no answer (#4504). An error of our own has a code and is
 * shown. Any other error goes to the log, and the page keeps the general text.
 *
 * DB-free, with no directory server. Usage: php tests/host-ad-target-lookup.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\DirectoryRejoin;
use FOG\Items\Host;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('host-ad-target-lookup');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$host = (new Host())->set('id', 17)->set('name', 'PC17')->set('ADDomain', 'corp.example');
$draw = new \ReflectionMethod(HostManagement::class, 'rejoinCandidateHtml');
$draw->setAccessible(true);
$page = (new \ReflectionClass(HostManagement::class))->newInstanceWithoutConstructor();
$html = static function (array $candidate) use ($draw, $page) {
    return (string)$draw->invoke($page, $candidate);
};
$with = static function (string $value) use ($host) {
    $cache = [];
    foreach (['LDAP_URI' => $value, 'BIND_DN' => '', 'BIND_PASSWORD' => '', 'CA_CERT' => '', 'BASE_DN' => ''] as $key => $set) {
        $cache['FOG_DIRECTORY_' . $key] = ['value' => $set, 'ts' => microtime(true)];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    return DirectoryRejoin::targetCandidate($host);
};

$found = [];
$log = FogTestHarness::errorLogOf(static function () use (&$found, $with) {
    $found = $with('not a directory server');
});
$t->check('an address that is not valid: the answer has the code: ' . json_encode($found), ['status' => 'unavailable', 'reason' => 'rejoin_directory_unconfigured'] === $found);
$t->check('the page says so', false !== strpos($html($found), 'Target lookup is unavailable. The directory server address is not valid.'));
$t->check('and nothing is logged: ' . json_encode($log), [] === $log);

$t->check('no server set: the page says so', false !== strpos($html(['status' => 'unconfigured']), 'The directory server is not set in FOG Configuration.'));
$general = '<p>Target lookup is unavailable. The log of the FOG server has the cause.</p>';
foreach (DirectoryRejoin::LOOKUP_REASONS as $code) {
    $out = $html(['status' => 'unavailable', 'reason' => $code]);
    $t->check("$code has its own sentence", false === strpos($out, $code) && $general !== $out);
}
$t->check('a code with no sentence is not shown', $general === $html(['status' => 'unavailable', 'reason' => 'directory_other_code']));
$t->check('no reason: the page names the log', $general === $html(['status' => 'unavailable']));

// A fault: the host has a short domain, so the lookup reads the database.
$db->pdo = new class extends FogFakePdo {
    public function prepare($sql)
    {
        throw new \PDOException('the server has gone away');
    }
};
$host->set('ADDomain', 'CORP');
$log = FogTestHarness::errorLogOf(static function () use (&$found, $with) {
    $found = $with('ldaps://dc1.corp.example');
});
$t->check('a fault: the answer has no reason: ' . json_encode($found), ['status' => 'unavailable'] === $found);
$t->check('and it is logged, with the host: ' . json_encode($log), 1 === count(preg_grep('/^directory target lookup failed for host 17: .*gone away/', $log)));

// A code of our own that the page has no sentence for: only the log has it.
$db->pdo = new class extends FogFakePdo {
    public function inTransaction()
    {
        return true;
    }
};
$host->set('ADDomain', 'corp.example');
$log = FogTestHarness::errorLogOf(static function () use (&$found, $with) {
    $found = $with('ldaps://dc1.corp.example');
});
$t->check('another code: the answer has no reason: ' . json_encode($found), ['status' => 'unavailable'] === $found);
$t->check('and the log has the code: ' . json_encode($log), ['directory target lookup failed for host 17: directory_ldap_inside_transaction'] === $log);

$t->finish();
