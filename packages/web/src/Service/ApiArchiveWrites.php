<?php
/**
 * The archive and restore writes of a storage node: reports to the main server.
 *
 * PHP version 7.4+
 *
 * @category ApiArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGCore;
use FOG\Managers\ImageManifestFileManager;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;

/**
 * A storage node cannot write the archive and restore rows (#2974, ADR 0059).
 * This writer posts each result, signed with the node's own key, to
 * service/nodereport.php on the main server (FOG\Net\NodeReportEndpoint).
 *
 * The transport is the one BootFileMirror uses: https only, the main server's
 * key pinned, no redirect. A `restoreMove`, a `finishPlace` and a baseline go
 * at once, with whatever else is held. Every other result is held and goes
 * with flush(), once for each pass of one ftppath.
 *
 * The main server unreachable, no pin, no key: the call changes nothing and
 * the log gets one line an hour. Nothing is queued across passes. Each pass
 * derives its work again from the .done files and the result files on the
 * node, and the main server answers a repeated report with ok.
 *
 * @category ApiArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ApiArchiveWrites implements ArchiveWrites
{
    /**
     * The exception code for "the main server could not be reached or the
     * report could not be signed". The caller changes nothing and waits.
     *
     * @var int
     */
    const E_UNAVAILABLE = 5001;
    /**
     * The seconds between two log lines about an unreachable main server.
     *
     * @var int
     */
    const LOG_EVERY = 3600;
    /**
     * The results held until flush().
     *
     * @var array
     */
    private $_held = [];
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
     * When the log last got each line about the main server, by the text of
     * the line.
     *
     * @var int[]
     */
    private static $_lastLog = [];
    /**
     * The callbacks of the held operations, by the index of the operation.
     * Each runs when the main server answers ok for its operation.
     *
     * @var callable[]
     */
    private $_heldOk = [];

    /**
     * Makes the writer of one machine.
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
                        CURLOPT_TIMEOUT => 120,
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
     * Logs a line about the main server, at most once an hour for each
     * distinct line.
     *
     * @param string $line What happened.
     *
     * @return void
     */
    private function _note(string $line): void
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
    private function _send(array $ops, array $ok = []): ?array
    {
        if (count($ops) < 1) {
            return [];
        }
        $file = (string)$this->_io['keyFile']();
        $pem = NodeIdentity::publicKeyOf($file);
        if (null === $pem) {
            $this->_note(_('The archive results are not sent: this node has no report key'));
            return null;
        }
        $url = (string)$this->_io['url']();
        $pin = (string)$this->_io['pin']();
        if ('' === $url || '' === $pin) {
            $this->_note(_('The archive results are not sent: no pin for the main server'));
            return null;
        }
        $body = (string)json_encode(
            ['nodeIDs' => $this->_nodeIDs, 'ops' => $ops],
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $path = (string)parse_url($url, PHP_URL_PATH);
        $time = (int)$this->_io['now']();
        $nonce = (string)$this->_io['nonce']();
        $sig = NodeIdentity::sign($file, $path, $time, $nonce, $body);
        if (null === $sig) {
            $this->_note(_('The archive results are not sent: the report cannot be signed'));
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
        $doc = json_decode((string)$answer[1], true);
        if (200 !== (int)$answer[0] || !is_array($doc) || !is_array($doc['results'] ?? null)
            || count($doc['results']) !== count($ops)
        ) {
            $this->_note(
                sprintf(
                    _('The main server did not take the archive results (HTTP %d)'),
                    (int)$answer[0]
                )
            );
            return null;
        }
        foreach ($doc['results'] as $i => $result) {
            if (!empty($result['ok'])) {
                if (isset($ok[$i])) {
                    $ok[$i]();
                }
            } else {
                $this->_note(
                    sprintf(
                        _('The main server refused a %1$s result: %2$s'),
                        (string)$ops[$i]['op'],
                        (string)($result['error'] ?? '')
                    )
                );
            }
        }
        return $doc['results'];
    }

    /**
     * Holds an operation until flush().
     *
     * @param array $op The operation.
     *
     * @return void
     */
    private function _hold(array $op, ?callable $ok = null): void
    {
        $this->_held[] = $op;
        if (null !== $ok) {
            $this->_heldOk[count($this->_held) - 1] = $ok;
        }
    }

    /**
     * Sends the held operations and one more, and returns the result of the
     * one more.
     *
     * @param array $op The operation to send at once.
     *
     * @return array its result
     *
     * @throws \RuntimeException with E_UNAVAILABLE when the main server did
     *                           not take the report
     */
    private function _now(array $op): array
    {
        $ops = $this->_held;
        $ops[] = $op;
        $oks = $this->_heldOk;
        $this->_held = [];
        $this->_heldOk = [];
        $results = $this->_send($ops, $oks);
        if (null === $results) {
            throw new \RuntimeException('The main server did not take the report', self::E_UNAVAILABLE);
        }
        return $results[count($results) - 1];
    }

    /**
     * {@inheritdoc}
     */
    public function archived($id, $bytes, $imageID, ?callable $onOk = null)
    {
        $this->_hold(['op' => 'archived', 'id' => (int)$id, 'bytes' => (int)$bytes], $onOk);
    }

    /**
     * {@inheritdoc}
     */
    public function broken($id)
    {
        $this->_hold(['op' => 'broken', 'id' => (int)$id]);
    }

    /**
     * {@inheritdoc}
     */
    public function brokenArchived($imageID, $generation)
    {
        $this->_hold(['op' => 'brokenArchived', 'image' => (int)$imageID, 'gen' => (int)$generation]);
    }

    /**
     * {@inheritdoc}
     */
    public function drop(array $row, ?callable $onOk = null)
    {
        $this->_hold(['op' => 'drop', 'id' => (int)$row['id']], $onOk);
    }

    /**
     * {@inheritdoc}
     */
    public function stats(array $nodeIDs, array $stats)
    {
        $this->_hold(
            [
                'op' => 'stats',
                'nodeIDs' => array_values(array_unique(array_map('intval', $nodeIDs))),
                'chunks' => (int)$stats['chunks'],
                'bytes' => (int)$stats['bytes'],
                'logical' => (int)$stats['logical'],
                'at' => (int)$stats['at'],
            ]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function restoreMove($id, $from, $to, $message = '')
    {
        try {
            $result = $this->_now(
                [
                    'op' => 'restoreMove',
                    'id' => (int)$id,
                    'from' => (string)$from,
                    'to' => (string)$to,
                    'message' => (string)$message,
                ]
            );
        } catch (\RuntimeException $e) {
            // Nothing moved. The caller waits and the next pass tries again.
            return false;
        }
        return !empty($result['ok']) && !empty($result['changed']);
    }

    /**
     * {@inheritdoc}
     */
    public function restoreFail($id, $message)
    {
        $this->_hold(['op' => 'restoreFail', 'id' => (int)$id, 'message' => (string)$message]);
    }

    /**
     * {@inheritdoc}
     */
    public function finishPlace($id, $newImageID, $generation, array $files, $checked)
    {
        $list = [];
        foreach ($files as $path => $info) {
            $list[(string)$path] = ['size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
        }
        // The new image and its generation are the main server's own rows.
        $result = $this->_now(
            ['op' => 'finishPlace', 'id' => (int)$id, 'files' => $list, 'checked' => (string)$checked]
        );
        if (empty($result['ok'])) {
            throw new \RuntimeException((string)($result['error'] ?? 'refused'));
        }
    }

    /**
     * Reports the pin of this machine's web key for one of its node records
     * (#2987). Not part of ArchiveWrites: only a node needs it, and the main
     * server writes the column itself (MasterPin).
     *
     * @param int    $id  The node record.
     * @param string $pin The pin.
     *
     * @return bool true when the main server took it
     */
    public function pin($id, $pin)
    {
        try {
            $result = $this->_now(['op' => 'pin', 'id' => (int)$id, 'pin' => (string)$pin]);
        } catch (\RuntimeException $e) {
            // Logged by _send(). The next cycle derives the pin again.
            return false;
        }
        return !empty($result['ok']);
    }

    /**
     * {@inheritdoc}
     */
    public function failOrphans($message)
    {
        // The main server runs this. A node has no way to know that a
        // generation is gone from every node.
    }

    /**
     * {@inheritdoc}
     */
    public function manifests($nodeID)
    {
        $send = function (int $image, int $gen, array $files): void {
            $list = [];
            foreach ($files as $path => $info) {
                $list[(string)$path] = ['size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
            }
            // A refusal is logged once by _send(). Nothing is written, and
            // the caller sees that through hasGeneration(). It is no error:
            // the pass goes on to the archive tier. Only an unreachable
            // main server throws (E_UNAVAILABLE, from _now()).
            $this->_now(['op' => 'baseline', 'image' => $image, 'gen' => $gen, 'files' => $list]);
        };
        // Reads are the database's, as ever. A first manifest is reported.
        return new class(new ImageManifestFileManager(), $send) {
            /** @var ImageManifestFileManager */
            private $_reads;
            /** @var callable */
            private $_send;

            /**
             * @param ImageManifestFileManager $reads The reads.
             * @param callable                 $send  The baseline report.
             */
            public function __construct($reads, callable $send)
            {
                $this->_reads = $reads;
                $this->_send = $send;
            }

            /**
             * @param int $imageID    The image.
             * @param int $generation The generation.
             *
             * @return bool
             */
            public function hasGeneration($imageID, $generation)
            {
                return $this->_reads->hasGeneration($imageID, $generation);
            }

            /**
             * @param int $imageID    The image.
             * @param int $generation The generation.
             *
             * @return array
             */
            public function forGeneration($imageID, $generation)
            {
                return $this->_reads->forGeneration($imageID, $generation);
            }

            /**
             * @param int   $imageID    The image.
             * @param int   $generation The generation.
             * @param array $files      path => ['size', 'sha256']
             *
             * @return void
             */
            public function replace($imageID, $generation, array $files)
            {
                ($this->_send)((int)$imageID, (int)$generation, $files);
            }
        };
    }

    /**
     * {@inheritdoc}
     */
    public function flush()
    {
        $ops = $this->_held;
        $oks = $this->_heldOk;
        $this->_held = [];
        $this->_heldOk = [];
        // A refused or lost report is dropped. The next pass derives it again.
        $this->_send($ops, $oks);
    }
}
