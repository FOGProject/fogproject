<?php
/**
 * create_update_node.php's registerNewNode() puts a new storage node in the
 * storage group the installer asked for, and in the lowest group when that
 * group does not exist or none was asked for.
 *
 * The installer sends storagegroupID from the administrator's answer, or from
 * STORAGE_group_id in .fogsettings, which can name a group deleted since. The
 * master must not trust it: a group that is not there falls back to the
 * lowest group, which is where every node went before the question existed.
 *
 * This runs the REAL function body, lifted from the shipped file, against
 * fakes for the manager, the router and the model, and asserts on the group
 * the saved node carries. tests/node-registration-group-db.test.php runs the
 * same body against a real database when FOG_TEST_DSN is set.
 *
 * Usage: php tests/node-group-fallback.test.php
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

$src = __DIR__ . '/../packages/web/maintenance/create_update_node.php';
$code = file_get_contents($src);
if (false === $code) {
    fwrite(STDERR, "cannot read $src\n");
    exit(1);
}

/**
 * The source of one top-level function in $code.
 *
 * @param string $code The file.
 * @param string $fn   The function name.
 *
 * @return string|null
 */
function liftFunction($code, $fn)
{
    $start = strpos($code, "function $fn(");
    if (false === $start) {
        return null;
    }
    $depth = 0;
    for ($i = strpos($code, '{', $start), $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i] && 0 === --$depth) {
            return substr($code, $start, $i - $start + 1);
        }
    }
    return null;
}

/**
 * The storage group ids the fake router answers with, as getIds() returns
 * them: strings, in name order.
 */
$GLOBALS['groups'] = [];
/**
 * Every save: the fields set.
 */
$GLOBALS['saves'] = [];

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
class FOGCore
{
    public static function minId($ids)
    {
        $ids = (array) $ids;
        return empty($ids) ? 0 : min($ids);
    }
}
class StorageNodeManager
{
    public function exists($val, $id, $field)
    {
        return false;
    }
}
class Route
{
    public static function getIds($class, $where = [], $getField = 'id')
    {
        return 'storagegroup' === $class ? $GLOBALS['groups'] : [];
    }
}
class StorageNode
{
    private $set = [];
    public function set($key, $val)
    {
        $this->set[$key] = $val;
        return $this;
    }
    public function plainInsert()
    {
        return $this;
    }
    public function save()
    {
        $GLOBALS['saves'][] = $this->set;
        return true;
    }
}
// phpcs:enable

// The shared rules are the shipped class. It builds the record from the
// StorageNode of its namespace, which is the fake above.
class_alias('StorageNode', 'FOG\Items\StorageNode');
require_once dirname(__DIR__) . '/packages/web/src/Net/NodeRecordRules.php';
class_alias('FOG\Net\NodeRecordRules', 'NodeRecordRules');

$body = liftFunction($code, 'registerNewNode');
if (null === $body) {
    fwrite(STDERR, "registerNewNode() not found in $src\n");
    exit(1);
}
// nodeRegistrationName() is called by name; the fake keeps it off the manager.
eval('function nodeRegistrationName($posted, $ip) { return $ip; }');
// Lifted as a closure, so the shipped name is never declared here.
$register = eval('return ' . str_replace('function registerNewNode(', 'function (', $body) . ';');
if (!$register instanceof \Closure) {
    fwrite(STDERR, "registerNewNode() did not lift as a closure\n");
    exit(1);
}

$results = [];
/**
 * Prints one result and returns it.
 *
 * @param string $label What the assertion proves.
 * @param bool   $cond  Whether it held.
 *
 * @return bool
 */
function check($label, $cond)
{
    echo ($cond ? '  ok    ' : '  FAIL  '), $label, "\n";
    return $cond;
}

/**
 * Registers one node and returns the group it was saved with.
 *
 * @param Closure     $register The lifted registerNewNode().
 * @param string|null $asked    The decoded storagegroupID, or null for none.
 *
 * @return mixed The saved storagegroupID, or null when nothing was saved.
 */
function groupFor($register, $asked)
{
    $GLOBALS['saves'] = [];
    $fields = ['ip' => '192.0.2.10', 'name' => 'node1.example.com'];
    if (null !== $asked) {
        $fields['storagegroupID'] = $asked;
    }
    [$status] = $register($fields);
    if (200 !== $status || 1 !== count($GLOBALS['saves'])) {
        return null;
    }
    return $GLOBALS['saves'][0]['storagegroupID'] ?? null;
}

// Name order, not id order: the lowest id is not the first one.
$GLOBALS['groups'] = ['5', '3', '9'];

$results[] = check('a group that exists is the one the node joins', 9 === groupFor($register, '9'));
$results[] = check('the lowest group, asked for by id, is used', 3 === groupFor($register, '3'));
$results[] = check('no group asked for: the lowest group', 3 === (int) groupFor($register, null));
$results[] = check('an unknown group id: the lowest group', 3 === (int) groupFor($register, '7'));
$results[] = check('group 0: the lowest group', 3 === (int) groupFor($register, '0'));
$results[] = check('an empty value: the lowest group', 3 === (int) groupFor($register, ''));
$results[] = check('a value that is not digits only ("9abc"): the lowest group', 3 === (int) groupFor($register, '9abc'));
$results[] = check('a negative id: the lowest group', 3 === (int) groupFor($register, '-9'));

// No group at all is still refused, whatever was asked for.
$GLOBALS['groups'] = [];
$GLOBALS['saves'] = [];
[$status] = $register(['ip' => '192.0.2.10', 'storagegroupID' => '9']);
$results[] = check("no storage group still answers 409 (got $status)", 409 === $status && [] === $GLOBALS['saves']);

$failed = count(array_filter($results, function ($r) {
    return !$r;
}));
printf("\n%d passed, %d failed\n", count($results) - $failed, $failed);
exit($failed > 0 ? 1 : 0);
