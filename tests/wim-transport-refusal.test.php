<?php
/**
 * The boot-time transport guard of a WIM task (#3029 phase 2, U2).
 *
 * WIM has no NFS fallback, and the WinPE script wipes a disk before it can
 * find out that a transfer will fail. So ImagingEngine::wimTransportRefusal()
 * checks at boot, before anything is written, the same things that
 * hostinfo.php checks later before it gives the script a token:
 *
 *  - the boot has an https web address and a pin (FOS contentUpWanted());
 *  - the node is enabled, is the task's node, has "Serve images over HTTPS"
 *    and a pin (ContentToken::nodeConnection());
 *  - capture: "Accept captures over HTTPS", and the FTP path is the root path
 *    (UploadToken::offer());
 *  - deploy: a verified copy of the image's current generation on the node
 *    (ContentToken::nodeOffer()).
 *
 * The four guard inputs:
 *  - who asks: a deploy, a capture, a multicast task, a node that is not the
 *    task's;
 *  - two at once: two failing preconditions give the first in that order;
 *    the guard is stateless, so a second call reads the node again;
 *  - fails open (the input class): a node field read that throws, a
 *    verified-copy read that throws, and a pin read that answers '' each
 *    refuse, so the guard fails closed;
 *  - edge input: an upper-case scheme, an FTP path with a trailing slash, an
 *    empty pin, a malformed pin, node id 0, a disabled node, no node.
 *
 * Needs no database.
 *
 * Usage: php tests/wim-transport-refusal.test.php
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

FogTestHarness::boot('wim-transport-refusal');

use FOG\Util\ImagingEngine;

/**
 * A model stand-in: get() over an array, or a get() that throws.
 */
class WimGuardRow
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
            throw new \RuntimeException('node read failed');
        }
        return $this->_fields[$key] ?? null;
    }
}

/**
 * A task type stand-in.
 */
class WimGuardType
{
    /** @var bool */
    private $_capture;

    /** @var bool */
    private $_multicast;

    /**
     * @param bool $capture   a capture
     * @param bool $multicast a multicast
     */
    public function __construct(bool $capture, bool $multicast = false)
    {
        $this->_capture = $capture;
        $this->_multicast = $multicast;
    }

    /** @return bool */
    public function isCapture()
    {
        return $this->_capture;
    }

    /** @return bool */
    public function isDeploy()
    {
        return !$this->_capture;
    }

    /** @return bool */
    public function isMulticast()
    {
        return $this->_multicast;
    }
}

$t = new FogChecks();

