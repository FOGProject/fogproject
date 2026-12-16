<?php
/**
 * The fogstorage account does NOT hold the five archive and restore grants
 * #2964 gave it, and the installer revokes them on upgrade (#2974).
 *
 * A storage node now reports archive and restore results to the main server
 * through service/nodereport.php, signed with its own key (ADR 0059). The
 * account that holds the shared storage password no longer needs UPDATE on
 * imageRestore, imageArchive and images, or INSERT and DELETE on
 * imageArchiveStats and imageManifestFiles. A stolen storage password must
 * not be able to enable an image or rewrite a manifest.
 *
 * This reads lib/common/functions.sh and requires:
 *   - the GRANT heredoc grants none of the five tables;
 *   - the node probe list (nodeGrantSpecs) names none of them, so the probe
 *     never grants them back;
 *   - the installer revokes each, after reading SHOW GRANTS for the account,
 *     so a REVOKE of a right the account does not hold (error 1147, 1141)
 *     never runs;
 *   - the external-database branch prints a REVOKE for each.
 *
 * Text only: no database. The revoke logic itself runs against a real
 * database in tests/fogstorage-revoke-archive-grants-db.test.php.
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

$five = ['imageRestore', 'imageArchive', 'imageArchiveStats', 'imageManifestFiles', 'images'];
$fails = [];

// 1. The heredoc: every per-table fogstorage grant, and a floor so a changed
//    heredoc shape cannot pass by matching nothing.
preg_match_all(
    '#^GRANT (\S+) ON \$\{DB_name\}\.([A-Za-z_][A-Za-z0-9_]*) TO \'fogstorage\'@\'%\' ;#m',
    $funcs,
    $gm,
    PREG_SET_ORDER
);
$granted = array_map(function ($g) {
    return $g[2];
}, $gm);
if (count($granted) < 10) {
    $fails[] = 'found only ' . count($granted) . ' per-table grants in functions.sh;'
        . ' the extraction is probably broken';
}
foreach ($five as $t) {
    if (in_array($t, $granted, true)) {
        $fails[] = "the GRANT heredoc still grants fogstorage rights on $t";
    }
}

// 2. The probe list.
if (!preg_match('#local nodeGrantSpecs="([^"]*)"#', $funcs, $nm)) {
    $fails[] = 'cannot find nodeGrantSpecs';
} else {
    $specs = preg_split('#\s+#', trim($nm[1]));
    if (count($specs) < 5) {
        $fails[] = 'nodeGrantSpecs lists only ' . count($specs) . ' entries;'
            . ' the extraction is probably broken';
    }
    foreach ($specs as $s) {
        if (in_array(explode(':', $s)[0], $five, true)) {
            $fails[] = "nodeGrantSpecs still lists $s, so the probe grants it back";
        }
    }
}

// 3. The revoke function names all five and is fed by SHOW GRANTS.
if (!preg_match('#fogstorageStaleGrantRevokes\(\) \{(.*?)\n\}#s', $funcs, $fm)) {
    $fails[] = 'the installer has no fogstorageStaleGrantRevokes function';
} else {
    if (false === strpos($fm[1], 'fogstorageStaleGrantTables')) {
        $fails[] = 'fogstorageStaleGrantRevokes does not take its tables from fogstorageStaleGrantTables';
    }
    if (false === strpos($fm[1], 'REVOKE')) {
        $fails[] = 'fogstorageStaleGrantRevokes prints no REVOKE';
    }
}
// The one list of the five tables: exactly these names, in this construct.
if (!preg_match('#fogstorageStaleGrantTables\(\) \{\s*echo "([^"]*)"\s*\}#', $funcs, $tm)) {
    $fails[] = 'the installer has no fogstorageStaleGrantTables function of the form echo "<list>"';
} elseif (preg_split('#\s+#', $tm[1]) !== $five) {
    $fails[] = 'fogstorageStaleGrantTables lists "' . $tm[1] . '", not ' . implode(' ', $five);
}
// The revoke runs only on what SHOW GRANTS printed, after the GRANT batch.
$show = strpos($funcs, "SHOW GRANTS FOR 'fogstorage'@'%'");
$use = strpos($funcs, 'revokeSql=$(fogstorageStaleGrantRevokes "${DB_name}" <<<"$shownGrants")');
$run = strpos($funcs, 'fog-db-revoke-fogstorage-access.sql"', (int) $use);
if (false === $show || false === $use || $show > $use) {
    $fails[] = 'the installer does not read SHOW GRANTS FOR \'fogstorage\'@\'%\' before it builds the REVOKEs';
}
// A failed SHOW GRANTS read fails the step: it must not report OK having
// revoked nothing. The status check sits between the read and the REVOKE build.
$status = strpos($funcs, 'showStatus=$?', (int) $show);
$failed = false === $status ? false : strpos($funcs, 'grantStatus=$showStatus', $status);
if (false === $status || false === $failed || $failed > $use) {
    $fails[] = 'the installer does not fail the step when SHOW GRANTS FOR \'fogstorage\'@\'%\' fails';
}
if (false === $run) {
    $fails[] = 'the installer never runs the REVOKE file';
}
if (!preg_match('#-n \$revokeSql#', $funcs)) {
    $fails[] = 'the installer runs the REVOKE file when nothing is to be revoked';
}

// 4. DB_external: the installer changes no grant, so it prints each REVOKE.
$extStart = strpos($funcs, 'Skipping fogstorage DB user management');
$extEnd = false === $extStart ? false : strpos($funcs, 'return 0', $extStart);
$ext = (false !== $extEnd) ? substr($funcs, $extStart, $extEnd - $extStart) : '';
if (false === strpos($ext, 'for staleTable in $staleGrantTables')) {
    $fails[] = 'the external-database branch does not loop over the one table list';
}
foreach ([
    'REVOKE ${staleCols} ON \`${DB_name}\`.\`${staleTable}\` FROM',
    'REVOKE INSERT, UPDATE, DELETE ON \`${DB_name}\`.\`${staleTable}\` FROM',
    'error 1141 or 1147',
] as $needle) {
    if (false === strpos($ext, $needle)) {
        $fails[] = "the external-database branch does not print: $needle";
    }
}
foreach ($five as $t) {
    if (false === strpos($ext, $t . ')') && 'imageArchiveStats' !== $t && 'imageManifestFiles' !== $t) {
        $fails[] = "the external-database branch has no column-level case for $t";
    }
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: fogstorage is not granted the five archive tables, and the installer revokes them\n";
exit(0);
