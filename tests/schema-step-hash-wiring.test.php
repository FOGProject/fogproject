<?php
/**
 * The schema updater page must use the step hashes, where it is safe to.
 *
 * Schema::sectionHashes() and friends are pure and tested in
 * schema-step-hash.test.php. This file pins the wiring in
 * SchemaUpdaterPage, which needs a database to run:
 *
 *   - the "already up to date" gate in the constructor checks the hashes
 *     ONLY inside the validSchemaBootstrap() branch. An anonymous GET must
 *     not read, hash, log or write anything. The installer's own token-less
 *     probe is such a GET, and it used to consume the one-time warning;
 *   - indexPost() stores the labels of the range it applied
 *     ($start < label <= $lastApplied) and the changed labels, nothing else;
 *   - 'stepCheck' is in the success reply and in the error reply;
 *   - the "Update not required" reply is skipped when there is a warning,
 *     so the warning goes out with the full success reply;
 *   - that reply is a 200, not a 204: a 204 has no body, so the page showed
 *     a red "Bad Response" toast in place of the message (#2983);
 *   - index() (the GUI page) only reads.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$root = dirname(__DIR__);
$src = (string)file_get_contents($root . '/packages/web/src/Pages/SchemaUpdaterPage.php');

// Only the check harness is used. Nothing is booted.
require_once __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

/**
 * The text from the first "{" at or after $from, to its matching "}".
 *
 * @param string $src  the file
 * @param int    $from where to start looking for the opening brace
 *
 * @return string
 */
function swBlock($src, $from)
{
    $open = strpos($src, '{', $from);
    if (false === $open) {
        return '';
    }
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ('{' === $src[$i]) {
            $depth++;
        } elseif ('}' === $src[$i] && 0 === --$depth) {
            return substr($src, $open, $i - $open + 1);
        }
    }
    return '';
}

/**
 * The body of one method, by matching braces.
 *
 * @param string $src  the file
 * @param string $name the method name
 *
 * @return string
 */
