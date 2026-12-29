<?php
/**
 * A grid that a person can group keeps each group whole (#4303).
 *
 * THE RULE. A grouped list sorts by the grouped column first, so the rows that
 * show the same text must be next to each other after the sort of the server.
 * A column whose text does not follow its sort key has an `order`, or it is
 * false in `_groupable`. This test runs the real grids on a real database, on
 * rows that an older sort put apart.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/grid-groups-stay-whole-db.test.php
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

use FOG\Base\FOGManagerController;
use FOG\Pages\HardwareManufacturerManagement;
use FOG\Pages\HardwareModelManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Pages\NetworkManagement;
use FOG\Pages\SoftwareManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP grid groups stay whole db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$pdo = efdBoot('gridgroups');
$pdo->exec("SET sql_mode = ''");

/**
 * Answers php://input, where the grids read their request.
 */
class GgwBody
{
    /** @var string the body of the request */
    public static $body = '';
    /** @var resource|null */
    public $context;
    /** @var int the read offset */
    private $_pos = 0;

    public function stream_open($path)
    {
        return 'php://input' === $path;
    }
    public function stream_read($count)
    {
        $chunk = substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }
    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$body);
    }
    public function stream_stat()
    {
        return [];
    }
}
class GgwHostPage extends HostManagement
{
    use EfdPageStub;
}
class GgwTaskPage extends TaskManagement
{
    use EfdPageStub;
}
class GgwNetworkPage extends NetworkManagement
{
    use EfdPageStub;
}
class GgwSoftwarePage extends SoftwareManagement
{
    use EfdPageStub;
}
class GgwManufacturerPage extends HardwareManufacturerManagement
{
    use EfdPageStub;
}
class GgwModelPage extends HardwareModelManagement
{
    use EfdPageStub;
}

