<?php
/**
 * service/hostinfo.php admits a WIM task only for the WinPE runner, and then
 * mints the same tokens FOS gets (#3029 phase 2, U3; Tom approved T3 on
 * 2026-12-21).
 *
 * The caller has already spent the host token; this is what the reply does
 * with the task. The runner is WinPE only for a POST engine=wim with a
 * supported winpever. This runs the script's own admission, node and merge
 * blocks through tests/lib/hostinfo-parity.php and checks that:
 *
 *  - who asks: FOS (no engine) asking for a WIM task is refused, and no
 *    token hash is written or cleared; WinPE asking for a WIM deploy or a
 *    WIM capture gets the reply, with a report token whose sha256 is the
 *    task's stored hash; WinPE asking for a Partclone task is refused; a
 *    declared WinPE with an unknown or missing protocol is refused;
 *  - one call and not the next: with the engine the reply comes, without it
 *    the same task is refused;
 *  - two at once: two admitted calls mint two different tokens, and each
 *    stores its own hash over the last one (the single-use host token and
 *    the hash replacement are pinned in hostinfo-token-single-use.test.php
 *    and report-token.test.php);
 *  - edge input: engine=WIM, an empty engine, an unknown engine, an array,
 *    engine=wim in the query string only, a WIM multicast;
 *  - FOS is unchanged: a Partclone task with no engine gets its reply;
 *  - Quick Registration: the refusal comes before the samebootok answer, so
 *    a FOS that registered the host restarts, and WinPE boots next.
 *
 * The read and upload tokens: an admitted WinPE call reaches
 * ContentToken::forTask() and UploadToken::forTask() with content=1 and
 * contentup=1. The node serves HTTPS with a verified copy, so a deploy gets a
 * read token. A capture's upload token needs a folder on the node, which this
 * harness has not, so the upload path clears the hash an earlier boot left,
 * which is what proves the call was made. A refused call leaves the hashes as
 * they were. The mint conditions are engine-blind and are pinned by
 * hostinfo-content-token.test.php and upload-token.test.php; this file checks
 * that the three minting classes do not read the engine. The node choice of a
 * request with no taskinfo is tests/hostinfo-local-winpe-db.test.php.
 *
 * Needs no database.
 *
 * Usage: php tests/hostinfo-wim-runner.test.php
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

$t = new FogChecks();

$old = str_repeat('e', 64);
$winpe = ['engine' => 'wim', 'winpever' => '1'];

/**
 * One hostinfo.php reply for a task of one type and engine.
 *
 * @param array $type   the task type
 * @param mixed $engine the image engine; null leaves it out
 * @param array $post   the POST body of the hostinfo.php request
 * @param array $get    query keys added to report=1, content=1, contentup=1
 * @param array $extra  more image fields
 * @param array $task   more task fields
 *
 * @return array [fields or null, refusal or null, hashes]
 */
function wimHostinfo(array $type, $engine, array $post, array $get = [], array $extra = [], array $task = [])
{
    $image = parityImage(
        $extra + (null === $engine ? [] : ['engine' => $engine, 'isEnabled' => 1])
    );
    $old = str_repeat('e', 64);
    $scenario = parityScenario(
        $type,
        [],
        $task + [
            'image' => $image,
            'readTokenHash' => $old,
            'reportTokenHash' => $old,
            'uploadTokenHash' => $old,
        ],
        // A node the transport check admits (#3388): a WinPE request with no
        // taskinfo chooses its node here and is refused without one.
        [
            'hostinfoPost' => $post,
            'printHostinfoHashes' => true,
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
        ]
    );
    $scenario['request'] = array_merge(
        $scenario['request'],
        ['report' => '1', 'content' => '1', 'contentup' => '1'],
        $get
    );
    list(, $fields, $out) = renderParity($scenario);
    $refused = null;
    if (preg_match('/^#hostinfo-refused (.*)$/m', $out, $m)) {
        $refused = json_decode($m[1], true);
    }
    $hashes = [];
    if (preg_match('/^#hostinfo-hashes (.*)$/m', $out, $m)) {
        $hashes = (array)json_decode($m[1], true);
    }
    if (null === $fields && null === $refused) {
        // Neither: the render failed; show why.
        $refused = 'RENDER: ' . substr($out, -400);
    }
    return [$fields, $refused, $hashes];
}

