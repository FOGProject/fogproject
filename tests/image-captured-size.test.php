<?php
/**
 * A captured partition size is added to its list by one UPDATE (#4085), and
 * the list is on the task while the capture runs (#4188).
 *
 * THE RISK. service/progress.php read imageSize, appended the size in PHP and
 * saved the image. Two reports for one image that read the same value each
 * wrote their own list, and the second write dropped the first one's size.
 *
 * WHAT THIS PINS:
 *   - Task::addCapturedSize() sends one UPDATE of `tasks` that sets only
 *     `taskCapturedSize`, with the size and the task bound;
 *   - when that changes no row, one UPDATE of `images` that sets only
 *     `imageSize`, and only for a task that has NULL in the column;
 *   - the column is in no field list of Task;
 *   - service/progress.php calls it, and does not set or save the image.
 *
 * What the UPDATEs store is tests/image-captured-size-db.test.php. That
 * progress.php reaches it is driven in tests/progress-report-token-cgi.test.php.
 *
 * Usage: php tests/image-captured-size.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Task;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('captured-size');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/** @var \ArrayObject<int, array<int, mixed>> $sent */
$sent = new \ArrayObject();
$db->responder = static function ($sql, $params) use ($sent) {
    if (0 === strpos($sql, 'UPDATE ')) {
        $sent[] = [$sql, $params];
    }
    return null;
};
$Task = (new Task())->set('id', 7)->set('imageID', 5);
$db->affected = 1;
$Task->addCapturedSize('47458910208');
$t->check('it sends one UPDATE', 1 === count($sent));
list($sql, $params) = $sent[0] ?? ['', []];
$t->check(
    "the statement sets only taskCapturedSize (got: $sql)",
    0 === strpos($sql, 'UPDATE `tasks` SET `taskCapturedSize` = CONCAT(')
    && 1 === substr_count($sql, '` = CONCAT(')
    && false === stripos($sql, 'SELECT')
);
$t->check(
    'the size and the task are bound, not written into the statement',
    false === strpos($sql, '47458910208')
    && 2 === count(array_keys($params, '47458910208', true))
    && 1 === count(array_keys($params, 7, true))
);

$sent->exchangeArray([]);
$db->affected = 0;
$Task->addCapturedSize('47458910208');
$t->check('it sends a second UPDATE when the first changed no row', 2 === count($sent));
list($sql, $params) = $sent[1] ?? ['', []];
$t->check(
    "the second one sets only imageSize, for a task with NULL in the column (got: $sql)",
    0 === strpos($sql, 'UPDATE `images` SET `imageSize` = CONCAT(')
    && 1 === substr_count($sql, '` = CONCAT(')
    && false !== strpos($sql, '`taskID` = :task AND `taskCapturedSize` IS NULL)')
    && 7 === ($params[':task'] ?? null)
);

$property = new \ReflectionProperty(Task::class, 'databaseFields');
if (PHP_VERSION_ID < 80100) {
    $property->setAccessible(true);
}
$fields = $property->getValue($Task);
$t->check('no field of Task has the column', is_array($fields) && [] !== $fields && !in_array(Task::CAPTURED_SIZE_COLUMN, $fields, true));

$code = '';
foreach (token_get_all((string)file_get_contents(dirname(__DIR__) . '/packages/web/service/progress.php')) as $token) {
    if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $code .= is_array($token) ? $token[1] : $token;
}
$t->check('progress.php calls it', 1 === substr_count($code, '$Task->addCapturedSize('));
$t->check('progress.php does not set or save the image', 0 === preg_match('/\$Image\s*->\s*(?:set|save)\s*\(/', $code));

$t->finish();
