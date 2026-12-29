<?php
/**
 * What a storage node answers is text on the page, never HTML (#4214).
 *
 * THE RISK. Hardware Information printed each value of the node's
 * status/hw.php as it came, so a node could put a script into the page of the
 * user who looks at it. A node with no interface raised PHP warnings. The
 * layout of that page is in server-info-page.test.php (#4225).
 *
 * FOG Version Information printed the name of a storage node the same way, and
 * made the element ID from it. The Version tab of a node printed the HTML that
 * the node sent. The Log Viewer printed the node name.
 *
 * The pages are drawn by their own methods here. Only the answer of the
 * node and the rows of the database are stubs.
 *
 * Usage: php tests/node-info-escapes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Net\FOGURLRequests;
use FOG\Pages\FOGConfigurationPage;
use FOG\Pages\LogViewerManagement;
use FOG\Pages\ServerInfo;
use FOG\Pages\StorageNodeManagement;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-info-escapes');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
// A user who may see every node.
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', (new User())->set('id', 1)->set('name', 'fog'));
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t = new FogChecks();

const NIE_RAW = '<script>alert(1)</script>';
const NIE_ESCAPED = '&lt;script&gt;alert(1)&lt;/script&gt;';

/**
 * Answers every request with one body, and every port test with yes.
 */
class NieRequests extends FOGURLRequests
{
    /** @var mixed the data of the last request */
    public $sent;

    private $_body;

    public function __construct(string $body)
    {
        $this->_body = $body;
    }

    public function process(
        $urls,
        $method = 'GET',
        $data = null,
        $sendAsJSON = false,
        $auth = false,
        $callback = false,
        $file = false,
        $timeout = false,
        $headers = []
    ) {
        $this->sent = $data;
        return [$this->_body];
    }

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        return [true];
    }
}

/**
 * Hardware Information of a node that is not in a database.
 */
class NieServerInfo extends ServerInfo
{
    public function __construct(StorageNode $node)
    {
        parent::__construct();
        $this->obj = $node;
    }
}

/**
 * The edit page of a node that is not in a database.
 */
class NieNodePage extends StorageNodeManagement
{
    public function __construct(StorageNode $node)
    {
        $this->obj = $node;
    }
}

/**
 * Runs $draw and gives its HTML and the PHP messages it raised.
 *
 * @param callable $draw draws the page
 *
 * @return array [string $html, string[] $messages]
 */
function nieDraw(callable $draw): array
{
    $messages = [];
    set_error_handler(
        static function ($no, $message, $file, $line) use (&$messages): bool {
            $messages[] = $message . ' (' . basename($file) . ':' . $line . ')';
            return true;
        },
        // A deprecation of the PHP that runs the test says nothing of the page.
        E_ALL & ~E_DEPRECATED
    );
    ob_start();
    try {
        $draw();
    } catch (\Throwable $e) {
        $messages[] = get_class($e) . ': ' . $e->getMessage();
    } finally {
        $html = (string)ob_get_clean();
        restore_error_handler();
    }
    return [$html, $messages];
}

/**
 * Hardware Information of a node that gives this answer.
 *
 * @param array  $answer what status/hw.php of the node answers
 * @param string $name   the name of the node
 *
 * @return array as nieDraw()
 */
function nieInfo(array $answer, string $name = 'node1'): array
{
    FogTestHarness::setStatic(
        'FOGBase',
        'FOGURLRequests',
        new NieRequests((string)json_encode($answer))
    );
    $node = (new StorageNode())
        ->set('id', 7)
        ->set('name', $name)
        ->set('ip', '192.0.2.1')
        ->set('webroot', '/fog/')
        ->set('storagegroupID', 1)
        ->set('path', '/images')
        ->set('ftppath', '/images')
        ->set('user', 'u')
        ->set('pass', 'p')
        ->set('online', true);
    return nieDraw([new NieServerInfo($node), 'index']);
}

/**
 * The href targets of the collapse links, and the IDs of the collapse blocks.
 *
 * @param string $html the page
 *
 * @return array [string[] $hrefs, string[] $ids]
 */
