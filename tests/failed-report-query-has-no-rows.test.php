<?php
/**
 * A report query that fails gives no rows.
 *
 * THE RISK. The database class answers a failed query with false, and
 * (array)false is [false]: one row. The Imaging report then showed one run of
 * one image on one host, and the Snapin report one run that succeeded.
 *
 * Usage: php tests/failed-report-query-has-no-rows.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('failed-report-query-has-no-rows');
$t = new FogChecks();

/**
 * Answers every query with the same result.
 */
class OneAnswerDb
{
    /** @var mixed what get() returns */
    public $answer = false;

    public function query()
    {
        return $this;
    }

    public function fetch()
    {
        return $this;
    }

    public function get()
    {
        return $this->answer;
    }
}

$db = new OneAnswerDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
$end = new \DateTimeImmutable('2026-12-28 12:00:00');
$start = $end->modify('-7 days');
$read = static function () use ($start, $end) {
    return FogTestHarness::callStatic('FOG\Audit\SnapinStats', 'readWindow', ['SELECT 1', $start, $end]);
};

$t->check('a failed query gives no rows', [] === $read());
$t->check(
    'the last runs of a snapin are none after a failed query',
    [] === \FOG\Audit\SnapinStats::recentRunsOfSnapin(1, $start, $end)
);
$db->answer = [];
$t->check('an empty result gives no rows', [] === $read());
$db->answer = [['a' => '1'], ['a' => '2']];
$t->check('rows come back as they are', $db->answer === $read());

$t->finish();
