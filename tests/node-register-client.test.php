<?php
/**
 * The node side of registration (#2987, ADR 0061): FOG\Service\NodeRegisterClient,
 * the dispatch of maintenance/create_update_node.php and ApiArchiveWrites::pin().
 *
 * No network and no database: the seams are stubs. The test checks that:
 *  - newNode and nodePass go out with an HMAC the master accepts as its own
 *    (the same NodeRegisterEndpoint::mac), the password is in the body and in
 *    no header, and the URL is https;
 *  - nodeIp goes out signed with the report key (the signature verifies), and
 *    a node with no key sends nothing and says to edit the address in Storage
 *    Management;
 *  - a 404 answer returns null (the one-release fallback), and every other
 *    answer is final: 401, 403, 409 and 5xx are failures that never return
 *    null, and the reason shows no markup;
 *  - a node with no pin of the main server, or no storage password, sends
 *    nothing and fails;
 *  - the script writes directly only when the client returns null: the
 *    master path (the client does not apply) and a 404;
 *  - ApiArchiveWrites::pin() posts a `pin` operation, and answers false when
 *    the main server refuses or does not answer.
 *
 * Usage: php tests/node-register-client.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-register-client');

use FOG\Net\NodeIdentity;
use FOG\Net\NodeRegisterEndpoint;
use FOG\Service\ApiArchiveWrites;
use FOG\Service\NodeRegisterClient;

$t = new FogChecks();
$dir = (string)tempnam(sys_get_temp_dir(), 'fog-regclient-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$keyFile = $dir . '/node.key';
$pem = NodeIdentity::ensureKey($keyFile);
$fp = NodeIdentity::fingerprint((string)$pem);
$url = 'https://10.0.0.5/fog/service/noderegister.php';
/**
 * What the stub post saw, and what it answers. Static, so the closures and the
 * checks share one place.
 */
class RegClientSeen
{
    /** @var array */
    public static $posts = [];
    /** @var array */
    public static $answer = [200, '{"ok":true}'];

