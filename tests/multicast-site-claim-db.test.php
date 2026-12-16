<?php
/**
 * MulticastSession::claimSender() on a real database (#2892 phase 1, S1).
 *
 * One conditional UPDATE decides who sends a session. This runs it against
 * a real table, because the rule lives in the WHERE clause and a fake
 * database would only repeat the assumption:
 *  - of two nodes that ask for a session with no node, exactly one wins, and
 *    the winner may ask again (MariaDB reports 0 changed rows then, so the
 *    answer is the read-back, not the row count);
 *  - a session pinned to a site node (msNodeID) can be claimed by that node
 *    only;
 *  - a 0 in msSenderNode (the old "none") is free;
 *  - an unknown session, or node 0, is never claimed.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/multicast-site-claim-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast site claim: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('multicast-site-claim-db');
$pdo = namedDbOpen();

use FOG\Items\MulticastSession;

$t = new FogChecks();

$pdo->exec(
    'CREATE TABLE `multicastSessions` ('
    . '`msID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`msSenderNode` int(11) DEFAULT NULL, '
    . '`msNodeID` int(11) DEFAULT NULL, '
    . 'PRIMARY KEY (`msID`)) ENGINE=InnoDB'
);
// 1: free, no node. 2: pinned to node 7. 3: the old 0 sentinel. 4: held by 5.
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msSenderNode`, `msNodeID`) VALUES '
    . '(1, NULL, NULL), (2, NULL, 7), (3, 0, NULL), (4, 5, NULL)'
);
$owner = static function (int $id) use ($pdo) {
    $v = $pdo->query("SELECT msSenderNode FROM multicastSessions WHERE msID = $id")->fetchColumn();
    return null === $v ? null : (int)$v;
};

// Two nodes ask for session 1: the first wins, the second does not.
$t->check('node 5 claims a free session', true === MulticastSession::claimSender(1, 5));
$t->check('node 6 cannot claim it after node 5', false === MulticastSession::claimSender(1, 6));
$t->check('the row names node 5', 5 === $owner(1));
$t->check(
    'node 5 asks again and still holds it (no row changed)',
    true === MulticastSession::claimSender(1, 5)
);

// A pinned session belongs to its node alone.
$t->check('node 6 cannot claim a session pinned to node 7', false === MulticastSession::claimSender(2, 6));
$t->check('the pinned row is still free', null === $owner(2));
$t->check('node 7 claims its own session', true === MulticastSession::claimSender(2, 7));
$t->check('the row names node 7', 7 === $owner(2));

// The old 0 is free.
$t->check('a 0 in msSenderNode is free', true === MulticastSession::claimSender(3, 6) && 6 === $owner(3));

// A claim held by another node is not taken.
$t->check('node 6 cannot take session 4 from node 5', false === MulticastSession::claimSender(4, 6));
$t->check('session 4 still names node 5', 5 === $owner(4));

// Bad input.
$t->check('an unknown session is not claimed', false === MulticastSession::claimSender(99, 5));
$t->check('node 0 claims nothing', false === MulticastSession::claimSender(1, 0));

$t->finish();
