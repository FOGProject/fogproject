<?php
/**
 * The daemon descriptors still say what the four daemons used to say.
 *
 * ImageReplicator/SnapinReplicator were ~90% the same file and now share
 * FOGReplicator (both are passes of SyncReplicator since #2336); ImageSize/SnapinHash likewise now share FOGItemScanner. The sequence moving into a base is safe; what is not
 * safe is the configuration that came with it, because it is now a table of
 * bare strings and a transcription error in one of them is silent:
 *
 *   - a wrong settings prefix reads as "unset" and the daemon falls back to
 *     a default, so it runs on the wrong tty writing the wrong log and
 *     ignores the admin's GLOBALENABLED switch entirely;
 *   - a wrong route or association field asks the API for the wrong class
 *     and replicates nothing, with no error;
 *   - a wrong default tty or log filename only shows up when someone goes
 *     looking for output that is not where it has been for a decade.
 *
 * Every expectation below was taken from the pre-refactor files (commit
 * b25193faf: imagereplicator.class.php and snapinreplicator.class.php as
 * they stood before FOGReplicator existed), so this is a characterization
 * test in the proper sense -- it describes what shipped, not what the new
 * code happens to do.
 *
 * The message assertions are the other half. They are checked as LITERAL
 * _() calls in the source, because gettext extracts msgids from source
 * text: the moment someone "tidies" these into _("There are no $noun
 * available!") the string stops being translated and stops appearing in
 * the .pot, silently and permanently. That is a live bug class in this
 * repo, not a hypothetical.
 *
 * Usage: php tests/service-daemon-descriptors.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG;

if (!function_exists('_')) {
    /**
     * Stands in for ext-gettext when it is absent.
     *
     * @param string $msgid The message.
     *
     * @return string
     */
    function _($msgid)
    {
        return $msgid;
    }
}

/**
 * Stand-in for the real base.
 *
 * FOGService reaches the database on construction and the descriptors do
 * not, so the chain is cut here and the tables are read directly.
 */
abstract class FOGService
{
    public static $sleeptime = '';
    public static $log = '';
    public static $dev = '';
    public static $zzz = 0;
}

// Publishes the FOGService stub above as FOG\Service\FOGService, the name
// FOGReplicator and FOGItemScanner extend since Move 2.
require_once __DIR__ . '/lib/stub-buckets.php';

$svcdir = dirname(__DIR__) . '/packages/web/src/Service';
require_once dirname($svcdir) . '/Util/ServiceLog.php';
require_once $svcdir . '/FOGReplicator.php';
require_once $svcdir . '/SyncReplicator.php';
require_once $svcdir . '/FOGItemScanner.php';
require_once $svcdir . '/ImageSize.php';
require_once $svcdir . '/SnapinHash.php';

$failures = [];
$checks = 0;

/**
 * Records one assertion.
 *
 * @param string $label What is being asserted.
 * @param mixed  $got   The observed value.
 * @param mixed  $want  The required value.
 *
 * @return void
 */
function is($label, $got, $want)
{
    global $failures, $checks;
    $checks++;
    if ($got !== $want) {
        $failures[] = sprintf(
            '%s (got %s, wanted %s)',
            $label,
            var_export($got, true),
            var_export($want, true)
        );
    }
}

/**
 * Records one boolean assertion.
 *
 * @param string $label What is being asserted.
 * @param bool   $cond  Whether it held.
 *
 * @return void
 */
