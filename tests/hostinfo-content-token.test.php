<?php
/**
 * service/hostinfo.php mints the per-task read token only when every
 * condition holds (ADR 0046).
 *
 * The four variables fogcontenturl, fogcontentpin, fogcontenttoken and
 * fogcontentmanifest carry a bearer credential to FOS, so a token must exist
 * only for a deploy task on a node that serves HTTPS, has a pin, and holds a
 * verified copy of the image's current generation. This drives the real
 * FOG\Net\ContentToken with a fake database (an array of imageVerifications
 * rows that the fake filters by the bound values, and a log of the UPDATE
 * statements). It checks that:
 *
 *  - every condition fails closed: the four values are empty, and the task
 *    stores no hash;
 *  - the stored value is the sha256 of the token, never the token;
 *  - a failure clears a hash that an earlier call stored, so a token from an
 *    earlier boot of the same task stops working;
 *  - the pin of a node on this machine is read live, and the stored pin of
 *    any other node is the one sent;
 *  - an IPv6 node address is in brackets, as storageip is built;
 *  - hostinfo.php sends the four values last, after the hook and the kernel
 *    line's variables, as debugsshkeys is sent.
 *
 * The kernel line and the stripping are in hostinfo-kernel-parity.test.php.
 * Needs no database.
 *
 * Usage: php tests/hostinfo-content-token.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('hostinfo-content-token');
FogTestHarness::fakeDb();

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;

$t = new FogChecks();

/**
 * A model stand-in: get() and set() over an array.
 */
class ContentTokenFakeModel
{
    /** @var array */
    public $f;

    public function __construct(array $f)
    {
        $this->f = $f;
    }

    public function get($k)
    {
        return $this->f[$k] ?? null;
    }

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }
}

/**
 * A task type stand-in.
 */
class ContentTokenFakeType
{
    public $deploy;
    public $multicast;
    public $capture;

    public function __construct($deploy = true, $multicast = false, $capture = false)
    {
        $this->deploy = $deploy;
        $this->multicast = $multicast;
        $this->capture = $capture;
    }

    public function isDeploy()
    {
        return $this->deploy;
    }

    public function isMulticast()
    {
        return $this->multicast;
    }

    public function isCapture()
    {
        return $this->capture;
    }
}

// The manifest rows of image 3, generation 4, for the forTask fake and the
// real handler.
$manifestRows = [
    ['imfPath' => 'd1p1.img', 'imfSize' => '10', 'imfSha256' => str_repeat('b', 64)],
    ['imfPath' => 'sub/d1p2.img', 'imfSize' => '20', 'imfSha256' => str_repeat('c', 64)],
];
$pin = base64_encode(hash('sha256', 'node key', true));
$livePin = base64_encode(hash('sha256', 'live key', true));

/**
 * One scenario. Returns [values, saved hashes, task, verify-query binds].
 *
 * @param array $o overrides: node, task, image, type, rows, local, live, exec
 *
 * @return array
 */
$run = function (array $o = []) use ($pin, $livePin, $manifestRows) {
    $node = new ContentTokenFakeModel(
        ($o['node'] ?? []) + [
            'id' => 7, 'ip' => '10.0.0.5', 'webroot' => 'fog',
            'serveHttps' => 1, 'tlsPin' => $pin,
        ]
    );
    $task = new ContentTokenFakeModel(
        ($o['task'] ?? []) + ['id' => 99, 'storagenodeID' => 7, 'readTokenHash' => '']
    );
    $image = new ContentTokenFakeModel(
        ($o['image'] ?? []) + ['id' => 3, 'generation' => 4]
    );
    $type = $o['type'] ?? new ContentTokenFakeType();
    $rows = $o['rows'] ?? [
        ['ivID' => 1, 'ivImageID' => 3, 'ivNodeID' => 7, 'ivGeneration' => 4, 'ivState' => 'verified'],
    ];
    $manifest = $o['manifest'] ?? $manifestRows;
    $writes = [];
    $binds = [];
    $io = [
        'rows' => function ($sql, $b) use ($rows, $manifest, &$binds) {
            if (false !== strpos($sql, 'imageManifestFiles')) {
                return ($b[':image'] === 3 && $b[':gen'] === 4) ? $manifest : [];
            }
            $binds = $b;
            // The SQL filters on state in the text, and on the other three
            // by the bound values. The fake does the same.
            $out = [];
            foreach ($rows as $r) {
                if ($r['ivImageID'] === $b[':image']
                    && $r['ivNodeID'] === $b[':node']
                    && $r['ivGeneration'] === $b[':gen']
                    && ('verified' === $r['ivState'] || false === strpos($sql, "'verified'"))
                ) {
                    $out[] = $r;
                }
            }
            return $out;
        },
        'exec' => function ($sql, $b) use (&$writes, $o) {
            $writes[] = $b;
            return $o['exec'] ?? true;
        },
        'isLocal' => function ($host) use ($o) {
            return $o['local'] ?? false;
        },
        'livePin' => function ($url) use ($o, $livePin) {
            return $o['live'] ?? $livePin;
        },
    ];
    $values = ContentToken::forTask($task, $type, $image, $node, $o['asked'] ?? true, $io);
    return [$values, $writes, $task, $binds];
};

