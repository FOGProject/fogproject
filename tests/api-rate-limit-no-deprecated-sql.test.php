<?php
/**
 * The rate limiter's SQL uses no form that MySQL has deprecated.
 *
 * THE RISK. RateLimit fails open: a statement that throws lets the request
 * through. MySQL 8.0.13+ deprecates assigning a user variable inside an
 * expression (`@x := ...`), and 8.0.20+ deprecates the VALUES() function in
 * ON DUPLICATE KEY UPDATE (warning 1287 for both). If a MySQL release removes
 * either, a limiter statement that uses it throws on every request, and every
 * rate limit is silently off. MariaDB accepts both, so a MariaDB CI run never
 * sees the warning.
 *
 * This reads the source of packages/web/src/Router/RateLimit.php, with its
 * comments removed, and refuses both forms anywhere in the SQL it builds.
 *
 * Usage: php tests/api-rate-limit-no-deprecated-sql.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();

$file = __DIR__ . '/../packages/web/src/Router/RateLimit.php';
$code = '';
foreach (token_get_all((string)file_get_contents($file)) as $token) {
    if (is_array($token)
        && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
    ) {
        continue;
    }
    $code .= is_array($token) ? $token[1] : $token;
}

$t->check('RateLimit.php was read', '' !== $code);
$t->check(
    'no SQL user variable assignment (`@name :=`) in RateLimit.php',
    // Bare, backtick, single (possibly escaped in PHP source) or double
    // quoted name: MySQL accepts each form on a user variable.
    !preg_match('/@(`[^`]+`|\\\\?\'[^\']+\\\\?\'|"[^"]+"|[A-Za-z_][A-Za-z0-9_$.]*)\s*:=/', $code)
);
// A single column name, quoted or not. The VALUES row of an INSERT holds
// placeholders (`:key`) or several items, so it does not match.
$t->check(
    'no VALUES(column) function in RateLimit.php (the VALUES row of an INSERT is allowed)',
    !preg_match('/VALUES\s*\(\s*`?[A-Za-z_][A-Za-z0-9_]*`?\s*\)/i', $code)
);

$t->finish();
