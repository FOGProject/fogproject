<?php
/**
 * Server Information of a storage node: one card for the server and one table
 * for its network interfaces (#4225).
 *
 * The Information tab of a storage node and the page node=hwinfo are both
 * ServerInfo::index(). This draws it for a full answer, for the answer of an
 * older node, for answers that lack a part, and for a node that does not
 * answer. Only the answer of the node is a stand-in.
 *
 * FOGCore::getHWInfo() makes that answer and ends with exit, so a child
 * process runs it here on the real machine.
 *
 * That a value of the node is escaped is in node-info-escapes.test.php, and
 * the rows of the table in a browser are in server-info-page-js.test.sh.
 *
 * Usage: php tests/server-info-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Base\Page;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\ServerInfo;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('server-info-page');
FogTestHarness::fakeDb();
foreach (['FOG_VERSION' => '1.9.0-beta.5', 'FOG_CHANNEL' => 'Beta', 'FOG_COMMIT' => '', 'FOG_COMMIT_TIME' => ''] as $constant => $value) {
    if (!defined($constant)) {
        define($constant, $value);
    }
}

// Child mode: the answer of this machine. It ends with exit.
if ('--hwinfo' === ($argv[1] ?? '')) {
    FogTestHarness::markVerdict();
    FOGCore::getHWInfo();
}

$user = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
FogTestHarness::setStatic('MACAddress', '_vendorCache', ['00-11-22' => 'A & B', '66-77-88' => '']);
$t = new FogChecks();

/**
 * Server Information of a node that is not in a database.
 */
class SipServerInfo extends ServerInfo
{
    public function __construct(StorageNode $node)
    {
        parent::__construct();
        $this->obj = $node;
    }
}

/**
 * Draws the page.
 *
 * @param mixed $response what the request to the node gives back
 * @param array $fields   the fields of the node that differ
 *
 * @return array [DOMXPath $page, string $html, string[] $messages, string[] $urls]
 */
function sipDraw($response, array $fields = []): array
{
    $requests = new class ($response) {
        /** @var string[] */
        public $urls = [];
        /** @var mixed */
        private $_response;

        public function __construct($response)
        {
            $this->_response = $response;
        }

        public function process($url)
        {
            $this->urls[] = $url;
            return $this->_response;
        }

        // A StorageNode tests its port when its state is read or set.
        public function isAvailable($urls)
        {
            return [true];
        }
    };
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $requests);
    $fields += [
        'id' => 7, 'name' => 'node1', 'ip' => '192.0.2.1', 'webroot' => '/fog/', 'storagegroupID' => 1,
        'path' => '/images', 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p', 'online' => true
    ];
    $node = new StorageNode();
    foreach ($fields as $key => $value) {
        $node->set($key, $value);
    }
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
        (new SipServerInfo($node))->index();
    } catch (\Throwable $e) {
        $messages[] = get_class($e) . ': ' . $e->getMessage();
    } finally {
        $html = (string)ob_get_clean();
        restore_error_handler();
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
    return [new \DOMXPath($doc), $html, $messages, $requests->urls];
}

/**
 * As sipDraw(), for a node that answers this.
 *
 * @param mixed $answer what status/hw.php of the node answers, before JSON
 *
 * @return array as sipDraw()
 */
function sipAnswer($answer): array
{
    return sipDraw([(string)json_encode($answer)]);
}

/**
 * The titles of the cards.
 *
 * @param DOMXPath $page the page
 *
 * @return string[]
 */
function sipCards(\DOMXPath $page): array
{
    $titles = [];
    foreach ($page->query('//div[contains(@class, "card-outline")]//h4') as $title) {
        $titles[] = $title->textContent;
    }
    return $titles;
}

/**
 * The lines of the server card: label => text.
 *
 * @param DOMXPath $page   the page
 * @param int      $column 1 for the left column, 2 for the right one, 0 for both
 *
 * @return array<string, string>
 */
function sipFacts(\DOMXPath $page, int $column = 0): array
{
    $facts = [];
    foreach ($page->query('//div[@class="col-lg-6"]' . ($column ? "[$column]" : '') . '//dt') as $label) {
        $facts[$label->textContent] = $page->query('following-sibling::dd[1]', $label)->item(0)->textContent;
    }
    return $facts;
}