$empty = ['fogcontenturl' => '', 'fogcontentpin' => '', 'fogcontenttoken' => '', 'fogcontentmanifest' => ''];

// The good case.
list($v, $w, $task, $binds) = $run();
$t->check(
    'a good deploy task gets the four values',
    array_keys($v) === ContentToken::NAMES
    && 'https://10.0.0.5/fog/service/content.php' === $v['fogcontenturl']
    && $pin === $v['fogcontentpin']
    && 1 === preg_match('/^[0-9a-f]{64}$/', $v['fogcontenttoken'])
);
$t->check(
    'the task stores the sha256 of the token and not the token',
    1 === count($w)
    && hash('sha256', $v['fogcontenttoken']) === $w[0][':hash']
    && 99 === $w[0][':id']
    && $v['fogcontenttoken'] !== $w[0][':hash']
    && hash('sha256', $v['fogcontenttoken']) === $task->get('readTokenHash')
);
// A WIM image (#3029 phase 2): hostinfo.php admits it only for the WinPE
// runner, and then the same read token is minted and stored.
list($wv, $ww, $wtask) = $run(['image' => ['engine' => 'wim']]);
$t->check(
    'a WIM deploy gets the same read token, and the task stores its sha256',
    1 === preg_match('/^[0-9a-f]{64}$/', $wv['fogcontenttoken'])
    && 1 === count($ww)
    && hash('sha256', $wv['fogcontenttoken']) === $wtask->get('readTokenHash')
);
$t->check(
    'the verification is asked for this image, this node and the current generation',
    [':image' => 3, ':node' => 7, ':gen' => 4] === $binds
);
// fogcontentmanifest is the sha256 of the body that the real handler serves
// for op=manifest to the task that holds the token: ContentEndpoint::handle()
// is the path service/content.php runs.
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = '/images';
$served = ContentEndpoint::handle(
    $v['fogcontenttoken'],
    ['op' => 'manifest', 'imageid' => '3'],
    [
        'readPool' => function (int $imageID, int $nodeID) use ($t): string {
            $t->check('the handler resolves the token image on the issuing node', 3 === $imageID && 7 === $nodeID);
            return '/images';
        },
        'rows' => function ($sql, $b) use ($v, $manifestRows) {
            if (false !== strpos($sql, 'FROM `tasks`')) {
                return hash('sha256', $v['fogcontenttoken']) === $b[':hash']
                    ? [['taskID' => 99, 'taskImageID' => 3, 'taskNFSMemberID' => 7,
                        'taskReadTokenHash' => $b[':hash']]]
                    : [];
            }
            if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
                return [['ngmHostname' => '10.0.0.5', 'ngmRootPath' => '/images/']];
            }
            if (false !== strpos($sql, 'FROM `images`')) {
                return [['imagePath' => 'imgA', 'imageGeneration' => 4]];
            }
            return $manifestRows;
        },
        'isLocal' => function ($host) {
            return true;
        },
        'liveStates' => function () {
            return [3];
        },
    ]
);
unset($_SERVER['FOG_SEND_HEADER'], $_SERVER['FOG_SEND_ROOT']);
$t->check(
    'the handler serves the manifest to the token that forTask minted',
    200 === $served['status'] && 'application/json' === $served['type']
);
list($v2) = $run();
$t->check(
    'fogcontentmanifest is the sha256 of the manifest body',
    1 === preg_match('/^[0-9a-f]{64}$/', $v['fogcontentmanifest'])
    && hash('sha256', $served['body']) === $v['fogcontentmanifest']
);
// The header content.php sends before it echoes the body: without it
// Initiator::sanitizeOutput rewrites whitespace, and the hash no longer matches.
$contentPhp = (string)file_get_contents(__DIR__ . '/../packages/web/service/content.php');
$t->check(
    'content.php sends Content-Type before it echoes the body',
    false !== ($h = strpos($contentPhp, "header('Content-Type: ' . \$answer['type'])"))
    && false !== ($e = strpos($contentPhp, "echo \$answer['body']"))
    && $h < $e
);
$t->check('each call mints a new token', $v['fogcontenttoken'] !== $v2['fogcontenttoken']);

