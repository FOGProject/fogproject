<?php
/**
 * The site node that serves the FOS kernel and init to a client (#2892
 * phase 2).
 *
 * PHP version 7.4+
 *
 * @category SiteBootFiles
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Managers\NetworkScopeManager;
use FOG\Service\AgentReleaseSync;

/**
 * Picks a site storage node for the boot files of one client.
 *
 * A scope with its Boot files switch on may send its clients to a site node
 * for the FOS kernel and init. A node qualifies for a file only when the
 * master has proved the node serves the master's own bytes:
 *  - a bootFileNodes row for (node, file) holds the SHA-256 the node served,
 *    and it equals the master's current bootFile checksum;
 *  - the row holds the flag for the scheme of the boot (bfnHttp or
 *    bfnHttps);
 *  - the master checked it within three sync periods, by the database clock
 *    (window()).
 *
 * An https boot also needs a node that serves HTTPS with a recorded TLS pin,
 * and a row whose bfnTlsPin is that same pin: the master proved the bytes
 * over the key the node has now, not over an earlier one.
 * A boot is never moved from http to https (the iPXE binary may not embed
 * the CA) and never from https to http. A node recorded by name is never
 * offered: only an address literal can carry a pin and a certificate address.
 *
 * Every failure answers null, and the caller keeps today's relative URLs on
 * the master. Pure rules with seams, so a test drives the real code.
 */
final class SiteBootFiles extends FOGBase
{
    /**
     * Whether an https boot may use a node at an IPv6 address. Off until a
     * rig proves iPXE accepts a bracketed IPv6 host with an IP SAN.
     */
    const HTTPS_V6 = false;
    /**
     * A boot file name that is safe in a URL: one path segment, no
     * traversal, no characters a URL treats specially.
     */
    const NAME = '#^[A-Za-z0-9][A-Za-z0-9._+-]{0,190}$#D';
    /**
     * A node web root: slash-separated segments of safe characters.
     */
    const WEBROOT = '#^[A-Za-z0-9._~-]+(/[A-Za-z0-9._~-]+)*$#D';
    /**
     * Fresh when the master's check is no older than this many sync periods.
     */
    const WINDOW_PERIODS = 3;

    /**
     * Whether a file name may be mirrored, probed or served from a node: one
     * path segment of plain characters, which cannot climb out of the boot
     * directory.
     *
     * @param mixed $name the file name
     *
     * @return bool
     */
    public static function validName($name): bool
    {
        return is_string($name)
            && 1 === preg_match(self::NAME, $name)
            && false === strpos($name, '..');
    }

    /**
     * Logs the node a boot was sent to: one line per boot, the same text from
     * the iPXE and the U-Boot menu.
     *
     * @param array  $pick pick() output: nodeID and base
     * @param string $ip   the client address
     *
     * @return void
     */
    public static function logPick(array $pick, string $ip): void
    {
        error_log(
            sprintf(
                'FOG site boot files: node %d serves %s over %s',
                $pick['nodeID'],
                $ip,
                0 === strpos((string)$pick['base'], 'https') ? 'https' : 'http'
            )
        );
    }

    /**
     * Seconds a check of the master stays fresh: WINDOW_PERIODS sync periods.
     *
     * @return int
     */
    public static function window(): int
    {
        return self::WINDOW_PERIODS * max(
            1,
            (int)(FOGBase::getSetting(AgentReleaseSync::$sleeptime)
                ?: AgentReleaseSync::SLEEP_DEFAULT)
        );
    }

