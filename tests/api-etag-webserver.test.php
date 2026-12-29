<?php
/**
 * If-Match and If-None-Match through a REAL nginx and a REAL Apache that
 * compress the answer (#3246, follows #3238).
 *
 * THE RISK. A web server that compresses a response alters the ETag: nginx
 * weakens it to W/"x", Apache's mod_deflate appends -gzip. FOG's router once
 * compared If-Match strongly, so every client that accepts gzip got 412 on
 * every conditional write (#3238). tests/api-etag.test.php sends the altered
 * forms straight to the router; this test proves that the forms real servers
 * produce are the forms the router accepts.
 *
 * For each server: FOG's router runs as a FastCGI backend (php-cgi -b, the
 * same apiRouteChild() the other API tests use) against a real scratch
 * database. The server sits in front with compression on. The test then
 * speaks HTTP to the server with Accept-Encoding: gzip, as a browser, Python
 * requests or Node fetch does:
 *
 *   GET          -> 200, gzip, the server's altered ETag
 *   PATCH        If-Match: that tag -> 200
 *   PATCH        If-Match: the same, now stale, tag -> 412, nothing changed
 *   GET          If-None-Match: the current tag -> 304
 *   v2 GET       the etag field of the body is the unaltered tag
 *   v2 PATCH     If-Match: the altered header -> 412 (strong compare)
 *   v2 PATCH     If-Match: the etag field -> 200
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...), php-cgi, nginx and Apache
 * (httpd or apache2). A missing server SKIPs that leg locally and FAILS when
 * CI is set: tests/run-all.sh counts a skip as a pass.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-etag-webserver.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api etag webserver: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$ci = '' !== (string)getenv('CI');
$db = wsafeSetup();
$pdo = wsafePdo($db);
/** A check whose failure label carries what was seen. */
$checkWhy = static function ($label, $cond, $detail) use ($t) {
    return $t->check($cond ? $label : $label . ' -- ' . $detail, $cond);
};
$name = static function () use ($pdo) {
    return (string)$pdo->query('SELECT osName FROM os WHERE osID = 1')->fetchColumn();
};

/** A free local TCP port. */
$freePort = static function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (false === $probe) {
        throw new \RuntimeException('cannot reserve a local port: ' . $error);
    }
    $address = (string)stream_socket_get_name($probe, false);
    fclose($probe);

    return (int)substr((string)strrchr($address, ':'), 1);
};

/** The first executable of $names on PATH or in /usr/sbin, or ''. */
$findBinary = static function (array $names) {
    foreach ($names as $bin) {
        foreach (array_merge(explode(':', (string)getenv('PATH')), ['/usr/sbin', '/sbin']) as $dir) {
            if ('' !== $dir && is_file($dir . '/' . $bin) && is_executable($dir . '/' . $bin)) {
                return $dir . '/' . $bin;
            }
        }
    }

    return '';
};

/** One HTTP request. Returns status, lowercased headers, raw body. */
$http = static function ($method, $url, array $headers = [], $body = '') {
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", array_merge($headers, [
            'Accept-Encoding: gzip',
            'fog-api-token: ' . base64_encode('servertoken'),
            'fog-user-token: ' . base64_encode('usertoken'),
            'Authorization: Bearer ' . WSAFE_BEARER,
            'Content-Type: application/json',
            'Connection: close',
        ])) . "\r\n",
        'content' => $body,
        'timeout' => 15,
        'ignore_errors' => true,
        'follow_location' => 0,
        // HTTP/1.1, as a real client speaks: nginx compresses only 1.1 by
        // default (gzip_http_version), and PHP's wrapper sends 1.0.
        'protocol_version' => 1.1,
    ]]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    $out = [];
    // PHP 8.4 deprecates the magic variable for this function.
    $lines = function_exists('http_get_last_response_headers')
        ? (array)http_get_last_response_headers()
        : $http_response_header;
    foreach ($lines as $line) {
        if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int)$m[1];
            continue;
        }
        if (false !== strpos($line, ':')) {
            list($k, $v) = array_map('trim', explode(':', $line, 2));
            $out[strtolower($k)] = $v;
        }
    }

    return ['status' => $status, 'headers' => $out, 'body' => false === $response ? '' : $response];
};

/** Starts a process with its output in $log. */
$start = static function (array $argv, $log, ?array $env = null) {
    $proc = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new \RuntimeException('cannot start ' . $argv[0]);
    }

    return $proc;
};
$stop = static function ($proc) {
    if (is_resource($proc)) {
        // SIGKILL: proc_close() waits for the process, and php-cgi can miss a
        // SIGTERM that comes just before it waits for the next connection.
        proc_terminate($proc, 9);
        proc_close($proc);
    }
};
$removeTree = static function ($dir) {
    if ('' === $dir || !is_dir($dir)) {
        return;
    }
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
};

