<?php
/**
 * The signed transport of a storage node's reports to the main server.
 *
 * PHP version 7.4+
 *
 * @category NodeReportClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGCore;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;

/**
 * Posts a list of operations, signed with the node's own key, to
 * service/nodereport.php on the main server (FOG\Net\NodeReportEndpoint;
 * ADR 0059, ADR 0062).
 *
 * The transport is the one BootFileMirror uses: https only, the main server's
 * key pinned, no redirect. ApiArchiveWrites and every node-side database
 * writer (#2988) send through this class.
 *
 * The main server unreachable, no pin, no key: send() returns null and the
 * log gets one line an hour for each distinct line. lastCode() is the HTTP
 * code of the last answer (0 when none came, or nothing was sent).
 *
 * @category NodeReportClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeReportClient
{
    /**
     * The seconds between two log lines about an unreachable main server.
     *
     * @var int
     */
    const LOG_EVERY = 3600;
    /**
     * The most characters of the main server's error text in a log line.
     *
     * @var int
     */
    const MAX_ERROR = 200;
    /**
     * The node records of this machine.
     *
     * @var int[]
     */
    private $_nodeIDs;
    /**
     * The seams, each with its production default (see _io()).
     *
     * @var array
     */
    private $_io;
    /**
     * The HTTP code of the last answer.
     *
     * @var int
     */
    private $_code = 0;
    /**
     * When the log last got each line about the main server, by the text of
     * the line.
     *
     * @var int[]
     */
    private static $_lastLog = [];

    /**
     * Makes the client of one machine.
     *
     * @param int[] $nodeIDs The node records of this machine.
     * @param array $io      Seams for a test: post, url, pin, keyFile, now,
     *                       nonce, log.
     */
    public function __construct(array $nodeIDs, array $io = [])
    {
        $this->_nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        $this->_io = $io + self::_io();
    }

    /**
     * The production seams.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            'keyFile' => function (): string {
                return NodeIdentity::keyFile();
            },
            'url' => function (): string {
                return ContentToken::serviceUrl(
                    'https',
                    trim((string)FOGCore::getSetting('FOG_WEB_HOST')),
                    (string)FOGCore::getSetting('FOG_WEB_ROOT'),
                    'service/nodereport.php'
                );
            },
            'pin' => function (): string {
                return BootFileMirror::masterPin((string)FOGCore::getSetting('FOG_WEB_HOST'));
            },
            'now' => function (): int {
                return time();
            },
            'nonce' => function (): string {
                return NodeIdentity::newNonce();
            },
            'log' => function (string $line): void {
                FOGService::outall(' * ' . $line);
            },
            // [HTTP code, body]; code 0 when the request did not complete.
            'post' => function (string $url, array $headers, string $body, string $pin): array {
                return self::post($url, $headers, $body, $pin, 120);
            },
        ];
    }

    /**
     * The shared transport: one signed POST, https only, the key pinned.
     * NodeRegisterClient uses it with its own timeout.
     *
     * @param string   $url     The URL.
     * @param string[] $headers The header lines.
     * @param string   $body    The body.
     * @param string   $pin     The pin of the main server.
     * @param int      $timeout The seconds to wait.
     *
     * @return array [HTTP code, body]; code 0 when the request did not complete
     */
    public static function post(string $url, array $headers, string $body, string $pin, int $timeout): array
    {
        $ch = curl_init($url);
        if (false === $ch) {
            return [0, ''];
        }
        // The left side wins the union: curlOptions() streams to a file, and
        // this reads the answer.
        curl_setopt_array(
            $ch,
            [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
            ] + BootFileMirror::curlOptions($pin, 0)
        );
        $answer = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [false === $answer ? 0 : $code, false === $answer ? '' : (string)$answer];
    }

    /**
     * The node records of this machine.
     *
     * @return int[]
     */
    public function nodeIDs(): array
    {
        return $this->_nodeIDs;
    }

    /**
     * The HTTP code of the last answer; 0 when none came.
     *
     * @return int
     */
    public function lastCode(): int
    {
        return $this->_code;
    }

    /**
     * Logs a line about the main server, at most once an hour for each
     * distinct line.
     *
     * @param string $line What happened.
     *
     * @return void
     */
    public function note(string $line): void
    {
        $now = (int)$this->_io['now']();
        if (isset(self::$_lastLog[$line]) && $now - self::$_lastLog[$line] < self::LOG_EVERY) {
            return;
        }
        self::$_lastLog[$line] = $now;
        $this->_io['log']($line);
    }

    /**
     * Sends operations and reads the answer.
     *
     * @param array      $ops The operations.
     * @param callable[] $ok  Callbacks by operation index; each runs when
     *                        the main server answers ok for its operation.
     *
     * @return array|null One result per operation, or null when the main
     *                    server did not take the report
     */
    public function send(array $ops, array $ok = []): ?array
    {
        $this->_code = 0;
        if (count($ops) < 1) {
            return [];
        }
        $file = (string)$this->_io['keyFile']();
        $pem = NodeIdentity::publicKeyOf($file);
        if (null === $pem) {
            $this->note(_('The node report is not sent: this node has no report key'));
            return null;
        }
        $url = (string)$this->_io['url']();
        $pin = (string)$this->_io['pin']();
        if ('' === $url || '' === $pin) {
            $this->note(_('The node report is not sent: no pin for the main server'));
            return null;
        }
        // No ids named: the main server acts for every record the key is
        // bound to (NodeReportEndpoint::handle()).
        $doc = ['ops' => $ops];
        if (count($this->_nodeIDs) > 0) {
            $doc = ['nodeIDs' => $this->_nodeIDs] + $doc;
        }
        $body = (string)json_encode(
            $doc,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $path = (string)parse_url($url, PHP_URL_PATH);
        $time = (int)$this->_io['now']();
        $nonce = (string)$this->_io['nonce']();
        $sig = NodeIdentity::sign($file, $path, $time, $nonce, $body);
        if (null === $sig) {
            $this->note(_('The node report is not sent: the report cannot be signed'));
            return null;
        }
        $answer = $this->_io['post'](
            $url,
            [
                'Content-Type: application/json',
                'X-FOG-Node-Key: ' . NodeIdentity::fingerprint($pem),
                'X-FOG-Node-Time: ' . $time,
                'X-FOG-Node-Nonce: ' . $nonce,
                'X-FOG-Node-Sig: ' . $sig,
            ],
            $body,
            $pin
        );
        $this->_code = (int)$answer[0];
        $reply = json_decode((string)$answer[1], true);
        if (200 !== (int)$answer[0] || !is_array($reply) || !is_array($reply['results'] ?? null)
            || count($reply['results']) !== count($ops)
        ) {
            $this->note(
                sprintf(
                    _('The main server did not take the node report (HTTP %d)'),
                    (int)$answer[0]
                )
            );
            return null;
        }
        foreach ($reply['results'] as $i => $result) {
            if (!empty($result['ok'])) {
                if (isset($ok[$i])) {
                    $ok[$i]();
                }
            } else {
                // One short line: the text and the index come from the main
                // server, and must not forge or fill the log of the node.
                $error = $result['error'] ?? '';
                $this->note(
                    sprintf(
                        _('The main server refused a %1$s result: %2$s'),
                        (string)($ops[$i]['op'] ?? ''),
                        is_string($error)
                            ? substr((string)preg_replace('/[^\x20-\x7e]+/', ' ', $error), 0, self::MAX_ERROR)
                            : ''
                    )
                );
            }
        }
        return $reply['results'];
    }
}
