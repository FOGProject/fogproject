<?php
/**
 * The runner a machine request declares, and the admission rule that reads
 * it (#3029 phase 2, U3).
 *
 * FOS and the FOG WinPE script call the same machine endpoints. A WIM task
 * runs only in WinPE; a Partclone task runs only in FOS. So
 * ImagingEngine::refusal() takes the runner, and
 * ImagingEngine::runnerFromRequest() decides it from the request:
 *
 *  - who asks: WinPE only for a POST engine exactly "wim" with a supported
 *    winpever. Every other request is FOS, which is what FOS sends today;
 *  - the matrix: engine x runner x multicast. FOS keeps the phase 1
 *    answers; WinPE takes a unicast WIM task and nothing else;
 *  - fails closed: an unknown runner refuses; an image whose engine cannot
 *    be read throws, and the throw is not turned into an admission;
 *  - edge input: case, an empty engine, an unknown engine, an array, the
 *    query string only, winpever 0, 999, 01, empty or an array. (Edge
 *    spaces never reach here: Initiator::sanitizeItems() trims $_POST.)
 *  - the data state (#3690): state x engine x capture through
 *    dataRefusal(), refusal(), assertAllowed() and hostTaskRefusal();
 *
 * Needs no database.
 *
 * Usage: php tests/imaging-engine-runner.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('imaging-engine-runner');

use FOG\Util\ImagingEngine;

/**
 * An image stand-in: get() over an array, or a get() that throws.
 */
class RunnerTestImage
{
    /** @var array */
    private $_fields;

    /** @var bool */
    private $_throws;

    /**
     * @param array $fields the fields
     * @param bool  $throws whether get() throws
     */
    public function __construct(array $fields, bool $throws = false)
    {
        $this->_fields = $fields;
        $this->_throws = $throws;
    }

    /**
     * @param string $key the field
     *
     * @return mixed
     */
    public function get($key = '')
    {
        if ($this->_throws) {
            throw new \RuntimeException('engine read failed');
        }
        return $this->_fields[$key] ?? null;
    }
}

$t = new FogChecks();

/**
 * Runs a callable and returns its result, or 'THROWN <message>'.
 *
 * @param callable $fn the call
 *
 * @return mixed
 */
function runnerTry(callable $fn)
{
    try {
        return $fn();
    } catch (\Throwable $e) {
        return 'THROWN ' . $e->getMessage();
    }
}

// The runner values, as literals: the checks below pin RUNNER_FOS and
// RUNNER_WINPE through what runnerFromRequest() returns.
$fos = 'fos';
$winpe = 'winpe';

// ----- who asks: the runner a request declares

$read = function ($post) {
    return runnerTry(function () use ($post) {
        return ImagingEngine::runnerFromRequest($post);
    });
};
foreach ([
    'no engine (FOS today)' => [[], $fos],
    'engine=wim with winpever=1' => [['engine' => 'wim', 'winpever' => '1'], $winpe],
    'engine=WIM (case)' => [['engine' => 'WIM', 'winpever' => '1'], $fos],
    'engine=Wim (case)' => [['engine' => 'Wim', 'winpever' => '1'], $fos],
    'engine empty' => [['engine' => '', 'winpever' => '1'], $fos],
    'engine=partclone' => [['engine' => 'partclone', 'winpever' => '1'], $fos],
    'engine unknown' => [['engine' => 'dism', 'winpever' => '1'], $fos],
    'engine[]=wim (an array)' => [['engine' => ['wim'], 'winpever' => '1'], $fos],
    'engine null' => [['engine' => null, 'winpever' => '1'], $fos],
] as $label => [$post, $want]) {
    $got = $read($post);
    $t->check("runner: $label is $want (got " . json_encode($got) . ')', $want === $got);
}
// A declared WinPE with a protocol this server does not speak is refused,
// with its own reason, not read as FOS: the script records the reason
// through taskerror.php.
foreach ([
    'no winpever' => ['engine' => 'wim'],
    'winpever=0' => ['engine' => 'wim', 'winpever' => '0'],
    'winpever=999' => ['engine' => 'wim', 'winpever' => '999'],
    'winpever empty' => ['engine' => 'wim', 'winpever' => ''],
    'winpever=01' => ['engine' => 'wim', 'winpever' => '01'],
    'winpever[]=1' => ['engine' => 'wim', 'winpever' => ['1']],
    'winpever as an int' => ['engine' => 'wim', 'winpever' => 1],
] as $label => $post) {
    $got = $read($post);
    $t->check(
        "runner: engine=wim with $label is refused (got " . json_encode($got) . ')',
        is_string($got) && 0 === strpos($got, 'THROWN ') && false !== stripos($got, 'protocol')
    );
}
// POST only: the query string cannot declare the runner.
$_GET = ['engine' => 'wim', 'winpever' => '1'];
$_POST = [];
$got = runnerTry(function () {
    return ImagingEngine::runnerFromRequest();
});
$t->check('runner: engine=wim in the query string only is FOS (got ' . json_encode($got) . ')', $fos === $got);
$_GET = [];
$_POST = ['engine' => 'wim', 'winpever' => '1'];
$got = runnerTry(function () {
    return ImagingEngine::runnerFromRequest();
});
$t->check('runner: with no argument it reads the POST body (got ' . json_encode($got) . ')', $winpe === $got);
$_POST = [];