$cgi = problemCgiBinary();
$nginx = $findBinary(['nginx']);
$apache = $findBinary(['httpd', 'apache2']);
$apacheModules = '';
foreach (['/usr/lib64/httpd/modules', '/usr/lib/apache2/modules', '/usr/lib/httpd/modules'] as $dir) {
    if (is_file($dir . '/mod_proxy_fcgi.so')) {
        $apacheModules = $dir;
        break;
    }
}

/** Writes the server config for one leg; returns its argv. */
$configs = [
    'nginx' => static function ($dir, $port, $backend) use ($nginx) {
        foreach (['cb', 'fc', 'pt', 'uw', 'sc'] as $sub) {
            mkdir($dir . '/' . $sub);
        }
        $conf = strtr(<<<'CONF'
daemon off;
master_process off;
pid @DIR@/nginx.pid;
error_log @DIR@/error.log;
events {}
http {
    access_log off;
    client_body_temp_path @DIR@/cb;
    fastcgi_temp_path @DIR@/fc;
    proxy_temp_path @DIR@/pt;
    uwsgi_temp_path @DIR@/uw;
    scgi_temp_path @DIR@/sc;
    gzip on;
    gzip_min_length 1;
    gzip_types application/json application/problem+json;
    server {
        listen 127.0.0.1:@PORT@;
        location / {
            fastcgi_pass 127.0.0.1:@BACKEND@;
            fastcgi_param SCRIPT_FILENAME @SCRIPT@;
            fastcgi_param REQUEST_METHOD $request_method;
            fastcgi_param REQUEST_URI $request_uri;
            fastcgi_param QUERY_STRING $query_string;
            fastcgi_param CONTENT_TYPE $content_type;
            fastcgi_param CONTENT_LENGTH $content_length;
            fastcgi_param SERVER_PROTOCOL $server_protocol;
            fastcgi_param GATEWAY_INTERFACE CGI/1.1;
            fastcgi_param REMOTE_ADDR $remote_addr;
            fastcgi_param SERVER_NAME $server_name;
            fastcgi_param SERVER_PORT $server_port;
            fastcgi_param REDIRECT_STATUS 200;
            # v2 takes a credential over TLS only.
            fastcgi_param HTTPS on;
        }
    }
}
CONF
        , ['@DIR@' => $dir, '@PORT@' => $port, '@BACKEND@' => $backend, '@SCRIPT@' => __FILE__]);
        file_put_contents($dir . '/nginx.conf', $conf);

        return [$nginx, '-p', $dir, '-c', $dir . '/nginx.conf', '-e', $dir . '/error.log'];
    },
    'apache' => static function ($dir, $port, $backend) use ($apache, $apacheModules) {
        // Only the modules this needs. A module built into the binary (e.g.
        // mod_unixd on Debian) has no .so file and is skipped.
        $load = '';
        foreach (['mpm_event', 'unixd', 'authz_core', 'setenvif', 'filter', 'deflate', 'proxy', 'proxy_fcgi'] as $mod) {
            if (is_file($apacheModules . '/mod_' . $mod . '.so')) {
                $load .= 'LoadModule ' . $mod . '_module ' . $apacheModules . '/mod_' . $mod . ".so\n";
            }
        }
        $conf = strtr(<<<'CONF'
ServerRoot "@DIR@"
@LOAD@
Listen 127.0.0.1:@PORT@
ServerName localhost
PidFile "@DIR@/httpd.pid"
DefaultRuntimeDir "@DIR@"
ErrorLog "@DIR@/error.log"
ProxyPass "/fog/" "fcgi://127.0.0.1:@BACKEND@/"
ProxyFCGIBackendType GENERIC
ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "@SCRIPT@"
ProxyFCGISetEnvIf "true" REDIRECT_STATUS "200"
ProxyFCGISetEnvIf "true" HTTPS "on"
# Apache does not pass Authorization on by itself. FOG's vhost does.
SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1
AddOutputFilterByType DEFLATE application/json application/problem+json
CONF
        , ['@DIR@' => $dir, '@LOAD@' => $load, '@PORT@' => $port, '@BACKEND@' => $backend, '@SCRIPT@' => __FILE__]);
        file_put_contents($dir . '/httpd.conf', $conf);

        // -X: one process in the foreground, so terminating it stops it.
        return [$apache, '-X', '-f', $dir . '/httpd.conf'];
    },
];

$have = [
    'nginx' => '' !== $nginx,
    'apache' => '' !== $apache && '' !== $apacheModules,
];
$t->check('php-cgi is installed', '' !== $cgi);

