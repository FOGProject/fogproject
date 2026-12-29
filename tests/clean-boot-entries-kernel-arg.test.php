<?php
/**
 * A deploy carries cleanbootentries=1 when its image has the option on, and
 * nothing else carries it (#3567).
 *
 *  - a deploy and a multicast deploy: 1 sends it, 2 adds the orphan flag, and
 *    an image without the field send nothing, and the hostinfo reply agrees
 *    with the kernel line;
 *  - a multicast deploy uses the image of its session, not the task's;
 *  - a capture, a wipe and a task that images nothing never carry it;
 *  - falseTasking() (an unregistered host), alone and in a session;
 *  - a WIM image ignores a stored 1, on the WinPE path and on the kernel line;
 *  - off changes no byte of the kernel line;
 *  - a HOST_INFO_EXPOSE listener cannot send it.
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php). Requires no database.
 *
 * Usage: php tests/clean-boot-entries-kernel-arg.test.php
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

FogTestHarness::boot('clean-boot-entries-kernel-arg');

$t = new \FogChecks();

/**
 * A task scenario whose image has the option at one value.
 *
 * @param array $taskType the task type
 * @param array $image    image fields added to the base image
 * @param array $extra    scenario keys added
 *
 * @return array
 */
function cleanScenario(array $taskType, array $image, array $extra = [])
{
    $task = ['image' => parityImage($image)];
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
function falseKernel(array $image, array $extra = [])
{
    list(, , $out) = renderParity($extra + [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'falseTasking' => parityImage($image),
    ]);
    return preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
}

// Stored value => the argument value a deploy must carry, or null.
/** @var array<string, array{array<string, mixed>, string|null}> $values */
$values = [
    'on' => [['cleanBootEntries' => 1], '1'],
    'on as text' => [['cleanBootEntries' => '1'], '1'],
    'off' => [['cleanBootEntries' => 0], null],
    'an empty value' => [['cleanBootEntries' => ''], null],
    'extended' => [['cleanBootEntries' => 2], '1'],
    'extended as text' => [['cleanBootEntries' => '2'], '1'],
    'invalid extended value' => [['cleanBootEntries' => '2abc'], null],
    'the value -1' => [['cleanBootEntries' => -1], null],
    'no field' => [[], null],
];
$on = ['cleanBootEntries' => 1];

// ----- a registered host's deploys

$lines = [];
foreach (['deploy' => PARITY_DEPLOY, 'multicast deploy' => PARITY_MULTICAST] as $name => $type) {
    foreach ($values as $label => list($image, $want)) {
        list($kernel, $fields) = renderParity(cleanScenario($type, $image));
        $lines[$name][$label] = $kernel;
        $t->check("$name, $label: the kernel line rendered", false !== strpos($kernel, ' img=testimage'));
        $t->check(
            "$name, $label: cleanbootentries is " . (null === $want ? 'not sent' : "sent as $want"),
            null === $want
                ? false === stripos($kernel, 'cleanbootentries')
                : $want === (kernelVars($kernel)['cleanbootentries'] ?? null)
        );
        $t->check(
            "$name, $label: the hostinfo reply agrees with the kernel line",
            is_array($fields) && $want === ($fields['cleanbootentries'] ?? null)
            && (null !== $want || !array_key_exists('cleanbootentries', $fields))
        );
        $extended = in_array($label, ['extended', 'extended as text'], true) ? '1' : null;
        $t->check(
            "$name, $label: only the extended mode sends the additional flag",
            $extended === (kernelVars($kernel)['cleanorphanedbootentries'] ?? null)
            && is_array($fields) && $extended === ($fields['cleanorphanedbootentries'] ?? null)
        );
    }
    $t->check(
        "$name: the line with the option off is the line of an image without the field",
        '' !== $lines[$name]['off'] && $lines[$name]['no field'] === $lines[$name]['off']
    );
    $t->check(
        "$name: the option adds one token and changes no other",
        $lines[$name]['off'] === str_replace(' cleanbootentries=1', '', $lines[$name]['on'])
    );
}

$t->check(
    'unregistered deploy: extended mode sends both flags',
    '1' === (kernelVars(falseKernel(['cleanBootEntries' => 2]))['cleanorphanedbootentries'] ?? null)
    && '1' === (kernelVars(falseKernel(['cleanBootEntries' => 2]))['cleanbootentries'] ?? null)
);

$form = new \ReflectionClass(\FOG\Pages\ImageManagement::class);
$select = $form->getMethod('_cleanBootEntriesSelect');
$select->setAccessible(true);
$html = (string)$select->invoke(null, 0);
$t->check(
    'the image form defaults to off and offers the extended choice',
    false !== strpos($html, '<option value="0" selected>')
    && false !== strpos($html, '<option value="2">')
);
$posted = $form->getMethod('_postedCleanBootEntries');
$posted->setAccessible(true);
foreach (['0' => 0, '1' => 1, '2' => 2, '' => 1, '2abc' => 0] as $input => $mode) {
    $_POST['cleanBootEntries'] = (string)$input;
    $t->check("the image form stores '$input' as $mode", $mode === $posted->invoke(null));
}
unset($_POST['cleanBootEntries']);

// The task names image 1 and the session streams image 2: the stream decides.
foreach ([
    'the stream extended, the task image off' => [0, 2, '1'],
    'the stream off, the task image extended' => [2, 0, null],
] as $name => list($own, $stream, $want)) {
    list($kernel, $fields) = renderParity(cleanScenario(
        PARITY_MULTICAST,
        ['cleanBootEntries' => $own],
        [
            'mcastAssoc' => [
                ['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 2, 'port' => 53000, 'maxwait' => 7],
            ],
            'imagesById' => [2 => parityImage(
                ['id' => 2, 'path' => 'streamimage', 'cleanBootEntries' => $stream]
            )],
        ]
    ));
    $vars = kernelVars($kernel);
    $t->check(
        "multicast, $name: both sides follow the stream",
        'streamimage' === ($vars['img'] ?? null) && $want === ($vars['cleanbootentries'] ?? null)
        && is_array($fields) && $want === ($fields['cleanbootentries'] ?? null)
        && $want === ($vars['cleanorphanedbootentries'] ?? null)
        && $want === ($fields['cleanorphanedbootentries'] ?? null)
    );
}

// ----- the tasks that are not a deploy

foreach ([
    'capture' => PARITY_CAPTURE,
    'wipe' => PARITY_WIPE,
    'non-imaging task' => PARITY_NON_IMAGING,
] as $name => $type) {
    list($kernel, $fields) = renderParity(cleanScenario($type, ['cleanBootEntries' => 2]));
    $t->check("$name: the kernel line rendered", false !== strpos($kernel, ' mac='));
    $t->check(
        "$name with the option on: neither side carries it",
        false === stripos($kernel, 'cleanbootentries')
        && false === stripos($kernel, 'cleanorphanedbootentries')
        && is_array($fields) && !array_key_exists('cleanbootentries', $fields)
        && !array_key_exists('cleanorphanedbootentries', $fields)
    );
}

// ----- an unregistered host, alone and in a session

foreach ([
    'unregistered host' => [],
    'unregistered host in a session' => [
        'falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5],
    ],
] as $name => $extra) {
    $kernelOn = falseKernel($on, $extra);
    $kernelOff = falseKernel(['cleanBootEntries' => 0], $extra);
    $t->check("$name: the kernel line rendered", false !== strpos($kernelOff, ' img=testimage'));
    $t->check(
        "$name, on: cleanbootentries=1 is sent",
        '1' === (kernelVars($kernelOn)['cleanbootentries'] ?? null)
    );
    $t->check(
        "$name, off: nothing is sent",
        '' !== $kernelOff && false === stripos($kernelOff, 'cleanbootentries')
    );
    // Each render mints a new fogtoken, so compare the lines without it.
    $noToken = static function ($line) {
        return preg_replace('/ fogtoken=\S+/', '', $line);
    };
    $t->check(
        "$name: the line with the option off is the line of an image without the field",
        '' !== $kernelOff && $noToken($kernelOff) === $noToken(falseKernel([], $extra))
    );
}

// ----- WIM ignores a stored 1

$wim = ['engine' => 'wim', 'isEnabled' => 1];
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
list($kernel, $fields) = renderParity(cleanScenario(PARITY_DEPLOY, ['cleanBootEntries' => 2] + $wim, $winpe));
$t->check(
    'a WIM deploy with the option on: the WinPE reply has the image and no cleanbootentries',
    is_array($fields) && 'testimage' === ($fields['img'] ?? null)
    && !array_key_exists('cleanbootentries', $fields)
    && false === stripos($kernel, 'cleanbootentries')
    && !array_key_exists('cleanorphanedbootentries', $fields)
    && false === stripos($kernel, 'cleanorphanedbootentries')
);
// No WIM deploy reaches falseTasking()'s argument list, so ask the helper.
$menu = new \ReflectionClass(\FOG\Boot\BootMenuBase::class);
$known = $menu->hasMethod('cleanBootEntriesArg');
foreach (['wim' => false, 'partclone' => true, '' => true] as $engine => $active) {
    $image = (new \FOG\Items\Image())->set('cleanBootEntries', 1)->set('engine', $engine);
    $got = null;
    if ($known) {
        $arg = $menu->getMethod('cleanBootEntriesArg');
        $arg->setAccessible(true);
        $got = $arg->invoke(null, $image);
    }
    $t->check(
        "the argument for engine '$engine' is " . ($active ? 'active' : 'not active'),
        ['value' => 'cleanbootentries=1', 'active' => $active] === $got
    );
}

// ----- a plugin cannot send it

foreach (['off' => 0, 'on' => 1, 'extended' => 2] as $state => $value) {
    list($kernel, $fields) = renderParity(cleanScenario(
        PARITY_DEPLOY,
        ['cleanBootEntries' => $value],
        ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => [
            'cleanbootentries' => '9',
            'cleanorphanedbootentries' => '9',
            'other' => 'kept',
        ]]]]
    ));
    $t->check(
        "a HOST_INFO_EXPOSE listener with the option $state: the reply says what the kernel line says",
        is_array($fields) && 'kept' === ($fields['other'] ?? null)
        && (kernelVars($kernel)['cleanbootentries'] ?? null) === ($fields['cleanbootentries'] ?? null)
        && ($value ? '1' : null) === ($fields['cleanbootentries'] ?? null)
        && (kernelVars($kernel)['cleanorphanedbootentries'] ?? null) === ($fields['cleanorphanedbootentries'] ?? null)
        && (2 === $value ? '1' : null) === ($fields['cleanorphanedbootentries'] ?? null)
    );
}

$t->finish();
