<?php
/**
 * A deploy of a Partclone image carries faststartupoff=1 when the image has
 * the option on, and nothing else carries it (#4014).
 *
 *  - a deploy and a multicast deploy: 1 and '1' send it once, any other value
 *    sends nothing, and the hostinfo reply agrees with the kernel line;
 *  - a multicast deploy uses the image of its session, not the task's;
 *  - a capture, a debug capture, a wipe and a task that images nothing never
 *    carry it;
 *  - falseTasking() (an unregistered host), alone and in a session;
 *  - a WIM image keeps wimfaststartupoff and never gets faststartupoff;
 *  - off changes no byte of the kernel line;
 *  - a HOST_INFO_EXPOSE listener cannot send it.
 *
 * wimfaststartupoff contains faststartupoff, so every check compares whole
 * tokens or keys, never a substring.
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php). Requires no database.
 *
 * Usage: php tests/fast-startup-off-kernel-arg.test.php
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
require_once __DIR__ . '/lib/hostinfo-parity.php';

FogTestHarness::boot('fast-startup-off-kernel-arg');

$t = new \FogChecks();

/**
 * A task scenario whose image has the option at one value.
 *
 * @param array $taskType the task type
 * @param array $image    image fields added to the base image
 * @param array $extra    scenario keys added
 * @param array $task     task fields added
 *
 * @return array
 */