$untouched = function (array $hashes) use ($old) {
    return [
        'readTokenHash' => $old,
        'reportTokenHash' => $old,
        'uploadTokenHash' => $old,
    ] === $hashes;
};
$tokenOk = function ($fields, array $hashes) {
    $token = (string)($fields['fogreporttoken'] ?? '');
    return is_array($fields)
        && 1 === preg_match('/\A[0-9a-f]{64}\z/', $token)
        && hash('sha256', $token) === ($hashes['reportTokenHash'] ?? null);
};

// ----- FOS is unchanged

list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'partclone', []);
$t->check(
    'FOS: a Partclone deploy gets its reply and a report token (' . json_encode($refused) . ')',
    null === $refused && $tokenOk($fields, $hashes)
);
list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'wim', []);
$t->check(
    'FOS: a WIM deploy is refused (' . json_encode($refused) . ')',
    null === $fields && 'This task is a WIM image; it boots WinPE, not FOS.' === $refused
);
$t->check('FOS: a refused WIM deploy writes and clears no token hash', $untouched($hashes));
list($fields, $refused, $hashes) = wimHostinfo(PARITY_CAPTURE, 'wim', []);
$t->check(
    'FOS: a WIM capture is refused and no hash moves (' . json_encode($refused) . ')',
    null === $fields && 'This task is a WIM image; it boots WinPE, not FOS.' === $refused && $untouched($hashes)
);

// ----- who asks: the WinPE runner

list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'wim', $winpe);
$t->check(
    'WinPE: a WIM deploy gets the reply and a report token whose hash the task stores (' . json_encode($refused) . ')',
    null === $refused && $tokenOk($fields, $hashes)
);
$t->check(
    'WinPE: the WIM deploy reply carries a read token whose hash the task stores',
    is_array($fields)
    && 'https://192.0.2.7/fog/service/content.php' === ($fields['fogcontenturl'] ?? null)
    && 1 === preg_match('/\A[0-9a-f]{64}\z/', (string)($fields['fogcontenttoken'] ?? ''))
    && hash('sha256', $fields['fogcontenttoken']) === ($hashes['readTokenHash'] ?? null)
);
list($fields, $refused, $hashes) = wimHostinfo(PARITY_CAPTURE, 'wim', $winpe);
$t->check(
    'WinPE: a WIM capture gets the reply and a report token whose hash the task stores (' . json_encode($refused) . ')',
    null === $refused && $tokenOk($fields, $hashes)
);
$t->check(
    'WinPE: the WIM capture reply carries the upload token fields, and the upload path ran (it cleared the old hash)',
    is_array($fields)
    && array_key_exists('fogcontentuptoken', $fields)
    && array_key_exists('fogcontentupurl', $fields)
    && '' === ($hashes['uploadTokenHash'] ?? null)
);
list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'partclone', $winpe);
$t->check(
    'WinPE: a Partclone deploy is refused and no hash moves (' . json_encode($refused) . ')',
    null === $fields && false !== strpos((string)$refused, 'Partclone') && $untouched($hashes)
);
list($fields, $refused, $hashes) = wimHostinfo(PARITY_CAPTURE, null, $winpe);
$t->check(
    'WinPE: a legacy image with no engine is refused (' . json_encode($refused) . ')',
    null === $fields && false !== strpos((string)$refused, 'Partclone') && $untouched($hashes)
);
foreach ([
    'no winpever' => ['engine' => 'wim'],
    'winpever=0' => ['engine' => 'wim', 'winpever' => '0'],
    'winpever=999' => ['engine' => 'wim', 'winpever' => '999'],
] as $label => $post) {
    list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'wim', $post);
    $t->check(
        "WinPE with $label: refused, no hash moves (" . json_encode($refused) . ')',
        null === $fields && false !== stripos((string)$refused, 'protocol') && $untouched($hashes)
    );
}

// ----- edge input: none of these is the WinPE runner

