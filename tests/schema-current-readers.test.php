<?php
/**
 * Every "is the schema current" reader asks FOGBase::schemaIsCurrent() (#2894).
 *
 * THE RISK. Readers used to compare the stored version with FOG_SCHEMA. A
 * named step never moves that version, so a reader that still compares
 * reads a database with a pending named step as up to date. One reader that
 * missed the move is enough: the install is never sent to the updater.
 *
 * WHAT THIS CHECKS (source shape, no database). Each reader calls
 * schemaIsCurrent(), and none of them except dbrunning.php compares the
 * stored version with FOG_SCHEMA in code (comments are ignored).
 * dbrunning.php keeps its `== FOG_SCHEMA` beside the call: it only makes
 * that answer stricter.
 *  - DatabaseManager::establish's gate
 *  - status/dbrunning.php
 *  - FOGBase's SQL log gate
 *  - SchemaUpdaterPage's constructor gate
 *  - FOGBase::schemaNeedsDeploy()
 * FOGBase::schemaIsCurrent() is the one place that holds the comparison.
 *
 * Usage: php tests/schema-current-readers.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

// SCHEMA_READERS_ROOT points the check at a copied tree, so a reader can be
// reverted there to prove the check goes red without touching the real files.
$root = getenv('SCHEMA_READERS_ROOT') ?: dirname(__DIR__) . '/packages/web';
$t = new FogChecks();

/**
 * The code of a file, with comments and whitespace tokens dropped.
 *
 * @param string $src The PHP source.
 *
 * @return string
 */
function readersCode(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG], true)) {
                continue;
            }
            $out .= $tok[1] . ' ';
        } else {
            $out .= $tok . ' ';
        }
    }
    return $out;
}

/**
 * The text of one function, from its name to the matching close brace.
 *
 * @param string $code The code from readersCode().
 * @param string $name The function name.
 *
 * @return string Empty when not found.
 */
function readersFunction(string $code, string $name): string
{
    if (!preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
        return '';
    }
    $start = strpos($code, '{', $m[0][1]);
    $depth = 0;
    for ($i = $start, $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i] && 0 === --$depth) {
            return substr($code, $m[0][1], $i - $m[0][1] + 1);
        }
    }
    return '';
}

// A compare of the stored version with FOG_SCHEMA, in either order. It is
// the shape the readers had before the ledger.
$compare = '/(?:mySchema|get\s*\(\s*\'version\'\s*\))\s*(?:<=|>=|<|>|===|==)\s*FOG_SCHEMA'
    . '|FOG_SCHEMA\s*(?:<=|>=|<|>|===|==)\s*(?:self\s*::\s*)?\$?\s*mySchema/';

$files = [
    'DatabaseManager.php' => $root . '/src/Db/DatabaseManager.php',
    'FOGBase.php' => $root . '/src/Base/FOGBase.php',
    'SchemaUpdaterPage.php' => $root . '/src/Pages/SchemaUpdaterPage.php',
    'dbrunning.php' => $root . '/status/dbrunning.php',
];
$code = [];
foreach ($files as $name => $path) {
    $src = is_readable($path) ? file_get_contents($path) : false;
    $t->check("$name is readable", false !== $src);
    $code[$name] = false === $src ? '' : readersCode($src);
}

// The one place that holds the comparison.
$isCurrent = readersFunction($code['FOGBase.php'], 'schemaIsCurrent');
$t->check('FOGBase::schemaIsCurrent() exists and compares with FOG_SCHEMA', '' !== $isCurrent && 1 === preg_match($compare, $isCurrent));

// Each reader calls schemaIsCurrent().
$t->check(
    'DatabaseManager: the establish gate calls schemaIsCurrent()',
    false !== strpos($code['DatabaseManager.php'], 'schemaIsCurrent (')
);
$t->check('dbrunning.php calls schemaIsCurrent()', false !== strpos($code['dbrunning.php'], 'schemaIsCurrent ('));
$t->check(
    'SchemaUpdaterPage: the constructor gate calls schemaIsCurrent()',
    false !== strpos(readersFunction($code['SchemaUpdaterPage.php'], '__construct'), 'schemaIsCurrent (')
);
$needs = readersFunction($code['FOGBase.php'], 'schemaNeedsDeploy');
$t->check('FOGBase::schemaNeedsDeploy() calls schemaIsCurrent()', '' !== $needs && false !== strpos($needs, 'schemaIsCurrent ('));
$log = readersFunction($code['FOGBase.php'], '_writeLogLine');
$t->check('FOGBase: the SQL log gate calls schemaIsCurrent()', '' !== $log && false !== strpos($log, 'schemaIsCurrent ('));

// None compares directly. FOGBase is checked without schemaIsCurrent() itself.
$fogbaseRest = str_replace($isCurrent, '', $code['FOGBase.php']);
foreach (['DatabaseManager.php' => $code['DatabaseManager.php'], 'FOGBase.php (outside schemaIsCurrent)' => $fogbaseRest, 'SchemaUpdaterPage.php' => $code['SchemaUpdaterPage.php']] as $name => $c) {
    $t->check("$name does not compare the stored version with FOG_SCHEMA", 0 === preg_match($compare, $c));
}
$t->finish();
