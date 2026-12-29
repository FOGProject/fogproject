<?php
/**
 * The dashboard's bandwidth card on a server with no storage node on the
 * graph.
 *
 * The browser then has two empty lists, and jQuery posts neither of them, so
 * filter_input() returns null for both. testUrls() must answer 200 with two
 * empty lists. PHP on the command line has no request, so filter_input()
 * returns null here too.
 *
 * Usage: php tests/dashboard-testurls-without-nodes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\DashboardPage;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('dashboard-testurls-without-nodes');
FogTestHarness::fakeDb();

/**
 * The real page, with the answer kept and not sent.
 */
class DashNoNodesPage extends DashboardPage
{
    /** @var array [int status, string body] */
    public static $answer = [0, ''];

    protected static function jsonSend($code, $body)
    {
        self::$answer = [$code, $body];
        throw new DashNoNodesSent();
    }
}
/**
 * Stands in for the exit of the real jsonSend().
 */
class DashNoNodesSent extends \Exception
{
}

$t = new FogChecks();
$error = '';
try {
    (new \ReflectionClass(DashNoNodesPage::class))->newInstanceWithoutConstructor()->testUrls();
} catch (DashNoNodesSent $sent) {
    $error = '';
} catch (\Throwable $e) {
    $error = get_class($e) . ': ' . $e->getMessage();
}
$t->check("no storage node: no error [$error]", '' === $error);
$t->check(
    'no storage node: 200 and two empty lists [' . DashNoNodesPage::$answer[1] . ']',
    [200, '{"names":[],"urls":[]}'] === DashNoNodesPage::$answer
);
$t->finish();