// Fails closed.
$closed = [
    'a multicast task' => ['type' => new ContentTokenFakeType(true, true)],
    'a capture task' => ['type' => new ContentTokenFakeType(true, false, true)],
    'a task that is not a deploy' => ['type' => new ContentTokenFakeType(false)],
    'a node other than the task node' => ['task' => ['storagenodeID' => 8]],
    'a node with serveHttps off' => ['node' => ['serveHttps' => 0]],
    'a node with no pin' => ['node' => ['tlsPin' => '']],
    'a node with a malformed pin' => ['node' => ['tlsPin' => 'not a pin']],
    'a node with no address' => ['node' => ['ip' => '']],
    'no verified row' => ['rows' => []],
    'a row of another image' => ['rows' => [
        ['ivID' => 1, 'ivImageID' => 4, 'ivNodeID' => 7, 'ivGeneration' => 4, 'ivState' => 'verified'],
    ]],
    'a row of another node' => ['rows' => [
        ['ivID' => 1, 'ivImageID' => 3, 'ivNodeID' => 8, 'ivGeneration' => 4, 'ivState' => 'verified'],
    ]],
    'a verified row of an older generation' => ['rows' => [
        ['ivID' => 1, 'ivImageID' => 3, 'ivNodeID' => 7, 'ivGeneration' => 3, 'ivState' => 'verified'],
    ]],
    'a row that is not verified' => ['rows' => [
        ['ivID' => 1, 'ivImageID' => 3, 'ivNodeID' => 7, 'ivGeneration' => 4, 'ivState' => 'failed'],
    ]],
    'a task with no image' => ['image' => ['id' => 0]],
    'a failed hash write' => ['exec' => false],
    'a verified image with no manifest rows' => ['manifest' => []],
];
foreach ($closed as $label => $o) {
    list($v, $w, $o_task) = $run($o);
    $t->check("$label: the four values are empty", $empty === $v);
    if (isset($o['exec'])) {
        // The fake refuses every write, so the row never held the hash and
        // the task object does not claim it.
        $t->check(
            "$label: the task holds no hash",
            '' === (string)$o_task->get('readTokenHash')
        );
        continue;
    }
    $t->check(
        "$label: no hash is stored",
        [] === array_filter($w, function ($b) {
            return '' !== $b[':hash'];
        })
    );
}

// No node at all.
$io = ['rows' => function () { return []; }, 'exec' => function () { return true; }];
$t->check(
    'no storage node: the four values are empty',
    $empty === ContentToken::forTask(
        new ContentTokenFakeModel(['id' => 1, 'readTokenHash' => '']),
        new ContentTokenFakeType(),
        new ContentTokenFakeModel(['id' => 3]),
        null,
        true,
        $io
    )
);

// A failure clears an earlier token's hash; no write when there is none.
list($v, $w, $task) = $run(['node' => ['serveHttps' => 0], 'task' => ['readTokenHash' => str_repeat('a', 64)]]);
$t->check(
    'a failure clears the hash an earlier boot stored',
    [[':hash' => '', ':id' => 99]] === $w && '' === $task->get('readTokenHash')
);
list($v, $w) = $run(['node' => ['serveHttps' => 0]]);
$t->check('a failure with no stored hash writes nothing', [] === $w);

// A FOS that did not send content=1 (an older FOS, a USB boot, a
// registration) gets nothing, even when every condition holds, and an
// earlier boot's hash is cleared.
list($v, $w, $task) = $run(['asked' => false, 'task' => ['readTokenHash' => str_repeat('a', 64)]]);
$t->check(
    'no content=1: the four are empty and the stored hash is cleared',
    $empty === $v && [[':hash' => '', ':id' => 99]] === $w && '' === $task->get('readTokenHash')
);

// The pin: live on this machine, stored elsewhere.
list($v) = $run(['local' => true]);
$t->check(
    'a node on this machine sends the live pin, not the stored one',
    $livePin === $v['fogcontentpin'] && $pin !== $v['fogcontentpin']
);
list($v) = $run(['local' => true, 'live' => '']);
$t->check('a node on this machine with no live pin is not offered HTTPS', $empty === $v);
list($v) = $run(['local' => true, 'node' => ['tlsPin' => '']]);
$t->check('a stored pin is not needed on this machine', $livePin === $v['fogcontentpin']);
list($v) = $run(['local' => false, 'live' => $livePin]);
$t->check('a node on another machine sends its stored pin', $pin === $v['fogcontentpin']);

// The URL.
list($v) = $run(['node' => ['ip' => 'fd00::5', 'webroot' => '/fog/']]);
$t->check(
    'an IPv6 node address is in brackets',
    'https://[fd00::5]/fog/service/content.php' === $v['fogcontenturl']
);
list($v) = $run(['node' => ['ip' => 'node1.lan', 'webroot' => 'imaging']]);
$t->check(
    'a name and a custom web root are used as they are',
    'https://node1.lan/imaging/service/content.php' === $v['fogcontenturl']
);

// hostinfo.php: the four values are sent last.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
$ssh = strpos($src, 'DebugSshKeys::forTask(');
$tok = strpos($src, 'ContentToken::forTask(');
$out = strpos($src, 'foreach ((array)$repFields as $key => $val) {');
$t->check(
    'hostinfo.php sends the content values after debugsshkeys and before the output',
    false !== $ssh && false !== $tok && false !== $out && $ssh < $tok && $tok < $out
);
$t->check(
    'hostinfo.php gives it the node the reply names',
    false !== strpos($src, '$StorageNode ?? null')
    && 1 === preg_match('/ContentToken::forTask\(\s*\$Task,\s*\$TaskType,\s*\$Image,\s*\$StorageNode \?\? null,/', $src)
);
// The opt-in is read from the request: a FOS that does not send content=1
// gets the four empty.
$t->check(
    'hostinfo.php passes content=1 from the request as the ask',
    false !== strpos($src, "'1' === (string)FOGCore::requestParam('content', '')")
);

$t->finish();
