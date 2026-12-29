<?php
/**
 * The readiness checks and the boot guard give one answer (#3670).
 *
 * THE RISK. The page says "Ready" and the computer refuses the task when it
 * boots, or the page asks for a setting that the boot does not need. Both
 * happen when WimReadiness and ImagingEngine::wimTransportRefusal() each have
 * their own copy of a test.
 *
 * WHAT THIS PINS, for one storage node, as a deploy and as a capture:
 *  - for each single missing setting, and for every combination of them: all
 *    lines are Ready exactly when the guard admits the task, and else the
 *    first missing line has the text of the guard;
 *  - a read that throws gives "Could not check", never Ready, and the guard
 *    refuses too;
 *  - a node with no address does not blame the TLS pin;
 *  - the pin of this machine: the line links to the page of its certificates,
 *    and the guard makes one TLS connection to itself for a capture;
 *  - the switches the button may turn on: only a switch that is off, only
 *    with a pin that was read, and acceptUpload only on a capture node.
 *
 * tests/wim-readiness-box-db.test.php holds the server lines, the choice of
 * nodes and the box, and tests/wim-readiness-button-db.test.php the button.
 *
 * Needs no database.
 *
 * Usage: php tests/wim-readiness.test.php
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

FogTestHarness::boot('wim-readiness');
FogTestHarness::fakeDb();
// Some reads below fail on purpose, and each one is logged.
ini_set('error_log', '/dev/null');

use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Util\ImagingEngine;
use FOG\Util\WimReadiness;

/** A storage node over an array, with one field that throws when named. */
class WrNode extends StorageNode
{
    /** @var array */
    private $_fields;

    /** @var string */
    private $_throws;

    /**
     * @param array  $fields the fields
     * @param string $throws the field whose read throws, '' for none
     */
    public function __construct(array $fields, string $throws = '')
    {
        $this->_fields = $fields;
        $this->_throws = $throws;
    }
    public function get($key = '')
    {
        if ('' !== $this->_throws && $key === $this->_throws) {
            throw new \RuntimeException('read failed');
        }
        return $this->_fields[$key] ?? null;
    }
    public function wasFound()
    {
        return true;
    }
}

$t = new FogChecks();

$pin = str_repeat('A', 43) . '=';
$fields = [
    'id' => 3,
    'name' => 'site-a',
    'isEnabled' => 1,
    'ip' => '10.0.0.3',
    'webroot' => 'fog',
    'serveHttps' => 1,
    'acceptUpload' => 1,
    'path' => '/images',
    'ftppath' => '/images',
    'tlsPin' => $pin,
];
$missing = [
    'serveHttps' => ['serveHttps' => 0],
    'ip' => ['ip' => ''],
    'acceptUpload' => ['acceptUpload' => 0],
    'ftppath' => ['ftppath' => '/images/dev'],
    'pin' => ['tlsPin' => ''],
];
$io = [
    'rows' => static function (): array {
        return [['ivID' => 1]];
    },
    'isLocal' => static function (): bool {
        return false;
    },
    'livePin' => static function (): string {
        return '';
    },
];
/** The real task type: Capture is 2, Deploy is 1. */
$type = static function (bool $capture): TaskType {
    return (new TaskType())
        ->set('id', $capture ? TaskType::CAPTURE : TaskType::DEPLOY)
        ->set('name', $capture ? 'Capture' : 'Deploy')
        ->set('icon', 'i')
        ->set('kernelArgs', $capture ? 'type=up' : 'type=down');
};
$task = (new Task())->set('id', 9)->set('storagenodeID', 3);
$image = (new \FOG\Items\Image())->set('id', 7)->set('generation', 4);

/** The answer of the boot guard for a node, with a good web address. */
$guard = static function (StorageNode $node, bool $capture, array $more = []) use ($task, $type, $image, $pin, $io): string {
    return ImagingEngine::wimTransportRefusal($task, $type($capture), $image, $node, 'https://10.0.0.1/fog/', $pin, $more + $io);
};
/** The first missing text, and whether every line is Ready. */
$read = static function (array $checks): array {
    $text = '';
    $ready = true;
    foreach ($checks as $check) {
        $ready = $ready && WimReadiness::READY === $check['state'];
        if ('' === $text && WimReadiness::MISSING === $check['state']) {
            $text = $check['text'];
        }
    }
    return [$text, $ready];
};
$states = static function (array $checks): array {
    return array_column($checks, 'state', 'key');
};

// ----- one missing item, and every combination of them

$keys = array_keys($missing);
$wrong = [];
$cases = 0;
foreach ([false, true] as $capture) {
    $kind = $capture ? 'capture' : 'deploy';
    for ($bits = 0; $bits < 1 << count($keys); $bits++) {
        $now = $fields;
        $names = [];
        foreach ($keys as $i => $key) {
            if ($bits & 1 << $i) {
                $now = $missing[$key] + $now;
                $names[] = $key;
            }
        }
        $node = new WrNode($now);
        $refusal = $guard($node, $capture);
        list($text, $ready) = $read(WimReadiness::node($node, $capture, $io));
        $cases++;
        $agree = $text === $refusal && $ready === ('' === $refusal);
        if (!$agree) {
            $wrong[] = "$kind without " . implode('+', $names) . " (guard: '$refusal', page: '$text')";
        }
        if (count($names) < 2) {
            $t->check(
                "$kind without " . ($names ? $names[0] : 'any missing item') . ": the page says what the guard says ('$refusal')",
                $agree
            );
        }
        if (1 === count($names)) {
            // Only a capture needs these two. Any other item refuses both.
            $needed = $capture || !in_array($names[0], ['acceptUpload', 'ftppath'], true);
            $t->check("$kind without $names[0]: " . ($needed ? 'refused' : 'not needed'), $needed === ('' !== $refusal));
        }
    }
}
$t->check('all ' . $cases . ' combinations agree: ' . implode('; ', $wrong), 64 === $cases && [] === $wrong);