function check($label, $cond)
{
    global $failures, $checks;
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

/**
 * Reads a class' protected descriptor.
 *
 * @param string $class The class name.
 *
 * @return array
 */
function descriptorOf($class)
{
    // 'Class#1' is the second descriptor of descriptors(): the snapin pass
    // that SyncReplicator runs after the sync paths, and 'Class#2' the image
    // pass after that (#2336).
    $pass = null;
    if (false !== strpos($class, '#')) {
        list($class, $pass) = explode('#', $class);
    }
    $ref = new \ReflectionClass($class);
    $obj = $ref->newInstanceWithoutConstructor();
    $method = $ref->getMethod(null === $pass ? 'descriptor' : 'descriptors');
    $method->setAccessible(true);
    $got = (array)$method->invoke($obj);
    return null === $pass ? $got : (array)$got[(int)$pass];
}

// --- the tables, as they stood before the base existed ---------------------

$expected = [
    // The image pass of the sync service (#2336). It is the old image table,
    // except that the service-level keys now name the one sync service, and
    // it names its transfer logs after the old image log.
    'FOG\Service\SyncReplicator#2' => [
        'sleeptime' => 'SYNCREPSLEEPTIME',
        'route' => 'image',
        'assocRoute' => 'imageassociation',
        'assocField' => 'imageID',
        'model' => 'Image',
        'nodesInEveryGroup' => false,
        'deleteField' => null,
        'enabledSetting' => 'SYNCREPLICATORIMAGESENABLED',
        'transferLog' => 'fogreplicator.log',
        'msg' => [
            'kindOff' => 'Image replication is turned off.',
            'starting' => 'Starting Image Replication',
            'kind' => 'image replication',
            'none' => 'There are no images available!',
            'associate' => 'images to a storage group',
            'notSyncing' => 'Not syncing Image'
        ]
    ],
    // The snapin pass of the sync service. It is the old snapin table, except
    // that the service-level keys now name the one sync service (#2336).
    'FOG\Service\SyncReplicator#1' => [
        'sleeptime' => 'SYNCREPSLEEPTIME',
        'route' => 'snapin',
        'assocRoute' => 'snapingroupassociation',
        'assocField' => 'snapinID',
        'model' => 'Snapin',
        'nodesInEveryGroup' => false,
        'deleteField' => null,
        'msg' => [
            'starting' => 'Starting Snapin Replication',
            'kind' => 'snapin replication',
            'none' => 'There are no snapins available!',
            'associate' => 'snapins to a storage group',
            'notSyncing' => 'Not syncing Snapin'
        ]
    ],
    'FOG\Service\SyncReplicator' => [
        'sleeptime' => 'SYNCREPSLEEPTIME',
        'prefix' => 'SYNCREPLICATOR',
        'log' => 'fogsyncreplicator.log',
        'dev' => '/dev/tty5',
        'route' => 'syncpath',
        'assocRoute' => 'syncpathassociation',
        'assocField' => 'syncpathID',
        'model' => 'SyncPath',
        'nodesInEveryGroup' => true,
        'deleteField' => 'deleteOnTarget',
        'msg' => [
            'disabled' => ' * Sync path replication is globally disabled',
            'starting' => 'Starting Sync Path Replication',
            'kind' => 'sync path replication',
            'none' => 'There are no sync paths available!',
            'associate' => 'sync paths to a storage group',
            'notSyncing' => 'Not syncing Sync Path',
            'notAssociated' => 'This group is not associated with any sync path. It copies its own files to its nodes only.'
        ]
    ],
    'FOG\Service\ImageSize' => [
        'sleeptime' => 'IMAGESIZESLEEPTIME',
        'prefix' => 'IMAGESIZE',
        'log' => 'fogimagesize.log',
        'dev' => '/dev/tty3',
        'zzz' => 3600,
        'route' => 'image',
        'model' => 'Image',
        'nodePathField' => 'path',
        'itemFileField' => 'path',
        'msg' => [
            'disabled' => ' * Image size is globally disabled',
            'starting' => 'Starting Image Size Service',
            'finding' => 'Finding any images associated',
            'none' => 'No images associated with this group as master',
            'plural' => 'images',
            'singular' => 'image',
            'tail' => 'to update size values as needed',
            'trying' => 'Trying image size for',
            'getting' => 'Getting image size for'
        ]
    ],
    'FOG\Service\SnapinHash' => [
        'sleeptime' => 'SNAPINHASHSLEEPTIME',
        'prefix' => 'SNAPINHASH',
        'log' => 'fogsnapinhash.log',
        'dev' => '/dev/tty6',
        'zzz' => 1800,
        'route' => 'snapin',
        'model' => 'Snapin',
        'nodePathField' => 'snapinpath',
        'itemFileField' => 'file',
        'msg' => [
            'disabled' => ' * Snapin hash is globally disabled',
            'starting' => 'Starting Snapin Hashing Service',
            'finding' => 'Finding any snapins associated',
            'none' => 'No snapins associated with this group as master',
            'plural' => 'snapins',
            'singular' => 'snapin',
            'tail' => 'to update hash values as needed',
            'trying' => 'Trying Snapin hash for',
            'getting' => 'Getting snapin hash and size for'
        ]
    ]
];

foreach ($expected as $class => $want) {
    $short = substr($class, strrpos($class, '\\') + 1);
    $desc = descriptorOf($class);

    $realClass = explode('#', $class)[0];
    is($short . ' reads its sleeptime from the same setting',
        $realClass::$sleeptime, $want['sleeptime']);

    foreach ($want as $key => $value) {
        if ('sleeptime' === $key || 'msg' === $key) {
            continue;
        }
        if ('log' === $key) {
            // One list holds the default log of every service (#3924).
            is(
                $short . ' default log',
                \FOG\Util\ServiceLog::DEFAULTS[$want['prefix'] . 'LOGFILENAME'],
                $value
            );
            continue;
        }
        is(sprintf('%s %s', $short, $key), $desc[$key] ?? null, $value);
    }
    foreach ($want['msg'] as $key => $text) {
        is(sprintf('%s msg.%s', $short, $key), $desc['msg'][$key] ?? null, $text);
    }
}

// --- every key the base reads is present in every descriptor ---------------
//
// _d() throws on a missing key rather than returning null, which is the
// right failure but only fires on the code path that needed it -- and the
// replication path needs a database. Reading the base's own _d() calls out
// of its source and demanding each key exist covers all of them at once,
// and keeps covering a key added later.

$bases = [
    'FOG\Service\SyncReplicator#2' => 'FOGReplicator',
    'FOG\Service\SyncReplicator#1' => 'FOGReplicator',
    'FOG\Service\SyncReplicator' => 'FOGReplicator',
    'FOG\Service\ImageSize' => 'FOGItemScanner',
    'FOG\Service\SnapinHash' => 'FOGItemScanner'
];
$baseSrc = '';
foreach (array_unique($bases) as $file) {
    $src = file_get_contents($svcdir . '/' . $file . '.php');
    $baseSrc .= $src;
    preg_match_all(
        "/(?:\\\$this->_?d)\('([a-zA-Z]+)'(?:,\s*'([a-zA-Z]+)')?\)/",
        $src,
        $found,
        PREG_SET_ORDER
    );
    check($file . ' actually reads its descriptor', count($found) > 5);
}
foreach ($expected as $class => $want) {
    $short = substr($class, strrpos($class, '\\') + 1);
    $desc = descriptorOf($class);
    preg_match_all(
        "/(?:\\\$this->_?d)\('([a-zA-Z]+)'(?:,\s*'([a-zA-Z]+)')?\)/",
        file_get_contents($svcdir . '/' . $bases[$class] . '.php'),
        $m,
        PREG_SET_ORDER
    );
    foreach ($m as $use) {
        $key = $use[1];
        $sub = $use[2] ?? '';
        // A pass entry after the first carries pass keys only. The base
        // reads the rest from the service descriptor, outside any pass, and
        // msg.notAssociated only when the pass sets nodesInEveryGroup.
        if (false !== strpos($class, '#')
            && (in_array($key, ['prefix', 'dev'], true)
                || 'disabled' === $sub
                || ('notAssociated' === $sub && !$desc['nodesInEveryGroup']))
        ) {
            check(
                sprintf('%s leaves out "%s%s"', $short, $key, '' === $sub ? '' : '.' . $sub),
                !array_key_exists($key, $desc)
                || '' === $sub
                || !array_key_exists($sub, (array)$desc[$key])
            );
            continue;
        }
        if ('' === $sub) {
            check(
                sprintf('%s supplies "%s", which the base reads', $short, $key),
                array_key_exists($key, $desc)
            );
            continue;
        }
        check(
            sprintf('%s supplies "%s.%s", which the base reads', $short, $key, $sub),
            array_key_exists($key, $desc)
            && array_key_exists($sub, (array)$desc[$key])
        );
    }
}

// --- the msgids stay literal ----------------------------------------------

foreach (['SyncReplicator', 'ImageSize', 'SnapinHash'] as $file) {
    $src = file_get_contents($svcdir . '/' . $file . '.php');
    $short = $file;
    check(
        $short . ' builds no msgid from a variable',
        !preg_match('/_\(\s*[^\'")]*\$/', $src)
        && !preg_match('/_\(\s*sprintf/', $src)
        && !preg_match('/_\([^)]*\.\s*\$/', $src)
    );
    check(
        $short . ' still carries its messages as literal _() calls',
        substr_count($src, "_('") >= 6
    );
}

// The base must not translate a string it was handed: msgDisabled() and the
// rest arrive already translated, and _($alreadyTranslated) is the runtime
// msgid trap wearing a different hat -- it looks up the TRANSLATION as a
// msgid, misses, and is a no-op that only ever confuses whoever reads it.
check(
    'the base does not re-translate a message it was given',
    false === strpos($baseSrc, '_($e->getMessage())')
    && !preg_match('/_\(\s*\$this->_?d\(/', $baseSrc)
);

// --- report ----------------------------------------------------------------

if (count($failures)) {
    fwrite(STDERR, sprintf("FAIL (%d of %d)\n", count($failures), $checks));
    foreach ($failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }
    exit(1);
}

printf("ok  %d checks passed\n", $checks);
exit(0);