foreach ([
    'engine=WIM' => [['engine' => 'WIM', 'winpever' => '1'], []],
    'an empty engine' => [['engine' => '', 'winpever' => '1'], []],
    'an unknown engine' => [['engine' => 'dism', 'winpever' => '1'], []],
    'engine[]=wim' => [['engine' => ['wim'], 'winpever' => '1'], []],
    'engine=wim in the query string only' => [[], $winpe],
] as $label => [$post, $get]) {
    list($fields, $refused, $hashes) = wimHostinfo(PARITY_DEPLOY, 'wim', $post, $get);
    $t->check(
        "$label: a WIM deploy is refused, no hash moves (" . json_encode($refused) . ')',
        null === $fields && 'This task is a WIM image; it boots WinPE, not FOS.' === $refused && $untouched($hashes)
    );
}
list($fields, $refused, $hashes) = wimHostinfo(PARITY_MULTICAST, 'wim', $winpe);
$t->check(
    'WinPE: a WIM multicast is refused (' . json_encode($refused) . ')',
    null === $fields && false !== strpos((string)$refused, 'multicast') && $untouched($hashes)
);

// ----- one call and not the next; two at once

list($withFields, $withRefused) = wimHostinfo(PARITY_DEPLOY, 'wim', $winpe);
list($withoutFields, $withoutRefused) = wimHostinfo(PARITY_DEPLOY, 'wim', []);
$t->check(
    'engine on one call and not the next: the first gets the reply, the second is refused',
    is_array($withFields) && null === $withRefused
    && null === $withoutFields && null !== $withoutRefused
);
$t->check(
    'two admitted calls mint two different report tokens',
    is_array($withFields) && is_array($fields = wimHostinfo(PARITY_DEPLOY, 'wim', $winpe)[0])
    && ($withFields['fogreporttoken'] ?? 'a') !== ($fields['fogreporttoken'] ?? 'a')
);

// ----- the WIM compression level (#3384)

foreach (['none', 'fast', 'max'] as $level) {
    list($fields) = wimHostinfo(PARITY_CAPTURE, 'wim', $winpe, [], ['wimCompress' => $level]);
    $t->check(
        "a WIM capture of an image set to $level sends wimcompress=$level",
        $level === ($fields['wimcompress'] ?? null)
    );
}
foreach (['capture' => PARITY_CAPTURE, 'deploy' => PARITY_DEPLOY] as $name => $type) {
    list($fields) = wimHostinfo($type, 'partclone', [], [], ['wimCompress' => 'fast']);
    $t->check(
        "a Partclone $name sends no wimcompress",
        is_array($fields) && !array_key_exists('wimcompress', $fields)
    );
}

// ----- the index and the applied size of a WIM file (#3574)

$imported = ['wimIndex' => 6, 'wimAppliedBytes' => 20000000000];
list($fields) = wimHostinfo(PARITY_DEPLOY, 'wim', $winpe, [], $imported);
$t->check(
    'an imported file sends its index and its applied size',
    '6' === (string)($fields['wimindex'] ?? '') && '20000000000' === (string)($fields['wimappliedbytes'] ?? '')
);
foreach (['capture' => PARITY_CAPTURE, 'deploy' => PARITY_DEPLOY] as $name => $type) {
    list($fields) = wimHostinfo($type, 'wim', $winpe, [], ['wimIndex' => 1, 'wimAppliedBytes' => 0]);
    $t->check(
        "a WIM $name of a captured image sends wimindex=1 and no wimappliedbytes",
        '1' === (string)($fields['wimindex'] ?? '') && !array_key_exists('wimappliedbytes', $fields)
    );
    list($fields) = wimHostinfo($type, 'partclone', [], [], $imported);
    $t->check(
        "a Partclone $name sends neither",
        is_array($fields) && !array_key_exists('wimindex', $fields) && !array_key_exists('wimappliedbytes', $fields)
    );
}

// ----- a task of one edition of the file (#3571)

