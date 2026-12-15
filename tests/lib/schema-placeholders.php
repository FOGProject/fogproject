<?php
/**
 * The constants commons/schema.php names, for a test that runs it for real.
 *
 * This file declares functions and no class. That is on purpose: the schema
 * collector (fog-schema-collector.php) declares stub classes, global `Schema`
 * among them, that stay declared for the whole run. A test that loads the
 * collector would let a bare `Schema::x()` in a named step resolve to a stub
 * and pass, where production fatals. A test that only needs the constants
 * loads this file instead. The collector loads it too, so there is one copy.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level only,
 * so a helper in tests/lib/ is invisible to it.
 */

/**
 * Bare constant fetches in a PHP file.
 *
 * A T_STRING that is not a function call, not method or property access, not a
 * class reference and not a declaration is a constant read.
 *
 * @param string $file the file to scan
 *
 * @return array list of constant names
 */
function fogDiscoverConstants($file)
{
    $tokens = token_get_all(file_get_contents($file));
    $count = count($tokens);
    $skipPrev = [
        T_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
        T_FUNCTION,
        T_CLASS,
        T_NEW,
        T_CONST,
        T_USE,
        T_NS_SEPARATOR,
    ];
    $trivia = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $found = [];

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING) {
            continue;
        }
        $prev = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], $trivia, true)) {
                continue;
            }
            $prev = $tokens[$j];
            break;
        }
        $next = null;
        for ($j = $i + 1; $j < $count; $j++) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], $trivia, true)) {
                continue;
            }
            $next = $tokens[$j];
            break;
        }
        $prevType = is_array($prev) ? $prev[0] : $prev;
        $nextType = is_array($next) ? $next[0] : $next;

        if (in_array($prevType, $skipPrev, true)) {
            continue;
        }
        if ($nextType === T_DOUBLE_COLON || $nextType === '(' || $nextType === T_NS_SEPARATOR) {
            continue;
        }
        if (in_array(strtolower($token[1]), ['true', 'false', 'null'], true)) {
            continue;
        }
        $found[$token[1]] = true;
    }

    return array_keys($found);
}

/**
 * Define an inert placeholder for every constant commons/schema.php names that
 * is not defined yet: DS, and each bare constant fetch (TFTP_HOST, STORAGE_*,
 * FOG_MULTICAST_MAX_SESSIONS ...), which the installer defines on a real
 * server. A caller that runs schema.php for real calls this first. It never
 * redefines a constant, so a caller's own FOG_SCHEMA or DATABASE_NAME stays.
 *
 * @param string $schemaFile path to commons/schema.php
 *
 * @return void
 */
function fogDefineSchemaPlaceholders($schemaFile)
{
    if (!defined('DS')) {
        define('DS', '/');
    }
    foreach (fogDiscoverConstants($schemaFile) as $name) {
        if (defined($name)) {
            continue;
        }
        define($name, '');
    }
}