// ----- the matrix: engine x runner x multicast

$partclone = new RunnerTestImage(['engine' => 'partclone']);
$legacy = new RunnerTestImage([]);
$emptyEngine = new RunnerTestImage(['engine' => '']);
$wim = new RunnerTestImage(['engine' => 'wim']);
$upperWim = new RunnerTestImage(['engine' => 'WIM']);
$unknown = new RunnerTestImage(['engine' => 'dism']);
$broken = new RunnerTestImage([], true);

$refuse = function ($image, bool $multicast, string $runner) {
    return runnerTry(function () use ($image, $multicast, $runner) {
        return ImagingEngine::refusal($image, $multicast, $runner);
    });
};
$admitted = function ($r) {
    return '' === $r;
};
$says = function (string $text) {
    return function ($r) use ($text) {
        return is_string($r) && '' !== $r && 0 !== strpos($r, 'THROWN ')
            && false !== strpos($r, $text);
    };
};

foreach ([
    // FOS: the phase 1 answers, unchanged.
    ['FOS, partclone, unicast', $partclone, false, $fos, $admitted],
    ['FOS, partclone, multicast', $partclone, true, $fos, $admitted],
    ['FOS, a legacy image with no engine', $legacy, false, $fos, $admitted],
    ['FOS, an empty engine', $emptyEngine, false, $fos, $admitted],
    ['FOS, wim, unicast', $wim, false, $fos, $says('This task is a WIM image; it boots WinPE, not FOS.')],
    ['FOS, wim, multicast', $wim, true, $fos, $says('WIM images do not support multicast.')],
    ['FOS, engine WIM (case)', $upperWim, false, $fos, $says('Unknown imaging engine.')],
    ['FOS, an unknown engine', $unknown, false, $fos, $says('Unknown imaging engine.')],
    ['FOS, no image', null, false, $fos, $says('Image is not valid')],
    // WinPE: a unicast WIM task, and nothing else.
    ['WinPE, wim, unicast', $wim, false, $winpe, $admitted],
    ['WinPE, wim, multicast', $wim, true, $winpe, $says('WIM images do not support multicast.')],
    ['WinPE, partclone, unicast', $partclone, false, $winpe, $says('Partclone')],
    ['WinPE, partclone, multicast', $partclone, true, $winpe, $says('Partclone')],
    ['WinPE, a legacy image with no engine', $legacy, false, $winpe, $says('Partclone')],
    ['WinPE, an empty engine', $emptyEngine, false, $winpe, $says('Partclone')],
    ['WinPE, engine WIM (case)', $upperWim, false, $winpe, $says('Unknown imaging engine.')],
    ['WinPE, an unknown engine', $unknown, false, $winpe, $says('Unknown imaging engine.')],
    ['WinPE, no image', null, false, $winpe, $says('Image is not valid')],
    // An unknown runner admits nothing.
    ['runner "WINPE", wim', $wim, false, 'WINPE', $says('runner')],
    ['runner "", wim', $wim, false, '', $says('runner')],
    ['runner "", partclone', $partclone, false, '', $says('runner')],
    ['runner "wim", wim', $wim, false, 'wim', $says('runner')],
] as [$label, $image, $multicast, $runner, $want]) {
    $got = $refuse($image, $multicast, $runner);
    $t->check("refusal: $label (got " . json_encode($got) . ')', $want($got));
}

