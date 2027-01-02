<?php
/**
 * The decisions behind service/content.php.
 *
 * PHP version 7.4+
 *
 * @category ContentEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Agent\Snapins;
use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\APIToken;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\SnapinTask;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Service\FOGService;
use FOG\Service\NodeCredsCache;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Service\ReplicaFileHash;
use FOG\Util\ArchiveUnicast;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\StoreId;
use FOG\Util\StorePlaces;

/**
 * Serves one image to the task that holds its read token (ADR 0046, step 1).
 *
 * service/content.php is a thin caller of handle(). The credential is the
 * header Authorization: Bearer <token>, never a query string, so it stays out
 * of access logs. The token reads the task's own image, read-only, while the
 * task is queued, checked in or in progress. The answers:
 *
 *  - 401 no token, a wrong token, or a task that is not live;
 *  - 503 the task's node record is not this machine, or the web server has no
 *    send path, or the image's selected storage pool cannot be read. FOS fails
 *    closed (fos#252): a 503 fails the task like any other node-side
 *    failure. Only four empty content values from hostinfo mean NFS;
 *  - 403 an image id that is not the task's;
 *  - 404 an unknown operation, no manifest, a path the manifest does not
 *    name, `../` forms included, or a file the manifest names that is
 *    missing from the store;
 *  - 500 the file exists, but the web server could not be handed it. The
 *    line goes to the fault log;
 *  - 200 the manifest JSON, or the headers that make the web server send the
 *    file (ContentSender).
 *
 * A Bearer token that no live task holds may be a transfer token (ADR 0055):
 * an independent server's pull reads one image generation from one node with
 * it, and op=index is allowed for it. See _transferRequest().
 *
 * The post-init and post-download scripts are not served here. They live on
 * the FOG server, and FOS reads them from service/fosscripts.php, so op=scripts
 * and op=script answer 404 like any unknown operation.
 *
 * "This node" is the task's own storage node record, because hostinfo.php
 * sent that node's URL. The main server can hold several records with the
 * same address, so the endpoint never searches for a local record.
 *
 * Each error is a short text body with no path and no token in it.
 *
 * The queries go through $io, so a test needs no database.
 *
 * @category ContentEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ContentEndpoint extends FOGBase
{
    /**
     * The shape of the token: 64 lowercase hex characters.
     *
     * @var string
     */
    const TOKEN_PATTERN = '/^[0-9a-f]{64}$/';
    /**
     * The shape of an id in the query or a header: 1 to 10 digits.
     *
     * @var string
     */
    const ID_PATTERN = '/^[0-9]{1,10}$/';
    /**
     * The most seconds the X-FOG-Node-Time of a node request may be off.
     *
     * @var int
     */
    const MAX_SKEW = 300;

    const REPLICA_FILE_INFO = 'replicaFileInfo';
    /** The path of REPLICA_FILE_INFO for an image that is one file, not a folder. */
    const REPLICA_IMAGE_FILE = '.';
    /**
     * The operations of a capture upload (#3028). Each takes the upload token.
     *
     * @var string[]
     */
    const UPLOAD_OPS = ['reset', 'put', 'commit'];
    /**
     * The most bytes one put carries: 32 MiB.
     *
     * @var int
     */
    const MAX_PIECE = 33554432;
    /**
     * The shape of a file name in an upload: one path part, no leading dot.
     * A name that ends in .part is refused separately.
     *
     * @var string
     */
    const NAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';
    /**
     * The shape of a byte count in an upload: offset, length and size.
     *
     * @var string
     */
    const COUNT_PATTERN = '/\A[0-9]{1,15}\z/';
    /**
     * Answer one request.
     *
     * @param string|null $token the Bearer token of the request, as
     *                           Route::bearerCredential() parses it
     * @param array       $query the query string values: op, imageid, path,
     *                           and nodeid for a node request; kind and task
     *                           for a snapin download; task, path, offset,
     *                           size and sha256 for a capture upload
     * @param array       $io    seams: rows, readPool, isLocal, liveStates,
     *                           secret, now, pulls, shares, storageNow,
     *                           transferAllowed, snapinStates, snapinSecret,
     *                           openSnapin, markSnapin, sendSnapin, log; for
     *                           a capture upload method, length (the
     *                           CONTENT_LENGTH text) and input (a reader of
     *                           the body)
     * @param array       $peer  a node request's id, time and mac (the
     *                           X-FOG-Node-* headers) and addr (REMOTE_ADDR)
     *
     * @return array status, type and body. A 200 file answer has an empty
     *               body: ContentSender has emitted its headers. A 429 also
     *               has retryAfter, the seconds of its Retry-After header.
     */
    public static function handle(
        ?string $token,
        array $query,
        array $io = [],
        array $peer = []
    ): array {
        $io += self::defaultIo();
        // A capture upload (#3028) takes its own credential, the upload token,
        // and never falls through to the read, transfer, snapin or node
        // paths. Those paths never accept the upload token either.
        if (in_array((string)($query['op'] ?? ''), self::UPLOAD_OPS, true)) {
            if (SnapinTransfer::isToken((string)$token)) {
                return self::_text(401, 'unauthorized');
            }
            return self::_upload((string)$token, $query, $io);
        }
        // A snapin download (ADR 0046, step 5a) takes its own credential and
        // never falls through to the task, transfer or node paths. An
        // unknown kind is a 404; an absent kind keeps the paths below.
        $kind = (string)($query['kind'] ?? '');
        if (SnapinTransfer::isToken((string)$token) && 'peer-snapin' !== $kind) {
            return self::_text(401, 'unauthorized');
        }
        if ('peer-snapin' === $kind) {
            return self::_peerSnapin((string)$token, $io);
        }
        if ('snapin' === $kind) {
            return self::_snapinRequest((string)$token, $query, $io);
        }
        if ('' !== $kind) {
            return self::_text(404, 'not found');
        }
        if (self::REPLICA_FILE_INFO === ($query['op'] ?? null)) {
            if (null !== $token) {
                return self::_text(401, 'unauthorized');
            }
            try {
                // A failed read must not look like "no rows" here: the
                // replicator deletes files on the word of this answer.
                return self::_nodeRequest($query, ['rows' => $io['replicaRows']] + $io, $peer);
            } catch (\Throwable $error) {
                self::logFault('FOG content: replica confirmation: ' . $error->getMessage());
                return self::_text(503, 'unavailable');
            }
        }
        // A request with no Bearer token and a node header is a node's
        // HTTPS pull (ADR 0046, step 2). A Bearer request keeps the task
        // path exactly.
        if (null === $token
            && (null !== ($peer['id'] ?? null)
            || null !== ($peer['time'] ?? null)
            || null !== ($peer['mac'] ?? null))
        ) {
            return self::_nodeRequest($query, $io, $peer);
        }
        $task = self::_task((string)$token, $io);
        if (null === $task) {
            // No live task holds the token. It may be a transfer token an
            // independent server's pull holds (ADR 0055, D4).
            $transfer = self::_transfer((string)$token, $io);
            if (null === $transfer) {
                return self::_text(401, 'unauthorized');
            }
            return self::_transferRequest($transfer, $query, $io);
        }
        // The post-init and post-download scripts are not served here. They
        // live on the FOG server (service/fosscripts.php), so op=scripts and
        // op=script fall to the unknown-operation answer in _serve(). A null
        // generation reads the image's current one.
        $archive = null;
        if (null !== ($task['taskArchiveGeneration'] ?? null)) {
            try {
                ArchiveUnicast::assertTaskType((int)$task['taskTypeID']);
                $archive = ArchiveUnicast::ready(
                    (int)$task['taskID'],
                    (int)$task['taskImageID'],
                    (int)$task['taskNFSMemberID'],
                    (int)$task['taskArchiveGeneration'],
                    // This machine serves the bytes, so it checks the pool.
                    true
                );
            } catch (DeployRefused $error) {
                // A copy that is still being made is not a fault, and the
                // storage paths log a pool that they refuse to a computer.
                $why = $error->getPrevious() ?? $error;
                if (!$error instanceof ArchivePreparing && !StoragePaths::isLogged($why)) {
                    self::logFault(sprintf(
                        'FOG content: task %d: %s',
                        (int)$task['taskID'],
                        $why->getMessage()
                    ));
                }
                return self::_text(503, 'unavailable');
            }
        }
        return self::_serve(
            (int)$task['taskNFSMemberID'],
            (int)$task['taskImageID'],
            ['manifest', 'file'],
            $archive['generation'] ?? null,
            sprintf('task %d', (int)$task['taskID']),
            $query,
            $io,
            $archive
        );
    }
    /** Read a peer grant without entering a task path or writing task state. */
    private static function _peerSnapin(string $token, array $io): array
    {
        if ('GET' !== $io['method']() || !$io['peerSnapinHttps']() || !SnapinTransfer::isToken($token)) {
            return self::_text(401, 'unauthorized');
        }
        try {
            $grant = $io['peerSnapinGrant']($token);
        } catch (\Throwable $e) {
            return self::_text(401, 'unauthorized');
        }
        if (null === $grant) {
            return self::_text(401, 'unauthorized');
        }
        $node = $io['rows'](
            'SELECT ngmHostname,ngmSnapinPath FROM nfsGroupMembers WHERE ngmID=:id AND ngmIsEnabled=1 AND ngmServeHttps=1',
            [':id' => (int)$grant['node']]
        )[0] ?? null;
        if (null === $node || !$io['isLocal'](trim((string)$node['ngmHostname']))) {
            return self::_text(401, 'unauthorized');
        }
        // Before the hash, which reads the whole file.
        $free = $io['peerSnapinSlot']($token, $grant);
        if (null === $free) {
            return self::_text(429, 'too many downloads') + ['retryAfter' => SnapinTransfer::RETRY_AFTER];
        }
        try {
            $file = SnapinTransfer::verifiedFile((string)$node['ngmSnapinPath'], $grant);
            if (false === $file) {
                return self::_text(409, 'snapin contents unavailable or changed');
            }
            if (!$io['sendSnapin']($file, stream_get_meta_data($file)['uri'])) {
                return self::_text(500, 'server error');
            }
        } finally {
            $free();
        }
        return ['status' => 200, 'type' => '', 'body' => ''];
    }

    /**
     * Answer one snapin download (ADR 0046, step 5a): kind=snapin&task=N.
     *
     * The token is Snapins::contentToken(): an HMAC of the snapin task, its
     * host and its snapin, keyed with the content key of the node that serves
     * it (Snapins::nodeContentKey(), #2998). It is valid while that task is
     * queued or in progress, so canceling or finishing the task revokes it.
     * The order of the answers, first match wins:
     *
     *  - 401 a token of the wrong shape, a task id of the wrong shape, no such
     *    task or job, a task that is not open, no key on this node, a machine
     *    that holds no node of the snapin's storage groups, or a token that
     *    no node record of this machine accepts. One answer for all, so the
     *    task id space is not an oracle, and a failed lookup fails closed;
     *  - 503 (only after a key verified the token) the file is not a readable
     *    regular file inside that node's snapin path;
     *  - 200 the file, streamed by PHP. The task is marked in progress first,
     *    as a fetch through the main server marks it.
     *
     * @param string $token the Bearer token, '' when there was none
     * @param array  $query the query string values: task
     * @param array  $io    the seams
     *
     * @return array
     */
    private static function _snapinRequest(string $token, array $query, array $io): array
    {
        $unauthorized = self::_text(401, 'unauthorized');
        $taskID = (string)($query['task'] ?? '');
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)
            || 1 !== preg_match(self::ID_PATTERN, $taskID)
        ) {
            return $unauthorized;
        }
        $row = $io['rows'](
            'SELECT `stID`, `stJobID`, `stSnapinID`, `stState`, `sjHostID` '
            . 'FROM `snapinTasks` JOIN `snapinJobs` ON `sjID` = `stJobID` '
            . 'WHERE `stID` = :id',
            [':id' => (int)$taskID]
        )[0] ?? null;
        if (null === $row
            || (int)$row['stID'] !== (int)$taskID
            || !in_array((int)$row['stState'], array_map('intval', $io['snapinStates']()), true)
        ) {
            return $unauthorized;
        }
        $hostID = (int)$row['sjHostID'];
        $snapinID = (int)$row['stSnapinID'];
        $who = sprintf('snapin task %d', (int)$taskID);
        $snapin = $io['rows'](
            'SELECT `sFilePath` FROM `snapins` WHERE `sID` = :id',
            [':id' => $snapinID]
        )[0] ?? null;
        $groups = array_map(
            'intval',
            array_column(
                $io['rows'](
                    'SELECT `sgaStorageGroupID` FROM `snapinGroupAssoc` '
                    . 'WHERE `sgaSnapinID` = :id',
                    [':id' => $snapinID]
                ),
                'sgaStorageGroupID'
            )
        );
        $name = null === $snapin ? '' : basename((string)$snapin['sFilePath']);
        if ($name === \FOG\Util\SyncPathRules::SNAPIN_PICK_STAGE) {
            $name = '';
        }
        $unavailable = [] === $groups || '' === $name || '.' === $name || '..' === $name;
        $binds = [];
        $marks = [];
        foreach (array_values(array_unique($groups)) as $i => $group) {
            $marks[] = ':g' . $i;
            $binds[':g' . $i] = $group;
        }
        $nodes = $unavailable ? [] : $io['rows'](
            'SELECT `ngmID`, `ngmHostname`, `ngmSnapinPath` '
            . 'FROM `nfsGroupMembers` WHERE `ngmGroupID` IN ('
            . implode(',', $marks) . ') ORDER BY `ngmID`',
            $binds
        );
        // The token is made with the key of the node that serves it (#2998,
        // ADR 0063), so a node checks it with its own key: the token of node
        // A matches no key of node B. The node that matches serves the file.
        $abs = null;
        $matched = false;
        foreach ($nodes as $node) {
            if (!$io['isLocal'](trim((string)$node['ngmHostname']))) {
                continue;
            }
            $key = (string)$io['snapinSecret']((int)$node['ngmID']);
            if ('' === $key
                || !hash_equals(
                    Snapins::contentToken((int)$taskID, $hostID, $snapinID, $key),
                    $token
                )
            ) {
                continue;
            }
            $matched = true;
            // The real file must sit inside the real snapin root, so a
            // symlink that leaves it is refused.
            // realpath('') is the working directory, so an empty path is
            // refused first.
            $path = trim((string)$node['ngmSnapinPath']);
            $root = '' === $path ? false : realpath($path);
            if (false === $root) {
                continue;
            }
            $real = realpath(rtrim($root, '/') . '/' . $name);
            if (false === $real
                || 0 !== strpos($real, rtrim($root, '/') . '/')
                || !is_file($real)
                || !is_readable($real)
            ) {
                continue;
            }
            $abs = $real;
            break;
        }
        // No record of this machine holds a key the token matches: one answer
        // for every cause, as above. That includes a machine that holds no
        // node of the snapin's groups: it has no key to check the token with,
        // and a 503 here would tell a caller without a valid token which task
        // ids are open. A 503 comes only after a key verified the token.
        if (!$matched) {
            return $unauthorized;
        }
        if (null === $abs) {
            return self::_text(503, 'unavailable');
        }
        // The file opens before anything is marked, as Snapins::stream()
        // does: a failed open leaves the task as it was.
        $fh = $io['openSnapin']($abs);
        if (false === $fh) {
            return self::_text(503, 'unavailable');
        }
        // Canceled since the read above: the answer an ended task gets there.
        if (false === $io['markSnapin']($hostID, (int)$taskID)) {
            return $unauthorized;
        }
        if (!$io['sendSnapin']($fh, $abs)) {
            $io['log'](sprintf('FOG content: could not send a snapin to %s', $who));
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => '', 'body' => ''];
    }
    /**
     * The one gate both a task token and a transfer token pass.
     *
     * The order of the answers, first match wins:
     *
     *  - 503 the node's record is not this machine, or the web server has no
     *    send path;
     *  - 404 an operation that is not in $ops;
     *  - 403 an image id that is not $allowedImageID;
     *  - 404 no such image;
     *  - 503 FOG changes the engine of the image, or its selected storage
     *    pool cannot be read or has no send path (_readablePool());
     *  - then the manifest, or the file or index the request names.
     *
     * @param int      $nodeID         the node whose record must be this machine
     * @param int      $allowedImageID the one image the token reads
     * @param array    $ops            the operations the token may use
     * @param int|null $generation     the generation to read, or null for the
     *                                 image's current one (a task); a transfer
     *                                 passes the generation it was granted
     * @param string   $who            the caller, for the send log
     * @param array    $query          the query string values: op, imageid, path
     * @param array    $io             the seams
     * @param array|null $archive      the task-bound Ready source
     *
     * @return array
     */
    private static function _serve(
        int $nodeID,
        int $allowedImageID,
        array $ops,
        ?int $generation,
        string $who,
        array $query,
        array $io,
        ?array $archive = null
    ): array {
        $node = $io['rows'](
            'SELECT `ngmHostname`, `ngmRootPath` FROM `nfsGroupMembers` '
            . 'WHERE `ngmID` = :id',
            [':id' => $nodeID]
        )[0] ?? null;
        if (null === $node
            || !$io['isLocal'](trim((string)$node['ngmHostname']))
            || !ContentSender::available($archive['root'] ?? null)
        ) {
            return self::_text(503, 'unavailable');
        }
        $op = (string)($query['op'] ?? '');
        if (!in_array($op, $ops, true)) {
            return self::_text(404, 'not found');
        }
        $imageID = (string)($query['imageid'] ?? '');
        if (1 !== preg_match(self::ID_PATTERN, $imageID)
            || (int)$imageID !== $allowedImageID
        ) {
            return self::_text(403, 'forbidden');
        }
        $image = $io['rows'](
            'SELECT `imagePath`, `imageGeneration`, `imageDataState` FROM `images` '
            . 'WHERE `imageID` = :id',
            [':id' => (int)$imageID]
        )[0] ?? null;
        if (null === $image) {
            return self::_text(404, 'not found');
        }
        $poolRoot = null === $archive
            ? self::_readablePool((int)$imageID, $nodeID, $image, $who, $io)
            : ($archive['root'] ?? null);
        if (null === $poolRoot) {
            return self::_text(503, 'unavailable');
        }
        if (null === $generation) {
            $generation = (int)$image['imageGeneration'];
        }
        if ('manifest' === $op) {
            return self::_manifest((int)$imageID, $generation, $io);
        }
        $path = (string)($query['path'] ?? '');
        if ('index' === $op) {
            return self::_index(
                (int)$imageID,
                $generation,
                $path,
                (string)$image['imagePath'],
                $who,
                $io,
                $poolRoot
            );
        }
        return self::_file(
            (int)$imageID,
            $generation,
            $path,
            $archive['path'] ?? (string)$image['imagePath'],
            $who,
            $io,
            $poolRoot,
            null !== $archive
        );
    }
    /**
     * Answer one request that holds a transfer token (ADR 0055, D4).
     *
     * The token reads one image at one generation from one node, so the
     * answers follow the task path, with these differences: the generation is
     * the one the grant named (ctGeneration), never the image's current
     * generation, and op=index is allowed, so the chunk pull works across
     * servers. The answers and their order are _serve()'s.
     *
     * @param array $transfer ctID, ctImageID, ctGeneration and ctNodeID of the
     *                        row _transfer() accepted
     * @param array $query    the query string values: op, imageid, path
     * @param array $io       the seams
     *
     * @return array
     */
    private static function _transferRequest(
        array $transfer,
        array $query,
        array $io
    ): array {
        // The granted generation, not the image's current one: a capture
        // that moves the image on must not change what this grant reads.
        return self::_serve(
            (int)$transfer['ctNodeID'],
            (int)$transfer['ctImageID'],
            ['manifest', 'file', 'index'],
            (int)$transfer['ctGeneration'],
            sprintf('transfer %d', (int)$transfer['ctID']),
            $query,
            $io
        );
    }
    /**
     * The live transfer row that holds this token, or null (ADR 0055, D4).
     *
     * The row must be unexpired, and the API token that minted it must still
     * pass transferAllowed(). Any failed lookup, and any error, is null: it
     * fails closed, so a revoked token, a narrowed scope or a site change
     * stops the transfer at the next request.
     *
     * @param string $token the Bearer token
     * @param array  $io    the seams
     *
     * @return array|null ctID, ctImageID, ctGeneration, ctNodeID and
     *                    ctAPITokenID
     */
    private static function _transfer(string $token, array $io): ?array
    {
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $rows = $io['rows'](
            'SELECT `ctID`, `ctTokenHash`, `ctImageID`, `ctGeneration`, '
            . '`ctNodeID`, `ctAPITokenID` FROM `contentTransfers` '
            . 'WHERE `ctTokenHash` = :hash AND `ctExpires` > :now',
            [':hash' => $hash, ':now' => (string)$io['storageNow']()]
        );
        foreach ($rows as $row) {
            // The SQL match can fold case or trailing space (collation), so
            // this guards against that folding, not against timing.
            if (!hash_equals((string)$row['ctTokenHash'], $hash)) {
                continue;
            }
            // The minting token is checked again on every request.
            if (!$io['transferAllowed'](
                (int)$row['ctAPITokenID'],
                (int)$row['ctImageID'],
                $token
            )) {
                return null;
            }
            return $row;
        }
        return null;
    }
    /**
     * Whether an address is the replication address of a node (ADR 0076).
     *
     * Only for a pull that the node signed with its own key. All nodes know the
     * shared secret, so with that one the registered address alone tells the
     * nodes apart.
     *
     * @param int    $nodeID the node that signed the request
     * @param string $source the source address, a valid IP address
     * @param array  $io     the seams
     *
     * @return bool
     */
    private static function _isReplicationAddress(int $nodeID, string $source, array $io): bool
    {
        $address = trim((string)(($io['rows'](
            'SELECT `ngmReplicationIP` FROM `nfsGroupMembers` WHERE `ngmID` = :id',
            [':id' => $nodeID]
        )[0] ?? [])['ngmReplicationIP'] ?? ''));

        return false !== filter_var($address, FILTER_VALIDATE_IP) && inet_pton($address) === inet_pton($source);
    }
    /**
     * Whether an enabled image of the storage group of a node is, on the node
     * and on its master, in folders that are attached to one image store (ADR
     * 0076), and the master serves images over HTTPS. The caller checked the
     * node, its key and its master.
     *
     * @return bool
     */
    private static function _isOnStore(int $nodeID, int $masterID, int $imageID): bool
    {
        $rows = ContentToken::rows(
            'SELECT 1 FROM `images` JOIN `imageGroupAssoc` ON `igaImageID` = `imageID`'
            . ' JOIN `nfsGroupMembers` AS `n` ON `n`.`ngmGroupID` = `igaStorageGroupID`'
            . ' JOIN `nfsGroupMembers` AS `m` ON `m`.`ngmGroupID` = `igaStorageGroupID`'
            . " WHERE `imageID` = :image AND `n`.`ngmID` = :node AND `m`.`ngmID` = :master AND `imageEnabled` = '1'"
            . " AND `m`.`ngmServeHttps` = '1' AND TRIM(`m`.`ngmTlsPin`) <> '' LIMIT 1",
            [':image' => $imageID, ':node' => $nodeID, ':master' => $masterID]
        );
        return [] !== $rows && StorePlaces::isImageShared($imageID, $nodeID, $masterID);
    }
    /**
     * Answer one node request: a storage node pulls an image of its group
     * from the group's master (ADR 0046, step 2).
     *
     * The credential is an EC signature of the puller (X-FOG-Node-Sig, ADR
     * 0063), checked with the public key in nodeIdentities, and a source
     * address that must be the named node's registered address, or its
     * replication address (_isReplicationAddress()). The signed text holds the request (op, imageid, nodeid, path, node id) and the
     * time, which limits replay to MAX_SKEW seconds (see nodeText()). A
     * puller with no enrolled key can still use the old HMAC keyed with
     * FOG_STORAGENODE_MYSQLPASS, on the main server only; a node install
     * holds no such secret. The order of the answers, first match wins:
     *
     *  - 503 no signature, and no FOG_STORAGENODE_MYSQLPASS to check a MAC;
     *  - 401 a node header is missing, the time is more than MAX_SKEW
     *    seconds off, or the MAC does not match;
     *  - 403 the node record is missing or disabled, its address is not an
     *    IP literal, or it is not the source address; or nodeid is not the
     *    master of the node's group;
     *  - 503 the nodeid record is not this machine, or the web server has no
     *    send path;
     *  - 404 an unknown operation;
     *  - 403 op=probe from a node with no enrolled key;
     *  - 403 an image id that is not a number;
     *  - 404 no such image;
     *  - 403 the node does not pull this image (StorageNode::pullEligible()),
     *    and for op=probe does not have it on the store of this master either
     *    (_isOnStore());
     *  - 503 FOG changes the engine of the image, or its selected storage
     *    pool cannot be read or has no send path (_readablePool());
     *  - for op=probe, 400 a path that is not the name of a probe file, else
     *    200 (_probe());
     *  - then the task path's rules: the manifest of the current generation,
     *    or a file it names.
     *
     * @param array $query the query string values: op, imageid, nodeid, path
     * @param array $io    the seams
     * @param array $peer  id, time, mac (the X-FOG-Node-* headers) and addr
     *                     (REMOTE_ADDR)
     *
     * @return array
     */
    private static function _nodeRequest(array $query, array $io, array $peer): array
    {
        $replica = self::REPLICA_FILE_INFO === ($query['op'] ?? null);
        $secret = $replica ? '' : (string)$io['secret']();
        $id = (string)($peer['id'] ?? '');
        $time = (string)($peer['time'] ?? '');
        $mac = (string)($peer['mac'] ?? '');
        $sig = (string)($peer['sig'] ?? '');
        // A node signs the pull with its own report key (X-FOG-Node-Sig,
        // #2998). The main server alone still takes the old shared-secret MAC,
        // for a node that has no enrolled key (one release, ADR 0063).
        if ($replica && '' === $sig) {
            return self::_text(401, 'unauthorized');
        }
        if ('' === $sig && '' === $secret) {
            return self::_text(503, 'unavailable');
        }
        if ('' === $id || ('' === $mac && '' === $sig)
            || 1 !== preg_match('/^[0-9]{1,12}$/', $time)
            || abs((int)$io['now']() - (int)$time) > self::MAX_SKEW
        ) {
            return self::_text(401, 'unauthorized');
        }
        $op = (string)($query['op'] ?? '');
        $imageID = (string)($query['imageid'] ?? '');
        $nodeID = (string)($query['nodeid'] ?? '');
        $path = (string)($query['path'] ?? '');
        // The approved key of the requesting record, if it has one. A record
        // with a key is never taken on the shared secret.
        $pem = 1 === preg_match(self::ID_PATTERN, $id)
            ? (string)(($io['rows'](
                'SELECT `niPublicKey` FROM `nodeIdentities` WHERE `niNodeID` = :id',
                [':id' => (int)$id]
            )[0] ?? [])['niPublicKey'] ?? '')
            : '';
        if ('' !== $pem) {
            if ('' === $sig
                || !NodeIdentity::verifyText(
                    $pem,
                    self::nodeText($op, $imageID, $nodeID, $path, $id, $time),
                    $sig
                )
            ) {
                return self::_text(401, 'unauthorized');
            }
        } else {
            $expect = self::nodeMac($secret, $op, $imageID, $nodeID, $path, $id, $time);
            if ('' === $secret || '' === $mac || !hash_equals($expect, $mac)) {
                return self::_text(401, 'unauthorized');
            }
        }
        // Who is calling: the registered address of the named record must
        // be the source address. No DNS lookup.
        $requester = 1 === preg_match(self::ID_PATTERN, $id)
            ? ($io['rows'](
                'SELECT `ngmID`, `ngmIsEnabled`, `ngmHostname`, `ngmGroupID` '
                . 'FROM `nfsGroupMembers` WHERE `ngmID` = :id',
                [':id' => (int)$id]
            )[0] ?? null)
            : null;
        $registered = null === $requester ? '' : trim((string)$requester['ngmHostname']);
        $source = (string)($peer['addr'] ?? '');
        if (null === $requester || 1 !== (int)$requester['ngmIsEnabled']) {
            return self::_text(403, 'forbidden');
        }
        // A record registered by host name never matches: there is no DNS
        // lookup. The fault line tells the operator why its pull fails.
        if (!filter_var($registered, FILTER_VALIDATE_IP)) {
            self::logFault(
                sprintf(
                    'FOG content: node %d is registered by host name, not by IP address, so it cannot pull',
                    (int)$id
                )
            );
            return self::_text(403, 'forbidden');
        }
        if (!filter_var($source, FILTER_VALIDATE_IP)
            || (inet_pton($registered) !== inet_pton($source)
            && ($replica || '' === $pem || !self::_isReplicationAddress((int)$id, $source, $io)))
        ) {
            return self::_text(403, 'forbidden');
        }
        if ($replica) {
            return self::_replicaFileInfo($requester, $imageID, $nodeID, $path, $io);
        }
        $master = StorageNode::groupMasterRow((int)$requester['ngmGroupID'], $io['rows']);
        if (null === $master
            || 1 !== preg_match(self::ID_PATTERN, $nodeID)
            || (int)$nodeID !== (int)$master['ngmID']
        ) {
            return self::_text(403, 'forbidden');
        }
        $node = $io['rows'](
            'SELECT `ngmHostname`, `ngmRootPath` FROM `nfsGroupMembers` '
            . 'WHERE `ngmID` = :id',
            [':id' => (int)$nodeID]
        )[0] ?? null;
        if (null === $node
            || !$io['isLocal'](trim((string)$node['ngmHostname']))
            || !ContentSender::available()
        ) {
            return self::_text(503, 'unavailable');
        }
        // op=index is for a node only (the chunk index of a file, ADR 0046);
        // the Bearer path above does not list it. So is op=probe.
        if (!in_array($op, ['manifest', 'file', 'index', 'probe'], true)) {
            return self::_text(404, 'not found');
        }
        // Every node knows the old shared secret, so it does not say who asks.
        if ('probe' === $op && '' === $pem) {
            return self::_text(403, 'forbidden');
        }
        if (1 !== preg_match(self::ID_PATTERN, $imageID)) {
            return self::_text(403, 'forbidden');
        }
        $image = $io['rows'](
            'SELECT `imagePath`, `imageGeneration`, `imageDataState` FROM `images` '
            . 'WHERE `imageID` = :id',
            [':id' => (int)$imageID]
        )[0] ?? null;
        if (null === $image) {
            return self::_text(404, 'not found');
        }
        // A node that pulls nothing asks this too, for an image that it has on
        // the store of this master: it takes over the check of the image then.
        if (!$io['pulls']((int)$id, (int)$imageID)
            && ('probe' !== $op || !$io['shares']((int)$id, (int)$nodeID, (int)$imageID))
        ) {
            return self::_text(403, 'forbidden');
        }
        $who = sprintf('node %d', (int)$id);
        $poolRoot = self::_readablePool((int)$imageID, (int)$nodeID, $image, $who, $io);
        if (null === $poolRoot) {
            return self::_text(503, 'unavailable');
        }
        if ('probe' === $op) {
            return self::_probe($poolRoot, (string)$image['imagePath'], $path);
        }
        $generation = (int)$image['imageGeneration'];
        if ('manifest' === $op) {
            return self::_manifest((int)$imageID, $generation, $io);
        }
        if ('index' === $op) {
            return self::_index(
                (int)$imageID,
                $generation,
                $path,
                (string)$image['imagePath'],
                $who,
                $io,
                $poolRoot
            );
        }
        return self::_file(
            (int)$imageID,
            $generation,
            $path,
            (string)$image['imagePath'],
            $who,
            $io,
            $poolRoot
        );
    }

    /**
     * Whether the folder of an image, or a folder above it in the pool, has the
     * probe file that a node made (StoreProof, ADR 0076). It answers for the
     * name of a probe file only, so a node cannot ask for another file. It says
     * "not seen" only from a folder that it can read: the node deletes files
     * after that answer, and a master that lost its mount knows nothing about
     * them.
     *
     * @param string $root      the root of the image's storage pool
     * @param string $imagePath the image's folder under it
     * @param string $name      the name of the file
     *
     * @return array
     */
    private static function _probe(string $root, string $imagePath, string $name): array
    {
        if (!StoreId::isProbeName($name)) {
            return self::_text(400, 'bad request');
        }
        $folder = trim($imagePath, '/');
        $full = rtrim($root, '/') . "/$folder";
        clearstatcache(true, $full);
        // is_executable(): without it, no file in the folder can be looked up.
        if ('' === $folder || in_array('..', explode('/', $folder), true)
            || !is_dir($full) || !is_readable($full) || !is_executable($full)
        ) {
            return self::_text(503, 'unavailable');
        }
        // Also in the folders above: the node makes the file there before it
        // replaces a link on the way to the image folder.
        $isSeen = false;
        $at = rtrim($root, '/');
        foreach (array_merge([''], explode('/', $folder)) as $part) {
            $at .= '' === $part ? '' : "/$part";
            $isSeen = $isSeen || 'file' === self::_kind(self::_lstat("$at/$name"));
        }
        return ['status' => 200, 'type' => 'application/json', 'body' => (string)json_encode(['seen' => $isSeen])];
    }

    /**
     * Confirm a file on the recipient after authorizing a master of the image.
     * The master may ask about a node it copies the image to: a node of its
     * own group, or the master of another group of the image.
     *
     * @return array{status: int, type: string, body: string}
     */
    private static function _replicaFileInfo(
        array $requester,
        string $imageID,
        string $recipientID,
        string $path,
        array $io
    ): array {
        if (1 !== preg_match(self::ID_PATTERN, $imageID) || 1 !== preg_match(self::ID_PATTERN, $recipientID)) {
            return self::_text(403, 'forbidden');
        }
        $sourceGroup = (int)$requester['ngmGroupID'];
        $master = StorageNode::groupMasterRow($sourceGroup, $io['rows']);
        if (null === $master || (int)$master['ngmID'] !== (int)$requester['ngmID']) {
            return self::_text(403, 'forbidden');
        }
        $recipient = $io['rows'](
            'SELECT `ngmHostname`, `ngmIsEnabled`, `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` = :id',
            [':id' => (int)$recipientID]
        )[0] ?? null;
        if (null === $recipient || 1 !== (int)$recipient['ngmIsEnabled']
            || !$io['isLocal'](trim((string)$recipient['ngmHostname']))
        ) {
            return self::_text(403, 'forbidden');
        }
        $groups = $io['rows'](
            'SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = :image',
            [':image' => (int)$imageID]
        );
        $imageGroups = array_map('intval', array_column($groups, 'igaStorageGroupID'));
        $group = (int)$recipient['ngmGroupID'];
        if (!in_array($sourceGroup, $imageGroups, true) || !in_array($group, $imageGroups, true)
            || (int)$recipientID === (int)$requester['ngmID']
        ) {
            return self::_text(403, 'forbidden');
        }
        if ($group !== $sourceGroup) {
            $master = StorageNode::groupMasterRow($group, $io['rows']);
            if (null === $master || (int)$master['ngmID'] !== (int)$recipientID) {
                return self::_text(403, 'forbidden');
            }
        }
        if (self::REPLICA_IMAGE_FILE !== $path && !ImageArchiveStore::validNewPath($path)) {
            return self::_text(400, 'invalid file path');
        }
        $snapshot = self::replicaSnapshot((int)$imageID, (int)$recipientID, $path, $io);
        $info = null === $snapshot ? null : ReplicaFileHash::request($snapshot, $io['replicaHashDir']());
        return null === $info
            ? self::_text(503, 'unavailable')
            : ['status' => isset($info['sha256']) ? 200 : 202, 'type' => 'application/json', 'body' => (string)json_encode($info)];
    }

    /**
     * Resolve a local replica and take the file identity used for confirmation.
     * The worker calls this again to reject stale queue entries before reading.
     *
     * The generation of the image is not part of it. The answer is about the
     * bytes of this file, and the sender compares them with its own generation.
     *
     * @throws \Exception when a read fails
     *
     * @return array|null node, image, path, folder, file, and file identity
     */
    public static function replicaSnapshot(int $imageID, int $nodeID, string $path, array $io = []): ?array
    {
        $io += self::defaultIo();
        $isImage = self::REPLICA_IMAGE_FILE === $path;
        if (!$isImage && !ImageArchiveStore::validNewPath($path)) {
            return null;
        }
        $image = $io['replicaRows'](
            'SELECT `imagePath`, `imageDataState` FROM `images` WHERE `imageID` = :id',
            [':id' => $imageID]
        )[0] ?? null;
        if (null === $image || '' !== ImagingEngine::stateRefusal($image['imageDataState'] ?? null)) {
            return null;
        }
        $node = $io['replicaRows'](
            'SELECT `ngmHostname`, `ngmIsEnabled` FROM `nfsGroupMembers` WHERE `ngmID` = :id',
            [':id' => $nodeID]
        )[0] ?? null;
        if (null === $node || 1 !== (int)$node['ngmIsEnabled'] || !$io['isLocal'](trim((string)$node['ngmHostname']))) {
            return null;
        }
        $managedRoot = $io['replicaPool']($imageID, $nodeID);
        if (null === $managedRoot) {
            return null;
        }
        $root = rtrim($managedRoot, '/');
        $imagePath = trim((string)$image['imagePath'], '/');
        if ('' === $root || !ImageArchiveStore::validNewPath($imagePath)
            || (!$isImage && $io['replicaForeign']($imageID, $imagePath, $path))
        ) {
            return null;
        }
        // REPLICA_IMAGE_FILE names the image path itself. A folder there is
        // refused below, as every entry that is not a regular file.
        $file = $root . '/' . $imagePath . ($isImage ? '' : '/' . $path);
        $folder = $isImage ? dirname($file) : $root . '/' . $imagePath;
        clearstatcache(true);
        if (realpath($folder) !== $folder || realpath($file) !== $file) {
            return null;
        }
        $entry = self::_lstat($file);
        if (null === $entry || 'file' !== self::_kind($entry)) {
            return null;
        }
        return [
            'node' => $nodeID, 'image' => $imageID, 'path' => $path,
            'folder' => $folder, 'file' => $file,
            'size' => $entry['size'], 'mtime' => $entry['mtime'], 'ctime' => $entry['ctime'],
            'dev' => $entry['dev'], 'ino' => $entry['ino']
        ];
    }

    /**
     * Whether the image or the node of a stored hash is gone.
     *
     * @throws \Exception when the read fails
     */
    public static function replicaGone(int $imageID, int $nodeID): bool
    {
        $rows = self::defaultIo()['replicaRows'];
        return [] === $rows('SELECT `imageID` FROM `images` WHERE `imageID` = :id', [':id' => $imageID])
            || [] === $rows('SELECT `ngmID` FROM `nfsGroupMembers` WHERE `ngmID` = :id', [':id' => $nodeID]);
    }

    /**
     * The size and whole hash of one stable file within the caller's root.
     *
     * @param array|null $expect the replicaSnapshot() that the open file must match
     *
     * @return array{size: int, sha256: string}|null
     */
    public static function fileInfo(string $file, string $prefix, int $readLimit = 0, ?array $expect = null): ?array
    {
        $identity = array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']);
        $entry = self::_lstat($file);
        if (null === $entry || 'file' !== self::_kind($entry)) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if (false === $handle) {
            return null;
        }
        try {
            if (!self::confined($handle, $prefix, $file)) {
                return null;
            }
            $before = fstat($handle);
            // The order of the keys differs, so this compare is not strict.
            if (false === $before
                || (null !== $expect && array_intersect_key($before, $identity) != array_intersect_key($expect, $identity))
            ) {
                return null;
            }
            $hash = hash_init('sha256');
            $size = 0;
            $started = microtime(true);
            do {
                $read = hash_update_stream($hash, $handle, $readLimit > 0 ? 4194304 : -1);
                $size += $read;
                if ($readLimit > 0 && $read > 0) {
                    $delay = $size / ($readLimit * 1048576) - (microtime(true) - $started);
                    if ($delay > 0) {
                        usleep((int)($delay * 1000000));
                    }
                }
            } while ($readLimit > 0 && $read > 0 && !feof($handle));
            $after = fstat($handle);
            if (false === $after || $size !== $before['size']
                || array_intersect_key($before, $identity) !== array_intersect_key($after, $identity)
                || !self::confined($handle, $prefix, $file)
            ) {
                return null;
            }
            return ['size' => $size, 'sha256' => hash_final($hash)];
        } finally {
            fclose($handle);
        }
    }

    /** Resolve an authorized Current read and confirm its web-server mapping. */
    private static function _readablePool(
        int $imageID,
        int $nodeID,
        array $image,
        string $who,
        array $io
    ): ?string {
        if ('' !== ImagingEngine::stateRefusal($image['imageDataState'] ?? null)) {
            return null;
        }
        try {
            $root = $io['readPool']($imageID, $nodeID);
        } catch (\RuntimeException $error) {
            self::logFault(sprintf('FOG content: %s: %s', $who, $error->getMessage()));
            return null;
        }
        if (ContentSender::available($root)) {
            return $root;
        }
        // Only here: the node that asks gets a 503 with no reason (#4714).
        self::logFaultOnce(
            sprintf(
                _('FOG cannot send image files from the folder %1$s of this storage node: its web server is set up for the folder %2$s. For the image path of the node, set STORAGE_image_share_path in /opt/fog/.fogsettings first. Then run the FOG installer again on this storage node.'),
                (string)$root,
                '' === ContentSender::root() ? _('(none)') : ContentSender::root()
            ),
            86400
        );
        return null;
    }
    /**
     * The X-FOG-Node-Mac of a node request. The node signs with it and the
     * endpoint checks it. Each field is the text as the endpoint reads it;
     * the path is '' for a manifest.
     *
     * @param string $secret  FOG_STORAGENODE_MYSQLPASS
     * @param string $op      manifest, file or index
     * @param string $imageID the image id
     * @param string $nodeID  the master's record id (the nodeid parameter)
     * @param string $path    the file path, URL-decoded
     * @param string $id      the requesting node's record id
     * @param string $time    Unix seconds
     *
     * @return string the hex HMAC-SHA256
     */
    public static function nodeMac(
        string $secret,
        string $op,
        string $imageID,
        string $nodeID,
        string $path,
        string $id,
        string $time
    ): string {
        return hash_hmac(
            'sha256',
            self::nodeText($op, $imageID, $nodeID, $path, $id, $time),
            $secret
        );
    }
    /**
     * The text of a node request that is signed, with the node key
     * (X-FOG-Node-Sig, #2998) or with the old shared secret (nodeMac()).
     *
     * @param string $op      manifest, file, index or probe
     * @param string $imageID the image id
     * @param string $nodeID  the master's record id (the nodeid parameter)
     * @param string $path    the file path, URL-decoded
     * @param string $id      the requesting node's record id
     * @param string $time    Unix seconds
     *
     * @return string
     */
    public static function nodeText(
        string $op,
        string $imageID,
        string $nodeID,
        string $path,
        string $id,
        string $time
    ): string {
        return "content\n" . $op . "\n" . $imageID . "\n" . $nodeID . "\n"
            . $path . "\n" . $id . "\n" . $time;
    }
    /**
     * The default seams: the FOG database, this machine's addresses, and the
     * states of a live task.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            'readPool' => static function (int $imageID, int $nodeID): string {
                return StoragePaths::resolve(new Image($imageID), new StorageNode($nodeID), true)['path'];
            },
            'replicaPool' => static function (int $imageID, int $nodeID): ?string {
                $placement = StoragePaths::placement(new Image($imageID), new StorageNode($nodeID), true);
                return $placement['managed'] ? $placement['path'] : null;
            },
            // rows() answers a failed read with no rows. This one throws.
            'replicaRows' => static function (string $sql, array $binds): array {
                $query = self::$DB->link()->prepare($sql);
                $query->execute($binds);
                return $query->fetchAll(\PDO::FETCH_ASSOC);
            },
            'replicaHashDir' => [ReplicaFileHash::class, 'directory'],
            'replicaForeign' => static function (int $imageID, string $folder, string $path): bool {
                $nested = array_column(Image::foldersInside($folder, $imageID), 'below');
                return null !== Image::insideFolder($path, $nested);
            },
            'rows' => [ContentToken::class, 'rows'],
            'poolWrite' => [StoragePaths::class, 'assertPoolWrite'],
            'capturePool' => [StoragePaths::class, 'capturePool'],
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'liveStates' => function (): array {
                return TaskState::getLiveStates();
            },
            // A snapin download (ADR 0046, step 5a): the states in which the
            // task is open (the set Snapins::queue() lists), the secret (never
            // made here), the marking, the send and the log line.
            'snapinStates' => function (): array {
                return array_merge(
                    (array)TaskState::getQueuedStates(),
                    [TaskState::getProgressState()]
                );
            },
            // The content key of one node record of this machine (#2998). A
            // storage node holds its own key only, from nodeCreds; the main
            // server derives it. An old main server mints with the root
            // secret, which a node with no cached key still reads.
            'snapinSecret' => function (int $nodeID = 0): string {
                if (FOGService::onStorageNodeInstall()) {
                    $key = NodeCredsCache::contentKey($nodeID);
                    return '' !== $key ? $key : Snapins::contentSecret(false);
                }
                $root = Snapins::contentSecret(false);
                return '' === $root ? '' : Snapins::nodeContentKey($nodeID, $root);
            },
            // False when the task has ended (#3447).
            'markSnapin' => function (int $hostID, int $taskID): ?bool {
                // A storage node writes nothing (#2988, ADR 0062): the main
                // server marks the task. The file streams when it does not
                // answer, or refuses for another reason than an ended run.
                // An older main server does not name the reason.
                if (!NodeWrites::route(['op' => 'snapinStart', 'task' => $taskID], $result)) {
                    return empty($result['ended']) ? null : false;
                }
                return Snapins::markInProgress(new Host($hostID), new SnapinTask($taskID));
            },
            'peerSnapinHttps' => [SnapinTransfer::class, 'isHttps'],
            'peerSnapinGrant' => [SnapinTransfer::class, 'downloadGrant'],
            'peerSnapinSlot' => [SnapinTransfer::class, 'slot'],
            'openSnapin' => function (string $path) {
                return @fopen($path, 'rb');
            },
            'sendSnapin' => function ($fh, string $path): bool {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                set_time_limit(0);
                header('Content-Type: application/octet-stream');
                // The size of the open file: the path can name another one by now.
                header('Content-Length: ' . (string)(fstat($fh)['size'] ?? filesize($path)));
                // fpassthru() answers false when the read fails, so the
                // caller's "could not send" line can fire.
                $sent = fpassthru($fh) !== false;
                fclose($fh);
                return $sent;
            },
            'log' => function (string $line): void {
                FOGBase::logFault($line);
            },
            // A capture upload (#3028): the request method, the
            // CONTENT_LENGTH text ('' when absent) and a reader of the body.
            // The endpoint reads no server variable itself:
            // service/content.php passes the first two, and the defaults
            // answer no method and no length.
            'method' => function (): string {
                return '';
            },
            'length' => function (): string {
                return '';
            },
            'input' => function () {
                return @fopen('php://input', 'rb');
            },
            // A node request (ADR 0046, step 2): the clock, and whether the
            // node pulls the image, follow this seam.
            // The old shared secret: the main server only. A storage node
            // install has no such setting in its views and takes a node pull
            // by the puller's key alone (#2998, ADR 0063).
            'secret' => function (): string {
                return FOGService::onStorageNodeInstall()
                    ? ''
                    : (string)FOGBase::getSetting('FOG_STORAGENODE_MYSQLPASS');
            },
            'now' => function (): int {
                return time();
            },
            'pulls' => function (int $nodeID, int $imageID): bool {
                return StorageNode::pullEligible(
                    $nodeID,
                    $imageID,
                    [ContentToken::class, 'rows']
                );
            },
            'shares' => function (int $nodeID, int $masterID, int $imageID): bool {
                return self::_isOnStore($nodeID, $masterID, $imageID);
            },
            // A transfer token (ADR 0055, D4): the clock the grant stored
            // ctExpires in, which is the one APIToken uses for atExpires.
            'storageNow' => function (): string {
                return FOGBase::storageNow();
            },
            // Whether the API token that minted a transfer still passes (see
            // transferPasses()). Any error is false. It does not touch() the
            // token: content.php is not a use of the API.
            //
            // A storage node holds no token, user or role table in its views
            // (#2998), so it asks the main server over the signed channel
            // (operation transferCheck) and denies when no answer comes.
            'transferAllowed' => function (int $apiTokenID, int $imageID, string $token = ''): bool {
                if (FOGService::onStorageNodeInstall()) {
                    return self::askMainTransfer($token, $imageID);
                }
                return self::transferPasses($apiTokenID, $imageID);
            },
        ];
    }
    /**
     * The transport a test set for mainClient(); null makes a real one.
     *
     * @var NodeReportClient|null
     */
    private static $_client = null;
    /**
     * Sets the transport of mainClient() for a test. Call with no
     * argument to put it back.
     *
     * @param NodeReportClient|null $client the transport
     *
     * @return void
     */
    public static function useClientForTest(?NodeReportClient $client = null): void
    {
        self::$_client = $client;
    }
    /**
     * The signed channel on which a storage node asks the main server about
     * an image or a snapin transfer.
     *
     * @return NodeReportClient
     */
    public static function mainClient(): NodeReportClient
    {
        return self::$_client ?? new NodeReportClient([]);
    }
    /**
     * A storage node asks the main server whether a transfer still passes.
     * The node sends the Bearer token and the image; the main server finds
     * the grant, checks that it names a record of the node's key, and runs
     * transferPasses(). Anything but an explicit yes is a no.
     *
     * @param string $token   the Bearer token
     * @param int    $imageID the image the request reads
     *
     * @return bool
     */
    public static function askMainTransfer(string $token, int $imageID): bool
    {
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)) {
            return false;
        }
        try {
            $answer = self::mainClient()->send(
                [['op' => 'transferCheck', 'token' => $token, 'image' => $imageID]]
            );
        } catch (\Throwable $e) {
            return false;
        }
        $result = (array)($answer[0] ?? []);
        return true === ($result['ok'] ?? false) && true === ($result['allowed'] ?? false);
    }
    /**
     * Whether the API token that minted a transfer still passes: it
     * resolves (enabled, not expired, owner present, and for a token
     * an OAuth client issued, the client still enabled: the one
     * check APIToken::lookup() uses), its owner's permissions
     * narrowed by its scope list still cover imagetransfer.pull, and
     * the image is still in the owner's scope. Any error is false. It is the
     * check of the transferAllowed seam on the main server, and of the signed
     * operation transferCheck for a node.
     *
     * @param int $apiTokenID the minting API token
     * @param int $imageID    the image
     *
     * @return bool
     */
    public static function transferPasses(int $apiTokenID, int $imageID): bool
    {
        try {
            $row = new APIToken($apiTokenID);
            // refusal() also answers 'invalid' for a row that did not load.
            if (null !== $row->refusal()) {
                return false;
            }
            $ownerID = (int)$row->get('userID');
            $owner = Authorization::ownerPermissions($ownerID);
            $scopes = $row->scopes();
            $effective = null === $scopes
                ? $owner
                : Authorization::narrow($owner, $scopes);
            if (!Authorization::covers($effective, 'imagetransfer.pull')) {
                return false;
            }
            // The image's Allow remote pull box, read on every request
            // so unticking it stops a running pull at its next one.
            $ticked = ContentToken::rows(
                'SELECT `imageID` FROM `images` WHERE `imageID` = :id '
                . 'AND `imageAllowRemotePull` = 1',
                [':id' => $imageID]
            );
            if (count($ticked) < 1) {
                return false;
            }
            // Bind the token's scope for the object-scope check, as
            // an API request does. Without it a '*' owner is
            // unrestricted and skips the plugin's scope, though the
            // token is narrowed to imagetransfer.pull. Nothing else
            // binds a token in a content.php request, so clearing in
            // finally restores the request's own state.
            TokenScope::bind($ownerID, $scopes);
            try {
                return Authorization::objectInScope(
                    'image',
                    $imageID,
                    $ownerID
                );
            } finally {
                TokenScope::clear();
            }
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * The live task that holds this token, or null.
     *
     * @param string $token the Bearer token
     * @param array  $io    the seams
     *
     * @return array|null taskID, taskImageID and taskNFSMemberID
     */
    private static function _task(string $token, array $io): ?array
    {
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $states = array_values(array_unique(array_map('intval', $io['liveStates']())));
        if (count($states) < 1) {
            return null;
        }
        $binds = [':hash' => $hash];
        $marks = [];
        foreach ($states as $i => $state) {
            $marks[] = ':s' . $i;
            $binds[':s' . $i] = $state;
        }
        return self::_taskByHash(
            'SELECT `taskID`, `taskImageID`, `taskNFSMemberID`, `taskTypeID`, '
            . '`taskReadTokenHash`, `taskArchiveGeneration` FROM `tasks` '
            . 'WHERE `taskReadTokenHash` = :hash '
            . 'AND `taskStateID` IN (' . implode(',', $marks) . ')',
            $binds,
            'taskReadTokenHash',
            $io
        );
    }
    /**
     * The first task whose stored hash matches exactly.
     *
     * @param string $sql        the task lookup with a bound hash
     * @param array  $binds      the bound values, including :hash
     * @param string $hashColumn the selected hash field in the result row
     * @param array  $io         the seams
     *
     * @return array|null
     */
    private static function _taskByHash(
        string $sql,
        array $binds,
        string $hashColumn,
        array $io
    ): ?array {
        $hash = $binds[':hash'];
        foreach ($io['rows']($sql, $binds) as $row) {
            // The SQL match can fold case or trailing space (collation), so
            // this guards against that folding, not against timing.
            if (hash_equals((string)$row[$hashColumn], $hash)) {
                return $row;
            }
        }
        return null;
    }
    /**
     * The manifest of the image's current generation.
     *
     * @param int   $imageID    the image
     * @param int   $generation the image's current generation
     * @param array $io         the seams
     *
     * @return array
     */
    private static function _manifest(int $imageID, int $generation, array $io): array
    {
        $json = self::_encodeManifest($imageID, $generation, $io);
        if (null === $json) {
            return self::_text(404, 'not found');
        }
        if (false === $json) {
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => 'application/json', 'body' => $json];
    }
    /**
     * The exact manifest body this endpoint serves for op=manifest.
     *
     * One source: handle() serves it, and ContentToken::forTask() hashes it
     * into fogcontentmanifest, so FOS can check the body it fetches from a
     * node against the value the trusted hostinfo.php reply carries.
     *
     * @param int   $imageID    the image
     * @param int   $generation the generation to list
     * @param array $io         the seams: rows
     *
     * @return string|null the JSON, or null for no rows or an encode failure
     */
    public static function manifestBody(int $imageID, int $generation, array $io): ?string
    {
        $json = self::_encodeManifest($imageID, $generation, $io);
        return is_string($json) ? $json : null;
    }
    /**
     * The manifest JSON: a string, null for no rows, false for an encode
     * failure.
     *
     * @param int   $imageID    the image
     * @param int   $generation the generation to list
     * @param array $io         the seams: rows
     *
     * @return string|false|null
     */
    private static function _encodeManifest(int $imageID, int $generation, array $io)
    {
        $rows = $io['rows'](
            'SELECT `imfPath`, `imfSize`, `imfSha256` '
            . 'FROM `imageManifestFiles` '
            . 'WHERE `imfImageID` = :image AND `imfGeneration` = :gen '
            . 'ORDER BY `imfPath`, `imfID`',
            [':image' => $imageID, ':gen' => $generation]
        );
        if (count($rows) < 1) {
            return null;
        }
        $files = [];
        foreach ($rows as $row) {
            $files[] = [
                'path' => (string)$row['imfPath'],
                'size' => (int)$row['imfSize'],
                'sha256' => (string)$row['imfSha256'],
            ];
        }
        $json = json_encode(
            ['generation' => $generation, 'files' => $files],
            JSON_UNESCAPED_SLASHES
        );
        // Logged here, so both callers (op=manifest and the token path)
        // record the failure once.
        if (false === $json) {
            self::logFault('FOG content: a manifest could not be encoded');
        }
        return $json;
    }
    /**
     * One file the manifest names.
     *
     * @param int    $imageID    the image
     * @param int    $generation the image's current generation
     * @param string $path       the requested path
     * @param string $imagePath  the image's folder under the store
     * @param string $who        "task <id>" or "node <id>", for the log
     * @param array  $io         the seams
     *
     * @return array
     */
    private static function _file(
        int $imageID,
        int $generation,
        string $path,
        string $imagePath,
        string $who,
        array $io,
        ?string $poolRoot = null,
        bool $archived = false
    ): array {
        $refused = sprintf('FOG content: could not send a file of %s', $who);
        $target = self::_target($imageID, $generation, $path, $imagePath, $refused, $io);
        if (isset($target['response'])) {
            return $target['response'];
        }
        $folder = $target['folder'];
        $base = rtrim($poolRoot ?? ContentSender::root(), '/') . '/' . $folder;
        $abs = $base . '/' . $path;
        // A missing file is a 404, so FOS reports a missing file and not a
        // web-server fault. file_exists() is false for a dangling symlink too.
        if (!file_exists($abs)) {
            self::logFault(
                sprintf(
                    'FOG content: %s asked for a file its manifest names, '
                    . 'but the store does not hold it',
                    $who
                )
            );
            return self::_text(404, 'not found');
        }
        $real = realpath($abs);
        if ($archived) {
            $root = realpath((string)$poolRoot);
            if (false === $root || $real !== $root . '/' . $folder . '/' . $path) {
                return self::_text(503, 'unavailable');
            }
        } else {
            // ContentSender confines the file to the store. A Current file
            // must also stay within its own image folder (#3336).
            $dir = realpath($base);
            if (false === $dir || false === $real || 0 !== strpos($real, $dir . '/')) {
                self::logFault($refused);
                return self::_text(500, 'server error');
            }
        }
        // The file is there and inside the image's folder, so a refusal is
        // the web server's (a directory, an unreadable file, an image folder
        // that resolves outside the store). The resolved path is sent, so
        // send() resolves a path that has no links in it.
        if (!ContentSender::send($real, $poolRoot)) {
            self::logFault($refused);
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => '', 'body' => ''];
    }
    /**
     * The chunk index of one file the manifest names (op=index, node path
     * only). The checks of op=file come first, from the same helper. The
     * index sits under the selected pool. Its header must carry the
     * manifest's sha256 and size for the path, so a stale index is never served.
     *
     * @param int    $imageID    the image
     * @param int    $generation the image's current generation
     * @param string $path       the requested path
     * @param string $imagePath  the image's folder under the store
     * @param string $who        "node <id>", for the log
     * @param array  $io         the seams
     *
     * @return array
     */
    private static function _index(
        int $imageID,
        int $generation,
        string $path,
        string $imagePath,
        string $who,
        array $io,
        string $poolRoot
    ): array {
        $refused = sprintf('FOG content: could not send an index of %s', $who);
        $target = self::_target($imageID, $generation, $path, $imagePath, $refused, $io);
        if (isset($target['response'])) {
            return $target['response'];
        }
        $root = $poolRoot;
        // Resolve the path once: the header is read from, and the send is
        // of, the same file.
        $idx = ImageChunker::indexPath($root, $target['folder'], $path);
        if (null === $idx) {
            return self::_text(404, 'not found');
        }
        $header = ImageChunker::readHeaderAt($root, $idx);
        $row = $target['row'];
        if (null === $header
            || !is_string($header['sha256'] ?? null)
            || !is_int($header['size'] ?? null)
            || $header['sha256'] !== (string)$row['imfSha256']
            || $header['size'] !== (int)$row['imfSize']
        ) {
            return self::_text(404, 'not found');
        }
        if (!ContentSender::send($idx, $poolRoot)) {
            self::logFault($refused);
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => '', 'body' => ''];
    }
    /**
     * The checks op=file and op=index share, in one place so they cannot
     * drift: the path form, the manifest row, and the image folder.
     *
     * @param int    $imageID    the image
     * @param int    $generation the image's current generation
     * @param string $path       the requested path
     * @param string $imagePath  the image's folder under the store
     * @param string $refused    the fault-log line for an unusable image folder
     * @param array  $io         the seams
     *
     * @return array ['response' => the refusal], or ['row' => the manifest
     *               row, 'folder' => the image folder]
     */
    private static function _target(
        int $imageID,
        int $generation,
        string $path,
        string $imagePath,
        string $refused,
        array $io
    ): array {
        // The manifest is the index, so a path outside it is refused below.
        // This refuses the traversal forms too, whatever a manifest row
        // says: ContentSender confines a file to the store, and the image's
        // folder is narrower than that.
        if ('' === $path
            || '/' === $path[0]
            || false !== strpos($path, "\0")
            || array_intersect(explode('/', $path), ['', '.', '..'])
        ) {
            return ['response' => self::_text(404, 'not found')];
        }
        $rows = $io['rows'](
            'SELECT `imfPath`, `imfSize`, `imfSha256` FROM `imageManifestFiles` '
            . 'WHERE `imfImageID` = :image AND `imfGeneration` = :gen '
            . 'AND `imfPath` = :path',
            [':image' => $imageID, ':gen' => $generation, ':path' => $path]
        );
        // The column's collation can match a different case or a trailing
        // space. Only the exact path of the manifest is served.
        $named = null;
        foreach ($rows as $row) {
            if ((string)$row['imfPath'] === $path) {
                $named = $row;
            }
        }
        if (null === $named) {
            return ['response' => self::_text(404, 'not found')];
        }
        $folder = trim($imagePath, '/');
        if ('' === $folder || in_array('..', explode('/', $folder), true)) {
            // The lines go to the fault log, not PHP's error log: under
            // php-fpm that one is the pool's own file, which an operator does
            // not read. No line names the path, the store or the token.
            self::logFault($refused);
            return ['response' => self::_text(500, 'server error')];
        }
        return ['row' => $named, 'folder' => $folder];
    }
    /**
     * Answer one capture upload request: op=reset, op=put or op=commit
     * (#3028, ADR 0046 amended).
     *
     * The credential is the upload token of the task, as Authorization:
     * Bearer. The files go to <send root>/dev-https/<host MAC>/, a folder
     * that no NFS client can write. The order of the answers, first match
     * wins:
     *
     *  - 401 a token of the wrong shape, no task holds this token as its
     *    upload token (a read, transfer, snapin or
     *    node credential included), a task that is not live or not a
     *    capture, a node record that is not this machine, or a node that
     *    does not take captures. A failed lookup fails closed, as a 500;
     *  - 503 this machine's send root is not the node's image path;
     *  - 405 a method the operation does not take;
     *  - 400 a path, offset, size or sha256 of the wrong shape;
     *  - 411 a put with no Content-Length; 413 one above MAX_PIECE;
     *  - 409 the staging folder is missing or is not a folder, a symlink or
     *    another odd entry is in the way, a put at an offset that is not
     *    the size of the .part file, or another request holds the file;
     *  - 500 a write failed, the body was shorter than Content-Length, or
     *    the file could not be handed over;
     *  - 200 done.
     *
     * No operation creates dev-https/<MAC>/: the main server makes it when it
     * mints the token (UploadToken). So a late put cannot recreate it.
     *
     * @param string $token the Bearer token, '' when there was none
     * @param array  $query the query string values: op, path, offset, size,
     *                      sha256
     * @param array  $io    the seams
     *
     * @return array
     */
    private static function _upload(string $token, array $query, array $io): array
    {
        $unauthorized = self::_text(401, 'unauthorized');
        // The token alone names the task, as the read token does in _task():
        // FOS knows no task id. A task= value is not read.
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)) {
            return $unauthorized;
        }
        try {
            $found = self::_uploadFolder($token, $io);
        } catch (\Throwable $e) {
            // A failed read is never a write.
            $io['log']('FOG content: an upload lookup failed: ' . $e->getMessage());
            return self::_text(500, 'server error');
        }
        if (isset($found['response'])) {
            return $found['response'];
        }
        $op = (string)$query['op'];
        $method = strtoupper((string)$io['method']());
        $allowed = 'put' === $op ? ['PUT'] : ['POST', 'PUT'];
        if (!in_array($method, $allowed, true)) {
            return self::_text(405, 'method not allowed');
        }
        $name = (string)($query['path'] ?? '');
        if ('reset' !== $op
            && (1 !== preg_match(self::NAME_PATTERN, $name)
            || UploadToken::PART_SUFFIX === substr($name, -strlen(UploadToken::PART_SUFFIX)))
        ) {
            return self::_text(400, 'bad request');
        }
        $dir = $found['dir'];
        $prefix = $found['prefix'];
        try {
            if ('reset' === $op) {
                return self::_uploadReset($dir, $prefix, $io);
            }
            if ('put' === $op) {
                return self::_uploadPut($dir, $prefix, $name, $query, $io);
            }
            return self::_uploadCommit($dir, $prefix, $name, $query);
        } catch (\Throwable $e) {
            $io['log']('FOG content: an upload failed: ' . $e->getMessage());
            return self::_text(500, 'server error');
        }
    }
    /**
     * The staging folder of the task that holds this upload token.
     *
     * The task is found by the token's hash, as _task() finds a deploy task.
     *
     * @param string $token the Bearer token
     * @param array  $io    the seams
     *
     * @return array dir and prefix, or response
     */
    private static function _uploadFolder(string $token, array $io): array
    {
        $unauthorized = ['response' => self::_text(401, 'unauthorized')];
        $row = self::_taskByHash(
            'SELECT `taskID`, `taskHostID`, `taskStateID`, `taskNFSMemberID`, '
            . '`taskTypeID`, `taskUploadTokenHash`, `taskCapturePathID`, `ttKernelArgs` '
            . 'FROM `tasks` LEFT JOIN `taskTypes` ON `ttID` = `taskTypeID` '
            . 'WHERE `taskUploadTokenHash` = :hash',
            [':hash' => hash('sha256', $token)],
            'taskUploadTokenHash',
            $io
        );
        if (null === $row) {
            return $unauthorized;
        }
        $states = array_map('intval', $io['liveStates']());
        if (!in_array((int)$row['taskStateID'], $states, true)) {
            return $unauthorized;
        }
        // The capture test of TaskType::isCapture(): the two capture types,
        // or a type whose kernel arguments say so.
        $isCapture = in_array((int)$row['taskTypeID'], TaskType::CAPTURETASKS, true)
            || 1 === preg_match(TaskType::CAPTUREPATTERN, (string)$row['ttKernelArgs']);
        if (!$isCapture) {
            return $unauthorized;
        }
        $node = $io['rows'](
            'SELECT `ngmHostname`, `ngmRootPath`, `ngmServeHttps`, '
            . '`ngmAcceptUpload` FROM `nfsGroupMembers` WHERE `ngmID` = :id',
            [':id' => (int)$row['taskNFSMemberID']]
        )[0] ?? null;
        if (null === $node
            || !$io['isLocal'](trim((string)$node['ngmHostname']))
            || 1 !== (int)$node['ngmServeHttps']
            || 1 !== (int)$node['ngmAcceptUpload']
        ) {
            return $unauthorized;
        }
        $nodeID = (int)$row['taskNFSMemberID'];
        $poolID = $row['taskCapturePathID'] ?? null;
        try {
            if (null === $poolID) {
                $root = ContentSender::root();
                if (rtrim((string)$node['ngmRootPath'], '/') !== $root) {
                    return ['response' => self::_text(503, 'unavailable')];
                }
            } else {
                $pool = $io['capturePool']($nodeID, (int)$poolID, true);
                $root = $pool['path'];
            }
            if ('' === $root || false === ($real = realpath($root)) || '/' === $real
                || (null !== $poolID && $root !== $real)
            ) {
                return ['response' => self::_text(503, 'unavailable')];
            }
            $io['poolWrite']($nodeID, $root);
        } catch (\RuntimeException $e) {
            return ['response' => self::_text(503, 'unavailable')];
        }
        // The folder name comes from the task's host, never from the request.
        $mac = UploadToken::macDir(
            UploadToken::primaryMac((int)$row['taskHostID'], $io['rows'])
        );
        $conflict = ['response' => self::_text(409, 'conflict')];
        if ('' === $mac) {
            return $conflict;
        }
        $staging = $real . '/' . UploadToken::STAGING;
        $dir = $staging . '/' . $mac;
        // lstat each level: a symlink, or anything but a folder, is refused.
        if ('dir' !== self::_kind(self::_lstat($staging))
            || 'dir' !== self::_kind(self::_lstat($dir))
        ) {
            return $conflict;
        }
        return ['dir' => $dir, 'prefix' => $dir . '/'];
    }
    /**
     * Remove every regular file in the staging folder.
     *
     * @param string $dir    the folder
     * @param string $prefix the folder with a trailing slash
     * @param array  $io     the seams
     *
     * @return array
     */
    private static function _uploadReset(string $dir, string $prefix, array $io): array
    {
        $names = @scandir($dir);
        if (false === $names) {
            return self::_text(500, 'server error');
        }
        foreach ($names as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if ('file' !== self::_kind(self::_lstat($path))) {
                continue;
            }
            if (UploadToken::PART_SUFFIX === substr($entry, -strlen(UploadToken::PART_SUFFIX))) {
                self::_emptyPart($path, $prefix);
            }
            if (!@unlink($path)) {
                $io['log']('FOG content: an upload reset could not remove a file');
                return self::_text(500, 'server error');
            }
        }
        return self::_text(200, 'ok');
    }
    /**
     * Give back the disk space of a partial upload before its name goes (#4172).
     *
     * When a client is cut off, the PHP worker of its last put waits for the
     * rest of the body and keeps the file open. A file with no name keeps its
     * space until that worker ends, so the file is emptied first. This is best
     * effort: the caller deletes the name in any case.
     *
     * @param string $path   the .part file
     * @param string $prefix the folder with a trailing slash
     *
     * @return void
     */
    private static function _emptyPart(string $path, string $prefix): void
    {
        $fh = @fopen($path, 'r+b');
        if (false === $fh) {
            return;
        }
        $st = self::confined($fh, $prefix, $path) ? fstat($fh) : false;
        // Never a file that has a second name somewhere else.
        if (false !== $st && 1 === $st['nlink']) {
            @ftruncate($fh, 0);
        }
        fclose($fh);
    }
    /**
     * Did a reset delete the file that this request has open?
     *
     * @param resource $fh the open .part file
     *
     * @return bool
     */
    private static function _isDiscarded($fh): bool
    {
        $st = fstat($fh);
        return false === $st || $st['nlink'] < 1;
    }
    /**
     * Is the open file still the one with this name? A newer boot can have
     * made another file with the same name.
     *
     * @param resource $fh   the open file
     * @param string   $path the name
     *
     * @return bool
     */
    private static function _isStillAt($fh, string $path): bool
    {
        $own = fstat($fh);
        $now = self::_lstat($path);
        return false !== $own && null !== $now
            && $own['ino'] === $now['ino'] && $own['dev'] === $now['dev'];
    }
    /**
     * Append one piece to <name>.part.
     *
     * A reset by a newer boot can delete the file while this request waits for
     * its body. The request then writes no more, and touches no file that the
     * newer boot made under the same name (#4172).
     *
     * @param string $dir    the staging folder
     * @param string $prefix the folder with a trailing slash
     * @param string $name   the file name
     * @param array  $query  offset
     * @param array  $io     the seams
     *
     * @return array
     */
    private static function _uploadPut(
        string $dir,
        string $prefix,
        string $name,
        array $query,
        array $io
    ): array {
        $offsetText = (string)($query['offset'] ?? '');
        if (1 !== preg_match(self::COUNT_PATTERN, $offsetText)) {
            return self::_text(400, 'bad request');
        }
        $offset = (int)$offsetText;
        $lengthText = trim((string)$io['length']());
        if ('' === $lengthText) {
            return self::_text(411, 'length required');
        }
        if (1 !== preg_match(self::COUNT_PATTERN, $lengthText)) {
            return self::_text(400, 'bad request');
        }
        $length = (int)$lengthText;
        if ($length > self::MAX_PIECE) {
            return self::_text(413, 'payload too large');
        }
        $part = $dir . '/' . $name . UploadToken::PART_SUFFIX;
        $final = $dir . '/' . $name;
        $kind = self::_kind(self::_lstat($final));
        if ('' !== $kind && 'file' !== $kind) {
            return self::_text(409, 'conflict');
        }
        $st = self::_lstat($part);
        $kind = self::_kind($st);
        if ('' !== $kind && 'file' !== $kind) {
            return self::_text(409, 'conflict');
        }
        // A new .part starts at 0. An old one is appended to at its size.
        if (('' === $kind ? 0 : (int)$st['size']) !== $offset) {
            return self::_text(409, 'conflict');
        }
        $old = umask(0002);
        try {
            // 'x' fails on any existing path, a symlink included.
            $fh = '' === $kind ? @fopen($part, 'xb') : @fopen($part, 'r+b');
        } finally {
            umask($old);
        }
        if (false === $fh) {
            return self::_text(409, 'conflict');
        }
        if (!self::confined($fh, $prefix, $part)) {
            fclose($fh);
            return self::_text(409, 'conflict');
        }
        // Two puts at one offset: the second finds the lock taken.
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return self::_text(409, 'conflict');
        }
        $own = fstat($fh);
        if (false === $own || (int)$own['size'] !== $offset
            || 0 !== fseek($fh, $offset)
        ) {
            fclose($fh);
            return self::_text(409, 'conflict');
        }
        $in = $io['input']();
        if (!is_resource($in)) {
            fclose($fh);
            return self::_text(500, 'server error');
        }
        $left = $length;
        $short = false;
        $failed = false;
        while ($left > 0) {
            $chunk = fread($in, min(65536, $left));
            if (false === $chunk || '' === $chunk) {
                $short = true;
                break;
            }
            if (self::_isDiscarded($fh)) {
                break;
            }
            $size = strlen($chunk);
            if (fwrite($fh, $chunk) !== $size) {
                $failed = true;
                break;
            }
            $left -= $size;
        }
        if (!$short && !$failed && !fflush($fh)) {
            $failed = true;
        }
        if (self::_isDiscarded($fh)) {
            // The reset can have come between the last test and the write.
            ftruncate($fh, 0);
            fclose($fh);
            return self::_text(409, 'conflict');
        }
        if ($failed) {
            // A failed or short write leaves a file of unknown content.
            if (self::_isStillAt($fh, $part)) {
                @unlink($part);
            }
            fclose($fh);
            $io['log']('FOG content: an upload write failed');
            return self::_text(500, 'server error');
        }
        if ($short) {
            // The body was shorter than Content-Length: put the file back
            // as it was before this request.
            ftruncate($fh, $offset);
            if (0 === $offset && self::_isStillAt($fh, $part)) {
                @unlink($part);
            }
            fclose($fh);
            return self::_text(500, 'server error');
        }
        fclose($fh);
        return self::_text(200, 'ok');
    }
    /**
     * Check <name>.part against the size and the SHA-256, then name it.
     *
     * @param string $dir    the staging folder
     * @param string $prefix the folder with a trailing slash
     * @param string $name   the file name
     * @param array  $query  size, sha256
     *
     * @return array
     */
    private static function _uploadCommit(
        string $dir,
        string $prefix,
        string $name,
        array $query
    ): array {
        $sizeText = (string)($query['size'] ?? '');
        $sha = (string)($query['sha256'] ?? '');
        if (1 !== preg_match(self::COUNT_PATTERN, $sizeText)
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $sha)
        ) {
            return self::_text(400, 'bad request');
        }
        $part = $dir . '/' . $name . UploadToken::PART_SUFFIX;
        $final = $dir . '/' . $name;
        $conflict = self::_text(409, 'conflict');
        $kind = self::_kind(self::_lstat($final));
        if ('' !== $kind && 'file' !== $kind) {
            return $conflict;
        }
        if ('file' !== self::_kind(self::_lstat($part))) {
            return $conflict;
        }
        $fh = @fopen($part, 'rb');
        if (false === $fh) {
            return $conflict;
        }
        if (!self::confined($fh, $prefix, $part)) {
            fclose($fh);
            return $conflict;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return $conflict;
        }
        // The one read of the file: size and hash together.
        $ctx = hash_init('sha256');
        $read = hash_update_stream($ctx, $fh);
        $hash = hash_final($ctx);
        if ((int)$sizeText !== $read || !hash_equals($sha, $hash)) {
            if (self::_isStillAt($fh, $part)) {
                @unlink($part);
            }
            fclose($fh);
            return self::_text(409, $name . ': size or sha256 mismatch');
        }
        // The hash of a large file takes time. A reset in that time means that
        // the name can now be the file of a newer boot (#4172).
        if (!self::_isStillAt($fh, $part)) {
            fclose($fh);
            return $conflict;
        }
        $renamed = rename($part, $final);
        fclose($fh);
        return $renamed ? self::_text(200, 'ok') : self::_text(500, 'server error');
    }
    /**
     * Whether an open file is the regular file at $path, and sits inside
     * $prefix.
     *
     * The handle's inode must be the one lstat() reports at $path, and every
     * /proc/self/fd entry that points at it must read back under $prefix. So
     * a path swapped for a symlink between the lstat and the open is refused.
     * No /proc, no answer: it fails closed.
     *
     * @param resource $fh     the open handle
     * @param string   $prefix the staging folder, with a trailing slash
     * @param string   $path   the path that was opened
     *
     * @return bool
     */
    public static function confined($fh, string $prefix, string $path): bool
    {
        $own = @fstat($fh);
        $now = self::_lstat($path);
        if (false === $own || null === $now || 'file' !== self::_kind($now)
            || $own['ino'] !== $now['ino'] || $own['dev'] !== $now['dev']
        ) {
            return false;
        }
        $fds = @scandir('/proc/self/fd');
        if (false === $fds) {
            return false;
        }
        $seen = false;
        foreach ($fds as $fd) {
            if (!ctype_digit($fd)) {
                continue;
            }
            $st = @stat('/proc/self/fd/' . $fd);
            if (false === $st
                || $st['ino'] !== $own['ino'] || $st['dev'] !== $own['dev']
            ) {
                continue;
            }
            $target = @readlink('/proc/self/fd/' . $fd);
            if (false === $target) {
                continue;
            }
            $seen = true;
            if (0 !== strpos($target, $prefix)) {
                return false;
            }
        }
        return $seen;
    }
    /**
     * lstat() with a fresh cache: the entry itself, never its target.
     *
     * @param string $path the path
     *
     * @return array|null null when nothing is there
     */
    private static function _lstat(string $path): ?array
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        return false === $st ? null : $st;
    }
    /**
     * What an lstat() entry is: dir, file, link, other, or '' for none.
     *
     * @param array|null $st the lstat() result
     *
     * @return string
     */
    private static function _kind(?array $st): string
    {
        if (null === $st) {
            return '';
        }
        switch ($st['mode'] & 0170000) {
            case 0040000:
                return 'dir';
            case 0100000:
                return 'file';
            case 0120000:
                return 'link';
        }
        return 'other';
    }
    /**
     * A short text answer.
     *
     * @param int    $status the status code
     * @param string $body   the body
     *
     * @return array
     */
    private static function _text(int $status, string $body): array
    {
        return ['status' => $status, 'type' => 'text/plain', 'body' => $body];
    }
}
