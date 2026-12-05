<?php
/**
 * The image deploy policy (#2429, phase 2): Off, Warn and Require Verified.
 *
 * FOG\Util\DeployPolicy is the one home of the rule. This drives the real
 * class against a fake database and pins:
 *
 *  1. mode() normalizes the setting: warn and require, any case, any space;
 *     every other value, and no value, is off.
 *  2. A copy is verified when its row is verified at the image's current
 *     generation. Not Verified, Pending, Stale, Failed, Unavailable and no
 *     row are not.
 *  3. The legacy image rule: a generation 0 image with no row is refused
 *     under Require Verified until an administrator verifies it, and it is
 *     the one named branch copyIsVerified() takes for that.
 *  4. verifiedNodeIDs() reads every node in one query. filterCandidates()
 *     filters under Require Verified and returns the input, with no query,
 *     under Off and Warn.
 *  5. assertNodeVerified() runs no verification query under Off, does nothing
 *     under Warn, and throws DeployRefused under Require Verified, naming the
 *     master for a multicast session. warnIfUnverified() writes under Warn
 *     only, once for each scope (a task or a session).
 *  6. The creation layer refuses under Require Verified and does nothing
 *     else; Off and Warn query nothing.
 *
 * Usage: php tests/deploy-policy.test.php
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

use FOG\Exception\DeployRefused;
use FOG\Util\DeployPolicy;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/verify-rows.php';

FogTestHarness::boot('deploy-policy');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Sets the policy setting.
 *
 * @param string $value The stored value.
 *
 * @return void
 */
$setMode = static function ($value) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [DeployPolicy::SETTING => ['value' => $value, 'ts' => time()]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};

// The table the fake database answers from. [node id => [state, generation]];
// a node not listed has no row. The image's generation is $imageGen.
$imageGen = 3;
$rows = [
    1 => ['verified', 3],
    2 => ['verified', 2],
    3 => ['failed', 3],
    4 => ['pending', 3],
    5 => ['unavailable', 3],
    7 => ['notverified', 3],
];
$GLOBALS['verifyQueries'] = 0;
$db->responder = function ($sql, $binds) use (&$rows, &$imageGen) {
    if (false === strpos($sql, 'imageVerifications')) {
        return null;
    }
    $GLOBALS['verifyQueries']++;
    // The statement is a LEFT JOIN from images: a row for each node that has
    // one, else one row with no node.
    return verifyRowsForBinds($binds, $rows, $imageGen);
};

/**
 * A stub with get(), for an image, a node or a group.
 *
 * @param array $fields The fields.
 *
 * @return object
 */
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

// 1. mode().
foreach ([
    'off' => 'off',
    'warn' => 'warn',
    'require' => 'require',
    ' Require ' => 'require',
    'WARN' => 'warn',
    '' => 'off',
    'block' => 'off',
    'on' => 'off',
    '1' => 'off',
] as $stored => $want) {
    $setMode($stored);
    $t->check(
        'mode(' . var_export($stored, true) . ') is ' . $want,
        $want === DeployPolicy::mode()
    );
}
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$t->check('no setting row is off', 'off' === DeployPolicy::mode());

// 2. The rule, node by node.
$states = DeployPolicy::nodeStates(9, [1, 2, 3, 4, 5, 6, 7]);
$t->check(
    'verified at the current generation is verified',
    true === $states[1]['verified'] && 'verified' === $states[1]['state']
);
$t->check(
    'verified at an older generation is stale, not verified',
    false === $states[2]['verified'] && 'stale' === $states[2]['state']
);
$t->check(
    'failed is not verified',
    false === $states[3]['verified'] && 'failed' === $states[3]['state']
);
$t->check(
    'pending is not verified',
    false === $states[4]['verified'] && 'pending' === $states[4]['state']
);
$t->check(
    'unavailable is not verified',
    false === $states[5]['verified'] && 'unavailable' === $states[5]['state']
);
$t->check(
    'no row is not verified',
    false === $states[6]['verified'] && 'notverified' === $states[6]['state']
);
$t->check(
    'a notverified row is not verified',
    false === $states[7]['verified']
);
$t->check('one query reads seven nodes', 1 === $GLOBALS['verifyQueries']);
$t->check(
    'verifiedNodeIDs() keeps the verified subset, in the order given',
    [1] === DeployPolicy::verifiedNodeIDs(9, [6, 3, 1, 2])
);
$t->check('an empty candidate list reads nothing', [] === DeployPolicy::nodeStates(9, []));

// 3. The legacy image rule.
$imageGen = 0;
$rows = [2 => ['verified', 0]];
$legacy = DeployPolicy::nodeStates(9, [1, 2]);
$t->check(
    'a generation 0 image with no row has no verified copy (the legacy rule)',
    false === $legacy[1]['verified']
);
$t->check(
    'a generation 0 image an administrator verified is verified',
    true === $legacy[2]['verified']
);
$t->check(
    'the legacy rule is the named constant, false: an unverified legacy image is refused',
    false === DeployPolicy::copyIsVerified(null, 0, 0)
        && true === DeployPolicy::copyIsVerified('verified', 0, 0)
        && false === DeployPolicy::copyIsVerified(null, 0, 4)
);
$imageGen = 3;
$rows = [
    1 => ['verified', 3],
    2 => ['verified', 2],
    3 => ['failed', 3],
];