/**
 * The bars: aria-label => [percentage, the class of its color].
 *
 * @param DOMXPath $page the page
 *
 * @return array<string, array>
 */
function sipBars(\DOMXPath $page): array
{
    $bars = [];
    foreach ($page->query('//*[@role="progressbar"]') as $bar) {
        $inner = $page->query('div', $bar)->item(0);
        if (!$bar instanceof \DOMElement || !$inner instanceof \DOMElement) {
            continue;
        }
        $percent = (int)$bar->getAttribute('aria-valuenow');
        $bars[$bar->getAttribute('aria-label')] = 'width: ' . $percent . '%' === $inner->getAttribute('style')
            ? [$percent, $inner->getAttribute('class')]
            : ['the width is not the value'];
    }
    return $bars;
}

/**
 * The rows of the interface table, each as its six texts and its vendor.
 *
 * @param DOMXPath $page the page
 *
 * @return array
 */
function sipRows(\DOMXPath $page): array
{
    $table = $page->query('//table[@id="hwinfo-nic-table"]')->item(0);
    if (!$table instanceof \DOMElement) {
        return ['no table'];
    }
    $rows = [];
    foreach ((array)json_decode($table->getAttribute('data-rows'), true) as $row) {
        $rows[] = [$row['name'], $row['mac'], $row['received'], $row['sent'], $row['errors'], $row['dropped'], $row['vendor']];
    }
    return $rows;
}

$same = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': want ' . json_encode($want) . ', got ' . json_encode($got)), $want === $got);
};

$commit = str_repeat('a1', 20);
$full = [
    'general' => [
        'kernel' => '6.12.1', 'hostname' => 'stor1',
        'uptimeload' => 'Up: 3 days 4 hrs 5 mins Load: 0.10, 0.20, 0.30',
        'cputype' => "GenuineIntel\n", 'cpucount' => "12\n",
        'cpumodel' => "Intel(R) Core(TM) i7-9850H\n", 'cpuspeed' => "2600.000\n", 'cpucache' => "12288 KB\n",
        'totmem' => '30.97 GiB', 'usedmem' => '1.76 GiB', 'freemem' => '11.91 GiB',
        'fogversion' => '1.9.0-beta.5', 'fogchannel' => 'Beta', 'fogcommit' => $commit, 'fogcommittime' => '1700000000',
        'totmembytes' => 33254809600, 'usedmembytes' => 1889785610, 'freemembytes' => 12788215152
    ],
    'filesys' => [
        'totalspace' => '1000.00 GiB', 'usedspace' => '760.00 GiB', 'freespace' => '240.00 GiB',
        'totalbytes' => 1073741824000, 'usedbytes' => 816043786240, 'freebytes' => 257698037760
    ],
    'nic' => [
        'veth1@if2' => 'veth1@if2$$0$$0$$0$$0$$66:77:88:00:00:01',
        'eth0' => 'eth0$$2048$$1024$$3$$4$$00:11:22:33:44:55',
        'eth0.10' => 'eth0.10$$1073741824$$2097152$$5$$6'
    ]
];

// ------------------------------------------------------------- a full answer