$pin = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
$web = 'https://10.0.0.1/fog/';
$nodeFields = [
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
$task = new WimGuardRow(['id' => 9, 'storagenodeID' => 3]);
$image = new WimGuardRow(['id' => 7, 'generation' => 4]);
$deploy = new WimGuardType(false);
$capture = new WimGuardType(true);

// The seams: a node that is not this machine, and a verified copy of image 7
// generation 4 on node 3. Every verified-copy read is counted.
$reads = [];
$io = function (array $more = []) use (&$reads) {
    return $more + [
        'rows' => function (string $sql, array $binds) use (&$reads): array {
            $reads[] = $binds;
            return 7 === $binds[':image'] && 3 === $binds[':node'] && 4 === $binds[':gen']
                ? [['ivID' => 1]]
                : [];
        },
        'isLocal' => function (string $host): bool {
            return false;
        },
        'livePin' => function (string $url): string {
            return '';
        },
    ];
};
$guard = function ($type, array $fields = [], array $more = [], string $w = '', ?string $p = null, $node = false, $t = null)
use ($task, $image, $nodeFields, $web, $pin, $io) {
    $node = false === $node ? new WimGuardRow($fields + $nodeFields) : $node;
    return ImagingEngine::wimTransportRefusal(
        $t ?? $task,
        $type,
        $image,
        $node,
        '' === $w ? $web : $w,
        $p ?? $pin,
        $io($more)
    );
};

$https = 'WIM imaging needs an https web address with a TLS pin for the FOG server.';
$serve = 'WIM imaging needs "Serve images over HTTPS" on the storage node site-a.';
$accept = 'WIM capture needs "Accept captures over HTTPS" on the storage node site-a.';
$ftp = 'WIM capture needs the FTP path of the storage node site-a to be its image path.';
$nodePin = 'WIM imaging needs a TLS pin for the storage node site-a.';
$verified = 'WIM deploy needs a verified copy of the image on the storage node site-a.';
$noNode = 'WIM imaging found no usable storage node for this task.';
$unread = 'WIM imaging could not read the storage node settings.';
$multicast = 'WIM images do not support multicast.';

// ----- who asks

$t->check('deploy with every precondition admits', '' === $guard($deploy));
$t->check('capture with every precondition admits', '' === $guard($capture));
// The count through a closure: $reads changes by reference inside $io.
$readCount = function () use (&$reads): int {
    return count($reads);
};
$before = $readCount();
$guard($capture);
$t->check('capture reads no verified copy: a capture has none yet', $before === $readCount());
$guard($deploy);
$t->check('deploy reads the verified copy once', $before + 1 === $readCount());
$t->check('multicast refuses', $multicast === $guard(new WimGuardType(false, true)));
$t->check('a node that is not the task\'s refuses', $noNode === $guard($deploy, [], [], '', null, false, new WimGuardRow(['id' => 9, 'storagenodeID' => 4])));

// ----- each precondition

$t->check('http web address refuses', $https === $guard($deploy, [], [], 'http://10.0.0.1/fog/'));
$t->check('empty pin refuses', $https === $guard($deploy, [], [], '', ''));
$t->check('malformed pin refuses', $https === $guard($deploy, [], [], '', 'not-a-pin'));
$t->check('no scheme refuses', $https === $guard($deploy, [], [], '10.0.0.1/fog/'));
$t->check('deploy: node without Serve images over HTTPS refuses', $serve === $guard($deploy, ['serveHttps' => 0]));
$t->check('capture: node without Serve images over HTTPS refuses', $serve === $guard($capture, ['serveHttps' => 0]));
$t->check('capture: node without Accept captures over HTTPS refuses', $accept === $guard($capture, ['acceptUpload' => 0]));
$t->check('capture: FTP path that is not the root path refuses', $ftp === $guard($capture, ['ftppath' => '/images/dev']));
$t->check('deploy: FTP path that differs does not matter', '' === $guard($deploy, ['ftppath' => '/images/dev']));
$t->check('deploy: node with no pin refuses', $nodePin === $guard($deploy, ['tlsPin' => '']));
$t->check('capture: node with no pin refuses', $nodePin === $guard($capture, ['tlsPin' => '']));
$noIp = 'WIM imaging needs an IP address for the storage node site-a.';
$t->check('deploy: node with no address refuses and names the address', $noIp === $guard($deploy, ['ip' => '']));
$t->check('capture: node with no address refuses and names the address', $noIp === $guard($capture, ['ip' => '']));
$t->check('deploy: no verified copy refuses', $verified === $guard($deploy, [], ['rows' => function () {
    return [];
}]));
$t->check('deploy: a verified copy of another generation refuses', $verified === ImagingEngine::wimTransportRefusal(
    $task,
    $deploy,
    new WimGuardRow(['id' => 7, 'generation' => 5]),
    new WimGuardRow($nodeFields),
    $web,
    $pin,
    $io()
));

// ----- two at once

$t->check('two failing preconditions give the first: the web address', $https === $guard($deploy, ['serveHttps' => 0], [], 'http://10.0.0.1/fog/'));
$t->check('two failing capture preconditions give the first: Accept captures', $accept === $guard($capture, ['acceptUpload' => 0, 'ftppath' => '/x']));
$first = $guard($deploy);
$second = $guard($deploy, ['serveHttps' => 0]);
$t->check('stateless: a node changed between two calls gives the new answer', '' === $first && $serve === $second);

// ----- fails open

$t->check('a node field read that throws refuses', $unread === $guard($deploy, [], [], '', null, new WimGuardRow([], true)));
$t->check('a verified-copy read that throws refuses', $unread === $guard($deploy, [], ['rows' => function () {
    throw new \PDOException('gone');
}]));
$t->check('a local node whose live pin read answers nothing refuses', $nodePin === $guard($deploy, [], [
    'isLocal' => function () {
        return true;
    },
    'livePin' => function () {
        return '';
    },
]));
$t->check('a local node whose live pin read throws refuses', $unread === $guard($deploy, [], [
    'isLocal' => function () {
        return true;
    },
    'livePin' => function () {
        throw new \RuntimeException('tls');
    },
]));
$t->check('a local node with a live pin admits', '' === $guard($deploy, ['tlsPin' => ''], [
    'isLocal' => function () {
        return true;
    },
    'livePin' => function () use ($pin) {
        return $pin;
    },
]));

// ----- edge input

$t->check('an upper-case HTTPS scheme admits', '' === $guard($deploy, [], [], 'HTTPS://10.0.0.1/fog/'));
$t->check('capture: an FTP path with a trailing slash is the root path', '' === $guard($capture, ['ftppath' => '/images/']));
$t->check('no node refuses', $noNode === $guard($deploy, [], [], '', null, null));
$t->check('node id 0 refuses', $noNode === $guard($deploy, ['id' => 0]));
$t->check('a disabled node refuses', $noNode === $guard($deploy, ['isEnabled' => 0]));
$t->check('serveHttps "1" as a string admits, as the column reads', '' === $guard($deploy, ['serveHttps' => '1']));

$t->finish();
