<?php
/**
 * The disk health history (#2354): the table, the task type, the retention
 * entry, the report validator and the host page's Disk Health tab.
 *
 * FOS reads SMART on a deploy, a capture and the Disk Diagnostics task, and reports
 * one row per disk. This slice holds everything on the server except the
 * report endpoint. What is pinned, and why each half can fail silently:
 *
 *   - THE SCHEMA STEP AND ITS TWO MANIFESTS. The step, schema-expected.php
 *     and schema-constraints.php are three hand-kept copies of one table. A
 *     column that drifts is a report that fails to save, with no error on
 *     the host page.
 *   - THE TASK TYPE SEED. ttID 28 must be a Basic task, offered on a host
 *     and on a group. Rendered through the real accordion, with a fake
 *     database that answers from the seed in the schema step.
 *   - THE VALIDATOR. The report endpoint has no credential, so
 *     HostDiskHealth::validate() decides what reaches the table. It keeps
 *     "the drive did not report it" (null) apart from a reading of 0.
 *   - THE ENDPOINT. HostManagement::getDiskHealth() runs for real, in a
 *     child process because jsonSend() exits, against a fake database that
 *     honors the WHERE and ORDER BY it is sent. Another host's rows must
 *     never appear, whatever the request says.
 *   - RETENTION. The registry entry must name real columns, and the sweep
 *     must age the table by them.
 *
 * Usage: php tests/disk-health-history.test.php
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

use FOG\Audit\Retention;
use FOG\Auth\Authorization;
use FOG\Items\HostDiskHealth;
use FOG\Items\TaskType;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$web = $root . '/packages/web';

/**
 * Fold PHP string concatenation away, so a multi-line SQL string reads as one.
 *
 * @param string $src the PHP source
 *
 * @return string
 */
function foldConcat($src)
{
    return preg_replace('/"\s*\.\s*"/', '', $src);
}

/**
 * The text of schema step 510, concatenation folded.
 *
 * @param string $web the web root
 *
 * @return string
 */
function stepDiskHealth($web)
{
    $src = (string)file_get_contents($web . '/commons/schema.php');
    $at = strpos($src, "\n// 510\n");
    return false === $at ? '' : foldConcat(substr($src, $at));
}

/**
 * A fake PDO that answers hostDiskHealth selects from a fixture and honors
 * the WHERE on the host and the ORDER BY it is sent, and answers taskTypes
 * selects from the rows seeded by the schema step.
 */
class DiskHealthFakePdo extends FogFakePdo
{
    /** @var array hostDiskHealth rows, keyed by column name */
    public $health = [];

    /** @var array taskTypes rows, keyed by column name */
    public $types = [];

    public function prepare($sql)
    {
        $this->log[] = $sql;
        if (false !== strpos($sql, '`taskTypes`')
            && !preg_match('/^\s*SELECT\s+COUNT/i', $sql)
        ) {
            $rows = $this->types;
            if (preg_match('/`ttIsAccess` IN \(([^)]*)\)/', $sql, $m)) {
                $allowed = array_map(
                    function ($v) {
                        return trim($v, " '");
                    },
                    explode(',', $m[1])
                );
                $rows = array_filter(
                    $rows,
                    function ($r) use ($allowed) {
                        return in_array($r['ttIsAccess'], $allowed, true);
                    }
                );
            }
            return new FogFakeStatement(array_values($rows));
        }
        if (false === strpos($sql, '`hostDiskHealth`')) {
            return parent::prepare($sql);
        }
        $rows = $this->health;
        if (preg_match('/`hdhHostID` = (\d+)/', $sql, $m)) {
            $rows = array_filter(
                $rows,
                function ($r) use ($m) {
                    return (int)$r['hdhHostID'] === (int)$m[1];
                }
            );
        }
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            return new FogFakeStatement(
                [[0 => count($rows), 'cnt' => count($rows)]]
            );
        }
        if (preg_match('/ORDER BY `(\w+)`\s+(ASC|DESC)/', $sql, $m)) {
            usort(
                $rows,
                function ($a, $b) use ($m) {
                    $cmp = strcmp((string)$a[$m[1]], (string)$b[$m[1]]);
                    return 'DESC' === $m[2] ? -$cmp : $cmp;
                }
            );
        }
        return new FogFakeStatement(array_values($rows));
    }
}

/**
 * The in-memory hostDiskHealth table the retention sweep runs against.
 */
class DiskHealthTable
{
    /** @var array<int, array<string, mixed>> */
    private $_rows = [];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get()
    {
        return $this->_rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows the rows now in the table
     *
     * @return void
     */
    public function set(array $rows)
    {
        $this->_rows = $rows;
    }
}

/**
 * Serves a fixed body for php://input and everything else as normal.
 */
class DiskHealthInputWrapper
{
    public static $body = '';
    public $context;
    private $_fp;
    private $_pos = 0;
    private $_fixed = false;