function swBody($src, $name)
{
    if (!preg_match('/function ' . $name . '\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
        return '';
    }
    return swBlock($src, $m[0][1]);
}

$ctor = swBody($src, '__construct');
$index = swBody($src, 'index');
$post = swBody($src, 'indexPost');
$helper = swBody($src, '_checkSteps');

$t->check('the constructor body was found', '' !== $ctor);
$t->check('index() was found', '' !== $index);
$t->check('indexPost() was found', '' !== $post);
$t->check('the check helper was found', '' !== $helper);

// The constructor: the check lives in the validSchemaBootstrap() branch only.
$branchAt = strpos($ctor, 'if (self::validSchemaBootstrap())');
$branch = false === $branchAt ? '' : swBlock($ctor, $branchAt);
$t->check(
    'the constructor has a validSchemaBootstrap() branch',
    '' !== $branch
);
$t->check(
    'the check helper is called inside that branch',
    false !== strpos($branch, '_checkSteps(')
);
$outside = '' === $branch ? $ctor : str_replace($branch, '', $ctor);
$t->check(
    'nothing new runs outside the branch: no check, read, hash or store',
    !preg_match(
        '/_checkSteps\(|schemaFileHashes|storedSteps|recordSteps|'
        . '_recordSteps|sectionHashes|_logStepWarnings|include/',
        $outside
    )
);
$t->check(
    'the branch stores the changed steps again, so a warning shows once',
    false !== strpos($branch, "_recordSteps(\$check['changed'])")
);
$t->check(
    'the branch logs the warnings and echoes the step check line',
    false !== strpos($branch, '_logStepWarnings(')
        && false !== strpos($branch, "\$check['line']")
);
$t->check(
    'the branch echoes "up to date" before the line, then exits',
    (bool)preg_match(
        '/already up to date.*\$check\[\'line\'\].*exit;/s',
        $branch
    )
);

// The helper: it reads, and nothing else.
$t->check(
    'the helper compares with the stored hashes and the file hashes',
    false !== strpos($helper, 'Schema::schemaFileHashes(')
        && false !== strpos($helper, 'Schema::storedSteps(')
        && false !== strpos($helper, 'Schema::stepMismatches(')
        && false !== strpos($helper, 'Schema::stepCheckLine(')
);
$t->check(
    'the helper never writes',
    !preg_match('/record|error_log|query/i', $helper)
);

// indexPost().
$check = strpos($post, '_checkSteps(');
$loop = strpos($post, 'foreach ((array)$items');
$t->check(
    'indexPost() checks before the indexed loop',
    false !== $check && false !== $loop && $check < $loop
);
$t->check(
    'indexPost() records only the applied range, and the changed labels',
    false !== strpos($post, "\$recorded = \$check['changed'];")
        && (bool)preg_match(
            '/\$label\s*>\s*\$start\s*&&\s*\$label\s*<=\s*\$lastApplied/',
            $post
        )
        && (bool)preg_match(
            '/\$recorded\[\$label\]\s*=\s*\$hash/',
            $post
        )
        && 1 === substr_count($post, '_recordSteps(')
);
$t->check(
    'indexPost() moves $lastApplied when a step finishes',
    (bool)preg_match('/\$lastApplied\s*=\s*\$version\s*\+\s*1/', $post)
);
$t->check(
    'a failed store is logged and never adds to $errors',
    false !== strpos($src, 'could not be stored')
        && !preg_match('/_recordSteps\([^;]*\)\s*\{\s*\$errors\[\]/', $post)
);
$t->check(
    'the "Update not required" reply is guarded by an empty warning list',
    (bool)preg_match(
        '/!\$hasWork\s*&&\s*\$seeded\s*<\s*1\s*&&\s*empty\(\$warnings\)/',
        $post
    )
);
// #2983: a 204 has no body. The page then showed a red "Bad Response" toast
// in place of the message.
$t->check(
    'the "Update not required" reply is a 200 that carries its message',
    false === strpos($post, 'HTTP_NO_CONTENT')
);

// 'stepCheck' and 'warnings' in the success reply and in the error reply.
$catchAt = strpos($post, 'catch (\Exception');
$success = false === $catchAt ? $post : substr($post, 0, $catchAt);
$failure = false === $catchAt ? '' : substr($post, $catchAt);
$t->check(
    "'stepCheck' and 'warnings' are in the success reply",
    (bool)preg_match("/'stepCheck'\s*=>\s*\\\$stepCheck/", $success)
        && (bool)preg_match("/'warnings'\s*=>\s*\\\$warnings/", $success)
);
$t->check(
    "'stepCheck' and 'warnings' are in the error reply",
    (bool)preg_match("/'stepCheck'\s*=>\s*\\\$stepCheck/", $failure)
        && (bool)preg_match("/'warnings'\s*=>\s*\\\$warnings/", $failure)
);
$t->check(
    'both are set before the try, so the error reply always has them',
    (bool)preg_match(
        '/\$warnings\s*=\s*\[\];\s*\$stepCheck\s*=\s*\'\';.*?\btry\b/s',
        $post
    )
);

// index(): the GUI page only reads.
$t->check(
    'index() shows the warnings from the check',
    false !== strpos($index, '_checkSteps(')
        && false !== strpos($index, 'Initiator::e(')
);
$t->check(
    'index() never records',
    !preg_match('/recordSteps|_recordSteps/', $index)
);
// The installer's anonymous probe of a fresh install reaches index(), so the
// check runs only for a signed-in schema admin.
$t->check(
    'index() runs the check only for a signed-in schema admin',
    1 === preg_match('/self::isSchemaAdmin\(\)\s*\?\s*self::_checkSteps\(/', $index)
        && 1 === substr_count($index, '_checkSteps(')
);

$t->finish();
