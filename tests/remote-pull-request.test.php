<?php
/**
 * The requests of a pull from an independent FOG server (ADR 0055, slice 3b).
 *
 * THE RISK. The puller sends an API token and a transfer token to a URL that
 * an admin typed and that a source chose. A URL that points at this machine
 * turns the puller into a request forger. A manifest that does not hash to the
 * grant is a different image than the source promised. A grant that is not
 * renewed stops a long pull at the hour mark.
 *
 * WHAT THIS RUNS. The real RemotePull, ImagePullRemoteSource and ImagePull
 * with the outside world stubbed at ImagePull::$fetcher and
 * RemotePull::$resolver:
 *
 *  - urlAllowed(): https only, no userinfo, loopback, link-local and
 *    unspecified refused for every resolved address (an IPv4-mapped address
 *    as its IPv4), a private address allowed, the first checked address
 *    returned;
 *  - the options and headers of a content request: the pin of the grant,
 *    pinning without CA checks, no redirect, the checked address, the
 *    transfer token as Bearer, and none of the node pull's headers or its
 *    source address;
 *  - the manifest check: a manifest that does not hash to the grant fails the
 *    image with the message, before any file is requested, and the staged
 *    files are not asked for;
 *  - the grant is renewed when it is within 120 s of its end, and once on a
 *    401 or a 404; a second 401 stands; a renewed grant for another
 *    generation or manifest is a cut with the reason; a network error on the
 *    renewal is a cut;
 *  - a grant URL must end in /service/content.php.
 *
 * No database. Usage: php tests/remote-pull-request.test.php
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

FogTestHarness::boot('remote-pull-request');

use FOG\Service\ImagePull;
use FOG\Service\ImagePullRateLimit;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\RemotePull;
use FOG\Webhook\UrlGuard;

$db = FogTestHarness::fakeDb();
$t = new FogChecks();

// ---------------------------------------------------------------------------
// urlAllowed() and UrlGuard::addressClass().
// ---------------------------------------------------------------------------
$names = [
    'src.example.test' => ['198.51.100.7'],
    'both.example.test' => ['198.51.100.8', '127.0.0.1'],
    'local.example.test' => ['127.0.0.1'],
    'v6.example.test' => ['2001:db8::7'],
    'gone.example.test' => [],
];
RemotePull::$resolver = function ($host) use ($names) {
    return $names[$host] ?? [];
};
$ok = [
    'https://198.51.100.7/fog' => ['198.51.100.7', 443],
    'https://10.1.2.3/fog' => ['10.1.2.3', 443],
    'https://192.168.1.9:8443/fog' => ['192.168.1.9', 8443],
    'https://src.example.test/fog' => ['198.51.100.7', 443],
    'https://src.example.test:8443/fog' => ['198.51.100.7', 8443],
    'https://[2001:db8::1]/fog' => ['2001:db8::1', 443],
    'https://v6.example.test/fog' => ['2001:db8::7', 443],
    'https://[::ffff:10.0.0.1]/fog' => ['::ffff:10.0.0.1', 443],
];
foreach ($ok as $url => $want) {
    $got = RemotePull::urlAllowed($url);
    $t->check(
        "urlAllowed accepts $url and returns the checked address",
        null !== $got && $want[0] === $got['ip'] && $want[1] === $got['port']
    );
}
$refused = [
    'http://198.51.100.7/fog' => 'plain http',
    'ftp://198.51.100.7/fog' => 'not https',
    '198.51.100.7/fog' => 'no scheme',
    'https://user:pw@198.51.100.7/fog' => 'userinfo with a password',
    'https://user@198.51.100.7/fog' => 'userinfo',
    'https://127.0.0.1/fog' => 'loopback',
    'https://127.8.9.10/fog' => 'loopback block',
    'https://[::1]/fog' => 'IPv6 loopback',
    'https://[::ffff:127.0.0.1]/fog' => 'IPv4-mapped loopback',
    'https://169.254.169.254/fog' => 'link-local',
    'https://[fe80::1]/fog' => 'IPv6 link-local',
    'https://0.0.0.0/fog' => 'unspecified',
    'https://[::]/fog' => 'IPv6 unspecified',
    'https://local.example.test/fog' => 'a name that resolves to loopback',
    'https://both.example.test/fog' => 'a name where one address is loopback',
    'https://gone.example.test/fog' => 'a name that does not resolve',
    'https://ex ample/fog' => 'a bad host name',
    'https://198.51.100.7:0/fog' => 'port 0',
    'https:///fog' => 'no host',
];
foreach ($refused as $url => $why) {
    $t->check("urlAllowed refuses $url ($why)", null === RemotePull::urlAllowed($url));
}
$t->check(
    'addressClass: loopback, link-local, unspecified, private, public; mapped as IPv4; junk is null',
    'loopback' === UrlGuard::addressClass('127.0.0.1')
    && 'linklocal' === UrlGuard::addressClass('169.254.1.1')
    && 'unspecified' === UrlGuard::addressClass('0.0.0.0')
    && 'private' === UrlGuard::addressClass('10.0.0.1')
    && 'public' === UrlGuard::addressClass('198.51.100.7')
    && 'loopback' === UrlGuard::addressClass('::ffff:127.0.0.1')
    && 'private' === UrlGuard::addressClass('::ffff:10.0.0.1')
    && null === UrlGuard::addressClass('not an address')
);

// ---------------------------------------------------------------------------
// The grant and the content request.
// ---------------------------------------------------------------------------
$pin = str_repeat('A', 43) . '=';
$apiPin = str_repeat('B', 43) . '=';
$manifestBody = json_encode(['generation' => 7, 'files' => [['path' => 'a.img', 'size' => 3, 'sha256' => hash('sha256', 'abc')]]]);
$manifestSha = hash('sha256', $manifestBody);
$transfer = str_repeat('c', 64);
$clock = 1800000000;
$grantBody = function (int $generation, string $sha, int $expires, string $url = 'https://src.example.test/fog/service/content.php') use ($pin, $transfer) {
    return json_encode(
        [
            'image' => [],
            'generation' => $generation,
            'manifest' => $sha,
            'url' => $url,
            'pin' => $pin,
            'token' => $transfer,
            'expires' => gmdate('Y-m-d\TH:i:s\Z', $expires),
        ]
    );
};
$t->check(
    'grantFromBody accepts a good grant and keeps the checked address',
    null !== ($g = RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600)))
    && 7 === $g['generation'] && '198.51.100.7' === $g['checked']['ip'] && $clock + 3600 === $g['expires']
);
$t->check(
    'a grant URL must end in /service/content.php',
    null === RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600, 'https://src.example.test/fog/api/v1/x'))
    && null === RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600, 'https://src.example.test/'))
);
$t->check(
    'a grant URL that is loopback, plain http or has userinfo is refused',
    null === RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600, 'https://127.0.0.1/fog/service/content.php'))
    && null === RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600, 'http://src.example.test/fog/service/content.php'))
    && null === RemotePull::grantFromBody($grantBody(7, $manifestSha, $clock + 3600, 'https://u:p@src.example.test/fog/service/content.php'))
);
$t->check(
    'a grant with a bad pin, token, manifest hash or generation is refused',
    null === RemotePull::grantFromBody(str_replace($pin, 'short', $grantBody(7, $manifestSha, $clock + 3600)))
    && null === RemotePull::grantFromBody(str_replace($transfer, 'zz', $grantBody(7, $manifestSha, $clock + 3600)))
    && null === RemotePull::grantFromBody($grantBody(7, 'nothex', $clock + 3600))
    && null === RemotePull::grantFromBody(str_replace('"generation":7', '"generation":"7"', $grantBody(7, $manifestSha, $clock + 3600)))
    && null === RemotePull::grantFromBody('not json')
);

// ---------------------------------------------------------------------------
// The engine and the WIM values of a source image row (#3577).
// ---------------------------------------------------------------------------
foreach ([
    [[], 'partclone'], [['engine' => ''], 'partclone'], [['engine' => 'partclone'], 'partclone'], [['engine' => 'wim'], 'wim'],
    [['engine' => 'WIM'], null], [['engine' => ' wim'], null], [['engine' => 'dism'], null], [['engine' => ['wim']], null],
    [['engine' => 0], null], [['engine' => false], null], [['engine' => true], null],
] as list($row, $want)) {
    $t->check('imageEngine ' . json_encode($row) . ' is ' . json_encode($want), $want === RemotePull::imageEngine($row));
}
$wimRow = ['engine' => 'wim', 'wimCompress' => 'fast', 'wimIndex' => '6', 'wimAppliedBytes' => '20000000000'];
$wimValues = ['wimCompress' => 'fast', 'wimIndex' => 6, 'wimAppliedBytes' => 20000000000];
$t->check('imageMetadata: the three WIM values, the two numbers as int', $wimValues === RemotePull::imageMetadata($wimRow));
$t->check(
    'imageMetadata: whole numbers are taken too, and every answered key has a column',
    $wimValues === RemotePull::imageMetadata($wimValues + ['engine' => 'wim'])
    && [] === array_diff_key($wimValues, RemotePull::IMAGE_METADATA)
);
foreach (['partclone', '', 'dism'] as $engine) {
    $t->check(
        "imageMetadata: no WIM value for the engine '$engine'",
        [] === RemotePull::imageMetadata(['engine' => $engine] + $wimRow)
    );
}
$badSettings = 'The source sent WIM settings that this server cannot use.';
foreach ([
    ['wimIndex', '1', 1], ['wimIndex', '9999', 9999], ['wimIndex', 9999, 9999], ['wimIndex', '10000', null], ['wimIndex', 10000, null],
    ['wimIndex', '0', null], ['wimIndex', 0, null], ['wimIndex', '-1', null], ['wimIndex', -1, null], ['wimIndex', '1.5', null],
    ['wimIndex', 1.5, null], ['wimIndex', 6.0, null], ['wimIndex', '01', null], ['wimIndex', "6\n", null], ['wimIndex', '', null],
    ['wimIndex', null, null], ['wimIndex', true, null], ['wimIndex', ['6'], null], ['wimIndex', str_repeat('9', 20), null],
    ['wimAppliedBytes', '0', 0], ['wimAppliedBytes', 0, 0], ['wimAppliedBytes', str_repeat('9', 18), 999999999999999999],
    ['wimAppliedBytes', str_repeat('9', 20), null], ['wimAppliedBytes', (float)str_repeat('9', 20), null],
    ['wimAppliedBytes', '-1', null], ['wimAppliedBytes', '1.5', null], ['wimAppliedBytes', '01', null],
    ['wimAppliedBytes', '', null], ['wimAppliedBytes', ['1'], null],
    ['wimCompress', 'none', 'none'], ['wimCompress', 'max', 'max'], ['wimCompress', 'recovery', null], ['wimCompress', 'MAX', null],
    ['wimCompress', '', null], ['wimCompress', ['max'], null], ['wimCompress', 0, null],
] as list($key, $value, $want)) {
    $row = [$key => $value] + $wimRow;
    $t->check(
        "imageMetadata and imageRefusal: $key " . json_encode($value) . (null === $want ? ' is refused' : ' is taken'),
        $want === (RemotePull::imageMetadata($row)[$key] ?? null)
        && (null === $want ? $badSettings : null) === RemotePull::imageRefusal($row, 'wim')
        && (null === $want ? $badSettings : null) === RemotePull::imageRefusal($row, null)
    );
}
foreach (['wimCompress', 'wimIndex', 'wimAppliedBytes'] as $key) {
    $t->check(
        "imageRefusal: a WIM row without $key",
        $badSettings === RemotePull::imageRefusal(array_diff_key($wimRow, [$key => 0]), null)
    );
}
$unknown = 'The source sent an imaging engine that this server does not know.';
$other = 'The source image uses another imaging engine than the local image. Pick the image again.';
foreach ([
    [[], null, null], [[], 'partclone', null], [['engine' => 'partclone'], 'partclone', null], [$wimRow, null, null], [$wimRow, 'wim', null],
    // Partclone needs no WIM value.
    [['engine' => 'partclone', 'wimIndex' => 'x'], 'partclone', null],
    [['engine' => 'dism'], null, $unknown], [['engine' => 'dism'], 'wim', $unknown],
    [$wimRow, 'partclone', $other], [[], 'wim', $other],
    // The first match: the engine comes before its values.
    [['engine' => 'wim'], 'partclone', $other],
] as list($row, $local, $want)) {
    $t->check(
        'imageRefusal ' . json_encode($row) . ' for a local ' . json_encode($local) . ': ' . json_encode($want),
        $want === RemotePull::imageRefusal($row, $local)
    );
}

/**
 * The puller with a fixed clock and no real work.
 */