// ------------------------------------------------------------- the rows
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostSbState`, `hostPingCode`, `hostPingMethod`) VALUES
        (1, 'pc-a', 'enforcing', '0', 'icmp'), (2, 'pc-b', 'zzz', '0', 'tcp'), (3, 'pc-c', '', '0', 'icmp'),
        (4, 'pc-d', 'enforcing', '111', ''), (5, 'pc-e', 'aaa', '0', 'tcp'), (6, 'pc-f', '', NULL, '')"
);
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'zip', 'z'), (90, 'app', 'a')");
$pdo->exec(
    'INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (1, 2, 4), (2, 1, 4), (3, 2, 4), (4, 91, 4), (5, 1, 4), (6, 90, 4)'
);
// Snapins 80 and 95 are deleted, and so are the hosts of jobs 4 and 6.
$pdo->exec(
    'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stSnapinID`, `stState`) VALUES
        (1, 1, 1, 4), (2, 2, 80, 4), (3, 3, 1, 4), (4, 4, 90, 4), (5, 5, 95, 4), (6, 6, 80, 4), (7, 2, 90, 4), (8, 1, 95, 4), (9, 4, 1, 4)'
);
// Hosts 71 and 72 are deleted.
$pdo->exec(
    "INSERT INTO `userTracking` (`utID`, `utHostID`, `utUserName`, `utAction`, `utHostName`) VALUES
        (1, 1, 'u', '1', 'pc-a'), (2, 2, 'u', '1', 'pc-b'), (3, 1, 'u', '0', 'old'), (4, 71, 'u', '1', 'gone'),
        (5, 2, 'u', '0', ''), (6, 72, 'u', '1', ''), (7, 71, 'u', '0', 'gone')"
);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'lab'), (2, 'hall')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'download')");
$pdo->exec(
    "INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) VALUES
        (1, 'a', 'C', 1, '0', 1), (2, 'b', 'S', 1, '1', 1), (3, 'c', 'C', 1, '0', 1), (4, 'd', 'X', 1, '1', 1),
        (5, 'e', 'c', 1, '0', 2), (6, 'f', 'S', 1, '1', 2), (7, 'g', 'A', 1, '0', 2)"
);
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeRegOnly`) VALUES
        (1001, 'a', 44), (1002, 'b', 1), (1003, 'c', -5), (1004, 'd', 2), (1005, 'e', 1), (1006, 'f', 9)"
);
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsOrder`, `tsIcon`) VALUES (1, 'Queued', 1, 'q'), (4, 'Complete', 4, 'c')");
// Tasks 1, 3 and 5 finished before the page kept the time of the change.
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskCreateBy`,
        `taskCreateTime`, `taskCheckIn`, `taskStateChangedTime`) VALUES
        (1, 'a', 1, 4, 1, 'x', '2026-01-01 10:00:00', '2026-01-02 10:00:00', NULL),
        (2, 'b', 2, 4, 1, 'x', '2026-01-01 10:00:00', '2026-01-01 11:00:00', '2026-01-02 10:00:00'),
        (3, 'c', 3, 4, 1, 'x', '2026-01-03 10:00:00', '0000-00-00 00:00:00', '0000-00-00 00:00:00'),
        (4, 'd', 4, 4, 1, 'x', '2026-01-01 10:00:00', '2026-01-01 11:00:00', '2026-01-03 10:00:00'),
        (5, 'e', 5, 4, 1, 'x', '2026-01-02 10:00:00', NULL, NULL)"
);
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (5, 'north'), (60, 'south')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`) VALUES (1, 'win')");
// Sites 3 and 40 do not exist any more. No site and 0 are "All sites".
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msState`, `msSiteID`) VALUES
        (1, 1, 1, 1, 3), (2, 2, 1, 1, NULL), (3, 3, 1, 1, 60), (4, 4, 1, 1, 40), (5, 5, 1, 1, 5), (6, 6, 1, 1, 0)'
);
// Switch by name, by chassis ID, unknown, and nothing heard. VLAN 7 alone, in
// the list only, and with a list.
$switches = [
    ['lldp', 'cc:01', 'sw-1', 10, ''], ['', '', '', null, ''], ['lldp', 'cc:01', '', 7, ''],
    ['lldp', 'aa:09', 'sw-1', 7, '10,20'], ['lldp', '', '', null, '7'], ['', '', '', 100, ''],
    ['lldp', 'cc:01', '', 7, '10,20'], ['lldp', '', '', 10, '']
];
$neighbor = $pdo->prepare(
    'INSERT INTO `hostNetworkNeighbor` (`hnnHostID`, `hnnInterface`, `hnnMAC`, `hnnProtocol`, `hnnChassisID`,'
    . ' `hnnSysName`, `hnnPVID`, `hnnVLANs`, `hnnDate`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
);
$history = $pdo->prepare(
    'INSERT INTO `hostNetworkConnection` (`hncHostID`, `hncInterface`, `hncMAC`, `hncHeard`, `hncChassisID`,'
    . ' `hncSysName`, `hncPVID`, `hncVLANs`, `hncFirstSeen`, `hncLastSeen`) VALUES (1, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
);
foreach ($switches as $i => [$protocol, $chassis, $name, $pvid, $vlans]) {
    $mac = '00:11:22:33:44:5' . $i;
    // Six rows for host 1, and two for the topology of host 2.
    $neighbor->execute([$i < 6 ? 1 : 2, "eth$i", $mac, $protocol, $chassis, $name, $pvid, $vlans]);
    $history->execute(["eth$i", $mac, (int)('' !== $protocol), $chassis, $name, $pvid, $vlans]);
}
// The inventory stores the text with its entities, and an older one without.
$pdo->exec(
    "INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`) VALUES
        (1, 'A&amp;B', 'x2'), (2, 'A&#39;C', 'x1'), (3, 'A&B', 'x1'), (4, 'Zed', 'x3'), (5, 'A&#039;C', 'x9'), (6, 'A&amp;B', 'x0')"
);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'DELL'), (2, 'HP'), (3, 'LENOVO'), (4, 'ACER')");
$pdo->exec("INSERT INTO `hardwareManufacturerAliases` (`hwaManufacturerID`, `hwaAlias`) VALUES (1, 'dell inc'), (3, 'ibm')");
$pdo->exec("INSERT INTO `software` (`swID`, `swName`, `swPackage`) VALUES (1, 'editor', 'editor')");
$pdo->exec('INSERT INTO `softwareAssoc` (`swaHostID`, `swaSoftwareID`) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (5, 1), (6, 1)');
// Two words that the page has no label for: it shows the words.
$pdo->exec(
    "INSERT INTO `softwareStatus` (`sstHostID`, `sstSoftwareID`, `sstStatus`) VALUES
        (1, 1, 'odd'), (2, 1, 'new'), (3, 1, 'odd'), (4, 1, 'new'), (5, 1, 'installed')"
);