    public function stream_open($path, $mode, $options, &$opened)
    {
        if ('php://input' === $path) {
            $this->_fixed = true;
            return true;
        }
        stream_wrapper_restore('php');
        $this->_fp = fopen($path, $mode);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', __CLASS__);
        return false !== $this->_fp;
    }

    public function stream_read($count)
    {
        if ($this->_fixed) {
            $chunk = substr(self::$body, $this->_pos, $count);
            $this->_pos += strlen($chunk);
            return $chunk;
        }
        return fread($this->_fp, $count);
    }

    public function stream_eof()
    {
        return $this->_fixed
            ? $this->_pos >= strlen(self::$body)
            : feof($this->_fp);
    }

    public function stream_stat()
    {
        return [];
    }
}

/**
 * The hostDiskHealth rows the endpoint test runs against.
 *
 * @return array
 */
function diskHealthFixture()
{
    $row = function ($id, $host, $date, array $over = []) {
        return array_merge(
            [
                'hdhID' => $id,
                'hdhHostID' => $host,
                'hdhDate' => $date,
                'hdhDisk' => '/dev/sda',
                'hdhModel' => 'Model ' . $id,
                'hdhSerial' => 'SER' . $id,
                'hdhResult' => 'passed',
                'hdhTempC' => 35,
                'hdhWearPct' => 0,
                'hdhMediaErrors' => 0,
                'hdhReallocated' => 0,
                'hdhPending' => 0,
                'hdhPowerOnHours' => 1200,
                'hdhSelfTest' => 'passed',
                'hdhSource' => 'deploy',
            ],
            $over
        );
    };
    return [
        $row(1, 7, '2026-11-01 10:00:00', [
            'hdhModel' => '<b>WD</b> "Blue"',
            'hdhSerial' => '<img src=x onerror=alert(1)>',
        ]),
        $row(2, 7, '2026-12-01 09:00:00', [
            'hdhResult' => 'hot',
            'hdhTempC' => 71,
            'hdhWearPct' => null,
            'hdhMediaErrors' => null,
            'hdhReallocated' => null,
            'hdhPending' => null,
            'hdhPowerOnHours' => null,
            'hdhSelfTest' => '',
            'hdhSource' => 'diagnostics',
        ]),
        $row(3, 7, '2026-11-15 08:00:00', [
            'hdhResult' => 'failing',
            'hdhSelfTest' => 'aborted',
        ]),
        $row(4, 7, '2026-11-20 08:00:00', ['hdhResult' => 'something-new']),
        $row(5, 9, '2026-11-25 08:00:00', ['hdhModel' => 'OTHER HOST DISK']),
    ];
}

// ---------------------------------------------------------------------------
// Child mode: run getDiskHealth() for one host and print its JSON.
// ---------------------------------------------------------------------------
if ('child' === ($argv[1] ?? '')) {
    FogTestHarness::boot('disk-health-child');
    $db = FogTestHarness::fakeDb();
    $pdo = new DiskHealthFakePdo();
    $pdo->health = diskHealthFixture();
    $db->pdo = $pdo;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'DiskHealthInputWrapper');
    DiskHealthInputWrapper::$body = (string)($argv[3] ?? '');

