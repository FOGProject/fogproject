<?php
/**
 * ImageIntegrity::isBeingDeployedTo(): which tasks hold the replicator off a
 * node (IMAGEVERIFYREPAIR, #2429).
 *
 * A client that has checked in reads the image within seconds, so the
 * replicator must not delete a file under it. A task that is checked in or in
 * progress counts. A queued task does not. This lifts the REAL method and
 * runs it on a fake Route and the real state numbers (TaskState: queued 1,
 * checked in 2, in progress 3). The fake Route answers a task only when its
 * state filter holds the task's state, and its image, node and type match.
 * The task query itself is the router's.
 *
 * Usage: php tests/image-integrity-deploying.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-integrity-deploying');

$method = FogTestHarness::liftMethod(
    dirname(__DIR__) . '/packages/web/src/Util/ImageIntegrity.php',
    'isBeingDeployedTo'
);
eval(
    "namespace FOGTest2;\n"
    . "class TaskType { public static function deployIDs() { return [1, 15, 17, 8]; } }\n"
    . "class TaskState {\n"
    . "    public static function getCheckedInState() { return 2; }\n"
    . "    public static function getProgressState() { return 3; }\n"
    . "}\n"
    . "class Route {\n"
    // image|node|type|state of each live task.
    . "    public static \$tasks = [];\n"
    . "    public static function getIds(\$class, \$where) {\n"
    . "        \$out = [];\n"
    . "        foreach (self::\$tasks as \$i => \$t) {\n"
    . "            if (\$t[0] == \$where['imageID'] && \$t[1] == \$where['storagenodeID']\n"
    . "                && in_array(\$t[2], \$where['typeID'], true)\n"
    . "                && in_array(\$t[3], \$where['stateID'], true)) { \$out[] = \$i; }\n"
    . "        }\n"
    . "        return \$out;\n"
    . "    }\n"
    . "}\n"
    . "class Probe {\n" . $method . "}\n"
);

$t = new FogChecks();
$probe = function ($tasks, $image = 7, $node = 2) {
    \FOGTest2\Route::$tasks = $tasks;
    return \FOGTest2\Probe::isBeingDeployedTo($image, $node);
};
$t->check('no task: false', false === $probe([]));
$t->check('a deploy in progress on the node: true', true === $probe([[7, 2, 1, 3]]));
$t->check('a deploy checked in on the node: true', true === $probe([[7, 2, 1, 2]]));
$t->check('a deploy queued on the node: false (it has read nothing yet)', false === $probe([[7, 2, 1, 1]]));
$t->check('a checked-in deploy on another node: false', false === $probe([[7, 3, 1, 2]]));
$t->check('a checked-in deploy of another image: false', false === $probe([[8, 2, 1, 2]]));
$t->check('a checked-in capture (type 2): false, it is not a deploy', false === $probe([[7, 2, 2, 2]]));

$t->finish();
