<?php
/**
 * A stand-in for the mysql command-line client, so a test can run the
 * installer's own shell functions against its scratch database.
 *
 * The installer reads the database with
 *
 *     $sqlclient $sqloptionsuser --password=... -N -B --execute="SQL"
 *
 * Setting $sqlclient to `php <this file>` answers that call through PDO on
 * FOG_TEST_DSN (FOG_TEST_USER, FOG_TEST_PASS), so the test needs no client
 * binary. Only --execute is read; every other argument is ignored, and the
 * SQL names its database itself. The output is what -N -B prints: one line
 * per row, columns joined by a tab, no header. A query that fails prints
 * nothing on stdout and exits 1, as the client does.
 *
 * Run as a separate process, never included, so the per-run database guard
 * does not read it: the database it reaches is the one the SQL names, which
 * the calling test built and passes in.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$sql = null;
foreach (array_slice($argv, 1) as $arg) {
    if (0 === strpos($arg, '--execute=')) {
        $sql = substr($arg, strlen('--execute='));
    }
}
if (null === $sql) {
    fwrite(STDERR, "mysql-cli-shim: no --execute argument\n");
    exit(1);
}
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
try {
    $pdo = new \PDO(
        (string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $stmt = $pdo->query($sql);
    if (false === $stmt) {
        exit(1);
    }
    while (false !== ($row = $stmt->fetch(\PDO::FETCH_NUM))) {
        echo implode("\t", $row), "\n";
    }
} catch (\PDOException $e) {
    fwrite(STDERR, 'mysql-cli-shim: ' . $e->getMessage() . "\n");
    exit(1);
}