function nieTargets(string $html): array
{
    preg_match_all('/data-bs-toggle="collapse"[^>]*href="#([^"]*)"/', $html, $hrefs);
    preg_match_all('/<div id="([^"]*)" class="collapse">/', $html, $ids);
    return [$hrefs[1], $ids[1]];
}

/**
 * The rows of the interface table, as the browser reads them.
 *
 * @param string $html the page
 *
 * @return array|null null when the attribute holds no JSON
 */
function nieRows(string $html): ?array
{
    preg_match('/<table id="hwinfo-nic-table"[^>]* data-rows="([^"]*)"/', $html, $found);
    return json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES, 'UTF-8'), true);
}

$general = [
    'kernel', 'hostname', 'uptimeload', 'cputype', 'cpucount', 'cpumodel',
    'cpuspeed', 'cpucache', 'totmem', 'usedmem', 'freemem'
];
$filesys = ['totalspace', 'usedspace', 'freespace'];

// --------------------------------------------- a script in every value

// Each value has its own prefix, so a check names the value that fails.
$hostile = ['general' => [], 'filesys' => [], 'nic' => []];
foreach ($general as $key) {
    $hostile['general'][$key] = $key . NIE_RAW;
}
foreach (['fogversion', 'fogchannel', 'fogcommit', 'fogcommittime'] as $key) {
    $hostile['general'][$key] = $key . NIE_RAW;
}
foreach ($filesys as $key) {
    $hostile['filesys'][$key] = $key . NIE_RAW;
}
$hostile['nic']['nicname' . NIE_RAW] = implode(
    '$$',
    [
        'label' . NIE_RAW, 'rx' . NIE_RAW, 'tx' . NIE_RAW, 'errs' . NIE_RAW,
        'drop' . NIE_RAW, 'mac' . NIE_RAW
    ]
);
list($html, $messages) = nieInfo($hostile, 'nodename' . NIE_RAW);
$t->check('hostile: no raw tag is in the page', false === stripos($html, '<script'));
$t->check('hostile: nothing is escaped twice', false === strpos($html, '&amp;lt;'));
$t->check('hostile: no PHP message: ' . implode('; ', $messages), [] === $messages);
foreach (array_merge($general, $filesys, ['nodename']) as $key) {
    $t->check(
        "hostile: $key shows as text",
        false !== strpos($html, $key . NIE_ESCAPED)
    );
}
$t->check(
    'hostile: the version line shows as text',
    false !== strpos($html, '>FOG Version</dt><dd>fogversion' . NIE_ESCAPED . '</dd>')
);
// The script of the page escapes these: server-info-page-js.test.sh.
$row = nieRows($html)[0] ?? [];
foreach (['name' => 'label', 'received' => 'rx', 'sent' => 'tx', 'errors' => 'errs', 'dropped' => 'drop', 'mac' => 'mac'] as $key => $prefix) {
    $t->check("hostile: $key is whole in the rows", $prefix . NIE_RAW === ($row[$key] ?? null));
}
// e() keeps an entity that is there already, and this one would end the text.
$entity = $hostile;
$entity['nic'] = ['e' => 'e&quot;,&quot;x&quot;:&quot;$$1$$2$$3$$4'];
list($html) = nieInfo($entity);
$t->check('hostile: an entity in a name stays a part of the name', 'e&quot;,&quot;x&quot;:&quot;' === (nieRows($html)[0]['name'] ?? null));

// A node on an older release sends no commit: the other version branch.
$old = $hostile;
unset($old['general']['fogcommit']);
list($html, $messages) = nieInfo($old);
$t->check('no commit: no raw tag is in the page', false === stripos($html, '<script'));
$t->check(
    'no commit: the version shows as text',
    false !== strpos($html, 'fogversion' . NIE_ESCAPED)
);
$t->check('no commit: no PHP message: ' . implode('; ', $messages), [] === $messages);

// ------------------------------------------------- a normal answer

