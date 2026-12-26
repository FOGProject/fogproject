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

use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;

/**
 * A storage node cannot write the archive and restore rows (#2974, ADR 0059).
 * This writer posts each result, signed with the node's own key, to
 * service/nodereport.php on the main server (FOG\Net\NodeReportEndpoint).
 *
 * The transport is NodeReportClient (#2988). A `restoreMove`, a `finishPlace`
 * and a baseline go at once, with whatever else is held. Every other result
 * is held and goes with flush(), once for each pass of one ftppath.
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
     * The results held until flush().
     *
     * @var array
     */
    private $_held = [];
    /**
     * The signed transport (#2988).
     *
     * @var NodeReportClient
     */
    private $_client;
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
        $this->_client = new NodeReportClient($nodeIDs, $io);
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
        $results = $this->_client->send($ops, $oks);
        if (null === $results) {
            throw new \RuntimeException('The main server did not take the report', self::E_UNAVAILABLE);
        }
        return $results[count($results) - 1];
    }

    /**
     * {@inheritdoc}
     */
    public function archived($id, $bytes, $imageID, ?callable $onOk = null, ?int $poolID = null)
    {
        $this->_hold(['op' => 'archived', 'id' => (int)$id, 'bytes' => (int)$bytes, 'poolID' => $poolID], $onOk);
    }

    /**
     * {@inheritdoc}
     */
    public function broken($id, ?int $poolID = null)
    {
        $this->_hold(['op' => 'broken', 'id' => (int)$id, 'poolID' => $poolID]);
    }

    /**
     * {@inheritdoc}
     */
    public function brokenArchived($imageID, $generation, ?int $nodeID = null, ?int $poolID = null)
    {
        $this->_hold(['op' => 'brokenArchived', 'image' => (int)$imageID, 'gen' => (int)$generation, 'poolID' => $poolID]);
    }

    /**
     * {@inheritdoc}
     */
    public function drop(array $row, ?callable $onOk = null)
    {
        $this->_hold(['op' => 'drop', 'id' => (int)$row['id'], 'poolID' => $row['poolID'] ?? null], $onOk);
    }

    /**
     * {@inheritdoc}
     */
    public function stats(array $nodeIDs, array $stats, ?int $poolID = null)
    {
        $this->_hold(
            [
                'op' => 'stats',
                'nodeIDs' => array_values(array_unique(array_map('intval', $nodeIDs))),
                'poolID' => $poolID,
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
    public function restoreMove($id, $from, $to, $message = '', ?int $nodeID = null, ?int $poolID = null)
    {
        try {
            $result = $this->_now(
                [
                    'op' => 'restoreMove',
                    'id' => (int)$id,
                    'poolID' => $poolID,
                    'from' => (string)$from,
                    'to' => (string)$to,
                    'message' => (string)$message,
                ]
            );
        } catch (\RuntimeException $e) {
            // Nothing moved. The caller waits and the next pass tries again.
            return false;
        }
        // A move that waits is a move that did not happen: false, below.
        if (false === ($result['wait'] ?? null)) {
            throw self::_refusal($result);
        }
        return !empty($result['ok']) && !empty($result['changed']);
    }

    /**
     * The refusal of a restore step, as the main server gave it.
     *
     * @param array $result The result of the operation.
     *
     * @return \RuntimeException
     */
    private static function _refusal(array $result): \RuntimeException
    {
        return new \RuntimeException(
            (string)($result['error'] ?? 'refused'),
            empty($result['wait']) ? 0 : ImageRestoreManager::E_POOL_WAITS
        );
    }

    /**
     * {@inheritdoc}
     */
    public function restoreFail($id, $message, ?int $nodeID = null, ?int $poolID = null)
    {
        $this->_hold(['op' => 'restoreFail', 'id' => (int)$id, 'message' => (string)$message, 'poolID' => $poolID]);
    }

    /**
     * {@inheritdoc}
     */
    public function deploymentPrepared(int $sourceID, int $nodeID, string $state, ?int $poolID = null): bool
    {
        $result = $this->_now([
            'op' => 'deployPrepared',
            'id' => $sourceID,
            'nodeID' => $nodeID,
            'state' => $state,
        ] + (null === $poolID ? [] : ['poolID' => $poolID]));
        return !empty($result['ok']) && !empty($result['changed']);
    }

    /**
     * {@inheritdoc}
     */
    public function finishPlace(
        $id,
        $newImageID,
        $generation,
        array $files,
        $checked,
        ?int $nodeID = null,
        ?int $poolID = null
    )
    {
        $list = [];
        foreach ($files as $path => $info) {
            $list[(string)$path] = ['size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
        }
        // The new image and its generation are the main server's own rows.
        $result = $this->_now(
            [
                'op' => 'finishPlace', 'id' => (int)$id, 'files' => $list, 'checked' => (string)$checked,
                'poolID' => $poolID
            ]
        );
        if (empty($result['ok'])) {
            throw self::_refusal($result);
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
            // Logged by the client. The next cycle derives the pin again.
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
            // A refusal is logged once by the client. Nothing is written, and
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
        $this->_client->send($ops, $oks);
    }
}