list($page, $html, $messages, $urls) = sipAnswer($full);
$same('full: no PHP message', [], $messages);
$same('full: the node is asked once', ['https://192.0.2.1/fog/status/hw.php'], $urls);
$same('full: two cards', ['Server Information', 'Network Interfaces'], sipCards($page));
$same('full: no button in the cards', 0, $page->query('//button | //*[contains(@class, "card-tools")]')->length);
$same(
    'full: the left column',
    [
        'Storage Node' => 'node1',
        'FOG Version' => '1.9.0-RC-Patches · 2023-11-14 · Commit ' . substr($commit, 0, 10),
        'Hostname' => 'stor1',
        'IP' => '192.0.2.1',
        'Kernel' => '6.12.1',
        'Uptime' => '3 days 4 hrs 5 mins',
        'Load' => '0.10, 0.20, 0.30'
    ],
    sipFacts($page, 1)
);
$t->check('full: the version has the link to its commit', false !== strpos($html, '/commit/' . $commit . '"'));
$same(
    'full: the right column',
    [
        'Processor' => 'Intel(R) Core(TM) i7-9850H · 12 CPUs · 2600.000 MHz · 12288 KB cache · GenuineIntel',
        'Memory' => '1.76 GiB used of 30.97 GiB, 11.91 GiB free',
        'Disk' => '760.00 GiB used of 1000.00 GiB, 240.00 GiB free'
    ],
    sipFacts($page, 2)
);
$same(
    'full: the bars',
    ['Memory usage' => [5, 'progress-bar bg-primary'], 'Disk usage' => [76, 'progress-bar bg-warning']],
    sipBars($page)
);
$same(
    'full: a row for each interface, in the order of the node, received first',
    [
        ['veth1@if2', '66:77:88:00:00:01', '0.00 B', '0.00 B', '0', '0', ''],
        ['eth0', '00:11:22:33:44:55', '2.00 KiB', '1.00 KiB', '3', '4', 'A & B'],
        ['eth0.10', '', '1.00 GiB', '2.00 MiB', '5', '6', '']
    ],
    sipRows($page)
);
$heads = [];
foreach ($page->query('//table[@id="hwinfo-nic-table"]//th') as $head) {
    $heads[] = $head->textContent;
}
$same('full: the heads of the table', ['Interface', 'MAC Address', 'Received', 'Sent', 'Errors', 'Dropped'], $heads);

// ------------------------------------------------- the answer of an older node

$old = $full;
foreach (['fogcommit', 'fogcommittime', 'totmembytes', 'usedmembytes', 'freemembytes'] as $key) {
    unset($old['general'][$key]);
}
unset($old['filesys']['totalbytes'], $old['filesys']['usedbytes'], $old['filesys']['freebytes']);
$old['general']['fogversion'] = '1.8.1.300';
$old['nic'] = ['eth0' => 'eth0$$2048$$1024$$3$$4'];
list($page, , $messages) = sipAnswer($old);
$facts = sipFacts($page);
$same('old: no PHP message', [], $messages);
$same('old: the full version', '1.8.1.300', $facts['FOG Version']);
$same('old: the sizes', ['1.76 GiB used of 30.97 GiB, 11.91 GiB free', '760.00 GiB used of 1000.00 GiB, 240.00 GiB free'], [$facts['Memory'], $facts['Disk']]);
$same('old: no bar', [], sipBars($page));
$same('old: the interface has no MAC', [['eth0', '', '2.00 KiB', '1.00 KiB', '3', '4', '']], sipRows($page));

// ------------------------------------------------------------------- the bars

$bars = [
    // used, total => the percentage and color of the disk, or no bar
    'below 75' => [749, 1000, [74, 'success']],
    '75' => [750, 1000, [75, 'warning']],
    'below 90' => [899, 1000, [89, 'warning']],
    '90' => [900, 1000, [90, 'danger']],
    'more than the total' => [5000, 1000, [100, 'danger']],
    'below 0' => [-5, 1000, [0, 'success']],
    'numbers as text' => [' 500 ', "1000\n", [50, 'success']],
    'a total of 0' => [5, 0, null],
    'a total below 0' => [5, -1000, null],
    'a total that is text' => [5, 'many', null],
    'a total that is too large' => [5, '1e999', null],
    'a used value that is no number' => [[1], 1000, null],
    'a total that is true' => [1, true, null]
];
foreach ($bars as $what => list($used, $total, $want)) {
    $answer = $full;
    $answer['filesys']['usedbytes'] = $answer['general']['usedmembytes'] = $used;
    $answer['filesys']['totalbytes'] = $answer['general']['totmembytes'] = $total;
    list($page, , $messages) = sipAnswer($answer);
    $same(
        "bar, $what",
        [
            null === $want ? [] : [
                'Memory usage' => [$want[0], 'progress-bar bg-primary'],
                'Disk usage' => [$want[0], 'progress-bar bg-' . $want[1]]
            ],
            '760.00 GiB used of 1000.00 GiB, 240.00 GiB free',
            []
        ],
        [sipBars($page), sipFacts($page)['Disk'], $messages]
    );
}