function fastScenario(array $taskType, array $image, array $extra = [], array $task = [])
{
    $task['image'] = parityImage($image);
    if (isset($taskType['multicast'])) {
        $task['imageID'] = 1;
        $extra += ['mcastAssoc' => [
            ['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1, 'port' => 53000, 'maxwait' => 7],
        ]];
    }
    return parityScenario($taskType, [], $task, $extra);
}

/**
 * The kernel line falseTasking() prints for an unregistered host.
 *
 * @param array $image image fields added to the base image
 * @param array $extra scenario keys added
 *
 * @return string
 */
function fastFalseKernel(array $image, array $extra = [])
{
    list(, , $out) = renderParity($extra + [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'falseTasking' => parityImage($image),
    ]);
    return preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
}

/**
 * Every token of a kernel line that names the argument, with any value.
 *
 * @param string $kernel the kernel line
 *
 * @return string[]
 */
function fastTokens($kernel)
{
    return array_values(preg_grep('/^faststartupoff(=|$)/i', preg_split('/\s+/', trim($kernel))));
}

// Stored value => the argument value a deploy must carry, or null.
/** @var array<string, array{array<string, mixed>, string|null}> $values */
$values = [
    'on' => [['wimFastStartupOff' => 1], '1'],
    'on as text' => [['wimFastStartupOff' => '1'], '1'],
    'off' => [['wimFastStartupOff' => 0], null],
    'off as text' => [['wimFastStartupOff' => '0'], null],
    'an empty value' => [['wimFastStartupOff' => ''], null],
    'the value 1abc' => [['wimFastStartupOff' => '1abc'], null],
    'the value 2' => [['wimFastStartupOff' => 2], null],
    'no field' => [[], null],
];
$on = ['wimFastStartupOff' => 1];
$off = ['wimFastStartupOff' => 0];

// ----- a registered host's deploys

foreach (['deploy' => PARITY_DEPLOY, 'multicast deploy' => PARITY_MULTICAST] as $name => $type) {
    $lines = [];
    foreach ($values as $label => list($image, $want)) {
        list($kernel, $fields) = renderParity(fastScenario($type, $image));
        $lines[$label] = $kernel;
        $t->check("$name, $label: the kernel line rendered", 'testimage' === (kernelVars($kernel)['img'] ?? null));
        $t->check(
            "$name, $label: faststartupoff is " . (null === $want ? 'not sent' : 'sent once'),
            (null === $want ? [] : ["faststartupoff=$want"]) === fastTokens($kernel)
        );
        $t->check(
            "$name, $label: the hostinfo reply agrees with the kernel line",
            is_array($fields) && $want === ($fields['faststartupoff'] ?? null)
            && (null !== $want || !array_key_exists('faststartupoff', $fields))
        );
        $t->check(
            "$name, $label: a Partclone image gets no wimfaststartupoff",
            !array_key_exists('wimfaststartupoff', kernelVars($kernel))
            && is_array($fields) && !array_key_exists('wimfaststartupoff', $fields)
        );
    }
    $t->check(
        "$name: the line with the option off is the line of an image without the field",
        '' !== $lines['off'] && $lines['no field'] === $lines['off']
    );
    $t->check(
        "$name: the option adds one token and changes no other",
        $lines['off'] === str_replace(' faststartupoff=1', '', $lines['on'])
    );
}

// Beside the boot entry cleanup, and each on its own.
list($kernel) = renderParity(fastScenario(PARITY_DEPLOY, $on + ['cleanBootEntries' => 1]));
$t->check(
    'a deploy with both options on sends both arguments',
    1 === preg_match('/ cleanbootentries=1 faststartupoff=1( |$)/', $kernel)
);

// The task names image 1 and the session streams image 2: the stream decides.
foreach ([
    'the stream on, the task image off' => [0, 1, '1'],
    'the stream off, the task image on' => [1, 0, null],
] as $name => list($own, $stream, $want)) {
    list($kernel, $fields) = renderParity(fastScenario(
        PARITY_MULTICAST,
        ['wimFastStartupOff' => $own],
        [
            'mcastAssoc' => [
                ['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 2, 'port' => 53000, 'maxwait' => 7],
            ],
            'imagesById' => [2 => parityImage(
                ['id' => 2, 'path' => 'streamimage', 'wimFastStartupOff' => $stream]
            )],
        ]
    ));
    $vars = kernelVars($kernel);
    $t->check(
        "multicast, $name: both sides follow the stream",
        'streamimage' === ($vars['img'] ?? null) && $want === ($vars['faststartupoff'] ?? null)
        && is_array($fields) && $want === ($fields['faststartupoff'] ?? null)
    );
}

// ----- the tasks that are not a deploy

foreach ([
    'capture' => [PARITY_CAPTURE, []],
    'debug capture' => [PARITY_CAPTURE, ['isDebug' => 1]],
    'wipe' => [PARITY_WIPE, []],
    'non-imaging task' => [PARITY_NON_IMAGING, []],
] as $name => list($type, $task)) {
    list($kernel, $fields) = renderParity(fastScenario($type, $on, [], $task));
    list($kernelOff) = renderParity(fastScenario($type, $off, [], $task));
    $t->check(
        "$name: the kernel line rendered",
        isset(kernelVars($kernel)['mac']) && ([] !== $task) === ('yes' === (kernelVars($kernel)['isdebug'] ?? null))
    );
    $t->check(
        "$name with the option on: neither side carries it, and the line is the line with it off",
        [] === fastTokens($kernel) && $kernel === $kernelOff
        && is_array($fields) && !array_key_exists('faststartupoff', $fields)
    );
}

// ----- an unregistered host, alone and in a session

foreach ([
    'unregistered host' => [],
    'unregistered host in a session' => [
        'falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5],
    ],
] as $name => $extra) {
    $lines = [];
    foreach ($values as $label => list($image, $want)) {
        $kernel = fastFalseKernel($image, $extra);
        $t->check("$name, $label: the kernel line rendered", 'testimage' === (kernelVars($kernel)['img'] ?? null));
        $t->check(
            "$name, $label: faststartupoff is " . (null === $want ? 'not sent' : 'sent once'),
            (null === $want ? [] : ["faststartupoff=$want"]) === fastTokens($kernel)
        );
        // Each render mints a new fogtoken, so compare the lines without it.
        $lines[$label] = preg_replace('/ fogtoken=\S+/', '', $kernel);
    }
    $t->check(
        "$name: the line with the option off is the line of an image without the field",
        '' !== $lines['off'] && $lines['no field'] === $lines['off']
    );
    $t->check(
        "$name: the option adds one token and changes no other",
        $lines['off'] === str_replace(' faststartupoff=1', '', $lines['on'])
    );
}

// ----- a WIM image keeps its own argument

$winpe = [
    'hostinfoPost' => ['engine' => 'wim', 'winpever' => '1'],
    'httpproto' => 'https',
    'settings' => ['FOG_WEB_HOST' => '192.0.2.7'],
    'storageNodeIp' => '192.0.2.7',
    'storageNodeFields' => [
        'tlsPin' => str_repeat('A', 43) . '=',
        'serveHttps' => 1,
        'acceptUpload' => 1,
        'path' => '/images',
        'ftppath' => '/images',
        'webroot' => 'fog',
    ],
    'verifiedNodes' => [1],
];
list($kernel, $fields) = renderParity(fastScenario(
    PARITY_DEPLOY,
    $on + ['engine' => 'wim', 'isEnabled' => 1],
    $winpe
));
$t->check(
    'a WIM deploy with the option on: the WinPE reply has wimfaststartupoff and no faststartupoff',
    is_array($fields) && 'testimage' === ($fields['img'] ?? null)
    && '1' === ($fields['wimfaststartupoff'] ?? null)
    && !array_key_exists('faststartupoff', $fields)
    && [] === fastTokens($kernel)
);
// No WIM deploy reaches falseTasking()'s argument list, so ask the helper.
$menu = new \ReflectionClass(\FOG\Boot\BootMenuBase::class);
$known = $menu->hasMethod('fastStartupOffArg');
foreach (['wim' => false, 'partclone' => true, '' => true] as $engine => $active) {
    $image = (new \FOG\Items\Image())->set('wimFastStartupOff', 1)->set('engine', $engine);
    $got = null;
    if ($known) {
        $arg = $menu->getMethod('fastStartupOffArg');
        $arg->setAccessible(true);
        $got = $arg->invoke(null, $image);
    }
    $t->check(
        "the argument for engine '$engine' is " . ($active ? 'active' : 'not active'),
        ['value' => 'faststartupoff=1', 'active' => $active] === $got
    );
}

// ----- a plugin cannot send it

foreach (['off' => [$off, null], 'on' => [$on, '1']] as $state => list($image, $want)) {
    list($kernel, $fields) = renderParity(fastScenario(
        PARITY_DEPLOY,
        $image,
        ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => [
            'faststartupoff' => '9',
            'other' => 'kept',
        ]]]]
    ));
    $t->check(
        "a HOST_INFO_EXPOSE listener with the option $state: the reply says what the kernel line says",
        is_array($fields) && 'kept' === ($fields['other'] ?? null)
        && $want === (kernelVars($kernel)['faststartupoff'] ?? null)
        && $want === ($fields['faststartupoff'] ?? null)
    );
}

$t->finish();
