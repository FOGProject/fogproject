<?php
/**
 * The catch-all check of a site delete reads the rows the delete locked
 * (#3308).
 *
 * THE RISK. Site::assertCatchAllDeletable() refuses a delete of the
 * catch-all site by anyone but an unrestricted user. The archive arm of
 * RouteEntityDelete::deletemass() used to run it on ids read before its
 * transaction. A site made the catch-all after that read, and before the
 * transaction locked the row, was then deleted by a restricted user.
 *
 * This file pins the order in the source:
 *  - the archive arm calls Site::assertCatchAllDeletable() on the locked
 *    $ids, after the SELECT ... FOR UPDATE, inside the transaction;
 *  - the pre-transaction call runs only when the delete is not archived.
 *
 * tests/site-delete-catchall-race-db.test.php runs the race itself.
 *
 * Usage: php tests/site-delete-catchall-locked-read.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('site-delete-catchall-locked-read');

$t = new FogChecks();

// Strip comments: the comments that explain the fix name the same symbols.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/RouteEntityDelete.php');
$src = preg_replace('#/\*.*?\*/#s', '', $src);
$src = preg_replace('#(^|\s)//[^\n]*#', '$1', (string)$src);
$src = preg_replace('/\s+/', ' ', (string)$src);

$start = strpos($src, 'public static function deletemass(');
$end = false === $start ? false : strpos($src, 'private static function', $start);
$t->check('deletemass() is found', false !== $start && false !== $end);
$body = (string)substr($src, (int)$start, (int)$end - (int)$start);

$transaction = strpos($body, 'self::$DB->transaction(');
$lock = strpos($body, "' FOR UPDATE'");
$inside = strpos($body, 'Site::assertCatchAllDeletable($ids)');
$t->check(
    'the archive arm checks the catch-all on the locked $ids, after the FOR UPDATE, inside the transaction',
    false !== $transaction && false !== $lock && false !== $inside
    && $transaction < $lock && $lock < $inside
);
$t->check(
    'the pre-transaction catch-all check runs only for a delete that is not archived',
    false !== strpos($body, "if ('site' === \$classname && !\$archive) {")
);
$t->check(
    'the transaction does not take a catch-all answer read before it',
    1 === preg_match('/static function \(\) use \(([^)]*)\)/', $body, $use)
    && false === strpos($use[1], '$catchAllDeleted')
);
$t->check(
    'deletemass() calls the catch-all check exactly twice: the pre-read arm and the locked arm',
    2 === substr_count($body, 'Site::assertCatchAllDeletable(')
);

$t->finish();
