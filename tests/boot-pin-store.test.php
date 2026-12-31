<?php
/**
 * BootPin issues, resolves, expires, revokes and locks out, over a fake
 * database that behaves like the two tables.
 *
 * #2213. A boot PIN is a short numeric credential, so what protects it is
 * not its hash: it is the expiry, the one session it opens, and the lockout
 * that makes guessing it at the menu impractical. Each of those is a
 * threshold or a comparison one character away from being wrong, and a wrong
 * one is silent: a PIN that never expires still joins, and a lockout that
 * counts a right PIN still locks, only later.
 *
 * The fake answers the SQL BootPin sends, statement by statement, over two
 * in-memory tables, so these run the REAL methods: the thresholds, the
 * window reset and the retry on a clash are read off what comes back, not
 * off the source text. Datetimes are the same 'Y-m-d H:i:s' strings the SQL
 * compares, and every call passes its own clock.
 *
 * Usage: php tests/boot-pin-store.test.php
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

use FOG\Items\BootPin;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/winpe-media-row.php';

FogTestHarness::boot('boot-pin-store');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * The two tables, the audit rows and every bound value, in memory.
 */
class PinWorld
{
    /** @var array bpID => row, columns as the table spells them */
    public $pins = [];
    /** @var array bpfKey => row */
    public $fails = [];
    /** @var array audit rows written */
    public $audit = [];
    /** @var array every bound value of every statement, flattened */
    public $bound = [];
    /** @var int */
    public $nextID = 1;
    /** @var int how many "is the hash in use" reads still say yes */
    public $clashes = 0;
    /** @var int how many of those reads were made */
    public $clashReads = 0;
    /** @var int INSERT INTO bootPins statements seen */
    public $inserts = 0;
    /** @var array the params of each DELETE */
    public $deletes = [];
    /** @var array every INSERT into bootPinFailures, as SQL text */
    public $failSql = [];
    /** @var array every statement, as SQL text */
    public $allSql = [];

    /**
     * Sets one property. A method, so a static analyzer does not narrow the
     * property to the literal and then call every later read a constant.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}

$world = new PinWorld();

/**
 * The statement-by-statement stand-in for the two tables.
 *
 * @param string $sql    the statement
 * @param array  $params its bound values
 *
 * @return array|null null falls through to the fake's default
 */
$respond = function ($sql, $params) use ($world) {
    foreach ((array)$params as $v) {
        $world->bound[] = (string)$v;
    }
    $p = (array)$params;
    $world->allSql[] = $sql;
    // The comparison against the clock is read OUT OF THE SQL, not assumed:
    // `bpExpires` > :now and `bpExpires` >= :now differ by one second of
    // PIN life, and a fake that hardcoded the operator would pass either.
    $cmp = function ($left, $column, $right) use ($sql) {
        if (!preg_match('/`' . $column . '` (>=|>|<=|<) :\w+/', $sql, $m)) {
            return false;
        }
        switch ($m[1]) {
            case '>':
                return $left > $right;
            case '>=':
                return $left >= $right;
            case '<':
                return $left < $right;
            default:
                return $left <= $right;
        }
    };
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $world->audit[] = $p;
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM `bootPins`')) {
        $world->deletes[] = ['bootPins', $p];
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM `bootPinFailures`')) {
        $world->deletes[] = ['bootPinFailures', $p];
        return [];
    }
    if (false !== strpos($sql, 'SELECT COUNT(*) AS `cnt` FROM `bootPins`')) {
        $world->clashReads++;
        if ($world->clashes > 0) {
            $world->clashes--;
            return ['cnt' => 1];
        }
        $n = 0;
        foreach ($world->pins as $row) {
            if ($row['bpHash'] === $p[':hash'] && 0 === $row['bpRevoked']
                && $cmp($row['bpExpires'], 'bpExpires', $p[':now'])
            ) {
                $n++;
            }
        }
        return ['cnt' => $n];
    }
    if (0 === strpos($sql, 'INSERT INTO `bootPins`')) {
        $world->inserts++;
        $id = $world->nextID++;
        $world->pins[$id] = [
            'bpID' => $id,
            'bpHash' => $p[':hash'],
            'bpScope' => $p[':scope'],
            'bpTargetID' => $p[':target'],
            'bpCreatedBy' => $p[':user'],
            'bpCreatedTime' => $p[':created'],
            'bpExpires' => $p[':expires'],
            'bpRevoked' => 0,
            // The bound :unattended (#2639), stored only when the INSERT
            // names the column, as a real server would. Otherwise the
            // column default, 0.
            'bpUnattended' => false !== strpos($sql, '`bpUnattended`')
                ? (int)($p[':unattended'] ?? 0)
                : 0
        ];
        $GLOBALS['db']->nextInsertId = $id;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpScope`,`bpTargetID`,`bpCreatedBy` FROM `bootPins`')) {
        $row = $world->pins[$p[':id']] ?? null;
        return $row
            ? ['bpScope' => $row['bpScope'], 'bpTargetID' => $row['bpTargetID'], 'bpCreatedBy' => $row['bpCreatedBy']]
            : [];
    }
    if (0 === strpos($sql, 'SELECT `bpScope`,`bpTargetID`,`bpRevoked`')) {
        return $world->pins[$p[':id']] ?? [];
    }
    if (0 === strpos($sql, 'SELECT `bpID` FROM `bootPins`')) {
        // The scope, the target and the revoked flag are READ out of the SQL,
        // so a statement that dropped one does not pass. Anything else is
        // refused (null).
        // The WHERE must be AND-joined: an OR would match more rows.
        if (!preg_match(
            '/WHERE `bpScope` = :scope AND `bpTargetID` = :target AND `bpRevoked` = 0$/',
            $sql
        )) {
            return null;
        }
        $rows = [];
        foreach ($world->pins as $row) {
            if ($row['bpScope'] === $p[':scope']
                && $row['bpTargetID'] === $p[':target']
                && 0 === $row['bpRevoked']
            ) {
                $rows[] = ['bpID' => $row['bpID']];
            }
        }
        return $rows;
    }
    if (0 === strpos($sql, 'UPDATE `bootPins` SET `bpRevoked` = 1')) {
        if (isset($world->pins[$p[':id']])) {
            $world->pins[$p[':id']]['bpRevoked'] = 1;
        }
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpID`,`bpScope`')) {
        // The scope, the revoked flag and the expiry are READ out of the SQL,
        // so a statement that dropped one of them does not pass against a
        // fake that applies it anyway. Anything else is refused (null).
        if (false === strpos($sql, '`bpScope` = :scope')
            || false === strpos($sql, '`bpRevoked` = 0')
            || false === strpos($sql, '`bpExpires` > :now')
        ) {
            return null;
        }
        $best = null;
        foreach ($world->pins as $row) {
            if ($row['bpHash'] === $p[':hash']
                && $row['bpScope'] === $p[':scope']
                && 0 === $row['bpRevoked']
                && $cmp($row['bpExpires'], 'bpExpires', $p[':now'])
            ) {
                $best = $row;
            }
        }
        // bpUnattended comes back only when the SELECT names it (#2639),
        // the way the flags above are read out of the SQL: a resolve() that
        // stops selecting it then reads every PIN as interactive.
        if ($best && false === strpos($sql, '`bpUnattended`')) {
            unset($best['bpUnattended']);
        }
        return $best ?: [];
    }
    if (0 === strpos($sql, 'SELECT `bpfKey` FROM `bootPinFailures`')) {
        $r = $world->fails[$p[':key']] ?? null;
        if ($r && null !== $r['bpfLockedUntil']
            && $cmp($r['bpfLockedUntil'], 'bpfLockedUntil', $p[':now'])
        ) {
            return ['bpfKey' => $p[':key']];
        }
        return [];
    }
    if (0 === strpos($sql, 'INSERT INTO `bootPinFailures`')) {
        // The one statement a wrong PIN may write. Its shape is READ out of
        // the SQL: the clauses must be there, in the order that makes the
        // later assignments see the earlier ones, and every comparison
        // operator is taken from the text. Anything else is refused (null),
        // so a different statement shape fails the test rather than passing
        // against a fake that assumed it.
        $world->failSql[] = $sql;
        $at = function ($needle) use ($sql) {
            return strpos($sql, $needle);
        };
        $shape = false !== $at('VALUES (:key, 1, :now, NULL) ON DUPLICATE KEY UPDATE')
            && false !== $at('`bpfCount` = IF(')
            && false !== $at('`bpfLockedUntil` = IF(')
            && false !== $at('`bpfWindowStart` = IF(')
            && $at('`bpfCount` = IF(') < $at('`bpfLockedUntil` = IF(')
            && $at('`bpfLockedUntil` = IF(') < $at('`bpfWindowStart` = IF(')
            && false !== $at('`bpfCount` + 1');
        if (!$shape) {
            return null;
        }
        $key = $p[':key'];
        if (!isset($world->fails[$key])) {
            $world->fails[$key] = [
                'bpfCount' => 1,
                'bpfWindowStart' => $p[':now'],
                'bpfLockedUntil' => null
            ];
            return [];
        }
        $r = $world->fails[$key];
        $windowEnded = function ($cutoffParam, $nowParam, $row) use ($cmp, $p) {
            return $cmp($row['bpfWindowStart'], 'bpfWindowStart', $p[$cutoffParam])
                && (null === $row['bpfLockedUntil']
                    || $cmp($row['bpfLockedUntil'], 'bpfLockedUntil', $p[$nowParam]));
        };
        // 1. count
        $count = $windowEnded(':cutoff1', ':now1', $r) ? 1 : $r['bpfCount'] + 1;
        // 2. lock, seeing the new count
        if ($windowEnded(':cutoff2', ':now2', $r)) {
            $lock = null;
        } elseif ($cmp($count, 'bpfCount', $p[':limit'])
            && (null === $r['bpfLockedUntil']
                || $cmp($r['bpfLockedUntil'], 'bpfLockedUntil', $p[':now3']))
        ) {
            $lock = $p[':until'];
        } else {
            $lock = $r['bpfLockedUntil'];
        }
        // 3. window start, seeing the new lock
        $r['bpfCount'] = $count;
        $r['bpfLockedUntil'] = $lock;
        if ($windowEnded(':cutoff3', ':now4', $r)) {
            $r['bpfWindowStart'] = $p[':now5'];
        }
        $world->fails[$key] = $r;
        return [];
    }
    return null;
};
$db->responder = $respond;

