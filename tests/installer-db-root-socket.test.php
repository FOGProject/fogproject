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
foreach (['dbRootSocketPossible', 'dbRootSocketWorks', 'dbRootUseSocket', 'dbRootOpenHosts', 'dbRootLockHost'] as $name) {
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
    *global_priv*account_locked*) printf '%s' "$FAKE_OPEN_HOSTS" ;;
    # A lock of the host in $FAKE_LOCK_FAIL fails.
    *"ACCOUNT LOCK"*) [[ -n $FAKE_LOCK_FAIL && $* == *"'root'@'$FAKE_LOCK_FAIL'"* ]] && exit 1 ;;
    *PLUGIN_STATUS*) echo "$FAKE_PLUGIN_STATUS" ;;
    *'SELECT plugin FROM mysql.user'*) echo "$FAKE_ROOT_PLUGIN" ;;
    *"CONCAT(plugin, ':', authentication_string = '')"*) echo "$FAKE_ROOT_BLANK" ;;
    # The socket probe: a wrong password over the socket passes only
    # when socket sign-in works.
    *--protocol=socket*'SELECT 1'*) [[ $FAKE_SOCKET_OK == 1 ]] || exit 1 ;;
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
    $envs = ['FAKE_LOG' => $log, 'FAKE_UID' => '0', 'FAKE_PLUGIN_STATUS' => 'ACTIVE OR', 'FAKE_ROOT_PLUGIN' => 'mysql_native_password', 'FAKE_ROOT_BLANK' => 'mysql_native_password:1', 'FAKE_SOCKET_OK' => '1', 'DB_host' => ''];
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
[$rc] = $run($possible, ['FAKE_PLUGIN_STATUS' => 'ACTIVE']);
$rc !== 0 || $fails[] = 'MariaDB before 10.4 (no IDENTIFIED VIA ... OR): possible';

// 2. No password: socket OR blank first, socket-only once the socket is proven.
[$rc, $log] = $run('dbRootUseSocket ""', []);
$rc === 0 || $fails[] = 'blank root: the switch reports failure';
$keep = strpos($log, "IDENTIFIED VIA unix_socket OR mysql_native_password USING PASSWORD('') ;");
$only = strpos($log, "IDENTIFIED VIA unix_socket ;");
if (false === $keep || false === $only || $keep > $only) {
    $fails[] = 'blank root: not "socket OR blank" first, then socket-only';
}
if (!preg_match("#ARGS [^\n]*--protocol=socket[^\n]*IDENTIFIED VIA unix_socket ;#", $log)) {
    $fails[] = 'blank root: the blank password is dropped over a connection not proven to be the socket';
}
// A password in /root/.my.cnf makes a root with one look blank: not changed.
[$rc, $log] = $run('dbRootUseSocket ""', ['FAKE_ROOT_BLANK' => 'mysql_native_password:0']);
$rc !== 0 || $fails[] = 'root with a stored password, probe signed in by .my.cnf: reported as switched';
false === strpos($log, 'ALTER USER') || $fails[] = 'root with a stored password, probe signed in by .my.cnf: an ALTER USER ran';
// Socket sign-in does not work (the client reaches the server over TCP):
// root keeps its blank password, never socket-only, so it is not locked out.
[$rc, $log] = $run('dbRootUseSocket ""', ['FAKE_SOCKET_OK' => '0']);
$rc !== 0 || $fails[] = 'socket not working: reported as switched';
false === strpos($log, "IDENTIFIED VIA unix_socket ;") || $fails[] = 'socket not working: root became socket-only (locked out)';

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

