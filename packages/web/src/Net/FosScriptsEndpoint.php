<?php
/**
 * The decisions behind service/fosscripts.php.
 *
 * PHP version 7.4+
 *
 * @category FosScriptsEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\StorageGroup;
use FOG\Util\FosScriptStore;
use FOG\Util\ScriptTree;

/**
 * Serves the scripts FOS runs as root from the script store.
 *
 * service/fosscripts.php is a thin caller of handle(). FOS fetches the
 * post-init tree and the post-download tree of its storage group on every
 * boot. It checks each file's size and sha256 against the listing.
 * The endpoint takes no credential: a taskless boot has no task, so no token
 * can cover every boot. Integrity comes from TLS to the FOG server. On an
 * HTTP netboot there is no TLS: integrity then rests on the network, which
 * that boot already trusts for its kernel and init.
 *
 * The answers:
 *
 *  - op=scripts&tree=T&group=G: 200 the listing
 *    {"dir": "postinitscripts"|"postdownloadscripts", "files": [...]} of the
 *    set that group G uses for tree T (FosScriptStore::effectiveGroup()); 200
 *    with an empty files list for G=0 and for an empty set; 413 a tree over
 *    a cap; 503 a group that is not imported; 404 an unknown tree, or a
 *    group id that does not exist;
 *  - op=script&tree=T&group=G&path=P: 200 the bytes of a listed regular
 *    file, 404 a path that is not one (a symlink, a `..` form, a file that
 *    is not listed);
 *  - both: 500 "unavailable" when the database could not say whether G exists
 *    or which set it uses, or when the web user may not open the store.
 *
 * An empty op means scripts. Each error is a short text body with no path
 * in it. The group lookup goes through $io, so a test needs no database.
 *
 * @category FosScriptsEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosScriptsEndpoint extends FOGBase
{
    /**
     * The shape of a group id in the query: 1 to 10 digits.
     *
     * @var string
     */
    const ID_PATTERN = '/^[0-9]{1,10}$/';
    /**
     * Answer one request.
     *
     * @param array $query the query string values: op, tree, group, path
     * @param array $io    seams: groupExists(int): bool, effective(int, string): int.
     *                     Each throws a \RuntimeException when it cannot tell.
     *
     * @return array status, type and body
     */
    public static function handle(array $query, array $io = []): array
    {
        $io += [
            'groupExists' => function (int $id): bool {
                return PDODB::readOrFail(static function () use ($id): bool {
                    return (new StorageGroup($id))->isValid();
                });
            },
            'effective' => function (int $id, string $tree): int {
                return FosScriptStore::effectiveGroup($id, $tree);
            },
        ];
        $op = (string)($query['op'] ?? '');
        if ('' === $op) {
            $op = 'scripts';
        }
        $tree = (string)($query['tree'] ?? '');
        $group = (string)($query['group'] ?? '');
        $owner = (string)($query['owner'] ?? '');
        if (!in_array($op, ['scripts', 'script'], true)
            || !FosScriptStore::validTree($tree)
            || 1 !== preg_match(self::ID_PATTERN, $group)
            || ('' !== $owner && ('postdownload' !== $tree || 1 !== preg_match(self::ID_PATTERN, $owner)))
        ) {
            return self::_text(404, 'not found');
        }
        $groupID = (int)$group;
        if (0 === $groupID) {
            if ('' !== $owner) {
                return self::_text(409, 'script owner changed');
            }
            // The boot has no valid storage node: nothing runs.
            return 'scripts' === $op
                ? self::_listing($tree, [])
                : self::_text(404, 'not found');
        }
        try {
            if (!$io['groupExists']($groupID)) {
                return self::_text(404, 'not found');
            }
            $set = (int)$io['effective']($groupID, $tree);
        } catch (\RuntimeException $e) {
            // Not 503: FOS prints "is not imported" for each 503.
            return self::_text(500, 'unavailable');
        }
        if ('' !== $owner && (int)$owner !== $set) {
            return self::_text(409, 'script owner changed');
        }
        if (FosScriptStore::isClosed()) {
            self::logFault(
                sprintf(
                    'FOG fosscripts: the web user may not open the script store %s',
                    FosScriptStore::root()
                )
            );
            return self::_text(500, 'unavailable');
        }
        if (FosScriptStore::awaitsImport($set)) {
            return self::_text(503, 'unavailable');
        }
        if ('script' === $op) {
            return self::_script($set, $tree, (string)($query['path'] ?? ''));
        }
        $skipped = 0;
        $files = FosScriptStore::listing($set, $tree, $skipped);
        if (null === $files) {
            self::logFault(
                sprintf(
                    'FOG fosscripts: the %s scripts of group %d are over a cap '
                    . '(%d files, %d bytes per file, %d bytes in total)',
                    $tree,
                    $set,
                    ScriptTree::MAX_FILES,
                    ScriptTree::MAX_SIZE,
                    ScriptTree::MAX_TOTAL
                )
            );
            return self::_text(413, 'too large');
        }
        if ($skipped > 0) {
            // One line per request. It names no path.
            self::logFault(
                sprintf(
                    'FOG fosscripts: the %s scripts of group %d hold %d '
                    . 'entries that are not served',
                    $tree,
                    $set,
                    $skipped
                )
            );
        }
        return self::_listing($tree, $files);
    }
    /**
     * The listing answer.
     *
     * @param string $tree  postinit or postdownload.
     * @param array  $files The files.
     *
     * @return array
     */
    private static function _listing(string $tree, array $files): array
    {
        $json = json_encode(
            ['dir' => FosScriptStore::TREES[$tree], 'files' => array_values($files)],
            JSON_UNESCAPED_SLASHES
        );
        if (false === $json) {
            self::logFault(
                sprintf('FOG fosscripts: the %s scripts listing could not be encoded', $tree)
            );
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => 'application/json', 'body' => $json];
    }
    /**
     * One file of a tree.
     *
     * @param int    $set  The group whose set is read.
     * @param string $tree postinit or postdownload.
     * @param string $path The path under the tree.
     *
     * @return array
     */
    private static function _script(int $set, string $tree, string $path): array
    {
        $open = FosScriptStore::open($set, $tree, $path);
        if (null === $open) {
            return self::_text(404, 'not found');
        }
        $bytes = stream_get_contents($open['handle']);
        fclose($open['handle']);
        if (false === $bytes || strlen($bytes) !== $open['size']) {
            self::logFault(
                sprintf('FOG fosscripts: could not read a %s script', $tree)
            );
            return self::_text(500, 'server error');
        }
        return ['status' => 200, 'type' => 'application/octet-stream', 'body' => $bytes];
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