    /**
     * The node that serves the boot files of a client, if any.
     *
     * Seams ($io): `scope` fn(string $ip): ?array the scope row with a
     * `bootFiles` key, `siteNodes` fn(string $ip): StorageNode[] by id,
     * `held` fn(int[] $nodeIDs, string[] $names): array of rows with
     * node, name, sha (what the node served), master (the master's
     * checksum), http, https, pin (the TLS pin the https check passed
     * with), age (seconds since the master's check, by the database clock,
     * null when never), `window` fn(): int seconds,
     * `isLocal` fn(string $host): bool, `load` fn(StorageNode $n): float,
     * `masterStatOk` fn(string[] $names): bool, `log` fn(string $line).
     *
     * @param string   $ip     the client address (REMOTE_ADDR)
     * @param string   $scheme http or https, the scheme of this boot
     * @param string[] $files  the files to serve, as paths or names
     * @param array    $io     seams that replace the defaults; `scope` and
     *                         `siteNodes` are also called with the host
     *                         as a second argument
     * @param Host|null $Host  the host when known: the scope it is pinned to
     *                         decides the Boot files switch and the nodes,
     *                         in place of its address (#2959)
     *
     * @return array|null nodeID and base (the URL prefix that ends in
     *                    service/ipxe/), or null to stay on the master
     */
    public static function pick(
        string $ip,
        string $scheme,
        array $files,
        array $io = [],
        ?Host $Host = null
    ): ?array {
        $io += self::_io();
        try {
            if (('http' !== $scheme && 'https' !== $scheme) || '' === trim($ip)) {
                return null;
            }
            $names = [];
            foreach ($files as $file) {
                $name = basename(trim((string)$file));
                if (!self::validName($name)) {
                    return null;
                }
                $names[$name] = $name;
            }
            $names = array_values($names);
            if ([] === $names) {
                return null;
            }
            $family = self::_family($ip);
            if (null === $family) {
                return null;
            }
            $scope = $io['scope']($ip, $Host);
            if (!is_array($scope) || 1 !== (int)($scope['bootFiles'] ?? 0)) {
                return null;
            }
            $nodes = (array)$io['siteNodes']($ip, $Host);
            ksort($nodes);
            $candidates = [];
            $pins = [];
            foreach ($nodes as $id => $Node) {
                $host = trim((string)$Node->get('ip'));
                if (!self::_usable(self::_info($Node), $host, $family, $scheme)
                    || $io['isLocal']($host)
                    || null === self::nodeBase($scheme, $host, (string)$Node->get('webroot'))
                ) {
                    continue;
                }
                $candidates[(int)$id] = $Node;
                $pins[(int)$id] = self::normalizePin($Node->get('tlsPin'));
            }
            if ([] === $candidates) {
                return null;
            }
            // The master's own files must still be the ones its checksums
            // describe, or a Kernel Update is in flight.
            if (!$io['masterStatOk']($names)) {
                return null;
            }
            $window = (int)$io['window']();
            $rows = (array)$io['held'](array_keys($candidates), $names);
            $ready = self::_ready($rows, $names, $scheme, $window, $pins);
            $best = null;
            $bestLoad = 0.0;
            foreach ($candidates as $id => $Node) {
                if (empty($ready[$id])) {
                    continue;
                }
                $load = (float)$io['load']($Node);
                // Ids ascend, so a strict comparison keeps the lowest id on
                // a tie.
                if (null === $best || $load < $bestLoad) {
                    $best = $id;
                    $bestLoad = $load;
                }
            }
            if (null === $best) {
                return null;
            }
            $base = self::nodeBase(
                $scheme,
                trim((string)$candidates[$best]->get('ip')),
                (string)$candidates[$best]->get('webroot')
            );
            return null === $base ? null : ['nodeID' => $best, 'base' => $base];
        } catch (\Throwable $e) {
            // An answer that cannot be built sends no node: the client uses
            // the master, as it always did.
            $io['log']('SiteBootFiles: no site node, ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Whether a node can serve an https boot, apart from its files.
     *
     * The same test pick() applies to an https boot, minus the proof that
     * the node holds the master's bytes. The Location plugin asks it before
     * it points an https boot at a node.
     *
     * @param StorageNode $node the node record
     *
     * @return bool
     */
    public static function httpsEligible($node): bool
    {
        try {
            $host = trim((string)$node->get('ip'));
            $family = self::_family($host);
            return null !== $family
                && self::_usable(self::_info($node), $host, $family, 'https');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The nodes pick() would accept for at least one scheme.
     *
     * The Boot files column of the scope list reads this, so its count is the
     * selector's rule and not a second one: the same held-rows query, the
     * same window, the same freshness, checksum and pin rules (_ready()),
     * and the same node tests (_usable(), nodeBase(), isLocal, the master's
     * files still matching their checksums). The client's family is the
     * node's own, so a node is judged for the clients it could serve.
     *
     * Seams ($io): `nodes` fn(int[] $ids): array of rows with id, ip,
     * webroot, enabled, serveHttps, tlsPin; `held`, `window`, `isLocal` and
     * `masterStatOk` as for pick().
     *
     * @param int[]    $nodeIDs the nodes to judge
     * @param string[] $files   the files a boot needs, as names
     * @param array    $io      seams that replace the defaults
     *
     * @return int[]|null the ready node ids, ascending. null when a read
     *                    failed or a table is missing: that is not "none"
     */
    public static function readyNodeIDs(array $nodeIDs, array $files, array $io = []): ?array
    {
        $io += [
            'nodes' => function (array $ids): array {
                return self::nodeRows($ids);
            },
            'held' => function (array $ids, array $names): array {
                return self::_heldRows($ids, $names);
            },
            'window' => function (): int {
                return self::window();
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'masterStatOk' => function (array $names): bool {
                return self::_masterStatOk($names);
            },
        ];
        try {
            $names = [];
            foreach ($files as $file) {
                $name = basename(trim((string)$file));
                if (!self::validName($name)) {
                    return [];
                }
                $names[$name] = $name;
            }
            $names = array_values($names);
            $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
            if ([] === $names || [] === $nodeIDs) {
                return [];
            }
            $candidates = ['http' => [], 'https' => []];
            $pins = [];
            foreach ((array)$io['nodes']($nodeIDs) as $row) {
                $id = (int)$row['id'];
                $host = trim((string)$row['ip']);
                $family = self::_literalFamily($host);
                if (null === $family || $io['isLocal']($host)) {
                    continue;
                }
                $info = [
                    'enabled' => (int)$row['enabled'],
                    'serveHttps' => (int)$row['serveHttps'],
                    'tlsPin' => self::normalizePin($row['tlsPin']),
                ];
                $pins[$id] = $info['tlsPin'];
                foreach (['http', 'https'] as $scheme) {
                    if (self::_usable($info, $host, $family, $scheme)
                        && null !== self::nodeBase($scheme, $host, (string)$row['webroot'])
                    ) {
                        $candidates[$scheme][$id] = true;
                    }
                }
            }
            if ([] === $candidates['http'] && [] === $candidates['https']) {
                return [];
            }
            if (!$io['masterStatOk']($names)) {
                return [];
            }
            $window = (int)$io['window']();
            $rows = (array)$io['held']($nodeIDs, $names);
            $ready = [];
            foreach (['http', 'https'] as $scheme) {
                foreach (self::_ready($rows, $names, $scheme, $window, $pins) as $id => $ok) {
                    if ($ok && isset($candidates[$scheme][$id])) {
                        $ready[(int)$id] = true;
                    }
                }
            }
            $ids = array_keys($ready);
            sort($ids);
            return $ids;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether this boot arrived over https.
     *
     * The scheme of the request counts, and so does an X-Forwarded-Proto
     * header that names https, and so does an RFC 7239 Forwarded header with
     * a proto=https parameter in any element. The headers can only make the
     * rule stricter: a spoofed one over http leaves the boot on the master or
     * on a node that passes the https rule.
     *
     * Seams ($io): `proto` fn(): string, `forwarded` fn(): string (the
     * X-Forwarded-Proto value), `forwardedHeader` fn(): string (the
     * Forwarded value).
     *
     * @param array $io seams that replace the defaults
     *
     * @return bool
     */
    public static function isHttpsBoot(array $io = []): bool
    {
        $io += [
            'proto' => function (): string {
                return (string)FOGBase::$httpproto;
            },
            'forwarded' => function (): string {
                return (string)filter_input(INPUT_SERVER, 'HTTP_X_FORWARDED_PROTO');
            },
            'forwardedHeader' => function (): string {
                return (string)filter_input(INPUT_SERVER, 'HTTP_FORWARDED');
            },
        ];
        if ('https' === strtolower(trim((string)$io['proto']()))) {
            return true;
        }
        foreach (explode(',', (string)$io['forwarded']()) as $token) {
            if ('https' === strtolower(trim($token))) {
                return true;
            }
        }
        // RFC 7239: elements split by a comma, parameters by a semicolon,
        // and the value may be a quoted string. Anything else is no proof.
        foreach (explode(',', (string)$io['forwardedHeader']()) as $element) {
            foreach (explode(';', $element) as $pair) {
                $kv = explode('=', $pair, 2);
                if (2 === count($kv)
                    && 'proto' === strtolower(trim($kv[0]))
                    && 'https' === strtolower(trim(trim($kv[1]), '"'))
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The default seams.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            'scope' => function (string $ip, ?Host $Host = null): ?array {
                $rows = (new NetworkScopeManager())->all();
                // NetworkScopeManager::_shape() always supplies bootFiles.
                return null !== $Host && $Host->isValid()
                    ? NetworkScopes::scopeForHost($Host, $ip, $rows)
                    : NetworkScopes::scopeForAddress($ip, $rows);
            },
            'siteNodes' => function (string $ip, ?Host $Host = null): array {
                return null !== $Host && $Host->isValid()
                    ? NetworkScopes::siteNodesForHost($Host, $ip)
                    : NetworkScopes::siteNodesFor($ip);
            },
            'held' => function (array $nodeIDs, array $names): array {
                return self::_heldRows($nodeIDs, $names);
            },
            'window' => function (): int {
                return self::window();
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'load' => function ($Node): float {
                return (float)$Node->getClientLoad();
            },
            'masterStatOk' => function (array $names): bool {
                return self::_masterStatOk($names);
            },
            'log' => function (string $line): void {
                error_log($line);
            },
        ];
    }

    /**
     * The fields of a node record that decide whether it may serve.
     *
     * @param object $Node the node
     *
     * @return array enabled, serveHttps, tlsPin
     */
    private static function _info($Node): array
    {
        return [
            'enabled' => (int)$Node->get('isEnabled'),
            'serveHttps' => (int)$Node->get('serveHttps'),
            'tlsPin' => self::normalizePin($Node->get('tlsPin')),
        ];
    }

    /**
     * Whether a node may serve this scheme and client family.
     *
     * @param array  $info   _info() of the node
     * @param string $host   the trimmed node address
     * @param int    $family 4 or 6, the family of the client
     * @param string $scheme http or https
     *
     * @return bool
     */
    private static function _usable(array $info, string $host, int $family, string $scheme): bool
    {
        if (1 !== (int)$info['enabled']) {
            return false;
        }
        // An address literal only: a name or a bracketed form is refused.
        $nodeFamily = self::_literalFamily($host);
        if (null === $nodeFamily || $nodeFamily !== $family) {
            return false;
        }
        if ('https' !== $scheme) {
            return true;
        }
        // IPv6 is allowed per family: HTTPS_V6 gates the 6 entry.
        $httpsFamilies = [4 => true, 6 => self::HTTPS_V6];
        return $httpsFamilies[$nodeFamily]
            && 1 === (int)$info['serveHttps']
            && FosTlsPin::isPin((string)$info['tlsPin']);
    }

    /**
     * The family of a client address, with an IPv4-mapped address as IPv4.
     *
     * @param string $ip the address
     *
     * @return int|null 4, 6, or null for text that is no address
     */
    private static function _family(string $ip): ?int
    {
        $bin = NetworkScopes::addressBinary(trim($ip));
        if (null === $bin) {
            return null;
        }
        return 4 === strlen($bin) ? 4 : (16 === strlen($bin) ? 6 : null);
    }

    /**
     * The family of a node address, which must be a literal.
     *
     * @param string $host the node address
     *
     * @return int|null 4, 6, or null for a name, a bracketed form or a zone
     */
    private static function _literalFamily(string $host): ?int
    {
        if (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return 4;
        }
        if (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return 6;
        }
        return null;
    }

    /**
     * The URL prefix of the boot files on a node.
     *
     * The one builder: the selector hands this prefix to the client, and the
     * master's probe fetches under it, so the probe proves the URL a client
     * fetches. An empty node web root means none: the files are at the root
     * of the node's web server. A web root with a dot segment or an odd
     * character is refused, so the prefix cannot leave service/ipxe.
     *
     * @param string $scheme  http or https
     * @param string $host    the node address literal
     * @param string $webroot the node's web root
     *
     * @return string|null the prefix ending in service/ipxe/, or null
     */
    public static function nodeBase(string $scheme, string $host, string $webroot): ?string
    {
        $webroot = trim($webroot, '/');
        if ('' !== $webroot) {
            if (1 !== preg_match(self::WEBROOT, $webroot)) {
                return null;
            }
            foreach (explode('/', $webroot) as $segment) {
                if ('.' === $segment || '..' === $segment) {
                    return null;
                }
            }
            $webroot .= '/';
        }
        return sprintf(
            '%s://%s/%sservice/ipxe/',
            $scheme,
            FOGBase::urlHost($host),
            $webroot
        );
    }

    /**
     * Which nodes hold every wanted file, proved and fresh.
     *
     * @param array  $rows   held() rows
     * @param array  $names  the file names
     * @param string $scheme http or https
     * @param int    $window seconds a check stays fresh, inclusive
     * @param array  $pins   node id => the node's live tlsPin. An https row
     *                       counts only when it holds this pin: the proof
     *                       was made over the key the node has now.
     *
     * @return array node id => true
     */
    private static function _ready(
        array $rows,
        array $names,
        string $scheme,
        int $window,
        array $pins
    ): array {
        $flag = 'https' === $scheme ? 'https' : 'http';
        $good = [];
        foreach ($rows as $row) {
            $sha = strtolower((string)($row['sha'] ?? ''));
            $master = strtolower((string)($row['master'] ?? ''));
            $age = $row['age'] ?? null;
            if ('' === $master
                || $sha !== $master
                || 1 !== (int)($row[$flag] ?? 0)
                || null === $age
                || !is_numeric($age)
                || (int)$age < 0
                || (int)$age > $window
            ) {
                continue;
            }
            if ('https' === $scheme) {
                $live = (string)($pins[(int)$row['node']] ?? '');
                if (!FosTlsPin::isPin($live)
                    || (string)($row['pin'] ?? '') !== $live
                ) {
                    continue;
                }
            }
            $good[(int)$row['node']][(string)$row['name']] = true;
        }
        $ready = [];
        foreach ($good as $node => $have) {
            $ready[$node] = [] === array_diff($names, array_keys($have));
        }
        return $ready;
    }

    /**
     * The fields of some node records that decide whether they may serve.
     *
     * One query, no node item: a node item opens an ssh connection.
     *
     * @param int[] $nodeIDs the node ids
     *
     * @throws \RuntimeException when the read failed
     *
     * @return array rows: id, ip, webroot, enabled, serveHttps, tlsPin
     */
    public static function nodeRows(array $nodeIDs): array
    {
        $params = [];
        $marks = self::_inList(':n', $nodeIDs, $params, true);
        if ([] === $marks) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `ngmID` AS `id`, `ngmHostname` AS `ip`, '
            . '`ngmWebroot` AS `webroot`, `ngmIsEnabled` AS `enabled`, '
            . '`ngmServeHttps` AS `serveHttps`, `ngmTlsPin` AS `tlsPin` '
            . 'FROM `nfsGroupMembers` WHERE `ngmID` IN (' . implode(',', $marks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database read failed'));
        }
        // The pin and the address leave here trimmed, so the probe stores
        // and the selector compares the same text.
        foreach ($rows as &$row) {
            $row['ip'] = trim((string)$row['ip']);
            $row['tlsPin'] = self::normalizePin($row['tlsPin']);
        }
        unset($row);
        return $rows;
    }
    /**
     * The one normalization of a stored TLS pin: surrounding whitespace is
     * not part of it. The probe stores this value and the selector compares
     * it, so a pin saved with a stray space cannot pass one and fail the
     * other.
     *
     * @param mixed $pin the stored pin
     *
     * @return string
     */
    public static function normalizePin($pin): string
    {
        return trim((string)$pin);
    }
    /**
     * The placeholders of an IN list, with their values added to $params.
     *
     * @param string $prefix the placeholder prefix, such as ':n'
     * @param array  $values the values
     * @param array  $params the named values, added to
     * @param bool   $int    cast each value to an int, else to a string
     *
     * @return string[] the placeholders
     */
    private static function _inList(string $prefix, array $values, array &$params, bool $int): array
    {
        $marks = [];
        foreach (array_values($values) as $i => $value) {
            $marks[] = $prefix . $i;
            $params[$prefix . $i] = $int ? (int)$value : (string)$value;
        }
        return $marks;
    }

    /**
     * The bootFileNodes rows of some nodes and files, with the master's
     * checksum and the age of the check by the database clock.
     *
     * @param int[]    $nodeIDs the node ids
     * @param string[] $names   the file names
     *
     * @throws \RuntimeException when the read failed
     *
     * @return array
     */
    private static function _heldRows(array $nodeIDs, array $names): array
    {
        $params = [];
        $nodeMarks = self::_inList(':n', $nodeIDs, $params, true);
        $nameMarks = self::_inList(':f', $names, $params, false);
        if ([] === $nodeMarks || [] === $nameMarks) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT n.`bfnNodeID` AS `node`, n.`bfnName` AS `name`, '
            . 'n.`bfnSHA256` AS `sha`, f.`bfChecksum` AS `master`, '
            . 'n.`bfnHttp` AS `http`, n.`bfnHttps` AS `https`, '
            . 'n.`bfnTlsPin` AS `pin`, '
            . 'TIMESTAMPDIFF(SECOND, n.`bfnCheckedAt`, UTC_TIMESTAMP()) AS `age` '
            . 'FROM `bootFileNodes` n JOIN `bootFile` f ON f.`bfName` = n.`bfnName` '
            . 'WHERE n.`bfnNodeID` IN (' . implode(',', $nodeMarks) . ') '
            . 'AND n.`bfnName` IN (' . implode(',', $nameMarks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database read failed'));
        }
        return $rows;
    }

    /**
     * Whether the master's files still match its bootFile rows.
     *
     * A Kernel Update replaces a file before the master rehashes it. Until
     * then the stored checksum describes the old bytes, and a node that
     * matches it holds the old kernel.
     *
     * @param string[] $names the file names
     *
     * @throws \RuntimeException when the read failed
     *
     * @return bool
     */
    private static function _masterStatOk(array $names): bool
    {
        $dir = trim((string)FOGBase::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        if ('' === $dir || [] === $names) {
            return false;
        }
        $params = [];
        $marks = self::_inList(':f', $names, $params, false);
        $rows = self::$DB->query(
            'SELECT `bfName`, `bfSize`, '
            . "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', `bfMtime`) AS `mtime` "
            . 'FROM `bootFile` WHERE `bfName` IN (' . implode(',', $marks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !empty(self::$DB->error)) {
            throw new \RuntimeException(_('A database read failed'));
        }
        $stored = [];
        foreach ($rows as $row) {
            $stored[(string)$row['bfName']] = $row;
        }
        foreach ($names as $name) {
            $stat = @stat($dir . DIRECTORY_SEPARATOR . $name);
            if (false === $stat
                || !isset($stored[$name])
                || (int)$stored[$name]['bfSize'] !== (int)$stat['size']
                || null === $stored[$name]['mtime']
                || (int)$stored[$name]['mtime'] !== (int)$stat['mtime']
            ) {
                return false;
            }
        }
        return true;
    }
}
