<?php
/**
 * The master's boot file verification pass (#2892, phase 2, slice S3,
 * decisions D2, D3, D11 and guard inputs G2).
 *
 * THE RISK. A boot offers a site node only for a row this pass wrote. A row
 * that says "this node serves the master's bytes" when it does not sends a
 * client to a stale or unsigned kernel (Secure Boot fails), and a row for an
 * HTTPS node whose certificate FOG did not issue sends a boot to a server
 * nobody vouched for. So a flag is 1 only when a body hashed to the master's
 * SHA-256 over that scheme, and any error sets the flag to 0.
 *
 * WHAT THIS DRIVES. BootFileProbe::probe() with fake seams for the data, the
 * network and the writes, the real curl option builder, and the real fetcher
 * against a local socket server that answers raw HTTP. A child process per
 * install type drives the real AgentReleaseSync::serviceRun(): the main
 * server probes, a storage node never does.
 *
 * Usage: php tests/boot-file-probe.test.php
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

$mode = $argv[1] ?? '';
if ('main' === $mode || 'node' === $mode) {
    // A child: one install type, driven through the real serviceRun().
    define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
    require __DIR__ . '/lib/fog-test-harness.php';
    $baseDir = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-run-');
    unlink($baseDir);
    mkdir($baseDir, 0700);
    define('FOG_BASE_DIR', $baseDir);
    register_shutdown_function(function () use ($baseDir) {
        @rmdir($baseDir);
    });
    FogTestHarness::boot('boot-file-probe-' . $mode);
    $db = FogTestHarness::fakeDb();
    $db->responder = function ($sql, $params) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'AGENTRELEASESYNCGLOBALENABLED', 'settingValue' => '1'],
                ['settingKey' => 'FOG_SOFTWARECACHE_NODES', 'settingValue' => '0'],
                ['settingKey' => 'FOG_STORAGENODE_MYSQLUSER', 'settingValue' => 'fogstorage'],
            ];
        }
        return null;
    };
    /**
     * Skips the master election: the fake database has no node records.
     */
    class BfpSync extends \FOG\Service\AgentReleaseSync
    {
        protected function checkIfNodeMaster()
        {
            return [];
        }
    }
    (new BfpSync())->serviceRun();
    $all = implode("\n", $db->log);
    echo json_encode(
        [
            'probeQuery' => false !== strpos($all, 'networkScopes'),
            'mirrorQuery' => false !== strpos($all, 'bootFileNodes')
                || false !== strpos($all, 'nfsGroupMembers'),
        ]
    ) . "\n";
    FogTestHarness::verdict(0);
}

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('boot-file-probe');
$db = FogTestHarness::fakeDb();

use FOG\Net\SiteBootFiles;
use FOG\Service\BootFileProbe;

$t = new FogChecks();
$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

// --- Fixtures -----------------------------------------------------------
$ca = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-ca-');
file_put_contents($ca, "not a real certificate\n");
register_shutdown_function(function () use ($ca) {
    @unlink($ca);
});
$capath = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-capath-');
unlink($capath);
mkdir($capath, 0700);
register_shutdown_function(function () use ($capath) {
    @rmdir($capath);
});
$pin = str_repeat('A', 43) . '=';
$shaK = hash('sha256', 'kernel bytes');
$shaI = hash('sha256', 'init bytes');
$wanted = [
    'bzImage' => ['sha' => $shaK, 'size' => 100],
    'init.xz' => ['sha' => $shaI, 'size' => 200],
];
$node = function ($id, $ip, array $over = []) use ($pin) {
    return $over + [
        'id' => $id,
        'ip' => $ip,
        'webroot' => '/fog',
        'enabled' => 1,
        'serveHttps' => 1,
        'tlsPin' => $pin,
    ];
};
$nodeA = $node(11, '10.0.0.11');

/**
 * A pass over fakes. $over replaces seams; the result carries the log of
 * requests, records, deletes and lines.
 */