class RequestPull extends ImagePull
{
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }

    public function receiverRoot($node, int $imageID): string
    {
        return (string)$node->ftppath;
    }

    public static $now = 1800000000;
    // run([]) only starts the time bound here.
    protected function remotePass(): void
    {
    }
    protected function remoteKeep(string $root): array
    {
        return [];
    }
    protected function now(): int
    {
        return self::$now;
    }
}
RequestPull::$now = $clock;
$puller = new RequestPull(['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'], '/usr/bin/setpriv', [], null, function () {
});
$pull = new RemotePull($puller);
$srv = [
    'id' => 3,
    'name' => 'src',
    'url' => 'https://src.example.test/fog',
    'pin' => $apiPin,
    'token' => 'the-api-token',
    'checked' => RemotePull::urlAllowed('https://src.example.test/fog'),
];
$link = ['riID' => 9, 'riRemoteImageID' => 41, 'riLocalImageID' => 10, 'riState' => 'pulling'];
$grantFor = function (int $expires, int $generation = 7, ?string $sha = null) use ($manifestSha) {
    return RemotePull::grantFromBody(
        json_encode(
            [
                'generation' => $generation,
                'manifest' => $sha ?? $manifestSha,
                'url' => 'https://src.example.test/fog/service/content.php',
                'pin' => str_repeat('A', 43) . '=',
                'token' => str_repeat('c', 64),
                'expires' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            ]
        )
    );
};
$target = (object)['id' => 5, 'ftppath' => '/x', 'storagegroupID' => 1, 'name' => 'n'];
$source = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);

