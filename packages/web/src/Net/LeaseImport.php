<?php
/**
 * Validates the leases that an external DHCP server pushes to FOG.
 *
 * PHP version 7.4+
 *
 * @category LeaseImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates the body of POST /network/leases/import.
 *
 * A script on an external DHCP server (Windows Server DHCP, for example)
 * sends its leases to FOG. FOG never connects to that server. The route reads
 * the body with readBody(), which refuses a body over MAX_BODY before anyone
 * decodes it, then checks the source name with sourceProblem() and each lease
 * with lease(). The route stores the result with
 * NetworkLeaseManager::replaceImported().
 *
 * EVERY FIELD IS HOSTILE INPUT, as it is for LeaseParser. A hostname keeps
 * printable ASCII only, for the same reason: the column holds three-byte
 * UTF-8, and one bad row would fail the INSERT of every lease after it.
 *
 * @category LeaseImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LeaseImport
{
    /**
     * The most bytes of body the route accepts: 8 MiB, twice the size of
     * 20,000 leases at about 200 bytes each.
     *
     * @var int
     */
    const MAX_BODY = 8388608;
    /**
     * The most leases one request carries.
     *
     * @var int
     */
    const MAX_LEASES = 20000;
    /**
     * The longest source name.
     *
     * @var int
     */
    const MAX_SOURCE = 64;
    /**
     * Reads the request body, and no more than the limit allows.
     *
     * Reads at most MAX_BODY + 1 bytes and does not trust Content-Length, so a
     * body of any size costs at most that much memory.
     *
     * @param string $stream what to read; only a test passes it
     *
     * @return string|null the body, or null when it is over MAX_BODY
     */
    public static function readBody(string $stream = 'php://input'): ?string
    {
        $fh = @fopen($stream, 'rb');
        if (false === $fh) {
            return '';
        }
        $body = '';
        // fread() on a network stream can return less than asked, so loop.
        while (strlen($body) < self::MAX_BODY + 1 && !feof($fh)) {
            $chunk = fread($fh, self::MAX_BODY + 1 - strlen($body));
            if (false === $chunk || '' === $chunk) {
                break;
            }
            $body .= $chunk;
        }
        fclose($fh);
        return strlen($body) > self::MAX_BODY ? null : $body;
    }
    /**
     * Why a source name is refused.
     *
     * The name must be 1 to MAX_SOURCE characters of letters, digits, '.',
     * '_' and '-'. It must not match a reserved name, or an import could
     * pose as FOG's own rows. A name matches a reserved name when the two are
     * equal, or when their first DNS labels are equal, in any case.
     *
     * @param mixed $source   the name the request gave
     * @param array $reserved the names it may not take: gethostname() of the
     *                        server that handles the request, the nlServer
     *                        of every row that is not an import, and the name
     *                        and hostname of every storage node
     *
     * @return string the reason, or '' when the name is fine
     */
    public static function sourceProblem($source, array $reserved): string
    {
        if (!is_string($source)
            || 1 !== preg_match(
                '/^[A-Za-z0-9._-]{1,' . self::MAX_SOURCE . '}\z/',
                $source
            )
        ) {
            return sprintf(
                _('source must be 1 to %d characters of letters, digits, dot, underscore and hyphen'),
                self::MAX_SOURCE
            );
        }
        // Whole name and first DNS label, so fog1 and fog1.lab clash either
        // way round. An IP address has no labels: its first octet would
        // match every address on the LAN, so an IP compares whole only.
        $label = function (string $name): string {
            if (false !== filter_var($name, FILTER_VALIDATE_IP)) {
                return '';
            }
            return strtolower(strstr($name, '.', true) ?: $name);
        };
        foreach ($reserved as $name) {
            $name = (string)$name;
            if (0 === strcasecmp($source, $name)
                || (
                    '' !== $label($name)
                    && $label($source) === $label($name)
                )
            ) {
                return _('source is the name of this FOG server, one of its storage nodes, or its DHCP server');
            }
        }
        return '';
    }
    /**
     * Checks every lease of a request.
     *
     * @param array $leases the request's leases list, at most MAX_LEASES long
     *                      (the caller refuses a longer one before this)
     *
     * @return array [the rows that passed, how many were skipped]
     */
    public static function rows(array $leases): array
    {
        $rows = [];
        $skipped = 0;
        foreach ($leases as $lease) {
            $row = self::lease($lease);
            if (null === $row) {
                ++$skipped;
                continue;
            }
            $rows[] = $row;
        }
        return [$rows, $skipped];
    }
    /**
     * Checks one lease and returns it as a row for replaceImported().
     *
     * @param mixed $lease one element of the request's leases list
     *
     * @return array|null the row (family, address, mac, duid, hostname,
     *                    expires as a unix time or null), or null when the
     *                    lease fails and is to be skipped
     */
    public static function lease($lease): ?array
    {
        if (!is_array($lease)) {
            return null;
        }
        $family = $lease['family'] ?? null;
        if ('v4' !== $family && 'v6' !== $family) {
            return null;
        }
        $address = $lease['address'] ?? null;
        if (!is_string($address)
            || false === filter_var(
                $address,
                FILTER_VALIDATE_IP,
                'v4' === $family ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6
            )
        ) {
            return null;
        }
        $mac = '';
        $rawMac = $lease['mac'] ?? null;
        if (is_string($rawMac) && '' !== trim($rawMac)) {
            $mac = LeaseParser::mac($rawMac);
            if ('' === $mac) {
                return null;
            }
        } elseif ('v4' === $family) {
            return null;
        }
        $duid = '';
        if ('v6' === $family && is_string($lease['duid'] ?? null)
            && '' !== trim($lease['duid'])
        ) {
            $duid = strtolower(trim($lease['duid']));
            if (1 !== preg_match('/^[0-9a-f]{2}([:-]?[0-9a-f]{2})*\z/', $duid)
                || strlen($duid) > LeaseParser::MAX_DUID
            ) {
                return null;
            }
            // Windows writes a DUID with hyphens; the table holds colons.
            $duid = str_replace('-', ':', $duid);
        }
        $expires = null;
        $rawExpires = $lease['expires'] ?? null;
        if (null !== $rawExpires && '' !== $rawExpires) {
            // ISO 8601 with an offset, so the instant is not guessed. Any
            // other value keeps the lease and stores no expiry: the address
            // is in use, and only its end is unknown.
            if (is_string($rawExpires)
                && 1 === preg_match(
                    '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:?\d\d)\z/',
                    $rawExpires
                )
            ) {
                try {
                    $when = new \DateTimeImmutable($rawExpires);
                    $warn = \DateTimeImmutable::getLastErrors();
                    // PHP rolls 02-31 over to 03-03: a date that does not
                    // read back as written is unreadable.
                    $written = substr($rawExpires, 0, 19);
                    $local = new \DateTimeImmutable(
                        $written,
                        $when->getTimezone()
                    );
                    if (($warn && ($warn['warning_count'] || $warn['error_count']))
                        || str_replace('T', ' ', $written) !== $local->format('Y-m-d H:i:s')
                    ) {
                        $expires = null;
                    } else {
                        $expires = $when->getTimestamp();
                    }
                } catch (\Exception $e) {
                    $expires = null;
                }
            }
        }
        $hostname = is_string($lease['hostname'] ?? null)
            ? $lease['hostname']
            : '';
        return [
            'family' => $family,
            'address' => strtolower($address),
            'mac' => $mac,
            'duid' => $duid,
            'hostname' => LeaseParser::hostname($hostname),
            'expires' => $expires,
        ];
    }
}