$run = function (array $over = []) use ($wanted, $ca, $capath, $shaK, $shaI) {
    $log = ['req' => [], 'rec' => [], 'del' => [], 'say' => []];
    $good = ['bzImage' => $shaK, 'init.xz' => $shaI];
    $io = $over + [
        'switch' => function () {
            return true;
        },
        'wanted' => function () use ($wanted) {
            return $wanted;
        },
        'nodes' => function () {
            return [];
        },
        'held' => function () {
            return [];
        },
        'isLocal' => function ($ip) {
            return '10.0.0.13' === $ip;
        },
        'ca' => function () use ($ca) {
            return $ca;
        },
        'capath' => function () use ($capath) {
            return $capath;
        },
        'fetch' => function ($url, $opts) use (&$log, $good) {
            $log['req'][] = ['url' => $url, 'opts' => $opts];
            $name = basename($url);
            $scheme = 0 === strpos($url, 'https') ? 'https' : 'http';
            $etag = '"e-' . $name . '-' . $scheme . '"';
            foreach ((array)($opts[CURLOPT_HTTPHEADER] ?? []) as $h) {
                if ('If-None-Match: ' . $etag === $h) {
                    return ['status' => 304, 'sha' => '', 'etag' => $etag, 'error' => ''];
                }
            }
            return ['status' => 200, 'sha' => $good[$name] ?? '', 'etag' => $etag, 'error' => ''];
        },
        'record' => function (...$args) use (&$log) {
            $log['rec'][] = $args;
        },
        'delete' => function ($node, $name) use (&$log) {
            $log['del'][] = [$node, $name];
        },
    ];
    // A seam given as a fetcher or recorder is wrapped to keep the logs.
    foreach (['fetch', 'record'] as $k) {
        if (isset($over[$k])) {
            $inner = $over[$k];
            $io[$k] = function (...$args) use ($inner, &$log, $k) {
                $log[('fetch' === $k ? 'req' : 'rec')][] = ('fetch' === $k)
                    ? ['url' => $args[0], 'opts' => $args[1]]
                    : $args;
                return $inner(...$args);
            };
        }
    }
    $log['counts'] = BootFileProbe::probe(
        function ($line) use (&$log) {
            $log['say'][] = $line;
        },
        $io
    );
    return $log;
};
$recFor = function (array $log, $nodeID, $name) {
    foreach ($log['rec'] as $r) {
        if ($r[0] === $nodeID && $r[1] === $name) {
            return $r;
        }
    }
    return null;
};

// --- A good node: both schemes match ------------------------------------
$r = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA];
}]);
$rec = $recFor($r, 11, 'bzImage');
$eq('good node: a row for bzImage', true, null !== $rec);
$eq('good node: sha is the master\'s', $shaK, $rec[2] ?? '');
$eq('good node: http flag 1', 1, $rec[3] ?? -1);
$eq('good node: https flag 1', 1, $rec[4] ?? -1);
$eq('good node: http etag stored', '"e-bzImage-http"', $rec[5] ?? '');
$eq('good node: https etag stored', '"e-bzImage-https"', $rec[6] ?? '');
$eq('good node: two files, one row each', 2, count($r['rec']));
$urls = array_column($r['req'], 'url');
$eq(
    'good node: http and https URLs under the node webroot',
    true,
    in_array('http://10.0.0.11/fog/service/ipxe/bzImage', $urls, true)
        && in_array('https://10.0.0.11/fog/service/ipxe/init.xz', $urls, true)
);

// --- D3: the HTTPS request carries the whole trust check -----------------
$httpsReq = null;
$httpReq = null;
foreach ($r['req'] as $q) {
    0 === strpos($q['url'], 'https') ? $httpsReq = $httpsReq ?? $q : $httpReq = $httpReq ?? $q;
}
$o = $httpsReq['opts'];
$eq('https: pinned to the node tlsPin', 'sha256//' . $pin, $o[CURLOPT_PINNEDPUBLICKEY] ?? null);
$eq('https: peer verification on', true, $o[CURLOPT_SSL_VERIFYPEER] ?? null);
$eq('https: host verification 2', 2, $o[CURLOPT_SSL_VERIFYHOST] ?? null);
$eq('https: chain checked against the published root', $ca, $o[CURLOPT_CAINFO] ?? null);
$eq('https: redirects not followed', false, $o[CURLOPT_FOLLOWLOCATION] ?? null);
$eq('https: body cap is the master size + 1', 101, $o[CURLOPT_MAXFILESIZE] ?? null);
$eq('https: connect timeout set', true, ($o[CURLOPT_CONNECTTIMEOUT] ?? 0) > 0);
$eq('https: low-speed limit and time set', true, ($o[CURLOPT_LOW_SPEED_LIMIT] ?? 0) > 0 && ($o[CURLOPT_LOW_SPEED_TIME] ?? 0) > 0);
$eq('https: protocol limited to https', CURLPROTO_HTTPS, $o[CURLOPT_PROTOCOLS] ?? null);
$h = $httpReq['opts'];
$eq('http: no pin option', false, isset($h[CURLOPT_PINNEDPUBLICKEY]));
$eq('http: redirects not followed', false, $h[CURLOPT_FOLLOWLOCATION] ?? null);
$eq('http: body cap is the master size + 1', 101, $h[CURLOPT_MAXFILESIZE] ?? null);

// --- Hash mismatch: the flag is 0 ----------------------------------------
$bad = hash('sha256', 'an older kernel');
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'fetch' => function ($url, $opts) use ($bad, $shaI) {
            $name = basename($url);
            return ['status' => 200, 'sha' => 'bzImage' === $name ? $bad : $shaI, 'etag' => '"x"', 'error' => ''];
        },
    ]
);
$rec = $recFor($r, 11, 'bzImage');
$eq('mismatch: http flag 0', 0, $rec[3] ?? -1);
$eq('mismatch: https flag 0', 0, $rec[4] ?? -1);
$eq('mismatch: the served hash is kept', $bad, $rec[2] ?? '');
$eq('mismatch: no etag kept', '', ($rec[5] ?? 'x') . ($rec[6] ?? 'x'));
$eq('mismatch: the matching file stays 1', 1, ($recFor($r, 11, 'init.xz') ?? [])[3] ?? -1);