/**
 * Hands an array back as a plain array: a variable that a closure fills by
 * reference must not be typed as the literal [] it started from.
 */
$fresh = function (array $a): array {
    return $a;
};
$calls = $fresh([]);
/**
 * The outside world: answers by URL and method, in the order the test queues.
 */
$queue = $fresh([]);
ImagePull::$fetcher = function ($url, $options, $onBody) use (&$calls, &$queue) {
    $calls[] = ['url' => $url, 'options' => $options];
    $answer = array_shift($queue) ?? ['status' => 500, 'error' => '', 'errno' => 0, 'body' => ''];
    $status = $answer['status'];
    if ('' !== (string)($answer['body'] ?? '')) {
        $onBody($answer['body'], $status);
    } else {
        // An error status is offered a body too, as curl does.
        $onBody('x', $status);
    }
    return ['status' => $status, 'error' => $answer['error'] ?? '', 'errno' => $answer['errno'] ?? 0, 'headers' => []];
};
$sink = function ($chunk, $status) {
    return 200 === $status;
};

$queue = [['status' => 200, 'body' => $manifestBody]];
$answer = $source->request('manifest', '', $sink);
$o = $calls[0]['options'];
$headers = $o[CURLOPT_HTTPHEADER] ?? [];
$t->check(
    'a content request: the URL is the grant URL with op and the REMOTE image id, no path for the manifest',
    'https://src.example.test/fog/service/content.php?op=manifest&imageid=41' === $calls[0]['url'] && 200 === $answer['status']
);
$t->check(
    'a content request pins the key of the grant, not the server pin, and checks no CA or name',
    'sha256//' . $pin === $o[CURLOPT_PINNEDPUBLICKEY] && false === $o[CURLOPT_SSL_VERIFYPEER] && 0 === $o[CURLOPT_SSL_VERIFYHOST]
);
$t->check(
    'a content request does not follow a redirect, and connects to the checked address',
    false === $o[CURLOPT_FOLLOWLOCATION] && ['src.example.test:443:198.51.100.7'] === $o[CURLOPT_RESOLVE]
);
$t->check(
    'a content request carries the transfer token as Bearer and nothing of the node pull',
    ['Authorization: Bearer ' . $transfer] === $headers && !isset($o[CURLOPT_INTERFACE])
    && [] === preg_grep('/^X-FOG-Node/i', $headers)
);
$queue = [['status' => 206, 'body' => 'abc']];
$source->request('file', 'sub/a b.img', function ($c, $s) {
    return true;
}, [CURLOPT_RANGE => '0-2']);
$t->check(
    'a file request adds the path, URL-encoded, and keeps the extra options',
    'https://src.example.test/fog/service/content.php?op=file&imageid=41&path=sub%2Fa%20b.img' === $calls[1]['url']
    && '0-2' === $calls[1]['options'][CURLOPT_RANGE]
);
$t->check('no renewal for a grant with an hour left: two requests, two fetches', 2 === count($calls));

