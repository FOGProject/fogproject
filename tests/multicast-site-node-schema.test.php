<?php
/**
 * The schema half of multicast from a site node (#2892 phase 1, slice S0).
 *
 * A multicast session can be sent by a site node, and one session can be
 * split from another. Both need a column on multicastSessions:
 *   msNodeID    the site node that sends the session (NULL: the group master)
 *   msParentID  the session this one was split from (NULL: an ordinary one)
 *
 * This test needs no database. It pins what must exist, in the files that
 * carry it: the named step, the model fields, the two constraints and the
 * manifest. tests/multicast-site-node-schema-db.test.php runs the step.
 *
 * Usage: php tests/multicast-site-node-schema.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The named step. The file is loaded as Schema loads it: inside a method, so
// `self` in a closure is not resolved until the callables run.
$named = file_get_contents($web . '/commons/schema-named.php');
$t->check(
    'the named step gh2892-multicast-site-node is in schema-named.php',
    1 === preg_match("/^\s*'id' => 'gh2892-multicast-site-node',\s*$/m", $named)
);
foreach (['msNodeID', 'msParentID', 'uq_multicastSessions_parent_node'] as $what) {
    $t->check("the step adds $what", false !== strpos($named, $what));
}
$t->check(
    'the step reads information_schema before each ALTER',
    substr_count($named, 'information_schema') >= 3
);

// The model fields.
$model = file_get_contents($web . '/src/Items/MulticastSession.php');
$t->check(
    'MulticastSession maps nodeID to msNodeID',
    1 === preg_match("/'nodeID' => 'msNodeID'/", $model)
);
$t->check(
    'MulticastSession maps parentID to msParentID',
    1 === preg_match("/'parentID' => 'msParentID'/", $model)
);

// The two constraints, both SET NULL.
$constraints = file_get_contents($web . '/commons/schema-constraints.php');
$t->check(
    'msNodeID references nfsGroupMembers.ngmID, ON DELETE SET NULL',
    1 === preg_match(
        "/'child' => 'multicastSessions', 'column' => 'msNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5/",
        $constraints
    )
);
$t->check(
    'msParentID references multicastSessions.msID, ON DELETE SET NULL',
    1 === preg_match(
        "/'child' => 'multicastSessions', 'column' => 'msParentID', 'parent' => 'multicastSessions', 'pcolumn' => 'msID', 'class' => 'config', 'action' => 'SET NULL', 'enabled' => true, 'group' => 5/",
        $constraints
    )
);

// The manifest a fresh install builds from.
$manifest = require $web . '/commons/schema-expected.php';
$ms = $manifest['tables']['multicastSessions'];
foreach (['msNodeID', 'msParentID'] as $col) {
    $t->check(
        "the manifest has $col, nullable with no default",
        'int(11) DEFAULT NULL' === ($ms['columns'][$col] ?? null)
        && false !== strpos($ms['create'], "`$col` int(11) DEFAULT NULL")
    );
}
$t->check(
    'the manifest has the unique key on (msParentID, msNodeID)',
    false !== strpos(
        $ms['create'],
        'UNIQUE KEY `uq_multicastSessions_parent_node` (`msParentID`,`msNodeID`)'
    )
);

$t->finish();
