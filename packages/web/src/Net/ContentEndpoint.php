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
use FOG\Items\APIToken;
use FOG\Items\Host;
use FOG\Items\SnapinTask;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Service\FOGService;
use FOG\Service\NodeCredsCache;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Util\ImageChunker;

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
 *    send path, or its send root is not the node's image path. FOS fails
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
    /**
     * Answer one request.
     *
     * @param string|null $token the Bearer token of the request, as
     *                           Route::bearerCredential() parses it
     * @param array       $query the query string values: op, imageid, path,
     *                           and nodeid for a node request; kind and task
     *                           for a snapin download
     * @param array       $io    seams: rows, isLocal, liveStates, secret,
     *                           now, pulls, storageNow, transferAllowed,
     *                           snapinStates, snapinSecret, openSnapin,
     *                           markSnapin, sendSnapin, log
     * @param array       $peer  a node request's id, time and mac (the
     *                           X-FOG-Node-* headers) and addr (REMOTE_ADDR)
     *
     * @return array status, type and body. A 200 file answer has an empty
     *               body: ContentSender has emitted its headers.
     */
    public static function handle(
        ?string $token,
        array $query,
        array $io = [],
        array $peer = []
    ): array {
        $io += self::defaultIo();
        // A snapin download (ADR 0046, step 5a) takes its own credential and
        // never falls through to the task, transfer or node paths. An
        // unknown kind is a 404; an absent kind keeps the paths below.
        $kind = (string)($query['kind'] ?? '');
        if ('snapin' === $kind) {
            return self::_snapinRequest((string)$token, $query, $io);
        }
        if ('' !== $kind) {
            return self::_text(404, 'not found');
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
        return self::_serve(
            (int)$task['taskNFSMemberID'],
            (int)$task['taskImageID'],
            ['manifest', 'file'],
            null,
            sprintf('task %d', (int)$task['taskID']),
            $query,
            $io
        );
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
        $io['markSnapin']($hostID, (int)$taskID);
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
     *    send path, or its send root is not the node's image path;
     *  - 404 an operation that is not in $ops;
     *  - 403 an image id that is not $allowedImageID;
     *  - 404 no such image;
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
        array $io
    ): array {
        $node = $io['rows'](
            'SELECT `ngmHostname`, `ngmRootPath` FROM `nfsGroupMembers` '
            . 'WHERE `ngmID` = :id',
            [':id' => $nodeID]
        )[0] ?? null;
        if (null === $node
            || !$io['isLocal'](trim((string)$node['ngmHostname']))
            || !ContentSender::available()
            || rtrim((string)$node['ngmRootPath'], '/') !== ContentSender::root()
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
            'SELECT `imagePath`, `imageGeneration` FROM `images` '
            . 'WHERE `imageID` = :id',
            [':id' => (int)$imageID]
        )[0] ?? null;
        if (null === $image) {
            return self::_text(404, 'not found');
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
                $io
            );
        }
        return self::_file(
            (int)$imageID,
            $generation,
            $path,
            (string)$image['imagePath'],
            $who,
            $io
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
     * Answer one node request: a storage node pulls an image of its group
     * from the group's master (ADR 0046, step 2).
     *
     * The credential is an EC signature of the puller (X-FOG-Node-Sig, ADR
     * 0063), checked with the public key in nodeIdentities, and a source
     * address that must be the named node's registered address. The signed
     * text holds the request (op, imageid, nodeid, path, node id) and the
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
     *    send path for its image path;
     *  - 404 an unknown operation;
     *  - 403 an image id that is not a number;
     *  - 404 no such image;
     *  - 403 the node does not pull this image (StorageNode::pullEligible());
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
        $secret = (string)$io['secret']();
        $id = (string)($peer['id'] ?? '');
        $time = (string)($peer['time'] ?? '');
        $mac = (string)($peer['mac'] ?? '');
        $sig = (string)($peer['sig'] ?? '');
        // A node signs the pull with its own report key (X-FOG-Node-Sig,
        // #2998). The main server alone still takes the old shared-secret MAC,
        // for a node that has no enrolled key (one release, ADR 0063).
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
            || inet_pton($registered) !== inet_pton($source)
        ) {
            return self::_text(403, 'forbidden');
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
            || rtrim((string)$node['ngmRootPath'], '/') !== ContentSender::root()
        ) {
            return self::_text(503, 'unavailable');
        }
        // op=index is for a node only (the chunk index of a file, ADR 0046);
        // the Bearer path above does not list it.
        if (!in_array($op, ['manifest', 'file', 'index'], true)) {
            return self::_text(404, 'not found');
        }
        if (1 !== preg_match(self::ID_PATTERN, $imageID)) {
            return self::_text(403, 'forbidden');
        }
        $image = $io['rows'](
            'SELECT `imagePath`, `imageGeneration` FROM `images` '
            . 'WHERE `imageID` = :id',
            [':id' => (int)$imageID]
        )[0] ?? null;
        if (null === $image) {
            return self::_text(404, 'not found');
        }
        if (!$io['pulls']((int)$id, (int)$imageID)) {
            return self::_text(403, 'forbidden');
        }
        $generation = (int)$image['imageGeneration'];
        if ('manifest' === $op) {
            return self::_manifest((int)$imageID, $generation, $io);
        }
        $who = sprintf('node %d', (int)$id);
        if ('index' === $op) {
            return self::_index(
                (int)$imageID,
                $generation,
                $path,
                (string)$image['imagePath'],
                $who,
                $io
            );
        }
        return self::_file(
            (int)$imageID,
            $generation,
            $path,
            (string)$image['imagePath'],
            $who,
            $io
        );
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
     * @param string $op      manifest, file or index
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
            'rows' => [ContentToken::class, 'rows'],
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
            'markSnapin' => function (int $hostID, int $taskID): void {
                // A storage node writes nothing (#2988, ADR 0062): the main
                // server marks the task. The file streams either way.
                if (!NodeWrites::route(['op' => 'snapinStart', 'task' => $taskID])) {
                    return;
                }
                Snapins::markInProgress(new Host($hostID), new SnapinTask($taskID));
            },
            'openSnapin' => function (string $path) {
                return @fopen($path, 'rb');
            },
            'sendSnapin' => function ($fh, string $path): bool {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                set_time_limit(0);
                header('Content-Type: application/octet-stream');
                header('Content-Length: ' . (string)filesize($path));
                // fpassthru() answers false when the read fails, so the
                // caller's "could not send" line can fire.
                $sent = fpassthru($fh) !== false;
                fclose($fh);
                return $sent;
            },
            'log' => function (string $line): void {
                FOGBase::logFault($line);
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
     * The transport a test set for askMainTransfer(); null makes a real one.
     *
     * @var NodeReportClient|null
     */
    private static $_client = null;
    /**
     * Sets the transport of askMainTransfer() for a test. Call with no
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
            $answer = (self::$_client ?? new NodeReportClient([]))->send(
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
        $rows = $io['rows'](
            'SELECT `taskID`, `taskImageID`, `taskNFSMemberID`, '
            . '`taskReadTokenHash` FROM `tasks` '
            . 'WHERE `taskReadTokenHash` = :hash '
            . 'AND `taskStateID` IN (' . implode(',', $marks) . ')',
            $binds
        );
        foreach ($rows as $row) {
            // The SQL match can fold case or trailing space (collation), so
            // this guards against that folding, not against timing.
            if (hash_equals((string)$row['taskReadTokenHash'], $hash)) {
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
        array $io
    ): array {
        $refused = sprintf('FOG content: could not send a file of %s', $who);
        $target = self::_target($imageID, $generation, $path, $imagePath, $refused, $io);
        if (isset($target['response'])) {
            return $target['response'];
        }
        $folder = $target['folder'];
        $abs = rtrim(ContentSender::root(), '/') . '/' . $folder . '/' . $path;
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
        // The file is there, so a refusal is the web server's (a directory,
        // an unreadable file, a symlink that leaves the store).
        if (!ContentSender::send($abs)) {
            self::logFault($refused);
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => '', 'body' => ''];
    }
    /**
     * The chunk index of one file the manifest names (op=index, node path
     * only). The checks of op=file come first, from the same helper. The
     * index sits under ContentSender::root(), where ImageVerify builds it, and
     * its header must carry the manifest's sha256 and size for the path, so a
     * stale index is never served.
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
        array $io
    ): array {
        $refused = sprintf('FOG content: could not send an index of %s', $who);
        $target = self::_target($imageID, $generation, $path, $imagePath, $refused, $io);
        if (isset($target['response'])) {
            return $target['response'];
        }
        $root = ContentSender::root();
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
        if (!ContentSender::send($idx)) {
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
