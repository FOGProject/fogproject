<?php
/**
 * SiteBootFiles::pick(): the site node that serves the FOS kernel and init to
 * one client (#2892 phase 2, slice S1).
 *
 * THE RISK. The kernel and init are code the client runs. A node is a new
 * source of those bytes, so a wrong pick must cost availability only. The
 * pick is null (the client keeps the master's files) unless the scope switch
 * is on and a node holds, for EVERY wanted file, a row the master proved:
 * the SHA-256 the node served equals the master's, the flag for the scheme
 * of the boot is set, and the check is fresh by the database clock. An https
 * boot also needs serveHttps, a valid pin and an IPv4 literal.
 *
 * All checks run on the seams `scope`, `siteNodes`, `held`, `window`,
 * `isLocal`, `load`, `masterStatOk` and `log`, so the real rules run with no
 * database. The groups follow the plan's guard inputs (G1):
 *  - the switch and the scope: off, no scope, no address, a bad address;
 *  - the proof: a hash mismatch, a stale or missing check, one file of two,
 *    the wrong scheme flag (never upgrade, never downgrade);
 *  - the node: https needs serveHttps and a pin; a name, a bracketed form, a
 *    disabled or a local node is never offered; IPv6 is http only;
 *  - two nodes at once: the lowest load wins, a tie goes to the lowest id;
 *  - the master's files changed under the checksums (masterStatOk);
 *  - errors: any seam that throws gives null and one log line;
 *  - edges: the web root, a file name with a path, the window boundary,
 *    X-Forwarded-Proto.
 *
 * Usage: php tests/site-boot-files-pick.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Net\SiteBootFiles;

FogTestHarness::boot('site-boot-files-pick');
$t = new FogChecks();

const SBF_PIN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
const SBF_SHA = 'aaaa111122223333444455556666777788889999aaaabbbbccccddddeeeeffff';
const SBF_OTHER = 'bbbb111122223333444455556666777788889999aaaabbbbccccddddeeeeffff';

/**
 * A storage node record with the fields pick() reads.
 */
$node = function (array $f = []) {
    $f += [
        'ip' => '10.0.0.5',
        'isEnabled' => 1,
        'serveHttps' => 1,
        'tlsPin' => SBF_PIN,
        'webroot' => '/fog',
        'load' => 0.0,
    ];
    return new class($f) {
        private $_f;

        public function __construct(array $f)
        {
            $this->_f = $f;
        }

        public function get($key)
        {
            return $this->_f[$key] ?? '';
        }

        public function getClientLoad()
        {
            return $this->_f['load'];
        }
    };
};

/**
 * A held() row.
 */
$row = function (int $nodeID, string $name, array $f = []) {
    return $f + [
        'node' => $nodeID,
        'name' => $name,
        'sha' => SBF_SHA,
        'master' => SBF_SHA,
        'http' => 1,
        'https' => 1,
        'pin' => SBF_PIN,
        'age' => 10,
    ];
};

/**
 * Seams for one scenario. $nodes is id => node; $rows is the held() rows.
 */
$io = function (array $nodes, array $rows, array $over = []) {
    return $over + [
        'scope' => function (string $ip): array {
            return ['id' => 1, 'bootFiles' => 1];
        },
        'siteNodes' => function (string $ip) use ($nodes): array {
            return $nodes;
        },
        'held' => function (array $ids, array $names) use ($rows): array {
            return array_values(array_filter(
                $rows,
                function ($r) use ($ids, $names) {
                    return in_array($r['node'], $ids, true) && in_array($r['name'], $names, true);
                }
            ));
        },
        'window' => function (): int {
            return 100;
        },
        'isLocal' => function (string $host): bool {
            return false;
        },
        'load' => function ($n): float {
            return (float)$n->getClientLoad();
        },
        'masterStatOk' => function (array $names): bool {
            return true;
        },
        'log' => function (string $line): void {
        },
    ];
};