// ---------------------------------------------------------------------------
// The renewal of a grant.
// ---------------------------------------------------------------------------
$grantAnswer = function (int $generation = 7, ?string $sha = null, int $expires = 0) use ($grantBody, $manifestSha, $clock) {
    return [
        'status' => 201,
        'body' => $grantBody($generation, $sha ?? $manifestSha, 0 === $expires ? $clock + 3600 : $expires),
    ];
};
// Within 120 s of the end: renewed before the request.
$calls = $fresh([]);
$near = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 100), $target);
$queue = [$grantAnswer(), ['status' => 200, 'body' => $manifestBody]];
$answer = $near->request('manifest', '', $sink);
$t->check(
    'a grant within 120 s of its end is renewed first: a POST to the grant route with the API token, then the request',
    2 === count($calls) && 'https://src.example.test/fog/api/v1/imagetransfer/41?engines=partclone,wim' === $calls[0]['url']
    && 'POST' === $calls[0]['options'][CURLOPT_CUSTOMREQUEST]
    && 'sha256//' . $apiPin === $calls[0]['options'][CURLOPT_PINNEDPUBLICKEY]
    && ['Authorization: Bearer the-api-token', 'Accept: application/json'] === $calls[0]['options'][CURLOPT_HTTPHEADER]
    && false !== strpos($calls[1]['url'], 'op=manifest') && 200 === $answer['status']
);
$calls = $fresh([]);
$far = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 121), $target);
$queue = [['status' => 200, 'body' => $manifestBody]];
$far->request('manifest', '', $sink);
$t->check('a grant with more than 120 s left is not renewed', 1 === count($calls) && false !== strpos($calls[0]['url'], 'content.php'));