$commit = str_repeat('a1', 20);
$normal = ['general' => [], 'filesys' => [], 'nic' => []];
foreach ($general as $key) {
    $normal['general'][$key] = "$key & more";
}
foreach ($filesys as $key) {
    $normal['filesys'][$key] = "$key 1 GiB";
}
$normal['general'] += [
    'fogversion' => '1.8.0', 'fogchannel' => 'Stable',
    'fogcommit' => $commit, 'fogcommittime' => '1700000000'
];
$normal['nic'] = [
    'eth0' => 'eth0$$2048$$1024$$3$$4$$00:11:22:33:44:55',
    'eth0.10' => 'eth0.10$$2048$$1024$$5$$6'
];
FogTestHarness::setStatic('MACAddress', '_vendorCache', ['00-11-22' => 'A & B']);
list($html, $messages) = nieInfo($normal);
$t->check('normal: no PHP message: ' . implode('; ', $messages), [] === $messages);
$t->check(
    'normal: a text is escaped once',
    false !== strpos($html, '>kernel &amp; more<') && false === strpos($html, '&amp;amp;')
);
$t->check(
    'normal: the version line keeps its link',
    false !== strpos($html, '/commit/' . $commit . '" target="_blank"')
);
$rows = nieRows($html);
$t->check(
    'normal: the MAC keeps its vendor',
    ['00:11:22:33:44:55', 'A & B'] === [$rows[0]['mac'] ?? null, $rows[0]['vendor'] ?? null]
);
$t->check(
    'normal: the sizes and the counts of eth0.10 show',
    ['eth0.10', '2.00 KiB', '1.00 KiB', '5', '6'] === [
        $rows[1]['name'] ?? null, $rows[1]['received'] ?? null, $rows[1]['sent'] ?? null,
        $rows[1]['errors'] ?? null, $rows[1]['dropped'] ?? null
    ]
);

// -------------------------- no interface, and values that are not text

$none = $normal;
$none['nic'] = [];
list($html, $messages) = nieInfo($none);
$t->check('no interface: no PHP message: ' . implode('; ', $messages), [] === $messages);
$t->check(
    'no interface: the network card is there, and is empty',
    false !== strpos($html, 'Network Interfaces') && [] === nieRows($html)
);

$odd = ['general' => [], 'filesys' => [], 'nic' => ['eth9' => ['list']]];
foreach (array_keys($normal['general']) as $key) {
    $odd['general'][$key] = ['list', ['deep' => 1]];
}
foreach ($filesys as $key) {
    $odd['filesys'][$key] = ['object' => 1];
}
list($html, $messages) = nieInfo($odd);
$t->check('not a scalar: no PHP message: ' . implode('; ', $messages), [] === $messages);
$t->check(
    'not a scalar: an empty text shows',
    false !== strpos($html, '>Kernel</dt><dd></dd>')
    && false !== strpos($html, '>Disk</dt><dd></dd>')
    && false === strpos($html, 'Array')
);

list($html, $messages) = nieInfo(['other' => 1]);
$t->check('no part at all: no PHP message: ' . implode('; ', $messages), [] === $messages);
$t->check('no part at all: the page is whole', false !== strpos($html, 'Network Interfaces'));

// ---------------------------- FOG Version Information, the node panels

