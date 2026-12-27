<?php
/**
 * The Hardware Manufacturers page against a real scratch database (#2651).
 *
 * WHAT THIS PINS, through the real page and the real list query:
 *
 *  - the list rows carry the alias count, the rule count and the aliases as
 *    one string, and a search for an alias finds its manufacturer and still
 *    shows every alias of it;
 *  - the Filter button (SearchBuilder) and the column boxes are applied in
 *    SQL (#3324): a rule on Aliases matches any one alias, a negated one
 *    means no alias matches, and a rule on a count or an unknown column is
 *    dropped;
 *  - delete and delete selected refuse a manufacturer that a rule names with
 *    a 409 and the count, and a batch is all or nothing;
 *  - addalias adds to the manufacturer of the URL and refuses a name that a
 *    manufacturer holds;
 *  - deletealias removes only the aliases of the manufacturer of the URL: an
 *    id of another manufacturer's alias is refused and kept;
 *  - the General tab renames, and refuses a name another manufacturer holds.
 *
 * The world: manufacturer 1 DELL INC with aliases `dell` and `dell computer`,
 * manufacturer 2 LENOVO named by one rule of model 1, manufacturer 3 HP with
 * the alias `hewlett packard`.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-manufacturer-page-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGManagerController;
use FOG\Pages\HardwareManufacturerManagement;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware manufacturer page db: FOG_TEST_DSN not set\n";
    exit(0);
}

if ('' !== (string)getenv('HMF_CHILD')) {
    // A refused batch must leave every row. The page answers and exits
    // inside deletemulti(), so the rows are read when the request ends. This
    // is registered before efdBoot() registers the drop of the scratch
    // database: shutdown functions run in the order they were registered.
    register_shutdown_function(
        static function () {
            fwrite(
                STDERR,
                "\nROWS:" . json_encode(
                    $GLOBALS['pdo']
                        ->query('SELECT `hwfName` FROM `hardwareManufacturers` ORDER BY `hwfID`')
                        ->fetchAll(\PDO::FETCH_COLUMN)
                ) . "\n"
            );
        }
    );
}
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
$child = (string)getenv('HMF_CHILD');
$pdo = efdBoot('' === $child ? 'hwmfr' : 'hwmfrchild');
$t = '' === $child ? new FogChecks() : null;

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmfPage extends HardwareManufacturerManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
$pdo->exec(
    "INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES "
    . "(1, 'DELL INC'), (2, 'LENOVO'), (3, 'HP')"
);
$pdo->exec(
    'INSERT INTO `hardwareManufacturerAliases` (`hwaID`, `hwaManufacturerID`, `hwaAlias`) VALUES '
    . "(10, 1, 'dell'), (11, 1, 'dell computer'), (30, 3, 'hewlett packard')"
);
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (1, 2, 'sysversion', 'exact', 'THINKPAD T580')"
);

/**
 * Calls a sub of the page, for the manufacturer of the URL, and returns its
 * sent status and body.
 */
