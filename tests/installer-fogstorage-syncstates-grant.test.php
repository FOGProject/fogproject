<?php
/**
 * The fogstorage account gets INSERT and UPDATE on the storage-node tables
 * (imageVerifications, fileHashes, syncStates), on a new install AND on an
 * upgrade.
 *
 * A storage node's services sign in to the main database as fogstorage.
 * Image Verify writes imageVerifications and fileHashes, and Storage Sync on
 * a node master writes syncStates (schema 533), so the account needs a grant
 * on each.
 *
 * The trap is the upgrade. The installer probes fogstorage with a taskLog
 * INSERT and skips every grant when the probe passes. A server granted before
 * these tables joined the list passes that probe, so the grant list alone
 * would never reach it. The installer must also read the grants themselves.
 *
 * The other trap: a missing storage-node grant must not turn an unattended
 * update into a database root password prompt (a `read` with no terminal ends
 * the installer). When only these grants are missing and the root probe
 * fails, the installer prints the GRANT lines and goes on.
 *
 * Textual, like installer-db-probes-name-columns.test.php: these are shell
 * strings in a large library, with nothing to run without a database.
 *
 * Usage: php tests/installer-fogstorage-syncstates-grant.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$src = file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
$fails = [];

// The tables a storage node's services write that joined the grant list
// after the taskLog probe: Image Verify, Storage Sync and the software cache
// (softwareCacheNodes, schema 569).
// The archive and restore tables (#2964) are no longer here: a node reports
// those results to the main server (#2974), and the installer revokes the
// old grants (tests/fogstorage-node-writes-granted.test.php).
// multicastSessionsAssoc (#2892) needs DELETE: a site node that sends
// multicast deletes the task links of a finished or canceled session.
$nodeTables = [
    'imageVerifications' => 'INSERT,UPDATE',
    'fileHashes' => 'INSERT,UPDATE',
    'syncStates' => 'INSERT,UPDATE',
    'softwareCacheNodes' => 'INSERT,UPDATE',
    'multicastSessionsAssoc' => 'INSERT,UPDATE,DELETE',
];

// 1. The grant list names each of them, with its rights.
foreach ($nodeTables as $t => $rights) {
    if (!preg_match(
        '#GRANT ' . preg_quote($rights, '#') . ' ON \$\{DB_name\}\.' . $t
        . ' TO \'fogstorage\'@\'%\' ;#',
        $src
    )) {
        $fails[] = "the fogstorage grant list has no $rights on $t";
    }
}

// The probe block: from the taskLog probe to the root-password prompt.
$start = strpos($src, 'connect_as_fogstorage=$?');
$end = strpos($src, 'read -rs snmysqlrootpass');
$block = (false !== $start && false !== $end && $end > $start)
    ? substr($src, $start, $end - $start)
    : '';
if ('' === $block) {
    $fails[] = 'cannot find the fogstorage probe block; point this test at'
        . ' whatever replaced it';
}

// 2. The skip ("Skipped" + return) happens only after the storage-node
//    grants are read. The first "Skipped" in the block must come after that read.
$grantRead = strpos($block, 'SHOW GRANTS FOR CURRENT_USER()');
$firstSkip = strpos($block, 'echo "Skipped"');
// Each probe entry is table:rights, the same text as the GRANT line.
preg_match('#local nodeGrantSpecs="([^"]*)"#', $block, $nt);
$probed = isset($nt[1]) ? preg_split('#\s+#', trim($nt[1])) : [];
$wanted = [];
foreach ($nodeTables as $t => $rights) {
    $wanted[] = "$t:$rights";
}
if (false === $grantRead || array_diff($wanted, $probed)) {
    $fails[] = 'the probe does not read the fogstorage grants for '
        . implode(', ', array_diff($wanted, $probed))
        . ', so an upgraded server skips the new grants forever';
} elseif (false === strpos($block, 'grep -i "\.\`${t}\`"')) {
    // MySQL and MariaDB print `db`.`table`. A pattern without the
    // backticks, or a case-sensitive one, never matches, and the installer
    // re-grants or warns on every run.
    $fails[] = 'the probe no longer matches the grant as `db`.`table`,'
        . ' case-insensitively';
} elseif (false === $firstSkip || $firstSkip < $grantRead) {
    $fails[] = 'the probe skips the grants before it checks the storage-node'
        . ' tables';
}

// 3. When only the storage-node grants are missing and the root probe
//    fails, the installer returns with the GRANT lines instead of reaching
//    the prompt.
if (!preg_match(
    '#if ! \$sqlclient \$sqloptionsroot[^\n]*SELECT 1[^\n]*; then\s*\n'
    . '(?:[^\n]*\n){1,12}?[^\n]*GRANT \$\{spec\#\*:\} ON \$\{DB_name\}\.\$\{spec%%:\*\}'
    . '[^\n]*\n\s*done\s*\n\s*fi\s*\n(?:[^\n]*\n){0,12}?\s*return#',
    $block
)) {
    $fails[] = 'a server missing only these grants, whose root probe fails,'
        . ' would reach the root password prompt';
}

// 4. The probe entry for multicastSessionsAssoc carries DELETE (#2892), so an
//    upgraded site node that holds only INSERT,UPDATE is re-granted. The
//    probe checks every right word, and the fallback prints the entry's
//    rights, so the console and the log name DELETE too.
if (false === strpos($block, 'multicastSessionsAssoc:INSERT,UPDATE,DELETE')) {
    $fails[] = 'the probe does not check for DELETE on multicastSessionsAssoc,'
        . ' so an upgraded site node never gets it';
}

// 5. The probe checks each right word, not only that the table has a grant
//    line (#2964): a server holding INSERT,UPDATE must still be re-granted
//    DELETE or a column-level UPDATE.
if (false === strpos($block, "tr '(),' '   '")
    || false === strpos($block, 'grep -qiw "$word"')
) {
    $fails[] = 'the probe no longer checks each right word on the table\'s'
        . ' grant, so a table missing one right reads as granted';
}

// 6. The skip also waits for the stale #2964 rights (#2974): a server whose
//    probe passes and holds none of the missing grants still has to revoke.
if (false === strpos($block, 'fogstorageStaleGrantRevokes "${DB_name}" <<<"$nodeGrants"')
    || !preg_match('#-z \$missingGrants && -z \$staleRevokes#', $block)
) {
    $fails[] = 'the probe skips before it checks for the rights to revoke,'
        . ' so an upgraded server keeps the #2964 grants';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: fogstorage gets the storage-node tables on install and upgrade,"
    . " without a prompt\n";
exit(0);
