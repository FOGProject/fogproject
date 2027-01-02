<?php

use FOG\Items\Image;
use FOG\Items\Task;
use FOG\TaskHandling\CaptureOSAdmission;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP capture OS admission DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('captureos');
$db->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
$token = str_repeat('c', 64);
$statement = $db->prepare(
    'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskReportTokenHash)'
    . " VALUES (?, ?, 1, 1, ?, 1, ?)"
);
$db->exec("INSERT INTO taskStates (tsID,tsName) VALUES (1,'Queued'),(2,'Checked In'),(3,'In-Progress'),(4,'Complete')");
$db->exec("INSERT INTO taskTypes (ttID,ttName,ttIcon,ttKernelArgs) VALUES (1,'Deploy','bug','type=down'),(2,'Capture','bug','type=up')");
$db->exec("INSERT INTO hosts (hostID,hostName) VALUES (1,'capture-host')");
$db->exec("INSERT INTO os (osID,osName,osFamily) VALUES (9,'Windows 10','windows'),(50,'Linux','linux')");
$db->exec("INSERT INTO imageTypes (imageTypeID,imageTypeName) VALUES (1,'Single Disk')");
$db->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imageDetectOS,imageOSID)"
    . " VALUES (1,'capture','capture',1,1,NULL),(2,'other-image','other',1,0,9)");
foreach ([1 => 2, 2 => 2, 3 => 1, 4 => 2, 5 => 2, 6 => 2, 7 => 2, 8 => 2] as $id => $type) {
    $statement->execute([$id, 'task-' . $id, $type, hash('sha256', $token)]);
}
$probe = [
    'schema_version' => 1, 'disk' => '/dev/vda', 'status' => 'detected', 'issues' => [],
    'candidates' => [[
        'name' => 'Debian GNU/Linux 12', 'family' => 'linux', 'distribution_id' => 'debian',
        'distribution' => 'Debian GNU/Linux', 'version' => '12'
    ]],
];
$image = new Image(1);
$task = new Task(1);
$json = json_encode($probe);
$t->check('wrong report token cannot set a choice',
    null === CaptureOSAdmission::authorize($task, $image, str_repeat('a', 64), '/dev/vda', '81', $json));
$t->check('an unrelated image cannot borrow the task',
    null === CaptureOSAdmission::authorize($task, new Image(2), $token, '/dev/vda', '81', $json));
$t->check('a deploy cannot set capture OS metadata',
    null === CaptureOSAdmission::authorize(new Task(3), $image, $token, '/dev/vda', '81', $json));
$unclear = json_encode(['status' => 'ambiguous'] + $probe);
$t->check('an automatic image cannot use an ambiguous probe',
    null === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', $unclear));
$t->check('a malformed report cannot establish an admission',
    null === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', '{"status":'));
$accepted = CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', $json);
$t->check('authorized capture gets its native OS ID', 50 === ($accepted['osID'] ?? null));
$t->check('the admission phase reuses the same receipt',
    $accepted === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', null));
$replayed = $probe;
$replayed['candidates'][0]['version'] = '13';
$t->check('a subsequent report cannot overwrite the original receipt',
    $accepted === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', json_encode($replayed)));
$t->check('a reused device path with a different disk sequence is refused',
    null === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '82', null));
$t->check('check-in has not changed the image OS',
    null === $db->query('SELECT imageOSID FROM images WHERE imageID = 1')->fetchColumn());
$menuTask = new Task(4);
$t->check('manual choice cannot precede a menu probe',
    null === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, false, true, 9));
$pending = CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', $unclear, false, true);
$t->check('a menu capture can offer manual choice for a valid unresolved result',
    0 === ($pending['osID'] ?? null) && true === ($pending['fallback'] ?? null)
    && null === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, true, true));
$t->check('manual fallback remains bound to the same disk and valid native ID',
    null === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '82', null, false, true, 9)
    && null === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, false, true, 999));
$chosen = CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, false, true, 9);
$t->check('a confirmed fallback choice is idempotent and cannot be changed',
    9 === ($chosen['osID'] ?? null)
    && $chosen === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, false, true, 9)
    && null === CaptureOSAdmission::authorize($menuTask, $image, $token, '/dev/vda', '81', null, false, true, 50));
$unique = CaptureOSAdmission::authorize(new Task(5), $image, $token, '/dev/vda', '81', $json, false, true);
$t->check('an unambiguous menu result cannot be overridden',
    50 === ($unique['osID'] ?? null)
    && null === CaptureOSAdmission::authorize(new Task(5), $image, $token, '/dev/vda', '81', null, false, true, 9));
$db->exec('UPDATE images SET imageOSID = 9 WHERE imageID = 1');
$preserved = CaptureOSAdmission::authorize(new Task(6), new Image(1), $token, '/dev/vda', '81', $json, false, true);
$t->check('a recapture keeps the already configured OS and records the mismatch',
    false === ($preserved['auto'] ?? null) && 9 === ($preserved['osID'] ?? null)
    && 50 === ($preserved['detected']['osID'] ?? null));
