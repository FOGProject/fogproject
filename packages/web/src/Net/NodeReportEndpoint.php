<?php
/**
 * The main server's side of a storage node's archive report (#2974).
 *
 * PHP version 7.4+
 *
 * @category NodeReportEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\ImageRestore;
use FOG\Items\StorageNode;
use FOG\Managers\FileHashManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Service\ArchiveWrites;
use FOG\Service\DbArchiveWrites;
use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\StoragePaths;

/**
 * Checks a signed report from a storage node, then runs each operation in it
 * through DbArchiveWrites (service/nodereport.php; ADR 0059).
 *
 * A storage node cannot write the archive and restore rows. It posts a JSON
 * body, {"nodeIDs": [...], "ops": [{"op": ...}, ...]}, signed with the key
 * it enrolled (NodeIdentity). The request is refused unless the key is an
 * approved one, the time is inside the window, the nonce is new and the
 * signature holds. The node records bound to the key are the acting set N.
 * Each operation is checked on its own, against the rows of the master:
 *
 *  - archived(id, bytes), broken(id): the row is `pending`, its node is in N.
 *  - brokenArchived(image, gen): the row is `archived`, its node is in N, and
 *    a restore of that generation is `running`.
 *  - drop(id): the row is `deleting`, its node is in N.
 *  - stats(nodeIDs, ...): every node is in N.
 *  - restoreMove(id, from, to): the archive's node is in N, and the move is
 *    queued to running, running to queued, running to placing or placing to
 *    running.
 *  - restoreFail(id, message): the archive's node is in N, the restore is open.
 *  - finishPlace(id, files, checked): the restore is `placing`, its archive's
 *    node is in N. The new image and its generation come from the master's
 *    rows. `manifest` needs the files to equal the manifest of the source
 *    generation. `ingest` is accepted only when the source generation has no
 *    manifest.
 *  - baseline(image, gen, files): the generation is the image's current one,
 *    no capture runs, a node of N is the master of a primary group of the
 *    image, and the generation has no manifest yet. It never replaces one.
 *  - pin(id, pin): the record is in N, and the pin has the shape of a pin. It
 *    writes the one column ngmTlsPin (#2987).
 *  - verify, hashStore, hashForget, syncState, cacheNode, syncCycle, mcClaim,
 *    mcRelease, mcState, mcStats, mcCancel, mcComplete, snapinStart, taskBind,
 *    bootArm, hostBoot (#2988): see NodeReportOps. They replace the other
 *    database writes of a node.
 *  - shares (#3818): see NodeReportOps. The marked shares of the node.
 *  - syncNow (#3848): see NodeReportOps. The requests to copy a sync item now.
 *
 * Every answer is a list with one result per operation: ok, changed (the row
 * moved), and an error text. A repeated operation answers ok with no change.
 *
 * @category NodeReportEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeReportEndpoint extends FOGBase
{
    /**
     * The largest body, in bytes.
     *
     * @var int
     */
    const MAX_BODY = 16777216;
    /**
     * The most operations in one request.
     *
     * @var int
     */
    const MAX_OPS = 2000;
    /**
     * The most files in one manifest.
     *
     * @var int
     */
    const MAX_FILES = 200000;
    /**
     * The restore moves a node may report.
     *
     * @var string[]
     */
    const MOVES = ['queued>running', 'running>queued', 'running>placing', 'placing>running'];

    /**
     * Answers one request.
     *
     * @param array              $headers The request headers, lowercase names.
     * @param string             $method  The request method.
     * @param string             $path    The URL path the request was sent to.
     * @param string             $body    The raw body.
     * @param int                $now     The master's unix time.
     * @param ArchiveWrites|null $writes  The writer; the database when null.
     *
     * @return array [int HTTP code, array JSON body]
     */
    public static function handle(
        array $headers,
        $method,
        $path,
        $body,
        $now,
        ?ArchiveWrites $writes = null
    ) {
        if ('POST' !== $method) {
            return [405, ['error' => 'POST only']];
        }
        if (strlen((string)$body) > self::MAX_BODY) {
            return [413, ['error' => 'too large']];
        }
        $fp = (string)($headers['x-fog-node-key'] ?? '');
        $time = (string)($headers['x-fog-node-time'] ?? '');
        $nonce = (string)($headers['x-fog-node-nonce'] ?? '');
        $sig = (string)($headers['x-fog-node-sig'] ?? '');
        $known = NodeIdentity::authenticate($fp, $time, $nonce, $sig, $path, $body, $now);
        if (null === $known) {
            return [401, ['error' => 'unauthorized']];
        }
        $doc = json_decode((string)$body, true);
        if (!is_array($doc) || !isset($doc['ops']) || !is_array($doc['ops'])
            || count($doc['ops']) > self::MAX_OPS
        ) {
            return [400, ['error' => 'bad request']];
        }
        $bound = $known['nodeIDs'];
        $claimed = isset($doc['nodeIDs']) && is_array($doc['nodeIDs'])
            ? array_map('intval', $doc['nodeIDs'])
            : $bound;
        // The acting set is the requested records the key is bound to. A
        // record the key is not bound to is dropped, so a row it owns is
        // still refused per operation. No bound record at all is a 403.
        $nodes = array_values(array_intersect(array_unique($claimed), $bound));
        if (count($nodes) < 1) {
            return [403, ['error' => 'forbidden']];
        }
        $writes = $writes ?? new DbArchiveWrites();
        $results = [];
        foreach ($doc['ops'] as $op) {
            try {
                $results[] = is_array($op)
                    ? self::_run($op, $nodes, $writes, $fp)
                    : NodeReportOps::no('bad operation');
            } catch (\Throwable $e) {
                self::_logFailed($op['op'] ?? '', $nodes, $e);
                $results[] = NodeReportOps::no('refused');
            }
        }
        return [200, ['results' => $results]];
    }

    /**
     * Logs an operation that failed here. The node gets the same "refused" as
     * for one that it may not do, so only this line shows the fault. A node
     * can repeat it in each pass, so the same line is written once in a while.
     *
     * @param mixed      $op    The operation, as the node sent it.
     * @param int[]      $nodes The acting set N.
     * @param \Throwable $e     The fault.
     *
     * @return void
     */
    private static function _logFailed($op, array $nodes, \Throwable $e): void
    {
        // The name comes from the request, so only the form of a name is logged.
        $op = is_string($op) && 1 === preg_match('/\A[A-Za-z]{1,32}\z/', $op) ? $op : 'unknown';
        self::logFaultOnce(sprintf(
            'Node report: the operation %s of storage node %s failed: %s',
            $op,
            implode(',', $nodes),
            $e->getMessage()
        ));
    }

    /**
     * Runs one operation.
     *
     * @param array     $op     The operation.
     * @param int[]     $nodes  The acting set N.
     * @param ArchiveWrites $writes The writer.
     * @param string    $fp     The node key that signed the request.
     *
     * @return array
     */
    private static function _run(array $op, array $nodes, ArchiveWrites $writes, string $fp)
    {
        switch ((string)($op['op'] ?? '')) {
            case 'archived':
                return self::_archived($op, $nodes, $writes);
            case 'broken':
                return self::_broken($op, $nodes, $writes);
            case 'brokenArchived':
                return self::_brokenArchived($op, $nodes, $writes);
            case 'drop':
                return self::_drop($op, $nodes, $writes);
            case 'stats':
                return self::_stats($op, $nodes, $writes);
            case 'restoreMove':
                return self::_restoreMove($op, $nodes, $writes);
            case 'deployPrepared':
                return self::_deployPrepared($op, $nodes, $writes);
            case 'restoreFail':
                return self::_restoreFail($op, $nodes, $writes);
            case 'finishPlace':
                return self::_finishPlace($op, $nodes, $writes);
            case 'baseline':
                return self::_baseline($op, $nodes);
            case 'pin':
                return self::_pin($op, $nodes);
        }
        // The writes that replace a storage node's own (#2988, ADR 0062).
        return NodeReportOps::run($op, $nodes, $fp) ?? NodeReportOps::no('unknown operation');
    }

    /**
     * Operation pin (#2987): the node writes the pin of its own web key to
     * one of its records. Only a record of N, and only a value that has the
     * shape of a pin. A repeat answers ok with no change.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _pin(array $op, array $nodes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $pin = (string)($op['pin'] ?? '');
        if (null === $id || !self::_owns($id, $nodes) || !FosTlsPin::isPin($pin)) {
            return NodeReportOps::no('refused');
        }
        $st = self::$DB->link()->prepare(
            'UPDATE `nfsGroupMembers` SET `ngmTlsPin` = ? WHERE `ngmID` = ? AND `ngmTlsPin` <> ?'
        );
        $st->execute([$pin, $id, $pin]);
        return NodeReportOps::yes($st->rowCount() > 0);
    }

    /**
     * One imageArchive row.
     *
     * @param int $id The row.
     *
     * @return array|null
     */
    private static function _archiveRow($id)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPathID`'
            . ' FROM `imageArchive` WHERE `iaID` = ?'
        );
        $st->execute([(int)$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $row ? null : $row;
    }

    /**
     * The archive row a restore reads, with the restore's own fields.
     *
     * @param int $id The restore.
     *
     * @return array|null
     */
    private static function _restoreRow($id)
    {
        $st = self::$DB->link()->prepare(
            'SELECT r.`irID`, r.`irSourceImageID`, r.`irGeneration`, r.`irNewImageID`,'
            . ' r.`irState`, a.`iaNodeID`, a.`iaPathID` FROM `imageRestore` r'
            . ' LEFT JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID`'
            . ' AND a.`iaGeneration` = r.`irGeneration` WHERE r.`irID` = ?'
        );
        $st->execute([(int)$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $row ? null : $row;
    }

    /**
     * Is the owner of a row in N?
     *
     * @param mixed $owner The node id of the row, or null.
     * @param int[] $nodes N.
     *
     * @return bool
     */
    private static function _owns($owner, array $nodes)
    {
        return null !== $owner && in_array((int)$owner, $nodes, true);
    }

    /**
     * A legacy report may omit its store. Managed archives require the exact
     * pool used by the worker, even when both pools belong to its own node.
     */
    private static function _matchesArchiveStore(array $op, array $row): bool
    {
        $poolID = $op['poolID'] ?? null;
        if (null === $poolID) {
            return null === $row['iaPathID'];
        }
        return null !== $row['iaPathID'] && NodeReportOps::int($poolID, 1) === (int)$row['iaPathID'];
    }

    /**
     * Operation archived.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _archived(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $bytes = NodeReportOps::int($op['bytes'] ?? null);
        $row = null === $id ? null : self::_archiveRow($id);
        if (null === $bytes || null === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if ('archived' === $row['iaState']) {
            return NodeReportOps::yes(false);
        }
        if ('pending' !== $row['iaState']) {
            return NodeReportOps::no('the generation is not pending');
        }
        $writes->archived($id, $bytes, (int)$row['iaImageID']);
        return NodeReportOps::yes(true);
    }

    /**
     * Operation broken.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _broken(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $row = null === $id ? null : self::_archiveRow($id);
        if (null === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if ('broken' === $row['iaState']) {
            return NodeReportOps::yes(false);
        }
        if ('pending' !== $row['iaState']) {
            return NodeReportOps::no('the generation is not pending');
        }
        $writes->broken($id);
        return NodeReportOps::yes(true);
    }

    /**
     * Operation brokenArchived.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _brokenArchived(array $op, array $nodes, ArchiveWrites $writes)
    {
        $image = NodeReportOps::int($op['image'] ?? null, 1);
        $gen = NodeReportOps::int($op['gen'] ?? null);
        if (null === $image || null === $gen) {
            return NodeReportOps::no('refused');
        }
        $st = self::$DB->link()->prepare(
            'SELECT `iaNodeID`, `iaState`, `iaPathID` FROM `imageArchive`'
            . ' WHERE `iaImageID` = ? AND `iaGeneration` = ?'
        );
        $st->execute([$image, $gen]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if ('broken' === $row['iaState']) {
            return NodeReportOps::yes(false);
        }
        $run = self::$DB->link()->prepare(
            "SELECT 1 FROM `imageRestore` WHERE `irSourceImageID` = ?"
            . " AND `irGeneration` = ? AND `irState` = 'running' LIMIT 1"
        );
        $run->execute([$image, $gen]);
        $running = $run->fetchColumn();
        $run->closeCursor();
        if ('archived' !== $row['iaState'] || false === $running) {
            return NodeReportOps::no('no restore of the generation is running');
        }
        $writes->brokenArchived(
            $image,
            $gen,
            (int)$row['iaNodeID'],
            null === $row['iaPathID'] ? null : (int)$row['iaPathID']
        );
        return NodeReportOps::yes(true);
    }

    /**
     * Operation drop.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _drop(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        if (null === $id) {
            return NodeReportOps::no('refused');
        }
        $row = self::_archiveRow($id);
        // A row that is gone was dropped already: nothing to do, nothing to
        // learn about it.
        if (null === $row) {
            return NodeReportOps::yes(false);
        }
        if (!self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if ('deleting' !== $row['iaState']) {
            return NodeReportOps::no('the generation is not being deleted');
        }
        $writes->drop(
            [
                'id' => (int)$row['iaID'],
                'imageID' => (int)$row['iaImageID'],
                'generation' => (int)$row['iaGeneration']
            ]
        );
        return NodeReportOps::yes(true);
    }

    /**
     * Operation stats.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _stats(array $op, array $nodes, ArchiveWrites $writes)
    {
        $ids = isset($op['nodeIDs']) && is_array($op['nodeIDs']) ? $op['nodeIDs'] : [];
        $ints = [];
        foreach ($ids as $id) {
            $ints[] = NodeReportOps::int($id, 1);
        }
        $stats = [];
        foreach (['chunks', 'bytes', 'logical', 'at'] as $key) {
            $stats[$key] = NodeReportOps::int($op[$key] ?? null);
        }
        if (count($ints) < 1 || in_array(null, $ints, true) || in_array(null, $stats, true)
            || count(array_diff($ints, $nodes)) > 0
        ) {
            return NodeReportOps::no('refused');
        }
        $poolID = null;
        if (isset($op['poolID'])) {
            $poolID = NodeReportOps::int($op['poolID'], 1);
            if (null === $poolID || 1 !== count($ints)) {
                return NodeReportOps::no('refused');
            }
            // An extra pool of the node, also a disabled one: the sweep still
            // deletes there, and its numbers change (#4000).
            $extra = array_replace([], ...array_values(StoragePaths::archivePools($ints)['extra']));
            if (!isset($extra[$poolID])) {
                return NodeReportOps::no('refused');
            }
        }
        $writes->stats($ints, $stats, $poolID);
        return NodeReportOps::yes(true);
    }

    /**
     * Operation restoreMove.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _restoreMove(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $from = (string)($op['from'] ?? '');
        $to = (string)($op['to'] ?? '');
        $row = null === $id ? null : self::_restoreRow($id);
        if (null === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if (!in_array($from . '>' . $to, self::MOVES, true)) {
            return NodeReportOps::no('that move is not allowed');
        }
        try {
            $moved = $writes->restoreMove(
                $id,
                $from,
                $to,
                (string)($op['message'] ?? ''),
                (int)$row['iaNodeID'],
                null === $row['iaPathID'] ? null : (int)$row['iaPathID']
            );
        } catch (\RuntimeException $e) {
            return self::_restoreRefusal($e);
        }
        // A repeat finds the row in the new state already.
        return NodeReportOps::yes($moved);
    }

    /**
     * The answer for a restore step that the main server refused: the reason,
     * and whether the restore waits. The text of a database fault is not told
     * to the node, only that the step can run again when the database asks so.
     *
     * @param \RuntimeException $e The refusal.
     *
     * @return array
     */
    private static function _restoreRefusal(\RuntimeException $e): array
    {
        if ($e instanceof \PDOException) {
            return NodeReportOps::no('refused') + (PDODB::askedToRestart($e) ? ['wait' => true] : []);
        }
        return NodeReportOps::no($e->getMessage()) + ['wait' => ImageRestoreManager::E_POOL_WAITS === $e->getCode()];
    }

    /**
     * Apply a result under the same signed node membership as Restore.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  The authenticated acting set.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _deployPrepared(array $op, array $nodes, ArchiveWrites $writes)
    {
        $sourceID = NodeReportOps::int($op['id'] ?? null, 1);
        $nodeID = NodeReportOps::int($op['nodeID'] ?? null, 1);
        $state = $op['state'] ?? null;
        $poolID = NodeReportOps::int($op['poolID'] ?? null, 1);
        if (null === $sourceID || null === $nodeID || !self::_owns($nodeID, $nodes)
            || !in_array($state, ['ready', 'failed'], true)
            || (isset($op['poolID']) && null === $poolID)
        ) {
            return NodeReportOps::no('refused');
        }
        return $writes->deploymentPrepared($sourceID, $nodeID, $state, $poolID)
            ? NodeReportOps::yes(true)
            : NodeReportOps::no('refused');
    }

    /**
     * Operation restoreFail.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _restoreFail(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $row = null === $id ? null : self::_restoreRow($id);
        if (null === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row)) {
            return NodeReportOps::no('refused');
        }
        if ('failed' === $row['irState']) {
            return NodeReportOps::yes(false);
        }
        if (!in_array($row['irState'], ['queued', 'running', 'placing'], true)) {
            return NodeReportOps::no('the restore is not open');
        }
        $writes->restoreFail(
            $id,
            (string)($op['message'] ?? ''),
            (int)$row['iaNodeID'],
            null === $row['iaPathID'] ? null : (int)$row['iaPathID']
        );
        return NodeReportOps::yes(true);
    }

    /**
     * The files of a report, normalized: path => ['size', 'sha256'].
     *
     * @param mixed $files The files as decoded.
     *
     * @return array|null null when the list is not well formed
     */
    private static function _files($files)
    {
        if (!is_array($files) || count($files) > self::MAX_FILES) {
            return null;
        }
        $out = [];
        foreach ($files as $path => $info) {
            $path = (string)$path;
            $size = is_array($info) ? NodeReportOps::int($info['size'] ?? null) : null;
            $sha = is_array($info) ? (string)($info['sha256'] ?? '') : '';
            if ('' === $path || !FileHashManager::storablePath($path) || false !== strpos($path, "\0")
                || null === $size || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
            ) {
                return null;
            }
            $out[$path] = ['size' => $size, 'sha256' => $sha];
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Operation finishPlace.
     *
     * @param array         $op     The operation.
     * @param int[]         $nodes  N.
     * @param ArchiveWrites $writes The writer.
     *
     * @return array
     */
    private static function _finishPlace(array $op, array $nodes, ArchiveWrites $writes)
    {
        $id = NodeReportOps::int($op['id'] ?? null, 1);
        $checked = (string)($op['checked'] ?? '');
        $files = self::_files($op['files'] ?? null);
        $row = null === $id ? null : self::_restoreRow($id);
        if (null === $row || !self::_owns($row['iaNodeID'], $nodes) || !self::_matchesArchiveStore($op, $row) || null === $files
            || count($files) < 1 || !in_array($checked, ImageRestore::CHECKED, true)
        ) {
            return NodeReportOps::no('refused');
        }
        if ('done' === $row['irState']) {
            return NodeReportOps::yes(false);
        }
        if ('placing' !== $row['irState']) {
            return NodeReportOps::no('the restore is not placing');
        }
        $manifest = (new ImageManifestFileManager())->forGeneration(
            (int)$row['irSourceImageID'],
            (int)$row['irGeneration']
        );
        $want = [];
        foreach ($manifest as $path => $info) {
            $want[(string)$path] = ['size' => (int)$info['size'], 'sha256' => (string)$info['sha256']];
        }
        ksort($want, SORT_STRING);
        // `manifest`: the files equal the manifest the master holds. `ingest`:
        // only a source with no manifest, which has nothing to compare with.
        if ('manifest' === $checked ? $want !== $files : count($want) > 0) {
            return NodeReportOps::no('the files do not match the manifest of the source');
        }
        // The new image and its generation come from the master's own rows.
        $st = self::$DB->link()->prepare(
            'SELECT `imageGeneration` FROM `images` WHERE `imageID` = ?'
        );
        $st->execute([(int)$row['irNewImageID']]);
        $gen = $st->fetchColumn();
        $st->closeCursor();
        if (false === $gen) {
            return NodeReportOps::no('the new image is gone');
        }
        try {
            $writes->finishPlace(
                $id,
                (int)$row['irNewImageID'],
                (int)$gen,
                $files,
                $checked,
                (int)$row['iaNodeID'],
                null === $row['iaPathID'] ? null : (int)$row['iaPathID']
            );
        } catch (\RuntimeException $e) {
            return self::_restoreRefusal($e);
        }
        return NodeReportOps::yes(true);
    }

    /**
     * Operation baseline.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _baseline(array $op, array $nodes)
    {
        $image = NodeReportOps::int($op['image'] ?? null, 1);
        $gen = NodeReportOps::int($op['gen'] ?? null);
        $files = self::_files($op['files'] ?? null);
        if (null === $image || null === $gen || null === $files || count($files) < 1) {
            return NodeReportOps::no('refused');
        }
        $db = self::$DB->link();
        $st = $db->prepare('SELECT `imageGeneration` FROM `images` WHERE `imageID` = ?');
        $st->execute([$image]);
        $current = $st->fetchColumn();
        $st->closeCursor();
        if (false === $current || (int)$current !== $gen) {
            return NodeReportOps::no('the generation is not the current one');
        }
        // A node of N that is the enabled master of the group replication
        // copies the image from. ImageVerify builds the manifest by the same
        // rule.
        $source = ImageSource::sourceGroupID($image);
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $st = $db->prepare(
            'SELECT `ngmID` FROM `nfsGroupMembers` WHERE `ngmID` IN (' . $marks . ')'
            . " AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' AND `ngmGroupID` = ? LIMIT 1"
        );
        $st->execute(array_merge($nodes, [$source]));
        $master = $st->fetchColumn();
        $st->closeCursor();
        if ($source < 1 || false === $master) {
            return NodeReportOps::no('no node of this key is the master of the source group of the image');
        }
        if (ImageSource::hasManyMasters($image)) {
            return NodeReportOps::no('the source group of the image has more than one master');
        }
        if (ImageSource::isLanding($image)) {
            return NodeReportOps::no('the newest copy is not in place yet');
        }
        if (ImageIntegrity::isBeingCaptured($image)) {
            return NodeReportOps::no('a capture is queued or running');
        }
        $manifests = new ImageManifestFileManager();
        // Create only. Rows that exist already are never replaced; the same
        // rows again are a repeat.
        $db->beginTransaction();
        try {
            $st = $db->prepare(
                'SELECT 1 FROM `imageManifestFiles` WHERE `imfImageID` = ?'
                . ' AND `imfGeneration` = ? LIMIT 1 FOR UPDATE'
            );
            $st->execute([$image, $gen]);
            $exists = $st->fetchColumn();
            $st->closeCursor();
            if (false !== $exists) {
                $db->rollBack();
                $have = $manifests->forGeneration($image, $gen);
                ksort($have, SORT_STRING);
                return $have === $files
                    ? NodeReportOps::yes(false)
                    : NodeReportOps::no('the generation has a manifest already');
            }
            $manifests->replace($image, $gen, $files, null, true);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            self::_logFailed('baseline', $nodes, $e);
            return NodeReportOps::no('refused');
        }
        // The node cannot write the audit row, so the main server writes it
        // (#3443).
        ImageVerify::auditBaseline(
            $image,
            (string)(new Image($image))->get('name'),
            $gen,
            (int)$master,
            (string)(new StorageNode((int)$master))->get('name')
        );
        return NodeReportOps::yes(true);
    }
}