// One renewal on a 401, then the request again.
$calls = $fresh([]);
$s401 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$queue = [['status' => 401], $grantAnswer(), ['status' => 200, 'body' => $manifestBody]];
$answer = $s401->request('manifest', '', $sink);
$t->check(
    'a 401 renews the grant once and the request is made again: 200',
    3 === count($calls) && 200 === $answer['status'] && false !== strpos($calls[1]['url'], '/api/v1/imagetransfer/41')
);
$calls = $fresh([]);
$queue = [['status' => 401], $grantAnswer(), ['status' => 401], $grantAnswer(), ['status' => 200, 'body' => $manifestBody]];
$s2 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$answer = $s2->request('manifest', '', $sink);
$t->check(
    'a second 401 on the same request stands (the image fails): one renewal, status 401, not a cut',
    3 === count($calls) && 401 === $answer['status'] && !ImagePull::isCut($answer)
);
$calls = $fresh([]);
$queue = [['status' => 404], $grantAnswer(), ['status' => 404]];
$s3 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$answer = $s3->request('file', 'a.img', $sink);
$t->check('a 404 renews once too, and a second 404 stands', 3 === count($calls) && 404 === $answer['status']);

// A renewed grant for another generation or manifest is a cut.
foreach (
    [
        'generation' => [$grantAnswer(8), 'generation 8'],
        'manifest' => [$grantAnswer(7, str_repeat('d', 64)), 'a manifest hash'],
    ] as $label => $case
) {
    $calls = $fresh([]);
    $queue = [['status' => 401], $case[0]];
    $s4 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
    $answer = $s4->request('file', 'a.img', $sink);
    $t->check(
        "a renewed grant with another $label: a cut with the reason, no second content request",
        2 === count($calls) && ImagePull::isCut($answer) && 0 === $answer['status']
        && false !== strpos($answer['error'], 'while the pull ran')
    );
}
// The renewal itself fails.
$calls = $fresh([]);
$queue = [['status' => 401], ['status' => 0, 'errno' => 28, 'error' => 'Operation timed out']];
$s5 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$answer = $s5->request('file', 'a.img', $sink);
$t->check('a renewal that times out is a cut', ImagePull::isCut($answer) && 28 === $answer['errno']);
$calls = $fresh([]);
$queue = [['status' => 401], ['status' => 404]];
$s6 = new ImagePullRemoteSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$answer = $s6->request('file', 'a.img', $sink);
$t->check('a renewal the source refuses (404) fails the image, it is not a cut', 404 === $answer['status'] && !ImagePull::isCut($answer));