$owner = ['path' => 'win11', 'generation' => 4, 'wimIndex' => 1, 'wimAppliedBytes' => 1000];
list($plain) = wimHostinfo(PARITY_DEPLOY, 'wim', $winpe, [], $owner);
$t->check(
    'a task with no index of its own sends the index and the size of its image',
    '1' === (string)($plain['wimindex'] ?? '') && '1000' === (string)($plain['wimappliedbytes'] ?? '')
);
list($fields, $refusal, $hashes) = wimHostinfo(
    PARITY_DEPLOY,
    'wim',
    $winpe,
    [],
    $owner,
    ['wimIndex' => 6, 'wimAppliedBytes' => 20000000000, 'wimGeneration' => 4]
);
$t->check(
    'a task of an edition sends the index and the size of the task: ' . json_encode([$fields['wimindex'] ?? null, $refusal]),
    '6' === (string)($fields['wimindex'] ?? '') && '20000000000' === (string)($fields['wimappliedbytes'] ?? '')
);
$t->check(
    'and the file of the image that the task names',
    is_array($fields) && $plain['img'] === $fields['img'] && $plain['imgid'] === $fields['imgid']
);
$t->check('it gets a report token', isset($fields['fogreporttoken']) && hash('sha256', $fields['fogreporttoken']) === $hashes['reportTokenHash']);
// taskinfo=1: a boot menu chose the node, so hostinfo.php does not ask the
// rule of the boot menu again. Its own check must refuse.
foreach ([
    'an import or a capture' => [5, []], 'a restore of an old generation' => [3, []],
    'with a node of the boot menu, an import' => [5, ['taskinfo' => '1']],
] as $what => list($generation, $get)) {
    list($fields, $refusal, $hashes) = wimHostinfo(
        PARITY_DEPLOY,
        'wim',
        $winpe + $get,
        $get,
        ['generation' => $generation] + $owner,
        ['wimIndex' => 6, 'wimAppliedBytes' => 20000000000, 'wimGeneration' => 4]
    );
    $t->check(
        "$what after the task was made: refused, and no token is written: " . json_encode($refusal),
        null === $fields && false !== strpos((string)json_encode($refusal), 'The WIM file changed after this task was created. Create the task again.')
        && $untouched($hashes)
    );
}

// ----- the recovery partition option (#3578) and the Fast Startup option (#3790)

foreach (['wimRecovery' => 'wimrecovery', 'wimFastStartupOff' => 'wimfaststartupoff'] as $field => $arg) {
    foreach (['capture' => PARITY_CAPTURE, 'deploy' => PARITY_DEPLOY] as $name => $type) {
        foreach ([1, '1'] as $value) {
            list($fields) = wimHostinfo($type, 'wim', $winpe, [], [$field => $value]);
            $t->check(
                "a WIM $name with $field " . json_encode($value) . " sends $arg=1",
                '1' === ($fields[$arg] ?? null)
            );
        }
        foreach (['0' => [$field => 0], 'no value' => [], '2' => [$field => 2]] as $label => $image) {
            list($fields) = wimHostinfo($type, 'wim', $winpe, [], $image);
            $t->check(
                "a WIM $name with $field at $label sends no $arg",
                is_array($fields) && !array_key_exists($arg, $fields)
            );
        }
        list($fields) = wimHostinfo($type, 'partclone', [], [], [$field => 1]);
        $t->check(
            "a Partclone $name with $field on sends no $arg",
            is_array($fields) && !array_key_exists($arg, $fields)
        );
    }
}

// ----- Quick Registration: FOS is refused before it can keep running (#3575)

// A FOS that has just registered asks hostinfo.php for the new WIM task. It
// must be refused before the reply offers samebootok=1, so FOS restarts and
// the next network boot starts WinPE. The harness starts after the line that
// sets samebootok, so this reads the order in the source.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
$admit = strpos($src, 'ImagingEngine::assertAllowed($Image, false, $runner, ');
$same = strpos($src, "'samebootok' =>");
$t->check(
    'hostinfo.php checks the runner before it answers samebootok',
    false !== $admit && false !== $same && $admit < $same
);

// ----- the token mint is engine-blind: admission is the only gate

foreach (['ContentToken', 'UploadToken', 'ReportToken'] as $class) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/' . $class . '.php');
    $t->check(
        "$class does not read the engine or the runner",
        '' !== $src && false === stripos($src, 'engine') && false === stripos($src, 'runner')
    );
}

$t->finish();