$webImage = new Image(1);
$webPreserved = CaptureOSAdmission::authorize(new Task(7), $webImage, $token, '/dev/vda', '81', $json);
$t->check('a previously detected web image retains its OS during recapture',
    9 === ($webPreserved['osID'] ?? null) && 50 === ($webPreserved['detected']['osID'] ?? null)
    && false === ($webPreserved['auto'] ?? null));
$t->check('an unresolved web probe still refuses a recapture with detection enabled',
    null === CaptureOSAdmission::authorize(new Task(8), $webImage, $token, '/dev/vda', '81', $unclear));
$db->exec('UPDATE images SET imageDetectOS = 0, imageOSID = 9 WHERE imageID = 1');
$t->check('an edit of the image does not stop an automatic capture that waits',
    $accepted === CaptureOSAdmission::authorize($task, $image, $token, '/dev/vda', '81', null));
$manual = CaptureOSAdmission::authorize(new Task(2), new Image(1), $token, '/dev/vda', '81', $json);
$t->check('a manual image keeps the configured OS', 9 === ($manual['osID'] ?? null));
$t->check('a manual image gets separate detection facts', 50 === ($manual['detected']['osID'] ?? null));
$db->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = 2');
$t->check('the report token of a completed task cannot be reused',
    null === CaptureOSAdmission::authorize(new Task(2), new Image(1), $token, '/dev/vda', '81', null));
// A computer that restarts in a capture gets a new report token.
$db->exec('UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = 1');
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskReportTokenHash)"
    . " VALUES (16, 'task-16', 1, 1, 2, 1, '" . hash('sha256', $token) . "')");
CaptureOSAdmission::authorize(new Task(16), new Image(1), $token, '/dev/vda', '81', $json);
CaptureOSAdmission::authorize(new Task(16), new Image(1), $token, '/dev/vda', '81', null, true);
$second = str_repeat('d', 64);
$db->exec("UPDATE tasks SET taskReportTokenHash = '" . hash('sha256', $second) . "' WHERE taskID = 16");
$t->check('the token of the earlier boot has no more right',
    null === CaptureOSAdmission::authorize(new Task(16), new Image(1), $token, '/dev/vda', '81', null));
$t->check('the next boot needs a report of its own',
    null === CaptureOSAdmission::authorize(new Task(16), new Image(1), $second, '/dev/vda', '9', null));
$again = CaptureOSAdmission::authorize(new Task(16), new Image(1), $second, '/dev/vda', '9', $json);
$t->check('a restarted computer can capture again',
    50 === ($again['osID'] ?? null) && false === ($again['admitted'] ?? null));
// A person edits the image before and after the capture starts.
$db->exec('UPDATE images SET imageDetectOS = 0, imageOSID = 9 WHERE imageID = 1');
$t->check('a decision that FOS did not use yet does not bind the checkout', !CaptureOSAdmission::isBound(16));
$t->check('an edit before the capture starts does not stop it',
    true === (CaptureOSAdmission::authorize(new Task(16), new Image(1), $second, '/dev/vda', '9', null, true)['admitted'] ?? null));
$t->check('a capture that started is bound', CaptureOSAdmission::isBound(16));
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskReportTokenHash)"
    . " VALUES (17, 'task-17', 1, 1, 2, 1, '" . hash('sha256', $token) . "')");
CaptureOSAdmission::authorize(new Task(17), new Image(1), $token, '/dev/vda', '81', $json);
$db->exec('UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = 1');
$t->check('a decision for a set system does not serve an image that has none',
    null === CaptureOSAdmission::authorize(new Task(17), new Image(1), $token, '/dev/vda', '81', null, true));
$db->exec('UPDATE images SET imageDetectOS = 0, imageOSID = 9 WHERE imageID = 1');
$db->exec('UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = 1');
$t->check('a new report serves an image that lost its system before the start',
    true === (CaptureOSAdmission::authorize(new Task(17), new Image(1), $token, '/dev/vda', '81', $json)['auto'] ?? null));
$t->check('an edit after the capture starts does not refuse its checkout',
    true === (CaptureOSAdmission::authorize(new Task(16), new Image(1), $second, '/dev/vda', '9', null)['admitted'] ?? null));
$db->exec('UPDATE images SET imageDetectOS = 0, imageOSID = 9 WHERE imageID = 1');
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskReportTokenHash)"
    . " VALUES (18, 'task-18', 1, 1, 2, 1, '" . hash('sha256', $token) . "')");
CaptureOSAdmission::authorize(new Task(18), new Image(1), $token, '/dev/vda', '82', $json);
CaptureOSAdmission::authorize(new Task(18), new Image(1), $token, '/dev/vda', '82', null, true);
$db->exec('UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = 1');
$kept = CaptureOSAdmission::authorize(new Task(18), new Image(1), $token, '/dev/vda', '82', null);
$t->check('a capture with a set system survives the loss of that system while it runs',
    true === ($kept['admitted'] ?? null) && 9 === ($kept['osID'] ?? null));
$t->check('the checkout still needs the same disk',
    null === CaptureOSAdmission::authorize(new Task(16), new Image(1), $second, '/dev/vda', '10', null));
$t->finish();
