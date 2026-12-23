<?php
/**
 * Runs the OpenAPI document against a live server and reports every
 * operation whose real answer differs from what the document says.
 *
 * WHY: system/openapi is generated per request, but only part of it comes
 * from the router, so a route can answer 200 where the document says 201 and
 * nothing notices (#2226, #2227). GH-1953 was a one-time manual audit. This
 * is that audit as a tool. It speaks HTTP only and boots no part of FOG.
 *
 * Usage:
 *   FOG_API_TOKEN=... FOG_USER_TOKEN=... \
 *     php bin/openapi-conformance.php --url https://lab.example/fog [options]
 *
 *   --url <base>      The web root of the server, for example
 *                     https://host/fog. Required. The document is read from
 *                     <base>/system/openapi.
 *   --writes          Also run the create, read, update, delete flow, see below.
 *   --json <file>     Write the report as JSON (same records, plus status and
 *                     problem lists). Tokens are never written.
 *   --only <text>     Only operations whose "METHOD path" contains the text,
 *                     case-insensitive, for example --only "GET /host".
 *   --cafile <path>   Trust this CA bundle for the server certificate.
 *   --insecure        Do not verify the server certificate (lab only).
 *   --timeout <s>     Per request timeout in seconds. Default 30.
 *   --session-file <path>
 *                     Sign in with a FOG session instead of tokens. The file
 *                     holds the session id, as fog_lab_oidc_session.sh writes
 *                     it. Sent as the cookie PHPSESSID on every request; the
 *                     CSRF token is read once from the management page's
 *                     csrf-token meta and sent as X-CSRF-Token on non-GET.
 *                     No token headers are sent. Mutually exclusive with the
 *                     env tokens (unset them). Exit 2 when the page redirects
 *                     to sign in or the API does not accept the session.
 *                     Neither value is ever printed.
 *   A --url with user:pass@ is refused (exit 2, the URL is not echoed).
 *
 * Credentials come from the environment, or from --session-file. Each value is the
 * base64 form the FOG UI displays (RouteAuth::_testToken() and RouteAuth::_testAuth()
 * base64_decode the header), and each is sent verbatim in the headers
 * fog-api-token and fog-user-token. The tool never prints, logs or reports
 * them. The document itself needs a login, so rejected credentials stop the
 * run at the document fetch with its status. Then it checks them with
 * GET /whoami and stops if the server rejects them, because a 401 or 403 is
 * documented on every operation and would otherwise read as OK.
 *
 * What runs:
 *   - GET with no path parameter: called.
 *   - GET /{class}/{id}: called with the id of the first row of /{class}
 *     (SKIPPED, "no rows", when the list is empty), then again with id
 *     2147483646, which must answer the 404 the document lists.
 *   - POST create and PUT update, when the document lists a 400 for "not a
 *     JSON object": sent the body [] . Route::create() and Route::edit()
 *     read the body before they apply a field, so nothing is written.
 *   - With --writes, per class that has POST /class and GET and DELETE
 *     /class/{id}: POST a body built from the required properties of the
 *     request schema (strings oacheck-<random>, integers 0 or the minimum,
 *     enums their first value, a foreign key the first row of its class),
 *     GET it, PUT its name or description, DELETE it. The DELETE runs even
 *     when a step fails. Anything it could not delete is printed as
 *     LEFTOVER and makes the exit status 1.
 *   - Everything else is SKIPPED with a reason. Nothing is omitted.
 *
 * Never sent, with or without --writes (SKIPPED): every tasking operation
 * (a /task, /cancel, /current or /active segment), join, plugin install and
 * remove, system writes, uploads (createwithfile, uploadsnapinfiles), schema
 * routes, the multicast session pin, anything whose summary says bulk,
 * delete-all, purge or flush, the SQL export stream, agent protocol writes,
 * and create on storagenode, storagegroup, user, role, usergroup, apitoken,
 * bootpin and the tasking, daemon-driven and host-acting classes named in
 * OAC_SKIP_CREATE_CLASSES (bin/lib/openapi-conformance-lib.php).
 *
 * Checks on each answer: the status is a documented code (or default);
 * a 2xx with a JSON schema carries valid JSON with every required key, no key
 * the schema does not name (unless additionalProperties allows it), and the
 * right JSON type for each top-level value (nullable, oneOf and anyOf
 * honored); a list envelope (data array plus recordsTotal) has its first row
 * held to the row schema the same way; an error with a JSON schema carries
 * the key the schema names; a documented 202 or 204 has no body. Shallow:
 * the top level and the first list row, nothing deeper.
 *
 * Output: one line per operation, "OK|MISMATCH|SKIPPED  METHOD path  detail",
 * then "summary: N OK, N MISMATCH, N SKIPPED (N total)", then any LEFTOVER
 * line. A probe is its own line, and so is the GET of a created row.
 *
 * Exit status: 0 no MISMATCH and nothing left behind; 1 a MISMATCH or a
 * LEFTOVER; 2 bad arguments, no tokens, no document, or rejected tokens.
 *
 * The checking logic is in bin/lib/openapi-conformance-lib.php, with the
 * HTTP transport injected, and is tested offline by
 * tests/openapi-conformance-checker.test.php.
 *
 * PHP version 7.4+
 *
 * @category Tools
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require __DIR__ . '/lib/openapi-conformance-lib.php';

$opts = getopt('', ['url:', 'writes', 'json:', 'only:', 'cafile:', 'insecure', 'timeout:', 'session-file:', 'help']);
if (false === $opts || isset($opts['help']) || empty($opts['url']) || !is_string($opts['url'])) {
    fwrite(STDERR, "usage: php bin/openapi-conformance.php --url https://host/fog [--writes] [--json file]\n"
        . "       [--only text] [--cafile path | --insecure] [--timeout s]\n"
        . "       [--session-file path]\n"
        . "       with FOG_API_TOKEN and FOG_USER_TOKEN in the environment, or --session-file\n");
    exit(2);
}
if (!function_exists('curl_init')) {
    fwrite(STDERR, "the curl extension is required\n");
    exit(2);
}
$urlProblem = oac_url_problem($opts['url']);
if (null !== $urlProblem) {
    fwrite(STDERR, $urlProblem . "\n");
    exit(2);
}

$apiToken = (string)getenv('FOG_API_TOKEN');
$userToken = (string)getenv('FOG_USER_TOKEN');
$sessionFile = isset($opts['session-file']) && is_string($opts['session-file']) ? $opts['session-file'] : '';
$sessionId = '';
if ('' !== $sessionFile) {
    if ('' !== $apiToken || '' !== $userToken) {
        fwrite(STDERR, "--session-file and FOG_API_TOKEN / FOG_USER_TOKEN are mutually exclusive; unset the variables\n");
        exit(2);
    }
    $sessionId = is_readable($sessionFile) ? trim((string)file_get_contents($sessionFile)) : '';
    if (!oac_session_id_ok($sessionId)) {
        fwrite(STDERR, "the session file is unreadable or does not hold a session id\n");
        exit(2);
    }
} elseif ('' === $apiToken || '' === $userToken) {
    fwrite(STDERR, "FOG_API_TOKEN and FOG_USER_TOKEN must both be set in the environment (or give --session-file)\n");
    exit(2);
}

$base = rtrim($opts['url'], '/');
$timeout = isset($opts['timeout']) ? max(1, (int)$opts['timeout']) : 30;
$cafile = isset($opts['cafile']) && is_string($opts['cafile']) ? $opts['cafile'] : '';
$insecure = isset($opts['insecure']);

// The HTTP transport. It never follows a redirect: a redirect is an answer
// the document should have described, not something to read through.
$transport = static function ($method, $url, array $headers, $body) use ($timeout, $cafile, $insecure) {
    $ch = curl_init($url);
    // A caller that names its own Accept (the session page fetch) keeps it.
    $own = array_filter($headers, static function ($h) {
        return 0 === stripos($h, 'Accept:');
    });
    $lines = $own ? $headers : array_merge(['Accept: application/json'], $headers);
    if (null !== $body) {
        $lines[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
    ]);
    if ($insecure) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    } elseif ('' !== $cafile) {
        curl_setopt($ch, CURLOPT_CAINFO, $cafile);
    }
    $out = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = false === $out ? curl_error($ch) : null;
    curl_close($ch);
    return ['status' => $status, 'body' => false === $out ? '' : (string)$out, 'error' => $err];
};

if ('' !== $sessionId) {
    // Session mode: cookie on every request, the CSRF header on non-GET,
    // no token headers. The setup is its own preflight.
    $setup = oac_session_setup($transport, $base, $sessionId);
    if (null === $setup['send']) {
        fwrite(STDERR, 'stopped: ' . $setup['error'] . "\n");
        exit(2);
    }
    $send = $setup['send'];
} else {
    $send = oac_make_send(
        $transport,
        $base,
        oac_auth_headers($apiToken, $userToken),
        [$apiToken, $userToken]
    );
}

$r = $send('GET', '/system/openapi', null);
$doc = 200 === $r['status'] ? json_decode($r['body'], true) : null;
if (!is_array($doc) || !isset($doc['paths'])) {
    fwrite(STDERR, 'could not read the OpenAPI document from ' . $base . '/system/openapi (status '
        . $r['status'] . ('' !== (string)$r['error'] ? ': ' . $r['error'] : '') . ")\n"
        // The document needs a login, so 401 here means the credentials.
        . (401 === (int)$r['status'] ? "the server rejected the credentials\n" : ''));
    exit(2);
}

$bad = '' === $sessionId ? oac_preflight($doc, $send) : null;
if (null !== $bad) {
    fwrite(STDERR, "stopped: $bad\n");
    exit(2);
}

$result = oac_run($doc, $send, [
    'writes' => isset($opts['writes']),
    'only' => isset($opts['only']) && is_string($opts['only']) ? $opts['only'] : '',
]);
echo oac_report($result);

if (isset($opts['json']) && is_string($opts['json'])) {
    $json = json_encode(
        [
            'url' => $base,
            'writes' => isset($opts['writes']),
            'records' => $result['records'],
            'left' => $result['left'],
            'summary' => oac_summary($result['records']),
        ],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if (false === $json || false === file_put_contents($opts['json'], $json . "\n")) {
        fwrite(STDERR, 'could not write ' . $opts['json'] . "\n");
        exit(2);
    }
}
exit(oac_exit_code($result));