$call = static function ($method, $id, array $post = [], $tab = '') {
    // delete() refuses anything but a POST, and a POST needs its token.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmf-token';
    efdRequest('hardwaremanufacturer', $tab, $post + ['_csrf' => 'hmf-token']);
    // The ids of a bulk call, as filter_input_array() reads them.
    $GLOBALS['filter_input_array_fixture']['remitems'] = $post['remitems'] ?? null;
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = $id;
    $page = new HmfPage();
    try {
        ob_start();
        $page->$method();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body];
    }

    return [0, []];
};
// A child runs one delete selected and prints what the page sent. Route's
// deletemass() answers a refusal itself and ends the request, so the 409 is
// read from a request that is allowed to end.
if ('' !== $child) {
    $ids = array_map('intval', explode(',', $child));
    $call('deletemulti', $ids[0], ['remitems' => $ids]);
    exit(0);
}
$names = static function () use ($pdo) {
    return $pdo->query('SELECT `hwfName` FROM `hardwareManufacturers` ORDER BY `hwfID`')
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$aliasIDs = static function () use ($pdo) {
    return array_map(
        'intval',
        $pdo->query('SELECT `hwaID` FROM `hardwareManufacturerAliases` ORDER BY `hwaID`')
            ->fetchAll(\PDO::FETCH_COLUMN)
    );
};

// The page class resolves, with its object, through the shared constructor.
efdRequest('hardwaremanufacturer', '', []);
$GLOBALS['sub'] = 'edit';
$GLOBALS['id'] = 1;
$page = new HmfPage();
$object = (function () {
    return $this->obj;
})->call($page);
$t->check(
    'the page loads the manufacturer of the URL as its object',
    $object instanceof \FOG\Items\HardwareManufacturer
        && 'DELL INC' === $object->get('name')
);

// The list: the rows of the page's own getList sub, as DataTables asks.
$list = static function ($text, $start = 0, $length = 25, $dir = 'asc', $col = 0, $builder = null, $boxes = []) use ($call) {
    // The page binds an object from the URL id, as the list page of a
    // browser has none. Any real id does: getList() never reads it.
    // $boxes holds the text of a column box by data name; $builder is a
    // SearchBuilder payload (#3324).
    $post = [
        'draw' => 3,
        'start' => $start,
        'length' => $length,
        'search' => ['value' => $text],
        'columns' => array_map(static function ($n) use ($boxes) {
            return [
                'data' => $n,
                'searchable' => 'true',
                'search' => ['value' => $boxes[$n] ?? '']
            ];
        }, ['mainlink', 'aliases', 'aliascount', 'rulecount']),
        'order' => [['column' => $col, 'dir' => $dir]]
    ];
    if (null !== $builder) {
        $post['searchBuilder'] = $builder;
    }
    list($status, $body) = $call('getList', 1, $post);

    return 200 === $status ? $body : ['status' => $status, 'body' => $body];
};
$all = $list('');
$rows = [];
foreach ((array)($all['data'] ?? []) as $row) {
    $rows[(int)$row['id']] = $row;
}
$t->check(
    'list: draw is echoed and the totals are 3, got ' . json_encode([$all['draw'] ?? null, $all['recordsTotal'] ?? null]),
    3 === ($all['draw'] ?? null) && 3 === ($all['recordsTotal'] ?? null)
        && 3 === ($all['recordsFiltered'] ?? null)
);
$t->check(
    'list: DELL has 2 aliases, 0 rules and the aliases in order, got '
    . json_encode($rows[1] ?? null),
    isset($rows[1])
        && 2 === (int)$rows[1]['aliascount'] && 0 === (int)$rows[1]['rulecount']
        && 'dell, dell computer' === $rows[1]['aliases']
);
$t->check(
    'list: LENOVO has 0 aliases and 1 rule, got ' . json_encode($rows[2] ?? null),
    isset($rows[2])
        && 0 === (int)$rows[2]['aliascount'] && 1 === (int)$rows[2]['rulecount']
        && '' === (string)$rows[2]['aliases']
);
$t->check(
    'list: HP has 1 alias and 0 rules, got ' . json_encode($rows[3] ?? null),
    isset($rows[3])
        && 1 === (int)$rows[3]['aliascount'] && 0 === (int)$rows[3]['rulecount']
        && 'hewlett packard' === $rows[3]['aliases']
);
$t->check(
    'list: the name links to the manufacturer node, got ' . json_encode($rows[1]['mainlink'] ?? null),
    isset($rows[1]) && false !== strpos((string)$rows[1]['mainlink'], 'node=hardwaremanufacturer&sub=edit&id=1')
);

// The search, the order and the paging of the sub.
$search = $list;
$found = $search('computer');
$t->check(
    'search: an alias finds its manufacturer only, got ' . json_encode(array_column($found['data'], 'name')),
    [1] === array_map('intval', array_column($found['data'], 'id')) && 1 === (int)$found['recordsFiltered']
);
$t->check(
    'search: the row found by an alias still shows every alias, got '
    . json_encode(array_column($found['data'], 'aliases')),
    ['dell, dell computer'] === array_column($found['data'], 'aliases')
        && [2] === array_map('intval', array_column($found['data'], 'aliascount'))
);
$found = $search('LENO');
$t->check(
    'search: a name finds its manufacturer, got ' . json_encode(array_column($found['data'], 'name')),
    [2] === array_map('intval', array_column($found['data'], 'id'))
);
$found = $search('');
$t->check(
    'search: no text lists all three, got ' . (int)$found['recordsFiltered'],
    3 === (int)$found['recordsFiltered'] && 3 === (int)$found['recordsTotal']
);
$found = $search('100%');
$t->check(
    'search: a LIKE wildcard in the text is a literal, got ' . (int)$found['recordsFiltered'],
    0 === (int)$found['recordsFiltered']
);
$found = $search('', 0, 25, 'desc');
$t->check(
    'order: name descending, got ' . json_encode(array_column($found['data'], 'name')),
    ['LENOVO', 'HP', 'DELL INC'] === array_column($found['data'], 'name')
);
$found = $search('', 0, 25, 'desc', 3);
$t->check(
    'order: rule count descending puts LENOVO first, got ' . json_encode(array_column($found['data'], 'name')),
    'LENOVO' === ($found['data'][0]['name'] ?? '')
);
$found = $search('', 1, 1);
$t->check(
    'paging: start 1 length 1 is HP, total still 3, got ' . json_encode(array_column($found['data'], 'name')),
    ['HP'] === array_column($found['data'], 'name') && 3 === (int)$found['recordsFiltered']
);
$found = $search('', 0, -1);
$t->check('paging: length -1 lists every row', 3 === count($found['data']));

// The Filter button (SearchBuilder) and the column boxes (#3324).
$sbIds = static function (array $found) {
    return [array_map('intval', array_column((array)($found['data'] ?? []), 'id')), (int)($found['recordsFiltered'] ?? -1)];
};
$rule = static function ($data, $condition, $value) {
    return ['origData' => $data, 'condition' => $condition, 'value' => [$value], 'type' => 'string'];
};
$found = $search('');
$t->check(
    'filter types: name and aliases are strings, the counts are not offered, got ' . json_encode($found['_searchtypes'] ?? null),
    ['mainlink' => 'string', 'aliases' => 'string'] === ($found['_searchtypes'] ?? null)
);
$found = $search('', 0, 25, 'asc', 0, ['logic' => 'AND', 'criteria' => [$rule('mainlink', 'starts', 'DELL')]]);
$t->check('filter name starts DELL: DELL INC, filtered 1, got ' . json_encode($sbIds($found)), [[1], 1] === $sbIds($found));
$found = $search('', 0, 25, 'asc', 0, ['logic' => 'AND', 'criteria' => [$rule('aliases', '=', 'hewlett packard')]]);
$t->check('filter alias = hewlett packard: HP, got ' . json_encode($sbIds($found)), [[3], 1] === $sbIds($found));
$found = $search('', 0, 25, 'asc', 0, ['logic' => 'AND', 'criteria' => [$rule('aliases', '!=', 'dell')]]);
$t->check('filter alias != dell: the manufacturers with no alias dell, LENOVO and HP, got ' . json_encode($sbIds($found)), [[3, 2], 2] === $sbIds($found));
$found = $search('', 0, 25, 'asc', 0, ['logic' => 'OR', 'criteria' => [$rule('mainlink', '=', 'LENOVO'), $rule('aliases', 'contains', 'computer')]]);
$t->check('filter OR group: DELL INC and LENOVO, got ' . json_encode($sbIds($found)), [[1, 2], 2] === $sbIds($found));
$found = $search('h', 0, 25, 'asc', 0, ['logic' => 'AND', 'criteria' => [$rule('aliases', 'contains', 'packard')]]);
$t->check('filter AND the search: HP, got ' . json_encode($sbIds($found)), [[3], 1] === $sbIds($found));
foreach (['rulecount', 'hwfID', 'name` OR 1=1 OR `x'] as $bad) {
    $found = $search('', 0, 25, 'asc', 0, ['logic' => 'AND', 'criteria' => [$rule($bad, '=', '0')]]);
    $t->check('filter on unknown column ' . json_encode($bad) . ' is ignored: all 3, got ' . json_encode($sbIds($found)), [[1, 3, 2], 3] === $sbIds($found));
}
$found = $search('', 0, 25, 'asc', 0, null, ['aliases' => 'hewlett']);
$t->check('column box aliases hewlett: HP, got ' . json_encode($sbIds($found)), [[3], 1] === $sbIds($found));

// Delete: a manufacturer that a rule names is a 409 with the count.
list($status, $body) = $call('delete', 2, ['confirmdel' => 1]);
$t->check(
    "delete of LENOVO is 409 with the count (status $status, " . json_encode($body) . ')',
    409 === $status && false !== strpos((string)($body['error'] ?? ''), '1 rule(s) still name')
        && 3 === count($names())
);
foreach (['2' => 'LENOVO', '1,2' => 'DELL and LENOVO (all or nothing)'] as $ids => $who) {
    $env = [
        'HMF_CHILD' => (string)$ids,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
    ];
    foreach (['FOG_TEST_USER', 'FOG_TEST_PASS'] as $var) {
        if (false !== getenv($var)) {
            $env[$var] = (string)getenv($var);
        }
    }
    $out = [];
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    // The child writes its rows to stderr: stdout is the page's answer.
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $t->check(
        "deletemulti of $who is 409 with the count (" . substr($out, 0, 300) . ')',
        false !== strpos($out, '"status":409')
            && false !== strpos($out, '1 rule(s) still name')
    );
    // The rows are read in the child, which has its own scratch database:
    // DELL and every other row are still there after the refused batch.
    $t->check(
        "after the refused batch of $who every row is still in the table (" . substr($err, -120) . ')',
        false !== strpos($err, 'ROWS:["DELL INC","LENOVO","HP"]')
    );
}
list($status, $body) = $call('deletemulti', 1, ['remitems' => []]);
$t->check(
    "deletemulti of nothing is 400 and deletes nothing (status $status)",
    400 === $status && 3 === count($names())
);

// addalias: to the manufacturer of the URL.
list($status, $body) = $call('addaliasPost', 3, ['alias' => 'Hewlett-Packard Co']);
$added = (int)$pdo->query(
    "SELECT COUNT(*) FROM `hardwareManufacturerAliases` WHERE `hwaManufacturerID` = 3"
)->fetchColumn();
$t->check(
    "addalias adds an alias to HP (status $status, " . json_encode($body) . ", HP has $added)",
    201 === $status && 2 === $added
);
list($status, $body) = $call('addaliasPost', 3, ['alias' => 'LENOVO']);
$t->check(
    "addalias of a name a manufacturer holds is refused (status $status, " . json_encode($body) . ')',
    400 === $status && false !== strpos((string)($body['error'] ?? ''), 'manufacturer already has this name')
);
list($status, $body) = $call('addaliasPost', 3, ['alias' => 'dell']);
$t->check(
    "addalias of an alias another manufacturer holds is refused (status $status, " . json_encode($body) . ')',
    in_array($status, [400, 409], true)
);

// Create through the real addPost: an exact duplicate name is a 409, as the
// old Manufacturers page answered. A near duplicate (the same name once white
// space is folded) and a name that an alias holds stay a 400. None adds a row.
$rowsBefore = count($names());
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'LENOVO']);
$t->check(
    "add of an exact duplicate name is exactly 409 (status $status, " . json_encode($body) . ')',
    409 === $status && $rowsBefore === count($names())
);
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'lenovo']);
$t->check(
    "add of a name that differs only in case is exactly 409 (status $status, " . json_encode($body) . ')',
    409 === $status && $rowsBefore === count($names())
);
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'LENOVO  ']);
$t->check(
    "add of the same name with trailing white space is exactly 409, it is trimmed (status $status)",
    409 === $status && $rowsBefore === count($names())
);
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'DELL  INC']);
$t->check(
    "add of a near duplicate (inner white space) is exactly 400 (status $status, " . json_encode($body) . ')',
    400 === $status && $rowsBefore === count($names())
);
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'Hewlett-Packard Co']);
$t->check(
    "add of a name that an alias holds is exactly 400 (status $status, " . json_encode($body) . ')',
    400 === $status && $rowsBefore === count($names())
);
list($status, $body) = $call('addPost', 1, ['hardwaremanufacturer' => 'ACER']);
$t->check(
    "add of a new name is 201 and carries the created object (status $status, " . json_encode($body) . ')',
    201 === $status && $rowsBefore + 1 === count($names()) && isset($body['object'])
);
$pdo->exec("DELETE FROM `hardwareManufacturers` WHERE `hwfName` = 'ACER'");

