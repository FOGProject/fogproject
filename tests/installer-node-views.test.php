<?php
/**
 * The installer gives a storage node the shadow database <db>_node and takes
 * the main database away from it (#2998, ADR 0063).
 *
 * Textual, like installer-fogstorage-syncstates-grant.test.php: the grant logic
 * sits in a large shell library with nothing to run without a root database
 * account. The one pure function, fogstorageMainSelectRevoke, runs in bash
 * against SHOW GRANTS text.
 *
 *   1. The grant batch creates <db>_node, gives the master account every
 *      right on it, and gives fogstorage SELECT on it.
 *   2. The batch never grants fogstorage anything on the main database.
 *   3. SELECT on the main database is revoked only after the views exist.
 *   4. The generated node config names <db>_node, and the main server's names <db>.
 *   5. The external-database branch prints the CREATE, both grants, and the REVOKE.
 *   6. fogstorageMainSelectRevoke prints the REVOKE for a held SELECT and nothing
 *      for any other grant.
 *
 * Usage: php tests/installer-node-views.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$src = file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
$fails = [];

// 1 and 2. The heredoc.
if (!preg_match('#<<EOF\n(.*?)\nEOF#s', substr($src, (int) strpos($src, 'fog-db-grant-fogstorage-access.sql')), $hm)) {
    $fails[] = 'cannot find the grant heredoc';
    $heredoc = '';
} else {
    $heredoc = $hm[1];
}
foreach ([
    'CREATE DATABASE IF NOT EXISTS ${DB_name}_node ;',
    'GRANT ALL ON ${DB_name}_node.* TO ${masterAcct} ;',
    "GRANT SELECT ON \${DB_name}_node.* TO 'fogstorage'@'%' ;",
] as $needle) {
    if (false === strpos($heredoc, $needle)) {
        $fails[] = "the grant batch lacks: $needle";
    }
}
if (preg_match('#ON \$\{DB_name\}\.#', $heredoc)) {
    $fails[] = 'the grant batch grants something on the main database';
}

// 3. The revoke of the main database waits for the views.
if (!preg_match('#information_schema\.VIEWS WHERE TABLE_SCHEMA=\'\$\{DB_name\}_node\'#', $src)) {
    $fails[] = 'the installer does not ask whether the views exist before it revokes';
}
if (!preg_match('#if \[\[ -n \$nodeViewsReady \]\]; then\s*\n\s*local mainRevoke=""\s*\n\s*mainRevoke=\$\(fogstorageMainSelectRevoke#', $src)) {
    $fails[] = 'the revoke of SELECT on the main database does not wait for nodeViewsReady';
}

// 4. The node config.
if (false === strpos($src, '[[ ${DB_user} == fogstorage ]] && confignodedb="${DB_name}_node"')
    || false === strpos($src, "define('DATABASE_NAME', '\${confignodedb}');")
) {
    $fails[] = 'the generated config does not name <db>_node for a storage node';
}
if (false === strpos($src, 'confignodedb="${DB_name}"')) {
    $fails[] = 'the main server config does not keep the main database';
}

// 5. External database.
$extStart = strpos($src, 'Skipping fogstorage DB user management');
$ext = false === $extStart ? '' : substr($src, $extStart, 4000);
foreach ([
    'CREATE DATABASE IF NOT EXISTS \`${DB_name}_node\`',
    'GRANT ALL ON \`${DB_name}_node\`.*',
    'GRANT SELECT ON \`${DB_name}_node\`.* TO \'fogstorage\'@\'%\'',
    'REVOKE SELECT ON \`${DB_name}\`.* FROM \'fogstorage\'@\'%\'',
    'Run this installer again so the views exist',
] as $needle) {
    if (false === strpos($ext, $needle)) {
        $fails[] = "the external-database branch does not print: $needle";
    }
}
// The printed grants name the master account as the server does, never a
// placeholder; and no message sends the admin to the web UI to deploy: on a
// current schema the UI offers no deploy, and only the installer's rebuilds
// the views.
if (false !== strpos($src, "<its host>")) {
    $fails[] = 'a printed grant still names the master account as <its host>';
}
if (false !== strpos($src, 'Install/Update in the web UI')) {
    $fails[] = 'a message still sends the admin to the web UI to build the views';
}
// SELECT on the views held but the views do not answer (the build failed):
// that is not a skip, as nodes still read the whole main database.
if (false === strpos($src, 'if [[ -z $missingGrants && -z $staleRevokes && -z $viewsUnread ]]; then')) {
    $fails[] = 'the probe prints Skipped when the views do not answer';
}
if (false === strpos($src, 'Then run this installer again. It builds the views')) {
    $fails[] = 'the failed root probe does not tell the admin to run the installer again';
}

// 6. The function, run in bash.
$funcs = '';
foreach (['fogstorageHasSelect', 'fogstorageMainSelectRevoke'] as $name) {
    if (preg_match('#^' . $name . '\(\) \{.*?\n\}#ms', $src, $fm)) {
        $funcs .= $fm[0] . "\n";
    } else {
        $fails[] = "cannot find $name";
    }
}
$run = static function (string $grants) use ($funcs): string {
    $script = tempnam(sys_get_temp_dir(), 'nvr');
    file_put_contents($script, $funcs . 'fogstorageMainSelectRevoke fog <<<"$GRANTS"' . "\n");
    $out = shell_exec('GRANTS=' . escapeshellarg($grants) . ' bash ' . escapeshellarg($script) . ' 2>&1');
    unlink($script);
    return trim((string) $out);
};
$held = "GRANT USAGE ON *.* TO `fogstorage`@`%`\nGRANT SELECT ON `fog`.* TO `fogstorage`@`%`";
$want = "REVOKE SELECT ON `fog`.* FROM 'fogstorage'@'%' ;";
if ($run($held) !== $want) {
    $fails[] = 'a held SELECT on the main database prints no REVOKE: ' . $run($held);
}
if ('' !== $run("GRANT SELECT ON `fog_node`.* TO `fogstorage`@`%`")) {
    $fails[] = 'a grant on the node database prints a REVOKE for the main database';
}
if ('' !== $run("GRANT SELECT ON `fog`.* TO `fogstorage`@`localhost`")) {
    $fails[] = 'a grant to another host of the account prints a REVOKE';
}
if ('' !== $run('GRANT USAGE ON *.* TO `fogstorage`@`%`')) {
    $fails[] = 'an account with no SELECT prints a REVOKE';
}

// 7. The order. The schema deploy builds the views as the master account, so
// the database and the master grant come first (#2998).
$callPos = strpos($src, '[[ ${DB_external} != yes ]] && fogstorageNodeDbBeforeDeploy');
$deployPos = strpos($src, 'schemacode=$(curl -q -X POST');
$laterPos = strpos($src, 'fogstorageNodeDbGrant "$sqltmp"');
$countPos = strpos($src, "information_schema.VIEWS WHERE TABLE_SCHEMA='\${DB_name}_node'");
if (false === $callPos || false === $deployPos || $callPos > $deployPos) {
    $fails[] = 'the node database is not created and granted before the schema deploy';
}
if (false === $laterPos || false === $countPos || $laterPos > $countPos || $deployPos > $countPos) {
    $fails[] = 'the view count is not read after the deploy and the grant';
}
if (false !== strpos($src, 'The storage account still reads ${DB_name} until')) {
    $fails[] = 'the installer still prints the "still reads" note';
}
// The pre-deploy function, run in bash against a fake database client: it
// must feed the CREATE DATABASE and the master grant to the root client.
$funcs2 = '';
foreach (['fogMasterDbAccount', 'fogstorageNodeDbGrant', 'fogstorageNodeDbBeforeDeploy'] as $name) {
    if (preg_match('#^' . $name . '\(\) \{.*?\n\}#ms', $src, $fm)) {
        $funcs2 .= $fm[0] . "\n";
    } else {
        $fails[] = "cannot find $name";
    }
}
$dir = tempnam(sys_get_temp_dir(), 'nvo');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($dir);
});
file_put_contents($dir . '/fakesql', "#!/bin/bash\necho \"\$*\" >>" . escapeshellarg($dir . '/calls') . "\nif [[ \$* == *--execute=* ]]; then echo 'fog@localhost'; else cat >>" . escapeshellarg($dir . '/calls') . "; fi\nexit 0\n");
chmod($dir . '/fakesql', 0700);
file_put_contents(
    $dir . '/run.sh',
    $funcs2 . "_installerTmpDir() { echo " . escapeshellarg($dir) . "; }\n"
    . 'sqlclient=' . escapeshellarg($dir . '/fakesql') . " sqloptionsuser='--user=fog' sqloptionsroot='--user=root'\n"
    . "DB_name=fog DB_user=fog DB_password=x snmysqlrootpass=y error_log=" . escapeshellarg($dir . '/err') . "\n"
    . "fogstorageNodeDbBeforeDeploy\n"
);
shell_exec('bash ' . escapeshellarg($dir . '/run.sh') . ' 2>&1');
$calls = (string) @file_get_contents($dir . '/calls');
foreach (['CREATE DATABASE IF NOT EXISTS fog_node', "GRANT ALL ON fog_node.* TO 'fog'@'localhost'", "GRANT SELECT ON fog_node.* TO 'fogstorage'@'%'"] as $needle) {
    if (false === strpos($calls, $needle)) {
        $fails[] = "before the deploy the root client was not given: $needle";
    }
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: the installer builds <db>_node, points a node at it, and revokes the main database after the views exist\n";
exit(0);
