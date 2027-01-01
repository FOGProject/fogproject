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
 * so only the latest boot of the task can upload. The call that asks with
 * contentup=1 mints a hash or clears it.
 *
 * A call without contentup=1 never ends a token, because two callers send it
 * during a task (#4130):
 *
 *  - a boot that captures over NFS (from USB, over http:// or with no
 *    fogpin=). An earlier boot of the task can have left a token;
 *  - a post-init script that calls fetchHostInfo while this boot captures
 *    over HTTPS. That capture needs its token.
 *
 * So the call only sets a mark, and only from the address that got the token:
 * any computer that knows the MAC can make the call. The mark is
 * ASKED_AGAIN in taskUploadIP. The next mint writes an address over it.
 *
 * TaskQueue::_moveUpload() then compares the two capture folders on the node.
 * For a task with a hash, the NFS folder must be newer and the task must have
 * the mark. Each NFS client can write the NFS folder, so a
 * newer folder alone proves nothing.
 *
 * The live-state check in ContentEndpoint ends the token when the task ends.
 *
 * The statements, the address, the host MAC, the log and the SFTP step go
 * through $io, so a test needs no database and no node.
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
     * The value of taskUploadIP after the PC asked again. It is no address.
     *
     * @var string
     */
    const ASKED_AGAIN = 'asked again';
    /**
     * The variables for one task, with the token's hash saved.
     *
     * @param object      $Task        the task: get(), set()
     * @param object      $TaskType    the task type: isCapture(), isMulticast()
     * @param object|null $StorageNode the node hostinfo.php chose: get()
     * @param bool        $asked       whether FOS asked for them (contentup=1)
     * @param array       $io          seams: exec, changed, rows, ip, mac,
     *                                 who, log, isLocal, livePin, prepare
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
        if (!$asked) {
            if ($TaskType->isCapture()) {
                self::_markAskedAgain($Task, $io);
            }
            return $none;
        }
        // The one call that asks decides the transport of this boot. With no
        // token, FOS captures over NFS, so the hash of an earlier boot must
        // go. When the clear fails and the task has no mark,
        // TaskQueue::_moveUpload() refuses the newer NFS folder.
        $clear = function () use ($Task, $none, $io): array {
            ContentToken::storeTaskHash($Task, 'uploadTokenHash', '', $io);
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
        // One statement: a token never has the address of an earlier one,
        // which could then set the mark (_markAskedAgain()).
        if (!$io['exec'](
            'UPDATE `tasks` SET `taskUploadTokenHash` = :hash, `taskUploadIP` = :ip WHERE `taskID` = :id',
            [':hash' => $hash, ':ip' => (string)$io['ip'](), ':id' => (int)$Task->get('id')]
        )) {
            return $clear();
        }
        $Task->set('uploadTokenHash', $hash);
        return [
            'fogcontentupurl' => $offer['url'],
            'fogcontentuppin' => $offer['pin'],
            'fogcontentuptoken' => $token,
        ];
    }
    /**
     * Mark a task whose PC called hostinfo.php without contentup=1.
     *
     * Only the address that got the token can set the mark. The host key that
     * opens hostinfo.php proves only that the caller knows the MAC. A request
     * from another address changes nothing and is logged. The statement also
     * names the hash that this request read, so it never marks a newer token.
     * A failed write is logged, and hostinfo.php answers as always.
     *
     * @param object $Task the task: get()
     * @param array  $io   the changed, rows, ip, who and log seams
     *
     * @return void
     */
    private static function _markAskedAgain($Task, array $io): void
    {
        $hash = (string)$Task->get('uploadTokenHash');
        $ip = (string)$io['ip']();
        if ('' === $hash || '' === $ip) {
            return;
        }
        $id = (int)$Task->get('id');
        $changed = $io['changed'](
            'UPDATE `tasks` SET `taskUploadIP` = :mark '
            . 'WHERE `taskID` = :id AND `taskUploadTokenHash` = :hash '
            . 'AND `taskUploadIP` = :ip',
            [':mark' => self::ASKED_AGAIN, ':id' => $id, ':hash' => $hash, ':ip' => $ip]
        );
        if ($changed > 0) {
            return;
        }
        $why = 'the write failed';
        if (0 === $changed) {
            $row = $io['rows'](
                'SELECT `taskUploadIP` FROM `tasks` '
                . 'WHERE `taskID` = :id AND `taskUploadTokenHash` = :hash',
                [':id' => $id, ':hash' => $hash]
            )[0] ?? null;
            $owner = (string)($row['taskUploadIP'] ?? '');
            // A newer request changed the token, or the mark is there.
            if (null === $row || self::ASKED_AGAIN === $owner) {
                return;
            }
            $why = '' === $owner ? 'the token has no address' : 'the token belongs to ' . $owner;
        }
        $io['log'](TaskBootArm::line(
            'uploadtoken',
            $id,
            (string)$io['who']($Task),
            $ip,
            'the new boot is not marked: ' . $why
        ));
    }
    /**
     * Whether the PC of a task called hostinfo.php again after it got its
     * token (_markAskedAgain()).
     *
     * @param int $taskID the task
     *
     * @return bool false also when the read fails
     */
    public static function askedAgain(int $taskID): bool
    {
        $rows = ContentToken::rows(
            'SELECT `taskUploadIP` FROM `tasks` WHERE `taskID` = :id',
            [':id' => $taskID]
        );
        return self::ASKED_AGAIN === ($rows[0]['taskUploadIP'] ?? null);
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
            'exec' => [ContentToken::class, 'exec'],
            'changed' => [ContentToken::class, 'changed'],
            'rows' => [ContentToken::class, 'rows'],
            'ip' => function (): string {
                return (string)self::$remoteaddr;
            },
            'who' => function ($Task): string {
                return (string)$Task->getHost()->get('name');
            },
            'log' => function (string $line): void {
                self::logFault($line);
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
     * delete the committed files in dev-https/<mac>/.
     *
     * The SFTP server may apply a umask to mkdir, so the mode is set again
     * with a chmod, and each folder is read back. A committed file that an
     * earlier boot left is deleted. A link or a directory inside is not
     * deleted: it is a failure.
     *
     * A .part file stays for op=reset of service/content.php, which each client
     * sends before its first put (#4172). The PHP worker of a cut-off client
     * can still have it open, so its disk space is free only after it is
     * emptied. The web user owns it, and the storage user cannot empty it.
     *
     * @param object $StorageNode the node: get(), sshPort()
     * @param string $mac         the folder name from macDir()
     * @param array|null $pool    pinned store paths and UUID, or NULL for legacy
     *
     * @return bool whether both folders exist and the second one has no
     *              committed file
     */
    public static function prepareFolder($StorageNode, string $mac, ?array $pool = null): bool
    {
        $root = rtrim((string)$StorageNode->get('ftppath'), '/');
        if ('' === $root) {
            return self::_notPrepared($StorageNode, 'the node has no root path');
        }
        $ssh = self::$FOGSSH;
        try {
            $ssh->username = $StorageNode->get('user');
            $ssh->password = $StorageNode->get('pass');
            $ssh->host = $StorageNode->get('ip');
            if (!$ssh->connect('', $StorageNode->sshPort())) {
                return self::_notPrepared($StorageNode, $ssh->failureText(
                    'login' === $ssh->lastFailure()
                        ? 'the node refused the SSH login'
                        : 'no SSH connection (the node did not answer, or PHP has no ssh2 extension)'
                ));
            }
            if (null !== $pool && !$ssh->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid'])) {
                return self::_notPrepared($StorageNode, 'the storage pool is not mounted as saved');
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
                return self::_notPrepared($StorageNode, 'the folder could not be made');
            }
            $names = $ssh->listDir($dir);
            if (!is_array($names)) {
                return self::_notPrepared($StorageNode, 'the folder could not be listed');
            }
            foreach ($names as $entry) {
                $path = $dir . '/' . $entry;
                $stat = $ssh->sftp_lstat($path);
                // Only a regular file is deleted (S_IFREG).
                if (!is_array($stat)
                    || 0100000 !== ((int)($stat['mode'] ?? 0) & 0170000)
                ) {
                    return self::_notPrepared($StorageNode, 'the folder holds something that is not a file');
                }
                $isPart = self::PART_SUFFIX === substr((string)$entry, -strlen(self::PART_SUFFIX));
                if (!$isPart && !$ssh->unlinkFile($path)) {
                    return self::_notPrepared($StorageNode, 'an old file could not be deleted');
                }
            }
            return true;
        } catch (\Throwable $e) {
            return self::_notPrepared($StorageNode, $e->getMessage());
        } finally {
            $ssh->disconnect();
        }
    }
    /**
     * Logs why prepareFolder() gives up, and answers false for it. FOS then
     * captures over NFS and says nothing, so only this line shows it (#4504).
     *
     * @param object $StorageNode the node: get()
     * @param string $why         the reason, with no credential in it
     *
     * @return bool false
     */
    private static function _notPrepared($StorageNode, string $why): bool
    {
        self::logFault(sprintf(
            'Capture over HTTPS is off for this task: the staging folder on storage node %d is not ready: %s',
            (int)$StorageNode->get('id'),
            $why
        ));
        return false;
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
        // Legacy tasks have no filesystem identity to prove that distinct
        // names reach one folder. For a pinned task prepareFolder verifies
        // the mount and that both names reach the same directory.
        $pin = (int)$Task->get('capturePathID');
        if (!$pin && rtrim((string)$StorageNode->get('ftppath'), '/') !== rtrim((string)$StorageNode->get('path'), '/')) {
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
        if (null === $connection || !$pin) {
            return $connection;
        }
        try {
            $pool = $io['capturePool']((int)$StorageNode->get('id'), $pin);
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
