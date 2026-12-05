<?php
/**
 * The validity period of a verified copy (#2429, phase 3).
 *
 * IMAGEVERIFYVALIDDAYS says how many days a Verified copy stays verified,
 * counted from ivReadAt, the time the oldest file of the copy was read.
 * ImageIntegrity::derive() turns a copy that would be Verified into the
 * derived state Expired, and DeployPolicy::nodeStates() reads that state and
 * the verified flag with its ONE query. This drives the real classes against a
 * fake database and pins:
 *
 *  1. N = 0 changes nothing: a Verified copy stays verified whatever its
 *     readAt, a NULL readAt included.
 *  2. N > 0 and a readAt older than N days: not verified, state expired.
 *  3. N > 0 and a readAt inside the period: verified.
 *  4. N > 0 and a NULL readAt: expired.
 *  5. Only a Verified copy expires: Failed and Stale keep their state.
 *  6. nodeStates() still issues exactly one query, with the setting on.
 *  7. The cutoff is N days before the storage-zone clock (storageNow()), in
 *     PHP.
 *  8. The refusal under Require Verified and the Warn line name Expired.
 *
 * Usage: php tests/deploy-policy-validity.test.php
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

use FOG\Base\FOGBase;
use FOG\Exception\DeployRefused;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageIntegrity;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/verify-rows.php';

FogTestHarness::boot('deploy-policy-validity');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Sets the two settings.
 *
 * @param string $mode The deploy policy.
 * @param int    $days IMAGEVERIFYVALIDDAYS.
 *
 * @return void
 */
$setSettings = static function ($mode, $days) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [
            DeployPolicy::SETTING => ['value' => $mode, 'ts' => time()],
            'IMAGEVERIFYVALIDDAYS' => ['value' => (string)$days, 'ts' => time()]
        ]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};

/**
 * A storage-zone datetime some days ago.
 *
 * @param int $days How many days back.
 *
 * @return string
 */
$ago = static function ($days) {
    return FOGBase::niceDate('now')
        ->modify('-' . $days . ' days')
        ->format('Y-m-d H:i:s');
};

// nodeID => [ivState, ivGeneration, ivReadAt]. The image is at generation 3.
$rows = [
    1 => ['verified', 3, $ago(2)],
    2 => ['verified', 3, $ago(40)],
    3 => ['verified', 3, null],
    4 => ['failed', 3, $ago(40)],
    5 => ['verified', 2, $ago(40)],
];
$GLOBALS['verifyQueries'] = 0;
$db->responder = function ($sql, $binds) use (&$rows) {
    if (false === strpos($sql, 'imageVerifications')) {
        return null;
    }
    $GLOBALS['verifyQueries']++;
    return verifyRowsForBinds($binds, $rows, 3);
};

$thing = static function (array $fields) {
    return new class ($fields) {
        private $_f;
        public function __construct($f)
        {
            $this->_f = $f;
        }
        public function get($key)
        {
            return $this->_f[$key] ?? '';
        }
        public function isValid()
        {
            return true;
        }
    };
};

// 1. N = 0 is today's behavior.
$setSettings('require', 0);
$states = DeployPolicy::nodeStates(9, [1, 2, 3, 4, 5]);
$t->check(
    'N=0: a verified copy read 40 days ago is verified',
    true === $states[2]['verified'] && 'verified' === $states[2]['state']
);
$t->check(
    'N=0: a verified copy with no readAt is verified',
    true === $states[3]['verified'] && 'verified' === $states[3]['state']
);
$t->check('N=0: no cutoff', null === ImageIntegrity::validCutoff());

// 2 to 5. N = 30.
$setSettings('require', 30);
$GLOBALS['verifyQueries'] = 0;
$states = DeployPolicy::nodeStates(9, [1, 2, 3, 4, 5]);
$t->check(
    'N=30: a read 2 days ago is verified',
    true === $states[1]['verified'] && 'verified' === $states[1]['state']
);
$t->check(
    'N=30: a read 40 days ago is not verified and its state is expired',
    false === $states[2]['verified'] && 'expired' === $states[2]['state']
);
$t->check(
    'N=30: a NULL readAt is expired',
    false === $states[3]['verified'] && 'expired' === $states[3]['state']
);
$t->check(
    'N=30: a failed copy stays failed',
    'failed' === $states[4]['state']
);
$t->check(
    'N=30: a stale copy stays stale',
    'stale' === $states[5]['state']
);
$t->check(
    'N=30: nodeStates() issues exactly one query for five nodes',
    1 === $GLOBALS['verifyQueries']
);
$t->check(
    'the label of the state is Expired',
    'Expired' === ImageIntegrity::label(ImageIntegrity::EXPIRED)
);

// 7. The cutoff is N days before the storage-zone clock.
$cutoff = (string)ImageIntegrity::validCutoff();
$want = strtotime($ago(30));
$t->check(
    'the cutoff is 30 days before the storage-zone clock',
    abs(strtotime($cutoff) - $want) < 5
);

// A boundary: a read just inside the period is verified, just outside is not.
$t->check(
    'derive(): a read one hour inside the cutoff is verified',
    'verified' === ImageIntegrity::derive(
        'verified',
        3,
        3,
        date('Y-m-d H:i:s', strtotime($cutoff) + 3600),
        $cutoff
    )
);
$t->check(
    'derive(): a read one hour before the cutoff is expired',
    'expired' === ImageIntegrity::derive(
        'verified',
        3,
        3,
        date('Y-m-d H:i:s', strtotime($cutoff) - 3600),
        $cutoff
    )
);

// 8. The messages name Expired.
$Image = $thing(['id' => 9, 'name' => 'win11']);
$old = $thing(['id' => 2, 'name' => 'node-b']);
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $old);
} catch (\Exception $e) {
    $threw = $e;
}
$t->check(
    'require: the refusal of an expired copy names Expired',
    $threw instanceof DeployRefused
        && false !== strpos($threw->getMessage(), '(Expired)')
);
$setSettings('warn', 30);
$line = DeployPolicy::warnIfUnverified($Image, $old, 'task 1');
$t->check(
    'warn: the line for an expired copy names Expired',
    is_string($line) && false !== strpos($line, '(Expired)')
);

$t->finish();