// ----------------------------------------------------------- the request
/**
 * The answer of a grid that sorts by the given columns.
 */
$grid = static function (callable $send, array $order): array {
    $request = ['draw' => '1', 'start' => '0', 'length' => '100', 'columns' => [], 'order' => []];
    foreach ($order as $key => $dir) {
        $request['order'][] = ['column' => (string)count($request['columns']), 'dir' => $dir];
        $request['columns'][] = ['data' => $key, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']];
    }
    $request += ['typegroup' => 'all'];
    efdRequest('host', '', $request);
    GgwBody::$body = http_build_query($request);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', GgwBody::class);
    ob_start();
    try {
        return (array)$send();
    } catch (EfdSent $sent) {
        return $sent->body;
    } finally {
        ob_end_clean();
        stream_wrapper_restore('php');
    }
};
$list = static function (string $class): callable {
    return static function () use ($class): array {
        Route::listem($class);
        return (array)json_decode((string)Route::getData(), true);
    };
};
$page = static function (string $class, string $method, string $node = 'host'): callable {
    return static function () use ($class, $method, $node) {
        $GLOBALS['node'] = $node;
        (new $class())->$method();
        return [];
    };
};
// The grids of the sessions end the request, so this is their Site column only.
$sessions = static function (): array {
    parse_str((string)file_get_contents('php://input'), $request);
    return FOGManagerController::complex(
        $request,
        'multicastSessions',
        'msID',
        [['db' => 'msID', 'dt' => 'id'], ImageManagement::sessionSiteColumn()],
        'SELECT `%s` FROM `%s` %s %s %s',
        'SELECT COUNT(`%s`) FROM `%s` %s',
        'SELECT COUNT(`%s`) FROM `%s`'
    );
};
/**
 * The texts of a column in the order of the rows, and once for each group.
 */
$texts = static function (array $answer, string $key): array {
    return array_map(static function ($row) use ($key) {
        return strtolower((string)json_encode($row[$key] ?? ''));
    }, $answer['data'] ?? []);
};
$runs = static function (array $texts): int {
    $runs = 0;
    foreach ($texts as $i => $text) {
        $runs += (int)(0 === $i || $texts[$i - 1] !== $text);
    }
    return $runs;
};

// ---------------------------------------------------------- whole groups
$grids = [
    'the hosts' => [$list('host'), ['sbstate', 'pingstatus']],
    'the snapin tasks' => [$list('snapintask'), ['hostID', 'hostname', 'snapinID', 'snapinname']],
    'the user logins' => [$list('usertracking'), ['hostname']],
    'the scheduled tasks' => [$list('scheduledtask'), ['hostLink', 'type']],
    'the iPXE menu' => [$list('pxemenuoptions'), ['regMenuText']],
    'the recent tasks' => [$page('GgwTaskPage', 'getRecentTasks', 'task'), ['statechanged']],
    'the multicast sessions' => [$sessions, ['sitename']],
    'the network discovery of a host' => [$page('GgwHostPage', 'getNetworkDiscovery'), ['sysName', 'vlan']],
    'the connection history of a host' => [$page('GgwHostPage', 'getNetworkConnectionHistory'), ['switch', 'vlan']],
    'the network topology' => [$page('GgwNetworkPage', 'getnettopology', 'network'), ['switch', 'vlan', 'hostName']],
    'the hosts of a software' => [$page('GgwSoftwarePage', 'getOverviewHostGrid', 'software'), ['status']],
    'the hosts with no hardware model' => [$page('GgwModelPage', 'getUnassignedList', 'hardwaremodel'), ['sysman', 'sysproduct']],
];
foreach ($grids as $what => [$send, $keys]) {
    foreach ($keys as $key) {
        foreach (['asc', 'desc'] as $dir) {
            $answer = $grid($send, [$key => $dir]);
            $shown = $texts($answer, $key);
            $groups = count(array_unique($shown));
            $ok = $groups > 1 && $groups < count($shown) && $groups === $runs($shown);
            $t->check("$what by $key $dir: each group is whole", $ok);
            if (!$ok) {
                echo '  ', $answer['error'] ?? '', implode(' | ', $shown), "\n";
            }
        }
        $t->check("$what can be grouped by $key", true === ($answer['_groupable'][$key] ?? null));
    }
}

// -------------------------------------------------- columns with no group
$none = [
    'host' => ['sbenrollfresh'],
    'snapintask' => ['diff'],
    'scheduledtask' => ['starttime'],
    'powermanagement' => ['id'],
    'grouppowermanagement' => ['id'],
    'hardwaremodelrule' => ['conditions'],
    'inventory' => ['mem'],
    'storagenode' => ['clientload', 'location_url'],
];
foreach ($none as $class => $keys) {
    $groupable = $grid($list($class), [])['_groupable'] ?? [];
    foreach ($keys as $key) {
        $t->check("$class cannot be grouped by $key", false === ($groupable[$key] ?? null));
    }
}
$answer = $grid($page('GgwModelPage', 'getUnassignedList', 'hardwaremodel'), []);
$t->check('the reason of a host with no model is no group', false === ($answer['_groupable']['reason'] ?? null));
Route::$apiRequest = true;
$answer = $grid($list('host'), []);
Route::$apiRequest = false;
$t->check('an API answer has rows and no _groupable', 6 === count($answer['data'] ?? []) && !isset($answer['_groupable']));

// ----------------------------------- the hardware grids sort by each entry
$model = $page('GgwModelPage', 'getUnassignedList', 'hardwaremodel');
$answer = $grid($model, ['sysman' => 'asc', 'sysproduct' => 'desc']);
$pairs = array_map(null, array_column($answer['data'], 'sysman'), array_column($answer['data'], 'sysproduct'));
$t->check('the products sort in their manufacturer', [["A&B", 'x2'], ["A&B", 'x1'], ["A&B", 'x0'], ["A'C", 'x9'], ["A'C", 'x1'], ['Zed', 'x3']] === array_map(
    static function ($pair) {
        return [html_entity_decode($pair[0], ENT_QUOTES), $pair[1]];
    },
    $pairs
));
$names = static function (array $order) use ($grid, $page): array {
    $answer = $grid($page('GgwManufacturerPage', 'getList', 'hardwaremanufacturer'), $order);
    return array_map(static function ($row) {
        return (string)($row['name'] ?? '');
    }, $answer['data'] ?? []);
};
$t->check('an unknown column does not sort', ['ACER', 'DELL', 'HP', 'LENOVO'] === $names(['nothing' => 'desc']));
$t->check('an entry after an unknown one does', ['LENOVO', 'HP', 'DELL', 'ACER'] === $names(['nothing' => 'asc', 'mainlink' => 'desc']));
$t->finish();