// --- 304 handling ---------------------------------------------------------
$heldRow = function ($sha, $http = 1, $https = 1) {
    return [
        'bfnNodeID' => 11,
        'bfnName' => 'bzImage',
        'bfnSHA256' => $sha,
        'bfnHttp' => $http,
        'bfnHttps' => $https,
        'bfnETagHttp' => '"e-bzImage-http"',
        'bfnETagHttps' => '"e-bzImage-https"',
    ];
};
$onlyK = function () use ($shaK) {
    return ['bzImage' => ['sha' => $shaK, 'size' => 100]];
};
$r = $run(
    [
        'wanted' => $onlyK,
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($heldRow, $shaK) {
            return [$heldRow($shaK)];
        },
    ]
);
$sent = [];
foreach ($r['req'] as $q) {
    $sent[] = (array)($q['opts'][CURLOPT_HTTPHEADER] ?? []);
}
$eq('304: the stored etag is sent as If-None-Match', true, ['If-None-Match: "e-bzImage-http"'] === $sent[0]);
$rec = $recFor($r, 11, 'bzImage');
$eq('304: a row whose hash is the master\'s is re-stamped with flag 1', [$shaK, 1, 1], [$rec[2] ?? '', $rec[3] ?? -1, $rec[4] ?? -1]);

// Stale stored hash: no If-None-Match goes out, and a 304 anyway writes nothing.
$r = $run(
    [
        'wanted' => $onlyK,
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($heldRow, $bad) {
            return [$heldRow($bad)];
        },
        'fetch' => function ($url, $opts) {
            return ['status' => 304, 'sha' => '', 'etag' => '"e"', 'error' => ''];
        },
    ]
);
$eq('stale 304: no If-None-Match was sent', true, [] === array_filter(array_column($r['req'], 'opts'), function ($o) {
    return isset($o[CURLOPT_HTTPHEADER]);
}));
$eq('stale 304: the row is not re-stamped', 0, count($r['rec']));

// --- Errors clear the flag and stamp the row -----------------------------
foreach (
    [
        '404' => ['status' => 404, 'sha' => '', 'etag' => '', 'error' => ''],
        '500' => ['status' => 500, 'sha' => '', 'etag' => '', 'error' => ''],
        'redirect' => ['status' => 302, 'sha' => '', 'etag' => '', 'error' => ''],
        'timeout' => ['status' => 0, 'sha' => '', 'etag' => '', 'error' => 'Operation timed out'],
    ] as $label => $resp
) {
    $r = $run(
        [
            'wanted' => $onlyK,
            'nodes' => function () use ($nodeA) {
                return [$nodeA];
            },
            'held' => function () use ($heldRow, $shaK) {
                return [$heldRow($shaK)];
            },
            'fetch' => function ($url, $opts) use ($resp) {
                return $resp;
            },
        ]
    );
    $rec = $recFor($r, 11, 'bzImage');
    $eq("error $label: both flags 0 and the row stamped", [0, 0], [$rec[3] ?? -1, $rec[4] ?? -1]);
    $eq("error $label: the etags are cleared", '', ($rec[5] ?? 'x') . ($rec[6] ?? 'x'));
}

// --- Pin mismatch or chain failure: https 0, http untouched --------------
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'fetch' => function ($url, $opts) use ($shaK, $shaI) {
            if (0 === strpos($url, 'https')) {
                return ['status' => 0, 'sha' => '', 'etag' => '', 'error' => 'SSL: public key does not match pinned public key'];
            }
            return ['status' => 200, 'sha' => 'bzImage' === basename($url) ? $shaK : $shaI, 'etag' => '"h"', 'error' => ''];
        },
    ]
);
$rec = $recFor($r, 11, 'bzImage');
$eq('pin failure: https 0, http 1', [0, 1], [$rec[4] ?? -1, $rec[3] ?? -1]);
$eq('pin failure: the failure is logged once with its reason', 1, count(array_filter($r['say'], function ($l) {
    return false !== strpos($l, 'bzImage over https is not ready') && false !== strpos($l, 'pinned public key');
})));

// A node that is not HTTPS-capable is probed over http only.
foreach (
    [
        'serveHttps 0' => $node(11, '10.0.0.11', ['serveHttps' => 0]),
        'no pin' => $node(11, '10.0.0.11', ['tlsPin' => '']),
        'bad pin shape' => $node(11, '10.0.0.11', ['tlsPin' => 'sha256//short']),
    ] as $label => $n
) {
    $r = $run(['nodes' => function () use ($n) {
        return [$n];
    }]);
    $schemes = array_unique(array_map(function ($q) {
        return strtok($q['url'], ':');
    }, $r['req']));
    $eq("$label: no https request, https flag 0", [['http'], 0], [array_values($schemes), ($recFor($r, 11, 'bzImage') ?? [])[4] ?? -1]);
}
// No readable published root: https is not attempted either.
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'ca' => function () {
            return '/nonexistent/ca.cert.pem';
        },
    ]
);
$eq('no readable root: no https request', [], array_values(array_filter(array_column($r['req'], 'url'), function ($u) {
    return 0 === strpos($u, 'https');
})));

