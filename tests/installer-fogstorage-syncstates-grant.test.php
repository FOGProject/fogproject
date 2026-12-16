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
$nodeTables = ['imageVerifications', 'fileHashes', 'syncStates', 'softwareCacheNodes'];

// 1. The grant list names each of them.
foreach ($nodeTables as $t) {
    if (!preg_match(
        '#GRANT INSERT,UPDATE ON \$\{DB_name\}\.' . $t
        . ' TO \'fogstorage\'@\'%\' ;#',
        $src
    )) {
        $fails[] = "the fogstorage grant list has no INSERT,UPDATE on $t";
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
preg_match('#local nodeTables="([^"]*)"#', $block, $nt);
$probed = isset($nt[1]) ? preg_split('#\s+#', trim($nt[1])) : [];
if (false === $grantRead || array_diff($nodeTables, $probed)) {
    $fails[] = 'the probe does not read the fogstorage grants for '
        . implode(', ', $nodeTables)
        . ', so an upgraded server skips the new grants forever';
} elseif (false === strpos($block, 'grep -qi "\.\`${t}\`"')) {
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
    . '(?:[^\n]*\n){1,12}?[^\n]*GRANT INSERT,UPDATE ON \$\{DB_name\}\.\$\{t\}'
    . '[^\n]*\n(?:[^\n]*\n){0,3}?\s*done\s*\n\s*return#',
    $block
)) {
    $fails[] = 'a server missing only these grants, whose root probe fails,'
        . ' would reach the root password prompt';
}

// 4. A site node that sends multicast (#2892) deletes the task links of a
//    finished or canceled session, so fogstorage needs DELETE on
//    multicastSessionsAssoc. An older install already holds INSERT,UPDATE on
//    it, so the probe must look for DELETE, not only the table name.
if (!preg_match(
    '#GRANT INSERT,UPDATE,DELETE ON \$\{DB_name\}\.multicastSessionsAssoc TO \'fogstorage\'@\'%\' ;#',
    $src
)) {
    $fails[] = 'the fogstorage grant list has no DELETE on multicastSessionsAssoc';
}
if (!preg_match('#multicastSessionsAssoc[^\n]*\|[^\n]*grep -qi "DELETE"#', $block)) {
    $fails[] = 'the probe does not check for DELETE on multicastSessionsAssoc,'
        . ' so an upgraded site node never gets it';
}
if (!preg_match('#GRANT INSERT,UPDATE,DELETE ON \$\{DB_name\}\.\$\{t\}#', $block)) {
    $fails[] = 'the printed fallback GRANT for multicastSessionsAssoc lacks DELETE';
}
// The log names the same per-table rights as the console: DELETE for
// multicastSessionsAssoc, and no blanket "INSERT,UPDATE on" line that hides it.
if (!preg_match(
    '#multicastSessionsAssoc \]\];? then\s*\n\s*echo "fogstorage lacks INSERT,UPDATE,DELETE on \$\{t\}" >>\$error_log#',
    $block
) || false !== strpos($block, 'fogstorage lacks INSERT,UPDATE on:')) {
    $fails[] = 'the error log does not name DELETE as the missing right on'
        . ' multicastSessionsAssoc';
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