// ------------------------------------------------- the uptime and the processor

$general = static function (array $values) use ($full): array {
    list($page, , $messages) = sipAnswer(['general' => $values + $full['general']] + $full);
    return sipFacts($page) + ['messages' => $messages];
};
$facts = $general(['uptimeload' => ' Up: 3 days ']);
$same('uptime: a text with no load shows whole, with no line Load', ['Up: 3 days', false], [$facts['Uptime'], isset($facts['Load'])]);
$processors = [
    'one processor' => [['cpucount' => 1], 'Intel(R) Core(TM) i7-9850H · 1 CPU · 2600.000 MHz · 12288 KB cache · GenuineIntel'],
    'a speed that is no number' => [['cpuspeed' => 'half thumb'], 'Intel(R) Core(TM) i7-9850H · 12 CPUs · half thumb · 12288 KB cache · GenuineIntel'],
    'no value' => [['cpumodel' => '', 'cpucount' => null, 'cpuspeed' => " \n", 'cpucache' => []], 'GenuineIntel']
];
foreach ($processors as $what => list($values, $want)) {
    $facts = $general($values);
    $same("processor, $what", [$want, []], [$facts['Processor'], $facts['messages']]);
}
$facts = $general(['freemem' => '', 'totmem' => null]);
$same('memory: a size that is missing leaves the others', '1.76 GiB used', $facts['Memory']);

// ------------------------------------------------- answers that lack something

$parts = [
    'no filesys' => [array_diff_key($full, ['filesys' => 1]), 'stor1', '', 3],
    'no nic' => [array_diff_key($full, ['nic' => 1]), 'stor1', '760.00 GiB used of 1000.00 GiB, 240.00 GiB free', 0],
    'no general' => [array_diff_key($full, ['general' => 1]), '', '760.00 GiB used of 1000.00 GiB, 240.00 GiB free', 3],
    'an empty object' => [new \stdClass(), '', '', 0],
    'parts that are text' => [['general' => 'a', 'filesys' => 'b', 'nic' => 'c'], '', '', 0],
    'parts that are null' => [['general' => null, 'filesys' => null, 'nic' => null], '', '', 0],
    'a nested array in general' => [['general' => ['hostname' => ['a' => ['b']]]] + $full, '', '760.00 GiB used of 1000.00 GiB, 240.00 GiB free', 3],
    'a value that is true' => [['general' => ['hostname' => true]] + $full, '', '760.00 GiB used of 1000.00 GiB, 240.00 GiB free', 3]
];
foreach ($parts as $what => list($answer, $hostname, $disk, $rows)) {
    list($page, , $messages) = sipAnswer($answer);
    $facts = sipFacts($page);
    $same(
        "$what: the other parts, and no PHP message",
        [['Server Information', 'Network Interfaces'], 'node1', $hostname, $disk, $rows, []],
        [sipCards($page), $facts['Storage Node'], $facts['Hostname'], $facts['Disk'], count(sipRows($page)), $messages]
    );
}
list($page, , $messages) = sipAnswer([
    'nic' => [
        'nested' => ['eth1$$1$$2$$3$$4'],
        'short' => 'eth2$$1$$2$$3',
        'number' => 5,
        'null' => null,
        'spaces' => " eth3 $$ 1024 $$ x $$ 3\n$$ 4 $$ 00:11:22:33:44:55\n"
    ]
] + $full);
$same(
    'nic: only text with five parts is a row, and each part is trimmed',
    [[['eth3', '00:11:22:33:44:55', '1.00 KiB', 'x', '3', '4', 'A & B']], []],
    [sipRows($page), $messages]
);

// ------------------------------------------------- a node that does not answer

