<?php
/**
 * Every table write the archive and restore managers make has a grant for the
 * fogstorage account (#2964).
 *
 * A storage node runs Image Verify, which sweeps archives and settles restores
 * through ImageArchiveManager, ImageRestoreManager and ImageManifestFileManager.
 * It signs in to the main database as fogstorage. A write without a grant is
 * MySQL error 1142: the whole archive step fails ("Archive step failed"), so
 * archive, statistics and restore are dead on every node.
 *
 * This reads each UPDATE, INSERT, DELETE and REPLACE statement out of the
 * three managers and requires a matching grant in the installer's grant
 * heredoc (lib/common/functions.sh). REPLACE needs INSERT and DELETE. An
 * UPDATE needs a table-level UPDATE, or a column-level UPDATE that names
 * every column in its SET list.
 *
 * Text only: no database. An UPDATE whose SET list is built at run time
 * (ImageArchiveManager::setPolicy, which only the main server runs from the
 * API) names no column in the source, so it is not checked here.
 *
 * Usage: php tests/fogstorage-node-writes-granted.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$funcs = file_get_contents($root . '/lib/common/functions.sh');
if (false === $funcs) {
    fwrite(STDERR, "FAIL: cannot read lib/common/functions.sh\n");
    exit(1);
}

// table => [RIGHT => true (table-level) | [column => true]]
$grants = [];
if (preg_match_all(
    '#^GRANT (\S+) ON \$\{DB_name\}\.([A-Za-z_][A-Za-z0-9_]*) TO \'fogstorage\'@\'%\' ;#m',
    $funcs,
    $gm,
    PREG_SET_ORDER
)) {
    foreach ($gm as $g) {
        // Split on the commas outside parentheses: UPDATE(a,b),DELETE.
        preg_match_all('#([A-Z]+)(?:\(([^)]*)\))?#', $g[1], $rm, PREG_SET_ORDER);
        foreach ($rm as $r) {
            if ('' === ($r[2] ?? '')) {
                $grants[$g[2]][$r[1]] = true;
            } elseif (empty($grants[$g[2]][$r[1]]) || is_array($grants[$g[2]][$r[1]])) {
                foreach (explode(',', $r[2]) as $c) {
                    $grants[$g[2]][$r[1]][trim($c)] = true;
                }
            }
        }
    }
}

$fails = [];
if (count($grants) < 10) {
    $fails[] = 'found only ' . count($grants) . ' per-table grants in functions.sh;'
        . ' the extraction is probably broken';
}

/**
 * Whether the grants cover a right on a table, and columns when given.
 */
$covered = function ($table, $right, array $cols = []) use ($grants) {
    $have = $grants[$table][$right] ?? null;
    if (true === $have) {
        return true;
    }
    if (!is_array($have)) {
        return false;
    }
    foreach ($cols as $c) {
        if (empty($have[$c])) {
            return false;
        }
    }
    return [] !== $cols;
};

$files = [
    'ImageRestoreManager.php',
    'ImageArchiveManager.php',
    'ImageManifestFileManager.php',
];
$seen = 0;
foreach ($files as $f) {
    $path = $root . '/packages/web/src/Managers/' . $f;
    $php = file_get_contents($path);
    if (false === $php) {
        $fails[] = "cannot read $f";
        continue;
    }
    // UPDATE `t` SET ... up to the WHERE: the SET columns.
    preg_match_all('#UPDATE `(\w+)` SET (.*?)(?:WHERE|\);)#s', $php, $um, PREG_SET_ORDER);
    foreach ($um as $m) {
        $cols = [];
        if (preg_match_all('#`(\w+)` =#', $m[2], $cm)) {
            $cols = array_values(array_unique($cm[1]));
        }
        if ([] === $cols) {
            continue;
        }
        $seen++;
        if (!$covered($m[1], 'UPDATE', $cols)) {
            $fails[] = "$f: UPDATE on {$m[1]} sets " . implode(', ', $cols)
                . ' with no matching fogstorage grant';
        }
    }
    preg_match_all('#INSERT INTO `(\w+)`#', $php, $im);
    foreach (array_unique($im[1]) as $t) {
        $seen++;
        if (!$covered($t, 'INSERT')) {
            $fails[] = "$f: INSERT on $t has no fogstorage grant";
        }
    }
    preg_match_all('#DELETE FROM `(\w+)`#', $php, $dm);
    foreach (array_unique($dm[1]) as $t) {
        $seen++;
        if (!$covered($t, 'DELETE')) {
            $fails[] = "$f: DELETE on $t has no fogstorage grant";
        }
    }
    preg_match_all('#REPLACE INTO `(\w+)`#', $php, $pm);
    foreach (array_unique($pm[1]) as $t) {
        $seen++;
        foreach (['INSERT', 'DELETE'] as $right) {
            if (!$covered($t, $right)) {
                $fails[] = "$f: REPLACE on $t needs $right, which has no fogstorage grant";
            }
        }
    }
}
// A floor, so a change that stops the extraction matching cannot pass by
// finding nothing.
if ($seen < 12) {
    $fails[] = "extracted only $seen writes from the managers; the extraction is probably broken";
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: fogstorage is granted every archive and restore write ($seen checked)\n";
exit(0);