    $page = new HostManagement();
    $host = new class((int)$argv[2]) {
        private $_id;

        public function __construct($id)
        {
            $this->_id = $id;
        }

        public function get($key)
        {
            return 'id' === $key ? $this->_id : null;
        }
    };
    $ref = new \ReflectionObject($page);
    while ($ref && !$ref->hasProperty('obj')) {
        $ref = $ref->getParentClass();
    }
    $prop = $ref->getProperty('obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $host);
    // The endpoint ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->getDiskHealth();
    FogTestHarness::verdict(0);
}

FogTestHarness::boot('disk-health-history');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

// ---------------------------------------------------------------------------
// 1. The schema step and the two manifests agree.
// ---------------------------------------------------------------------------
$step = stepDiskHealth($web);
$system = (string)file_get_contents($web . '/src/Base/System.php');
// At least 510: a later step raises FOG_SCHEMA, and tests/schema-gate pins
// that it equals the highest step label.
$t->check(
    'FOG_SCHEMA is 510 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 510
);
$t->check('schema.php carries a step 510', '' !== $step);

$created = '';
if (preg_match(
    '/"(CREATE TABLE IF NOT EXISTS `hostDiskHealth` \(.*?ROW_FORMAT=DYNAMIC)"/s',
    $step,
    $m
)) {
    $created = $m[1];
}
$t->check('step 510 creates hostDiskHealth', '' !== $created);

$manifest = require $web . '/commons/schema-expected.php';
$entry = $manifest['tables']['hostDiskHealth'] ?? null;
$t->check('schema-expected.php lists hostDiskHealth', is_array($entry));
$t->check(
    'the manifest create string equals the step text',
    is_array($entry) && '' !== $created && $entry['create'] === $created
);
$stepColumns = [];
if (preg_match_all('/`(hdh\w+)` ([^,]+?),(?= `|\s*PRIMARY)/', $created, $mm)) {
    // The manifest leaves AUTO_INCREMENT to the create string.
    $stepColumns = array_combine(
        $mm[1],
        str_replace(' AUTO_INCREMENT', '', $mm[2])
    );
}
$t->check(
    'the manifest column list matches the step, in order (20 columns)',
    is_array($entry)
        && 20 === count($stepColumns)
        && array_keys($stepColumns) === array_keys($entry['columns'])
        && $stepColumns === $entry['columns']
);
$t->check(
    'a numeric reading is nullable, so null stays apart from 0',
    is_array($entry)
        && 'smallint(6) DEFAULT NULL' === $entry['columns']['hdhTempC']
        && 'smallint(6) DEFAULT NULL' === $entry['columns']['hdhWearPct']
        && 'bigint(20) unsigned DEFAULT NULL' === $entry['columns']['hdhMediaErrors']
        && 'int(10) unsigned DEFAULT NULL' === $entry['columns']['hdhPowerOnHours']
);
$t->check(
    'the table is indexed on host and date',
    false !== strpos($created, 'KEY `hdhHostDate` (`hdhHostID`,`hdhDate`)')
);

$map = require $web . '/commons/schema-constraints.php';
$host = $task = null;
foreach ($map as $c) {
    if (!is_array($c) || 'hostDiskHealth' !== ($c['child'] ?? '')) {
        continue;
    }
    if ('hdhHostID' === $c['column']) {
        $host = $c;
    }
    if ('hdhTaskID' === $c['column']) {
        $task = $c;
    }
}
$t->check(
    'hdhHostID is a CASCADE satellite of hosts, in group 14',
    null !== $host
        && 'hosts' === $host['parent']
        && 'satellite' === $host['class']
        && 'CASCADE' === $host['action']
        && true === $host['enabled']
        && 14 === $host['group']
);
$t->check(
    'hdhTaskID is an audit reference to tasks, with no constraint',
    null !== $task
        && 'tasks' === $task['parent']
        && 'audit' === $task['class']
        && 'none' === $task['action']
);

// ---------------------------------------------------------------------------
// 2. The retention setting is created by the step, and the registry names it.
// ---------------------------------------------------------------------------
$t->check(
    'step 510 inserts FOG_DISKHEALTH_RETENTION_DAYS with default 0',
    1 === preg_match(
        "/INSERT IGNORE INTO `globalSettings`.*?\('FOG_DISKHEALTH_RETENTION_DAYS',"
        . "'[^']*(?:''[^']*)*','0','Logging Settings'\)/s",
        $step
    )
);
$registry = Retention::coreRegistry();
$t->check(
    'hostDiskHealth is in the retention registry with its setting and columns',
    isset($registry['hostDiskHealth'])
        && 'FOG_DISKHEALTH_RETENTION_DAYS' === $registry['hostDiskHealth']['setting']
        && 'hdhDate' === $registry['hostDiskHealth']['date']
        && 'hdhID' === $registry['hostDiskHealth']['id']
);
$t->check(
    'the registry date and id columns exist in the table',
    isset($registry['hostDiskHealth'], $entry['columns'])
        && isset($entry['columns'][$registry['hostDiskHealth']['date'] ?? ''])
        && isset($entry['columns'][$registry['hostDiskHealth']['id'] ?? ''])
);

// The sweep, run for real against an in-memory table.
$days = '30';
// The table lives on an object so the responder and the check share it.
$state = new DiskHealthTable();
$responder = function ($sql, $params) use (&$days, $state, $db) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => 'FOG_DISKHEALTH_RETENTION_DAYS', 'settingValue' => $days]];
    }
    if (false !== strpos($sql, '`auditLog`') && 0 === strpos($sql, 'INSERT')) {
        return null;
    }
    if (false === strpos($sql, '`hostDiskHealth`')) {
        return null;
    }
    $old = array_filter($state->get(), function ($r) use ($params, $sql) {
        return false !== strpos($sql, '`hdhDate` < :cutoff')
            && $r['hdhDate'] < $params[':cutoff']
            && (!isset($params[':maxid']) || $r['hdhID'] <= $params[':maxid']);
    });
    if (0 === strpos($sql, 'SELECT COUNT(*)')) {
        return [
            'c' => count($old),
            'm' => count($old) ? max(array_column($old, 'hdhID')) : null,
        ];
    }
    if (0 === strpos($sql, 'DELETE')) {
        $gone = array_column($old, 'hdhID');
        $state->set(
            array_filter($state->get(), function ($r) use ($gone) {
                return !in_array($r['hdhID'], $gone, true);
            })
        );
        $db->affected = count($gone);
        return [];
    }
    return null;
};
$db->responder = $responder;
$state->set([
    ['hdhID' => 1, 'hdhDate' => gmdate('Y-m-d H:i:s', time() - 40 * 86400)],
    ['hdhID' => 2, 'hdhDate' => gmdate('Y-m-d H:i:s', time() - 10 * 86400)],
]);
$db->nextInsertId = 1;
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$out = Retention::sweep();
$t->check(
    'a 30 day window removes the 40 day old report and keeps the 10 day old one',
    [2] === array_column($state->get(), 'hdhID')
        && 1 === ($out['hostDiskHealth'] ?? null)
);
$db->responder = null;