// ----- the lines

$t->check(
    'a deploy node has the lines that a deploy needs',
    ['serveHttps', 'ip', 'pin'] === array_column(WimReadiness::node(new WrNode($fields), false, $io), 'key')
);
$checks = WimReadiness::node(new WrNode($fields), true, $io);
$t->check(
    'a capture node has two more',
    ['serveHttps', 'ip', 'acceptUpload', 'ftppath', 'pin'] === array_column($checks, 'key')
);
$t->check(
    'each line links to the node, and has a label',
    ['?node=storagenode&sub=edit&id=3'] === array_values(array_unique(array_column($checks, 'url')))
    && !in_array('', array_column($checks, 'label'), true)
);

// ----- an error is not Ready

foreach (['serveHttps' => 'serveHttps', 'ip' => 'ip', 'acceptUpload' => 'acceptUpload', 'ftppath' => 'ftppath', 'tlsPin' => 'pin'] as $field => $key) {
    $node = new WrNode($fields, $field);
    $checks = WimReadiness::node($node, true, $io);
    $line = array_column($checks, null, 'key')[$key];
    $t->check(
        "a read of $field that throws: Could not check, and the guard refuses",
        WimReadiness::UNKNOWN === $line['state'] && 'Could not check' === $line['text'] && '' !== $guard($node, true)
    );
}
$throws = ['isLocal' => static function (): bool {
    return true;
}, 'livePin' => static function (): string {
    throw new \RuntimeException('tls');
}];
$node = new WrNode(['serveHttps' => 0] + $fields);
$checks = WimReadiness::node($node, true, $throws + $io);
$t->check(
    'a pin read that throws: Could not check, and the other lines keep their result',
    ['serveHttps' => 'missing', 'ip' => 'ready', 'acceptUpload' => 'ready', 'ftppath' => 'ready', 'pin' => 'unknown'] === $states($checks)
);
$t->check('a pin that could not be read lets the button turn nothing on', [] === WimReadiness::switchesToTurnOn($checks));
$checks = WimReadiness::node(new WrNode(['ip' => ' '] + $fields), false, $io);
$t->check(
    'with no address the pin is not known, not missing',
    ['serveHttps' => 'ready', 'ip' => 'missing', 'pin' => 'unknown'] === $states($checks)
);

// ----- the pin of this machine

$reads = new \ArrayObject();
$own = static function (string $found) use ($reads, $io): array {
    return [
        'isLocal' => static function (string $ip): bool {
            return '10.0.0.3' === $ip;
        },
        'livePin' => static function () use ($reads, $found): string {
            $reads->append($found);
            return $found;
        },
    ] + $io;
};
$line = static function (array $checks): array {
    $pinLine = array_column($checks, null, 'key')['pin'];
    return [$pinLine['state'], $pinLine['url']];
};
// The stored pin of such a node is not used, at boot or here.
$t->check(
    'this machine with no HTTPS: the line links to its certificates, not to the node, which refuses to set the pin',
    ['missing', '?node=about&sub=certificates'] === $line(WimReadiness::node(new WrNode($fields), true, $own('')))
);
$t->check(
    'another machine with no pin: the line links to the node',
    ['missing', '?node=storagenode&sub=edit&id=3'] === $line(WimReadiness::node(new WrNode(['tlsPin' => ''] + $fields), true, $io))
);
$reads->exchangeArray([]);
$t->check(
    'the guard of a capture on this machine reads the live pin once',
    '' === $guard(new WrNode($fields), true, $own($pin)) && 1 === count($reads)
);

// ----- the switches

$off = ['serveHttps' => 0, 'acceptUpload' => 0];
foreach (
    [
        'a capture node with both off' => [$off, true, ['serveHttps', 'acceptUpload']],
        'a deploy node with both off' => [$off, false, ['serveHttps']],
        'a capture node with acceptUpload off' => [['acceptUpload' => 0], true, ['acceptUpload']],
        'a deploy node with acceptUpload off' => [['acceptUpload' => 0], false, []],
        'a node with both on' => [[], true, []],
        'a node with both off and no pin' => [['tlsPin' => ''] + $off, true, []],
        'a node with both off and a malformed pin' => [['tlsPin' => 'x'] + $off, true, []],
        'a node with both off and no address' => [['ip' => ''] + $off, true, []],
        'a node with a wrong FTP path' => [['ftppath' => '/x'] + $off, true, ['serveHttps', 'acceptUpload']],
    ] as $what => list($change, $capture, $want)
) {
    $got = WimReadiness::switchesToTurnOn(WimReadiness::node(new WrNode($change + $fields), $capture, $io));
    $t->check("$what: turn on " . (implode(' and ', $want) ?: 'nothing') . ' (got ' . json_encode($got) . ')', $want === $got);
}
$t->check('no checks: nothing to turn on', [] === WimReadiness::switchesToTurnOn([]));

$t->finish();
