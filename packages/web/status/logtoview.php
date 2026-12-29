<?php
/**
 * Logtoview handles reading files
 *
 * PHP version 7.4+
 *
 * @category Logtoview
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Base\FOGPage;
use FOG\Items\StorageNode;
use FOG\Util\FOGLogPaths;

/**
 * Logtoview handles reading files
 *
 * @category Logtoview
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
require_once '../commons/base.inc.php';
ignore_user_abort(true);
set_time_limit(0);
header('Content-Type: text/event-stream');
header('Connection: close');
// The server that manages this node signs the request of its Log Viewer
// (#4283). It tested the user and the node, and this node has no session of
// that user. A node's own key does not open the logs of its main server.
$signed = FOGCore::validNodeSignature(true);
if (!$signed) {
    FOGCore::checkAuthAndCSRF();
    // The Log Viewer is the page that asks, so its view permission. 'list',
    // because any other sub needs edit on a POST.
    Authorization::requirePagePermission('logviewer', 'list');
}
if (!(isset($_POST['ip'])
    && is_string($_POST['ip']))
) {
    echo json_encode(_('Invalid IP'));
    exit;
}
if (!(isset($_POST['file'])
    && is_string($_POST['file']))
) {
    echo json_encode(_('Invalid File'));
    exit;
}
$file = '';
$lines = '';
/**
 * Re-labels FOG's own service-log timestamps into the viewer's display zone.
 *
 * FOG's service logs (Scheduler, Multicast, Image Replicator, ...) stamp
 * every line via Service_Log_message(), which has no signed-in viewer to
 * convert for and so always writes in the storage zone -- UTC once the
 * storage boundary is crossed. This re-parses that exact stamp in the same
 * zone it was written, then shows it in the requesting viewer's own display
 * zone, same as every other date in the UI. A line that doesn't match
 * (Apache, nginx, syslog, ...) is left untouched -- their own software chose
 * whatever zone they carry, and this cannot know it.
 *
 * @param string $output raw log text, possibly spanning many lines.
 *
 * @return string
 */
function convertServiceLogTimestamps($output)
{
    return preg_replace_callback(
        '/^\[(\d{2}-\d{2}-\d{2} \d{1,2}:\d{2}:\d{2} [ap]m)\]/m',
        function ($matches) {
            $stamp = \DateTime::createFromFormat(
                'm-d-y g:i:s a',
                $matches[1],
                FOGCore::storageTimeZone()
            );
            if (!$stamp) {
                return $matches[0];
            }
            $stamp->setTimezone(FOGCore::displayTimeZone());
            return '['.$stamp->format(FOGCore::displayFormat('datetime')).']';
        },
        $output
    );
}
/**
 * Returns vals.
 *
 * @param int         $reverse     Log reverse or forward.
 * @param HookManager $HookManager Hook manager item.
 * @param int         $lines       Lines to show.
 * @param string      $file        File to return.
 *
 * @return string
 */
function vals($reverse, $HookManager, $lines, $file)
{
    ini_set("auto_detect_line_endings", true);
    $folder = sprintf(
        '/%s/',
        trim(
            trim(
                dirname($file)
            ),
            '/'
        )
    );
    $pattern = sprintf(
        '#^%s$#',
        $folder
    );
    // The reader's view of FOGLogPaths: separator-terminated and wildcard
    // free, because the pattern above is anchored -- so a subdirectory is NOT
    // covered by its parent being listed, and each has to appear in its own
    // right. This shares source data with the enumeration sites but not the
    // matching: theirs compiles the requested path as an unanchored regex,
    // and this is an authorization list.
    //
    // A plugin shipping a log outside these should add its folder through the
    // LOG_FOLDERS hook below rather than by editing FOGLogPaths.
    $folders = FOGLogPaths::readable();
    $HookManager->processEvent(
        'LOG_FOLDERS',
        ['folders' => &$folders]
    );
    if (!preg_grep($pattern, $folders)) {
        return _('Invalid Folder');
    }
    $file = trim(basename($file));
    $path = sprintf('%s%s', $folder, $file);
    $path = trim($path);
    if (($fh = fopen($path, 'rb')) === false) {
        return _('Unable to open file for reading');
    }
    $buffer = 4096;
    fseek($fh, -1, SEEK_END);
    if (fread($fh, 1) != "\n") {
        $lines -= 1;
    }
    $output = '';
    $chunk = '';
    while (ftell($fh) > 0 && $lines >= 0) {
        $seek = min(ftell($fh), $buffer);
        fseek($fh, -$seek, SEEK_CUR);
        $output = ($chunk = fread($fh, $seek)).$output;
        fseek($fh, -mb_strlen($chunk, '8bit'), SEEK_CUR);
        $lines -= substr_count($chunk, "\n");
    }
    while ($lines++ < 0) {
        $output = substr(
            $output,
            strpos(
                $output,
                "\n"
            )
            + 1
        );
    }
    fclose($fh);
    $output = convertServiceLogTimestamps($output);
    if ($reverse) {
        $output = implode(
            "\n",
            array_reverse(
                explode(
                    "\n",
                    $output
                )
            )
        );
    }
    return trim(htmlspecialchars($output));
}