// ---------------------------------------------------------------------------
// 3. The Disk Diagnostics task type: seeded as Basic, offered to host and group.
// ---------------------------------------------------------------------------
$t->check(
    'TaskType::DISK_DIAGNOSTICS is 28',
    28 === (new \ReflectionClassConstant(TaskType::class, 'DISK_DIAGNOSTICS'))
        ->getValue()
);

$seed = null;
if (preg_match(
    "/INSERT IGNORE INTO `taskTypes` \(`ttID`,`ttName`,`ttDescription`,`ttIcon`,"
    . "`ttKernel`,`ttKernelArgs`,`ttType`,`ttIsAdvanced`,`ttIsAccess`\) VALUES "
    . "\(28,'((?:[^']|'')*)','((?:[^']|'')*)','([^']*)','([^']*)','([^']*)',"
    . "'([^']*)','([^']*)','([^']*)'\)/",
    $step,
    $m
)) {
    $seed = [
        'ttID' => 28,
        'ttName' => str_replace("''", "'", $m[1]),
        'ttDescription' => str_replace("''", "'", $m[2]),
        'ttIcon' => $m[3],
        'ttKernel' => $m[4],
        'ttKernelArgs' => $m[5],
        'ttType' => $m[6],
        'ttIsAdvanced' => $m[7],
        'ttIsAccess' => $m[8],
        'ttInitrd' => '',
    ];
}
$t->check('step 510 seeds taskTypes row 28', null !== $seed);
$t->check(
    'the row is named, runs mode=diskdiag, is Basic and offered to both',
    null !== $seed
        && 'Disk Diagnostics' === $seed['ttName']
        && 'mode=diskdiag' === $seed['ttKernelArgs']
        && 'fog' === $seed['ttType']
        && '0' === $seed['ttIsAdvanced']
        && 'both' === $seed['ttIsAccess']
        && preg_match(
            '/^varchar\((\d+)\)/',
            $manifest['tables']['taskTypes']['columns']['ttName'],
            $width
        )
        && strlen($seed['ttName']) <= (int)$width[1]
);
$css = (string)file_get_contents($web . '/management/css/font-awesome.min.css');
$t->check(
    'the icon is a name the vendored Font Awesome has',
    null !== $seed
        && 1 === preg_match(
            '/\.fa-' . preg_quote($seed['ttIcon'], '/') . '[,:{ ]/',
            $css
        )
);

$pdo = new DiskHealthFakePdo();
$pdo->types = null === $seed ? [] : [$seed];
$db->pdo = $pdo;
// The accordion offers only the types the signed-in role may start.
FogTestHarness::setStatic('Authorization', '_taskTypes', [28 => 'Disk Diagnostics']);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [777 => ['*']]);
FogTestHarness::setStatic(
    'Authorization',
    'FOGUser',
    new class {
        public function isValid()
        {
            return true;
        }

        public function get($key = '')
        {
            return 777;
        }
    }
);
$anchor = static function ($TaskType) {
    return '<a class="taskitem" data-type="' . $TaskType->id . '"></a>';
};
foreach ([
    'host' => [new HostManagement(), ['host', 'both']],
    'group' => [new GroupManagement(), ['group', 'both']],
] as $who => list($page, $access)) {
    $render = new \ReflectionMethod(get_class($page), 'taskTypeAccordion');
    $render->setAccessible(true);
    $html = $render->invoke($page, $access, $anchor, 'probe', '', '');
    $basicAt = strpos($html, 'probeBasic');
    $advAt = strpos($html, 'probeAdvanced');
    $itemAt = strpos($html, 'data-type="28"');
    $t->check(
        "type 28 is in the Basic tasks pane of the $who accordion",
        false !== $itemAt
            && false !== $basicAt
            && false !== $advAt
            && $basicAt < $itemAt
            && $itemAt < $advAt
    );
}