// ---------------------------------------------------------------------------
// The manifest check, through the real pullImage(): a manifest that does not
// hash to the grant fails the image before the child starts or a file is asked.
// ---------------------------------------------------------------------------
/**
 * The real remote source with the database writes replaced.
 */
class CheckedSource extends ImagePullRemoteSource
{
    public $failures = [];
    public function eligible(): bool
    {
        return true;
    }
    public function failed(string $message, int $generation, int $started): string
    {
        $this->failures[] = $message;
        return 'failed';
    }
    public function cut(string $message, int $generation, int $started): string
    {
        $this->failures[] = 'cut: ' . $message;
        return 'cut';
    }
}
/**
 * A puller whose image exists and whose child must never start.
 */
class ManifestPull extends RequestPull
{
    protected function imageRow(int $imageID): ?array
    {
        return ['name' => 'img', 'path' => 'img', 'generation' => 1];
    }
    protected function childCommand(): array
    {
        throw new \LogicException('the child must not start for a manifest that does not match');
    }
}
$mp = new ManifestPull(['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'], '/usr/bin/setpriv', [], __FILE__, function () {
});
// run() with no node starts the pass clock; pullImage() is then the unit.
$mp->run([]);
$calls = $fresh([]);
$checked = new CheckedSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$queue = [['status' => 200, 'body' => $manifestBody . ' ']];
try {
    $result = $mp->pullImage($target, $checked, 10);
} catch (\Throwable $e) {
    // Without the check the pull goes on to the listing and the child.
    $result = 'went on: ' . get_class($e);
}
$t->check(
    'a manifest that does not hash to the grant: the image fails with the message, one request only',
    'failed' === $result && ['The manifest does not match the grant'] === $checked->failures && 1 === count($calls)
);
$t->check('checkManifest: the right body passes', null === (new CheckedSource($pull, $srv, $link, $grantFor($clock + 3600), $target))->checkManifest($manifestBody));