    /**
     * Forgets the posts. A method, so the checks read what the closures wrote.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$posts = [];
    }
}
$io = static function (array $over = []) use ($keyFile, $url) {
    return $over + [
        'secret' => static function () {
            return 'storage-secret';
        },
        'keyFile' => static function () use ($keyFile) {
            return $keyFile;
        },
        'url' => static function () use ($url) {
            return $url;
        },
        'pin' => static function () {
            return str_repeat('A', 43) . '=';
        },
        'now' => static function () {
            return 1800000000;
        },
        'nonce' => static function () {
            return str_repeat('ab', 32);
        },
        'post' => static function ($u, $headers, $body, $pin) {
            RegClientSeen::$posts[] = [$u, $headers, $body, $pin];
            return RegClientSeen::$answer;
        },
    ];
};
/**
 * The value of a header of a post.
 */
function regHeader(array $post, $name)
{
    foreach ($post[1] as $line) {
        if (0 === strpos($line, $name . ': ')) {
            return substr($line, strlen($name) + 2);
        }
    }
    return null;
}

// newNode: HMAC, the password in the body only.
$fields = ['ip' => '10.0.0.7', 'name' => 'n7', 'user' => 'u', 'pass' => 'hunter two'];
$r = NodeRegisterClient::call('newNode', $fields, $io());
$p = RegClientSeen::$posts[0] ?? null;
$t->check('newNode answers 200 on a 200', [200, ''] === $r);
$t->check('it posts once, to the https url, with the pin', null !== $p && $url === $p[0] && 0 === strpos($p[0], 'https://') && 1 === count(RegClientSeen::$posts));
$t->check(
    'the HMAC is the one the master computes',
    null !== $p && regHeader($p, 'X-FOG-Node-Mac') === NodeRegisterEndpoint::mac(
        'storage-secret',
        'newNode',
        '/fog/service/noderegister.php',
        1800000000,
        str_repeat('ab', 32),
        $p[2]
    )
);
$t->check('the body carries the command and the fields', null !== $p && ['command' => 'newNode', 'fields' => $fields] === json_decode($p[2], true));
$t->check(
    'the password is in no header and not in the url',
    null !== $p && false === strpos(implode("\n", $p[1]), 'hunter') && false === strpos($p[0], 'hunter')
    && false === strpos(implode("\n", $p[1]), 'storage-secret')
);
$t->check('no key headers go with an HMAC request', null !== $p && null === regHeader($p, 'X-FOG-Node-Key'));

// nodePass the same way.
RegClientSeen::reset();
$r = NodeRegisterClient::call('nodePass', ['ip' => '10.0.0.7', 'user' => 'u', 'pass' => 'p'], $io());
$t->check('nodePass answers 200 on a 200 and sends an HMAC', [200, ''] === $r && null !== regHeader(RegClientSeen::$posts[0], 'X-FOG-Node-Mac'));

// nodeIp: signed with the report key.
RegClientSeen::reset();
$move = ['oldip' => '10.0.0.7', 'ip' => '10.0.0.8', 'interface' => 'eth0'];
$r = NodeRegisterClient::call('nodeIp', $move, $io());
$p = RegClientSeen::$posts[0] ?? null;
$t->check('nodeIp answers 200 on a 200', [200, ''] === $r);
$t->check(
    'nodeIp carries the key fingerprint and a signature that verifies, and no HMAC',
    null !== $p && $fp === regHeader($p, 'X-FOG-Node-Key') && null === regHeader($p, 'X-FOG-Node-Mac')
    && NodeIdentity::verify(
        (string)$pem,
        '/fog/service/noderegister.php',
        1800000000,
        str_repeat('ab', 32),
        $p[2],
        (string)regHeader($p, 'X-FOG-Node-Sig')
    )
);
RegClientSeen::reset();
$r = NodeRegisterClient::call('nodeIp', $move, $io(['keyFile' => static function () use ($dir) {
    return $dir . '/no-such.key';
}]));
$t->check(
    'a node with no report key sends nothing, and says to edit the address in Storage Management',
    0 === count(RegClientSeen::$posts) && 403 === $r[0] && false !== strpos($r[1], 'Storage Management')
);

// A 404 is the old-master fallback. Everything else is final.
RegClientSeen::reset();
RegClientSeen::$answer =[404, '<html>not found</html>'];
$t->check('a 404 returns null (the caller writes directly)', null === NodeRegisterClient::call('newNode', $fields, $io()));
foreach ([401, 403, 409, 413, 500, 503] as $code) {
    RegClientSeen::$answer = [$code, '{"error":"no <script> here"}'];
    $r = NodeRegisterClient::call('newNode', $fields, $io());
    $t->check(
        "a $code is a failure and never a fallback",
        is_array($r) && $code === $r[0] && 1 === preg_match('/^(refused|failed): /', $r[1])
        && false === strpos($r[1], '<') && false !== strpos($r[1], 'no ?script? here')
    );
}
RegClientSeen::$answer =[0, ''];
$r = NodeRegisterClient::call('newNode', $fields, $io());
$t->check('no answer is a failure and never a fallback', is_array($r) && 502 === $r[0] && 0 === strpos($r[1], 'failed: '));
RegClientSeen::$answer =[403, 'not json'];
$r = NodeRegisterClient::call('newNode', $fields, $io());
$t->check('a refusal with no JSON still has a reason', is_array($r) && 'refused: HTTP 403' === $r[1]);

// The preconditions.
RegClientSeen::reset();
RegClientSeen::$answer =[200, '{}'];
$r = NodeRegisterClient::call('newNode', $fields, $io(['pin' => static function () {
    return '';
}]));
$t->check('no pin of the main server: nothing is sent, and it fails', 0 === count(RegClientSeen::$posts) && is_array($r) && 502 === $r[0]);
$r =NodeRegisterClient::call('newNode', $fields, $io(['secret' => static function () {
    return '';
}]));
$t->check('no storage password: nothing is sent, and it fails', 0 === count(RegClientSeen::$posts) && is_array($r) && 502 === $r[0]);

// The dispatch of the script.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php');
$start = strpos($src, 'function askMaster(');
$depth = 0;
$body = '';
for ($i = strpos($src, '{', (int)$start), $n = strlen($src); $i < $n; $i++) {
    if ('{' === $src[$i]) {
        $depth++;
    } elseif ('}' === $src[$i] && 0 === --$depth) {
        $body = substr($src, (int)$start, $i - (int)$start + 1);
        break;
    }
}
$t->check('askMaster() is in the script', '' !== $body);
$ask = eval(
    "namespace FOGRegisterTest;\n"
    . "class NodeRegisterClient {\n"
    . "    public static \$answer = null;\n"
    . "    public static \$calls = [];\n"
    . "    public static function call(\$c, array \$f) { self::\$calls[] = [\$c, \$f]; return self::\$answer; }\n"
    . "}\n"
    . "class FOGService {\n"
    . "    public static \$node = false;\n"
    . "    public static function onStorageNodeInstall() { return self::\$node; }\n"
    . "}\n"
    . $body
    . "\nreturn function (\$c, \$f) { return askMaster(\$c, \$f); };\n"
);
\FOGRegisterTest\NodeRegisterClient::$answer = [403, 'refused: x'];
$t->check(
    'on the master the client is not asked, and the script writes directly',
    null === $ask('newNode', ['ip' => '1']) && [] === \FOGRegisterTest\NodeRegisterClient::$calls
);
\FOGRegisterTest\FOGService::$node = true;
$t->check(
    'on a node a refusal is the result: no direct write',
    [403, 'refused: x'] === $ask('nodePass', ['ip' => '1'])
    && 1 === count(\FOGRegisterTest\NodeRegisterClient::$calls)
);
\FOGRegisterTest\NodeRegisterClient::$answer = null;
$t->check('on a node a 404 (null) leaves the direct write to the caller', null === $ask('nodeIp', ['ip' => '1']));
foreach (['newNode' => 'registerNewNode\(\$stripped\)', 'nodePass' => 'updateNodeCredentials\(\$ip, \$user, \$pass\)', 'nodeIp' => 'moveNodeAddress\('] as $cmd => $direct) {
    $t->check(
        "the $cmd branch writes directly only after a null from askMaster()",
        1 === preg_match("/'" . $cmd . "' === \\\$command\\).*?askMaster\\(\\s*'" . $cmd . "'.*?\\)\\s*\\?\\?\\s*" . $direct . '/s', $src)
    );
}

// ApiArchiveWrites::pin().
RegClientSeen::reset();
RegClientSeen::$answer =[200, '{"results":[{"ok":true,"changed":true}]}'];
$aw = new ApiArchiveWrites([5], [
    'keyFile' => static function () use ($keyFile) {
        return $keyFile;
    },
    'url' => static function () {
        return 'https://10.0.0.5/fog/service/nodereport.php';
    },
    'pin' => static function () {
        return str_repeat('A', 43) . '=';
    },
    'now' => static function () {
        return 1800000000;
    },
    'log' => static function () {
    },
    'post' => static function ($u, $headers, $body, $pin) {
        RegClientSeen::$posts[] = [$u, $headers, $body, $pin];
        return RegClientSeen::$answer;
    },
]);
$pinValue = base64_encode(hash('sha256', 'k', true));
$t->check('pin() answers true when the main server says ok', true === $aw->pin(5, $pinValue));
$sent = json_decode(RegClientSeen::$posts[0][2], true);
$t->check(
    'pin() posts the pin operation for the record',
    [5] === $sent['nodeIDs'] && [['op' => 'pin', 'id' => 5, 'pin' => $pinValue]] === $sent['ops']
);
RegClientSeen::$answer =[200, '{"results":[{"ok":false,"changed":false,"error":"refused"}]}'];
$t->check('pin() answers false on a refusal', false === $aw->pin(5, $pinValue));
RegClientSeen::$answer =[0, ''];
$t->check('pin() answers false when the main server does not answer', false === $aw->pin(5, $pinValue));

$t->finish();
