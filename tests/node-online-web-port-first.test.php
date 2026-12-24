<?php
/**
 * The online check of a storage node spares its SSH port (#3628).
 *
 * A port test opens a connection and closes it with no sign-in. OpenSSH 9.8
 * and later counts that against the FOG server, and refuses its address for a
 * time after enough of them. So the web port is tested first, the SSH port
 * only when the web port does not answer, and an answer is kept for 30 seconds,
 * in a page and in a service. "Online" still means that either port is open.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <mastacontrola@users.noreply.github.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\StorageNode;
use FOG\Net\FOGURLRequests;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('online-web-first');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Answers for the open ports it is given, and records each port test.
 */
class NowProbe extends FOGURLRequests
{
    private $_open;
    private $_tested = [];

    public function __construct(array $open)
    {
        $this->_open = $open;
    }

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        $this->_tested[] = "$urls:$port";
        return [in_array("$urls:$port", $this->_open, true)];
    }

    public function close(): void
    {
        $this->_open = [];
    }

    public function tested(): array
    {
        return $this->_tested;
    }
}

/**
 * Starts a new request in which only these ports are open.
 *
 * @param array $open "<ip>:<port>" for each open port
 *
 * @return NowProbe
 */
function nowRequest(array $open)
{
    $probe = new NowProbe($open);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $probe);
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    return $probe;
}

/**
 * Whether a new object for a node reads as online.
 *
 * @phpstan-impure
 *
 * @param string $ip The node address.
 *
 * @return bool
 */
function nowOnline($ip)
{
    return (bool)(new StorageNode())->set('ip', $ip)->set('sshport', 2244)->get('online');
}

/**
 * Makes every kept answer older.
 *
 * @phpstan-impure
 *
 * @param int $seconds How much older; less than 0 for the future
 *
 * @return void
 */
function nowAge($seconds)
{
    $answers = FogTestHarness::getStatic('StorageNode', '_portAnswers');
    foreach ($answers as &$kept) {
        $kept[0] -= $seconds;
    }
    unset($kept);
    FogTestHarness::setStatic('StorageNode', '_portAnswers', $answers);
}

FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
$a = '192.0.2.1';
$b = '192.0.2.2';

$probe = nowRequest(["$a:443", "$a:2244"]);
$online = nowOnline($a);
$t->check('an open web port: online, and no SSH port test', $online && ["$a:443"] === $probe->tested());

$probe = nowRequest(["$a:2244"]);
$online = nowOnline($a);
$t->check(
    'only SSH open (a NAS): online, and SSH is tested after the web port',
    $online && ["$a:443", "$a:2244"] === $probe->tested()
);

$probe = nowRequest([]);
$online = nowOnline($a);
$t->check(
    'both ports closed: offline, after one test of each',
    !$online && ["$a:443", "$a:2244"] === $probe->tested()
);

FogTestHarness::setStatic('FOGBase', 'httpproto', 'http');
$probe = nowRequest(["$a:80", "$a:2244"]);
$online = nowOnline($a);
$t->check('a server on http tests port 80 first', $online && ["$a:80"] === $probe->tested());
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');

// A service runs for days, so an answer gets old.
$probe = nowRequest(["$a:443"]);
$before = nowOnline($a);
$probe->close();
$kept = nowOnline($a);
nowAge(30);
$after = nowOnline($a);
$t->check(
    'an old answer is not used: a node that goes down reads as offline',
    $before && $kept && !$after && ["$a:443", "$a:443", "$a:2244"] === $probe->tested()
);

$probe = nowRequest(["$a:443"]);
nowOnline($a);
nowAge(-60);
nowOnline($a);
$t->check('a clock that was set back: the port is tested again', ["$a:443", "$a:443"] === $probe->tested());

$probe = nowRequest(["$a:443"]);
$both = nowOnline($a) && nowOnline($a);
$t->check('two reads close together: one port test', $both && ["$a:443"] === $probe->tested());

$probe = nowRequest([]);
$either = nowOnline($a) || nowOnline($a);
$t->check(
    'two reads of an offline node close together: one test of each port',
    !$either && ["$a:443", "$a:2244"] === $probe->tested()
);

$probe = nowRequest(["$a:443"]);
$first = nowOnline($a);
$second = nowOnline($b);
$t->check(
    'the answer of one node is not used for another node',
    $first && !$second && ["$a:443", "$b:443", "$b:2244"] === $probe->tested()
);

$t->finish();
