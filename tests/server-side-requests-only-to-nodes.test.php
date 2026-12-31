<?php
/**
 * A route that sends a request to an address from the browser sends it to a
 * storage node only (GHSA-84gg-3hfm-x6c5).
 *
 * THE RISK. The sign-in check let every request in whose SCRIPT_NAME ended in
 * getversion.php, and with nginx a caller can add that to any script. In the
 * same way service/hostname.php/jobs.php gave a host's domain join in plain
 * text. So the
 * routes below needed no account there, and service/getversion.php?url= needed
 * none on any web server. status/logtoview.php took an IP address, status/kernelvers.php
 * and the dashboard's bandwidth and testUrls took whole URLs. Each sent the
 * request from the FOG server, and the first two gave the whole answer back.
 * So any signed-in user could read web services that only the FOG server can
 * reach. Neither status file checked the permission of the page that uses it.
 *
 * The shipped status files run here, each case in its own process, because
 * they end with exit. Only commons/base.inc.php is replaced, by the harness.
 *
 * A database fault in the Log Viewer answers 500 with the generic text and a
 * reference, and the server log has the cause under that reference (#4630).
 *
 * Usage: php tests/server-side-requests-only-to-nodes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FogStatusFile {
    // The status files are moved into this namespace, so this answers them.
    function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
    {
        return \FogProxyWorld::input($type, $name);
    }
}

namespace FOG\Pages {
    function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
    {
        return \FogProxyWorld::input($type, $name);
    }
}

namespace {

    use FOG\Items\User;
    use FOG\Net\FOGURLRequests;
    use FOG\Pages\DashboardPage;

    require_once __DIR__ . '/lib/fog-test-harness.php';

    // The classes below extend FOG's own, so its autoloader comes first.
    FogTestHarness::boot('server-side-requests-only-to-nodes');

    /**
     * The request of one case.
     */
    class FogProxyWorld
    {
        /** The address of this server in its node row. */
        const SERVER = '10.0.0.1';

        /** @var string the address that the request arrived on */
        public static $server = self::SERVER;

        /** @var array rows of nfsGroupMembers */
        public static $nodes = [
            ['ngmID' => '1', 'ngmHostname' => '10.0.0.1', 'ngmWebroot' => '/fog/', 'ngmInterface' => 'eth0'],
            ['ngmID' => '2', 'ngmHostname' => '10.0.0.2', 'ngmWebroot' => '/fog/', 'ngmInterface' => 'eth0'],
            ['ngmID' => '3', 'ngmHostname' => '10.0.0.3', 'ngmWebroot' => '/fog/', 'ngmInterface' => 'eth0'],
            ['ngmID' => '4', 'ngmHostname' => '[fd00:0::5]', 'ngmWebroot' => '', 'ngmInterface' => 'eth0'],
            ['ngmID' => '5', 'ngmHostname' => 'localhost', 'ngmWebroot' => '/fog/', 'ngmInterface' => 'eth0'],
        ];

        /** The nodes that the user may not see. */
        const HIDDEN = [3, 5];

        public static function input($type, $name)
        {
            if (INPUT_SERVER === $type) {
                return 'SERVER_ADDR' === $name ? self::$server : null;
            }
            return $_POST[$name] ?? null;
        }
    }

    /**
     * Keeps the URLs and sends nothing.
     */
    class FogProxyRequests extends FOGURLRequests
    {
        /** @var string[] */
        public static $urls = [];

        /** @var array the fields of the last request */
        public static $sent = [];

        /** @var int|false the time limit of the last request */
        public static $timeout = false;

        /** @var string what a node answers */
        public static $answer = '{"dev":"eth0","rx":1,"tx":2}';

        public function __construct()
        {
        }

        public function process(
            $urls,
            $method = 'GET',
            $data = null,
            $sendAsJSON = false,
            $auth = false,
            $callback = false,
            $file = false,
            $timeout = false,
            $headers = []
        ) {
            self::$urls = array_merge(self::$urls, (array)$urls);
            self::$timeout = $timeout;
            self::$sent = (array)$data;
            return array_fill(0, count((array)$urls), self::$answer);
        }

        public function isAvailable($urls, $timeout = 30, $port = -1)
        {
            self::$urls = array_merge(self::$urls, (array)$urls);
            return [true];
        }
    }

    /**
     * The real page, with the answer printed and not sent.
     */
    class FogProxyDashboard extends DashboardPage
    {
        protected static function jsonSend($code, $body)
        {
            http_response_code($code);
            echo $body;
            exit;
        }
    }

    if (isset($argv[1])) {
        list($what, $perms, $post, $server, $get) = json_decode((string)base64_decode($argv[1]), true);
        FogProxyWorld::$server = $server;
        $db = FogTestHarness::fakeDb();
        // No node has an extra address (nodeAddresses).
        $db->pdo->rowCount = 0;
        $db->responder = static function ($sql) use ($get) {
            if (false === strpos($sql, 'FROM `nfsGroupMembers`')) {
                return null;
            }
            if (isset($get['noNodes'])) {
                throw new \PDOException("SQLSTATE[42S02]: Table 'fog.nfsGroupMembers' doesn't exist");
            }
            return FogProxyWorld::$nodes;
        };
        $user = new User();
        if (null !== $perms) {
            $user->set('id', 1)->set('name', 'someone');
        }
        foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
            FogTestHarness::setStatic($class, 'FOGUser', $user);
        }
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => (array)$perms]);
        FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        FogTestHarness::setStatic('FOGBase', 'httpreqwith', 'XMLHttpRequest');
        FogTestHarness::setStatic('HookManager', 'knownEvents', ['OBJECT_SCOPE_CHECK' => true]);
        $HookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
        $HookManager->register(
            'OBJECT_SCOPE_CHECK',
            static function (array $args) {
                if ('storagenode' === $args['node'] && in_array((int)$args['id'], FogProxyWorld::HIDDEN, true)) {
                    $args['allowed'] = false;
                }
            }
        );
        if (isset($get['logFolder'])) {
            $HookManager->register(
                'LOG_FOLDERS',
                static function (array $args) use ($get) {
                    $args['folders'][] = $get['logFolder'];
                }
            );
        }
        if (isset($get['clock'])) {
            FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone($get['clock'][0]));
            FogTestHarness::setStatic('FOGBase', '_displayTimeFormat', $get['clock'][1]);
        }
        $FOGURLRequests = new FogProxyRequests();
        FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $FOGURLRequests);
        $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
        $_GET = $get;
        if (isset($get['hidden'])) {
            FogProxyWorld::$nodes[4]['ngmHostname'] = $get['hidden'];
        }
        if (isset($get['shownName'])) {
            FogProxyWorld::$nodes[1] = ['ngmHostname' => $get['shownName'], 'ngmWebroot' => '/other/'] + FogProxyWorld::$nodes[1];
            FogProxyRequests::$answer = 'Unauthorized';
        }
        // nodeSigningKeyFor() reads the first row that the database gives.
        FogProxyWorld::$nodes[0]['ngmKey'] = isset($get['noKey']) ? '' : str_repeat('b2', 32);
        FogProxyRequests::$answer = $get['answer'] ?? FogProxyRequests::$answer;
        if (isset($get['nodeRoot'])) {
            FogProxyWorld::$nodes[1] = ['ngmHostname' => '::1', 'ngmWebroot' => $get['nodeRoot']] + FogProxyWorld::$nodes[1];
        }
        if (isset($get['first'])) {
            FogProxyWorld::$nodes[0]['ngmHostname'] = $get['first'];
        }
        // nginx gives a script this name for /status/x.php/getversion.php.
        FogTestHarness::setStatic('FOGBase', 'scriptname', "/fog/$what/getversion.php");
        FogTestHarness::setStatic('FOGBase', 'newService', isset($get['newService']));
        if (isset($get['signed'])) {
            // The keys of this server: its own, and the one of a node it manages.
            FogTestHarness::setStatic('FOGBase', '_settingsCache', ['FOG_NODE_API_KEY' => ['value' => str_repeat('a1', 32), 'ts' => time()]]);
            FogProxyWorld::$nodes[1]['ngmKey'] = str_repeat('b2', 32);
            $_SERVER['REQUEST_URI'] = "/fog/$what";
            $now = (string)time();
            $_SERVER['HTTP_X_FOG_NODE_TIMESTAMP'] = $now;
            $_SERVER['HTTP_X_FOG_NODE_SIGNATURE'] = hash_hmac(
                'sha256',
                "$now\nPOST\n/fog/$what",
                str_repeat($get['signed'], 32)
            );
        }
        $_SERVER['HTTP_X_CSRF_TOKEN'] = \FOG\Auth\CSRF::token();
        $_POST = $post;
        ob_start();
        register_shutdown_function(static function () {
            $body = (string)ob_get_clean();
            echo "\nANSWER " . json_encode([
                'status' => http_response_code() ?: 200,
                'urls' => FogProxyRequests::$urls,
                'timeout' => FogProxyRequests::$timeout,
                'sent' => FogProxyRequests::$sent,
                'body' => $body
            ]) . "\n";
            FogTestHarness::markVerdict();
        });
        if (false === strpos($what, '/')) {
            (new \ReflectionClass(FogProxyDashboard::class))->newInstanceWithoutConstructor()->$what();
            exit;
        }
        $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $what);
        $source = preg_replace('/^<\?php/', '<?php namespace FogStatusFile;', $source, 1);
        $source = preg_replace('/^(?:require(?:_once)? [^;]*base\.inc\.php\'|define\(\'FOG_MACHINE_REQUEST\', true\));$/m', '', (string)$source, -1, $cut);
        if ($cut < 1) {
            exit("no base.inc.php line in $what");
        }
        $copy = dirname(FOG_CACHE_DIR) . '/' . basename($what);
        file_put_contents($copy, $source);
        include $copy;
        exit;
    }

    $t = new FogChecks();

    /**
     * Runs one request in its own process.
     *
     * @param string   $what   a status file, or a method of the dashboard
     * @param array    $post   the posted fields
     * @param string[]|null $perms the permissions of the user, null for a visitor with no account
     * @param string   $server the address that the request arrived on
     * @param array    $get    the query fields
     *
     * @return array status, urls, body, before (what a handler sent that
     *               closed the output buffers), log (the server log)
     */
    $ask = static function (string $what, array $post, ?array $perms = ['settings.view'], string $server = FogProxyWorld::SERVER, array $get = []): array {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'fog-proxy-log-');
        $command = [PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $logFile, __FILE__, base64_encode((string)json_encode([$what, $perms, $post, $server, $get]))];
        $child = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        if (!is_resource($child)) {
            unlink($logFile);
            return ['status' => 0, 'urls' => [], 'body' => 'no child', 'before' => '', 'log' => ''];
        }
        $out = (string)stream_get_contents($pipes[1]);
        proc_close($child);
        $log = (string)file_get_contents($logFile);
        unlink($logFile);
        $answer = 1 === preg_match('/^(.*?)^ANSWER (.*?)$/ms', $out, $m) ? json_decode($m[2], true) : null;
        return (is_array($answer) ? $answer : ['status' => 0, 'urls' => [], 'body' => $out])
            + ['before' => trim($m[1] ?? ''), 'log' => $log];
    };
    $show = static function (array $answer): string {
        return ' [' . json_encode($answer) . ']';
    };

    // ---------------------------------------------------- status/logtoview.php

    $log = static function (string $address): array {
        return ['ip' => base64_encode($address), 'file' => '/no/such/error.log', 'lines' => '20', 'reverse' => '0'];
    };
    foreach ([
        '10.0.0.99' => 'no node',
        '127.0.0.1' => 'loopback',
        '10.0.0.3' => 'a node the user may not see',
        '10.0.0.2:22/fog/a.php?x.localhost' => 'a node with more text behind it',
        '[fd00::5]:8080/x.localhost' => 'an IPv6 node with more text behind it'
    ] as $address => $why) {
        $got = $ask('status/logtoview.php', $log($address));
        $t->check(
            "log: $why is refused" . $show($got),
            [] === $got['urls'] && (403 === $got['status'] || '"IP Passed is incorrect"' === $got['body'])
        );
    }
    $got = $ask('status/logtoview.php', $log('10.0.0.2'));
    $t->check(
        'log: a node is asked' . $show($got),
        200 === $got['status'] && ['https://10.0.0.2/fog/status/logtoview.php'] === $got['urls']
    );
    $got = $ask('status/logtoview.php', $log('[fd00:0::5]'));
    $t->check(
        'log: a node with an IPv6 address is asked, as it is stored' . $show($got),
        ['https://[fd00:0::5]/fog/status/logtoview.php'] === $got['urls']
    );
    $got = $ask('status/logtoview.php', $log(FogProxyWorld::SERVER));
    $t->check(
        'log: this server reads its own log' . $show($got),
        200 === $got['status'] && [] === $got['urls'] && '"Invalid Folder"' === $got['body']
    );
    $got = $ask('status/logtoview.php', $log('192.0.2.9'), ['settings.view'], '192.0.2.9');
    $t->check(
        'log: a node with no row for its own address reads its own log' . $show($got),
        [] === $got['urls'] && '"Invalid Folder"' === $got['body']
    );
    // Node 5 is hidden and its row holds a name of this server.
    $got = $ask('status/logtoview.php', $log('127.0.0.1'), ['settings.view'], '127.0.0.1');
    $t->check(
        'log: this server is refused when its own node is hidden under a name' . $show($got),
        403 === $got['status'] && [] === $got['urls']
    );
    foreach ([FogProxyWorld::SERVER, '10.0.0.2'] as $address) {
        $got = $ask('status/logtoview.php', $log($address), ['host.view']);
        $t->check(
            "log: $address needs settings.view" . $show($got),
            403 === $got['status'] && [] === $got['urls'] && false === strpos($got['body'], 'Invalid Folder')
        );
    }

    // The same, but node 1 is this server too, and the user sees it.
    $got = $ask('status/logtoview.php', $log('127.0.0.1'), ['settings.view'], '127.0.0.1', ['first' => '127.0.0.2']);
    $t->check(
        'log: this server is served when one of its two node rows is shown' . $show($got),
        [] === $got['urls'] && '"Invalid Folder"' === $got['body']
    );

    // The hidden row has the exact address, and the shown row another one.
    $got = $ask(
        'status/logtoview.php',
        $log('127.0.0.1'),
        ['settings.view'],
        '127.0.0.1',
        ['first' => '127.0.0.2', 'hidden' => '127.0.0.1']
    );
    $t->check(
        'log: this server is served when only its hidden row has the exact address' . $show($got),
        [] === $got['urls'] && '"Invalid Folder"' === $got['body']
    );

    // The request of the Log Viewer of the main server (#4283). The address of
    // the first one is another node, and it must not be sent on.
    $got = $ask('status/logtoview.php', $log('10.0.0.2'), null, FogProxyWorld::SERVER, ['signed' => 'a1']);
    $t->check(
        'log: the server that manages this node needs no session' . $show($got),
        200 === $got['status'] && [] === $got['urls'] && '"Invalid Folder"' === $got['body']
    );
    foreach (['b2' => 'a node that this server manages', 'c3' => 'an unknown key'] as $key => $who) {
        $got = $ask('status/logtoview.php', $log(FogProxyWorld::SERVER), null, FogProxyWorld::SERVER, ['signed' => $key]);
        $t->check("log: $who is refused" . $show($got), 401 === $got['status'] && [] === $got['urls']);
    }
    // The request has no signature then, so only this server itself can answer it.
    foreach (['Unauthorized' => 'has no node key', '{"message":"x"}' => 'has no node key', '"a log line"' => 'a log line'] as $answer => $want) {
        $got = $ask('status/logtoview.php', $log('10.0.0.2'), ['settings.view'], FogProxyWorld::SERVER, ['noKey' => '1', 'answer' => $answer]);
        $t->check("log: a node with no key that answers $answer" . $show($got), false !== strpos($got['body'], $want));
    }
    $got = $ask('status/logtoview.php', $log('10.0.0.2') + ['forwarded' => '1']);
    $t->check('log: a forwarded request is not sent on' . $show($got), [] === $got['urls'] && 200 === $got['status']);
    $got = $ask('status/logtoview.php', $log('10.0.0.2'));
    $t->check('log: a node that hangs has a time limit' . $show($got), 10 === $got['timeout']);
    // The times are those of the viewer on each server (#4411).
    $clock = ['clock' => ['America/New_York', 'dmy']];
    $got = $ask('status/logtoview.php', $log('10.0.0.2'), ['settings.view'], FogProxyWorld::SERVER, $clock);
    $t->check(
        'log: the node gets the zone and the format of the viewer' . $show($got),
        ['America/New_York', 'dmy'] === [$got['sent']['zone'] ?? null, $got['sent']['timeformat'] ?? null]
    );
    $folder = sys_get_temp_dir() . '/fog-log-clock-' . bin2hex(random_bytes(6));
    if (!mkdir($folder, 0700)) {
        exit("no scratch folder\n");
    }
    file_put_contents($folder . '/a.log', "[2026-08-31 15:45:12] one\n");
    $post = ['file' => $folder . '/a.log'] + $log('10.0.0.2');
    $signed = ['signed' => 'a1', 'logFolder' => $folder . '/'];
    foreach (
        [
            '31/08/2026 11:45:12 EDT' => ['zone' => 'America/New_York', 'timeformat' => 'dmy'],
            '2026-08-31 15:45:12 UTC' => ['zone' => 'No/Such_Zone', 'timeformat' => 'nope'],
        ] as $want => $sent
    ) {
        $got = $ask('status/logtoview.php', $sent + $post, null, FogProxyWorld::SERVER, $signed + ['clock' => ['UTC', 'iso']]);
        $t->check("log: a signed request shows $want" . $show($got), '[' . $want . '] one' === json_decode($got['body']));
    }
    $got = $ask(
        'status/logtoview.php',
        ['zone' => 'Asia/Tokyo', 'timeformat' => 'dmy', 'file' => $folder . '/a.log'] + $log(FogProxyWorld::SERVER),
        ['settings.view'],
        FogProxyWorld::SERVER,
        ['logFolder' => $folder . '/', 'clock' => ['UTC', 'iso']]
    );
    $t->check('log: a browser cannot choose the zone' . $show($got), '[2026-08-31 15:45:12 UTC] one' === json_decode($got['body']));
    unlink($folder . '/a.log');
    rmdir($folder);
    // This server by a name or an address that is not SERVER_ADDR reads its log
    // itself (#4294). Loopback is an own address on every machine.
    foreach (['localhost' => 'LOCALHOST', '::1' => '[0::1]'] as $row => $typed) {
        $got = $ask('status/logtoview.php', $log($typed), ['settings.view'], FogProxyWorld::SERVER, ['shownName' => $row]);
        $t->check(
            "log: $typed is this server, so no request is sent" . $show($got),
            [] === $got['urls'] && '"Invalid Folder"' === $got['body']
        );
    }
    // A node with its own webroot: signed only for the address as it is stored.
    $got = $ask('status/logtoview.php', $log('fd00::7'), ['settings.view'], FogProxyWorld::SERVER, ['shownName' => '[fd00:0::7]']);
    $t->check(
        'log: a node is asked by the address and webroot of its row' . $show($got),
        ['https://[fd00:0::7]/other/status/logtoview.php'] === $got['urls']
    );
    foreach (['fd00:0::5', '[fd00::5]'] as $address) {
        $six = $ask('status/logtoview.php', $log($address));
        $t->check(
            "log: the IPv6 node $address is asked by the address of its row" . $show($six),
            ['https://[fd00:0::5]/fog/status/logtoview.php'] === $six['urls']
        );
    }
    $t->check(
        'log: an answer that is not JSON becomes a message' . $show($got),
        '"The storage node did not send this log"' === $got['body']
    );

    // A read of the nodes that fails was a 500 with an empty body (#4630).
    foreach ([FogProxyWorld::SERVER, '10.0.0.2'] as $address) {
        $got = $ask('status/logtoview.php', $log($address), ['settings.view'], FogProxyWorld::SERVER, ['noNodes' => '1']);
        $sent = (array)json_decode($got['before'], true);
        $id = 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/D', (string)($sent['instance'] ?? ''), $m) ? $m[1] : 'no reference';
        $t->check(
            "log: $address, and the nodes cannot be read: a 500 with the generic text and a reference" . $show($got),
            500 === $got['status'] && [] === $got['urls'] && '' === $got['body']
            && \FOG\Router\Problem::genericText() === ($sent['error'] ?? '')
            && 'server.internal' === ($sent['code'] ?? '') && 'no reference' !== $id
        );
        $t->check("log: $address: the answer names no table and no error of the driver", '' !== $got['before']
            && 0 === preg_match('/SQLSTATE|nfsGroupMembers|SELECT/', $got['before']));
        $t->check(
            "log: $address: the reference $id finds the cause" . $show($got),
            1 === preg_match("/FOG API $id\b.* uncaught: PDOException: SQLSTATE\[42S02\]: Table 'fog\.nfsGroupMembers'/", $got['log'])
        );
    }
    $got = $ask('status/logtoview.php', $log('10.0.0.3'));
    $t->check(
        'log: a refusal has no reference and writes no entry' . $show($got),
        403 === $got['status'] && '"Host not allowed"' === $got['body'] && '' === $got['before']
        && false === strpos($got['log'], 'FOG API')
    );

    // ------------------------------------------------- the name of the script

    foreach ([
        '/fog/service/hostname.php/jobs.php' => '/fog/service/hostname.php',
        '/fog/status/a.PHP//b.php/c.php' => '/fog/status/a.PHP',
        "/fog/status/a.php/\nb.php" => '/fog/status/a.php',
        '/fog/service/jobs.php' => '/fog/service/jobs.php',
        '/fog/host/1/edit' => '/fog/host/1/edit',
        '' => '',
    ] as $given => $script) {
        $t->check('the script of ' . json_encode($given), $script === \FOG\Base\FOGBase::runningScript($given));
    }
    $t->check(
        'FOG keeps only the name of the script',
        false !== strpos(
            (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/FOGBase.php'),
            "self::\$scriptname = self::runningScript("
        )
    );

    // --------------------------------------------------- status/kernelvers.php

    $good = 'https://10.0.0.2/fog/status/kernelvers.php';
    $got = $ask('status/kernelvers.php', ['url' => $good]);
    $t->check('version: the URL of a node is asked' . $show($got), 200 === $got['status'] && [$good] === $got['urls']);
    foreach ([
        'http://10.0.0.99/',
        'https://10.0.0.99/fog/status/kernelvers.php',
        'http://10.0.0.2/fog/status/kernelvers.php',
        'https://10.0.0.2:8443/fog/status/kernelvers.php',
        'https://10.0.0.2/fog/status/kernelvers.php?x=1',
        'https://10.0.0.2/server-status',
        'https://10.0.0.2@10.0.0.99/fog/status/kernelvers.php',
        // The node that the user may not see.
        'https://10.0.0.3/fog/status/kernelvers.php',
    ] as $url) {
        $got = $ask('status/kernelvers.php', ['url' => $url]);
        $t->check("version: $url is refused" . $show($got), 403 === $got['status'] && [] === $got['urls']);
    }
    // This server answers itself, in the session of the user (#4294).
    foreach (['/fog/' => false, '/other/' => true] as $root => $asked) {
        $own = "https://[::1]{$root}status/kernelvers.php";
        $got = $ask('status/kernelvers.php', ['url' => $own], ['settings.view'], FogProxyWorld::SERVER, ['nodeRoot' => $root]);
        $t->check(
            "version: this server under $root" . ($asked ? ' of another FOG is asked' : ' is not asked') . $show($got),
            200 === $got['status'] && ($asked ? [$own] : []) === $got['urls']
        );
    }
    $got = $ask('status/kernelvers.php', ['url' => $good], ['host.view']);
    $t->check('version: needs settings.view' . $show($got), 403 === $got['status'] && [] === $got['urls']);

    // -------------------------------------------------- service/getversion.php

    $version = 'https://10.0.0.2/fog/service/getversion.php';
    foreach ([$version, $version . '?clientver=1'] as $url) {
        $got = $ask('service/getversion.php', [], [], FogProxyWorld::SERVER, ['url' => $url]);
        $t->check("getversion: $url is asked" . $show($got), 200 === $got['status'] && [$url] === $got['urls']);
    }
    foreach ([
        'https://10.0.0.99/fog/service/getversion.php',
        'https://10.0.0.3/fog/service/getversion.php',
        'https://10.0.0.2:9098/fog/service/getversion.php',
        'https://10.0.0.2/x/getversion.php',
        'https://u:p@10.0.0.2/fog/service/getversion.php',
        $version . '?x=1',
    ] as $url) {
        $got = $ask('service/getversion.php', [], [], FogProxyWorld::SERVER, ['url' => $url]);
        $t->check("getversion: $url is refused" . $show($got), 403 === $got['status'] && [] === $got['urls']);
    }
    // What a client and FOS ask, with no account.
    foreach (['clientver', 'client', 'caps'] as $field) {
        $got = $ask('service/getversion.php', [], null, FogProxyWorld::SERVER, [$field => '1']);
        $t->check("getversion: $field answers with no account" . $show($got), 200 === $got['status'] && '' !== $got['body']);
    }

    // ------------------------------------------------ a visitor with no account

    foreach ([
        ['service/getversion.php', [], ['newService' => '1', 'url' => $version]],
        ['service/getversion.php', [], ['newService' => '1', 'url' => 'http://10.0.0.99/getversion.php']],
        ['status/kernelvers.php', ['url' => $good], ['newService' => '1']],
        ['status/kernelvers.php', ['url' => $good], ['clientver' => '1']],
        ['status/logtoview.php', $log(FogProxyWorld::SERVER), ['newService' => '1']],
        ['status/logtoview.php', $log('10.0.0.2'), ['clientver' => '1']],
        ['status/getfiles.php', [], ['newService' => '1', 'path' => '/images']],
    ] as list($what, $post, $get)) {
        $got = $ask($what, $post, null, FogProxyWorld::SERVER, $get);
        $t->check(
            "no account: $what " . json_encode($get) . ' is refused' . $show($got),
            401 === $got['status'] && [] === $got['urls'] && 'Unauthorized' === $got['body']
        );
    }

    // ----------------------------------------------------------- the dashboard

    $bandwidth = 'https://10.0.0.2/fog/status/bandwidth.php?dev=eth0';
    $post = [
        'url' => ['http://10.0.0.99/', $bandwidth, 'https://10.0.0.2/server-status', ['nested'], 'https://10.0.0.3/fog/status/bandwidth.php?dev=eth0'],
        'names' => ['bad', 'good', 'path', 'nested', 'hidden']
    ];
    $got = $ask('bandwidth', $post, []);
    $t->check('bandwidth: only the URL of a node is asked' . $show($got), [$bandwidth] === $got['urls']);
    $t->check(
        'bandwidth: the answer has the name of that node' . $show($got),
        '[{"dev":"eth0","name":"good","rx":1,"tx":2}]' === $got['body']
    );
    $got = $ask('bandwidth', ['url' => ['http://10.0.0.99/'], 'names' => ['bad']], []);
    $t->check('bandwidth: no node, no request' . $show($got), [] === $got['urls'] && '[]' === $got['body']);
    $got = $ask('testUrls', $post, []);
    $t->check(
        'test: only the host of a node is tried' . $show($got),
        ['10.0.0.2'] === $got['urls']
        && ['names' => ['good'], 'urls' => [$bandwidth]] === json_decode($got['body'], true)
    );

    $t->finish();
}
