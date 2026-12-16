<?php
/**
 * A storage node asks the main server to register it, or to change its record.
 *
 * PHP version 7.4+
 *
 * @category NodeRegisterClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGCore;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeRegisterEndpoint;

/**
 * The client of service/noderegister.php (#2987, ADR 0060).
 *
 * A storage node has no right to write `nfsGroupMembers`. The installer's
 * maintenance script (create_update_node.php) calls this on a node for
 * newNode, nodePass and nodeIp. The transport is the one ApiArchiveWrites
 * uses: https only, the main server's key pinned, no redirect.
 *
 * newNode and nodePass are proved with an HMAC keyed with the storage
 * password, the node's own database password. nodeIp is signed with the
 * node's report key, and a node with no key cannot send it.
 *
 * The answer of call() is [int status, string reason]: 200 and '' when the
 * main server did it. Any other status is a failure, and the reason is one
 * plain line. A 404 from the main server returns null: that main server is
 * older than this node and has no endpoint. The caller then writes the
 * database directly, for one release (#2987). Any other refusal never
 * returns null.
 *
 * @category NodeRegisterClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeRegisterClient
{
    /**
     * The status of a call that never reached an answer.
     *
     * @var int
     */
    const UNREACHED = 502;

    /**
     * Does this install connect as a storage node, and so talk to the main
     * server through this client?
     *
     * @return bool
     */
    public static function applies(): bool
    {
        return FOGService::onStorageNodeInstall();
    }

    /**
     * The production seams.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            // The node's own database password is the storage password.
            'secret' => function (): string {
                return defined('DATABASE_PASSWORD') ? (string)DATABASE_PASSWORD : '';
            },
            'keyFile' => function (): string {
                return NodeIdentity::keyFile();
            },
            'url' => function (): string {
                return ContentToken::serviceUrl(
                    'https',
                    trim((string)FOGCore::getSetting('FOG_WEB_HOST')),
                    (string)FOGCore::getSetting('FOG_WEB_ROOT'),
                    'service/noderegister.php'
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
            // [HTTP code, body]; code 0 when the request did not complete.
            'post' => function (string $url, array $headers, string $body, string $pin): array {
                $ch = curl_init($url);
                if (false === $ch) {
                    return [0, ''];
                }
                // The left side wins the union: curlOptions() streams to a
                // file, and this reads the answer.
                curl_setopt_array(
                    $ch,
                    [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $body,
                        CURLOPT_HTTPHEADER => $headers,
                        CURLOPT_TIMEOUT => 60,
                    ] + BootFileMirror::curlOptions($pin, 0)
                );
                $answer = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                return [false === $answer ? 0 : $code, false === $answer ? '' : (string)$answer];
            },
        ];
    }

    /**
     * One line of text that is safe to print to the installer: no control
     * character, no markup character, at most 200 characters.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function _plain(string $text): string
    {
        $text = (string)preg_replace('/[^\x20-\x7e]|[<>]/', '?', $text);
        return substr($text, 0, 200);
    }

    /**
     * Sends one command to the main server.
     *
     * @param string $command newNode, nodePass or nodeIp.
     * @param array  $fields  The fields of the command.
     * @param array  $io      Seams for a test: secret, keyFile, url, pin, now,
     *                        nonce, post.
     *
     * @return array|null [int status, string reason], or null on a 404
     */
    public static function call(string $command, array $fields, array $io = []): ?array
    {
        $io += self::_io();
        $url = (string)$io['url']();
        $pin = (string)$io['pin']();
        if ('' === $url || '' === $pin) {
            return [
                self::UNREACHED,
                'failed: this node does not know the key of the main server, so it cannot'
                . ' ask for the change; make it in Storage Management'
            ];
        }
        $clean = [];
        foreach ($fields as $name => $value) {
            $clean[(string)$name] = (string)$value;
        }
        $body = (string)json_encode(
            ['command' => $command, 'fields' => $clean],
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $path = (string)parse_url($url, PHP_URL_PATH);
        $time = (int)$io['now']();
        $nonce = (string)$io['nonce']();
        $headers = [
            'Content-Type: application/json',
            'X-FOG-Node-Time: ' . $time,
            'X-FOG-Node-Nonce: ' . $nonce,
        ];
        if ('nodeIp' === $command) {
            $file = (string)$io['keyFile']();
            $pem = NodeIdentity::publicKeyOf($file);
            $sig = null === $pem ? null : NodeIdentity::sign($file, $path, $time, $nonce, $body);
            if (null === $pem || null === $sig) {
                return [
                    403,
                    'refused: this node has no report key, so it cannot move its own record;'
                    . ' change the address of the node in Storage Management'
                ];
            }
            $headers[] = 'X-FOG-Node-Key: ' . NodeIdentity::fingerprint($pem);
            $headers[] = 'X-FOG-Node-Sig: ' . $sig;
        } else {
            $secret = (string)$io['secret']();
            if ('' === $secret) {
                return [self::UNREACHED, 'failed: this node has no storage password to prove itself with'];
            }
            $headers[] = 'X-FOG-Node-Mac: ' . NodeRegisterEndpoint::mac($secret, $command, $path, $time, $nonce, $body);
        }
        $answer = $io['post']($url, $headers, $body, $pin);
        $code = (int)$answer[0];
        if (404 === $code) {
            return null;
        }
        if (200 === $code) {
            return [200, ''];
        }
        if (0 === $code) {
            return [self::UNREACHED, 'failed: the main server did not answer'];
        }
        $doc = json_decode((string)$answer[1], true);
        $why = is_array($doc) ? self::_plain((string)($doc['error'] ?? '')) : '';
        return [
            $code,
            ($code < 500 ? 'refused: ' : 'failed: ') . ('' === $why ? 'HTTP ' . $code : $why)
        ];
    }
}