// --- Who is skipped -------------------------------------------------------
$r = $run(
    [
        'nodes' => function () use ($node) {
            return [
                $node(12, 'node.example'),
                $node(13, '10.0.0.13'),
                $node(14, '10.0.0.14', ['enabled' => 0]),
                $node(15, '[2001:db8::5]'),
                $node(16, ''),
            ];
        },
    ]
);
$eq('a hostname, a local, a disabled, a bracketed and an empty address are all skipped', 0, count($r['req']) + count($r['rec']));
$r = $run(['nodes' => function () use ($node) {
    return [$node(17, '2001:db8::5')];
}]);
$eq('an IPv6 literal node is probed with a bracketed URL', true, in_array('http://[2001:db8::5]/fog/service/ipxe/bzImage', array_column($r['req'], 'url'), true));
$r = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA, $nodeA];
}]);
$eq('a node in two scopes gets one set of rows', 2, count($r['rec']));

// --- Switch off: idle with no queries ------------------------------------
$db->log = [];
$db->responder = function ($sql, $params) {
    return [];
};
$counts = BootFileProbe::probe(function () {
});
$eq('switch off: idle reason given', true, '' !== $counts['idle']);
$eq('switch off: exactly one query, the switch', 1, count($db->log));
$eq('switch off: that query reads nsBootFiles', true, false !== strpos(implode(' ', $db->log), 'nsBootFiles'));
$db->responder = null;

// --- A failed read ends the pass with no writes --------------------------
foreach (['switch', 'wanted', 'nodes', 'held'] as $seam) {
    $r = $run(
        [
            'nodes' => function () use ($nodeA) {
                return [$nodeA];
            },
            $seam => function () {
                throw new \RuntimeException('A database read failed');
            },
        ]
    );
    $eq("failed $seam read: no writes, no requests", 0, count($r['rec']) + count($r['del']) + count($r['req']));
    $eq("failed $seam read: counted as failed", 1, $r['counts']['failed']);
}

// --- Rows no longer wanted are deleted; wanted rows are not --------------
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($heldRow, $shaK) {
            $gone = $heldRow($shaK);
            $gone['bfnName'] = 'old.bin';
            $other = $heldRow($shaK);
            $other['bfnNodeID'] = 99;
            return [$heldRow($shaK), $gone, $other];
        },
    ]
);
$eq('stale rows: an unwanted file and an ineligible node are deleted, the wanted row is kept', [[11, 'old.bin'], [99, 'bzImage']], $r['del']);

// --- A node deleted mid-pass: the write fails, the node is skipped -------
$r = $run(
    [
        'nodes' => function () use ($node) {
            return [$node(11, '10.0.0.11'), $node(18, '10.0.0.18')];
        },
        'record' => function ($nodeID) {
            if (11 === $nodeID) {
                throw new \RuntimeException('foreign key constraint fails');
            }
        },
    ]
);
$byNode = [];
foreach ($r['rec'] as $x) {
    $byNode[$x[0]] = ($byNode[$x[0]] ?? 0) + 1;
}
$eq('write failure: the failed node is attempted once, the next node is done', [11 => 1, 18 => 2], $byNode);
$say2 = [];
for ($pass = 0; $pass < 2; $pass++) {
    BootFileProbe::probe(
        function ($l) use (&$say2) {
            $say2[] = $l;
        },
        [
        'switch' => function () {
            return true;
        },
        'wanted' => function () use ($wanted) {
            return $wanted;
        },
        'nodes' => function () use ($node) {
            return [$node(11, '10.0.0.11')];
        },
        'held' => function () {
            return [];
        },
        'isLocal' => function () {
            return false;
        },
        'ca' => function () use ($ca) {
            return $ca;
        },
        'capath' => function () use ($capath) {
            return $capath;
        },
        'fetch' => function ($url, $opts) {
            return ['status' => 404, 'sha' => '', 'etag' => '', 'error' => ''];
        },
        'record' => function () {
            throw new \RuntimeException('foreign key constraint fails again');
        },
        'delete' => function () {
        },
    ]
    );
}
$eq('write failure: logged once per state, not once per pass', 1, count(array_filter($say2, function ($l) {
    return false !== strpos($l, 'fails again');
})));

// --- Two passes give the same rows ---------------------------------------
$first = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA];
}]);
$rows1 = $first['rec'];
$second = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($rows1) {
            $held = [];
            foreach ($rows1 as $x) {
                $held[] = [
                    'bfnNodeID' => $x[0],
                    'bfnName' => $x[1],
                    'bfnSHA256' => $x[2],
                    'bfnHttp' => $x[3],
                    'bfnHttps' => $x[4],
                    'bfnETagHttp' => $x[5],
                    'bfnETagHttps' => $x[6],
                    'bfnTlsPin' => $x[7],
                ];
            }
            return $held;
        },
    ]
);
$eq('two passes: the second pass is all 304s and writes the same rows', $rows1, $second['rec']);
$eq('two passes: the second pass sent conditional requests', true, count(array_filter(array_column($second['req'], 'opts'), function ($o) {
    return isset($o[CURLOPT_HTTPHEADER]);
})) === count($second['req']));

