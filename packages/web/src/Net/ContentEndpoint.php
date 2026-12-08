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

/**
 * Serves one image to the task that holds its read token (ADR 0046, step 1).
 *
 * service/content.php is a thin caller of handle(). The credential is the
 * header Authorization: Bearer <token>, never a query string, so it stays out
 * of access logs. The token reads the task's own image, and the node's
 * post-init and post-download script trees (#2545), read-only, while the task
 * is queued, checked in or in progress. The answers:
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
 * The script trees (#2545) answer after the same 401 and 503 checks:
 *
 *  - op=scripts&tree=T: 200 the listing of the tree, 413 a tree over a cap;
 *  - op=script&tree=T&path=P: 200 the send headers, 404 a path that is not
 *    a listed file of the tree, 500 a send the web server refuses;
 *  - 404 a tree that is not postdownload or postinit.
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
     * The most files a script tree may list. FOS stages the tree in RAM.
     *
     * @var int
     */
    const MAX_SCRIPT_FILES = 1000;
    /**
     * The most bytes of one script file: 16 MiB.
     *
     * @var int
     */
    const MAX_SCRIPT_SIZE = 16777216;
    /**
     * The most bytes of one script tree: 64 MiB.
     *
     * @var int
     */
    const MAX_SCRIPT_TOTAL = 67108864;
    /**
     * The file type bits of an lstat() mode, and the two types a script
     * tree serves: a folder and a regular file.
     *
     * @var int
     */
    const S_FMT = 0170000;
    const S_DIR = 0040000;
    const S_REG = 0100000;
    /**
     * Answer one request.
     *
     * @param string|null $token the Bearer token of the request, as
     *                           Route::bearerCredential() parses it
     * @param array       $query the query string values: op, imageid, path,
     *                           tree for a script tree, and nodeid for a
     *                           node request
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
        // The task's post-init and post-download scripts (#2545). They take
        // no image id, so they branch before the image check. The node path
        // (_nodeRequest) does not serve them.
        if ('scripts' === $op || 'script' === $op) {
            return self::_scripts(
                $op,
                (string)($query['tree'] ?? ''),
                (string)($query['path'] ?? ''),
                (int)$task['taskID']
            );
        }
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
        if (!in_array($op, ['manifest', 'file'], true)) {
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
        return self::_file(
            (int)$imageID,
            $generation,
            $path,
            (string)$image['imagePath'],
            sprintf('node %d', (int)$id),
            $io
        );
    }
    /**
     * The X-FOG-Node-Mac of a node request. The node signs with it and the
     * endpoint checks it. Each field is the text as the endpoint reads it;
     * the path is '' for a manifest.
     *
     * @param string $secret  FOG_STORAGENODE_MYSQLPASS
     * @param string $op      manifest or file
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
        // The manifest is the index, so a path outside it is refused below.
        // This refuses the traversal forms too, whatever a manifest row
        // says: ContentSender confines a file to the store, and the image's
        // folder is narrower than that.
        if ('' === $path
            || '/' === $path[0]
            || false !== strpos($path, "\0")
            || array_intersect(explode('/', $path), ['', '.', '..'])
        ) {
            return self::_text(404, 'not found');
        }
        $rows = $io['rows'](
            'SELECT `imfPath` FROM `imageManifestFiles` '
            . 'WHERE `imfImageID` = :image AND `imfGeneration` = :gen '
            . 'AND `imfPath` = :path',
            [':image' => $imageID, ':gen' => $generation, ':path' => $path]
        );
        // The column's collation can match a different case or a trailing
        // space. Only the exact path of the manifest is served.
        $named = false;
        foreach ($rows as $row) {
            if ((string)$row['imfPath'] === $path) {
                $named = true;
            }
        }
        if (!$named) {
            return self::_text(404, 'not found');
        }
        $folder = trim($imagePath, '/');
        // The lines go to the fault log, not PHP's error log: under php-fpm
        // that one is the pool's own file, which an operator does not read.
        // No line names the path, the store or the token.
        $refused = sprintf('FOG content: could not send a file of %s', $who);
        if ('' === $folder || in_array('..', explode('/', $folder), true)) {
            self::logFault($refused);
            return self::_text(500, 'server error');
        }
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
     * One request for a script tree of the task's node (#2545): the listing,
     * or one file of it.
     *
     * The tree is the one NFS serves today, under the node's store root.
     * Only regular files are served, and no symlink is followed: FOS checks
     * each file against the listing, so the listing must name exactly what
     * op=script sends.
     *
     * @param string $op     scripts or script
     * @param string $tree   postdownload or postinit
     * @param string $path   the file, for op=script
     * @param int    $taskID the task, for the fault log
     *
     * @return array
     */
    private static function _scripts(
        string $op,
        string $tree,
        string $path,
        int $taskID
    ): array {
        $dir = self::_scriptsDir($tree);
        if (null === $dir) {
            return self::_text(404, 'not found');
        }
        $root = rtrim(ContentSender::root(), '/');
        $segs = explode('/', $dir);
        if ('script' === $op) {
            if (!self::_okPath($path)) {
                return self::_text(404, 'not found');
            }
            $st = self::_lstatChain($root, array_merge($segs, explode('/', $path)));
            if (null === $st
                || self::S_REG !== ($st['mode'] & self::S_FMT)
                || $st['size'] > self::MAX_SCRIPT_SIZE
            ) {
                return self::_text(404, 'not found');
            }
            if (!ContentSender::send($root . '/' . $dir . '/' . $path)) {
                self::logFault(
                    sprintf(
                        'FOG content: could not send a %s script of task %d',
                        $tree,
                        $taskID
                    )
                );
                return self::_text(500, 'server error');
            }
            return ['status' => 200, 'type' => '', 'body' => ''];
        }
        $folder = $root . '/' . $dir;
        $files = [];
        $skipped = 0;
        $total = 0;
        $st = self::_lstatChain($root, $segs);
        if (null === $st || self::S_DIR !== ($st['mode'] & self::S_FMT)) {
            // Missing, a symlink, or under a symlink: nothing is served. The
            // folder counts as one entry when something is there.
            $skipped = false === @lstat($folder) ? 0 : 1;
            $plain = false;
        } else {
            $plain = true;
        }
        if ($plain && !self::_walk($folder, '', $files, $skipped, $total)) {
            self::logFault(
                sprintf(
                    'FOG content: task %d: the %s scripts folder is over a cap '
                    . '(%d files, %d bytes per file, %d bytes in total)',
                    $taskID,
                    $tree,
                    self::MAX_SCRIPT_FILES,
                    self::MAX_SCRIPT_SIZE,
                    self::MAX_SCRIPT_TOTAL
                )
            );
            return self::_text(413, 'too large');
        }
        if (!$plain || $skipped > 0) {
            // One line per request. It names no path.
            self::logFault(
                sprintf(
                    'FOG content: task %d: the %s scripts folder holds %d '
                    . 'entries that are not served',
                    $taskID,
                    $tree,
                    $skipped
                )
            );
        }
        usort(
            $files,
            function ($a, $b) {
                return strcmp($a['path'], $b['path']);
            }
        );
        $json = json_encode(['dir' => $dir, 'files' => $files], JSON_UNESCAPED_SLASHES);
        if (false === $json) {
            self::logFault(
                sprintf('FOG content: the %s scripts listing could not be encoded', $tree)
            );
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => 'application/json', 'body' => $json];
    }
    /**
     * The folder of a script tree, relative to the store root, or null for
     * an unknown tree.
     *
     * postinit follows bin/fog in FOS: postinitscripts when it holds a
     * regular fog.postinit, else dev/postinitscripts.
     *
     * @param string $tree postdownload or postinit
     *
     * @return string|null
     */
    private static function _scriptsDir(string $tree): ?string
    {
        if ('postdownload' === $tree) {
            return 'postdownloadscripts';
        }
        if ('postinit' !== $tree) {
            return null;
        }
        $st = @lstat(rtrim(ContentSender::root(), '/') . '/postinitscripts/fog.postinit');
        return false !== $st && self::S_REG === ($st['mode'] & self::S_FMT)
            ? 'postinitscripts'
            : 'dev/postinitscripts';
    }
    /**
     * List the regular files under one folder, recursively, with lstat().
     *
     * A symlink, a device, a FIFO, a socket, an unreadable entry, or a name
     * that fails the path grammar is skipped and counted. A skipped folder
     * is not entered. Each cap is checked before the file is hashed.
     *
     * @param string $abs     the folder
     * @param string $rel     its path under the tree, '' at the top
     * @param array  $files   the listing so far: path, size, sha256
     * @param int    $skipped the count of entries not served
     * @param int    $total   the bytes listed so far
     *
     * @return bool false when the tree is over a cap
     */
    private static function _walk(
        string $abs,
        string $rel,
        array &$files,
        int &$skipped,
        int &$total
    ): bool {
        $names = @scandir($abs);
        if (false === $names) {
            $skipped++;
            return true;
        }
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $child = $abs . '/' . $name;
            $relChild = '' === $rel ? $name : $rel . '/' . $name;
            $st = @lstat($child);
            $type = false === $st ? 0 : ($st['mode'] & self::S_FMT);
            if (!self::_okName($name)
                || (self::S_DIR !== $type && self::S_REG !== $type)
            ) {
                $skipped++;
                continue;
            }
            if (self::S_DIR === $type) {
                if (!self::_walk($child, $relChild, $files, $skipped, $total)) {
                    return false;
                }
                continue;
            }
            $size = (int)$st['size'];
            if (count($files) >= self::MAX_SCRIPT_FILES
                || $size > self::MAX_SCRIPT_SIZE
                || $total + $size > self::MAX_SCRIPT_TOTAL
            ) {
                return false;
            }
            $sha = @hash_file('sha256', $child);
            if (false === $sha) {
                $skipped++;
                continue;
            }
            $total += $size;
            $files[] = ['path' => $relChild, 'size' => $size, 'sha256' => $sha];
        }
        return true;
    }
    /**
     * The lstat() of the last of $segs under $base, or null.
     *
     * Null when any of them is missing, or when one before the last is not
     * a plain folder (a symlink included). lstat() does not follow the last
     * component, and each one before it is checked first, so no symlink is
     * followed.
     *
     * @param string $base the folder the segments start from
     * @param array  $segs the path segments
     *
     * @return array|null
     */
    private static function _lstatChain(string $base, array $segs): ?array
    {
        $at = $base;
        $st = null;
        foreach ($segs as $seg) {
            if (null !== $st && self::S_DIR !== ($st['mode'] & self::S_FMT)) {
                return null;
            }
            $at .= '/' . $seg;
            $st = @lstat($at);
            if (false === $st) {
                return null;
            }
        }
        return $st;
    }
    /**
     * True for a path FOS accepts in a listing: the okpath grammar of
     * stageContentImage() in FOS. Relative, non-empty segments, no `.` or
     * `..` segment, no control character.
     *
     * @param string $path the path
     *
     * @return bool
     */
    private static function _okPath(string $path): bool
    {
        if ('' === $path || '/' === $path[0]) {
            return false;
        }
        foreach (explode('/', $path) as $seg) {
            if ('.' === $seg || '..' === $seg || !self::_okName($seg)) {
                return false;
            }
        }
        return true;
    }
    /**
     * True for one non-empty path segment with no control character.
     *
     * Control is Unicode Cc (C0, DEL and C1), as jq's [[:cntrl:]] matches
     * it in FOS. A name that is not valid UTF-8 fails too: the listing is
     * JSON, which cannot carry it.
     *
     * @param string $name the segment
     *
     * @return bool
     */
    private static function _okName(string $name): bool
    {
        return 1 === preg_match('/^\P{Cc}+$/u', $name);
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