if (!(isset($_POST['ip'])
    && is_string($_POST['ip']))
) {
    echo _('Invalid IP');
    exit;
}
$ip = filter_input(INPUT_POST, 'ip');
if (!(isset($_POST['file'])
    && is_string($_POST['file']))
) {
    echo _('Invalid File');
    exit;
}
$file = filter_input(INPUT_POST, 'file');
if (!(isset($_POST['lines'])
    && is_numeric($_POST['lines']))
) {
    $lines = 20;
} else {
    $lines = filter_input(INPUT_POST, 'lines');
}
if (!(isset($_POST['reverse'])
    && is_numeric($_POST['reverse']))
) {
    $reverse = 0;
} else {
    $reverse = filter_input(INPUT_POST, 'reverse');
}
$file = sprintf(
    '%s%s%s',
    dirname($file),
    DS,
    basename($file)
);
$address = trim((string)base64_decode($ip));
$ip = FOGCore::resolveHostname($address);
$ip = trim($ip);
if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
    return print json_encode(_('IP Passed is incorrect'));
}
// This server sends the request on, so only to a storage node that the user
// may see (GHSA-84gg-3hfm-x6c5). SERVER_ADDR is this server: a node that gets
// the request from the main server can have no row that matches it.
// A signed request is always for this server, so it is never sent on.
// This server can have more addresses, and its name can give a loopback one. Only
// the address of a node row that the user sees counts then.
$here = $signed
    || $ip === filter_input(INPUT_SERVER, 'SERVER_ADDR')
    || (FOGCore::isOwnAddress($ip) && true === StorageNode::visibleAt($address));
$visible = $signed ? true : StorageNode::visibleAt($here ? $ip : $address, $here);
if (false === $visible || (null === $visible && !$here)) {
    http_response_code(403);
    echo json_encode(_('Host not allowed'));
    exit;
}
// Which storage node am I? Compare against SERVER_ADDR (the socket this
// request actually landed on), not the client's Host header -- Host is
// whatever name/alias the browser typed (a hostname behind OIDC, a load
// balancer, an /etc/hosts alias), and almost never equals this node's own
// IP as a substring. That mismatch always fell through to the "remote
// node" branch below, which self-proxies over HTTP with no session --
// so even the master's own logs went through an unauthenticated request
// to itself and got rejected. SERVER_ADDR is set by the web server from
// the actual connection, independent of how the client addressed us.
if ($here) {
    $str = vals(
        $reverse,
        $HookManager,
        $lines,
        $file
    );
    echo json_encode($str);
    exit;
}
// This server, reached by an address that it does not know as its own. Sent on,
// the request would come back here without end.
if (isset($_POST['forwarded'])) {
    echo json_encode(_('The storage node did not send this log'));
    exit;
}
// The address as the node row has it, and not $ip: the request is signed only
// when the host of the URL is the stored one (#3303). visibleAt() found it.
$url = '';
foreach (StorageNode::visibleRows(['ip', 'webroot']) as $node) {
    if (0 === strcasecmp(FOGCore::canonicalIP($node['ip']), FOGCore::canonicalIP($address))) {
        $url = FOGPage::nodeUrl($node['ip'], $node['webroot'], 'status/logtoview.php');
        break;
    }
}
$process = [
    'ip' => base64_encode($ip),
    'file' => $file,
    'lines' => $lines,
    'reverse' => $reverse,
    'forwarded' => 1
];
$response = $FOGURLRequests->process(
    $url,
    'POST',
    $process,
    false,
    false,
    false,
    false,
    10
);
$answer = (string)array_shift($response);
// A log is a JSON text. A node that is off, or that refuses, sends something else.
if (is_string(json_decode($answer))) {
    echo $answer;
    exit;
}
// Without a key the request has no signature, so the node refuses it.
echo json_encode(
    '' === FOGCore::nodeSigningKeyFor((string)parse_url($url, PHP_URL_HOST))
    ? _('This storage node has no node key. Set one on the page of the storage node.')
    : _('The storage node did not send this log')
);
