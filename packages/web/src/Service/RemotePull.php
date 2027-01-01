<?php
/**
 * The pass that pulls images from independent FOG servers.
 *
 * PHP version 7.4+
 *
 * @category RemotePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Boot\FosTlsPin;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Items\Image;
use FOG\Items\RemoteImage;
use FOG\Items\User;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\FirmwareCache;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;
use FOG\Util\RemoteSecret;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Webhook\UrlGuard;

/**
 * The remote pass of ADR 0055, slice 3b.
 *
 * FOGSyncReplicator runs it after the node pass of ImagePull. For each
 * enabled remoteServers row that has a confirmed pin, a token and a storage
 * group whose master is on this machine, it lists the images the source
 * offers, decides for each linked image whether to pull it, asks the source
 * for a transfer grant and hands the pull to ImagePull::pullImage() with an
 * ImagePullRemoteSource. The staged swap, the child and the time bound are
 * the node pull's own.
 *
 * A server with "Pull all images that this server offers" on (#3089) first
 * gets a local image and a link for each offered image that has none. The pass
 * does that as the user who turned the option on, with the permissions and
 * sites that this user has now.
 *
 * Trust. The list and the grant go to the confirmed pin (rsPin) with the API
 * token as the Bearer token. The content requests go to the pin in the grant
 * with the transfer token. Every URL passes urlAllowed(): https, no userinfo,
 * and no loopback, link-local or unspecified address, and the address that
 * check resolved is the one curl connects to.
 *
 * @category RemotePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemotePull extends FOGBase
{
    /**
     * The peer's firmware cache export: the manifest, or one file.
     *
     * @var string
     */
    const FIRMWARE_PATH = '/api/v1/imagetransfer/firmware';
    /**
     * The query of every list and grant request: the engines this server can
     * pull (#3577). A source offers a WIM image only to a caller that names
     * `wim`. An older source ignores it and offers no WIM image.
     *
     * @var string
     */
    const ENGINES_QUERY = '?engines=partclone,wim';
    /**
     * The largest list body read, in bytes.
     *
     * @var int
     */
    const LIST_MAX = 8388608;
    /**
     * The largest grant body read, in bytes.
     *
     * @var int
     */
    const GRANT_MAX = 65536;
    /**
     * A grant is renewed this many seconds before it expires.
     *
     * @var int
     */
    const REGRANT_MARGIN = 120;
    /**
     * The path a grant URL must end in.
     *
     * @var string
     */
    const CONTENT_PATH = '/service/content.php';
    /**
     * curl: could not resolve the host.
     *
     * @var int
     */
    const CURLE_RESOLVE = 6;
    /**
     * curl: could not connect.
     *
     * @var int
     */
    const CURLE_CONNECT = 7;
    /**
     * curl: the operation timed out.
     *
     * @var int
     */
    const CURLE_TIMEOUT = 28;
    /**
     * curl: the pinned public key does not match (CURLE_SSL_PINNEDPUBKEYNOTMATCH).
     *
     * @var int
     */
    const CURLE_PIN = 90;
    /**
     * The largest number an int(11) column holds.
     *
     * @var int
     */
    const INT_MAX = 2147483647;
    /**
     * _grantFault(): the source refused the image.
     *
     * @var string
     */
    const GRANT_REFUSED = 'refused';
    /**
     * _grantFault(): the source refused the API token.
     *
     * @var string
     */
    const GRANT_TOKEN = 'token';
    /**
     * _grantFault(): the request failed.
     *
     * @var string
     */
    const GRANT_FAILED = 'failed';
    /**
     * _grantFault(): the source sent a grant that cannot be used.
     *
     * @var string
     */
    const GRANT_UNUSABLE = 'unusable';
    /**
     * The name lookup: fn(string $host): array of address texts. Null uses
     * the system. A test sets it.
     *
     * @var callable|null
     */
    public static $resolver = null;
    /**
     * The puller that runs this pass.
     *
     * @var ImagePull
     */
    private $_puller;
    /**
     * Builds the pass.
     *
     * @param ImagePull $puller The puller: it runs the pulls, owns the time
     *                          bound and the log.
     *
     * @return void
     */
    public function __construct(ImagePull $puller)
    {
        $this->_puller = $puller;
    }
    /**
     * Whether a value of a source can be stored as the ID of a source image.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    public static function isStorableID($value): bool
    {
        return is_int($value) && $value >= 1 && $value <= self::INT_MAX;
    }
    /**
     * A text of a source as the database can store it. The tables are utf8mb3,
     * so a 4-byte character, such as an emoji, becomes U+FFFD.
     *
     * @param string   $text The text.
     * @param int|null $max  The most characters to keep, or null for all.
     *
     * @return string
     */
    public static function storable(string $text, ?int $max = null): string
    {
        return mb_substr(
            (string)preg_replace('/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", mb_scrub($text, 'UTF-8')),
            0,
            $max,
            'UTF-8'
        );
    }
    /**
     * Whether a URL may be used to reach a source, and where it points.
     *
     * The URL is https, has no userinfo, and every address its host resolves
     * to (an IPv4-mapped IPv6 address as its IPv4 address) is not loopback,
     * link-local or unspecified. A private address is allowed: the source is
     * often on the same network. The first address is returned, so the caller
     * connects to the address that was checked and a second lookup cannot
     * move the connection (CURLOPT_RESOLVE).
     *
     * @param string $url The URL.
     *
     * @return array|null host, port, ip, path; null when the URL is refused
     */
    public static function urlAllowed(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts)
            || 'https' !== strtolower((string)($parts['scheme'] ?? ''))
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }
        $host = trim((string)$parts['host'], '[]');
        $port = (int)($parts['port'] ?? 443);
        // parse_url() already refuses a port above 65535.
        if ($port < 1) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } elseif (1 === preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host)) {
            $ips = self::_resolve($host);
        } else {
            return null;
        }
        if ([] === $ips) {
            return null;
        }
        foreach ($ips as $ip) {
            $class = UrlGuard::addressClass((string)$ip);
            if (null === $class || in_array($class, ['loopback', 'linklocal', 'unspecified'], true)) {
                return null;
            }
        }
        return [
            'host' => $host,
            'port' => $port,
            'ip' => (string)$ips[0],
            'path' => (string)($parts['path'] ?? '')
        ];
    }
    /**
     * The addresses of a host name.
     *
     * @param string $host The name.
     *
     * @return array
     */
    private static function _resolve(string $host): array
    {
        if (null !== self::$resolver) {
            return array_values((array)call_user_func(self::$resolver, $host));
        }
        $found = [];
        foreach ((array)@gethostbynamel($host) as $ip) {
            $found[] = $ip;
        }
        foreach ((array)@dns_get_record($host . '.', DNS_AAAA) as $record) {
            if (isset($record['ipv6'])) {
                $found[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($found));
    }
    /**
     * The curl options of a request to a remote server.
     *
     * The pin is the check, as for the node pull (ADR 0046): the source's
     * certificate is signed by an installer CA that no CA bundle carries.
     * There is no CURLOPT_INTERFACE and no node header: the request is the
     * bearer's own.
     *
     * @param string $pin     The base64 SHA-256 pin to match.
     * @param array  $checked urlAllowed() of the URL.
     * @param string $bearer  The Bearer token.
     * @param array  $headers More header lines.
     *
     * @return array
     */
    public static function curlOptions(string $pin, array $checked, string $bearer, array $headers = []): array
    {
        $options = [
            CURLOPT_PINNEDPUBLICKEY => 'sha256//' . trim($pin),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT => ImagePull::CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => ImagePull::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => ImagePull::LOW_SPEED_TIME,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $bearer], $headers)
        ];
        // The checked address, so the connection goes where the check looked.
        // An IPv6 literal needs none: curl connects to it as it is.
        if (false === strpos((string)$checked['ip'], ':') || !filter_var($checked['host'], FILTER_VALIDATE_IP)) {
            $options[CURLOPT_RESOLVE] = [
                sprintf('%s:%d:%s', $checked['host'], $checked['port'], $checked['ip'])
            ];
        }
        return $options;
    }

    /**
     * Pulls firmware on demand using the remote server pairing. Independent
     * of the image replicator, storage groups, and image links.
     *
     * @param string        $url   Remote server base URL
     * @param string        $pin   Confirmed TLS pin
     * @param string        $token Scoped pairing Bearer token
     * @param FirmwareCache $cache Destination cache
     *
     * @return int CAB count from the source
     */
    public static function pullFirmware(string $url, string $pin, string $token, FirmwareCache $cache): int
    {
        $url = rtrim(trim($url), '/');
        $checked = self::urlAllowed($url);
        if ($checked === null || !FosTlsPin::isPin($pin) || $token === '') {
            throw new \RuntimeException(_('The remote firmware source does not have a valid HTTPS pairing.'), 400);
        }
        $endpoint = $url . self::FIRMWARE_PATH;
        $options = self::curlOptions($pin, $checked, $token);
        $body = '';
        $reply = ImagePull::fetch(
            $endpoint,
            // The source hashes every CAB before it answers.
            $options + [CURLOPT_TIMEOUT => ImagePull::LOW_SPEED_TIME],
            static function (string $part, int $status) use (&$body): bool {
                if ($status !== 200 || strlen($part) > FirmwareCache::MANIFEST_MAX - strlen($body)) {
                    return false;
                }
                $body .= $part;
                return true;
            }
        );
        if ($reply['errno'] === self::CURLE_PIN) {
            throw new \RuntimeException(_('The remote firmware source changed its TLS key.'), 502);
        }
        if ($reply['status'] === 404) {
            throw new \RuntimeException(_('The source has no exportable firmware cache.'), 404);
        }
        if ($reply['status'] !== 200 || $reply['error'] !== '') {
            throw new \RuntimeException(
                sprintf(_('Unable to read the source firmware cache (HTTP %d).'), $reply['status']),
                502
            );
        }
        $manifest = json_decode($body, true, 16);
        if (!is_array($manifest)) {
            throw new \RuntimeException(_('The source firmware cache manifest is invalid.'), 502);
        }
        return $cache->publishPull(
            $manifest,
            static function (string $name, $out, int $size) use ($endpoint, $options): bool {
                $remaining = $size;
                $reply = ImagePull::fetch(
                    $endpoint . '?file=' . rawurlencode($name),
                    $options,
                    static function (string $part, int $status) use ($out, &$remaining): bool {
                        $length = strlen($part);
                        if ($status !== 200 || $length > $remaining || fwrite($out, $part) !== $length) {
                            return false;
                        }
                        $remaining -= $length;
                        return true;
                    }
                );
                return $remaining === 0 && $reply['status'] === 200 && $reply['error'] === '';
            }
        );
    }
    /**
     * The group's master storage node when it is on this machine.
     *
     * The target of a pull must be this machine: the child writes under the
     * node's ftppath as the storage account here.
     *
     * @param int         $groupID The storage group.
     * @param string|null $why     Set to the problem when the master is on
     *                             this machine but cannot be used, else null.
     *
     * @return object|null the node: id, name, ip, ftppath, storagegroupID
     */
    public static function localMaster(int $groupID, ?string &$why = null)
    {
        $why = null;
        if ($groupID < 1) {
            return null;
        }
        self::getIPAddress();
        foreach ((array)Route::getIds('storagenode', ['storagegroupID' => $groupID, 'isEnabled' => 1, 'isMaster' => 1]) as $id) {
            $nodeIP = Route::getIds('storagenode', ['id' => $id], 'ip');
            $ip = self::resolveHostname((string)array_shift($nodeIP));
            if (!in_array($ip, self::$ips)) {
                continue;
            }
            $node = self::storageNodeItem($id, $problem);
            if ($node) {
                $why = null;
                return $node;
            }
            $why = $problem ?? $why;
        }
        return null;
    }
    /**
     * Why a pull stops for a new local generation.
     *
     * @return string
     */
    public static function changedReason(): string
    {
        return _('The local copy was changed since the last pull. Accept the source copy to replace it.');
    }
    /**
     * Why the first pull stops for files in the image folder (#3647).
     *
     * @return string
     */
    public static function occupiedReason(): string
    {
        return _('The image folder holds files that no pull put there. Accept the source copy to replace them.');
    }
    /**
     * Whether a pull may replace files that are in the image folder (#3647).
     *
     * Before its first pull a link has put no file there, so the files are
     * somebody else's. It may replace them when it is moving (a pull stopped
     * half way and they are its own), or when an admin accepted the source
     * copy: that records the local generation, which is NULL until then.
     *
     * @param array $link The remoteImages row.
     *
     * @return bool
     */
    public static function mayReplace(array $link): bool
    {
        return null !== $link['riLastSuccess']
            || null !== $link['riLocalGeneration']
            || RemoteImage::STATE_MOVING === (string)$link['riState'];
    }
    /**
     * Whether a new generation would overwrite local work.
     *
     * A linked image that has pulled before has a generation and a manifest
     * hash on record. When the local generation or the local manifest differs
     * from them, the image was captured, replaced or changed since, and a
     * pull would overwrite that work. An image that never pulled starts at
     * generation 0. Asked until the first file moves: after that the folder
     * holds files of two generations, and only the pull can repair it.
     *
     * @param array       $link            The remoteImages row.
     * @param int         $localGeneration The local image's generation.
     * @param string|null $localManifest   ContentEndpoint::manifestBody() of
     *                                     it, null when it has none.
     *
     * @return string|null the reason; null when there is no conflict
     */
    public static function conflict(array $link, int $localGeneration, ?string $localManifest): ?string
    {
        // Never pulled: no manifest is on record to compare with.
        if (null === $link['riLastSuccess']) {
            return $localGeneration === (int)$link['riLocalGeneration'] ? null
                : _('The local image was captured before its first pull. Accept the source copy to replace it.');
        }
        if ($localGeneration !== (int)$link['riLocalGeneration']) {
            return self::changedReason();
        }
        if (null === $localManifest || !hash_equals((string)$link['riManifestSha256'], hash('sha256', $localManifest))) {
            return _('The files of the local copy changed since the last pull. Accept the source copy to replace it.');
        }
        return null;
    }
    /**
     * Reads a grant body.
     *
     * @param string $body The 201 body.
     *
     * @return array|null generation, manifest, url, pin, token, expires (Unix
     *                    seconds), checked (urlAllowed() of the URL); null
     *                    when a field is missing or wrong, or the URL is not
     *                    allowed or does not end in /service/content.php
     */
    public static function grantFromBody(string $body): ?array
    {
        $doc = json_decode($body, true);
        if (!is_array($doc)
            || !is_int($doc['generation'] ?? null) || $doc['generation'] < 0 || $doc['generation'] > self::INT_MAX
            || !is_string($doc['manifest'] ?? null) || 1 !== preg_match('/^[0-9a-f]{64}$/', $doc['manifest'])
            || !is_string($doc['url'] ?? null)
            || !FosTlsPin::isPin($doc['pin'] ?? null)
            || !is_string($doc['token'] ?? null) || 1 !== preg_match('/^[0-9a-f]{64}$/', $doc['token'])
            || !is_string($doc['expires'] ?? null) || false === strtotime($doc['expires'])
        ) {
            return null;
        }
        $checked = self::urlAllowed($doc['url']);
        $path = null === $checked ? '' : $checked['path'];
        $tail = self::CONTENT_PATH;
        if (null === $checked || strlen($path) < strlen($tail) || substr($path, -strlen($tail)) !== $tail) {
            return null;
        }
        return [
            // The image definition the source exports (#3050). Read by
            // imageMetadata(); an older source sends the row without some keys.
            'image' => is_array($doc['image'] ?? null) ? $doc['image'] : [],
            'generation' => $doc['generation'],
            'manifest' => $doc['manifest'],
            'url' => $doc['url'],
            'pin' => $doc['pin'],
            'token' => $doc['token'],
            'expires' => (int)strtotime($doc['expires']),
            'checked' => $checked
        ];
    }
    /**
     * The image fields a pull copies from the source's image row (#3050),
     * friendly key => images column.
     *
     * The engine is not here. ImagePullRemoteSource::done() writes these
     * columns on every pull, and a pull never changes the engine (#3577).
     * wimRecovery (#3578), wimFastStartupOff (#3790) and cleanBootEntries
     * (#3989) are not here either: only the pick copies them.
     *
     * @var array
     */
    const IMAGE_METADATA = [
        'archID' => 'imageArchID',
        'sectorsize' => 'imageSectorSize',
        'size' => 'imageSize',
        'createdTime' => 'imageDateTime',
        'wimCompress' => 'imageWimCompress',
        'wimIndex' => 'imageWimIndex',
        'wimAppliedBytes' => 'imageWimAppliedBytes'
    ];
    /**
     * The whole numbers of a WIM image row, friendly key => the form the
     * source may send (#3577). An index is 1 to 9999, the limit of
     * Get-FogWimIndex in the WinPE script. Eighteen digits fit an int.
     *
     * @var array
     */
    const WIM_NUMBERS = [
        'wimIndex' => '/\A[1-9][0-9]{0,3}\z/',
        'wimAppliedBytes' => '/\A(0|[1-9][0-9]{0,17})\z/'
    ];
    /**
     * The longest imageSize the column holds.
     *
     * @var int
     */
    const IMAGE_SIZE_MAX = 255;
    /**
     * The checked metadata of a source image row, to write to a local image.
     *
     * Only the keys the row carries are answered, so a source that sends
     * fewer keys leaves the other fields as they are. The architecture
     * arrives by name and is looked up here: an unknown name is NULL. A
     * number is skipped, because an older source sends the id, which means
     * another row on this server. A sector size other than 512 or 4096 is
     * NULL. A date that is not Y-m-d H:i:s, or a size that is not a string
     * that the column can hold, is skipped. The three WIM values are
     * answered for a WIM image only, and a bad one is skipped: imageRefusal()
     * refuses the row then.
     *
     * @param array $image The image row of the grant.
     *
     * @return array friendly key => value (null writes NULL)
     */
    public static function imageMetadata(array $image): array
    {
        $out = [];
        if (array_key_exists('archID', $image) && (is_string($image['archID']) || null === $image['archID'])) {
            $name = trim((string)$image['archID']);
            if ('' === $name) {
                $out['archID'] = null;
            } elseif (!ctype_digit($name)) {
                $found = self::rows(
                    'SELECT `archID` FROM `architectures` WHERE LOWER(`archName`) = :n LIMIT 1',
                    [':n' => strtolower($name)]
                );
                $out['archID'] = isset($found[0]) ? (int)$found[0]['archID'] : null;
            }
        }
        if (array_key_exists('sectorsize', $image)) {
            $sector = $image['sectorsize'];
            $out['sectorsize'] = (is_int($sector) || (is_string($sector) && ctype_digit($sector)))
                && in_array((int)$sector, [512, 4096], true) ? (int)$sector : null;
        }
        if (is_string($image['size'] ?? null) && strlen($image['size']) <= self::IMAGE_SIZE_MAX
            && $image['size'] === self::storable($image['size'])
        ) {
            $out['size'] = $image['size'];
        }
        $createdTime = self::captureTime($image['createdTime'] ?? null);
        if (null !== $createdTime) {
            $out['createdTime'] = $createdTime;
        }
        if (ImagingEngine::WIM === self::imageEngine($image)) {
            if (in_array($image['wimCompress'] ?? null, ImagingEngine::WIM_COMPRESS_LEVELS, true)) {
                $out['wimCompress'] = $image['wimCompress'];
            }
            foreach (self::WIM_NUMBERS as $key => $form) {
                $value = $image[$key] ?? null;
                if ((is_int($value) || is_string($value)) && 1 === preg_match($form, (string)$value)) {
                    $out[$key] = (int)$value;
                }
            }
        }
        return $out;
    }
    /**
     * The imaging engine of a source image row (#3577).
     *
     * @param array $image The image row of the grant.
     *
     * @return string|null partclone for a row without one, as an older source
     *                     sends it; null when this server does not know it
     */
    public static function imageEngine(array $image): ?string
    {
        $engine = $image['engine'] ?? '';
        if ('' === $engine) {
            return ImagingEngine::PARTCLONE;
        }
        return in_array($engine, [ImagingEngine::PARTCLONE, ImagingEngine::WIM], true) ? $engine : null;
    }
    /**
     * Why a source image row cannot be pulled (#3577).
     *
     * A WIM image needs its three WIM values. Without them, the new file would
     * be beside the index of the old one.
     *
     * @param array       $image       The image row of the grant.
     * @param string|null $localEngine The engine of the local image; null when
     *                                 there is no local image yet.
     *
     * @return string|null null when it can be pulled
     */
    public static function imageRefusal(array $image, ?string $localEngine): ?string
    {
        $engine = self::imageEngine($image);
        if (null === $engine) {
            return _('The source sent an imaging engine that this server does not know.');
        }
        if (null !== $localEngine && $localEngine !== $engine) {
            return _('The source image uses another imaging engine than the local image. Pick the image again.');
        }
        if (ImagingEngine::WIM === $engine) {
            $values = self::imageMetadata($image);
            if (!isset($values['wimCompress'], $values['wimIndex'], $values['wimAppliedBytes'])) {
                return _('The source sent WIM settings that this server cannot use.');
            }
        }
        return null;
    }
    /**
     * Validates a capture time in the format shared by the list and grant.
     *
     * @param mixed $value The source's UTC imageDateTime.
     *
     * @return string|null The original value if it fits a portable SQL TIMESTAMP.
     */
    public static function captureTime($value): ?string
    {
        if (!is_string($value)
            || $value < '1970-01-01 00:00:01' || $value > '2038-01-19 03:14:07'
            || false !== strpos($value, "\0")
        ) {
            return null;
        }
        $when = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return false !== $when && $when->format('Y-m-d H:i:s') === $value ? $value : null;
    }
    /**
     * Fills a missing capture time after checking the granted generation.
     * Called by the main server inside the remote pull's finish transaction.
     *
     * @param int   $imageID    The local image.
     * @param int   $generation Its local generation.
     * @param mixed $value      The capture time in the grant.
     *
     * @return void
     */
    public static function backfillGrantedCaptureTime(int $imageID, int $generation, $value): void
    {
        $createdTime = self::captureTime($value);
        if (null !== $createdTime) {
            self::write(
                'UPDATE `images` SET `imageDateTime` = :created '
                . 'WHERE `imageID` = :id AND `imageGeneration` = :g AND ' . self::noDateSql('`imageDateTime`'),
                [':created' => $createdTime, ':id' => $imageID, ':g' => $generation]
            );
        }
    }
    /**
     * Whether a picked image may be stored under a local path.
     *
     * The path is one folder name under the master's storage root. It is
     * refused when it has a `/`, a control character, a `.` or `..` folder, a
     * reserved name (the ones the image form and Image::save() refuse), the
     * files of an image in Recently Deleted (#3781), a folder that exists on
     * the master, another image's path, or a path that overlaps a storage
     * sync item.
     *
     * @param string $path    The local path.
     * @param string $root    The storage root of the target; '' skips the
     *                        check for an existing folder.
     * @param int    $groupID The storage group that the pull writes to. 0 is
     *                        only for a path that is a proposal: it does not
     *                        look in Recently Deleted.
     * @param int    $ownerID An image that may hold the path already.
     *
     * @return string|null the reason; null when the path is allowed
     */
    public static function localPathAllowed(
        string $path,
        string $root,
        int $groupID,
        int $ownerID = 0
    ): ?string {
        if ('' === $path || '' === trim($path)) {
            return _('The image path is empty.');
        }
        if (false !== strpos($path, '/') || false !== strpos($path, '\\')) {
            return _('The image path must be one folder name, without a /.');
        }
        if (\FOG\Util\SyncPathRules::hasControlChar($path)) {
            return _('The image path has a control character.');
        }
        if ('.' === $path || '..' === $path || \FOG\Util\SyncPathRules::hasDotFolder($path)) {
            return _('The image path has a . or .. folder. Use a path without them.');
        }
        $reserved = array_merge(
            Image::RESERVED_FOLDERS,
            [ImagePull::PULL_DIR, \FOG\Util\ImageChunker::CHUNK_DIR]
        );
        if (in_array(strtolower($path), $reserved, true)) {
            return _('Please choose a different filename/path as this is reserved');
        }
        // Before the look at the disk: this text says whose files are there.
        $refusal = $groupID < 1 ? null
            : Image::deletedImageRefusal($path, Image::masterPlaces([$groupID]), $path, $ownerID);
        if (null !== $refusal) {
            return $refusal;
        }
        if ('' !== $root && file_exists(rtrim($root, '/') . '/' . $path)) {
            return _('A folder with this path exists on the storage node already.');
        }
        if (Image::pathInUse($path, $ownerID)) {
            return _('The path requested is already in use by another image!');
        }
        return \FOG\Util\SyncPathRules::overlapReason(
            $path,
            \FOG\Items\SyncPath::itemEntries(\FOG\Items\SyncPath::others())
        );
    }
    /**
     * Rows of one SELECT.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, by name.
     *
     * @return array
     */
    public static function rows(string $sql, array $binds = []): array
    {
        $st = self::$DB->link()->prepare($sql);
        $st->execute($binds);
        return (array)$st->fetchAll(\PDO::FETCH_ASSOC);
    }
    /**
     * One INSERT, UPDATE or DELETE.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, by name.
     *
     * @return void
     */
    public static function write(string $sql, array $binds = []): void
    {
        self::$DB->link()->prepare($sql)->execute($binds);
    }
    /**
     * Sets columns of one row of a table of this feature. The column names
     * come from the code, never from a request.
     *
     * @param string $table  remoteServers or remoteImages.
     * @param string $keyCol The primary key column.
     * @param int    $id     The key.
     * @param array  $values column => value; null writes SQL NULL.
     *
     * @return void
     */
    public static function set(string $table, string $keyCol, int $id, array $values): void
    {
        $sets = [];
        $binds = [':key' => $id];
        $i = 0;
        foreach ($values as $column => $value) {
            $sets[] = '`' . $column . '` = :v' . $i;
            $binds[':v' . $i] = $value;
            $i++;
        }
        self::write(
            'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE `' . $keyCol . '` = :key',
            $binds
        );
    }
    /**
     * Records that a source answered and accepted the token.
     *
     * @param int $serverID The remoteServers id.
     *
     * @return void
     */
    public static function recordContact(int $serverID): void
    {
        self::set(
            'remoteServers',
            'rsID',
            $serverID,
            ['rsLastContact' => self::storageNow(), 'rsUnreachableSince' => null, 'rsLastError' => '']
        );
    }
    /**
     * Runs the pass: every enabled server that is ready.
     *
     * A server or an image that throws is logged and the pass goes on.
     *
     * @return void
     */
    public function pass(): void
    {
        foreach ($this->servers() as $server) {
            if ($this->_puller->timeUp()) {
                return;
            }
            try {
                $this->_server($server);
            } catch (\Throwable $e) {
                $this->_puller->line(
                    sprintf(
                        _('The pull from the remote server %1$s stopped: %2$s'),
                        addcslashes((string)$server['rsName'], "\0..\37\177"),
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        }
    }
    /**
     * The local image ids whose staged files stay on a storage root: the
     * linked images that are pulling or moving there (decision 11). An image
     * whose pool cannot be read now stays on every root: any of them can hold
     * its files.
     *
     * @param string $root The storage root, as ImagePull::sweepKey() gives it.
     *
     * @return array
     */
    public function keepIds(string $root): array
    {
        $keep = [];
        $roots = [];
        foreach (self::rows(
            'SELECT `riLocalImageID`, `rsStorageGroupID` FROM `remoteImages` '
            . 'JOIN `remoteServers` ON `rsID` = `riRemoteServerID` '
            . 'WHERE `riState` IN (:pulling, :moving)',
            [':pulling' => RemoteImage::STATE_PULLING, ':moving' => RemoteImage::STATE_MOVING]
        ) as $row) {
            $group = (int)$row['rsStorageGroupID'];
            if ($group < 1) {
                continue;
            }
            if (!array_key_exists($group, $roots)) {
                $roots[$group] = $this->master($group);
            }
            if (null === $roots[$group]) {
                continue;
            }
            $imageID = (int)$row['riLocalImageID'];
            try {
                $selected = $this->_puller->receiverRoot($roots[$group], $imageID);
            } catch (\RuntimeException $error) {
                $keep[] = $imageID;
                continue;
            }
            if ((realpath($selected) ?: rtrim($selected, '/')) === $root) {
                $keep[] = $imageID;
            }
        }
        return $keep;
    }
    /**
     * The servers that may pull: enabled, with a pin, a token and a group.
     * A test replaces it.
     *
     * @return array remoteServers rows
     */
    protected function servers(): array
    {
        return self::rows(
            'SELECT * FROM `remoteServers` WHERE `rsEnabled` = 1 AND `rsPin` <> \'\' '
            . 'AND `rsTokenCipher` IS NOT NULL AND `rsTokenCipher` <> \'\' '
            . 'AND `rsStorageGroupID` IS NOT NULL ORDER BY `rsID`'
        );
    }
    /**
     * The group's master on this machine. A test replaces it.
     *
     * @param int $groupID The storage group.
     *
     * @return object|null
     */
    protected function master(int $groupID)
    {
        return self::localMaster($groupID);
    }
    /**
     * The pin of the key a remote server presents now. A test replaces it.
     *
     * @param string $url The source web root.
     *
     * @return string
     */
    protected function remotePin(string $url): string
    {
        return FosTlsPin::remotePin($url);
    }
    /**
     * The API token of a server in the clear. A test replaces it.
     *
     * @param array $server The remoteServers row.
     *
     * @return string|null
     */
    protected function token(array $server): ?string
    {
        return RemoteSecret::decrypt((string)$server['rsTokenCipher']);
    }
    /**
     * The manifest body of the local copy of an image. A test replaces it.
     *
     * @param int $imageID    The local image.
     * @param int $generation Its generation.
     *
     * @return string|null
     */
    public function localManifest(int $imageID, int $generation): ?string
    {
        return ContentEndpoint::manifestBody(
            $imageID,
            $generation,
            ['rows' => [ContentToken::class, 'rows']]
        );
    }
    /**
     * The source of one pull. A test replaces it, to watch the gate.
     *
     * @param array  $srv    The server context (see _server()).
     * @param array  $link   The remoteImages row.
     * @param array  $grant  The grant (grantFromBody()).
     * @param object $target The local master node.
     *
     * @return ImagePullRemoteSource
     */
    protected function source(array $srv, array $link, array $grant, $target): ImagePullRemoteSource
    {
        return new ImagePullRemoteSource($this, $srv, $link, $grant, $target);
    }
    /**
     * The clock, in Unix seconds.
     *
     * @return int
     */
    public function clock(): int
    {
        return $this->_puller->clock();
    }
    /**
     * Asks a source for a grant: POST <url>/api/v1/imagetransfer/{id}, with
     * ENGINES_QUERY.
     *
     * @param array $srv      The server context: url, pin, token, checked.
     * @param int   $remoteID The image on the source.
     *
     * @return array status, errno, error, grant (grantFromBody() or null)
     */
    public function requestGrant(array $srv, int $remoteID): array
    {
        $body = '';
        $answer = ImagePull::fetch(
            $srv['url'] . '/api/v1/imagetransfer/' . $remoteID . self::ENGINES_QUERY,
            self::curlOptions(
                (string)$srv['pin'],
                $srv['checked'],
                (string)$srv['token'],
                ['Accept: application/json']
            ) + [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => ''],
            function ($chunk, $status) use (&$body) {
                if (201 !== $status || strlen($body) + strlen($chunk) > self::GRANT_MAX) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $status = (int)($answer['status'] ?? 0);
        $error = (string)($answer['error'] ?? '');
        return [
            'status' => $status,
            'errno' => (int)($answer['errno'] ?? 0),
            'error' => $error,
            'grant' => 201 === $status && '' === $error ? self::grantFromBody($body) : null
        ];
    }
    /**
     * Why the answer to a grant request gives nothing to pull.
     *
     * @param array $result What requestGrant() answered.
     *
     * @return string[] one of the GRANT_ constants and its text; two empty
     *                  strings when the grant can be used. The text of
     *                  GRANT_FAILED is only the cause.
     */
    private static function _grantFault(array $result): array
    {
        $status = $result['status'];
        if (in_array($status, [404, 403, 409], true)) {
            return [self::GRANT_REFUSED, sprintf(_('The source refused a grant (HTTP %d).'), $status)];
        }
        if (401 === $status) {
            return [self::GRANT_TOKEN, _('The source server refused the API token (HTTP 401).')];
        }
        if (201 !== $status || 0 !== $result['errno'] || '' !== $result['error']) {
            // The body of another status is not read, so curl's error says
            // nothing there.
            $error = mb_substr($result['error'], 0, 300);
            if (0 === $status && '' !== $error) {
                return [self::GRANT_FAILED, $error];
            }
            return [self::GRANT_FAILED, 'HTTP ' . $status . (201 === $status && '' !== $error ? ': ' . $error : '')];
        }
        return null === $result['grant'] ? [self::GRANT_UNUSABLE, self::_unusableGrant()] : ['', ''];
    }
    /**
     * What to say of a grant that this server cannot use.
     *
     * @return string
     */
    private static function _unusableGrant(): string
    {
        return _('The source sent a grant that cannot be used.');
    }
    /**
     * Runs the pass of one server.
     *
     * @param array $row The remoteServers row.
     *
     * @return void
     */
    private function _server(array $row): void
    {
        $serverID = (int)$row['rsID'];
        $target = $this->master((int)$row['rsStorageGroupID']);
        if (null === $target) {
            return;
        }
        $this->_puller->noteRoot($target);
        $token = $this->token($row);
        if (null === $token) {
            self::set('remoteServers', 'rsID', $serverID, ['rsLastError' => 'remote_key_unusable']);
            return;
        }
        $url = rtrim(trim((string)$row['rsURL']), '/');
        $checked = self::urlAllowed($url);
        if (null === $checked) {
            self::set('remoteServers', 'rsID', $serverID, ['rsLastError' => 'url_not_allowed']);
            return;
        }
        $bandwidth = (int)($row['rsReceiveBandwidth'] ?? 0);
        $srv = [
            'id' => $serverID,
            'name' => (string)$row['rsName'],
            'url' => $url,
            'pin' => (string)$row['rsPin'],
            'token' => $token,
            'checked' => $checked,
            'rateLimit' => $bandwidth > 0 ? new ImagePullRateLimit($bandwidth) : null
        ];
        $listed = $this->_list($srv);
        if (null === $listed) {
            return;
        }
        if (1 === (int)($row['rsPullAll'] ?? 0)) {
            try {
                $this->_pullAll($row, $srv, $listed, $target);
            } catch (\Throwable $e) {
                // The images that are linked still update.
                $this->_puller->line(
                    sprintf(
                        _('Images of the remote server %1$s were not added: %2$s'),
                        addcslashes($srv['name'], "\0..\37\177"),
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        }
        $links = self::rows(
            'SELECT * FROM `remoteImages` WHERE `riRemoteServerID` = :s ORDER BY `riID`',
            [':s' => $serverID]
        );
        foreach ($links as $link) {
            if ($this->_puller->timeUp()) {
                return;
            }
            try {
                $this->_link($srv, $link, $listed[(int)$link['riRemoteImageID']] ?? null, $target);
            } catch (\Throwable $e) {
                // The message has no path of a storage pool, the log has it.
                $this->_message((int)$link['riID'], sprintf(_('Stopped: %s'), StoragePaths::shortText($e) ?? ImagePull::reasonText($e)));
                $this->_puller->line(
                    sprintf(
                        _('Image pull from %1$s: image %2$d stopped: %3$s'),
                        addcslashes($srv['name'], "\0..\37\177"),
                        (int)$link['riLocalImageID'],
                        addcslashes($e->getMessage(), "\0..\37\177")
                    )
                );
            }
        }
    }
    /**
     * Adds each offered image that has no link and was not handled (#3089).
     *
     * @param array  $row    The remoteServers row that the pass started with.
     * @param array  $srv    The server context.
     * @param array  $listed What _list() answered.
     * @param object $target The local master node.
     *
     * @return void
     */
    private function _pullAll(array $row, array $srv, array $listed, $target): void
    {
        $previous = self::$FOGUser;
        FOGPage::forgetAssociationMaps();
        try {
            // Also with nothing to add: the server card shows why the option
            // does not work.
            if (!$this->_whilePullAll($row, static function (): void {
            })) {
                return;
            }
            $links = array_column(
                self::rows('SELECT `riRemoteImageID` FROM `remoteImages` WHERE `riRemoteServerID` = :s', [':s' => $srv['id']]),
                'riRemoteImageID',
                'riRemoteImageID'
            );
            $reasons = array_column(
                self::rows(
                    'SELECT `rioRemoteImageID`, `rioReason` FROM `remoteImageOffers` WHERE `rioRemoteServerID` = :s',
                    [':s' => $srv['id']]
                ),
                'rioReason',
                'rioRemoteImageID'
            );
            $offered = array_filter(
                array_diff_key($listed, $links),
                static function (array $item) use ($reasons): bool {
                    return !empty($item['transferable']) && '' !== ($reasons[$item['id']] ?? null);
                }
            );
            // The images that never failed go first.
            foreach (array_diff_key($offered, $reasons) + $offered as $remoteID => $item) {
                if ($this->_puller->timeUp() || !$this->_addOffered($row, $srv, $remoteID, $item, $target)) {
                    return;
                }
            }
        } finally {
            self::$FOGUser = $previous;
            Authorization::resetCache();
            SiteScope::forgetCaches();
            FOGPage::forgetAssociationMaps();
        }
    }
    /**
     * Adds one offered image, or stores why it was not added.
     *
     * @param array  $row      The remoteServers row that the pass started with.
     * @param array  $srv      The server context.
     * @param int    $remoteID The image on the source.
     * @param array  $item     The source's row for it.
     * @param object $target   The local master node.
     *
     * @return bool false when the pass must add no more images
     */
    private function _addOffered(array $row, array $srv, int $remoteID, array $item, $target): bool
    {
        $remoteName = is_string($item['name'] ?? null) ? $item['name'] : '';
        // As the manual pick sends it.
        $name = trim($remoteName);
        try {
            // First what needs no request to the source.
            $root = ImagePull::rootOf($target);
            $path = RemoteImagePick::freePath($name, $root);
            RemoteImagePick::assertFree($row, $remoteID, $name, $path, $root);
            $result = $this->requestGrant($srv, $remoteID);
            [$fault, $text] = self::_grantFault($result);
            if (self::GRANT_TOKEN === $fault) {
                self::set('remoteServers', 'rsID', $srv['id'], ['rsLastError' => 'http_401']);
                return false;
            }
            if (self::GRANT_REFUSED === $fault) {
                $text .= ' ' . _('On the source, check that Allow remote pull is on for the image and that the user of the API token can see it. FOG tries again in the next pass.');
            } elseif (self::GRANT_FAILED === $fault) {
                $text = sprintf(
                    _('The grant request failed: %s. Check that the source works and that this server can reach it. FOG tries again in the next pass.'),
                    mb_substr($text, 0, 100)
                );
            }
            $definition = $result['grant']['image'] ?? [];
            if ('' === $fault && [] === $definition) {
                $text = self::_unusableGrant();
            }
            if ('' !== $text) {
                throw new \Exception($text);
            }
            $ids = RemoteImagePick::references($definition);
            return $this->_whilePullAll(
                $row,
                static function () use ($row, $remoteID, $remoteName, $name, $path, $definition, $ids): void {
                    // Somebody can pick it, or pick and unlink it, while the
                    // source answers.
                    if (RemoteImagePick::linked((int)$row['rsID'], $remoteID) || [] !== self::rows(
                        'SELECT 1 FROM `remoteImageOffers` WHERE `rioRemoteServerID` = :s '
                        . "AND `rioRemoteImageID` = :r AND `rioReason` = ''",
                        [':s' => (int)$row['rsID'], ':r' => $remoteID]
                    )) {
                        return;
                    }
                    $imageID = RemoteImagePick::create($row, $remoteID, $remoteName, $name, $path, 1, $definition, $ids);
                    if (!Audit::recordAside([
                        'type' => 'remote.image.pick',
                        'subjectType' => 'remoteserver',
                        'subjectID' => (int)$row['rsID'],
                        'subjectLabel' => (string)$row['rsName'],
                        'createdBy' => (string)self::$FOGUser->get('name'),
                        'authSource' => 'worker',
                        'permission' => 'image.create',
                        'outcome' => Audit::ALLOWED,
                        'text' => sprintf('Pull all images: picked %s as image %d', $name, $imageID)
                    ])) {
                        throw new \Exception(_('Add image failed!'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                    }
                }
            );
        } catch (DuplicateKey $e) {
            // Another request linked it at the same time.
            return true;
        } catch (\Throwable $e) {
            return $this->_keepReason($row, $remoteID, $name, $e);
        }
    }
    /**
     * Stores why an offered image was not added. An image that was handled
     * keeps its empty reason.
     *
     * @param array      $row      The remoteServers row that the pass started with.
     * @param int        $remoteID The image on the source.
     * @param string     $name     Its name there.
     * @param \Throwable $error    What stopped it.
     *
     * @return bool false when the pass must add no more images
     */
    private function _keepReason(array $row, int $remoteID, string $name, \Throwable $error): bool
    {
        $reason = trim($error->getMessage());
        $isNotSaved = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR === $error->getCode();
        // A database error, a failed save or a fault: the cause is for the log
        // (#3490).
        if ('' === $reason || $error instanceof \PDOException || !$error instanceof \Exception || $isNotSaved) {
            self::logFault('Remote image not added: ' . $error->getMessage());
            $cause = $error->getMessage();
            if ($isNotSaved) {
                // save() keeps the text of the database to itself.
                $cause .= ' ' . _('The database error is in faults-service.log.');
            }
            $this->_puller->line(
                sprintf(
                    _('Image %1$s of the remote server %2$s was not added: %3$s'),
                    addcslashes($name, "\0..\37\177"),
                    addcslashes((string)$row['rsName'], "\0..\37\177"),
                    addcslashes($cause, "\0..\37\177")
                )
            );
            // The name of the log is the one in the list of the Log Viewer.
            $reason = sprintf(
                _('Add image failed! The log "%s" in the Log Viewer has the cause. FOG tries again in the next pass.'),
                _('Sync Path Replicator')
            );
        }
        try {
            return $this->_whilePullAll($row, static function () use ($row, $remoteID, $reason): void {
                self::write(
                    'INSERT INTO `remoteImageOffers` (`rioRemoteServerID`, `rioRemoteImageID`, `rioReason`) '
                    . "VALUES (:s, :r, :reason) ON DUPLICATE KEY UPDATE `rioReason` = IF(`rioReason` = '', '', VALUES(`rioReason`))",
                    [':s' => (int)$row['rsID'], ':r' => $remoteID, ':reason' => self::storable($reason, 255)]
                );
            });
        } catch (\Throwable $e) {
            self::logFault('Remote image reason not stored: ' . $e->getMessage());
            return true;
        }
    }
    /**
     * Runs $work in one transaction, if the server still pulls all images as
     * it did when the pass started, for a user who still may (#3089).
     *
     * The row of the server is locked first. So a save on the page, a manual
     * pick and this pass run one after the other.
     *
     * @param array    $row  The remoteServers row that the pass started with.
     * @param callable $work The writes.
     *
     * @return bool whether $work ran
     */
    private function _whilePullAll(array $row, callable $work): bool
    {
        return self::$DB->retryTransaction(function () use ($row, $work): bool {
            $now = self::rows('SELECT * FROM `remoteServers` WHERE `rsID` = :id FOR UPDATE', [':id' => (int)$row['rsID']])[0] ?? [];
            if (1 !== (int)($now['rsPullAll'] ?? 0) || 1 !== (int)$now['rsEnabled']) {
                return false;
            }
            foreach (['rsURL', 'rsPin', 'rsTokenCipher', 'rsStorageGroupID', 'rsPullAllUser'] as $column) {
                if ((string)$now[$column] !== (string)$row[$column]) {
                    return false;
                }
            }
            $refusal = $this->_assumePullAllUser($now);
            // Apart from rsLastError, which each contact that works clears.
            $error = mb_substr((string)$refusal, 0, 255);
            if ($error !== (string)$now['rsPullAllError']) {
                self::set('remoteServers', 'rsID', (int)$now['rsID'], ['rsPullAllError' => $error]);
            }
            if (null !== $refusal) {
                return false;
            }
            $work();
            return true;
        });
    }
    /**
     * Acts as the user who turned "Pull all images" on, with the permissions
     * and sites that this user has now. The checks are those of the manual
     * pick. _pullAll() gives the old user back.
     *
     * @param array $server The remoteServers row.
     *
     * @throws \PDOException When the database ended the transaction.
     *
     * @return string|null why the user may not add images. It names no user.
     */
    private function _assumePullAllUser(array $server): ?string
    {
        $unreadable = _('No image is added: the permissions of the user who turned on "Pull all images" could not be read. The next pass tries again.');
        try {
            $user = new User((int)$server['rsPullAllUser']);
            if (!$user->isValid() || $user->isDisabled()) {
                return _('No image is added: the user who turned on "Pull all images" is disabled or no longer exists. Turn the option off and save. Then turn it on and save again.');
            }
            self::$FOGUser = $user;
            Authorization::resetCache();
            SiteScope::forgetCaches();
            $groupID = (int)$server['rsStorageGroupID'];
            $isAllowed = Authorization::can('remoteserver.edit')
                && Authorization::can('image.create')
                && Authorization::objectInScope('remoteserver', (int)$server['rsID']);
            $isSeen = $isAllowed && null === StoragePools::hiddenGroup([$groupID]) && null !== $this->master($groupID);
            if ($isSeen) {
                return null;
            }
            if (Authorization::permissionsUnreadable((int)$user->get('id')) || SiteScope::sitesUnreadable((int)$user->get('id'))) {
                return $unreadable;
            }
        } catch (\Throwable $e) {
            if (PDODB::askedToRestart($e)) {
                throw $e;
            }
            self::logFault('Pull all images: ' . $e->getMessage());
            return $unreadable;
        }
        return $isAllowed
            ? _('No image is added: the user who turned on "Pull all images" cannot use the storage group of this server. Give the user access to it. Or turn the option off, save, turn it on and save again.')
            : _('No image is added: the user who turned on "Pull all images" no longer has the permissions for it. Give them back. Or turn the option off, save, turn it on and save again.');
    }
    /**
     * Lists the images a source offers and records how the call went.
     *
     * @param array $srv The server context.
     *
     * @return array|null remote image id => the listed row; null when the
     *                    pass of this server ends here
     */
    private function _list(array $srv): ?array
    {
        $body = '';
        $answer = ImagePull::fetch(
            $srv['url'] . '/api/v1/imagetransfer' . self::ENGINES_QUERY,
            self::curlOptions((string)$srv['pin'], $srv['checked'], (string)$srv['token'], ['Accept: application/json']),
            function ($chunk, $status) use (&$body) {
                if (200 !== $status || strlen($body) + strlen($chunk) > self::LIST_MAX) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $status = (int)($answer['status'] ?? 0);
        $errno = (int)($answer['errno'] ?? 0);
        $error = mb_substr((string)($answer['error'] ?? ''), 0, 255);
        $now = self::storageNow();
        if (self::CURLE_PIN === $errno) {
            // The source's key is not the confirmed one. Keep the new pin for
            // an admin to compare and accept; pull nothing.
            $pending = $this->remotePin($srv['url']);
            self::set(
                'remoteServers',
                'rsID',
                $srv['id'],
                ['rsLastError' => 'pin_mismatch'] + (FosTlsPin::isPin($pending) ? ['rsPendingPin' => $pending] : [])
            );
            $this->_messageAll($srv['id'], _('The key of the source server changed. Confirm the new pin on the Remote FOG Servers page.'));
            return null;
        }
        if (in_array($errno, [self::CURLE_RESOLVE, self::CURLE_CONNECT, self::CURLE_TIMEOUT], true)) {
            self::write(
                'UPDATE `remoteServers` SET `rsLastError` = :e, '
                . '`rsUnreachableSince` = COALESCE(`rsUnreachableSince`, :now) WHERE `rsID` = :id',
                [':e' => $error, ':now' => $now, ':id' => $srv['id']]
            );
            return null;
        }
        if (401 === $status || 403 === $status) {
            // It answered, so it is not unreachable (#3451).
            self::set(
                'remoteServers',
                'rsID',
                $srv['id'],
                ['rsUnreachableSince' => null, 'rsLastError' => 'http_' . $status]
            );
            $this->_messageAll(
                $srv['id'],
                sprintf(_('The source server refused the API token (HTTP %d).'), $status)
            );
            return null;
        }
        $doc = 200 === $status && '' === $error ? json_decode($body, true) : null;
        if (!is_array($doc) || !is_array($doc['data'] ?? null)) {
            self::set(
                'remoteServers',
                'rsID',
                $srv['id'],
                // The handler above stops the body of any other status, so
                // curl's error says nothing there: name the status.
                ['rsLastError' => $status > 0 && ('' === $error || 200 !== $status)
                    ? 'http_' . $status
                    : ('' !== $error ? $error : 'no_answer')]
                + ($status > 0 ? ['rsUnreachableSince' => null] : [])
            );
            return null;
        }
        self::recordContact((int)$srv['id']);
        $listed = [];
        foreach ($doc['data'] as $item) {
            if (is_array($item) && self::isStorableID($item['id'] ?? null)) {
                $listed[$item['id']] = $item;
            }
        }
        return $listed;
    }
    /**
     * Decides and runs one linked image.
     *
     * @param array      $srv    The server context.
     * @param array      $link   The remoteImages row.
     * @param array|null $listed The source's row for the image; null when the
     *                           source does not list it.
     * @param object     $target The local master node.
     *
     * @return void
     */
    private function _link(array $srv, array $link, ?array $listed, $target): void
    {
        $linkID = (int)$link['riID'];
        $state = (string)$link['riState'];
        $localID = (int)$link['riLocalImageID'];
        if (null === $listed) {
            // A half-moved image stays disabled and moving: its folder holds
            // files of two generations.
            if (RemoteImage::STATE_MOVING === $state) {
                $this->_message($linkID, _('The source no longer lists this image. The image stays disabled until a pull finishes.'));
            } elseif (RemoteImage::STATE_GONE !== $state) {
                self::set(
                    'remoteImages',
                    'riID',
                    $linkID,
                    ['riState' => RemoteImage::STATE_GONE, 'riMessage' => _('The source no longer lists this image.')]
                );
            }
            return;
        }
        $generation = (int)($listed['generation'] ?? 0);
        $resume = in_array($state, [RemoteImage::STATE_PULLING, RemoteImage::STATE_MOVING], true);
        // An auto link that failed at this listed generation waits for the
        // source to change; Pull now (riPullRequested) still runs it.
        $failedHere = RemoteImage::STATE_FAILED === $state
            && null !== $link['riPullGeneration']
            && $generation === (int)$link['riPullGeneration'];
        $auto = 1 === (int)$link['riAuto']
            && !$failedHere
            && (null === $link['riRemoteGeneration'] || $generation !== (int)$link['riRemoteGeneration']);
        // An idle auto link can fill in a missing capture time from the list.
        if (!$resume && 1 !== (int)$link['riPullRequested'] && !$auto) {
            if (RemoteImage::STATE_IDLE === $state && 1 === (int)$link['riAuto']
                && null !== $link['riLastSuccess'] && null !== $link['riRemoteGeneration']
                && ($listed['generation'] ?? null) === (int)$link['riRemoteGeneration']
                && true === ($listed['transferable'] ?? null)
            ) {
                $createdTime = self::captureTime($listed['createdTime'] ?? null);
                if (null !== $createdTime) {
                    $this->_backfillCaptureTime($link, $createdTime);
                }
            }
            return;
        }
        if (empty($listed['transferable'])) {
            $this->_message($linkID, _('The source has no verified copy of this image now.'));
            return;
        }
        // A pull that waited can resume after a local capture.
        if (RemoteImage::STATE_MOVING !== $state) {
            $localGeneration = self::imageGeneration($localID);
            $reason = self::conflict($link, $localGeneration, $this->localManifest($localID, $localGeneration));
            if (null !== $reason) {
                self::set('remoteImages', 'riID', $linkID, ['riState' => RemoteImage::STATE_CONFLICT, 'riMessage' => $reason]);
                return;
            }
            // Files in the folder stopped the first pull. It waits for Accept
            // and does not ask the source for a grant at each pass (#3647).
            // The reason is written again: a source error can replace it.
            if (RemoteImage::STATE_CONFLICT === $state && !self::mayReplace($link)) {
                $this->_message($linkID, self::occupiedReason());
                return;
            }
        }
        $result = $this->requestGrant($srv, (int)$link['riRemoteImageID']);
        [$fault, $text] = self::_grantFault($result);
        if (self::GRANT_REFUSED === $fault) {
            // Gone from the source's side; a half-moved image keeps its state.
            if (RemoteImage::STATE_MOVING === $state) {
                $this->_message(
                    $linkID,
                    sprintf(_('The source refused a grant (HTTP %d). The image stays disabled until a pull finishes.'), $result['status'])
                );
            } else {
                self::set(
                    'remoteImages',
                    'riID',
                    $linkID,
                    ['riState' => RemoteImage::STATE_GONE, 'riMessage' => $text]
                );
            }
            return;
        }
        if ('' !== $fault) {
            if (self::GRANT_TOKEN === $fault) {
                self::set('remoteServers', 'rsID', $srv['id'], ['rsLastError' => 'http_401']);
            }
            $this->_message(
                $linkID,
                self::GRANT_FAILED === $fault ? sprintf(_('Paused: the grant request failed: %s'), $text) : $text
            );
            return;
        }
        $grant = $result['grant'];
        $local = self::rows('SELECT `imageEngine` FROM `images` WHERE `imageID` = :id', [':id' => $localID]);
        $refusal = self::imageRefusal($grant['image'], isset($local[0]) ? (string)$local[0]['imageEngine'] : null);
        if (null !== $refusal) {
            // No file moves, so the local copy stays as it is (#3577). The
            // link fails as ImagePullRemoteSource::failed() records it: an
            // auto link waits for a new generation. A half-moved image keeps
            // its state.
            if (RemoteImage::STATE_MOVING === $state) {
                $this->_message($linkID, $refusal);
            } else {
                self::set(
                    'remoteImages',
                    'riID',
                    $linkID,
                    [
                        'riState' => RemoteImage::STATE_FAILED,
                        'riPullGeneration' => $grant['generation'],
                        'riPullRequested' => 0,
                        'riLastAttempt' => self::storageNow(),
                        'riMessage' => $refusal
                    ]
                );
            }
            return;
        }
        // The state before the pull. A half-moved image stays moving.
        self::write(
            'UPDATE `remoteImages` SET `riState` = IF(`riState` = :moving, :moving2, :pulling), '
            . '`riPullGeneration` = :g, `riLastAttempt` = :now, `riMessage` = \'\' WHERE `riID` = :id',
            [
                ':moving' => RemoteImage::STATE_MOVING,
                ':moving2' => RemoteImage::STATE_MOVING,
                ':pulling' => RemoteImage::STATE_PULLING,
                ':g' => $grant['generation'],
                ':now' => self::storageNow(),
                ':id' => $linkID
            ]
        );
        $link['riState'] = RemoteImage::STATE_MOVING === $state ? RemoteImage::STATE_MOVING : RemoteImage::STATE_PULLING;
        $source = $this->source($srv, $link, $grant, $target);
        try {
            $this->_puller->pullImage($target, $source, $localID);
        } finally {
            $source->release();
        }
    }
    /**
     * Fills a missing capture time for the copy left by the last pull.
     *
     * @param array  $link        The completed remote link.
     * @param string $createdTime The validated source capture time.
     *
     * @return void
     */
    private function _backfillCaptureTime(array $link, string $createdTime): void
    {
        $imageID = (int)$link['riLocalImageID'];
        $generation = (int)$link['riLocalGeneration'];
        $missing = self::noDateSql('`images`.`imageDateTime`');
        if ([] === self::rows(
            'SELECT `imageID` FROM `images` WHERE `imageID` = :id AND `imageGeneration` = :g AND ' . $missing,
            [':id' => $imageID, ':g' => $generation]
        ) || null !== self::conflict($link, $generation, $this->localManifest($imageID, $generation))) {
            return;
        }
        // A capture, link change, or metadata edit can happen during the pass.
        self::write(
            'UPDATE `images` JOIN `remoteImages` ON `riLocalImageID` = `imageID` '
            . 'JOIN `remoteServers` ON `rsID` = `riRemoteServerID` '
            . 'SET `imageDateTime` = :created WHERE `imageID` = :image AND `riID` = :link '
            . 'AND `rsEnabled` = 1 AND `rsID` = :server AND `riRemoteImageID` = :source '
            . 'AND `riState` = :idle AND `riAuto` = 1 AND `riPullRequested` = 0 AND `riLastSuccess` IS NOT NULL '
            . 'AND `riRemoteGeneration` = :remote AND `riLocalGeneration` = :local '
            . 'AND `imageGeneration` = `riLocalGeneration` AND `riManifestSha256` = :manifest AND ' . $missing,
            [
                ':created' => $createdTime,
                ':image' => $imageID,
                ':link' => (int)$link['riID'],
                ':server' => (int)$link['riRemoteServerID'],
                ':source' => (int)$link['riRemoteImageID'],
                ':idle' => RemoteImage::STATE_IDLE,
                ':remote' => (int)$link['riRemoteGeneration'],
                ':local' => $generation,
                ':manifest' => (string)$link['riManifestSha256']
            ]
        );
    }
    /**
     * The generation of a local image.
     *
     * @param int $imageID The image.
     *
     * @return int
     */
    public static function imageGeneration(int $imageID): int
    {
        $rows = self::rows(
            'SELECT `imageGeneration` FROM `images` WHERE `imageID` = :id',
            [':id' => $imageID]
        );
        return isset($rows[0]) ? (int)$rows[0]['imageGeneration'] : 0;
    }
    /**
     * Sets the message of one linked image.
     *
     * @param int    $linkID  The remoteImages row.
     * @param string $message The message.
     *
     * @return void
     */
    private function _message(int $linkID, string $message): void
    {
        self::set('remoteImages', 'riID', $linkID, ['riMessage' => mb_substr($message, 0, 1000)]);
    }
    /**
     * Sets the message of every linked image of a server.
     *
     * @param int    $serverID The server.
     * @param string $message  The message.
     *
     * @return void
     */
    private function _messageAll(int $serverID, string $message): void
    {
        self::write(
            'UPDATE `remoteImages` SET `riMessage` = :m WHERE `riRemoteServerID` = :s',
            [':m' => mb_substr($message, 0, 1000), ':s' => $serverID]
        );
    }
}
