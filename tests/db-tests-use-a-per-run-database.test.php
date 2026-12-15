<?php
declare(strict_types=1);

/**
 * Every database test names its own database per run.
 *
 * tests/run-all.sh runs the tests that read the DSN variable in its parallel
 * pool, on the assumption that no two of them share a database name (#2532:
 * 'fog_..._' . getmypid()). One test with a fixed name drops or fills the
 * database of another test running beside it, and fails both at random. This
 * test refuses that.
 *
 * The rule: a tests/*.test.php that reads the DSN variable must build an SQL
 * name from getmypid() ('prefix_' . getmypid()), itself or in a tests/lib file
 * it pulls in with require or include (resolved transitively). A per-run
 * database and a per-run table are both accepted. Any other getmypid() call
 * (a temp path, a creator check) does not count. A test that carries the
 * serial marker is exempt: the runner runs those one at a time, so they may
 * share a name.
 *
 * A test whose own file builds only TEMPORARY tables shares no database and is
 * exempt, as long as no file it pulls in writes a real table.
 *
 * A test that only mentions the DSN variable in a comment never connects and is
 * not checked. A real read is getenv('...') with the variable name.
 *
 * The tokens are built by concatenation so that this file is not itself found
 * by the runner's grep for them.
 *
 * Usage: php tests/db-tests-use-a-per-run-database.test.php [directory]
 * The directory (default: this one) holds the *.test.php files and a lib/ dir.
 * Exit status 0 = pass, 1 = fail.
 */

$dsn = 'FOG_TEST_' . 'DSN';
$serial = 'FOG_TEST_' . 'SERIAL';
$dir = $argv[1] ?? __DIR__;
$dir = rtrim($dir, '/');

/**
 * The text of a file plus every file it requires or includes through a
 * __DIR__ path, resolved transitively.
 *
 * @param string $file absolute or relative path of the file
 * @param array<string,bool> $seen files already read, to stop an include loop
 */
function tree_text(string $file, array &$seen = []): string
{
    $real = realpath($file);
    if (false === $real || isset($seen[$real])) {
        return '';
    }
    $seen[$real] = true;
    $text = (string) file_get_contents($real);
    $base = dirname($real);
    $found = preg_match_all(
        '/\b(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*([\'"])([^\'"]+)\1/',
        $text,
        $m
    );
    if ($found) {
        foreach ($m[2] as $rel) {
            $text .= "\n" . tree_text($base . $rel, $seen);
        }
    }

    return $text;
}

/**
 * True when some statement builds an SQL identifier from getmypid(): a quoted
 * prefix of identifier characters ending in _, joined to getmypid(), as in
 * 'fog_topic_' . getmypid() or 'zzci_zerodate_' . getmypid(). A per-run
 * database and a per-run table in the shared database are both safe.
 * Any other getmypid() call does not count: fog-test-harness.php uses one for
 * a temp directory, and two libs keep one as a creator check.
 */
function names_per_run(string $text): bool
{
    return 1 === preg_match('/[\'"][A-Za-z0-9_]*_[\'"]\s*\.\s*getmypid\(/', $text);
}

/**
 * True when the text holds SQL that writes a real (non-TEMPORARY) table: a
 * quoted string that starts with CREATE, DROP, ALTER or RENAME TABLE. A regex
 * literal such as '/^CREATE TABLE/' starts with a slash, so it does not match.
 * Those regexes are how a temporary-only test rewrites the schema's CREATEs.
 */
function writes_real_table(string $text): bool
{
    return 1 === preg_match('/[\'"]\s*(?:CREATE|DROP|ALTER|RENAME)\s+TABLE\b/i', $text);
}

$files = glob($dir . '/*.test.php');
if (false === $files || [] === $files) {
    fwrite(STDERR, "FAIL: no *.test.php files in $dir\n");
    exit(1);
}
sort($files);

$read = '/getenv\(\s*[\'"]' . preg_quote($dsn, '/') . '[\'"]/';
$checked = 0;
$bad = [];
foreach ($files as $file) {
    $own = (string) file_get_contents($file);
    if (false !== strpos($own, $serial)) {
        continue;
    }
    $tree = tree_text($file);
    if (!preg_match($read, $tree)) {
        continue;
    }
    ++$checked;
    // TEMPORARY tables exist only on the test's own connection, so no database
    // is shared. A test that also creates a database, or writes any real
    // table, is still checked.
    if (false !== strpos($own, 'CREATE TEMPORARY TABLE')
        && false === strpos($own, 'CREATE DATABASE')
        && !writes_real_table($tree)) {
        continue;
    }
    if (!names_per_run($tree)) {
        $bad[] = basename($file);
    }
}

if ([] !== $bad) {
    foreach ($bad as $name) {
        fwrite(
            STDERR,
            "FAIL: $name reads $dsn but builds no database or table name from getmypid(). "
            . "Name it per run: 'fog_..._' . getmypid(), see CLAUDE.md. "
            . "A test that must share a name carries $serial instead.\n"
        );
    }
    exit(1);
}

echo "ok: $checked database tests name their database per run\n";
exit(0);