// ---------------------------------------------------------------------------
// 4. The report validator.
// ---------------------------------------------------------------------------
$good = [
    'source' => 'deploy',
    'disk' => '/dev/nvme0n1',
    'result' => 'passed',
    'model' => 'Samsung SSD 980 PRO 1TB',
    'serial' => 'S5GXNX0T123456A',
    'firmware' => '5B2QGXA7',
    'wwn' => '0x002538b1234567ab',
    'protocol' => 'NVMe',
    'sizebytes' => '1000204886016',
    'tempc' => '38',
    'wearpct' => '3',
    'mediaerrors' => '0',
    'reallocated' => '',
    'pending' => '',
    'poweronhours' => '4210',
    'selftest' => 'passed',
];
$row = [];
$bad = HostDiskHealth::validate($good, $row);
$t->check('a complete report is accepted', '' === $bad);
$t->check(
    'the row carries the values, by common name',
    'deploy' === $row['source']
        && '/dev/nvme0n1' === $row['disk']
        && 'NVMe' === $row['protocol']
        && 1000204886016 === $row['sizebytes']
        && 38 === $row['tempc']
        && 3 === $row['wearpct']
        && 4210 === $row['poweronhours']
        && 'passed' === $row['selftest']
        && 'Samsung SSD 980 PRO 1TB' === $row['model']
);
$t->check(
    'a reading of 0 stays 0 and an empty field becomes null',
    0 === $row['mediaerrors']
        && null === $row['reallocated']
        && null === $row['pending']
);
$bad = HostDiskHealth::validate(
    ['source' => 'diagnostics', 'result' => 'unknown'],
    $row
);
$t->check(
    'a report with only the required fields is accepted, every number null',
    '' === $bad
        && null === $row['tempc']
        && null === $row['sizebytes']
        && '' === $row['disk']
        && '' === $row['protocol']
        && '' === $row['selftest']
);

$refused = [
    ['source', 'upload', 'a source outside the list'],
    ['source', '', 'an empty source'],
    ['source', 'DEPLOY', 'a source in the wrong case'],
    ['result', 'ok', 'a result outside the list'],
    ['result', '', 'an empty result'],
    ['protocol', 'SATA', 'a protocol outside the list'],
    ['selftest', 'pass', 'a self-test outcome outside the list'],
    ['selftest', 'Aborted', 'a self-test outcome in the wrong case'],
    ['disk', 'sda', 'a disk with no /dev/ prefix'],
    ['disk', '/dev/sda; rm -rf /', 'a disk with shell characters'],
    ['disk', '/dev/' . str_repeat('a', 59), 'a disk name over the cap'],
    ['sizebytes', '-1', 'a negative size'],
    ['sizebytes', '12.5', 'a decimal size'],
    ['sizebytes', '1e9', 'an exponent size'],
    ['sizebytes', ' 5', 'a size with a space'],
    ['sizebytes', str_repeat('9', 19), 'a size over eighteen digits'],
    ['tempc', 'hot', 'a temperature that is not a number'],
    ['tempc', '1001', 'a temperature over the cap'],
    ['tempc', '-101', 'a temperature under the floor'],
    ['wearpct', '256', 'a wear over 255'],
    ['wearpct', '-1', 'a negative wear'],
    ['mediaerrors', 'x', 'a non-numeric media error count'],
    ['reallocated', '1,5', 'a reallocated count with a comma'],
    ['pending', '0x10', 'a hex pending count'],
    ['poweronhours', '4294967296', 'power-on hours over the column'],
];
foreach ($refused as list($field, $value, $what)) {
    $bad = HostDiskHealth::validate(array_merge($good, [$field => $value]), $row);
    $t->check(
        "$what is refused, naming $field, and builds no row",
        $field === $bad && [] === $row
    );
}
$bad = HostDiskHealth::validate(array_merge($good, ['tempc' => '-20']), $row);
$t->check('a negative temperature inside the range is accepted', '' === $bad && -20 === $row['tempc']);
$bad = HostDiskHealth::validate(
    array_merge(
        $good,
        ['wearpct' => '255', 'poweronhours' => '4294967295', 'tempc' => '1000']
    ),
    $row
);
$t->check('values exactly at the caps are accepted', '' === $bad);
$bad = HostDiskHealth::validate(array_merge($good, ['tempc' => ['1']]), $row);
$t->check('an array where a number belongs is refused', 'tempc' === $bad);

