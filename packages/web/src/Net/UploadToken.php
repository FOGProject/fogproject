<?php
/**
 * The per-task upload token that lets a capture write to a storage node
 * over HTTPS.
 *
 * PHP version 7.4+
 *
 * @category UploadToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Util\StoragePaths;

/**
 * Mints the upload token that service/content.php accepts for op=reset,
 * op=put and op=commit (#3028, ADR 0046 amended).
 *
 * service/hostinfo.php calls forTask() after ContentToken::forTask(), and
 * sends the three variables it returns: fogcontentupurl, fogcontentuppin
 * and fogcontentuptoken. They are empty unless every condition holds:
 *
 *  - FOS asked with contentup=1;
 *  - the task is a unicast capture;
 *  - the node is the task's own storage node, has acceptUpload and
 *    serveHttps set, an address and a pin (the test ContentToken::nodeOffer()
 *    makes, without the image checks: a capture has no verified image yet);
 *  - the node's FTP path and root path are the same folder, because the
 *    endpoint writes under the root path and the main server prepares and
 *    moves under the FTP path;
 *  - the main server made the staging folder on the node, and emptied it.
 *
 * The staging folder is <node root>/dev-https/<host MAC>/. No NFS client can
 * write it, because it sits under the read-only /images export. The main
 * server creates it over the SFTP login that TaskQueue::_moveUpload() uses,
 * as the node's storage user, so the later move needs no permission change.
 * The same step deletes every entry already in the folder, so the folder is
 * empty after every mint. A folder that holds a link or a directory, or one
 * that cannot be emptied, gives no token. When that step fails, no token is
 * minted and FOS uses NFS.
 *
 * The token is 64 hex characters from random_bytes(32), and the task stores
 * only its sha256, in its own column: ContentToken::forTask() clears the read
 * token hash for every capture. A successful mint replaces any earlier hash,
 * so only the latest boot of the task can upload. FOS calls hostinfo.php
 * several times per boot and only one call asks with contentup=1. A call that
 * does not ask writes nothing. The call that asks mints a hash or clears it,
 * so a stored hash always means "this boot uploads over HTTPS".
 * TaskQueue::_moveUpload() relies on that: it moves the staging folder when
 * the hash is set, with no NFS fallback, and never clears the hash. The
 * live-state check in ContentEndpoint ends the token when the task ends.
 *
 * The UPDATE, the host MAC and the SFTP step go through $io, so a test needs
 * no database and no node.
 *
 * @category UploadToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UploadToken extends FOGBase
{
    /**
     * The three variable names, in the order they are sent.
     *
     * Each starts with ContentToken::PREFIX, so BootMenuBase::stripContentArgs()
     * drops them from a kernel line.
     *
     * @var string[]
     */
    const NAMES = [
        'fogcontentupurl',
        'fogcontentuppin',
        'fogcontentuptoken',
    ];
    /**
     * The staging folder under the node root, for an upload.
     *
     * @var string
     */
    const STAGING = 'dev-https';
    /**
     * The suffix of a piece that is not committed yet.
     *
     * @var string
     */
    const PART_SUFFIX = '.part';
    /**
     * The variables for one task, with the token's hash saved.
     *
     * @param object      $Task        the task: get(), set()
     * @param object      $TaskType    the task type: isCapture(), isMulticast()
     * @param object|null $StorageNode the node hostinfo.php chose: get()
     * @param bool        $asked       whether FOS asked for them (contentup=1)
     * @param array       $io          seams: exec, mac, isLocal, livePin,
     *                                 prepare
     *
     * @return array fogcontentupurl, fogcontentuppin and fogcontentuptoken;
     *               all three are '' when a condition fails
     */
    public static function forTask(
        $Task,
        $TaskType,
        $StorageNode,
        bool $asked,
        array $io = []
    ): array {
        $io += self::defaultIo();
        $none = array_fill_keys(self::NAMES, '');
        // A call that does not ask never touches the stored hash: FOS makes
        // several hostinfo.php calls per boot, and only one of them asks.
        if (!$asked) {
            return $none;
        }
        // The one call that asks decides the transport of this boot. With no
        // token, FOS captures over NFS, so the hash of an earlier boot must
        // go: TaskQueue::_moveUpload() reads a stored hash as "the capture is
        // in the staging folder". A failed clear throws, so hostinfo.php fails
        // and FOS stops, rather than capturing over NFS with a stale hash.
        $clear = function () use ($Task, $none, $io): array {
            if (!ContentToken::storeTaskHash($Task, 'uploadTokenHash', '', $io)) {
                throw new \Exception(_('Unable to end the upload token of the task'));
            }
            return $none;
        };
        $offer = self::_offer($Task, $TaskType, $StorageNode, $io);
        if (null === $offer) {
            return $clear();
        }
        $mac = self::macDir((string)$io['mac']($Task));
        if ('' === $mac || !$io['prepare']($StorageNode, $mac, $offer['pool'] ?? null)) {
            return $clear();
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        if (!ContentToken::storeTaskHash($Task, 'uploadTokenHash', $hash, $io)) {
            return $clear();
        }
        return [
            'fogcontentupurl' => $offer['url'],
            'fogcontentuppin' => $offer['pin'],
            'fogcontentuptoken' => $token,
        ];
    }
    /**
     * The default seams: the FOG database, this machine's addresses and the
     * SFTP login of the node's storage user.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            'exec' => function (string $sql, array $binds): bool {
                return false !== self::$DB->query($sql, [], $binds);
            },
            'mac' => function ($Task): string {
                return self::primaryMac(
                    (int)$Task->get('hostID'),
                    [ContentToken::class, 'rows']
                );
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'livePin' => function (string $url): string {
                return FosTlsPin::localPin($url);
            },
            'prepare' => [self::class, 'prepareFolder'],
            'capturePool' => [StoragePaths::class, 'capturePool'],
        ];
    }
    /**
     * The folder name of a host MAC: lowercase, no separators.
     *
     * @param string $mac the host MAC, as stored
     *
     * @return string 12 lowercase hex characters, or '' for anything else
     */
    public static function macDir(string $mac): string
    {
        $mac = strtolower(str_replace([':', '-', '.'], '', $mac));
        return 1 === preg_match('/\A[0-9a-f]{12}\z/', $mac) ? $mac : '';
    }
    /**
     * The primary MAC of a host, as stored.
     *
     * The mint and the endpoint both name the staging folder from this row.
     *
     * @param int      $hostID the host
     * @param callable $rows   (sql, binds) => rows, the seam that reads
     *
     * @return string the MAC, or '' when the host has no primary MAC
     */
    public static function primaryMac(int $hostID, callable $rows): string
    {
        $found = $rows(
            'SELECT `hmMAC` FROM `hostMAC` '
            . 'WHERE `hmHostID` = :id AND `hmPrimary` = 1',
            [':id' => $hostID]
        );
        return (string)($found[0]['hmMAC'] ?? '');
    }
    /**
     * Make dev-https/ (0755) and dev-https/<mac>/ (0777) on the node, as its
     * storage user, over the SFTP login TaskQueue::_moveUpload() uses, and
     * empty dev-https/<mac>/.
     *
     * The SFTP server may apply a umask to mkdir, so the mode is set again
     * with a chmod, and each folder is read back. Every entry already in
     * dev-https/<mac>/ is deleted, so a token never meets a file that an
     * earlier boot left. A link or a directory inside is not deleted: it is a
     * failure.
     *
     * @param object $StorageNode the node: get(), sshPort()
     * @param string $mac         the folder name from macDir()
     * @param array|null $pool    pinned store paths and UUID, or NULL for legacy
     *
     * @return bool whether both folders exist and the second one is empty
     */
    public static function prepareFolder($StorageNode, string $mac, ?array $pool = null): bool
    {
        $root = rtrim((string)$StorageNode->get('ftppath'), '/');
        if ('' === $root) {
            return false;
        }
        $ssh = self::$FOGSSH;
        try {
            $ssh->username = $StorageNode->get('user');
            $ssh->password = $StorageNode->get('pass');
            $ssh->host = $StorageNode->get('ip');
            if (!$ssh->connect('', $StorageNode->sshPort())) {
                return false;
            }
            if (null !== $pool && !$ssh->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid'])) {
                return false;
            }
            $staging = $root . '/' . self::STAGING;
            $dir = $staging . '/' . $mac;
            if (!$ssh->exists($staging)) {
                $ssh->sftp_mkdir($staging, 0755);
                $ssh->sftp_chmod($staging, 0755);
            }
            if (!$ssh->exists($dir)) {
                $ssh->sftp_mkdir($dir, 0777);
                $ssh->sftp_chmod($dir, 0777);
            }
            if (!$ssh->exists($staging) || !$ssh->exists($dir)) {
                return false;
            }
            $names = $ssh->listDir($dir);
            if (!is_array($names)) {
                return false;
            }
            foreach ($names as $entry) {
                $path = $dir . '/' . $entry;
                $stat = $ssh->sftp_lstat($path);
                // Only a regular file is deleted (S_IFREG).
                if (!is_array($stat)
                    || 0100000 !== ((int)($stat['mode'] ?? 0) & 0170000)
                    || !$ssh->unlinkFile($path)
                ) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        } finally {
            $ssh->disconnect();
        }
    }
    /**
     * The URL and the pin to send, or null when a condition fails.
     *
     * A pure read: it mints nothing, prepares no folder and writes nothing.
     * The boot guard of a WinPE capture (#3029) asks it at boot, so the boot
     * refuses on the same tests forTask() makes.
     *
     * @param object      $Task        the task
     * @param object      $TaskType    the task type
     * @param object|null $StorageNode the node
     * @param array       $io          seams: isLocal, livePin
     *
     * @return array|null url and pin
     */
    public static function offer(
        $Task,
        $TaskType,
        $StorageNode,
        array $io = []
    ): ?array {
        $offer = self::_offer($Task, $TaskType, $StorageNode, $io + self::defaultIo());
        return null === $offer ? null : ['url' => $offer['url'], 'pin' => $offer['pin']];
    }

    /**
     * The checks forTask() makes before the staging step, or null.
     *
     * @param object      $Task        the task
     * @param object      $TaskType    the task type
     * @param object|null $StorageNode the node
     * @param array       $io          the seams
     *
     * @return array|null url and pin
     */
    private static function _offer(
        $Task,
        $TaskType,
        $StorageNode,
        array $io
    ): ?array {
        if (!$TaskType->isCapture() || $TaskType->isMulticast()) {
            return null;
        }
        if (!$StorageNode || !$StorageNode->get('id')) {
            return null;
        }
        // service/content.php checks the task's own node record, so a URL
        // for any other node would only ever answer 401.
        if ((int)$StorageNode->get('id') !== (int)$Task->get('storagenodeID')) {
            return null;
        }
        // The endpoint writes under the root path, and the mint and the move
        // use the FTP path. When they name different folders, the move would
        // never find what the endpoint wrote.
        if (rtrim((string)$StorageNode->get('ftppath'), '/')
            !== rtrim((string)$StorageNode->get('path'), '/')
        ) {
            return null;
        }
        if (1 !== (int)$StorageNode->get('acceptUpload')
            || 1 !== (int)$StorageNode->get('serveHttps')
        ) {
            return null;
        }
        $ip = trim((string)$StorageNode->get('ip'));
        if ('' === $ip) {
            return null;
        }
        $connection = ContentToken::nodeConnection($StorageNode, $ip, $io);
        if (null === $connection || (int)$Task->get('capturePathID') < 1) {
            return $connection;
        }
        try {
            $pool = $io['capturePool']((int)$StorageNode->get('id'), (int)$Task->get('capturePathID'));
        } catch (\RuntimeException $e) {
            return null;
        }
        if ($pool['path'] !== rtrim((string)$StorageNode->get('path'), '/')
            || $pool['ftppath'] !== rtrim((string)$StorageNode->get('ftppath'), '/')
        ) {
            return null;
        }
        return $connection + ['pool' => $pool];
    }
}
