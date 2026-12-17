<?php
/**
 * The fogstorage probe reads the account's own grants, on a new install AND on
 * an upgrade, and a missing or stale grant never turns an unattended update
 * into a database root password prompt (#2988; before it: syncStates,
 * #2964, #2974).
 *
 * A storage node's services sign in to the main database as fogstorage, which
 * holds SELECT on the database and nothing else. The installer decides whether
 * to run its GRANT and REVOKE batch from what SHOW GRANTS FOR CURRENT_USER()
 * says when it connects as fogstorage: a probe that wrote a row would fail on
 * a correct account.
 *
 * The trap is the upgrade. A server granted before #2988 still holds the
 * write rights, so a probe that only tests that fogstorage connects would skip
 * the batch forever. The skip must also wait for every stale right to be gone.
 *
 * The other trap: a missing grant must not turn an unattended update into a
 * database root password prompt (a `read` with no terminal ends the
 * installer). When only SELECT is missing, or a right is stale, and the root
 * probe fails, the installer prints the GRANT and REVOKE lines and goes on.
 *
 * Textual, like installer-db-probes-name-columns.test.php: these are shell
 * strings in a large library, with nothing to run without a database. The
 * grant logic runs against a real database in
 * tests/fogstorage-revoke-archive-grants-db.test.php.
 *
 * Usage: php tests/installer-fogstorage-syncstates-grant.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$src = file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
$fails = [];

// The probe block: from the connection as fogstorage to the root-password prompt.
$start = strpos($src, 'connect_as_fogstorage=$?');
$end = strpos($src, 'read -rs snmysqlrootpass');
$block = (false !== $start && false !== $end && $end > $start)
    ? substr($src, $start, $end - $start)
    : '';
if ('' === $block) {
    $fails[] = 'cannot find the fogstorage probe block; point this test at'
        . ' whatever replaced it';
}

// 1. The grants are read as fogstorage, once, before the status is taken.
$readAt = strrpos(substr($src, 0, (int) $start), '--user=fogstorage');
if (false === $readAt
    || false === strpos(substr($src, $readAt, (int) $start - $readAt), 'SHOW GRANTS FOR CURRENT_USER()')
) {
    $fails[] = 'the probe does not read SHOW GRANTS FOR CURRENT_USER() as fogstorage';
}

// 2. The skip ("Skipped" + return) happens only after SELECT and the stale
//    rights are both checked.
$select = strpos($block, 'fogstorageHasSelect "${DB_name}_node" <<<"$nodeGrants"');
$stale = strpos($block, 'fogstorageStaleGrantRevokes "${DB_name}" <<<"$nodeGrants"');
$skip = strpos($block, 'echo "Skipped"');
if (false === $select || false === $stale || false === $skip || $skip < $select || $skip < $stale) {
    $fails[] = 'the probe skips before it checks SELECT and the rights to revoke,'
        . ' so an upgraded server keeps the old write grants';
}
if (!preg_match('#-z \$missingGrants && -z \$staleRevokes#', $block)) {
    $fails[] = 'the skip does not wait for both: SELECT held and nothing to revoke';
}

// 3. When only SELECT is missing or a right is stale, and the root probe
//    fails, the installer returns with the GRANT and REVOKE lines instead of
//    reaching the prompt.
if (!preg_match(
    '#if ! \$sqlclient \$sqloptionsroot[^\n]*SELECT 1[^\n]*; then\s*\n'
    . '(?:[^\n]*\n){1,12}?[^\n]*GRANT SELECT ON \\\\?`?\$\{DB_name\}_node\\\\?`?\.\*[^\n]*\n(?:[^\n]*\n){0,20}?'
    . '(?:[^\n]*\n){0,20}?\s*return#',
    $block
)) {
    $fails[] = 'a server missing only SELECT, whose root probe fails, would reach'
        . ' the root password prompt';
}
// The lines between the REVOKE list and the return only echo (the re-run note).
if (!preg_match('#done <<<"\$staleRevokes"\s*\n\s*fi\s*\n(?:\s*(?:\#|if \[\[ -n \$(?:missingGrants|viewsUnread)|if dbRootSocketPossible; then|echo |fi\b)[^\n]*\n){0,24}\s*return#', $block)) {
    $fails[] = 'a server with only stale rights, whose root probe fails, does not'
        . ' print the REVOKE lines and return';
}

// 4. The probe writes nothing and names no write-grant list.
foreach (['INSERT INTO ${DB_name}', 'DELETE FROM ${DB_name}', 'nodeGrantSpecs'] as $bad) {
    if (false !== strpos($block, $bad)) {
        $fails[] = "the probe block still holds: $bad";
    }
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: the fogstorage probe reads its grants and never reaches the root password prompt unattended\n";
exit(0);