// --- A: the probe fetches under the base the selector hands a client ------
// A node with a web root of '', '/' or '/fog': the URL the probe fetches is
// the base pick() answers, plus the file name.
foreach (['', '/', '/fog', 'a/b'] as $webroot) {
    $probeNode = $node(11, '10.0.0.11', ['webroot' => $webroot]);
    $r = $run(['nodes' => function () use ($probeNode) {
        return [$probeNode];
    }]);
    $picked = SiteBootFiles::pick(
        '10.0.0.99',
        'http',
        ['bzImage', 'init.xz'],
        [
            'scope' => function ($ip) {
                return ['id' => 1, 'bootFiles' => 1];
            },
            'siteNodes' => function ($ip) use ($probeNode) {
                return [11 => new class($probeNode) {
                    private $_n;

                    public function __construct($n)
                    {
                        $this->_n = $n;
                    }

                    public function get($key)
                    {
                        $map = ['ip' => 'ip', 'isEnabled' => 'enabled', 'serveHttps' => 'serveHttps', 'tlsPin' => 'tlsPin', 'webroot' => 'webroot'];
                        return $this->_n[$map[$key]] ?? '';
                    }

                    public function getClientLoad()
                    {
                        return 0;
                    }
                }];
            },
            'held' => function ($ids, $names) {
                return array_map(function ($n) {
                    return ['node' => 11, 'name' => $n, 'sha' => 'a', 'master' => 'a', 'http' => 1, 'https' => 1, 'pin' => '', 'age' => 1];
                }, $names);
            },
            'window' => function () {
                return 100;
            },
            'isLocal' => function ($h) {
                return false;
            },
            'masterStatOk' => function ($n) {
                return true;
            },
            'log' => function ($l) {
            },
        ]
    );
    $httpUrls = array_values(array_filter(array_column($r['req'], 'url'), function ($u) {
        return 0 === strpos($u, 'http:');
    }));
    $eq(
        "web root '$webroot': the probe fetches under the base pick() answers",
        [($picked['base'] ?? 'no pick') . 'bzImage', ($picked['base'] ?? 'no pick') . 'init.xz'],
        $httpUrls
    );
}