// ----- fails closed: an engine that cannot be read is never an admission

foreach ([$fos, $winpe] as $runner) {
    $got = $refuse($broken, false, $runner);
    $t->check(
        "refusal: an engine read that throws, runner $runner, throws (got " . json_encode($got) . ')',
        'THROWN engine read failed' === $got
    );
    $thrown = runnerTry(function () use ($broken, $runner) {
        ImagingEngine::assertAllowed($broken, false, $runner);
        return 'ADMITTED';
    });
    $t->check("assertAllowed: an engine read that throws, runner $runner, does not admit", 'ADMITTED' !== $thrown);
}

// ----- assertAllowed carries the runner

$got = runnerTry(function () use ($wim, $winpe) {
    ImagingEngine::assertAllowed($wim, false, $winpe);
    return 'ADMITTED';
});
$t->check('assertAllowed: WinPE, wim, unicast admits (got ' . json_encode($got) . ')', 'ADMITTED' === $got);
$got = runnerTry(function () use ($wim) {
    ImagingEngine::assertAllowed($wim, false);
    return 'ADMITTED';
});
$t->check('assertAllowed: the default runner is FOS and refuses wim (got ' . json_encode($got) . ')', 'THROWN This task is a WIM image; it boots WinPE, not FOS.' === $got);
$got = runnerTry(function () use ($partclone, $winpe) {
    ImagingEngine::assertAllowed($partclone, false, $winpe);
    return 'ADMITTED';
});
$t->check('assertAllowed: WinPE, partclone throws (got ' . json_encode($got) . ')', is_string($got) && 0 === strpos($got, 'THROWN ') && false !== strpos($got, 'Partclone'));

// ----- the data state (#3690)

$noDataPc = 'This image has no data. Capture it before you deploy it. For files that you copied by hand, make a new image with this path.';
$noDataWim = 'This image has no data. Capture or import it before you deploy it.';
$unusable = 'This image cannot be used now. Its imaging engine is being changed.';
$withState = function (string $engine, $state) {
    return new RunnerTestImage(['engine' => $engine, 'dataState' => $state]);
};
// [the engine, its text in state 1, the runner that takes it]
$engines = [['partclone', $noDataPc, $fos], ['wim', $noDataWim, $winpe]];

foreach ($engines as [$engine, $text, $runner]) {
    // [the stored state, the answer to a deploy, the answer to a capture]
    foreach ([
        [null, '', ''], ['', '', ''], ['0', '', ''], [0, '', ''],
        ['1', $text, ''], [1, $text, ''],
        [2, $unusable, $unusable], ['2', $unusable, $unusable],
        [-1, $unusable, $unusable], ['x', $unusable, $unusable],
    ] as [$state, $deploy, $capture]) {
        $image = $withState($engine, $state);
        $named = "$engine, state " . json_encode($state);
        foreach (['deploy' => [false, $deploy], 'capture' => [true, $capture]] as $task => [$flag, $want]) {
            $got = runnerTry(function () use ($image, $flag) {
                return ImagingEngine::dataRefusal($image, $flag);
            });
            $t->check("dataRefusal: $named, $task (got " . json_encode($got) . ')', $want === $got);
        }
        // With three arguments the caller names no task, so it is refused.
        $got = $refuse($image, false, $runner);
        $t->check("refusal: $named, no capture argument (got " . json_encode($got) . ')', $deploy === $got);
        $got = runnerTry(function () use ($image, $runner) {
            return ImagingEngine::refusal($image, false, $runner, true);
        });
        $t->check("refusal: $named, capture true (got " . json_encode($got) . ')', $capture === $got);
        foreach (['no capture argument' => [null, $deploy], 'capture true' => [true, $capture]] as $how => [$flag, $want]) {
            $got = runnerTry(function () use ($image, $runner, $flag) {
                null === $flag
                    ? ImagingEngine::assertAllowed($image, false, $runner)
                    : ImagingEngine::assertAllowed($image, false, $runner, $flag);
                return '';
            });
            $want = '' === $want ? '' : "THROWN $want";
            $t->check("assertAllowed: $named, $how (got " . json_encode($got) . ')', $want === $got);
        }
    }
}

