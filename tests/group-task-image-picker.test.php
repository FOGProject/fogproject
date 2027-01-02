<?php
/**
 * Group deploy and multicast tasking carry the image the admin picked (#2213).
 *
 * Group tasking used to take the LOWEST image id among the member hosts, and
 * the UI refused a group with mixed images. A deploy reads the image of its
 * TASK row, not the host's, so the admin can pick one image for every host and
 * the hosts keep their own assigned image. Pinned here, one fact each:
 *
 *  - Group::createImagePackage() takes $imageID and prefers it over the
 *    minId() lookup, and writes it on every unicast task row.
 *  - deployPost() refuses a missing image for a deploy or multicast, and the
 *    scheduled branch stores it.
 *  - TaskScheduler and Route::task() pass it on.
 *  - Nothing overwrites the host's own imageID during a multicast any more.
 *
 * Static: the source is read as text, as the other tests in this directory do.
 *
 * Usage: php tests/group-task-image-picker.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/route-source.php';

$root = dirname(__DIR__);
$src = $root . '/packages/web/src/';
$read = function ($path) use ($src) {
    return file_get_contents($src . $path);
};
$group = $read('Items/Group.php');
$page = $read('Pages/GroupManagement.php');
$sched = $read('Service/TaskScheduler.php');
$route = fogRouteSource();
$boot = $read('Boot/BootMenuBase.php');
$queue = $read('TaskHandling/TaskQueue.php');

$fails = [];

// The trailing parameter, after $family, defaulting to "no pick".
if (!preg_match(
    // The replace parameters (#2213), the storage group split (#2313) and
    // the speed split (#2391) may follow it.
    '#\$family = NodeAddress::FAMILY_AUTO,\s*\$imageID = 0\s*'
    . '(,\s*array \$replaceTaskIDs = \[\],\s*&\$leftOutHostIDs = null'
    . '(,\s*\$splitByStorageGroup = false'
    . '(,\s*\$speedSplit = \'keep\',\s*array \$slowHostIDs = \[\]'
    . '(,\s*\$firmwareFirst = false(,\s*\?int \$archiveGeneration = null(,\s*\?array \$onlyHostIDs = null,\s*\?callable \$guard = null,\s*\?int \$biosProfileRevisionID = null)?)?)?)?)?\s*)?\) \{#',
    $group
)) {
    $fails[] = 'Group::createImagePackage() has no trailing $imageID = 0 '
        . 'parameter after $family';
}

// The pick wins over the minId() lookup, which stays as the fallback.
if (!preg_match(
    '#if \(\$chosenImageID > 0\) \{\s*[^}]*?\$Image = new Image\('
    . '\$chosenImageID\);\s*\} else \{\s*\$find = \[\'id\' => \$hostids\];\s*'
    . '\$lowestImageID = self::minId\(#s',
    $group
) || !preg_match(
    // Deploys only: a capture writes INTO its image.
    '#\$chosenImageID = \$TaskType->isDeploy \? \(int\)\$imageID : 0;#',
    $group
)) {
    $fails[] = 'Group::createImagePackage() does not use the picked image '
        . 'over the minId() lookup';
}

// The unicast rows carry the pick, falling back to the host's own image.
if (!preg_match(
    '#\$imageMap = array_fill_keys\(\$hostids, \$chosenImageID\);\s*'
    . 'if \(\$chosenImageID < 1\) \{[^}]*\$imageMap\[\$Host->id\] = \(int\)\$Host->imageID;#',
    $group
) || !preg_match(
    '#\$row = \$rowImages\[\$imageMap\[\$hostIDs\[\$i\]\]\];\s*\$rowImageID = \$row\[\'imageID\'\];#',
    $group
)) {
    $fails[] = 'the unicast task rows do not carry the picked image';
}

// deployPost() takes the posted image and nothing else. With none posted it
// refuses: the image is the admin's choice, never guessed from the members.
if (!preg_match(
    '#if \(\$TaskType->isDeploy\(\)\) \{\s*\$imageID = \(int\)filter_input\('
    . 'INPUT_POST, \'image\'\);\s*(//[^\n]*\s*)*if \(\$imageID < 1\) \{\s*'
    . 'throw new \\\\Exception\(_\(\'Select an image to deploy\'\)\);#s',
    $page
)) {
    $fails[] = 'deployPost() does not refuse a deploy or multicast with no '
        . 'posted image';
}
if (preg_match(
    '#\$imageID = self::sharedMemberImageID\(#',
    $page
)) {
    $fails[] = 'deployPost() falls back to the shared member image again';
}

// The form preselects the same shared image.
if (!preg_match(
    '#\$defaultID = self::sharedMemberImageID\(\$hosts\) \?: \'\';#',
    $page
)) {
    $fails[] = 'the form does not preselect the shared member image';
}

// Only an imaging task type still needs a host with an image (a Wake-Up or
// an Inventory task needs none, #2755), and the same-image refusal is gone.
if (!preg_match(
    '#\} elseif \(\$TaskType->isImagingTask\(\)\) \{\s*\$imaged = 0;.*?'
    . 'No hosts are assigned an image#s',
    $page
) || false !== strpos($page, "_('All hosts must have the same image assigned')")) {
    $fails[] = 'the host-image refusal is not gated on isImagingTask(), '
        . 'or the same-image refusal is back';
}

// The instant call hands the pick over after $family.
if (!preg_match(
    '#\$cancelSnapins,\s*\$family,\s*\$imageID\s*'
    . '(,\s*\$replaceTaskIDs,\s*\$leftOutIDs(,\s*[^;]*?)?\s*)?\);#',
    $page
)) {
    $fails[] = 'deployPost() does not pass $imageID to createImagePackage()';
}

// The scheduled branch stores it, and NULL rather than 0 when nothing was
// picked: stImageID has a foreign key to images, and 0 is no image.
if (!preg_match(
    '#->set\(\'imageID\', \$imageID > 0 \? \$imageID : null\)#',
    $page
)) {
    $fails[] = 'the scheduled branch does not store the picked image';
}

// The form preselects an image only when every member has that one image.
// A member with no image must count as a different image: its NULL is kept
// as key 0. doMembersHaveUniformImages() asks SQL COUNT(DISTINCT), which
// skips NULL, so it must not decide this.
if (!preg_match(
    // The assignment is the whole loop body: no condition may skip a host.
    '#\$find = \[\'id\' => \$hosts, \'pending\' => \[\'\', 0\]\];\s*'
    . 'foreach \(Route::getList\(\'host\', \$find\) as \$host\) \{'
    . '\s*\$memberImages\[\(int\)\$host->imageID\] = true;\s*\}.*?'
    . '\$onlyImageID = \(int\)key\(\$memberImages\);\s*'
    . 'if \(1 !== count\(\$memberImages\) \|\| \$onlyImageID < 1\) \{\s*'
    . 'return 0;#s',
    $page
) || preg_match(
    '#if \(\$this->obj->doMembersHaveUniformImages\(\)\)#',
    $page
)) {
    $fails[] = 'the form can preselect an image when a member has no image';
}
// A disabled image is never preselected for a new task: buildSelectBox()
// keeps a selected item even when disabled, and the server refuses it.
if (!preg_match(
    '#Route::getList\(\s*\'image\',\s*\[\'id\' => \$onlyImageID, '
    . '\'isEnabled\' => 1\]\s*\);\s*return count\(\$enabled\) > 0 \? '
    . '\$onlyImageID : 0;#',
    $page
)) {
    $fails[] = 'the form can preselect a disabled image';
}

// The scheduler passes the stored pick on.
if (!preg_match(
    '#NodeAddress::FAMILY_AUTO,[^;]*?\(int\)\$Task->get\(\'imageID\'\)\s*\);#s',
    $sched
) || false === strpos($sched, 'use FOG\Items\NodeAddress;')) {
    $fails[] = 'TaskScheduler does not pass the scheduled task imageID';
}

// The API route passes the body's imageID on.
if (!preg_match(
    '#\$cancelSnapins,\s*NodeAddress::FAMILY_AUTO,[^;]*?'
    . '\(int\)\(\$task->imageID \?\? 0\)\s*,?\s*\];#s',
    $route
) || false === strpos($route, 'use FOG\Items\NodeAddress;')) {
    $fails[] = 'Route::task() does not pass the request imageID';
}

// No host image overwrite is left in the multicast boot paths.
if (preg_match('#self::\$Host->set\(\s*\'imageID\'#', $boot)) {
    $fails[] = 'BootMenuBase still overwrites the host imageID';
}
if (preg_match('#self::\$Host->set\(\s*\'imageID\'#', $queue)) {
    $fails[] = 'TaskQueue still overwrites the host imageID';
}
if (!preg_match('#\$Task->set\(\'imageID\', \$mcImgID\);#', $boot)) {
    $fails[] = 'reconcileMulticastImage() no longer sets the task image';
}

if ($fails) {
    foreach ($fails as $fail) {
        echo 'FAIL: ' . $fail . "\n";
    }
    exit(1);
}
echo "PASS: group tasking carries the picked image\n";
exit(0);