$bad = HostDiskHealth::validate(
    array_merge(
        $good,
        [
            'model' => "Evil\x00\x1b[31m Model\n\t" . str_repeat('M', 100),
            'serial' => "  S\x7fN  ",
            'firmware' => str_repeat('F', 80),
            'wwn' => str_repeat('0', 80),
        ]
    ),
    $row
);
$t->check(
    'text is kept but stripped of control characters, and cut to the column',
    '' === $bad
        && 64 === strlen($row['model'])
        && 0 === preg_match('/[\x00-\x1F\x7F]/', $row['model'])
        && 0 === strpos($row['model'], 'Evil[31m Model')
        && 'SN' === $row['serial']
        && 32 === strlen($row['firmware'])
        && 32 === strlen($row['wwn'])
);
$t->check(
    'cleanText drops bytes that are not UTF-8 and 4 byte characters',
    'ab' === HostDiskHealth::cleanText("a\xffb", 64)
        && 'ab' === HostDiskHealth::cleanText("a\u{1F600}b", 64)
        && "caf\u{e9}" === HostDiskHealth::cleanText("caf\u{e9}", 64)
        && 3 === mb_strlen(HostDiskHealth::cleanText(str_repeat("\u{e9}", 9), 3))
        && '' === HostDiskHealth::cleanText(['x'], 64)
);

// refusal(): the guards that sit in front of the validator. The endpoint test
// (tests/disk-health-endpoint.test.php) runs the whole path; these stubs reach
// the host and task guards on their own, which the endpoint's lookups cannot,
// because an unknown MAC never loads a task there.
$stub = function ($valid, array $data = []) {
    return new class($valid, $data) {
        private $_valid;
        private $_data;

        public function __construct($valid, $data)
        {
            $this->_valid = $valid;
            $this->_data = $data;
        }

        public function isValid()
        {
            return $this->_valid;
        }

        public function get($key)
        {
            return $this->_data[$key] ?? null;
        }
    };
};
$progress = \FOG\Items\TaskState::getProgressState();
$liveTask = $stub(true, ['id' => 77, 'typeID' => 28, 'stateID' => $progress]);
$hostWith = function ($task) use ($stub) {
    return $stub(true, ['id' => 12, 'task' => $task]);
};
$report = array_merge($good, ['source' => 'diagnostics']);
$row = [];
$t->check(
    'refusal accepts a checked-in diagnostics task, with the resolved ids',
    '' === HostDiskHealth::refusal($hostWith($liveTask), $report, $row)
        && 12 === $row['hostID']
        && 77 === $row['taskID']
);
$t->check(
    'refusal refuses a null host and an invalid host',
    'Unknown host' === HostDiskHealth::refusal(null, $report, $row)
        && 'Unknown host' === HostDiskHealth::refusal(
            $stub(false, ['id' => 12, 'task' => $liveTask]),
            $report,
            $row
        )
        && [] === $row
);
$t->check(
    'refusal refuses a host whose task is invalid',
    '' !== HostDiskHealth::refusal(
        $hostWith($stub(false, ['id' => 77, 'typeID' => 28, 'stateID' => $progress])),
        $report,
        $row
    )
        && '' !== HostDiskHealth::refusal($hostWith(null), $report, $row)
);

// ---------------------------------------------------------------------------
// 5. The display helpers.
// ---------------------------------------------------------------------------
$t->check(
    'a result shows as words',
    'Passed' === HostDiskHealth::resultLabel('passed')
        && 'Passed (hot)' === HostDiskHealth::resultLabel('hot')
        && 'Failing' === HostDiskHealth::resultLabel('failing')
        && 'Unknown' === HostDiskHealth::resultLabel('unknown')
        && 'Unknown' === HostDiskHealth::resultLabel('something-new')
        && 'Unknown' === HostDiskHealth::resultLabel(null)
);
// The contract's self-test values: passed|failed|unsupported|timeout|notrun|
// aborted|'' (aborted: the host or a reset stopped the test, not a failure).
foreach (['passed', 'failed', 'unsupported', 'timeout', 'notrun', 'aborted', ''] as $st) {
    $bad = HostDiskHealth::validate(array_merge($good, ['selftest' => $st]), $row);
    $t->check("self-test '$st' is accepted", '' === $bad && $st === $row['selftest']);
}
foreach (['deploy', 'capture', 'diagnostics'] as $src) {
    $bad = HostDiskHealth::validate(array_merge($good, ['source' => $src]), $row);
    $t->check("source '$src' is accepted", '' === $bad && $src === $row['source']);
}
$t->check(
    'a source shows as translated words, capture included',
    'Capture' === HostDiskHealth::sourceLabel('capture')
        && 'Deploy' === HostDiskHealth::sourceLabel('deploy')
        && 'Diagnostics' === HostDiskHealth::sourceLabel('diagnostics')
);
$t->check(
    'a self-test outcome shows as translated words, aborted apart from failed',
    'Aborted' === HostDiskHealth::selftestLabel('aborted')
        && 'Failed' === HostDiskHealth::selftestLabel('failed')
        && 'Passed' === HostDiskHealth::selftestLabel('passed')
        && 'Timed out' === HostDiskHealth::selftestLabel('timeout')
        && 'Not run' === HostDiskHealth::selftestLabel('notrun')
        && 'Unsupported' === HostDiskHealth::selftestLabel('unsupported')
        && '' === HostDiskHealth::selftestLabel('')
);
$t->check(
    'null and empty show as nothing, and 0 shows as 0',
    '' === HostDiskHealth::formatNumber(null)
        && '' === HostDiskHealth::formatNumber('')
        && '0' === HostDiskHealth::formatNumber(0)
        && '0' === HostDiskHealth::formatNumber('0')
        && '71' === HostDiskHealth::formatNumber('71')
);