// An older reason keeps its place before the data state.
foreach ([
    'WinPE, partclone' => [$withState('partclone', 2), false, $winpe, $says('Partclone')],
    'FOS, wim' => [$withState('wim', 2), false, $fos, $says('it boots WinPE, not FOS')],
    'wim, multicast' => [$withState('wim', 1), true, $winpe, $says('do not support multicast')],
    'an unknown engine' => [$withState('dism', 2), false, $fos, $says('Unknown imaging engine.')],
] as $label => [$image, $multicast, $runner, $want]) {
    $got = $refuse($image, $multicast, $runner);
    $t->check("refusal: $label keeps its own reason (got " . json_encode($got) . ')', $want($got));
}

// ----- hostTaskRefusal(): the task type says whether it captures

/**
 * A stand-in for a host, a task or a task type: get() over an array.
 */
class RunnerTestRow
{
    /** @var array */
    private $_fields;

    /** @var bool */
    private $_capture;

    /**
     * @param array $fields  the fields
     * @param bool  $capture what isCapture() answers
     */
    public function __construct(array $fields, bool $capture = false)
    {
        $this->_fields = $fields;
        $this->_capture = $capture;
    }

    /**
     * @param string $key the field
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->_fields[$key] ?? null;
    }

    /**
     * @return bool
     */
    public function isCapture()
    {
        return $this->_capture;
    }
}

/**
 * An image that hostTaskRefusal() asks whether it is valid.
 */
class RunnerTestStoredImage extends RunnerTestImage
{
    /** @var bool */
    public $valid = true;

    /**
     * @return bool
     */
    public function isValid()
    {
        return $this->valid;
    }
}

$host = new RunnerTestRow(['id' => 3, 'pending' => 0]);
$task = new RunnerTestRow(['hostID' => 3]);
// A custom capture type: its id is not 2 or 16, only isCapture() knows it.
$types = [
    'capture' => new RunnerTestRow(['id' => 2], true),
    'custom capture' => new RunnerTestRow(['id' => 101], true),
    'deploy' => new RunnerTestRow(['id' => 1], false),
];
foreach (['partclone' => $noDataPc, 'wim' => $noDataWim] as $engine => $text) {
    foreach ($types as $name => $type) {
        // WIM refuses a custom type for itself.
        if ('wim' === $engine && 'custom capture' === $name) {
            continue;
        }
        $image = new RunnerTestStoredImage(['engine' => $engine, 'dataState' => 1, 'isEnabled' => 1]);
        $got = runnerTry(function () use ($task, $type, $image, $host) {
            return ImagingEngine::hostTaskRefusal($task, $type, $image, $host);
        });
        $want = 'deploy' === $name ? $text : '';
        $t->check("hostTaskRefusal: $engine, state 1, $name (got " . json_encode($got) . ')', $want === $got);
    }
}

// An image that is not valid still gives the old answer.
foreach ([0, 1] as $state) {
    $image = new RunnerTestStoredImage(['engine' => 'partclone', 'dataState' => $state, 'isEnabled' => 1]);
    $image->valid = false;
    $got = runnerTry(function () use ($task, $types, $image, $host) {
        return ImagingEngine::hostTaskRefusal($task, $types['capture'], $image, $host);
    });
    $t->check(
        "hostTaskRefusal: an image that is not valid, state $state, capture (got " . json_encode($got) . ')',
        'Image is not enabled' === $got
    );
}
$got = $refuse(null, false, $fos);
$t->check('refusal: no image keeps its answer (got ' . json_encode($got) . ')', $says('Image is not valid')($got));

$t->finish();