$files = ['bzImage', 'init.xz'];
$both = function (int $id, array $f = []) use ($row) {
    return [$row($id, 'bzImage', $f), $row($id, 'init.xz', $f)];
};
$pick = function (string $scheme, array $nodes, array $rows, array $over = [], string $ip = '172.30.0.9', ?array $names = null) use ($io, $files) {
    return SiteBootFiles::pick($ip, $scheme, $names ?? $files, $io($nodes, $rows, $over));
};

// --- the happy paths ------------------------------------------------------
$r = $pick('http', [3 => $node()], $both(3));
$t->check(
    'http boot: a proven node gives its http base',
    ['nodeID' => 3, 'base' => 'http://10.0.0.5/fog/service/ipxe/'] === $r
);
$r = $pick('https', [3 => $node()], $both(3));
$t->check(
    'https boot: a proven node with serveHttps and a pin gives its https base',
    ['nodeID' => 3, 'base' => 'https://10.0.0.5/fog/service/ipxe/'] === $r
);

// --- the switch and the scope --------------------------------------------
$t->check(
    'switch off (bootFiles 0): no node',
    null === $pick('http', [3 => $node()], $both(3), ['scope' => function ($ip) {
        return ['id' => 1, 'bootFiles' => 0];
    }])
);
$t->check(
    'switch key missing from the scope row: no node',
    null === $pick('http', [3 => $node()], $both(3), ['scope' => function ($ip) {
        return ['id' => 1];
    }])
);
$t->check(
    'no scope holds the address: no node',
    null === $pick('http', [3 => $node()], $both(3), ['scope' => function ($ip) {
        return null;
    }])
);
$t->check('an empty address: no node', null === $pick('http', [3 => $node()], $both(3), [], ''));
$t->check('an unparseable address: no node', null === $pick('http', [3 => $node()], $both(3), [], 'not-an-ip'));
$t->check('an unknown scheme: no node', null === $pick('ftp', [3 => $node()], $both(3)));
$t->check('no site node in the scope: no node', null === $pick('http', [], $both(3)));
$t->check('no files asked for: no node', null === $pick('http', [3 => $node()], $both(3), [], '172.30.0.9', []));

// --- the proof (D2) ------------------------------------------------------
$t->check(
    'a node hash that differs from the master hash: no node',
    null === $pick('http', [3 => $node()], $both(3, ['sha' => SBF_OTHER]))
);
$t->check(
    'an empty master checksum: no node, even with an empty node hash',
    null === $pick('http', [3 => $node()], $both(3, ['sha' => '', 'master' => '']))
);
$t->check(
    'the hash compare ignores case',
    null !== $pick('http', [3 => $node()], $both(3, ['sha' => strtoupper(SBF_SHA)]))
);
$t->check('no row at all: no node', null === $pick('http', [3 => $node()], []));
$t->check(
    'only one of the two files proven: no node',
    null === $pick('http', [3 => $node()], [$row(3, 'bzImage')])
);
$t->check(
    'the second file proven for another node only: no node',
    null === $pick('http', [3 => $node()], [$row(3, 'bzImage'), $row(4, 'init.xz')])
);
$t->check(
    'one file with a stale hash among two: no node',
    null === $pick('http', [3 => $node()], [$row(3, 'bzImage'), $row(3, 'init.xz', ['sha' => SBF_OTHER])])
);
$t->check(
    'a check exactly at the window (100 s): fresh',
    null !== $pick('http', [3 => $node()], $both(3, ['age' => 100]))
);
$t->check(
    'a check one second past the window: stale',
    null === $pick('http', [3 => $node()], $both(3, ['age' => 101]))
);
$t->check(
    'a row never checked (age null): no node',
    null === $pick('http', [3 => $node()], $both(3, ['age' => null]))
);
$t->check(
    'a check in the future (negative age): no node',
    null === $pick('http', [3 => $node()], $both(3, ['age' => -5]))
);

