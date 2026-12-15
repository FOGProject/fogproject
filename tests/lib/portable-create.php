<?php
/**
 * A CREATE TABLE from the schema manifest that the server under test accepts.
 *
 * The manifest's 'create' strings are written for MariaDB. MySQL 8.0.13+
 * refuses a literal DEFAULT on a TEXT or BLOB column (error 1101) and needs the
 * expression form. FOG's own runners (SchemaUpdaterPage and
 * SchemaReconciler::manifest()) rewrite the DDL with
 * SchemaReconciler::portableDdl() before they run it; so does
 * schema-executes.test.php. A fixture that executes a raw 'create' string
 * fails on MySQL for a reason that has nothing to do with the test.
 *
 * Use this at every fixture site instead of a second rewrite rule:
 *
 *     $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level only.
 */

if (!function_exists('portableCreate')) {
    /**
     * Returns the DDL in the form the connected server accepts.
     *
     * Goes through the production SchemaReconciler::portableDdl() with the
     * server's own VERSION(). MariaDB gets the string back unchanged.
     *
     * @param \PDO   $pdo The connection to the server under test.
     * @param string $sql A CREATE TABLE (or column fragment) from the manifest.
     *
     * @return string
     */
    function portableCreate(\PDO $pdo, $sql)
    {
        // A test that never booted FOG has no autoloader, so class_exists()
        // answers false. Boot it the way the other tests do.
        if (!class_exists(\FOG\Db\SchemaReconciler::class)) {
            require_once __DIR__ . '/fog-test-harness.php';
            FogTestHarness::boot('portable-create');
        }
        return \FOG\Db\SchemaReconciler::portableDdl(
            (string)$sql,
            (string)$pdo->query('SELECT VERSION()')->fetchColumn()
        );
    }
}
