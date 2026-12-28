<?php
/**
 * The per-task read token, and the four variables that carry it to FOS.
 *
 * PHP version 7.4+
 *
 * @category ContentToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Exception\DeployRefused;
use FOG\Util\ArchiveUnicast;

/**
 * Mints the read token that service/content.php accepts (ADR 0046, step 1).
 *
 * service/hostinfo.php calls forTask() last, and sends the four variables it
 * returns: fogcontenturl, fogcontentpin, fogcontenttoken and
 * fogcontentmanifest. They are empty unless every condition holds:
 *
 *  - the task is a deploy and not multicast;
 *  - the task's storage node is the node hostinfo.php chose, has serveHttps
 *    set, and has a pin (read live from the served key when the node is this
 *    machine, else the pin nodecert.php saved);
 *  - imageVerifications has a verified row for that node, the image and the
 *    image's current generation.
 *
 * When they hold, the token is 64 hex characters from random_bytes(32) and
 * the task stores only its sha256. Otherwise the task stores ''. A second
 * call replaces the first token's hash, so only the latest token reads.
 *
 * The queries go through $io, so a test needs no database. The default $io
 * uses FOGBase::$DB.
 *
 * @category ContentToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ContentToken extends FOGBase
{
    /**
     * The four variable names, in the order they are sent.
     *
     * Each starts with PREFIX. BootMenuBase::stripContentArgs() drops every
     * kernel token that holds PREFIX, and tests/bootmenu-strips-content-args
     * checks that each name here starts with it.
     *
     * @var string[]
     */
    const NAMES = [
        'fogcontenturl',
        'fogcontentpin',
        'fogcontenttoken',
        'fogcontentmanifest',
    ];
    /**
     * The prefix every name in NAMES carries.
     *
     * @var string
     */
    const PREFIX = 'fogcontent';
    /**
     * The only SQL column names storeTaskHash() may update.
     *
     * @var string[]
     */
    private const HASH_COLUMNS = [
        'readTokenHash' => 'taskReadTokenHash',
        'reportTokenHash' => 'taskReportTokenHash',
        'uploadTokenHash' => 'taskUploadTokenHash',
    ];
    /**
     * The variables for one task, with the token's hash saved.
     *
     * @param object      $Task        the task: get(), set()
     * @param object      $TaskType    the task type: isDeploy(), isMulticast()
     * @param object      $Image       the task's image: get()
     * @param object|null $StorageNode the node hostinfo.php chose: get()
     * @param bool        $asked       whether FOS asked for them (content=1)
     * @param array       $io          seams: rows, exec, isLocal, livePin
     *
     * @return array fogcontenturl, fogcontentpin, fogcontenttoken and
     *               fogcontentmanifest (the sha256 of the manifest body that
     *               content.php serves); all four are '' when a condition
     *               fails
     */
    public static function forTask(
        $Task,
        $TaskType,
        $Image,
        $StorageNode,
        bool $asked,
        array $io = []
    ): array {
        $io += self::defaultIo();
        $none = array_fill_keys(self::NAMES, '');
        // Only a FOS that reads the four safely asks for them. An older FOS,
        // a USB boot or a registration exports every reply value to every
        // script, so it gets no token, and none is minted for it.
        $offer = $asked
            ? self::_offer($Task, $TaskType, $Image, $StorageNode, $io)
            : null;
        // The manifest body, of the generation that was checked as verified.
        // Its sha256 goes in the trusted reply, so a node cannot serve a
        // manifest with other files or hashes. No manifest, no offer.
        $body = null === $offer
            ? null
            : ContentEndpoint::manifestBody(
                $offer['imageID'],
                $offer['generation'],
                $io
            );
        if (null === $offer || null === $body) {
            self::storeTaskHash($Task, 'readTokenHash', '', $io);
            return $none;
        }
        // A new hostinfo call replaces the token; FOS must call hostinfo.php
        // once per boot.
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        if (!self::storeTaskHash($Task, 'readTokenHash', $hash, $io)) {
            self::storeTaskHash($Task, 'readTokenHash', '', $io);
            return $none;
        }
        return [
            'fogcontenturl' => $offer['url'],
            'fogcontentpin' => $offer['pin'],
            'fogcontenttoken' => $token,
            'fogcontentmanifest' => hash('sha256', $body),
        ];
    }
    /**
     * The default seams: the FOG database and this machine's addresses.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            'rows' => [self::class, 'rows'],
            'exec' => [self::class, 'exec'],
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'livePin' => function (string $url): string {
                return FosTlsPin::localPin($url);
            },
        ];
    }
    /**
     * Run a write and count the rows it changed, for the default seams of the
     * token classes.
     *
     * @param string $sql   the statement
     * @param array  $binds its named binds
     *
     * @return int the rows, or -1 when the statement failed
     */
    public static function changed(string $sql, array $binds): int
    {
        return self::exec($sql, $binds) ? (int)self::$DB->affectedRows() : -1;
    }
    /**
     * Run a write, for the default `exec` seams.
     *
     * PDODB::query() returns its object also when the statement failed. Only
     * its error says so.
     *
     * @param string $sql   the statement
     * @param array  $binds its named binds
     *
     * @return bool whether the statement ran; it may have changed no row
     */
    public static function exec(string $sql, array $binds): bool
    {
        return empty(self::$DB->query($sql, [], $binds)->error);
    }
    /**
     * The rows a bound query returns, for the default `rows` seam here and in
     * ContentEndpoint.
     *
     * @param string $sql   the query
     * @param array  $binds its named binds
     *
     * @return array the rows, empty when there are none
     */
    public static function rows(string $sql, array $binds): array
    {
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        // PDODB answers no rows with false.
        return is_array($rows) ? $rows : [];
    }
    /**
     * The URL and the pin to send, or null when a condition fails.
     *
     * @param object      $Task        the task
     * @param object      $TaskType    the task type
     * @param object      $Image       the image
     * @param object|null $StorageNode the node
     * @param array       $io          the seams
     *
     * @return array|null url, pin, and the image and generation that were
     *                    checked as verified
     */
    private static function _offer(
        $Task,
        $TaskType,
        $Image,
        $StorageNode,
        array $io
    ): ?array {
        if (!$TaskType->isDeploy()
            || $TaskType->isMulticast()
            || $TaskType->isCapture()
        ) {
            return null;
        }
        if (!$StorageNode || !$StorageNode->get('id')) {
            return null;
        }
        // service/content.php serves from the task's own node record, so a
        // URL for any other node would only ever answer 503.
        if ((int)$StorageNode->get('id') !== (int)$Task->get('storagenodeID')) {
            return null;
        }
        if (ArchiveUnicast::selected($Task)) {
            $ip = trim((string)$StorageNode->get('ip'));
            if (1 !== (int)$StorageNode->get('serveHttps') || '' === $ip) {
                return null;
            }
            try {
                $archive = ArchiveUnicast::forTask($Task, $StorageNode, true);
            } catch (DeployRefused $error) {
                return null;
            }
            $connection = self::nodeConnection($StorageNode, $ip, $io);
            return null === $connection ? null : $connection + [
                'imageID' => (int)$Task->get('imageID'),
                'generation' => $archive['generation'],
            ];
        }
        return self::nodeOffer($Image, $StorageNode, $io);
    }
    /**
     * The URL and the pin of a node that can serve an image, with no task.
     *
     * These are the checks of _offer() that need no task: the node has
     * serveHttps set and an address, it has a verified row for the image's
     * current generation, and it has a pin. _offer() calls this after its
     * task checks, so the deploy path is unchanged. The transfer grant
     * (ADR 0055, D3a) calls it for each candidate node.
     *
     * @param object      $Image       the image: get()
     * @param object|null $StorageNode the node: get()
     * @param array       $io          the seams
     *
     * @return array|null url, pin, and the image and generation that were
     *                    checked as verified
     */
    public static function nodeOffer(
        $Image,
        $StorageNode,
        array $io = []
    ): ?array {
        $io += self::defaultIo();
        if (!$StorageNode || !$StorageNode->get('id')) {
            return null;
        }
        if (1 !== (int)$StorageNode->get('serveHttps')) {
            return null;
        }
        $ip = trim((string)$StorageNode->get('ip'));
        if ('' === $ip) {
            return null;
        }
        $imageID = (int)$Image->get('id');
        if ($imageID < 1) {
            return null;
        }
        $generation = (int)$Image->get('generation');
        $verified = $io['rows'](
            'SELECT `ivID` FROM `imageVerifications` '
            . 'WHERE `ivImageID` = :image AND `ivNodeID` = :node '
            . 'AND `ivGeneration` = :gen AND `ivState` = \'verified\'',
            [
                ':image' => $imageID,
                ':node' => (int)$StorageNode->get('id'),
                ':gen' => $generation,
            ]
        );
        if (count($verified) < 1) {
            return null;
        }
        $connection = self::nodeConnection($StorageNode, $ip, $io);
        if (null === $connection) {
            return null;
        }
        return $connection + [
            'imageID' => $imageID,
            'generation' => $generation,
        ];
    }
    /**
     * The content URL and its public key pin for an eligible storage node.
     *
     * @param object $StorageNode the node
     * @param string $ip          the trimmed node address
     * @param array  $io          the isLocal and livePin seams
     *
     * @return array|null url and pin, or null when the pin is unusable
     *
     * @internal
     */
    public static function nodeConnection($StorageNode, string $ip, array $io): ?array
    {
        $url = self::urlFor($ip, (string)$StorageNode->get('webroot'));
        $pin = $io['isLocal']($ip)
            ? (string)$io['livePin']($url)
            : (string)$StorageNode->get('tlsPin');
        return FosTlsPin::isPin($pin) ? ['url' => $url, 'pin' => $pin] : null;
    }
    /**
     * The content URL of a node.
     *
     * An IPv6 address is in brackets, as storageip is built. An empty node
     * webroot takes the FOG_WEB_ROOT setting, then 'fog', as
     * FOGPage::webrootPath() does.
     *
     * @param string $ip      the node address or name
     * @param string $webroot the node's web root
     *
     * @return string
     */
    public static function urlFor(string $ip, string $webroot): string
    {
        return self::serviceUrl('https', $ip, $webroot, 'service/content.php');
    }
    /**
     * The URL of a path under a node's web root.
     *
     * An IPv6 address is in brackets. An empty web root takes the
     * FOG_WEB_ROOT setting, then 'fog', as FOGPage::webrootPath() does.
     *
     * @param string $scheme  http or https
     * @param string $ip      the node address or name
     * @param string $webroot the node's web root
     * @param string $path    the path under the web root, no leading slash
     *
     * @return string
     */
    public static function serviceUrl(
        string $scheme,
        string $ip,
        string $webroot,
        string $path
    ): string {
        $webroot = trim($webroot, '/');
        if ('' === $webroot) {
            $webroot = trim((string)FOGBase::getSetting('FOG_WEB_ROOT'), '/');
        }
        if ('' === $webroot) {
            $webroot = 'fog';
        }
        return sprintf(
            '%s://%s/%s/%s',
            $scheme,
            FOGBase::urlHost($ip),
            $webroot,
            $path
        );
    }
    /**
     * Save a read, report or upload hash and keep the task object in step.
     *
     * A narrow UPDATE, not a Task::save(): hostinfo.php runs while the task
     * checks in, and a full save would write back every stale field. Task
     * lists readTokenHash, reportTokenHash and uploadTokenHash in
     * $databaseFieldsInsertOnly, so no other save() writes them.
     *
     * @param object $Task  the task
     * @param string $field the task field, one of the keys in HASH_COLUMNS
     * @param string $hash  the sha256, or '' to clear
     * @param array  $io    the exec seam
     *
     * @return bool whether the hash was saved or the clear was skipped
     *
     * @internal
     */
    public static function storeTaskHash($Task, string $field, string $hash, array $io): bool
    {
        $column = self::HASH_COLUMNS[$field] ?? null;
        if (null === $column) {
            return false;
        }
        // Upload must clear the database even if this task object has no hash:
        // the saved hash determines where TaskQueue looks for the capture.
        if ('' === $hash
            && 'uploadTokenHash' !== $field
            && '' === (string)$Task->get($field)
        ) {
            return true;
        }
        $ok = $io['exec'](
            'UPDATE `tasks` SET `' . $column . '` = :hash WHERE `taskID` = :id',
            [':hash' => $hash, ':id' => (int)$Task->get('id')]
        );
        if ($ok) {
            $Task->set($field, $hash);
        }
        return $ok;
    }
}