// The page also prints this server's own version.
foreach (['FOG_VERSION' => '1.8.0', 'FOG_CHANNEL' => 'Stable', 'FOG_COMMIT' => '', 'FOG_COMMIT_TIME' => ''] as $constant => $value) {
    if (!defined($constant)) {
        define($constant, $value);
    }
}
// Only one node and its group are rows here. Every other read has the harness's answer.
$fields = new \ReflectionProperty(StorageNode::class, 'databaseFields');
if (PHP_VERSION_ID < 80100) {
    $fields->setAccessible(true);
}
$allColumns = array_values($fields->getValue(new StorageNode()));
$nodeRow = static function (array $columns) use ($allColumns): array {
    $row = [
        'ngmID' => 7,
        'ngmMemberName' => 'node name' . NIE_RAW,
        'ngmHostname' => '192.0.2.1',
        'ngmWebroot' => '/fog">' . NIE_RAW . '/',
        // Not a NAS: that keeps no logs. dev-branch has no such column.
        'ngmIsExternal' => '0'
    ];
    return $row + array_fill_keys(array_merge($allColumns, $columns), '1');
};
$db->responder = static function ($sql, $params) use ($nodeRow) {
    if (false !== strpos($sql, 'FROM `nfsGroups`')) {
        return ['ngID' => '1', 'ngName' => 'group', 'ngDesc' => '', 'ngTrustedCIDRs' => ''];
    }
    if (false === strpos($sql, 'FROM `nfsGroupMembers`')) {
        return null;
    }
    $row = $nodeRow(FogFakePdo::selectedColumns($sql));
    // load() reads one row, a list query reads a list of rows.
    return false !== strpos($sql, '`ngmID`=:id') ? $row : [$row];
};
$db->pdo->rowCount = 1;
$db->pdo->rowFactory = static function (array $columns, $n) use ($nodeRow) {
    return array_intersect(['ngmID', 'ngID'], $columns) ? $nodeRow($columns) : null;
};
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new NieRequests('[]'));
list($html, $messages) = nieDraw([new FOGConfigurationPage(), 'version']);
$t->check(
    'version page: the node panel is drawn: ' . implode('; ', $messages),
    false !== strpos($html, 'class="kernvers"')
);
$t->check('version page: no raw tag is in the page', false === stripos($html, '<script'));
$t->check(
    'version page: the node name shows as text, once',
    1 === substr_count($html, 'node name' . NIE_ESCAPED)
);
list($hrefs, $ids) = nieTargets($html);
$t->check(
    'version page: the link opens the panel: ' . json_encode([$hrefs, $ids]),
    ['nodekernvers-7'] === $hrefs && $hrefs === $ids
);
$t->check('version page: no stray </dl>', false === strpos($html, '</dl>'));
$t->check(
    'version page: the address of the node stays in its attribute',
    1 === preg_match('/class="kernvers" urlcall="https:[^"<>]*' . preg_quote(NIE_ESCAPED, '/') . '[^"<>]*">/', $html)
);

// ------------------------------------------------------- the Log Viewer

FogTestHarness::setStatic(
    'FOGBase',
    'FOGURLRequests',
    new NieRequests((string)json_encode(['/var/log/nginx/error.log']))
);
list($html, $messages) = nieDraw([new LogViewerManagement(), 'index']);
$t->check(
    'log viewer: the node name shows as text: ' . implode('; ', $messages),
    false !== strpos($html, '<option disabled> ------- node name' . NIE_ESCAPED . ' ------- </option>')
);
$t->check('log viewer: no raw tag is in the page', false === stripos($html, '<script'));

// ------------------------------------------- the Version tab of a node

/**
 * The Version tab of a node that gives this answer.
 *
 * @param string $answer what status/kernelvers.php of the node answers
 * @param bool   $online whether the node is online
 *
 * @return array [string $html, string[] $messages, mixed $sent]
 */
function nieTab(string $answer, bool $online = true): array
{
    $requests = new NieRequests($answer);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $requests);
    $node = (new StorageNode())
        ->set('name', 'nodename' . NIE_RAW)
        ->set('ip', '192.0.2.1')
        ->set('webroot', '/fog/')
        ->set('online', $online);
    $drawn = nieDraw([new NieNodePage($node), 'storagenodeVersion']);
    $drawn[] = $requests->sent;
    return $drawn;
}

list($html) = nieTab('', false);
$t->check(
    'version tab, offline: the node name shows as text',
    false !== strpos($html, 'nodename' . NIE_ESCAPED . ' is not currently online')
    && false === stripos($html, '<script')
);

$row = [];
foreach (['name', 'role', 'version', 'release', 'note', 'role_label', 'installed', 'mtime'] as $key) {
    $row[$key] = $key . NIE_RAW;
}
$answer = [
    'node_vers' => 'vers' . NIE_RAW,
    'node_label' => 'label' . NIE_RAW,
    'node_build' => ['commit' => 'commit' . NIE_RAW, 'date' => 'date' . NIE_RAW],
    'file_lang' => 'lang' . NIE_RAW,
    'rows' => [$row, ['release' => ''] + $row]
];
list($html, $messages, $sent) = nieTab((string)json_encode($answer));
$t->check('version tab: the node is asked for JSON', !isset($sent['ko']));
$t->check('version tab: no raw tag is in the page', false === stripos($html, '<script'));
$t->check('version tab: no PHP message: ' . implode('; ', $messages), [] === $messages);
foreach (['label', 'name', 'role_label', 'version', 'release', 'note', 'installed'] as $key) {
    $t->check("version tab: $key shows as text", false !== strpos($html, $key . NIE_ESCAPED));
}

