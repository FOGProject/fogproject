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
use FOG\Items\TaskState;

/**
 * Serves one image to the task that holds its read token (ADR 0046, step 1).
 *
 * service/content.php is a thin caller of handle(). The credential is the
 * header Authorization: Bearer <token>, never a query string, so it stays out
 * of access logs. The token reads the task's own image only, read-only, while
 * the task is queued, checked in or in progress. The answers:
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
     * Answer one request.
     *
     * @param string|null $token the Bearer token of the request, as
     *                           Route::bearerCredential() parses it
     * @param array       $query the query string values
     * @param array       $io    seams: rows, isLocal, liveStates
     *
     * @return array status, type and body. A 200 file answer has an empty
     *               body: ContentSender has emitted its headers.
     */
    public static function handle(
        ?string $token,
        array $query,
        array $io = []
    ): array {
        $io += self::defaultIo();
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
        if (!in_array($op, ['manifest', 'file'], true)) {
            return self::_text(404, 'not found');
        }
        $imageID = (string)($query['imageid'] ?? '');
        if (1 !== preg_match('/^[0-9]{1,10}$/', $imageID)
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
            (int)$task['taskID'],
            $io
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
     * @param int    $taskID     the task, for the log
     * @param array  $io         the seams
     *
     * @return array
     */
    private static function _file(
        int $imageID,
        int $generation,
        string $path,
        string $imagePath,
        int $taskID,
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
        $refused = sprintf('FOG content: could not send a file of task %d', $taskID);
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
                    'FOG content: task %d asked for a file its manifest names, '
                    . 'but the store does not hold it',
                    $taskID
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