// 4. filterCandidates() per mode.
$setMode('require');
$GLOBALS['verifyQueries'] = 0;
$t->check(
    'require: filterCandidates() returns the verified subset',
    [1] === DeployPolicy::filterCandidates(9, [1, 2, 3, 6])
);
$t->check('require: it asked once', 1 === $GLOBALS['verifyQueries']);
foreach (['off', 'warn', 'junk'] as $mode) {
    $setMode($mode);
    $GLOBALS['verifyQueries'] = 0;
    $t->check(
        $mode . ': filterCandidates() returns the input unchanged',
        [1, 2, 3, 6] === DeployPolicy::filterCandidates(9, [1, 2, 3, 6])
    );
    $t->check($mode . ': and runs no verification query', 0 === $GLOBALS['verifyQueries']);
}

// 5. check().
$Image = $thing(['id' => 9, 'name' => 'win11']);
$good = $thing(['id' => 1, 'name' => 'node-a']);
$bad = $thing(['id' => 2, 'name' => 'node-b']);
$none = $thing(['id' => 6, 'name' => 'node-c']);

$setMode('off');
$GLOBALS['verifyQueries'] = 0;
DeployPolicy::assertNodeVerified($Image, $bad);
DeployPolicy::assertNodeVerified($Image, $none, true);
DeployPolicy::warnIfUnverified($Image, $bad, 'task 1');
$t->check('off: isOff() is true', true === DeployPolicy::isOff());
$t->check('off: nothing refuses and nothing logs', [] === FogTestHarness::getStatic('DeployPolicy', '_warned'));
$t->check('off: no verification query runs', 0 === $GLOBALS['verifyQueries']);

$setMode('require');
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $good);
} catch (\Exception $e) {
    $threw = $e;
}
$t->check('require: a verified node passes', null === $threw);
$GLOBALS['verifyQueries'] = 0;
DeployPolicy::warnIfUnverified($Image, $bad, 'task 1');
$t->check(
    'require: warnIfUnverified() writes nothing and runs no query',
    0 === $GLOBALS['verifyQueries']
        && [] === FogTestHarness::getStatic('DeployPolicy', '_warned')
);

foreach ([[$bad, 'Stale'], [$none, 'Not Verified']] as $case) {
    $threw = null;
    try {
        DeployPolicy::assertNodeVerified($Image, $case[0]);
    } catch (\Exception $e) {
        $threw = $e;
    }
    $t->check(
        'require: ' . $case[1] . ' is refused with DeployRefused',
        $threw instanceof DeployRefused
    );
    $t->check(
        'the refusal names the image, the node and the state',
        $threw
            && false !== strpos($threw->getMessage(), 'win11')
            && false !== strpos($threw->getMessage(), $case[0]->get('name'))
            && false !== strpos($threw->getMessage(), $case[1])
            && false !== strpos($threw->getMessage(), '(policy Require Verified)')
    );
}
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $none, true);
} catch (\Exception $e) {
    $threw = $e;
}
$t->check(
    'require: a multicast session whose master is not verified is refused, naming the master',
    $threw instanceof DeployRefused
        && false !== strpos($threw->getMessage(), 'master node node-c')
        && false !== strpos($threw->getMessage(), 'multicast session')
);

$setMode('warn');
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $bad);
    DeployPolicy::warnIfUnverified($Image, $bad, 'task 1');
    DeployPolicy::warnIfUnverified($Image, $bad, 'task 1');
    DeployPolicy::warnIfUnverified($Image, $good, 'task 2');
    DeployPolicy::warnIfUnverified($Image, $bad, 'session 4');
} catch (\Exception $e) {
    $threw = $e;
}
$t->check('warn: an unverified node never refuses', null === $threw);
// One line for a scope however often it is asked, none for a verified copy.
$warned = FogTestHarness::getStatic('DeployPolicy', '_warned');
$t->check(
    'warn: one line for each scope with an unverified copy, none for a verified one',
    ['task 1', 'session 4'] === array_keys($warned)
);
// The same image and node on a later task is a new deploy: a new line.
DeployPolicy::warnIfUnverified($Image, $bad, 'task 3');
$t->check(
    'warn: the same node on another task writes its own line',
    ['task 1', 'session 4', 'task 3'] === array_keys(FogTestHarness::getStatic('DeployPolicy', '_warned'))
);

// 6. The creation layer.
// assertImageHasVerifiedCopy() loads groups, so tests/deploy-policy-creation.test.php
// drives it through the real Group::createImagePackage(). Here: Off and Warn.
$setMode('off');
$GLOBALS['verifyQueries'] = 0;
DeployPolicy::assertImageHasVerifiedCopy($Image);
DeployPolicy::assertNodeVerified($Image, $bad);
$t->check('off: the creation layer refuses nothing and queries nothing', 0 === $GLOBALS['verifyQueries']);
$setMode('warn');
DeployPolicy::assertImageHasVerifiedCopy($Image);
DeployPolicy::assertNodeVerified($Image, $bad);
$t->check('warn: the creation layer refuses nothing and queries nothing', 0 === $GLOBALS['verifyQueries']);

$setMode('require');
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $none);
} catch (\Exception $e) {
    $threw = $e;
}
$t->check(
    'require: assertNodeVerified() refuses an unverified node',
    $threw instanceof DeployRefused
);
$threw = null;
try {
    DeployPolicy::assertNodeVerified($Image, $good);
} catch (\Exception $e) {
    $threw = $e;
}
$t->check('require: assertNodeVerified() passes a verified node', null === $threw);

$t->finish();
