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

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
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
     *                           and nodeid for a node request
     * @param array       $io    seams: rows, isLocal, liveStates, secret,
     *                           now, pulls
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
            return self::_text(401, 'unauthorized');
        }
        $node = $io['rows'](
            'SELECT `ngmHostname`, `ngmRootPath` FROM `nfsGroupMembers` '
            . 'WHERE `ngmID` = :id',
            [':id' => (int)$task['taskNFSMemberID']]
        )[0] ?? null;
        if (null === $node
            || !$io['isLocal'](trim((string)$node['ngmHostname']))
            || !ContentSender::available()
            || rtrim((string)$node['ngmRootPath'], '/') !== ContentSender::root()
        ) {
            return self::_text(503, 'unavailable');
        }
        $op = (string)($query['op'] ?? '');
        // The post-init and post-download scripts are not served here. They
        // live on the FOG server (service/fosscripts.php), so op=scripts and
        // op=script fall to the unknown-operation answer below.
        if (!in_array($op, ['manifest', 'file'], true)) {
            return self::_text(404, 'not found');
        }
        $imageID = (string)($query['imageid'] ?? '');
        if (1 !== preg_match(self::ID_PATTERN, $imageID)
            || (int)$imageID !== (int)$task['taskImageID']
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
        $generation = (int)$image['imageGeneration'];
        if ('manifest' === $op) {
            return self::_manifest((int)$imageID, $generation, $io);
        }
        return self::_file(
            (int)$imageID,
            $generation,
            (string)($query['path'] ?? ''),
            (string)$image['imagePath'],
            sprintf('task %d', (int)$task['taskID']),
            $io
        );
    }
    /**
     * Answer one node request: a storage node pulls an image of its group
     * from the group's master (ADR 0046, step 2).
     *
     * The credential follows nodecert.php: an HMAC keyed with
     * FOG_STORAGENODE_MYSQLPASS, and a source address that must be the named
     * node's registered address. nodecert.php signs "type\ncsr" and carries
     * no time. This endpoint signs the request (op, imageid, nodeid, path,
     * node id) and adds the time to the MAC, which limits replay to
     * MAX_SKEW seconds (see nodeMac()). The order of the answers, first
     * match wins:
     *
     *  - 503 no FOG_STORAGENODE_MYSQLPASS;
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
        if ('' === $secret) {
            return self::_text(503, 'unavailable');
        }
        $id = (string)($peer['id'] ?? '');
        $time = (string)($peer['time'] ?? '');
        $mac = (string)($peer['mac'] ?? '');
        if ('' === $id || '' === $mac
            || 1 !== preg_match('/^[0-9]{1,12}$/', $time)
            || abs((int)$io['now']() - (int)$time) > self::MAX_SKEW
        ) {
            return self::_text(401, 'unauthorized');
        }
        $op = (string)($query['op'] ?? '');
        $imageID = (string)($query['imageid'] ?? '');
        $nodeID = (string)($query['nodeid'] ?? '');
        $path = (string)($query['path'] ?? '');
        $expect = self::nodeMac($secret, $op, $imageID, $nodeID, $path, $id, $time);
        if (!hash_equals($expect, $mac)) {
            return self::_text(401, 'unauthorized');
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
            "content\n" . $op . "\n" . $imageID . "\n" . $nodeID . "\n"
            . $path . "\n" . $id . "\n" . $time,
            $secret
        );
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
            // A node request (ADR 0046, step 2): the shared secret, the
            // clock, and whether the node pulls the image.
            'secret' => function (): string {
                return (string)FOGBase::getSetting('FOG_STORAGENODE_MYSQLPASS');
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
        ];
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
