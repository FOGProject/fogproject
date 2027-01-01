<?php
/**
 * PDO::query() on the raw link of PDODB only reads (#4158).
 *
 * PDODB records if a request committed a change. It sees exec(), execute() and
 * the transaction calls. It does not see PDO::query(). A write there would not
 * count, and a repeat with the same Idempotency-Key could run it again.
 *
 * The rule: the statement is a text that starts with SELECT or SHOW, in the
 * call itself. $known has the calls whose statement is somewhere else. A person
 * read those. Use prepare() or exec() for a write. For a read, put the statement
 * in the call, or add the file here.
 *
 * It reads the names link(), $_link, and every variable but $DB and $this.
 * A raw link in a property with another name is not found.
 *
 * DB-free: reads the tree.
 *
 * Usage: php tests/raw-link-query-only-reads.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$call = '/(?:link\(\)|\$(?!DB\b|this\b)\w+)->query\(\s*+(?![\'"]\s*(?:SELECT|SHOW)\b)/i';
$known = [
    // currentDb(): USE. The zone of a connection: EPOCH_ROW_SQL, a SELECT.
    'Db/PDODB.php' => 2,
    // Two SELECT texts in a loop.
    'Items/Image.php' => 1,
    // sprintf('SELECT ...').
    'Router/V2Entity.php' => 1,
    // _rows(): each caller gives it a SELECT text.
    'Util/StoreUser.php' => 1,
];

$t->check('the rule finds a write', 1 === preg_match($call, '$pdo->query("DELETE FROM `x`")'));
$t->check('the rule finds a variable', 1 === preg_match($call, 'self::$DB->link()->query($sql)'));
$t->check('the rule allows a read', 0 === preg_match($call, "self::\$DB->link()->query(\n    'SELECT 1'\n)"));
$t->check('the rule leaves PDODB::query() alone', 0 === preg_match($call, 'self::$DB->query("DELETE FROM `x`")'));

$src = dirname(__DIR__) . '/packages/web/src/';
$found = [];
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
    if ('php' === $file->getExtension()) {
        $n = preg_match_all($call, (string)file_get_contents($file->getPathname()));
        if ($n) {
            $found[substr($file->getPathname(), strlen($src))] = $n;
        }
    }
}
ksort($found);
$t->check('only the known files have another statement: ' . json_encode($found), $known === $found);
$t->finish();