// --- B: the https chain is checked against the published root only --------
$httpsOpts = null;
$httpOpts = null;
$r = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA];
}]);
foreach ($r['req'] as $q) {
    0 === strpos($q['url'], 'https') ? $httpsOpts = $httpsOpts ?? $q['opts'] : $httpOpts = $httpOpts ?? $q['opts'];
}
$eq('https: CAPATH is the empty directory, so no system CA counts', $capath, $httpsOpts[CURLOPT_CAPATH] ?? null);
$eq('https: the CAPATH directory holds no certificate', [], array_values(array_diff((array)scandir($capath), ['.', '..'])));
$eq('http: no CAPATH option', false, isset($httpOpts[CURLOPT_CAPATH]));
// The CA directory is made fresh for each pass, with a random name, and is
// removed when the pass ends (a long-lived directory could be deleted by the
// temp cleaner and recreated by another user with a CA in it).
$real = BootFileProbe::makeCaDir();
$eq(
    'the real CAPATH directory exists, is empty and is private',
    [true, [], '0700'],
    [is_dir($real), array_values(array_diff((array)scandir($real), ['.', '..'])), substr(sprintf('%o', fileperms($real)), -4)]
);
$real2 = BootFileProbe::makeCaDir();
$eq('each call makes a different directory', true, '' !== $real && '' !== $real2 && $real !== $real2);
BootFileProbe::removeCaDir($real);
BootFileProbe::removeCaDir($real2);
$eq('removeCaDir removes it', [false, false], [file_exists($real), file_exists($real2)]);
$keep = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-keep-');
unlink($keep);
mkdir($keep, 0700);
BootFileProbe::removeCaDir($keep);
$eq('removeCaDir leaves a directory it did not make', true, is_dir($keep));
rmdir($keep);
// A directory that is not private and empty is refused.
$mk = function (int $mode) {
    $d = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-chk-');
    unlink($d);
    mkdir($d, 0700);
    chmod($d, $mode);
    return $d;
};
$d = $mk(0700);
$eq('check: a private empty directory passes', true, BootFileProbe::caDirIsPrivateAndEmpty($d));
file_put_contents($d . '/abcd1234.0', 'planted');
$eq('check: a directory with a file in it is refused', false, BootFileProbe::caDirIsPrivateAndEmpty($d));
unlink($d . '/abcd1234.0');
rmdir($d);
$d = $mk(0755);
$eq('check: a directory other users can read is refused', false, BootFileProbe::caDirIsPrivateAndEmpty($d));
rmdir($d);
$d = $mk(0770);
$eq('check: a group-writable directory is refused', false, BootFileProbe::caDirIsPrivateAndEmpty($d));
rmdir($d);
$d = $mk(0700);
$link = $d . '-link';
symlink($d, $link);
$eq('check: a symlink to a private directory is refused', false, BootFileProbe::caDirIsPrivateAndEmpty($link));
unlink($link);
rmdir($d);
$eq('check: a missing path is refused', false, BootFileProbe::caDirIsPrivateAndEmpty(sys_get_temp_dir() . '/fog-bfp-none-' . getmypid()));
// A pass makes its own directory, hands it to every https request, and
// removes it; the default seams, with the fetch faked.
$box = new \stdClass();
$box->seen = [];
$box->made = [];
$maker = [
    'nodes' => function () use ($nodeA) {
        return [$nodeA];
    },
    'capath' => function () use ($box) {
        $dir = BootFileProbe::makeCaDir();
        $box->made[] = $dir;
        return $dir;
    },
    'capathDone' => function ($dir) {
        BootFileProbe::removeCaDir($dir);
    },
];
$r = $run($maker + [
    'fetch' => function ($url, $opts) use ($box, $shaK, $shaI) {
        if (isset($opts[CURLOPT_CAPATH])) {
            $box->seen[] = [$opts[CURLOPT_CAPATH], is_dir($opts[CURLOPT_CAPATH])];
        }
        return ['status' => 200, 'sha' => false !== strpos($url, 'bzImage') ? $shaK : $shaI, 'etag' => '', 'error' => ''];
    },
]);
$run($maker);
$take = function ($what) use ($box) {
    return $box->$what;
};
$made = $take('made');
$seen = $take('seen');
$eq('a pass makes one directory per pass, fresh each time', true, 2 === count($made) && $made[0] !== $made[1] && '' !== $made[0]);
$eq('the https requests got that directory, and it existed then', true, [] !== $seen && [$made[0], true] === $seen[0]);
$eq('the directory is gone when the pass ends', [false, false], [file_exists($made[0]), file_exists($made[1])]);
// An exception inside the pass still removes it.
$box->made = [];
$threw = false;
try {
    $run($maker + [
        'fetch' => function ($url, $opts) {
            throw new \RuntimeException('boom');
        },
    ]);
} catch (\RuntimeException $e) {
    $threw = true;
}
$eq('an exception in the pass reaches the caller', true, $threw);
$made = $take('made');
$eq('an exception in the pass still removes the directory', true, 1 === count($made) && '' !== $made[0] && !file_exists($made[0]));
// A node with no https asks for no directory.
$box->made = [];
$run(['nodes' => function () use ($node) {
    return [$node(11, '10.0.0.11', ['serveHttps' => 0])];
}] + $maker);
$eq('an http-only pass makes no directory', [], $take('made'));
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'capath' => function () {
            return '';
        },
    ]
);
$eq('no CAPATH directory: no https request', [], array_values(array_filter(array_column($r['req'], 'url'), function ($u) {
    return 0 === strpos($u, 'https');
})));
$eq('no CAPATH directory: https flag 0 and http still proven', [0, 1], [($recFor($r, 11, 'bzImage') ?? [])[4] ?? -1, ($recFor($r, 11, 'bzImage') ?? [])[3] ?? -1]);

// --- C: the pin the https proof was made with is recorded -----------------
$r = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA];
}]);
$eq('good node: the pin of the https proof is recorded', $pin, ($recFor($r, 11, 'bzImage') ?? [])[7] ?? null);
$r = $run(['nodes' => function () use ($node) {
    return [$node(11, '10.0.0.11', ['serveHttps' => 0])];
}]);
$eq('an http-only node records no pin', '', ($recFor($r, 11, 'bzImage') ?? [])[7] ?? null);
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'fetch' => function ($url, $opts) use ($shaK, $shaI) {
            if (0 === strpos($url, 'https')) {
                return ['status' => 0, 'sha' => '', 'etag' => '', 'error' => 'SSL: certificate problem'];
            }
            return ['status' => 200, 'sha' => 'bzImage' === basename($url) ? $shaK : $shaI, 'etag' => '"h"', 'error' => ''];
        },
    ]
);
$eq('a failed https proof records no pin', '', ($recFor($r, 11, 'bzImage') ?? [])[7] ?? null);
// A 304 over https (the bytes already proven) records the pin the connection
// passed with now, not the one stored from an earlier pass.
$r = $run(
    [
        'wanted' => $onlyK,
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($heldRow, $shaK) {
            return [$heldRow($shaK) + ['bfnTlsPin' => 'old-pin']];
        },
    ]
);
$eq('a 304 over https records the current pin', $pin, ($recFor($r, 11, 'bzImage') ?? [])[7] ?? null);

// --- D: a 304 that proves nothing does not carry a stale flag forward ------
// The stored hash is stale, so no If-None-Match goes out. The node answers a
// 304 over http anyway (proves nothing) and the full body over https. The
// row is stamped for https; the http flag must not ride along as 1.
$r = $run(
    [
        'wanted' => $onlyK,
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'held' => function () use ($heldRow, $bad) {
            return [$heldRow($bad)];
        },
        'fetch' => function ($url, $opts) use ($shaK) {
            if (0 === strpos($url, 'https')) {
                return ['status' => 200, 'sha' => $shaK, 'etag' => '"s"', 'error' => ''];
            }
            return ['status' => 304, 'sha' => '', 'etag' => '"x"', 'error' => ''];
        },
    ]
);
$rec = $recFor($r, 11, 'bzImage');
$eq('304 skip: the https proof is written, flag 1', 1, $rec[4] ?? -1);
$eq('304 skip: the skipped http scheme is not re-stamped as proven (flag 0, no etag)', [0, ''], [$rec[3] ?? -1, $rec[5] ?? 'x']);
$eq('304 skip: the stored hash is the one the https body produced', $shaK, $rec[2] ?? '');

