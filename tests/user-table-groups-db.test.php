<?php
/**
 * The groups of the lists that the page brings along (#4303).
 *
 * THE RULE. UserPrefManager::tableGroups() reads the keys like dt.%.group of
 * one user, and no other row: the page prints them on every load, and a saved
 * layout is long. A read that fails gives no groups. index.php prints them in
 * a <script> of JSON, so a value cannot close that element.
 *
 * Needs FOG_TEST_DSN. A run without it checks index.php only, and prints SKIP
 * for the rest.
 *
 * Usage: php tests/user-table-groups-db.test.php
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

use FOG\Managers\UserPrefManager;

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();

// ------------------------------------------------------------- index.php
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/other/index.php');
$found = preg_match(
    '#<script type="application/json" id="fog-table-groups">(.*?)</script>#s',
    $page,
    $block
);
$t->check('index.php prints the fog-table-groups block', 1 === $found);
$block = $block[1] ?? '';
$t->check('with the method of UserPrefManager', false !== strpos($block, 'new UserPrefManager())->tableGroups('));
$t->check('for the signed-in user', false !== strpos($block, "self::\$FOGUser->get('id')"));
$t->check('with both flags', 1 === preg_match('#JSON_HEX_TAG \| JSON_HEX_AMP#', $block));
$evil = ['dt.host.list.dataTable.group' => '</script><b>&amp;'];
$json = (string)json_encode((object)$evil, JSON_HEX_TAG | JSON_HEX_AMP);
$t->check('a value cannot close the element', false === strpos($json, '<') && false === strpos($json, '&'));
$t->check('and reads back the same', $evil === json_decode($json, true));
$t->check('no groups is an object too', '{}' === json_encode((object)[], JSON_HEX_TAG | JSON_HEX_AMP));

// ------------------------------------------------------------- the method
if (!getenv('FOG_TEST_DSN')) {
    $t->skip('the read of the groups: FOG_TEST_DSN not set');
}
// It makes a database with a name of its own for each run.
$pdo = efdBoot('tablegroups');
ini_set('error_log', FOG_LOG_DIR . '/table-groups.log');
$pdo->exec("SET sql_mode = ''");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'second', 'x')");
$prefs = new UserPrefManager();
$groups = [
    'dt.host.list.dataTable.group' => 'imagename',
    'dt.report.file.userlogin-table.group' => 'hostLink'
];
$other = [
    'dt.host.list.dataTable' => '{"order":[]}',
    'dt.host.list.dataTable.searchrow' => '1',
    'dt.host.list.dataTable.groups' => 'x',
    'dt.host.list.mygroup' => 'x',
    'display.group' => 'x',
    'group' => 'x'
];
foreach ($groups + $other as $key => $value) {
    $t->check("$key is stored", $prefs->store(1, $key, $value));
}
$prefs->store(2, 'dt.image.list.dataTable.group', 'name');

$got = $prefs->tableGroups(1);
ksort($got);
$t->check('only the groups of the user, got ' . json_encode($got), $groups === $got);
$t->check('another user gets their own', ['dt.image.list.dataTable.group' => 'name'] === $prefs->tableGroups(2));
$t->check('a user with no groups gets none', [] === $prefs->tableGroups(3));

$pdo->exec('RENAME TABLE `userPrefs` TO `prefsGone`');
$gone = $prefs->tableGroups(1);
$pdo->exec('RENAME TABLE `prefsGone` TO `userPrefs`');
$t->check('a read that fails gives no groups', [] === $gone);

$t->finish();
