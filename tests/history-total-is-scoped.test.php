<?php
/**
 * A history tab counts only its own rows as the total (#4078).
 *
 * Route::listem() sets recordsTotal to every row the user can see. A host
 * with no history on a server with 465 log rows then showed "0 entries
 * (filtered from 465 total entries)".
 *
 * Rules pinned, on the login, image and snapin tabs of a host and a group:
 *
 *   - recordsTotal is the count for the tab's own filter;
 *   - a search lowers recordsFiltered and leaves recordsTotal alone;
 *   - recordsTotal is never above the number of rows the user can see;
 *   - the count runs the same SQL as the list's own count, so the site
 *     boundary of a limited user is in both;
 *   - the rest of the answer is the list's own.
 *
 * The real page methods run in a child process, because they end in exit.
 * Only the database and the request body are faked.
 *
 * Usage: php tests/history-total-is-scoped.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

/**
 * Answers the three counts a history list can ask for.
 */
class HistoryFakePdo extends FogFakePdo
{
    /** @var array visible, own and found: the number of rows of each kind */
    public $counts = [];

    /**
     * @param string $sql the statement
     *
     * @return FogFakeStatement
     */
    public function prepare($sql)
    {
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            // The tab's own filter is on one of these three columns.
            $own = preg_match('/WHERE.*`(logHostID|utHostID|stJobID)`\s*(=|IN)\s*[(\'":\d]/s', $sql);
            if (false !== strpos($sql, ' LIKE ')) {
                $this->countValue = $this->counts['found'];
            } elseif ($own) {
                $this->countValue = $this->counts['own'];
            } else {
                $this->countValue = $this->counts['visible'];
            }
        }
        return parent::prepare($sql);
    }
}

/**
 * Serves a fixed request body. php://input is empty under the CLI.
 */
class HistoryRequestBody
{
    /** @var string the request body */
    public static $body = '';

    /** @var resource|null set by PHP */
    public $context;

    /** @var int the read position */
    private $_pos = 0;

    /**
     * @return bool
     */
    public function stream_open()
    {
        return true;
    }

    /**
     * @param int $count the most bytes to return
     *
     * @return string
     */
    public function stream_read($count)
    {
        $chunk = (string)substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    /**
     * @return bool
     */
    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$body);
    }

    /**
     * @return array
     */
    public function stream_stat()
    {
        return [];
    }
}

// --- child mode: one history tab --------------------------------------------

// argv[2] is the scenario as JSON. The child prints the reply, then at
// shutdown one SQL= line with the COUNT statements it ran.
if ('child' === ($argv[1] ?? '')) {
    $case = json_decode($argv[2], true);
    FogTestHarness::boot('history-total-child');
    $db = FogTestHarness::fakeDb();
    $pdo = new HistoryFakePdo();
    $pdo->counts = $case['counts'];
    $pdo->rowCount = 0;
    $db->pdo = $pdo;
    $db->responder = function ($sql) use ($case) {
        if (false !== strpos($sql, 'FROM `snapinJobs`')) {
            return [['sjID' => 11], ['sjID' => 12]];
        }
        if (!$case['limited']) {
            return null;
        }
        // User 3 is in site 7, and sites are in use.
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => 2];
        }
        if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
            return [['siteID' => 7]];
        }
        return null;
    };
    if ($case['limited']) {
        $user = new User();
        $user->set('id', 3)->set('name', 'limited');
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
        $GLOBALS['currentUser'] = $user;
        FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['host.view']]);
        SiteScope::forgetCaches();
    }

    $page = 'group' === $case['node'] ? new GroupManagement() : new HostManagement();
    // Stands in for the loaded host or group: the tabs read these two keys.
    $obj = new class() {
        /**
         * @param string $key the field
         *
         * @return mixed
         */
        public function get($key)
        {
            return 'hosts' === $key ? [1, 2] : 1;
        }
    };
    $prop = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $obj);

    register_shutdown_function(function () use ($pdo) {
        $counts = array_values(preg_grep('/^\s*SELECT\s+COUNT/i', $pdo->log));
        echo "\nSQL=" . json_encode($counts) . "\n";
    });
    HistoryRequestBody::$body = $case['body'];
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'HistoryRequestBody');
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->{$case['method']}();
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