// ---------------------------------------------------------------------------
// 6. The endpoint, run for real.
// ---------------------------------------------------------------------------
/**
 * Run getDiskHealth() for a host in a child process.
 *
 * @param int    $hostID  the loaded host
 * @param string $request the posted DataTables body
 *
 * @return array|null the decoded JSON
 */
function runDiskHealth($hostID, $request)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' child ' . (int)$hostID . ' ' . escapeshellarg($request)
        . ' 2>/dev/null';
    $out = (string)shell_exec($cmd);
    $at = strpos($out, '{');
    return false === $at ? null : json_decode(substr($out, $at), true);
}

$newestFirst = http_build_query([
    'draw' => 3,
    'start' => 0,
    'length' => 10,
    'order' => [['column' => 0, 'dir' => 'desc']],
    'columns' => [['data' => 'date', 'orderable' => 'true']],
]);
$resp = runDiskHealth(7, $newestFirst);
$data = $resp['data'] ?? [];
$t->check(
    'the endpoint returns host 7 rows only, and none of another host',
    is_array($resp)
        && [2, 4, 3, 1] === array_column($data, 'id')
        && 4 === ($resp['recordsFiltered'] ?? null)
        && false === strpos(json_encode($data), 'OTHER HOST DISK')
);
$t->check(
    'the rows are newest first when the grid asks for date descending',
    [
        '2026-12-01 09:00:00',
        '2026-11-20 08:00:00',
        '2026-11-15 08:00:00',
        '2026-11-01 10:00:00',
    ] === array_column($data, 'date')
);
$byId = [];
foreach ($data as $r) {
    $byId[$r['id']] = $r;
}
$t->check(
    'a source is words: Deploy and Diagnostics',
    'Deploy' === ($byId[1]['source'] ?? null)
        && 'Diagnostics' === ($byId[2]['source'] ?? null)
);
$t->check(
    'a result is words: Passed, Passed (hot), Failing, Unknown',
    'Passed' === ($byId[1]['result'] ?? null)
        && 'Passed (hot)' === ($byId[2]['result'] ?? null)
        && 'Failing' === ($byId[3]['result'] ?? null)
        && 'Unknown' === ($byId[4]['result'] ?? null)
);
$t->check(
    'a self-test outcome is words: Passed, Aborted, and empty when none ran',
    'Passed' === ($byId[1]['selftest'] ?? null)
        && 'Aborted' === ($byId[3]['selftest'] ?? null)
        && '' === ($byId[2]['selftest'] ?? null)
);
$t->check(
    'a number the drive did not report is empty, and a reading of 0 shows 0',
    '' === ($byId[2]['wearpct'] ?? null)
        && '' === ($byId[2]['mediaerrors'] ?? null)
        && '' === ($byId[2]['reallocated'] ?? null)
        && '' === ($byId[2]['pending'] ?? null)
        && '' === ($byId[2]['poweronhours'] ?? null)
        && '71' === ($byId[2]['tempc'] ?? null)
        && '0' === ($byId[1]['wearpct'] ?? null)
        && '0' === ($byId[1]['mediaerrors'] ?? null)
        && '1200' === ($byId[1]['poweronhours'] ?? null)
);
$t->check(
    'every column of the grid is in the row',
    [
        'id', 'date', 'disk', 'model', 'serial', 'result', 'tempc', 'wearpct',
        'mediaerrors', 'reallocated', 'pending', 'poweronhours', 'selftest',
        'source',
    ] === array_values(array_diff(array_keys($byId[1] ?? []), ['DT_RowId', 'date__display']))
);
$t->check(
    'text arrives as stored, for the grid to escape',
    '<b>WD</b> "Blue"' === ($byId[1]['model'] ?? null)
);

