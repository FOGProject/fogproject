<?php
/**
 * A captured partition size is added to its image by one UPDATE (#4085).
 *
 * THE RISK. service/progress.php read imageSize, appended the size in PHP and
 * saved the image. Two reports for one image that read the same value each
 * wrote their own list, and the second write dropped the first one's size.
 *
 * WHAT THIS PINS:
 *   - Image::addCapturedSize() sends one statement, an UPDATE of `images` that
 *     sets only `imageSize`, with the size and the image bound;
 *   - service/progress.php calls it, and no longer sets or saves the image.
 *
 * What the UPDATE stores is tests/image-captured-size-db.test.php. That
 * progress.php reaches it is driven in tests/progress-report-token-cgi.test.php.
 *
 * Usage: php tests/image-captured-size.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Image;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('captured-size');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/** @var \ArrayObject<int, array<int, mixed>> $sent */
$sent = new \ArrayObject();
$db->responder = static function ($sql, $params) use ($sent) {
    $sent[] = [$sql, $params];
    return null;
};
Image::addCapturedSize(5, '47458910208');
$t->check('it sends one statement', 1 === count($sent));
list($sql, $params) = $sent[0] ?? ['', []];
$t->check(
    "the statement is an UPDATE that sets only imageSize (got: $sql)",
    0 === strpos($sql, 'UPDATE `images` SET `imageSize` = CONCAT(')
    && 1 === substr_count($sql, '` = CONCAT(')
    && false === stripos($sql, 'SELECT')
);
$t->check(
    'the size and the image are bound, not written into the statement',
    false === strpos($sql, '47458910208')
    && 2 === count(array_keys($params, '47458910208', true))
    && 1 === count(array_keys($params, 5, true))
);

$code = '';
foreach (token_get_all((string)file_get_contents(dirname(__DIR__) . '/packages/web/service/progress.php')) as $token) {
    if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    $code .= is_array($token) ? $token[1] : $token;
}
$t->check('progress.php calls it', 1 === substr_count($code, 'Image::addCapturedSize('));
$t->check('progress.php does not set or save the image', 0 === preg_match('/\$Image\s*->\s*(?:set|save)\s*\(/', $code));

$t->finish();