// --- never upgrade, never downgrade (D4) ---------------------------------
$t->check(
    'http boot never uses a row that holds only the https flag',
    null === $pick('http', [3 => $node()], $both(3, ['http' => 0, 'https' => 1]))
);
$t->check(
    'https boot never uses a row that holds only the http flag',
    null === $pick('https', [3 => $node()], $both(3, ['http' => 1, 'https' => 0]))
);
$t->check(
    'an https node row failing leaves the http boot on the node',
    null !== $pick('http', [3 => $node()], $both(3, ['https' => 0]))
);

// --- the node (D3, D5) ---------------------------------------------------
$t->check(
    'https boot: serveHttps 0 gives no node',
    null === $pick('https', [3 => $node(['serveHttps' => 0])], $both(3))
);
foreach (['', 'short', substr(SBF_PIN, 0, 43), SBF_PIN . 'x', 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde!'] as $bad) {
    $t->check(
        'https boot: pin ' . var_export($bad, true) . ' gives no node',
        null === $pick('https', [3 => $node(['tlsPin' => $bad])], $both(3))
    );
}
$t->check(
    'http boot: needs no pin and no serveHttps',
    null !== $pick('http', [3 => $node(['serveHttps' => 0, 'tlsPin' => ''])], $both(3))
);
$t->check('a disabled node is never offered', null === $pick('http', [3 => $node(['isEnabled' => 0])], $both(3)));
$t->check('a node recorded by name is never offered (http)', null === $pick('http', [3 => $node(['ip' => 'node.example.com'])], $both(3)));
$t->check('a node recorded by name is never offered (https)', null === $pick('https', [3 => $node(['ip' => 'node.example.com'])], $both(3)));
$t->check('a bracketed node address is never offered', null === $pick('http', [3 => $node(['ip' => '[10.0.0.5]'])], $both(3)));
$t->check('an empty node address is never offered', null === $pick('http', [3 => $node(['ip' => ''])], $both(3)));
$t->check(
    'a local node (boot.php on that node) is never offered',
    null === $pick('http', [3 => $node()], $both(3), ['isLocal' => function ($h) {
        return '10.0.0.5' === $h;
    }])
);
$t->check(
    'the https IPv6 switch is off',
    false === (new \ReflectionClassConstant(SiteBootFiles::class, 'HTTPS_V6'))->getValue()
);

// IPv6: http only, same family as the client.
$n6 = $node(['ip' => 'fd00::5']);
$r = $pick('http', [3 => $n6], $both(3), [], 'fd00::9');
$t->check(
    'IPv6 client, IPv6 node, http: the base has brackets',
    ['nodeID' => 3, 'base' => 'http://[fd00::5]/fog/service/ipxe/'] === $r
);
$t->check('IPv6 client, IPv6 node, https: no node (HTTPS_V6 is false)', null === $pick('https', [3 => $n6], $both(3), [], 'fd00::9'));
$t->check('IPv6 client with only IPv4 nodes: no node', null === $pick('http', [3 => $node()], $both(3), [], 'fd00::9'));
$t->check('IPv4 client with only IPv6 nodes: no node', null === $pick('http', [3 => $n6], $both(3)));
$t->check(
    'an IPv4-mapped IPv6 client is an IPv4 client',
    null !== $pick('http', [3 => $node()], $both(3), [], '::ffff:172.30.0.9')
);

// --- two nodes at once (D6) ----------------------------------------------
$r = $pick(
    'http',
    [3 => $node(['ip' => '10.0.0.3', 'load' => 0.5]), 4 => $node(['ip' => '10.0.0.4', 'load' => 0.25])],
    array_merge($both(3), $both(4))
);
$t->check('the lower load wins', 4 === ($r['nodeID'] ?? null));
$r = $pick(
    'http',
    [4 => $node(['ip' => '10.0.0.4', 'load' => 0.5]), 3 => $node(['ip' => '10.0.0.3', 'load' => 0.5])],
    array_merge($both(4), $both(3))
);
$t->check('a tie goes to the lowest id, whatever the order of the list', 3 === ($r['nodeID'] ?? null));
$r = $pick(
    'http',
    [3 => $node(['ip' => '10.0.0.3', 'load' => 0.0]), 4 => $node(['ip' => '10.0.0.4', 'load' => 0.9])],
    $both(4)
);
$t->check('a lower load that is not proven gives way to a proven node', 4 === ($r['nodeID'] ?? null));
$r = $pick(
    'https',
    [3 => $node(['ip' => '10.0.0.3', 'serveHttps' => 0]), 4 => $node(['ip' => '10.0.0.4'])],
    array_merge($both(3), $both(4))
);
$t->check('a lower id without serveHttps gives way to one with it (https)', 4 === ($r['nodeID'] ?? null));
$r = $pick(
    'http',
    [3 => $node(['ip' => '10.0.0.3']), 4 => $node(['ip' => '10.0.0.4'])],
    $both(4),
    ['isLocal' => function ($h) {
        return '10.0.0.3' === $h;
    }]
);
$t->check('a local node and a remote node give the remote one', 4 === ($r['nodeID'] ?? null));

// --- the master's files changed under the checksums (D8) -----------------
$seen = null;
$t->check(
    'masterStatOk false (a Kernel Update in flight): no node',
    null === $pick('http', [3 => $node()], $both(3), ['masterStatOk' => function ($names) use (&$seen) {
        $seen = $names;
        return false;
    }])
);
$t->check('masterStatOk is asked for both file names', ['bzImage', 'init.xz'] === $seen);

// --- the error path ------------------------------------------------------
foreach (['scope', 'siteNodes', 'held', 'window', 'masterStatOk', 'load', 'isLocal'] as $seam) {
    $logged = [];
    $r = $pick('http', [3 => $node()], $both(3), [
        $seam => function () {
            throw new \RuntimeException('boom');
        },
        'log' => function (string $line) use (&$logged) {
            $logged[] = $line;
        },
    ]);
    $t->check("the $seam seam throws: no node, one log line", null === $r && 1 === count($logged));
}
$t->check(
    'a database read that fails (held throws) is not a proven node',
    null === $pick('http', [3 => $node()], $both(3), ['held' => function () {
        throw new \RuntimeException('A database read failed');
    }])
);

// --- edge input ----------------------------------------------------------
foreach ([['/fog', 'fog/'], ['/fog/', 'fog/'], ['fog', 'fog/'], ['', ''], ['/', ''], ['/a/b', 'a/b/']] as [$webroot, $want]) {
    $r = $pick('http', [3 => $node(['webroot' => $webroot])], $both(3));
    $t->check(
        'web root ' . var_export($webroot, true) . ' gives http://10.0.0.5/' . $want . 'service/ipxe/',
        'http://10.0.0.5/' . $want . 'service/ipxe/' === ($r['base'] ?? null)
    );
}
foreach (['../x', '/fog/../x', './fog', 'fog bar', 'fog?x=1', 'fog#a', "fog\n", 'fo%67'] as $badRoot) {
    $t->check(
        'web root ' . var_export($badRoot, true) . ' is refused',
        null === $pick('http', [3 => $node(['webroot' => $badRoot])], $both(3))
    );
}
$t->check(
    'a web root that is refused on one node leaves the next node',
    4 === ($pick(
        'http',
        [3 => $node(['ip' => '10.0.0.3', 'webroot' => '../x']), 4 => $node(['ip' => '10.0.0.4'])],
        array_merge($both(3), $both(4))
    )['nodeID'] ?? null)
);
$r = $pick('http', [3 => $node()], $both(3), [], '172.30.0.9', ['/srv/tftp/bzImage', 'http://evil.example/init.xz']);
$t->check('a file name with a path is cut to its base name', 3 === ($r['nodeID'] ?? null));
foreach (['bz Image', 'a?b', 'a#b', '..', '.', '', '-rf', 'a%2fb', "a\nb"] as $badName) {
    $t->check(
        'the file name ' . var_export($badName, true) . ' is refused',
        null === $pick('http', [3 => $node()], $both(3), [], '172.30.0.9', [$badName])
    );
}
$t->check(
    'the same name twice is asked once',
    null !== $pick('http', [3 => $node()], [$row(3, 'bzImage')], [], '172.30.0.9', ['bzImage', '/x/bzImage'])
);

// --- httpsEligible (D9) --------------------------------------------------
$t->check('httpsEligible: an enabled node with serveHttps and a pin', true === SiteBootFiles::httpsEligible($node()));
$t->check('httpsEligible: serveHttps 0', false === SiteBootFiles::httpsEligible($node(['serveHttps' => 0])));
$t->check('httpsEligible: no pin', false === SiteBootFiles::httpsEligible($node(['tlsPin' => ''])));
$t->check('httpsEligible: disabled', false === SiteBootFiles::httpsEligible($node(['isEnabled' => 0])));
$t->check('httpsEligible: a name', false === SiteBootFiles::httpsEligible($node(['ip' => 'node.example.com'])));
$t->check('httpsEligible: an IPv6 node (HTTPS_V6 is false)', false === SiteBootFiles::httpsEligible($node(['ip' => 'fd00::5'])));

// --- isHttpsBoot (D4) ----------------------------------------------------
$https = function (string $proto, string $fwd, string $rfc = '') {
    return SiteBootFiles::isHttpsBoot([
        'proto' => function () use ($proto) {
            return $proto;
        },
        'forwarded' => function () use ($fwd) {
            return $fwd;
        },
        'forwardedHeader' => function () use ($rfc) {
            return $rfc;
        },
    ]);
};
$t->check('isHttpsBoot: Forwarded proto=https counts as https', true === $https('http', '', 'for=1.2.3.4;proto=https'));
$t->check('isHttpsBoot: Forwarded is case-insensitive and may quote', true === $https('http', '', 'For=1.2.3.4; PROTO="HTTPS"'));
$t->check('isHttpsBoot: Forwarded proto=https in a later element counts', true === $https('http', '', 'for=1.2.3.4;proto=http, for=5.6.7.8;proto=https'));
$t->check('isHttpsBoot: Forwarded proto=http stays http', false === $https('http', '', 'for=1.2.3.4;proto=http'));
$t->check('isHttpsBoot: a malformed Forwarded stays http', false === $https('http', '', 'proto;https, =https, proto=httpsx, for="proto=https"'));
$t->check('isHttpsBoot: Forwarded proto=http does not lower https', true === $https('https', '', 'proto=http'));
$t->check('isHttpsBoot: an https request', true === $https('https', ''));
$t->check('isHttpsBoot: an http request', false === $https('http', ''));
$t->check('isHttpsBoot: no scheme known', false === $https('', ''));
$t->check('isHttpsBoot: http with X-Forwarded-Proto https counts as https', true === $https('http', 'https'));
$t->check('isHttpsBoot: X-Forwarded-Proto is case-insensitive', true === $https('http', 'HTTPS'));
$t->check('isHttpsBoot: a list with https in it counts as https', true === $https('http', 'http, https'));
$t->check('isHttpsBoot: X-Forwarded-Proto http does not lower https', true === $https('https', 'http'));
$t->check('isHttpsBoot: X-Forwarded-Proto junk over http stays http', false === $https('http', 'httpsx'));

// --- the https row is bound to the pin it was proved with (#2892 C) -------
$t->check(
    'https boot: a row proved over another pin gives no node',
    null === $pick('https', [3 => $node()], $both(3, ['pin' => 'ZbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=']))
);
$t->check(
    'https boot: a row with no recorded pin gives no node',
    null === $pick('https', [3 => $node()], $both(3, ['pin' => '']))
);
$t->check(
    'https boot: the node pin changed after the probe gives no node',
    null === $pick('https', [3 => $node(['tlsPin' => 'ZbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde='])], $both(3))
);
$t->check(
    'https boot: one of the two files proved over another pin gives no node',
    null === $pick('https', [3 => $node()], [$row(3, 'bzImage'), $row(3, 'init.xz', ['pin' => ''])])
);
$t->check(
    'http boot: the recorded pin plays no part',
    null !== $pick('http', [3 => $node()], $both(3, ['pin' => '']))
);
$r = $pick(
    'https',
    [3 => $node(['ip' => '10.0.0.3', 'load' => 0.0]), 4 => $node(['ip' => '10.0.0.4', 'load' => 0.9])],
    array_merge($both(3, ['pin' => '']), $both(4))
);
$t->check('a node with a stale pin gives way to a node with the right one', 4 === ($r['nodeID'] ?? null));

// --- the one name rule (#2892 J) ------------------------------------------
foreach (['bzImage', 'init.xz', 'arm_Image', 'a.b-c_d+e'] as $okName) {
    $t->check("validName accepts $okName", true === SiteBootFiles::validName($okName));
}
foreach (['..', 'a..b', '../x', 'a/b', '.hidden', '', 'a b', 5, null, str_repeat('a', 192)] as $badName) {
    $t->check('validName refuses ' . var_export($badName, true), false === SiteBootFiles::validName($badName));
}

// One definition of the name rule: the probe and the mirror ask SiteBootFiles.
$sbfSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/SiteBootFiles.php');
$probeSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/BootFileProbe.php');
$mirrorSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/BootFileMirror.php');
$t->check(
    'the probe has no name rule of its own, and the probe and the mirror call SiteBootFiles::validName',
    false === strpos($probeSrc, 'function validName')
    && false !== strpos($probeSrc, 'SiteBootFiles::validName(')
    && false !== strpos($mirrorSrc, 'SiteBootFiles::validName(')
    && false === strpos($mirrorSrc, 'BootFileProbe::validName')
);
$t->check(
    'the default scope seam has no second read of the switch (the shaped row always has bootFiles)',
    false === strpos($sbfSrc, 'new NetworkScope(')
);

// --- the one URL builder (#2892 A) ----------------------------------------
foreach ([
    ['http', '10.0.0.5', '/fog', 'http://10.0.0.5/fog/service/ipxe/'],
    ['https', '10.0.0.5', '', 'https://10.0.0.5/service/ipxe/'],
    ['http', '10.0.0.5', '/', 'http://10.0.0.5/service/ipxe/'],
    ['http', 'fd00::5', 'a/b', 'http://[fd00::5]/a/b/service/ipxe/'],
] as [$scheme, $host, $webroot, $want]) {
    $t->check(
        "nodeBase($scheme, $host, '$webroot') is $want",
        $want === SiteBootFiles::nodeBase($scheme, $host, $webroot)
    );
}
$t->check('nodeBase refuses a dot segment', null === SiteBootFiles::nodeBase('http', '10.0.0.5', 'a/../b'));

// --- the window (#2892 G) -------------------------------------------------
$winDb = FogTestHarness::fakeDb();
$winDb->responder = function ($sql, $params) {
    return false !== strpos($sql, 'globalSettings')
        ? [['settingKey' => 'AGENTRELEASESYNCSLEEPTIME', 'settingValue' => '100']]
        : null;
};
$t->check('window() is three periods of the sync setting', 300 === SiteBootFiles::window());

// --- the log line (#2892 I) -----------------------------------------------
$logFile = (string)tempnam(sys_get_temp_dir(), 'fog-sbf-log-');
$prevLog = ini_set('error_log', $logFile);
SiteBootFiles::logPick(['nodeID' => 4, 'base' => 'https://10.0.0.5/fog/service/ipxe/'], '172.30.0.9');
SiteBootFiles::logPick(['nodeID' => 5, 'base' => 'http://10.0.0.6/fog/service/ipxe/'], '172.30.0.8');
ini_set('error_log', (string)$prevLog);
$logged = (string)file_get_contents($logFile);
unlink($logFile);
$t->check(
    'logPick writes "node N serves IP over SCHEME", one line per boot',
    false !== strpos($logged, 'FOG site boot files: node 4 serves 172.30.0.9 over https')
    && false !== strpos($logged, 'FOG site boot files: node 5 serves 172.30.0.8 over http')
);

// --- readyNodeIDs(): the status count is the selector's rule (#2892 G) ----
$rowOf = function (int $id, array $f = []) {
    return $f + [
        'id' => $id,
        'ip' => '10.0.0.' . $id,
        'webroot' => '/fog',
        'enabled' => 1,
        'serveHttps' => 1,
        'tlsPin' => SBF_PIN,
    ];
};
$ready = function (array $nodeRows, array $held, array $over = []) {
    return SiteBootFiles::readyNodeIDs(
        array_column($nodeRows, 'id'),
        ['bzImage', 'init.xz'],
        $over + [
            'nodes' => function (array $ids) use ($nodeRows): array {
                return $nodeRows;
            },
            'held' => function (array $ids, array $names) use ($held): array {
                return $held;
            },
            'window' => function (): int {
                return 100;
            },
            'isLocal' => function (string $host): bool {
                return false;
            },
            'masterStatOk' => function (array $names): bool {
                return true;
            },
        ]
    );
};
$nodes = [$rowOf(3), $rowOf(4), $rowOf(5), $rowOf(6), $rowOf(7), $rowOf(8)];
$held = array_merge(
    $both(3),                                       // ready over both
    $both(4, ['https' => 0]),                       // ready over http only
    $both(5, ['sha' => SBF_OTHER]),                 // another checksum
    $both(6, ['age' => 101]),                       // stale
    $both(7, ['http' => 0, 'pin' => 'ZbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=']),    // https over another pin
    [$row(8, 'bzImage')]                            // only one of two files
);
$t->check('readyNodeIDs: ready, http-only ready; others not', [3, 4] === $ready($nodes, $held));
$t->check(
    'readyNodeIDs: a node proved only over https counts when its pin is the one proved',
    [7] === $ready([$rowOf(7)], $both(7, ['http' => 0]))
);
$t->check(
    'readyNodeIDs: a node whose pin changed after the probe, proved only over https, does not count',
    [] === $ready([$rowOf(7, ['tlsPin' => 'ZbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde='])], $both(7, ['http' => 0]))
);
$t->check(
    'readyNodeIDs: a node whose https is off, proved only over https, does not count',
    [] === $ready([$rowOf(7, ['serveHttps' => 0])], $both(7, ['http' => 0]))
);
$t->check('readyNodeIDs: a disabled node does not count', [] === $ready([$rowOf(3, ['enabled' => 0])], $both(3)));
$t->check('readyNodeIDs: a node recorded by name does not count', [] === $ready([$rowOf(3, ['ip' => 'n.example'])], $both(3)));
$t->check(
    'readyNodeIDs: a local node does not count',
    [] === $ready([$rowOf(3)], $both(3), ['isLocal' => function ($h) {
        return true;
    }])
);
$t->check(
    'readyNodeIDs: a Kernel Update in flight (masterStatOk false) counts none',
    [] === $ready([$rowOf(3)], $both(3), ['masterStatOk' => function ($n) {
        return false;
    }])
);
$t->check(
    'readyNodeIDs: a web root that pick() refuses does not count',
    [] === $ready([$rowOf(3, ['webroot' => '../x'])], $both(3))
);
$t->check(
    'readyNodeIDs: a failed read is null, not none',
    null === $ready([$rowOf(3)], $both(3), ['held' => function () {
        throw new \RuntimeException('A database read failed');
    }])
);
// The count and the selector agree on every node of the table above.
foreach ($nodes as $rowNode) {
    $one = $node(['ip' => $rowNode['ip'], 'webroot' => $rowNode['webroot'], 'tlsPin' => $rowNode['tlsPin']]);
    $viaPick = null !== $pick('http', [$rowNode['id'] => $one], $held)
        || null !== $pick('https', [$rowNode['id'] => $one], $held);
    $t->check(
        'readyNodeIDs agrees with pick() for node ' . $rowNode['id'],
        $viaPick === in_array($rowNode['id'], $ready($nodes, $held), true)
    );
}

$t->finish();