/**
 * Runs one history tab in a child process.
 *
 * @param string $node    'host' or 'group'
 * @param string $method  the page method behind the tab
 * @param array  $counts  visible, own and found row counts
 * @param string $search  the text in the search box
 * @param bool   $limited true for a user limited to site 7
 *
 * @return array [decoded reply, the COUNT statements it ran]
 */
function historyTab($node, $method, array $counts, $search = '', $limited = false)
{
    $column = 'getLoginHist' === $method
        ? 'username'
        : ('getImageHist' === $method ? 'createdBy' : 'details');
    $case = [
        'node' => $node,
        'method' => $method,
        'counts' => $counts,
        'limited' => $limited,
        'body' => http_build_query([
            'draw' => 7,
            'start' => 0,
            'length' => 10,
            'search' => ['value' => $search],
            'columns' => [[
                'data' => $column,
                'searchable' => 'true',
                'orderable' => 'true',
                'search' => ['value' => '']
            ]]
        ])
    ];
    $out = (string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' child ' . escapeshellarg((string)json_encode($case)) . ' 2>/dev/null'
    );
    preg_match('/^(\{.*\})$/m', $out, $reply);
    preg_match('/^SQL=(.*)$/m', $out, $sql);
    return [
        (array)json_decode($reply[1] ?? '', true),
        (array)json_decode($sql[1] ?? '', true)
    ];
}

$tabs = [
    ['host', 'getLoginHist'],
    ['host', 'getImageHist'],
    ['host', 'getSnapinHist'],
    ['group', 'getLoginHist'],
    ['group', 'getImageHist'],
    ['group', 'getSnapinHist']
];
foreach ($tabs as list($node, $method)) {
    $name = "$node $method";

    // A new host on a server with 465 rows.
    list($reply) = historyTab($node, $method, ['visible' => 465, 'own' => 0, 'found' => 0]);
    $t->check(
        "$name: no rows of its own answers a total of 0",
        0 === ($reply['recordsTotal'] ?? null)
        && 0 === ($reply['recordsFiltered'] ?? null)
    );

    // A search: 12 rows of its own, 3 of them match.
    list($reply) = historyTab(
        $node,
        $method,
        ['visible' => 465, 'own' => 12, 'found' => 3],
        'abc'
    );
    $t->check(
        "$name: a search keeps the unsearched total",
        12 === ($reply['recordsTotal'] ?? null)
        && 3 === ($reply['recordsFiltered'] ?? null)
    );
    $t->check(
        "$name: the rest of the answer is the list's own",
        7 === ($reply['draw'] ?? null)
        && [] === ($reply['data'] ?? null)
        && 0 === ($reply['recordsReturned'] ?? null)
        && isset($reply['_lang'], $reply['firstUrl'], $reply['_searchtypes'])
    );

    // The total never goes above what listem() answers.
    list($reply) = historyTab($node, $method, ['visible' => 2, 'own' => 5, 'found' => 0]);
    $t->check(
        "$name: the total is never above the rows the user can see",
        2 === ($reply['recordsTotal'] ?? null)
    );

    // A user limited to one site. With no search, the count and the list's
    // own filtered count must be one and the same statement.
    list(, $sql) = historyTab(
        $node,
        $method,
        ['visible' => 465, 'own' => 12, 'found' => 0],
        '',
        true
    );
    $t->check(
        "$name: the count has the site boundary the list has",
        4 === count($sql)
        && $sql[0] === $sql[2]
        && false !== strpos($sql[0], 'siteHostMembers')
    );
}

$t->finish();