// --- E: a failed node read ends the pass ----------------------------------
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return [[
            'nsID' => 1, 'nsName' => 's', 'nsDescription' => '', 'nsVLAN' => null, 'nsKind' => 'relay',
            'nsInterface' => '', 'nsNetwork' => '10.0.0.0', 'nsPrefix' => 24, 'nsRangeStart' => '',
            'nsRangeEnd' => '', 'nsRouter' => '', 'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 1,
            'nsState' => 'active', 'nsMessage' => '', 'nsUpdatedAt' => null, 'nsRegProfileID' => null,
            'nsFamily' => 'v4', 'nsBootFiles' => 1,
        ]];
    }
    if (false !== strpos($sql, 'networkScopeNodes')) {
        return [['nsnScopeID' => 1, 'nsnNodeID' => 11]];
    }
    return [];
};
// The probe reads a node's fields with the selector's own reader
// (SiteBootFiles::nodeRows), in one query, through the real database layer.
$nodeRow = ['id' => 11, 'ip' => ' 10.0.0.11 ', 'webroot' => '/fog', 'enabled' => '1', 'serveHttps' => '1', 'tlsPin' => " $pin\n"];
$nodeState = new \ArrayObject(['fails' => false, 'queries' => 0]);
$responder = $db->responder;
$db->responder = function ($sql, $params) use ($responder, $nodeRow, $nodeState, $db) {
    if (false !== strpos($sql, 'FROM `nfsGroupMembers` WHERE `ngmID` IN')) {
        $nodeState['queries']++;
        if ($nodeState['fails']) {
            $db->error = 'boom';
            return [];
        }
        return [$nodeRow];
    }
    return $responder($sql, $params);
};
$db->error = false;
$got = FogTestHarness::callStatic(BootFileProbe::class, '_nodes');
$eq('_nodes: a clean read gives the node', [11, '10.0.0.11', 1], [$got[0]['id'] ?? null, $got[0]['ip'] ?? null, $got[0]['enabled'] ?? null]);
$eq('_nodes: all the fields come from one query', 1, $nodeState['queries']);
$eq('_nodes: the pin is trimmed, as the selector compares it', $pin, $got[0]['tlsPin'] ?? null);
$eq('selector reader and probe agree on the pin', $pin, SiteBootFiles::nodeRows([11])[0]['tlsPin'] ?? null);
$nodeState['fails'] = true;
$threw = false;
try {
    FogTestHarness::callStatic(BootFileProbe::class, '_nodes');
} catch (\RuntimeException $e) {
    $threw = true;
}
$eq('_nodes: a failed read ends the pass with an exception', true, $threw);
$db->error = false;
$db->responder = null;

// --- E2: a scope that names a storage group (#2960) -------------------------
// The scope has no explicit list and names group 3, whose enabled node is 11.
// The probe takes the group's nodes with the row and resolves no node address:
// the storage-node list (the INNER JOIN read) is never asked for.
$groupState = new \ArrayObject(['addressReads' => 0]);
$db->responder = function ($sql, $params) use ($nodeRow, $groupState) {
    if (false !== strpos($sql, 'INNER JOIN `nfsGroups`')) {
        $groupState['addressReads']++;
        return [];
    }
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return [[
            'nsID' => 1, 'nsName' => 's', 'nsDescription' => '', 'nsVLAN' => null, 'nsKind' => 'relay',
            'nsInterface' => '', 'nsNetwork' => '10.0.0.0', 'nsPrefix' => 24, 'nsRangeStart' => '',
            'nsRangeEnd' => '', 'nsRouter' => '', 'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 1,
            'nsState' => 'active', 'nsMessage' => '', 'nsUpdatedAt' => null, 'nsRegProfileID' => null,
            'nsFamily' => 'v4', 'nsBootFiles' => 1, 'nsStorageGroupID' => 3,
        ]];
    }
    if (false !== strpos($sql, 'FROM `nfsGroupMembers` WHERE `ngmID` IN')) {
        return [$nodeRow];
    }
    if (false !== strpos($sql, '`ngmGroupID` IN')) {
        return [['ngmGroupID' => 3, 'ngmID' => 11]];
    }
    return [];
};
$db->error = false;
$got = FogTestHarness::callStatic(BootFileProbe::class, '_nodes');
$eq('_nodes: a group scope probes the group node', 11, $got[0]['id'] ?? null);
$eq('_nodes: a group scope resolves no node address (*)', 0, $groupState['addressReads']);
$db->error = false;
$db->responder = null;