foreach ($configs as $server => $configure) {
    if (!$have[$server] || '' === $cgi) {
        if ($ci) {
            $t->check("$server is installed (CI must run this leg)", false);
        } else {
            echo "SKIP $server leg: not installed\n";
        }
        continue;
    }
    $dir = '';
    $backend = null;
    $front = null;
    try {
        $env = wsafeEnv($db, ['SNAP_CHILD' => '1', 'PATH' => (string)(getenv('PATH') ?: '/usr/bin:/bin')]);
        // Another test can take a port between $freePort() and the bind. The
        // server then stops, so both start again on new ports.
        for ($try = 1; $try <= 5; $try++) {
            $stop($front);
            $stop($backend);
            $removeTree($dir);
            // A short private directory; tempnam() gives a unique name.
            $dir = (string)tempnam(sys_get_temp_dir(), 'fog-etag-' . $server . '-');
            unlink($dir);
            mkdir($dir, 0700);
            $backendPort = $freePort();
            $port = $freePort();
            $backend = $start(
                [$cgi, '-b', '127.0.0.1:' . $backendPort, '-d', 'error_log=' . $dir . '/php.log', '-d', 'log_errors=1', '-d', 'display_errors=0'],
                $dir . '/php-cgi.out',
                $env
            );
            $front = $start($configure($dir, $port, $backendPort), $dir . '/server.out');
            $url = 'http://127.0.0.1:' . $port . '/fog/os/1';
            $r = ['status' => 0];
            $running = true;
            // Not 200 yet: a server still starts, or the port belongs to another test.
            for ($i = 0; $i < 100 && $running && 200 !== $r['status']; $i++) {
                usleep(100000);
                $r = $http('GET', $url);
                $running = proc_get_status($front)['running'] && proc_get_status($backend)['running'];
            }
            if ($running) {
                break;
            }
        }
        $why = static function () use ($dir) {
            $text = '';
            foreach (['error.log', 'server.out', 'php-cgi.out', 'php.log'] as $f) {
                $text .= is_file($dir . '/' . $f) ? "\n[$f] " . substr((string)file_get_contents($dir . '/' . $f), -1500) : '';
            }

            return $text;
        };

        $tag = (string)($r['headers']['etag'] ?? '');
        $checkWhy("$server: GET answers 200", 200 === $r['status'], 'status ' . $r['status'] . $why());
        $checkWhy("$server: the answer is gzipped", 'gzip' === ($r['headers']['content-encoding'] ?? ''), json_encode($r['headers']));
        $altered = 'nginx' === $server
            ? 1 === preg_match('#^W/"[0-9a-f]{32}"$#', $tag)
            : 1 === preg_match('#^"[0-9a-f]{32}-gzip"$#', $tag);
        $t->check("$server: the server altered the ETag ($tag)", $altered);

        $r = $http('PATCH', $url, ['If-Match: ' . $tag], '{"name":"via-' . $server . '"}');
        $checkWhy("$server: PATCH with that ETag in If-Match answers 200", 200 === $r['status'] && 'via-' . $server === $name(), 'status ' . $r['status']);

        $r = $http('PATCH', $url, ['If-Match: ' . $tag], '{"name":"stale-' . $server . '"}');
        $checkWhy("$server: PATCH with the now stale ETag answers 412 and changes nothing", 412 === $r['status'] && 'via-' . $server === $name(), 'status ' . $r['status']);

        $current = (string)$http('GET', $url)['headers']['etag'];
        $r = $http('GET', $url, ['If-None-Match: ' . $current]);
        $checkWhy("$server: GET with the current ETag in If-None-Match answers 304", 304 === $r['status'], 'status ' . $r['status']);

        // v2 compares strongly. The body has the tag that no server alters.
        $v2 = 'http://127.0.0.1:' . $port . '/fog/api/v2/operating-systems/1';
        $r = $http('GET', $v2);
        $field = (string)(json_decode((string)gzdecode($r['body']), true)['etag'] ?? '');
        $header = (string)($r['headers']['etag'] ?? '');
        $checkWhy("$server: the v2 body has the unaltered tag", 1 === preg_match('#^"[0-9a-f]{32}"$#', $field) && $field !== $header, "$field and $header, status " . $r['status'] . ' ' . substr((string)@gzdecode($r['body']) ?: $r['body'], 0, 600));
        $r = $http('PATCH', $v2, ['If-Match: ' . $header], '{"name":"weak-' . $server . '"}');
        $checkWhy("$server: v2 refuses the altered header with 412", 412 === $r['status'] && 'via-' . $server === $name(), 'status ' . $r['status']);
        $r = $http('PATCH', $v2, ['If-Match: ' . $field], '{"name":"v2-' . $server . '"}');
        $checkWhy("$server: v2 takes the etag field", 200 === $r['status'] && 'v2-' . $server === $name(), 'status ' . $r['status']);
    } finally {
        $stop($front);
        $stop($backend);
        $removeTree($dir);
    }
}

$t->finish();
