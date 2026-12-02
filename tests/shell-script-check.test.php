<?php
/**
 * The syntax and exit check for a FOS shell script (#2322).
 *
 * Runs the real `bash -n` through the shipped class. The tests are skipped,
 * with a pass, on a machine with no /bin/bash, because the class itself then
 * answers a warning and no syntax result.
 *
 * Usage: php tests/shell-script-check.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
require_once $root . '/packages/web/src/Exception/StorageScriptConflict.php';
require_once $root . '/packages/web/src/Util/StorageScripts.php';
require_once $root . '/packages/web/src/Util/ShellScriptCheck.php';

use FOG\Util\ShellScriptCheck;

$t = new FogChecks();

if (!is_executable('/bin/bash')) {
    $r = ShellScriptCheck::check("echo hi\n");
    $t->check(
        'no bash: one warning on line 1 and no error',
        [] === $r['errors'] && 1 === count($r['warnings'])
            && 1 === $r['warnings'][0]['line']
    );
    $t->finish();
    exit(0);
}

// A missing fi: bash reports the error at the end of the file, but the
// message names the line of the open if.
$r = ShellScriptCheck::check("echo start\nif true; then\n  echo x\n");
$t->check('unclosed if is one error', 1 === count($r['errors']));
$t->check(
    'the error carries a line number',
    isset($r['errors'][0]['line']) && $r['errors'][0]['line'] >= 2
);
$t->check(
    'the error message has no temporary path',
    false === strpos($r['errors'][0]['message'] ?? '', 'fog-shcheck-')
);
$t->check(
    'the error names the problem',
    false !== stripos($r['errors'][0]['message'] ?? '', 'unexpected end of file')
);

// The error line is the one bash reports, not a guess: a stray fi on line 3.
$r = ShellScriptCheck::check("echo a\necho b\nfi\n");
$t->check(
    'a stray fi is an error on line 3',
    1 === count($r['errors']) && 3 === $r['errors'][0]['line']
);

// A clean script.
$r = ShellScriptCheck::check("#!/bin/bash\nif true; then\n  echo ok\nfi\n");
$t->check('a clean script has no errors', [] === $r['errors']);
$t->check('a clean script has no warnings', [] === $r['warnings']);

// CRLF text is normalized before bash reads it.
$r = ShellScriptCheck::check("if true; then\r\n  echo ok\r\nfi\r\n");
$t->check('a CRLF script is read as LF', [] === $r['errors']);

// exit is a warning on its own line.
$r = ShellScriptCheck::check("echo a\nexit 0\n");
$t->check('exit is not an error', [] === $r['errors']);
$t->check(
    'exit 0 is one exit warning on line 2',
    1 === count($r['warnings'])
        && 2 === $r['warnings'][0]['line']
        && 'exit' === $r['warnings'][0]['kind']
);
$r = ShellScriptCheck::check("if true; then\n    exit\nfi\n");
$t->check(
    'an indented bare exit is a warning on line 2',
    1 === count($r['warnings']) && 2 === $r['warnings'][0]['line']
);
$r = ShellScriptCheck::check("true; exit 1\n");
$t->check(
    'exit after a semicolon is not matched (the line starts with true)',
    [] === $r['warnings']
);
$r = ShellScriptCheck::check("# exit 0\necho a\n");
$t->check('a commented exit is not a warning', [] === $r['warnings']);
$r = ShellScriptCheck::check("echo a\nreturn 0\n");
$t->check('return is not a warning', [] === $r['warnings']);
$r = ShellScriptCheck::check("exitcode=1\nexit_code=2\n");
$t->check('a name that starts with exit is not a warning', [] === $r['warnings']);

$t->finish();