// --- F: one whole-phrase message per state --------------------------------
$r = $run(['nodes' => function () use ($nodeA) {
    return [$nodeA];
}]);
$eq('log: a ready state is one whole phrase', true, in_array('Node 10.0.0.11: bzImage over http is ready', $r['say'], true));
$r = $run(
    [
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'fetch' => function ($url, $opts) {
            return ['status' => 404, 'sha' => '', 'etag' => '', 'error' => ''];
        },
    ]
);
$eq('log: a not-ready state is one whole phrase with its reason', true, in_array('Node 10.0.0.11: bzImage over https is not ready (HTTP 404)', $r['say'], true));

// --- The real fetcher against a raw HTTP server --------------------------
// The child answers four connections: a 200 with an ETag, a chunked body
// longer than the cap, a 200 whose Content-Length is over the cap and a
// redirect. It binds port 0 and prints the port it got.
$srv = (string)tempnam(sys_get_temp_dir(), 'fog-bfp-srv-');
file_put_contents(
    $srv,
    <<<'PHP'
<?php
$s = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($s, false) . "\n";
$replies = [
    "HTTP/1.1 200 OK\r\nETag: \"abc\"\r\nContent-Length: 3\r\nConnection: close\r\n\r\nabc",
    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3e8\r\n" . str_repeat('x', 1000) . "\r\n0\r\n\r\n",
    "HTTP/1.1 200 OK\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n" . str_repeat('x', 1000),
    "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:1/x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
];
foreach ($replies as $reply) {
    $c = stream_socket_accept($s, 20);
    if (!$c) {
        exit(1);
    }
    $req = '';
    while (false === strpos($req, "\r\n\r\n")) {
        $d = fread($c, 4096);
        if ('' === $d || false === $d) {
            break;
        }
        $req .= $d;
    }
    fwrite($c, $reply);
    fclose($c);
}
PHP
);
$proc = proc_open([PHP_BINARY, $srv], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$addr = trim((string)fgets($pipes[1]));
$fetch = function () use ($addr) {
    $io = FogTestHarness::callStatic(BootFileProbe::class, '_io');
    return $io['fetch'](
        'http://' . $addr . '/fog/service/ipxe/bzImage',
        BootFileProbe::curlOptions(false, '', '', 3)
    );
};
$res = $fetch();
$eq('real fetch: 200 hashed as it streams, etag read', [200, hash('sha256', 'abc'), '"abc"'], [$res['status'], $res['sha'], $res['etag']]);
$res = $fetch();
$eq('real fetch: a chunked body over the cap fails', [0, ''], [$res['status'], $res['sha']]);
$res = $fetch();
$eq('real fetch: a Content-Length over the cap fails', [0, ''], [$res['status'], $res['sha']]);
$res = $fetch();
$eq('real fetch: a redirect is not followed', [302, ''], [$res['status'], $res['sha']]);
@proc_terminate($proc);
@fclose($pipes[1]);
@fclose($pipes[2]);
@proc_close($proc);
@unlink($srv);

// --- Who asks: the main server probes, a node never does ------------------
$seen = [];
foreach (['main', 'node'] as $case) {
    $p = proc_open(
        [PHP_BINARY, __FILE__, $case],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pp
    );
    $out = (string)stream_get_contents($pp[1]);
    stream_get_contents($pp[2]);
    fclose($pp[1]);
    fclose($pp[2]);
    proc_close($p);
    $lines = array_filter(explode("\n", $out), function ($l) {
        return 0 === strpos($l, '{');
    });
    $seen[$case] = json_decode((string)end($lines), true);
}
$eq('main install: the probe pass ran (it read networkScopes)', true, !empty($seen['main']['probeQuery']));
$eq('node install: the probe pass never ran', false, $seen['node']['probeQuery'] ?? true);
$eq('main install: the node mirror pass never ran', false, $seen['main']['mirrorQuery'] ?? true);

// --- WinPE names (#2914): a real path, never %2F, and no path for a bad name
$shaW = hash('sha256', 'wim bytes');
$r = $run(
    [
        'wanted' => function () use ($shaW) {
            return [
                'winpe/5/boot.wim' => ['sha' => $shaW, 'size' => 300],
                'winpe/05/boot.wim' => ['sha' => $shaW, 'size' => 300],
                '../bzImage' => ['sha' => $shaW, 'size' => 300],
            ];
        },
        'nodes' => function () use ($nodeA) {
            return [$nodeA];
        },
        'fetch' => function ($url, $opts) use ($shaW) {
            return ['status' => 200, 'sha' => $shaW, 'etag' => '', 'error' => ''];
        },
    ]
);
$urls = array_column($r['req'], 'url');
sort($urls);
$eq(
    'winpe name: fetched as a real path on http and https; a bad name is never fetched',
    ['http://10.0.0.11/fog/service/ipxe/winpe/5/boot.wim', 'https://10.0.0.11/fog/service/ipxe/winpe/5/boot.wim'],
    $urls
);
$eq('winpe name: the file is recorded ready', 1, ($recFor($r, 11, 'winpe/5/boot.wim')[3] ?? 0));

$t->finish();