$resp9 = runDiskHealth(9, $newestFirst);
$t->check(
    'host 9 sees only its own row',
    is_array($resp9) && [5] === array_column($resp9['data'] ?? [], 'id')
);
$asc = http_build_query([
    'order' => [['column' => 0, 'dir' => 'asc']],
    'columns' => [['data' => 'date', 'orderable' => 'true']],
]);
$respAsc = runDiskHealth(7, $asc);
$t->check(
    'the order follows the request: date ascending reverses it',
    is_array($respAsc) && [1, 3, 4, 2] === array_column($respAsc['data'] ?? [], 'id')
);
// The host is the loaded host. A request that names another one changes
// nothing.
$spoof = $newestFirst . '&id=9&hostID=9&hdhHostID=9&search[value]=OTHER';
$respSpoof = runDiskHealth(7, $spoof);
$t->check(
    'a request that names another host id does not widen or move the scope',
    is_array($respSpoof)
        && false === strpos(json_encode($respSpoof['data'] ?? []), 'OTHER HOST DISK')
        && !in_array(5, array_column($respSpoof['data'] ?? [], 'id'), true)
);
$respNone = runDiskHealth(8, $newestFirst);
$t->check(
    'a host with no reports gets an empty grid',
    is_array($respNone) && [] === ($respNone['data'] ?? null)
);

// ---------------------------------------------------------------------------
// 7. The tab, the grid script and the permission.
// ---------------------------------------------------------------------------
$page = new HostManagement();
ob_start();
$page->hostDiskHealth();
$html = (string)ob_get_clean();
$t->check(
    'the tab renders its table and its empty-state text',
    false !== strpos($html, 'host-diskhealth-table')
        && false !== strpos($html, 'id="host-diskhealth-empty"')
);
$headers = [
    'Date', 'Disk', 'Model', 'Serial', 'Result', 'Temp (°C)', 'Wear (%)',
    'Media errors', 'Reallocated', 'Pending', 'Power-on hours', 'Self-test',
    'Source',
];
$inOrder = true;
$last = -1;
foreach ($headers as $h) {
    $at = strpos($html, '>' . htmlspecialchars($h, ENT_QUOTES, 'UTF-8') . '<');
    if (false === $at) {
        $at = strpos($html, '>' . $h . '<');
    }
    if (false === $at || $at <= $last) {
        $inOrder = false;
        break;
    }
    $last = $at;
}
$t->check('the thirteen headers are there, in the contracted order', $inOrder);

$hostSrc = (string)file_get_contents($web . '/src/Pages/HostManagement.php');
$perfAt = strpos($hostSrc, "'id' => 'host-perftest'");
$diskAt = strpos($hostSrc, "'id' => 'host-diskhealth'");
$t->check(
    'the Disk Health tab is registered, after Performance, with no extra gate',
    false !== $perfAt
        && false !== $diskAt
        && $perfAt < $diskAt
        && 1 === preg_match(
            "/'name' => _\('Disk Health'\),\s*'id' => 'host-diskhealth',\s*"
            . "'generator' => function \(\) \{\s*\\\$this->hostDiskHealth\(\);\s*\}\s*\]/",
            $hostSrc
        )
);
$t->check(
    'the endpoint takes the host id from the loaded host, never the request',
    1 === preg_match(
        '/function getDiskHealth\(\).*?\$hostID = \(int\)\$this->obj->get\(\'id\'\);'
        . '.*?sprintf\(\'`hostDiskHealth`\.`hdhHostID` = %d\', \$hostID\)/s',
        $hostSrc
    )
);
$t->check(
    'getDiskHealth resolves to host.view, like getPerfTests',
    'host.view' === Authorization::resolvePagePermission('host', 'getDiskHealth', true)
        && 'host.view' === Authorization::resolvePagePermission('host', 'getDiskHealth', false)
        && Authorization::resolvePagePermission('host', 'getPerfTests', true)
            === Authorization::resolvePagePermission('host', 'getDiskHealth', true)
);

$js = (string)file_get_contents($web . '/management/js/fog/host/fog.host.edit.js');
$block = '';
if (preg_match(
    "/\\\$\('#host-diskhealth-table'\)\.registerTable\(null, \{(.*?)\n    \}\);/s",
    $js,
    $m
)) {
    $block = $m[1];
}
$t->check('the grid script registers the disk health table', '' !== $block);
preg_match_all("/\\\$\.escapedColumn\('(\w+)'\)/", $block, $cols);
$t->check(
    'the grid has one escaped column for each header, in order',
    [
        'date', 'disk', 'model', 'serial', 'result', 'tempc', 'wearpct',
        'mediaerrors', 'reallocated', 'pending', 'poweronhours', 'selftest',
        'source',
    ] === $cols[1]
        && false === strpos($block, 'render:')
);
$t->check(
    'the grid sorts date descending and asks getDiskHealth',
    false !== strpos($block, "[0, 'desc']")
        && false !== strpos($block, '&sub=getDiskHealth&id=')
        && false !== strpos($block, "emptyTable: \$('#host-diskhealth-empty').text()")
);

$t->finish();