$offline = 'Server appears to be offline or unavailable!';
$invalid = 'Invalid Server Information!';
$silent = [
    'offline' => [[(string)json_encode($full)], ['online' => false], $offline],
    'no answer: false' => [false, [], $offline],
    'no answer: an empty list' => [[], [], $offline],
    'no answer: an empty text' => [[''], [], $offline],
    'no answer: false in the list' => [[false], [], $offline],
    'an HTML page' => [['<html><script>alert(1)</script>'], [], $invalid],
    'half an answer' => [['{"general":{'], [], $invalid],
    'a JSON text' => [['"Unauthorized"'], [], $invalid],
    'a JSON list' => [['[1]'], [], $invalid],
    'no such node' => [[(string)json_encode($full)], ['id' => 0, 'name' => ''], $invalid]
];
foreach ($silent as $what => list($response, $fields, $want)) {
    list($page, $html, $messages, $urls) = sipDraw($response, $fields);
    $body = $page->query('//div[@class="card-body"]')->item(0);
    $same(
        "$what: one card with its text, no button and no PHP message",
        [['Server Information'], $want, 0, false, []],
        [sipCards($page), $body ? $body->textContent : null, $page->query('//button')->length, strpos($html, '<script'), $messages]
    );
    if ($fields) {
        $same("$what: the node is not asked", [], $urls);
    }
}

// -------------------------------------------------- the script on both pages

$cwd = (string)getcwd();
chdir(__DIR__ . '/../packages/web/management');
$script = 'js/fog/hwinfo/fog.hwinfo.list.js';
foreach (['hwinfo' => ['', true], 'storagenode' => ['edit', true], 'storagegroup' => ['edit', false]] as $of => list($to, $want)) {
    $GLOBALS['node'] = $of;
    $GLOBALS['sub'] = $to;
    $list = new \ReflectionProperty(Page::class, 'javascripts');
    if (PHP_VERSION_ID < 80100) {
        $list->setAccessible(true);
    }
    $loaded = preg_grep('#' . preg_quote($script, '#') . '#', (array)$list->getValue(new Page()));
    $same("node=$of&sub=$to loads the script: " . json_encode($want), $want ? 1 : 0, count($loaded));
}
chdir($cwd);

// ----------------------------------------------------- what a node answers

$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --hwinfo 2>/dev/null');
$answer = json_decode(substr($out, (int)strpos($out, '{')), true);
$t->check('getHWInfo: it gives JSON', is_array($answer));
$same(
    'getHWInfo: the fields of general, the new ones last',
    [
        'kernel', 'hostname', 'uptimeload', 'cputype', 'cpucount', 'cpumodel', 'cpuspeed', 'cpucache', 'totmem',
        'usedmem', 'freemem', 'fogversion', 'fogchannel', 'fogcommit', 'fogcommittime', 'totmembytes',
        'usedmembytes', 'freemembytes'
    ],
    array_keys($answer['general'] ?? [])
);
$same(
    'getHWInfo: the fields of filesys, the new ones last',
    ['totalspace', 'usedspace', 'freespace', 'totalbytes', 'usedbytes', 'freebytes'],
    array_keys($answer['filesys'] ?? [])
);
$same('getHWInfo: the parts', ['general', 'filesys', 'nic'], array_keys((array)$answer));
$same('getHWInfo: the kernel and the hostname', [php_uname('r'), php_uname('n')], [$answer['general']['kernel'] ?? null, $answer['general']['hostname'] ?? null]);
$t->check('getHWInfo: the uptime and the load are in one text', 1 === preg_match('/\AUp: .+ Load: .+\z/', $answer['general']['uptimeload'] ?? ''));
$sizes = [
    ['general', 'totmem', 'totmembytes'], ['general', 'usedmem', 'usedmembytes'], ['general', 'freemem', 'freemembytes'],
    ['filesys', 'totalspace', 'totalbytes'], ['filesys', 'usedspace', 'usedbytes'], ['filesys', 'freespace', 'freebytes']
];
foreach ($sizes as list($part, $text, $bytes)) {
    $value = $answer[$part][$bytes] ?? null;
    $t->check("getHWInfo: $bytes is a whole number", is_int($value));
    $same("getHWInfo: $text is the same size as text", FogTestHarness::callStatic('FOGBase', 'formatByteSize', [(int)$value]), $answer[$part][$text] ?? null);
}
$t->check('getHWInfo: there is memory', ($answer['general']['totmembytes'] ?? 0) > 0);
$lo = explode('$$', $answer['nic']['lo'] ?? '');
$same('getHWInfo: an interface has its name and six parts', ['lo', 6], [$lo[0], count($lo)]);

$t->finish();