// A cut on the manifest request is a cut, not a failure (the addendum).
$calls = $fresh([]);
$cutSource = new CheckedSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$queue = [['status' => 0, 'errno' => 56, 'error' => 'Recv failure']];
$result = $mp->pullImage($target, $cutSource, 10);
$t->check(
    'a network error on the manifest request is a cut: the result is cut and the reason names the request',
    'cut' === $result && 1 === count($cutSource->failures) && 0 === strpos($cutSource->failures[0], 'cut: Paused: the manifest request failed')
);
$calls = $fresh([]);
$refusedSource = new CheckedSource($pull, $srv, $link, $grantFor($clock + 3600), $target);
$queue = [['status' => 403], ['status' => 403]];
$result = $mp->pullImage($target, $refusedSource, 10);
$t->check('a 403 on the manifest request fails the image', 'failed' === $result);

// Exercise the real request path with a clock shared by the test peers.
$nowSeconds = 0.0;
$monotonic = static function () use (&$nowSeconds): float {
    return $nowSeconds;
};
$sleepFor = static function (int $us) use (&$nowSeconds): void {
    $nowSeconds += $us / 1000000;
};
$limited = $srv + ['rateLimit' => new ImagePullRateLimit(1, $monotonic, $sleepFor)];
$first = new ImagePullRemoteSource($pull, $limited, $link, $grantFor($clock + 3600), $target);
$second = new ImagePullRemoteSource(
    $pull,
    $limited,
    array_replace($link, ['riID' => 10, 'riRemoteImageID' => 42]),
    $grantFor($clock + 3600),
    $target
);
$accept = static function (): bool {
    return true;
};
$calls = $fresh([]);
$queue = array_fill(0, 48, ['status' => 206, 'body' => str_repeat('a', 8)]);
for ($i = 0; $i < 24; $i++) {
    $first->request('file', 'a.img', $accept, [CURLOPT_RANGE => '0-7']);
    $second->request('file', 'b.img', $accept, [CURLOPT_RANGE => '0-7']);
}
$t->check(
    'short range requests from two images share the peer budget',
    48 === count($calls) && $nowSeconds >= 3.0 && $nowSeconds < 3.001
);
$o = $calls[0]['options'];
$t->check(
    'a low receive rate retains stall detection below the cap and bounds its read buffer',
    128 === $o[CURLOPT_MAX_RECV_SPEED_LARGE] && 64 === $o[CURLOPT_LOW_SPEED_LIMIT]
    && ImagePull::LOW_SPEED_TIME === $o[CURLOPT_LOW_SPEED_TIME]
    && 1024 === $o[CURLOPT_BUFFERSIZE] && '0-7' === $o[CURLOPT_RANGE]
);

$fastPeer = array_replace($srv, [
    'id' => 4,
    'rateLimit' => new ImagePullRateLimit(4, $monotonic, $sleepFor),
]);
$fast = new ImagePullRemoteSource($pull, $fastPeer, $link, $grantFor($clock + 3600), $target);
$calls = $fresh([]);
$queue = [['status' => 200, 'body' => str_repeat('b', 512)]];
$started = $nowSeconds;
$fast->request('file', 'a.img', $accept);
$t->check(
    'a whole file on a different peer gets its own fresh rate',
    512 === $calls[0]['options'][CURLOPT_MAX_RECV_SPEED_LARGE]
    && $nowSeconds - $started >= 1.0 && $nowSeconds - $started < 1.001
);
$calls = $fresh([]);
$queue = array_fill(0, 2, ['status' => 200, 'body' => str_repeat('c', 256)]);
$started = $nowSeconds;
$first->request('manifest', '', $accept);
$source->request('file', 'a.img', $accept);
$t->check(
    'control requests and unlimited peers retain the existing transport options',
    $nowSeconds === $started && $calls[0]['options'] === $calls[1]['options']
    && !isset($calls[1]['options'][CURLOPT_MAX_RECV_SPEED_LARGE])
    && ImagePull::LOW_SPEED_LIMIT === $calls[1]['options'][CURLOPT_LOW_SPEED_LIMIT]
);

ImagePull::$fetcher = null;
RemotePull::$resolver = null;
$t->finish();
