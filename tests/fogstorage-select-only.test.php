<?php
/**
 * The fogstorage account holds SELECT only, and the installer revokes every
 * write right an earlier install granted (#2988, ADR 0062; #2974 for the five
 * archive tables).
 *
 * A storage node writes nothing to the database: it reports each result to the
 * main server (service/nodereport.php). This reads lib/common/functions.sh and
 * requires:
 *   - the GRANT heredoc grants SELECT on the whole database and no
 *     per-table right;
 *   - no node probe list (nodeGrantSpecs) is left, so nothing grants a write
 *     right back;
 *   - fogstorageStaleGrantTables lists every table the account was ever
 *     granted write rights on: the five archive tables of #2964 and the
 *     fourteen node tables, and each is a table the schema creates;
 *   - the installer revokes each, after reading SHOW GRANTS for the account,
 *     so a REVOKE of a right not held (error 1147, 1141) never runs;
 *   - the probe connects as fogstorage, reads its own grants and skips only
 *     when SELECT on the database is held and nothing is to be revoked;
 *   - the external-database branch prints a REVOKE for each table, and the
 *     GRANT SELECT.
 *
 * Text only: no database. The revoke logic itself runs against a real
 * database in tests/fogstorage-revoke-archive-grants-db.test.php.
 *
 * Usage: php tests/fogstorage-select-only.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$funcs = file_get_contents($root . '/lib/common/functions.sh');
$schema = file_get_contents($root . '/packages/web/commons/schema.php');
if (false === $funcs || false === $schema) {
    fwrite(STDERR, "FAIL: cannot read lib/common/functions.sh or schema.php\n");
    exit(1);
}

$five = ['imageRestore', 'imageArchive', 'imageArchiveStats', 'imageManifestFiles', 'images'];
$node = [
    'hosts', 'inventory', 'multicastSessions', 'multicastSessionsAssoc', 'nfsGroupMembers',
    'tasks', 'taskStates', 'taskLog', 'snapinTasks', 'snapinJobs', 'imageVerifications',
    'fileHashes', 'syncStates', 'softwareCacheNodes',
];
$all = array_merge($five, $node);
$fails = [];

// 1. The heredoc: SELECT on the database, and no per-table grant at all.
// #2998: the account reads the views in <db>_node, and the main database not at all.
if (!preg_match('#^GRANT SELECT ON \$\{DB_name\}_node\.\* TO \'fogstorage\'@\'%\' ;#m', $funcs)) {
    $fails[] = 'the GRANT heredoc does not grant SELECT on the node database';
}
if (preg_match('#^GRANT SELECT ON \$\{DB_name\}\.\*#m', $funcs)) {
    $fails[] = 'the GRANT heredoc still grants SELECT on the main database';
}
preg_match_all('#^GRANT (\S+) ON \$\{DB_name\}\.([A-Za-z_][A-Za-z0-9_]*) TO \'fogstorage\'@\'%\' ;#m', $funcs, $gm, PREG_SET_ORDER);
foreach ($gm as $g) {
    $fails[] = "the GRANT heredoc still grants {$g[1]} on {$g[2]}";
}
preg_match_all('#^GRANT (.+?) ON \$\{DB_name\}\.#m', $funcs, $any, PREG_SET_ORDER);
foreach ($any as $g) {
    if ('SELECT' !== trim($g[1])) {
        $fails[] = 'the GRANT heredoc grants ' . $g[1] . ', not SELECT only';
    }
}

// 2. The old probe list is gone.
if (false !== strpos($funcs, 'nodeGrantSpecs')) {
    $fails[] = 'nodeGrantSpecs is still in the installer, so the probe can grant a write right back';
}

// 3. The stale list: exactly the 19 names, each a table the schema creates.
if (!preg_match('#fogstorageStaleGrantTables\(\) \{\s*echo "([^"]*)"\s*\}#', $funcs, $tm)) {
    $fails[] = 'the installer has no fogstorageStaleGrantTables function of the form echo "<list>"';
} else {
    $listed = preg_split('#\s+#', trim($tm[1]));
    $missing = array_diff($all, $listed);
    $extra = array_diff($listed, $all);
    if ($missing) {
        $fails[] = 'fogstorageStaleGrantTables misses: ' . implode(' ', $missing);
    }
    if ($extra) {
        $fails[] = 'fogstorageStaleGrantTables lists a table that was never granted: ' . implode(' ', $extra);
    }
    foreach ($listed as $name) {
        if (1 !== preg_match('#CREATE TABLE +(?:IF +NOT +EXISTS +)?`' . preg_quote($name, '#') . '`#', $schema)) {
            $fails[] = "fogstorageStaleGrantTables lists $name, which the schema does not create";
        }
    }
}
if (!preg_match('#fogstorageStaleGrantRevokes\(\) \{(.*?)\n\}#s', $funcs, $fm)) {
    $fails[] = 'the installer has no fogstorageStaleGrantRevokes function';
} else {
    // Every table-level right on the main database is stale, listed or not:
    // a filter by the list leaves the imagingLog grant of 1.5.8 on, as that
    // table is dropped and cannot be listed.
    if (false !== strpos($fm[1], 'fogstorageStaleGrantTables')) {
        $fails[] = 'fogstorageStaleGrantRevokes filters by fogstorageStaleGrantTables, so a grant on an unlisted or dropped table stays';
    }
    if (false === strpos($fm[1], 'REVOKE')) {
        $fails[] = 'fogstorageStaleGrantRevokes prints no REVOKE';
    }
}

// 4. The revoke runs only on what SHOW GRANTS printed, after the GRANT batch.
$show = strpos($funcs, "SHOW GRANTS FOR 'fogstorage'@'%'");
$use = strpos($funcs, 'revokeSql=$(fogstorageStaleGrantRevokes "${DB_name}" <<<"$shownGrants")');
$run = strpos($funcs, 'fog-db-revoke-fogstorage-access.sql"', (int) $use);
if (false === $show || false === $use || $show > $use) {
    $fails[] = 'the installer does not read SHOW GRANTS FOR \'fogstorage\'@\'%\' before it builds the REVOKEs';
}
// A failed SHOW GRANTS read fails the step: it must not report OK having
// revoked nothing.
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

// 5. The probe: connect as fogstorage, read its grants, skip only on SELECT
//    held and nothing to revoke. It writes nothing.
$probe = strpos($funcs, 'connect_as_fogstorage=$?');
$read = strrpos(substr($funcs, 0, (int) $probe), '--user=fogstorage');
if (false === $probe || false === $read
    || false === strpos(substr($funcs, $read, $probe - $read), 'SHOW GRANTS FOR CURRENT_USER()')
) {
    $fails[] = 'the probe does not read SHOW GRANTS FOR CURRENT_USER() as fogstorage';
}
$skip = false === $probe ? '' : substr($funcs, $probe, 2200);
if (false === strpos($skip, 'fogstorageHasSelect "${DB_name}_node" <<<"$nodeGrants"')
    || false === strpos($skip, 'fogstorageStaleGrantRevokes "${DB_name}" <<<"$nodeGrants"')
    || !preg_match('#-z \$missingGrants && -z \$staleRevokes#', $skip)
) {
    $fails[] = 'the probe does not skip only when SELECT is held and no stale right is left';
}
if (!preg_match('#^fogstorageHasSelect\(\) \{#m', $funcs)) {
    $fails[] = 'the installer has no fogstorageHasSelect function';
}
if (false !== strpos($funcs, 'fog-install-probe')) {
    $fails[] = 'the probe writes a row (fog-install-probe) as an account that may not write';
}

// 6. DB_external: the installer changes no grant, so it prints each REVOKE
//    and the GRANT SELECT.
$extStart = strpos($funcs, 'Skipping fogstorage DB user management');
$extEnd = false === $extStart ? false : strpos($funcs, 'return 0', $extStart);
$ext = (false !== $extEnd) ? substr($funcs, $extStart, $extEnd - $extStart) : '';
if (false === strpos($ext, 'for staleTable in $staleGrantTables')) {
    $fails[] = 'the external-database branch does not loop over the one table list';
}
foreach ([
    'REVOKE ${staleCols} ON \`${DB_name}\`.\`${staleTable}\` FROM',
    'REVOKE INSERT, UPDATE, DELETE ON \`${DB_name}\`.\`${staleTable}\` FROM',
    'GRANT SELECT ON \`${DB_name}_node\`.* TO \'fogstorage\'@\'%\'',
    'REVOKE SELECT ON \`${DB_name}\`.* FROM \'fogstorage\'@\'%\'',
    'error 1141 or 1147',
] as $needle) {
    if (false === strpos($ext, $needle)) {
        $fails[] = "the external-database branch does not print: $needle";
    }
}
foreach (['imageRestore', 'imageArchive', 'images'] as $t) {
    if (false === strpos($ext, $t . ')')) {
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
echo "ok: fogstorage holds SELECT only, and the installer revokes the 19 write grants\n";
exit(0);