// 6. #3058: root accounts for other hosts with no password get locked.
[$rc, $log] = $run('dbRootOpenHosts', []);
// The account this connection signed in as is never listed: locking it would
// end the run's own root steps (no root@localhost row, or .my.cnf host=127.0.0.1).
foreach (["User='root' AND Host<>'localhost'", "CONCAT(User, '@', Host) <> CURRENT_USER()", "account_locked'), '0') NOT IN ('1', 'true')", "authentication_string'), '') = ''", ' -r '] as $part) {
    false !== strpos($log, $part) || $fails[] = "open hosts query: missing $part";
}
foreach (["127.0.0.1" => "'127.0.0.1'", "h'q" => "'h''q'", 'a\\b' => "'a\\\\b'"] as $in => $quoted) {
    [$rc, $log] = $run('dbRootLockHost ' . escapeshellarg($in), []);
    false !== strpos($log, "ALTER USER 'root'@$quoted ACCOUNT LOCK;") || $fails[] = "lock $in: the host is not quoted as $quoted";
}
// The block in configureMySql, run as written: -y locks, an interactive Enter
// locks, n does not, and no root access does not even look.
if (preg_match('#\n(    \# \#3058: root accounts for other hosts.*?\n    fi\n)    \$sqlclient \$sqloptionsuser#s', $src, $bm)) {
    $block = static function (string $setup, string $answer) use ($bm): string {
        return 'f() { ' . $setup . "\n" . $bm[1] . '}; f <<<' . escapeshellarg($answer) . ' >>"$FAKE_LOG" 2>&1';
    };
    $open = ['FAKE_OPEN_HOSTS' => "127.0.0.1\n%"];
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=yes', ''), $open);
    if (false === strpos($log, "ALTER USER 'root'@'127.0.0.1' ACCOUNT LOCK;") || false === strpos($log, "ALTER USER 'root'@'%' ACCOUNT LOCK;")) {
        $fails[] = '-y: the open root accounts are not locked';
    }
    false !== strpos($log, 'Locked the database accounts root@127.0.0.1 root@%') || $fails[] = '-y: the lock is not said on the console';
    false !== strpos($log, 'kb/troubleshooting/db-root-access-denied-after-update') || $fails[] = '-y: the lock notice has no KB link';
    // One lock fails: the console names the locked and the failed apart.
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=yes', ''), ['FAKE_LOCK_FAIL' => '%'] + $open);
    false !== strpos($log, 'Locked the database accounts root@127.0.0.1:') || $fails[] = 'one lock fails: the locked account is not named alone';
    false !== strpos($log, 'Could not lock the database accounts root@%;') || $fails[] = 'one lock fails: the failed account is not named alone';
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=', ''), $open);
    false !== strpos($log, 'ACCOUNT LOCK') || $fails[] = 'interactive, Enter: not locked (default is Yes)';
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=', 'n'), $open);
    false === strpos($log, 'ACCOUNT LOCK') || $fails[] = 'interactive, n: locked anyway';
    [$rc, $log] = $run($block('connect_as_root=1 autoaccept=yes', ''), $open);
    false === strpos($log, 'global_priv') || $fails[] = 'no root access: the open accounts were queried';
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=yes', ''), ['FAKE_PLUGIN_STATUS' => 'ACTIVE'] + $open);
    false === strpos($log, 'ACCOUNT LOCK') || $fails[] = 'MariaDB before 10.4: locked (no ACCOUNT LOCK there)';
    [$rc, $log] = $run($block('connect_as_root=0 autoaccept=yes', ''), ['FAKE_OPEN_HOSTS' => '']);
    false === strpos($log, 'ALTER USER') || $fails[] = 'no open accounts: an ALTER USER ran';
} else {
    $fails[] = 'cannot find the #3058 lock block before the fogmaster check in configureMySql';
}

// 5. Wiring.
// A blank root: Y by default, asked only without -y, and a Y reaches the switch.
if (!preg_match('#if \[\[ -z \$mysqlrootauth \]\] && dbRootSocketPossible; then\s*\n\s*local dbRootSocketAnswer="Y"\s*\n\s*if \[\[ -z \$autoaccept \]\]; then\s*\n(?:[^\n]*\n){1,10}?\s*fi\s*\n\s*if \[\[ \$\{dbRootSocketAnswer\^\^\} == Y\* \]\]; then\s*\n\s*if dbRootUseSocket ""; then#', $src)) {
    $fails[] = 'a blank root does not default to socket sign-in (asked only without -y) and switch';
}
// A switch of a blank root says so on the console, -y included, with the KB.
if (!preg_match('#if dbRootUseSocket ""; then\s*\n\s*mysqlrootauth="unix_socket"\s*\n(?:\s*\#[^\n]*\n)*(?:\s*echo[^\n]*\n){1,8}?\s*echo "[^"]*kb/troubleshooting/db-root-access-denied-after-update"#', $src)) {
    $fails[] = 'a switch of a blank root does not tell the admin, with the KB link';
}
// The Incomplete text: an echo of the hash-copy SQL, so no password is typed.
if (!preg_match('#^\s*echo "\s*SET @s = CONCAT\(\'ALTER USER \'\'root\'\'@\'\'localhost\'\' IDENTIFIED VIA unix_socket OR mysql_native_password USING#m', $src)) {
    $fails[] = 'the Incomplete text does not print the one-time hash-copy ALTER USER';
}
if (false !== strpos($src, "PASSWORD('<your root password>')")) {
    $fails[] = 'the Incomplete text asks the admin to type the root password into a statement';
}
// A password root, interactive: typed once, and a working one reaches the switch.
if (!preg_match('#if \[\[ -z \$autoaccept \]\] && dbRootSocketPossible; then\s*\n(?:[^\n]*\n){1,10}?\s*read -rs dbRootTyped\s*\n(?:[^\n]*\n){1,8}?\s*dbRootUseSocket "\$\{dbRootTyped\}"#', $src)) {
    $fails[] = 'an interactive run on a password root does not offer to type it once and switch';
}
// A failed switch logs the error code only: the statement holds the hash.
if (!preg_match('#^dbRootUseSocket\(\) \{.*?echo "Database root socket switch failed: \$\{out%%:\*\}" >>\$error_log.*?\n\}#ms', $src)) {
    $fails[] = 'a failed switch can log the statement, which holds the root hash';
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