$answer = [
    'node_vers' => '1.8.1.300',
    'node_label' => '1.8.1-Stable',
    'node_build' => ['commit' => $commit, 'date' => '2026-12-24'],
    'rows' => [
        [
            'name' => 'bzImage', 'role' => 'kernel', 'role_label' => 'FOS Kernel', 'version' => '6.12.1',
            'release' => '20261227', 'note' => '', 'installed' => '2026-12-27 10:00:00'
        ],
        [
            'name' => 'init.xz', 'role' => 'init', 'version' => '', 'release' => '',
            'note' => 'no attr binary', 'installed' => 'the time of the node', 'mtime' => 1798365601
        ]
    ]
];
list($html, $messages) = nieTab((string)json_encode($answer));
$t->check(
    'version tab: the version line has its date and its link: ' . implode('; ', $messages),
    false !== strpos($html, '1.8.1-Stable &middot; 2026-12-24 &middot; Commit <a href="')
    && false !== strpos($html, '/commit/' . $commit . '"')
);
$t->check(
    'version tab: the table has the same heads and cells as before',
    false !== strpos(
        $html,
        '<table id="storagenodeBootFilesTable" class="display table table-bordered table-striped" data-fog-list>'
        . '<thead><tr><th>File</th><th>Role</th><th>Version</th>'
        . '<th>FOS Release</th><th>Installed Date</th></tr></thead><tbody>'
        . '<tr><td>bzImage</td><td>FOS Kernel</td><td>6.12.1</td><td>20261227</td><td data-order="-1">2026-12-27 10:00:00</td></tr>'
        . '<tr><td>init.xz</td><td>FOS Init</td><td><span class="text-muted">not readable</span></td>'
        . '<td><span class="text-muted">no attr binary</span></td><td data-order="1798365601">' . \FOG\Base\FOGCore::formatTime('@1798365601', 'Y-m-d H:i:s') . '</td></tr></tbody></table>'
    )
);

// 1.8.0 and older send node_vers alone.
unset($answer['node_label'], $answer['node_build']);
list($html, $messages) = nieTab((string)json_encode($answer));
$t->check(
    'version tab, an older node: its full number shows: ' . implode('; ', $messages),
    [] === $messages && false !== strpos($html, '<div class="card-body">1.8.1.300</div>')
);
list($html) = nieTab((string)json_encode(['rows' => []] + $answer));
$t->check(
    'version tab, no files: the page says so',
    false !== strpos($html, 'No boot files found. Check FOG_TFTP_PXE_KERNEL_DIR.')
    && false === strpos($html, '<table')
);

$bad = [
    'an HTML page' => '<div>raw' . NIE_RAW . '</div>',
    'nothing' => '',
    'a JSON text' => (string)json_encode('raw' . NIE_RAW),
    'JSON without rows' => (string)json_encode(['bzImage' => 'raw' . NIE_RAW]),
    'rows that are no list' => (string)json_encode(['rows' => 'raw' . NIE_RAW])
];
foreach ($bad as $what => $body) {
    list($html, $messages) = nieTab($body);
    $t->check(
        "version tab, $what: a line of text, and not the answer: " . implode('; ', $messages),
        [] === $messages && false === strpos($html, 'raw')
        && false !== strpos($html, 'Storage Node did not return boot file information')
    );
}
$odd = ['node_vers' => ['a'], 'node_label' => ['a'], 'node_build' => 'x', 'rows' => ['text', 5, null, ['name' => ['a']]]];
list($html, $messages) = nieTab((string)json_encode($odd));
$t->check(
    'version tab, values that are not text: no PHP message: ' . implode('; ', $messages),
    [] === $messages && false === strpos($html, 'Array')
);

$t->finish();