/**
 * Sets the two settings the way the settings cache holds them.
 *
 * @param mixed $length  FOG_BOOT_PIN_LENGTH, or null for no row
 * @param mixed $minutes FOG_BOOT_PIN_MINUTES, or null for no row
 * @param mixed $max     FOG_BOOT_PIN_MAX_MINUTES. Null is a cached empty
 *                       value, which reads as unset, so BootPin needs no
 *                       settings query for it.
 *
 * @return void
 */
function pinSettings($length, $minutes, $max = null)
{
    $cache = [
        'FOG_BOOT_PIN_MAX_MINUTES' => ['value' => (string)$max, 'ts' => time()]
    ];
    if (null !== $length) {
        $cache['FOG_BOOT_PIN_LENGTH'] = ['value' => (string)$length, 'ts' => time()];
    }
    if (null !== $minutes) {
        $cache['FOG_BOOT_PIN_MINUTES'] = ['value' => (string)$minutes, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
}

/**
 * A datetime at a fixed base plus some seconds, so each call has its clock.
 *
 * @param int $plus seconds after the base
 *
 * @return string
 */
function at($plus)
{
    return date('Y-m-d H:i:s', strtotime('2026-11-29 12:00:00 UTC') + $plus);
}

// ---------------------------------------------------------------------------
// 1. Issue: length, digits, hash, expiry, clamps.
// ---------------------------------------------------------------------------
pinSettings(null, null);
$a = BootPin::issue('session', 7, 3, at(0));
$t->check('issue() returns an array', is_array($a));
$t->check(
    'the default PIN has 6 digits',
    is_array($a) && 1 === preg_match('/^[0-9]{6}$/', $a['pin'])
);
$t->check(
    'the default lifetime is 60 minutes',
    is_array($a) && at(3600) === $a['expires']
);
$stored = $world->pins[$a['id']] ?? [];
$t->check(
    'the stored hash is the SHA-256 of the PIN',
    ($stored['bpHash'] ?? '') === hash('sha256', $a['pin'])
);
$t->check(
    'the row records the scope, the target and the requester',
    'session' === ($stored['bpScope'] ?? '')
    && 7 === ($stored['bpTargetID'] ?? 0)
    && 3 === ($stored['bpCreatedBy'] ?? 0)
);
$t->check(
    'the plaintext PIN is bound as a value in no SQL statement',
    0 === count(array_filter($world->bound, function ($v) use ($a) {
        return $v === $a['pin'];
    }))
);
$issuedAudit = array_values(array_filter($world->audit, function ($r) {
    return in_array('bootpin.issued', $r, true);
}));
$t->check('issue() writes one bootpin.issued audit row', 1 === count($issuedAudit));
$t->check(
    'the audit row carries no PIN',
    0 === count(array_filter($world->audit, function ($r) use ($a) {
        foreach ($r as $v) {
            if (false !== strpos((string)$v, $a['pin'])) {
                return true;
            }
        }
        return false;
    }))
);

foreach ([['99', 8], ['2', 4], ['', 6], ['abc', 6], ['5', 5]] as $c) {
    pinSettings($c[0], null);
    $len = BootPin::pinLength();
    $t->check(
        "FOG_BOOT_PIN_LENGTH '{$c[0]}' clamps to {$c[1]} (got $len)",
        $c[1] === $len
    );
}
foreach ([['5000', 1440], ['0', 60], ['', 60], ['-3', 1], ['30', 30]] as $c) {
    pinSettings(null, $c[0]);
    $min = BootPin::pinMinutes();
    $t->check(
        "FOG_BOOT_PIN_MINUTES '{$c[0]}' clamps to {$c[1]} (got $min)",
        $c[1] === $min
    );
}
pinSettings(4, 30);
$b = BootPin::issue('session', 7, 3, at(0));
$t->check(
    'a 4 digit, 30 minute PIN is issued as set',
    is_array($b) && 1 === preg_match('/^[0-9]{4}$/', $b['pin'])
    && at(1800) === $b['expires']
);
// A PIN that begins with 0 must keep it: the digits are a string.
pinSettings(4, 60);
$zeros = 0;
for ($i = 0; $i < 400; $i++) {
    $r = BootPin::issue('session', 7, 3, at(0));
    if (is_array($r) && 0 === strpos($r['pin'], '0')) {
        $zeros++;
        $t->check('a leading-zero PIN is still 4 digits', 4 === strlen($r['pin']));
        break;
    }
}
$t->check('a PIN with a leading zero came up in 400 draws', $zeros > 0);

$t->check('issue() refuses a scope it does not know', false === BootPin::issue('group', 7, 3, at(0)));
$t->check('and an empty scope', false === BootPin::issue('', 7, 3, at(0)));
$t->check('issue() refuses a target of 0', false === BootPin::issue('session', 0, 3, at(0)));
$t->check('issue() refuses a user of 0', false === BootPin::issue('session', 7, 0, at(0)));
$t->check('issue() refuses an image of 0', false === BootPin::issue('image', 0, 3, at(0)));
$t->check('issue() refuses a user of 0 for an image', false === BootPin::issue('image', 7, 0, at(0)));

// A lifetime chosen for one PIN (the optional trailing argument).
pinSettings(6, 45);
$dflt = BootPin::issue('session', 7, 3, at(0), null);
$t->check(
    'a null lifetime is pinMinutes(): now + 45 minutes',
    is_array($dflt) && at(45 * 60) === $dflt['expires']
);
$five = BootPin::issue('session', 7, 3, at(0), 5);
$t->check(
    'a lifetime of 5 is now + 5 minutes',
    is_array($five) && at(300) === $five['expires']
);
$fiveRow = $world->pins[$five['id'] ?? 0] ?? [];
$t->check(
    'and the stored row carries that expiry',
    at(300) === ($fiveRow['bpExpires'] ?? '')
);
$t->check(
    'the bounds 1 and 1440 are accepted',
    at(60) === (BootPin::issue('session', 7, 3, at(0), 1)['expires'] ?? '')
    && at(86400) === (BootPin::issue('session', 7, 3, at(0), 1440)['expires'] ?? '')
);
foreach ([0, 1441, '5x', '5', -1, 5.0, true, false, []] as $bad) {
    $before = $world->inserts;
    $code = 0;
    $msg = '';
    try {
        BootPin::issue('session', 7, 3, at(0), $bad);
    } catch (\Exception $e) {
        $code = $e->getCode();
        $msg = $e->getMessage();
    }
    $label = json_encode($bad);
    $t->check(
        "issue() refuses a lifetime of $label with 400 and no row",
        400 === $code && $before === $world->inserts
        && 'A PIN lifetime must be 1 to 1440 minutes.' === $msg
    );
}
$sqlBefore = count($world->allSql);
try {
    BootPin::issue('session', 7, 3, at(0), 0);
} catch (\Exception $e) {
    // Expected: checked below that nothing was read first.
}
$t->check(
    'a bad lifetime is refused before any database statement',
    $sqlBefore === count($world->allSql)
);
// The administrator's maximum (FOG_BOOT_PIN_MAX_MINUTES).
foreach ([[null, 1440], ['', 1440], ['abc', 1440], ['0', 1440], ['-5', 1440], ['7', 7], ['100000', 100000]] as $c) {
    pinSettings(null, null, $c[0]);
    $t->check(
        'FOG_BOOT_PIN_MAX_MINUTES ' . json_encode($c[0]) . " reads as {$c[1]}",
        $c[1] === BootPin::maxMinutes()
    );
}
pinSettings(null, 60, 15);
$t->check('a default of 60 with a maximum of 15 is 15', 15 === BootPin::pinMinutes());
pinSettings(null, null, null);
$t->check('both settings unset: the default is 60', 60 === BootPin::pinMinutes());
pinSettings(null, 5000, null);
$t->check('and a default of 5000 with no maximum set is clamped to 1440', 1440 === BootPin::pinMinutes());
pinSettings(6, 60, 15);
$over = $world->inserts;
$code = 0;
$msg = '';
try {
    BootPin::issue('session', 7, 3, at(0), 16);
} catch (\Exception $e) {
    $code = $e->getCode();
    $msg = $e->getMessage();
}
$t->check(
    'a maximum of 15 refuses 16 with 400, "1 to 15 minutes", and no row',
    400 === $code && 'A PIN lifetime must be 1 to 15 minutes.' === $msg && $over === $world->inserts
);
$fifteen = BootPin::issue('session', 7, 3, at(0), 15);
$t->check('and accepts 15', is_array($fifteen) && at(900) === $fifteen['expires']);
$dflt15 = BootPin::issue('session', 7, 3, at(0));
$t->check(
    'and a request with no lifetime gets 15 minutes, though FOG_BOOT_PIN_MINUTES says 60',
    is_array($dflt15) && at(900) === $dflt15['expires']
);
pinSettings(6, 60, 1);
$msg = '';
try {
    BootPin::issue('session', 7, 3, at(0), 2);
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
$t->check('a maximum of 1 reads "1 to 1 minute."', 'A PIN lifetime must be 1 to 1 minute.' === $msg);
pinSettings(6, 60, 100000);
$big = BootPin::issue('session', 7, 3, at(0), 100000);
$t->check(
    'a maximum of 100000 accepts 100000: there is no developer cap',
    is_array($big) && at(100000 * 60) === $big['expires']
);
// A maximum too large for the DATETIME column: refused as too long to store,
// a limit of the column and not a policy.
pinSettings(6, 60, '100000000000');
foreach ([5000000000, 4500000000] as $huge) {
    $over = $world->inserts;
    $code = 0;
    $msg = '';
    try {
        BootPin::issue('session', 7, 3, at(0), $huge);
    } catch (\Exception $e) {
        $code = $e->getCode();
        $msg = $e->getMessage();
    }
    $t->check(
        "$huge minutes passes 9999-12-31 and is refused as too long to store, with no row",
        400 === $code && 'That PIN lifetime is too long to store.' === $msg && $over === $world->inserts
    );
}
$ok = BootPin::issue('session', 7, 3, at(0), 4000000000);
$t->check(
    '4000000000 minutes still fits the column and is accepted',
    is_array($ok) && '9632' === substr($ok['expires'], 0, 4)
);
// The default path too: a huge default under a huge maximum is refused as
// too long to store, not written as an expiry the column cannot hold.
pinSettings(6, '5000000000', '100000000000');
$over = $world->inserts;
$code = 0;
$msg = '';
try {
    BootPin::issue('session', 7, 3, at(0));
} catch (\Exception $e) {
    $code = $e->getCode();
    $msg = $e->getMessage();
}
$t->check(
    'a request with no lifetime is refused as too long to store when the default is huge, with no row',
    400 === $code && 'That PIN lifetime is too long to store.' === $msg && $over === $world->inserts
);
pinSettings(6, 60, null);
// The two page/REST entry points refuse it too, before any lookup or insert.
foreach (['issueForSession', 'issueForImage'] as $fn) {
    foreach ([0, 1441, '5x', false] as $bad) {
        $sqlBefore = count($world->allSql);
        $insBefore = $world->inserts;
        $code = 0;
        $msg = '';
        try {
            call_user_func([BootPin::class, $fn], 7, 3, $bad);
        } catch (\Exception $e) {
            $code = $e->getCode();
            $msg = $e->getMessage();
        }
        $t->check(
            "$fn() refuses a lifetime of " . json_encode($bad)
            . ' with 400, the message, and no database statement',
            400 === $code
            && 'A PIN lifetime must be 1 to 1440 minutes.' === $msg
            && $sqlBefore === count($world->allSql)
            && $insBefore === $world->inserts
        );
    }
}

// issueForImage() of a WIM image and of an edition of its file (#3576): image
// 40 has the file, image 41 uses it, and image 42 chose from an older file. The
// PIN names the picked image. Image 43 uses the file of image 44, which a site
// hides, so its maker may not give it.
$pinImages = [];
foreach ([[40, 'wim', null, 1, 4], [41, 'wim', 40, 3, 4], [42, 'wim', 40, 2, 3], [43, 'wim', 44, 2, 4], [44, 'wim', null, 1, 4]] as $i) {
    $pinImages[$i[0]] = [
        'imageID' => $i[0], 'imageName' => "image$i[0]", 'imagePath' => "image$i[0]", 'imageOSID' => 9, 'imageTypeID' => 1,
        'imagePartitionTypeID' => 1, 'imageEnabled' => 1, 'imageEngine' => $i[1], 'imageWimSourceID' => $i[2], 'imageWimIndex' => $i[3],
        'imageWimAppliedBytes' => 1000, 'imageGeneration' => $i[4], 'imageDataState' => 0
    ];
}
$plainPdo = $db->pdo;
$db->pdo = new class($pinImages) extends FogFakePdo {
    private $images;

    public function __construct(array $images)
    {
        $this->images = $images;
    }

    public function prepare($sql)
    {
        // WimEdition::scopeImageIDs(), whose one bound value is the image.
        if (false !== strpos($sql, '`imageWimSourceID` IS NOT NULL')) {
            return new class($this->images) extends FogFakeStatement {
                private $images;
                private $found = [];

                public function __construct(array $images)
                {
                    parent::__construct([]);
                    $this->images = $images;
                }

                public function execute($params = null)
                {
                    foreach ((array)$params as $id) {
                        $owner = $this->images[$id]['imageWimSourceID'] ?? null;
                        if (null !== $owner) {
                            $this->found[] = [$id, $owner];
                        }
                    }
                    return true;
                }

                public function fetchAll($mode = null, ...$args)
                {
                    return $this->found;
                }
            };
        }
        return winpeMediaList($sql) ?? parent::prepare($sql);
    }
};
$db->responder = function ($sql, $params) use ($respond, $pinImages) {
    // The model by its ID, and Route::getIds() as a list.
    if (preg_match('/^SELECT .* FROM `images`.* WHERE .*`imageID` ?= ?:(id|where_0)\b/s', $sql, $m)) {
        $row = $pinImages[(int)($params[":$m[1]"] ?? $params[$m[1]] ?? 0)] ?? [];
        return 'id' === $m[1] ? $row : [$row];
    }
    if (false !== strpos($sql, 'FROM `winpeMedia`')) {
        return winpeMediaRow();
    }
    return $respond($sql, $params);
};
$maker = (new \FOG\Items\User())->set('id', 3)->set('name', 'maker');
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $maker);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['task.task', 'tasktype.1', 'image.view']]);
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
    if ('image' === $arguments['node'] && 44 === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
pinSettings(6, 60);
foreach ([
    'a WIM image' => [40, ''],
    'an edition' => [41, ''],
    'an edition of an older file' => [42, '400 The WIM file changed after image42 chose its edition.'],
    'an edition that its maker may not give' => [43, '404 No such image.'],
] as $what => list($imageID, $want)) {
    $over = $world->inserts;
    try {
        $made = BootPin::issueForImage($imageID, 3, 60);
        $got = '';
    } catch (\Exception $e) {
        $made = [];
        $got = $e->getCode() . ' ' . $e->getMessage();
    }
    if ('' === $want) {
        $row = $world->pins[$made['id'] ?? 0] ?? [];
        $t->check("issueForImage() of $what makes a PIN that names it (got '$got')", $imageID === ($row['bpTargetID'] ?? 0) && 'image' === $row['bpScope']);
    } else {
        $t->check("issueForImage() of $what is refused with no row (got '$got')", 0 === strpos($got, $want) && $over === $world->inserts);
    }
}
$db->pdo = $plainPdo;
$db->responder = $respond;

// The image scope (#2213): the same table, the same hash, the same expiry.
$world->setField('audit', []);
// 8 digits, so the PIN cannot be a chunk of the date in an audit row.
pinSettings(8, 60);
$img = BootPin::issue('image', 21, 3, at(0));
$t->check('issue() issues a PIN for an image', is_array($img) && 1 === preg_match('/^[0-9]{8}$/', $img['pin']));
$imgRow = $world->pins[$img['id'] ?? 0] ?? [];
$t->check(
    'the image row records scope image, the image id and the requester',
    'image' === ($imgRow['bpScope'] ?? '')
    && 21 === ($imgRow['bpTargetID'] ?? 0)
    && 3 === ($imgRow['bpCreatedBy'] ?? 0)
    && ($imgRow['bpHash'] ?? '') === hash('sha256', $img['pin'])
);
$imgAudit = array_values(array_filter($world->audit, function ($r) {
    return in_array('bootpin.issued', $r, true);
}));
$t->check(
    'an image PIN writes one bootpin.issued row whose subject is the image',
    1 === count($imgAudit) && in_array('image', $imgAudit[0], true) && in_array(21, $imgAudit[0], true)
);
$t->check(
    'and the audit row carries no PIN',
    0 === count(array_filter($world->audit, function ($r) use ($img) {
        foreach ($r as $v) {
            if (false !== strpos((string)$v, $img['pin'])) {
                return true;
            }
        }
        return false;
    }))
);

// ---------------------------------------------------------------------------
// 2. Housekeeping: rows expired more than a day ago are swept on issue.
// ---------------------------------------------------------------------------
$world->setField('deletes', []);
pinSettings(6, 60);
BootPin::issue('session', 7, 3, at(0));
$pinDelete = array_values(array_filter($world->deletes, function ($d) {
    return 'bootPins' === $d[0];
}));
$t->check(
    'issue() sweeps PINs that expired more than a day ago',
    1 === count($pinDelete) && at(-86400) === ($pinDelete[0][1][':old'] ?? '')
);

// ---------------------------------------------------------------------------
// 3. Resolve: ok, expired, revoked, scope, malformed.
// ---------------------------------------------------------------------------
$world->setField('pins', []);
$world->setField('fails', []);
$world->setField('audit', []);
pinSettings(6, 60);
$p = BootPin::issue('session', 12, 5, at(0));
$ok = BootPin::resolve($p['pin'], 'session', '10.0.0.1', 'aa:bb:cc:dd:ee:01', at(60));
$t->check('a right PIN resolves ok', 'ok' === $ok['result']);
$t->check(
    'ok carries the session and the requester',
    12 === ($ok['pin']['targetID'] ?? 0) && 5 === ($ok['pin']['userID'] ?? 0)
);
$t->check(
    'a right PIN is not counted against anyone',
    0 === count($world->fails)
);
$t->check(
    'the PIN still works the second before it expires',
    'ok' === BootPin::resolve($p['pin'], 'session', '10.0.0.1', '', at(3599))['result']
);
$t->check(
    'the PIN fails at the second it expires',
    'wrong' === BootPin::resolve($p['pin'], 'session', '10.0.0.2', '', at(3600))['result']
);
$t->check(
    'the PIN fails long after it expired',
    'wrong' === BootPin::resolve($p['pin'], 'session', '10.0.0.3', '', at(90000))['result']
);
$t->check(
    'a PIN of another scope does not open a session',
    'wrong' === BootPin::resolve($p['pin'], 'image', '10.0.0.4', '', at(60))['result']
);
// Scope isolation, both ways: an image PIN opens an image only.
$ip = BootPin::issue('image', 21, 5, at(0));
$r = BootPin::resolve($ip['pin'], 'image', '10.0.0.5', '', at(60));
$t->check(
    'an image PIN resolves ok in the image scope, with its image and requester',
    'ok' === $r['result'] && 'image' === ($r['pin']['scope'] ?? '')
    && 21 === ($r['pin']['targetID'] ?? 0) && 5 === ($r['pin']['userID'] ?? 0)
);
$t->check(
    'an image PIN does not open a session',
    'wrong' === BootPin::resolve($ip['pin'], 'session', '10.0.0.6', '', at(60))['result']
);
$t->check(
    'a session PIN does not open an image',
    'wrong' === BootPin::resolve($p['pin'], 'image', '10.0.0.7', '', at(60))['result']
);
$t->check(
    'the image PIN fails at the second it expires, as a session PIN does',
    'ok' === BootPin::resolve($ip['pin'], 'image', '10.0.0.8', '', at(3599))['result']
    && 'wrong' === BootPin::resolve($ip['pin'], 'image', '10.0.0.9', '', at(3600))['result']
);
// One PIN serves any number of hosts: a right PIN is not used up.
$t->check(
    'an image PIN is not used up: it resolves ok again and again',
    'ok' === BootPin::resolve($ip['pin'], 'image', '10.0.0.10', '', at(61))['result']
    && 'ok' === BootPin::resolve($ip['pin'], 'image', '10.0.0.11', '', at(62))['result']
);
// The two scopes share one lockout budget.
$before = $world->fails['ip:10.0.0.7']['bpfCount'] ?? 0;
$t->check(
    'a wrong PIN in the image scope is counted on the address key like any other',
    $before >= 1
);
for ($i = 0; $i < 5; $i++) {
    BootPin::resolve('00000000', $i % 2 ? 'image' : 'session', '10.0.7.7', '', at(70));
}
$t->check(
    'wrong PINs alternating between the scopes lock one client: one budget',
    'locked' === BootPin::resolve($ip['pin'], 'image', '10.0.7.7', '', at(71))['result']
    && 'locked' === BootPin::resolve($p['pin'], 'session', '10.0.7.7', '', at(71))['result']
);
foreach (['', '12345', '1234567', '12 456', 'abcdef', '123456789'] as $i => $bad) {
    // Its own address each, so the lockout is not what answers.
    $r = BootPin::resolve($bad, 'session', "10.0.5.$i", '', at(60));
    $t->check("the malformed entry '$bad' is wrong", 'wrong' === $r['result']);
}

// ---------------------------------------------------------------------------
// 4. Revoke.
// ---------------------------------------------------------------------------
$world->setField('audit', []);
$t->check('revoke() finds the PIN', true === BootPin::revoke($p['id']));
$t->check(
    'a revoked PIN no longer resolves',
    'wrong' === BootPin::resolve($p['pin'], 'session', '10.0.1.1', '', at(60))['result']
);
$revokedRows = array_filter($world->audit, function ($r) {
    return in_array('bootpin.revoked', $r, true);
});
$t->check('revoke() writes one bootpin.revoked audit row', 1 === count($revokedRows));
$t->check('revoking it again is not an error', true === BootPin::revoke($p['id']));
$revokedRows = array_filter($world->audit, function ($r) {
    return in_array('bootpin.revoked', $r, true);
});
$t->check('the second revoke writes no second audit row', 1 === count($revokedRows));
$t->check('revoking a PIN that does not exist is false', false === BootPin::revoke(999));

// ---------------------------------------------------------------------------
// 4b. Deleting an image revokes its image-scope PINs and nothing else.
// ---------------------------------------------------------------------------
$world->setField('audit', []);
$world->setField('pins', [
    1 => ['bpID' => 1, 'bpHash' => 'h1', 'bpScope' => 'image', 'bpTargetID' => 40,
        'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0],
    2 => ['bpID' => 2, 'bpHash' => 'h2', 'bpScope' => 'image', 'bpTargetID' => 40,
        'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0],
    3 => ['bpID' => 3, 'bpHash' => 'h3', 'bpScope' => 'image', 'bpTargetID' => 41,
        'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0],
    4 => ['bpID' => 4, 'bpHash' => 'h4', 'bpScope' => 'session', 'bpTargetID' => 40,
        'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0],
    5 => ['bpID' => 5, 'bpHash' => 'h5', 'bpScope' => 'image', 'bpTargetID' => 40,
        'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 1],
]);
$t->check(
    'revokeForImages() revokes the active PINs of the deleted image only',
    2 === BootPin::revokeForImages([40])
    && 1 === $world->pins[1]['bpRevoked'] && 1 === $world->pins[2]['bpRevoked']
);
$t->check(
    'another image PIN and a session PIN with the same id are left alone',
    0 === $world->pins[3]['bpRevoked'] && 0 === $world->pins[4]['bpRevoked']
);
$revokedRows = array_filter($world->audit, function ($r) {
    return in_array('bootpin.revoked', $r, true);
});
$t->check(
    'each revoked PIN writes the same bootpin.revoked audit row a manual revoke writes',
    2 === count($revokedRows)
);
$delText = array_values(array_filter($world->audit, function ($r) {
    return in_array('pin=1; image deleted', $r, true);
}));
$t->check(
    'the delete path audit text carries the reason',
    1 === count($delText)
);
// A change of the imaging engine gives its own reason (#3690).
$world->setField('audit', []);
$world->setField('pins', $world->pins + [7 => ['bpID' => 7, 'bpHash' => 'h7', 'bpScope' => 'image', 'bpTargetID' => 43,
    'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0]]);
$t->check(
    'revokeForImages() with a reason revokes the PIN',
    1 === BootPin::revokeForImages([43], 'imaging engine changed') && 1 === $world->pins[7]['bpRevoked']
);
$t->check(
    'the audit text carries the reason that the caller gave',
    1 === count(array_filter($world->audit, function ($r) {
        return in_array('pin=7; imaging engine changed', $r, true);
    }))
);
$t->check(
    'and not the delete reason',
    0 === count(array_filter($world->audit, function ($r) {
        return in_array('pin=7; image deleted', $r, true);
    }))
);
unset($world->pins[7]);
$world->setField('audit', []);
$world->pins[6] = ['bpID' => 6, 'bpHash' => 'h6', 'bpScope' => 'image', 'bpTargetID' => 42,
    'bpCreatedBy' => 3, 'bpCreatedTime' => at(0), 'bpExpires' => at(3600), 'bpRevoked' => 0];
BootPin::revoke(6);
$t->check(
    'a manual revoke audit text is unchanged',
    1 === count(array_filter($world->audit, function ($r) {
        return in_array('pin=6', $r, true);
    }))
);
$world->pins[6]['bpRevoked'] = 1;
// The fake ignores the fetch mode, so the source is pinned: without
// fetch_all the real PDODB hands back one row and the rest stay active.
$t->check(
    'revokeForImages() reads its rows with fetch_all',
    1 === preg_match(
        "/function revokeForImages.*?->fetch\\('', 'fetch_all'\\)/s",
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Items/BootPin.php')
    )
);
$t->check(
    'a second call revokes nothing more',
    0 === BootPin::revokeForImages([40])
);
$t->check(
    'several deleted images are all covered',
    1 === BootPin::revokeForImages([40, 41]) && 1 === $world->pins[3]['bpRevoked']
);

// ---------------------------------------------------------------------------
// 5. Lockout: thresholds, keys, window, expiry, and the global pause.
// ---------------------------------------------------------------------------
/**
 * Sends n wrong PINs from one client and returns the last answer.
 *
 * @param int    $n   how many
 * @param string $ip  the address
 * @param string $mac the MAC
 * @param int    $at  the clock
 *
 * @return array
 */
function wrongs($n, $ip, $mac, $at)
{
    $r = null;
    for ($i = 0; $i < $n; $i++) {
        $r = BootPin::resolve('000000', 'session', $ip, $mac, at($at));
    }
    return $r;
}
$fresh = function () use ($world) {
    $world->setField('pins', []);
    $world->setField('fails', []);
    $world->setField('audit', []);
};

$fresh();
$live = BootPin::issue('session', 12, 5, at(0));
$r = wrongs(4, '10.1.0.1', 'aa:aa:aa:aa:aa:01', 10);
$t->check('4 wrong PINs from one client do not lock it', 'wrong' === $r['result']);
$r = BootPin::resolve($live['pin'], 'session', '10.1.0.1', 'aa:aa:aa:aa:aa:01', at(11));
$t->check('the right PIN still works after 4 wrong ones', 'ok' === $r['result']);
$t->check(
    'the right PIN did not reset or add to the count',
    4 === $world->fails['ip:10.1.0.1']['bpfCount']
);
$r = wrongs(1, '10.1.0.1', 'aa:aa:aa:aa:aa:01', 12);
$t->check('the 5th wrong PIN is still answered wrong', 'wrong' === $r['result']);
$r = BootPin::resolve($live['pin'], 'session', '10.1.0.1', 'aa:aa:aa:aa:aa:01', at(13));
$t->check('after the 5th wrong PIN the client is locked, even for the right PIN', 'locked' === $r['result']);
$t->check('the locked answer names the key', 'ip:10.1.0.1' === $r['key']);
$t->check('a locked answer carries no PIN row', null === $r['pin']);
$count = $world->fails['ip:10.1.0.1']['bpfCount'];
wrongs(3, '10.1.0.1', 'aa:aa:aa:aa:aa:01', 14);
$t->check('a locked client counts no further', $count === $world->fails['ip:10.1.0.1']['bpfCount']);
$r = BootPin::resolve($live['pin'], 'session', '10.1.0.1', 'aa:aa:aa:aa:aa:01', at(12 + 299));
$t->check('still locked 299 seconds after the lock', 'locked' === $r['result']);
$r = BootPin::resolve($live['pin'], 'session', '10.1.0.1', 'aa:aa:aa:aa:aa:01', at(12 + 300));
$t->check('unlocked 300 seconds after the lock', 'ok' === $r['result']);
$r = BootPin::resolve($live['pin'], 'session', '10.1.0.9', 'aa:aa:aa:aa:aa:09', at(13));
$t->check('another client is not locked by it', 'ok' === $r['result']);

// The same MAC from new addresses is locked on the MAC key.
$fresh();
$live = BootPin::issue('session', 12, 5, at(0));
for ($i = 1; $i <= 5; $i++) {
    wrongs(1, "10.2.0.$i", 'bb:bb:bb:bb:bb:01', 20);
}
$r = BootPin::resolve($live['pin'], 'session', '10.2.0.99', 'bb:bb:bb:bb:bb:01', at(21));
$t->check('5 wrong PINs on one MAC lock that MAC', 'locked' === $r['result'] && 'mac:bb:bb:bb:bb:bb:01' === $r['key']);
$r = BootPin::resolve($live['pin'], 'session', '10.2.0.99', 'bb:bb:bb:bb:bb:02', at(21));
$t->check('another MAC from that address is not locked', 'ok' === $r['result']);

// The window: failures further apart than 5 minutes never add up.
$fresh();
$live = BootPin::issue('session', 12, 5, at(0));
wrongs(4, '10.3.0.1', '', 100);
wrongs(1, '10.3.0.1', '', 100 + 300);
$t->check(
    'a wrong PIN after the window ended starts a new count of 1',
    1 === $world->fails['ip:10.3.0.1']['bpfCount']
);
$r = wrongs(3, '10.3.0.1', '', 100 + 301);
$t->check('so 4 wrong PINs in the new window do not lock', 'wrong' === $r['result']
    && null === $world->fails['ip:10.3.0.1']['bpfLockedUntil']);
$r = BootPin::resolve($live['pin'], 'session', '10.3.0.1', '', at(100 + 302));
$t->check('and the right PIN works', 'ok' === $r['result']);
// 4 wrong inside the window, the 5th one second before it ends, locks.
$fresh();
wrongs(4, '10.3.0.2', '', 500);
wrongs(1, '10.3.0.2', '', 500 + 299);
$r = BootPin::resolve('000000', 'session', '10.3.0.2', '', at(500 + 300));
$t->check('the 5th wrong PIN inside the window locks', 'locked' === $r['result']);

// The server-wide key: 50 wrong PINs from 50 different clients pause everyone.
$fresh();
$live = BootPin::issue('session', 12, 5, at(0));
for ($i = 1; $i <= 49; $i++) {
    wrongs(1, "10.4." . intdiv($i, 250) . "." . ($i % 250), "cc:cc:cc:cc:" . dechex($i), 700);
}
$r = BootPin::resolve($live['pin'], 'session', '10.9.9.9', 'dd:dd:dd:dd:dd:dd', at(701));
$t->check('49 wrong PINs from many clients do not pause everyone', 'ok' === $r['result']);
wrongs(1, '10.4.1.1', 'cc:cc:cc:cc:ff', 702);
$r = BootPin::resolve($live['pin'], 'session', '10.9.9.9', 'dd:dd:dd:dd:dd:dd', at(703));
$t->check('the 50th wrong PIN pauses PIN entry for everyone', 'locked' === $r['result'] && 'all' === $r['key']);
$r = BootPin::resolve($live['pin'], 'session', '10.9.9.9', 'dd:dd:dd:dd:dd:dd', at(702 + 300));
$t->check('and it resumes 300 seconds later', 'ok' === $r['result']);

// ---------------------------------------------------------------------------
// 6. Uniqueness among active PINs: a clash draws again.
// ---------------------------------------------------------------------------
$fresh();
$world->setField('inserts', 0);
$world->setField('clashReads', 0);
$world->setField('clashes', 3);
$r = BootPin::issue('session', 12, 5, at(0));
$t->check('a PIN is drawn again after a clash and then issued', is_array($r));
$t->check('it took 4 draws', 4 === $world->clashReads);
$t->check('and stored one row', 1 === $world->inserts);

$fresh();
$world->setField('inserts', 0);
$world->setField('clashReads', 0);
$world->setField('clashes', 1000);
$r = BootPin::issue('session', 12, 5, at(0));
$t->check('issue() gives up when every draw clashes', false === $r);
$t->check('it drew BootPin::MAX_DRAWS times', BootPin::MAX_DRAWS === $world->clashReads);
$t->check('and stored nothing', 0 === $world->inserts);
$world->setField('clashes', 0);

// ---------------------------------------------------------------------------
// Counting a wrong PIN is ONE statement, so two cannot interleave.
// ---------------------------------------------------------------------------
$fresh();
$world->setField('failSql', []);
$world->setField('allSql', []);
BootPin::resolve('000000', 'session', '10.5.0.1', 'ee:ee:ee:ee:ee:01', at(900));
$failWrites = array_filter($world->allSql, function ($s) {
    return false !== strpos($s, '`bootPinFailures`')
        && 0 !== strpos($s, 'SELECT');
});
$t->check(
    'one wrong PIN writes bootPinFailures with 3 statements, one per key',
    3 === count($failWrites) && 3 === count($world->failSql)
);
$t->check(
    'each is a single INSERT ... ON DUPLICATE KEY UPDATE, not a read then a write',
    3 === count(array_filter($failWrites, function ($s) {
        return 0 === strpos($s, 'INSERT INTO `bootPinFailures`')
            && false !== strpos($s, 'ON DUPLICATE KEY UPDATE');
    }))
);
$t->check(
    'the first wrong PIN on each key is stored as a count of 1',
    1 === $world->fails['ip:10.5.0.1']['bpfCount']
    && 1 === $world->fails['mac:ee:ee:ee:ee:ee:01']['bpfCount']
    && 1 === $world->fails['all']['bpfCount']
);

// ---------------------------------------------------------------------------
// Revoking does not depend on the list: a PIN beyond its 500-row cap counts.
// ---------------------------------------------------------------------------
/**
 * A manager whose site scope the test decides.
 */
class PinWorldManager extends \FOG\Managers\BootPinManager
{
    /** @var array session ids the acting user may see */
    public $visible = [];
    /** @var array image ids the acting user may see */
    public $visibleImages = [];

    protected function sessionVisible($sessionID)
    {
        return in_array($sessionID, $this->visible, true);
    }

    protected function imageVisible($imageID)
    {
        return in_array($imageID, $this->visibleImages, true);
    }
}
$fresh();
$rows = [];
for ($i = 1; $i <= 600; $i++) {
    $rows[$i] = [
        'bpID' => $i,
        'bpHash' => hash('sha256', (string)$i),
        'bpScope' => 'session',
        // Pin 1 is the OLDEST of 600. Its session is 7; the rest are 8.
        'bpTargetID' => 1 === $i ? 7 : 8,
        'bpCreatedBy' => 5,
        'bpCreatedTime' => at($i),
        'bpExpires' => at(86400),
        'bpRevoked' => 0
    ];
}
$world->setField('pins', $rows);
$world->setField('allSql', []);
FogTestHarness::holdStorageEpochRead();
// The constructor reads the table's columns off the database; revokeMany()
// needs none of that.
$mgr = (new \ReflectionClass(PinWorldManager::class))
    ->newInstanceWithoutConstructor();
$mgr->visible = [7];
$t->check(
    'the oldest of 600 PINs, far past the newest 500, is revoked',
    1 === $mgr->revokeMany([1]) && 1 === $world->pins[1]['bpRevoked']
);
$t->check(
    'revoking reads no list: no statement carries a LIMIT or an ORDER BY',
    0 === count(array_filter($world->allSql, function ($s) {
        return false !== strpos($s, 'LIMIT') || false !== strpos($s, 'ORDER BY');
    }))
);
$t->check(
    'a PIN whose session this user cannot see is not revoked',
    0 === $mgr->revokeMany([2]) && 0 === $world->pins[2]['bpRevoked']
);
$t->check(
    'a PIN that does not exist revokes nothing',
    0 === $mgr->revokeMany([9999])
);
$t->check(
    'a mixed list revokes only what is visible, and each id once',
    1 === (function () use ($mgr, $world) {
        $world->setField('pins', array_map(function ($r) {
            $r['bpRevoked'] = 0;
            return $r;
        }, $world->pins));
        return $mgr->revokeMany([1, 1, 2, 3]);
    })()
);

// An image PIN is revoked on the image's visibility, not the session's.
$world->setField('pins', [
    1 => [
        'bpID' => 1, 'bpHash' => hash('sha256', '1'), 'bpScope' => 'image',
        'bpTargetID' => 21, 'bpCreatedBy' => 5, 'bpCreatedTime' => at(1),
        'bpExpires' => at(86400), 'bpRevoked' => 0
    ],
    2 => [
        'bpID' => 2, 'bpHash' => hash('sha256', '2'), 'bpScope' => 'image',
        'bpTargetID' => 22, 'bpCreatedBy' => 5, 'bpCreatedTime' => at(2),
        'bpExpires' => at(86400), 'bpRevoked' => 0
    ],
    3 => [
        'bpID' => 3, 'bpHash' => hash('sha256', '3'), 'bpScope' => 'group',
        'bpTargetID' => 21, 'bpCreatedBy' => 5, 'bpCreatedTime' => at(3),
        'bpExpires' => at(86400), 'bpRevoked' => 0
    ],
]);
$mgr->visible = [];
$mgr->visibleImages = [21];
$t->check(
    'an image PIN whose image this user can see is revoked',
    1 === $mgr->revokeMany([1]) && 1 === $world->pins[1]['bpRevoked']
);
$t->check(
    'an image PIN whose image this user cannot see is not',
    0 === $mgr->revokeMany([2]) && 0 === $world->pins[2]['bpRevoked']
);
$mgr->visible = [21];
$t->check(
    'a PIN of an unknown scope is not revoked, whatever the user can see',
    0 === $mgr->revokeMany([3]) && 0 === $world->pins[3]['bpRevoked']
);
$mgr->visible = [22];
$mgr->visibleImages = [];
$world->setField('pins', [
    1 => [
        'bpID' => 1, 'bpHash' => hash('sha256', '1'), 'bpScope' => 'image',
        'bpTargetID' => 22, 'bpCreatedBy' => 5, 'bpCreatedTime' => at(1),
        'bpExpires' => at(86400), 'bpRevoked' => 0
    ],
]);
$t->check(
    'seeing a SESSION with the same id does not reveal an image PIN',
    0 === $mgr->revokeMany([1]) && 0 === $world->pins[1]['bpRevoked']
);

// ---------------------------------------------------------------------------
// Unattended image PINs (#2639): stored on the row, returned by resolve().
// ---------------------------------------------------------------------------
$fresh();
pinSettings(6, 60);
$un = BootPin::issue('image', 21, 3, at(0), null, true);
$t->check(
    'an unattended image PIN stores bpUnattended = 1',
    is_array($un) && 1 === ($world->pins[$un['id']]['bpUnattended'] ?? null)
);
$r = BootPin::resolve($un['pin'], 'image', '10.9.0.1', '', at(60));
$t->check(
    'and resolve() returns it as unattended = 1',
    'ok' === $r['result'] && 1 === ($r['pin']['unattended'] ?? null)
);
$t->check(
    'and the bootpin.issued audit row says unattended=1',
    1 === count(array_filter($world->audit, function ($a) {
        return in_array('bootpin.issued', $a, true)
            && 0 < count(array_filter($a, function ($v) {
                return false !== strpos((string)$v, 'unattended=1');
            }));
    }))
);
$plain = BootPin::issue('image', 21, 3, at(0));
$t->check(
    'an image PIN issued with the default stores 0',
    is_array($plain) && 0 === ($world->pins[$plain['id']]['bpUnattended'] ?? null)
);
$r = BootPin::resolve($plain['pin'], 'image', '10.9.0.1', '', at(60));
$t->check(
    'and resolve() returns it as unattended = 0',
    'ok' === $r['result'] && 0 === ($r['pin']['unattended'] ?? null)
);
// issueForSession() takes no flag, and the issue() it calls refuses one
// for a session: a session PIN keeps its join screen.
$t->check(
    'issueForSession() has no unattended parameter; issueForImage() has one, default false',
    !in_array('unattended', array_map(function ($p) {
        return $p->getName();
    }, (new \ReflectionMethod(BootPin::class, 'issueForSession'))->getParameters()), true)
    && (function () {
        foreach ((new \ReflectionMethod(BootPin::class, 'issueForImage'))->getParameters() as $p) {
            if ('unattended' === $p->getName()) {
                return $p->isOptional() && false === $p->getDefaultValue();
            }
        }
        return false;
    })()
);
$sess = BootPin::issue('session', 12, 3, at(0), null, true);
$t->check(
    'a session PIN asked for as unattended stores 0',
    is_array($sess) && 0 === ($world->pins[$sess['id']]['bpUnattended'] ?? null)
);
$r = BootPin::resolve($sess['pin'], 'session', '10.9.0.1', '', at(60));
$t->check(
    'and resolve() returns it as unattended = 0',
    'ok' === $r['result'] && 0 === ($r['pin']['unattended'] ?? null)
);
// A warning, never a cap: an unattended PIN at the maximum lifetime issues.
$long = BootPin::issue('image', 21, 3, at(0), 1440, true);
$t->check(
    'an unattended PIN at the maximum lifetime (1440) still issues, unattended',
    is_array($long) && at(1440 * 60) === $long['expires']
    && 1 === ($world->pins[$long['id']]['bpUnattended'] ?? null)
);
// The expiry and the revoke apply to an unattended PIN as to any other.
$t->check(
    'an unattended PIN does not resolve once it has expired',
    'wrong' === BootPin::resolve($un['pin'], 'image', '10.9.0.2', '', at(3600))['result']
);
$t->check('an unattended PIN is revoked', true === BootPin::revoke($un['id']));
$t->check(
    'and a revoked unattended PIN does not resolve',
    'wrong' === BootPin::resolve($un['pin'], 'image', '10.9.0.3', '', at(60))['result']
);

$t->finish();