// deletealias: only the aliases of the manufacturer of the URL.
$before = $aliasIDs();
list($status, $body) = $call('deletealiasPost', 1, ['remitems' => [30]]);
$t->check(
    "deletealias of HP's alias on DELL's URL is 404 and keeps it (status $status, " . json_encode($body) . ')',
    404 === $status && $before === $aliasIDs()
);
list($status, $body) = $call('deletealiasPost', 1, ['remitems' => [10, 30]]);
$t->check(
    "deletealias of DELL's alias 10 and HP's alias 30 removes 10 only (status $status, "
    . json_encode($aliasIDs()) . ')',
    200 === $status && !in_array(10, $aliasIDs(), true) && in_array(30, $aliasIDs(), true)
        && in_array(11, $aliasIDs(), true)
);

// The General tab: rename, and the refusal of a name that is taken.
list($status, $body) = $call(
    'editPost',
    1,
    ['hardwaremanufacturer' => 'DELL TECHNOLOGIES'],
    'hardwaremanufacturer-general'
);
$t->check(
    "rename: DELL INC becomes DELL TECHNOLOGIES (status $status, " . json_encode($body) . ')',
    202 === $status && 'DELL TECHNOLOGIES' === $names()[0]
);
list($status, $body) = $call(
    'editPost',
    1,
    ['hardwaremanufacturer' => 'LENOVO'],
    'hardwaremanufacturer-general'
);
$t->check(
    "rename onto a taken name is exactly 409 and keeps the name (status $status, " . json_encode($body) . ')',
    409 === $status && 'DELL TECHNOLOGIES' === $names()[0]
);

// Delete: a manufacturer no rule names goes, with its aliases.
$pdo->exec("UPDATE `hardwareManufacturers` SET `hwfName` = 'H&P <b>' WHERE `hwfID` = 3");
list($status, $body) = $call('delete', 3, ['confirmdel' => 1]);
$t->check(
    "delete of HP (no rule) is 200 and removes it and its aliases (status $status, " . json_encode($body) . ')',
    200 === $status && ['DELL TECHNOLOGIES', 'LENOVO'] === $names() && !in_array(30, $aliasIDs(), true)
);
// The toast writes the message as text, so the name in it is not escaped.
$t->check(
    'the message names it as typed, got ' . json_encode($body['msg'] ?? null),
    'Successfully deleted: H&P <b>' === ($body['msg'] ?? null)
);
list($status, $body) = $call('deletemulti', 1, ['remitems' => [1]]);
$t->check(
    "deletemulti of DELL (no rule) is 200 (status $status, " . json_encode($body) . ')',
    200 === $status && ['LENOVO'] === $names()
);

$t->finish();
