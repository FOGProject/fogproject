<?php
/**
 * The installer lets the database root account sign in through the local
 * socket, so an update needs no stored root password (#3057).
 *
 * Runs dbRootSocketPossible and dbRootUseSocket from lib/common/functions.sh in
 * bash against a fake database client, which logs every statement it is given
 * and answers the few queries the functions make. No database, no root.
 *
 *   1. dbRootSocketPossible: yes only as Linux root, on a local database, with
 *      the unix_socket plugin ACTIVE.
 *   2. dbRootUseSocket with no password: root becomes socket-only; no password
 *      is set.
 *   3. dbRootUseSocket with a password: the same hash is kept as a second way
 *      in, and the password never appears in a statement.
 *   4. A root on another plugin (ed25519) is left alone.
 *   5. The wiring: -y takes the socket path on a blank root; the Incomplete
 *      text carries the one-time ALTER USER.
 *
 * Usage: php tests/installer-db-root-socket.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$src = file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
$fails = [];
$funcs = '';
foreach (['dbRootSocketPossible', 'dbRootUseSocket'] as $name) {
    if (preg_match('#^' . $name . '\(\) \{.*?\n\}#ms', $src, $fm)) {
        $funcs .= $fm[0] . "\n";
    } else {
        $fails[] = "cannot find $name";
    }
}

$dir = tempnam(sys_get_temp_dir(), 'dbrs');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($dir);
});
// The fake client: logs its arguments and stdin, answers PLUGIN_STATUS from
// $FAKE_PLUGIN_STATUS and the root plugin from $FAKE_ROOT_PLUGIN.
file_put_contents($dir . '/fakesql', <<<'SH'
#!/bin/bash
echo "ARGS $*" >>"$FAKE_LOG"
case "$*" in
    *PLUGIN_STATUS*) echo "$FAKE_PLUGIN_STATUS" ;;
    *'SELECT plugin FROM mysql.user'*) echo "$FAKE_ROOT_PLUGIN" ;;
    *--execute=*) ;;
    *) cat >>"$FAKE_LOG" ;;
esac
exit 0
SH
);
chmod($dir . '/fakesql', 0700);

/**
 * Runs a bash snippet after the functions. $env sets the scenario. Returns
 * [exit status, log].
 */
$run = static function (string $snippet, array $env) use ($dir, $funcs): array {
    $log = $dir . '/log';
    @unlink($log);
    $script = $dir . '/run.sh';
    file_put_contents(
        $script,
        $funcs
        . 'id() { echo "$FAKE_UID"; }' . "\n"
        . 'sqlclient=' . escapeshellarg($dir . '/fakesql') . "\n"
        . "sqloptionsroot='--user=root' sqloptionsuser='-s --user=fogmaster'\n"
        . "DB_password=x snmysqlrootpass= error_log=" . escapeshellarg($dir . '/err') . "\n"
        . $snippet . "\n"
    );
    $envs = ['FAKE_LOG' => $log, 'FAKE_UID' => '0', 'FAKE_PLUGIN_STATUS' => 'ACTIVE', 'FAKE_ROOT_PLUGIN' => 'mysql_native_password', 'DB_host' => ''];
    $envs = array_merge($envs, $env);
    $prefix = '';
    foreach ($envs as $k => $v) {
        $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    }
    exec($prefix . 'bash ' . escapeshellarg($script) . ' 2>&1', $out, $rc);
    return [$rc, (string) @file_get_contents($log)];
};

// 1. When socket sign-in is possible.
$possible = 'DB_host="$DB_host"; dbRootSocketPossible';
[$rc] = $run($possible, []);
$rc === 0 || $fails[] = 'local database, Linux root, plugin ACTIVE: not possible';
[$rc] = $run($possible, ['DB_host' => 'localhost']);
$rc === 0 || $fails[] = 'DB_host=localhost: not possible';
[$rc] = $run($possible, ['FAKE_UID' => '1000']);
$rc !== 0 || $fails[] = 'not Linux root: possible';
[$rc] = $run($possible, ['DB_host' => '10.0.0.5']);
$rc !== 0 || $fails[] = 'a remote database: possible';
[$rc] = $run($possible, ['FAKE_PLUGIN_STATUS' => '']);
$rc !== 0 || $fails[] = 'no unix_socket plugin (MySQL): possible';

// 2. No password: socket-only, nothing set.
[$rc, $log] = $run('dbRootUseSocket ""', []);
$rc === 0 || $fails[] = 'blank root: the switch reports failure';
if (false === strpos($log, "ALTER USER 'root'@'localhost' IDENTIFIED VIA unix_socket ;")) {
    $fails[] = 'blank root: no socket-only ALTER USER';
}
if (false !== stripos($log, 'PASSWORD(') || false !== strpos($log, 'mysql_native_password USING')) {
    $fails[] = 'blank root: a password is set';
}

// 3. A password: the hash is kept, the password is not in any statement.
$secret = 'S3cretValue';
[$rc, $log] = $run('dbRootUseSocket ' . escapeshellarg($secret), []);
$rc === 0 || $fails[] = 'password root: the switch reports failure';
if (false === strpos($log, "IDENTIFIED VIA unix_socket OR mysql_native_password USING ''', @h, ''''")) {
    $fails[] = 'password root: the hash is not kept as a second way in';
}
$stmts = preg_replace('#^ARGS .*$#m', '', $log);
if (false !== strpos($stmts, $secret)) {
    $fails[] = 'password root: the password appears in a statement';
}

// 4. Another plugin: no ALTER.
[$rc, $log] = $run('dbRootUseSocket ' . escapeshellarg($secret), ['FAKE_ROOT_PLUGIN' => 'ed25519']);
$rc !== 0 || $fails[] = 'ed25519 root: reported as switched';
false === strpos($log, 'ALTER USER') || $fails[] = 'ed25519 root: an ALTER USER ran';

// 5. Wiring.
if (!preg_match('#if \[\[ -z \$mysqlrootauth \]\] && dbRootSocketPossible; then\s*\n\s*dbRootSocketAnswer="Y"\s*\n\s*if \[\[ -z \$autoaccept \]\]; then#', $src)) {
    $fails[] = 'a blank root does not default to socket sign-in, asking only when not -y';
}
if (false === strpos($src, "IDENTIFIED VIA mysql_native_password USING PASSWORD('<your root password>') OR unix_socket;")) {
    $fails[] = 'the Incomplete text does not carry the one-time ALTER USER';
}
if (!preg_match('#if \[\[ -z \$autoaccept \]\] && dbRootSocketPossible; then\s*\n(?:[^\n]*\n){1,8}?\s*read -rs dbRootTyped#', $src)) {
    $fails[] = 'an interactive run on a password root does not offer to type it once';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: the database root account gets socket sign-in, with no password or with the same one\n";
exit(0);
