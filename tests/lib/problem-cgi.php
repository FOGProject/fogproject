<?php
/**
 * Shared helpers for the tests of the API error envelope (ADR 0049).
 *
 * Route::sendResponse() ends the request: breakHead() sets the status, echoes
 * the body and calls exit. A test that wants to see the REAL status, header
 * and body has to let that happen in a child process. This runs one case in a
 * php-cgi child and hands back the status, the headers, the body and what the
 * child wrote to its PHP error log.
 *
 * DB-free: the child uses FogTestHarness::fakeDb(). Every temporary file is
 * made with tempnam(), so parallel runs do not collide.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

/**
 * The php-cgi binary, or '' when there is none.
 *
 * @return string
 */
function problemCgiBinary()
{
    return trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
}

/**
 * Runs one case of a test file in a php-cgi child.
 *
 * @param string $script The test file, which must run the case when it is
 *                       given `?case=<name>` in the query string.
 * @param string $case   The case name.
 * @param array  $env    More CGI environment: REQUEST_METHOD, HTTP_ACCEPT,
 *                       and so on. `PROBE_STRICT` => '1' is read by the child.
 * @param string $body   The raw request body.
 *
 * @return array status (int), headers (lowercased name => value), body,
 *               log (the child's error_log text), raw.
 */
function problemCgi($script, $case, array $env = [], $body = '')
{
    $log = tempnam(sys_get_temp_dir(), 'fog-problem-log-');
    $env += [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => $script,
        'REQUEST_METHOD' => 'GET',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'REQUEST_URI' => '/fog/api-probe',
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'pcgi-err-');
    $proc = proc_open(
        [problemCgiBinary(), '-q', '-d', 'error_log=' . $log, '-d', 'log_errors=1', '-d', 'display_errors=0'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($log);
        @unlink($errFile);
        return ['status' => 0, 'headers' => [], 'body' => '', 'log' => '', 'raw' => 'SPAWN FAILED'];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $logText = (string)@file_get_contents($log);
    @unlink($log);

    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $headers = [];
    $status = 200;
    foreach (preg_split("/\r?\n/", (string)$parts[0]) as $line) {
        if (false === strpos($line, ':')) {
            continue;
        }
        list($name, $value) = array_map('trim', explode(':', $line, 2));
        $headers[strtolower($name)] = $value;
        if ('status' === strtolower($name)) {
            $status = (int)$value;
        }
    }

    return [
        'status' => $status,
        'headers' => $headers,
        'body' => (string)($parts[1] ?? ''),
        'log' => $logText,
        'raw' => $out . $err
    ];
}

/**
 * The words a body must never carry (ADR 0049 rule 5).
 *
 * @return array
 */
function problemLeakMarkers()
{
    return [
        'SELECT', 'INSERT', 'SQLSTATE', '/var/www', '/opt/fog', '.php',
        '#0 ', 'Stack trace'
    ];
}

/**
 * The markers a text carries.
 *
 * @param string $text The text to search.
 *
 * @return array
 */
function problemLeaks($text)
{
    $found = [];
    foreach (problemLeakMarkers() as $marker) {
        if (false !== strpos($text, $marker)) {
            $found[] = $marker;
        }
    }

    return $found;
}
