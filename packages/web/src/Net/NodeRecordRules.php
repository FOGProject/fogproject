<?php
/**
 * The rules for a storage node record that a registration writes (#2987).
 *
 * PHP version 7.4+
 *
 * @category NodeRecordRules
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Items\StorageNode;

/**
 * The checks and the naming that NodeRegisterEndpoint (a node registers
 * through the main server) and maintenance/create_update_node.php (the main
 * server writes its own database) both apply. One class, so the two paths
 * cannot drift apart.
 *
 * @category NodeRecordRules
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeRecordRules
{
    /**
     * Decides what a self-registering node is called in Storage Management.
     *
     * The posted name when it is a usable host name and free, else the
     * address. An IP literal is no name: nodecert.php builds the SAN from the
     * name, and "DNS:10.0.0.5" matches no DNS subtree of the Web CA. ngmMemberName
     * is UNIQUE, and hostnames are not unique across a fleet (two default RHEL
     * installs are both `localhost.localdomain`), so a taken name falls back.
     *
     * @param string   $posted The name the node asked for.
     * @param string   $ip     The address, used when the name is unusable.
     * @param callable $free   Takes a name, returns true when no node has it.
     *
     * @return string
     */
    public static function name($posted, $ip, callable $free)
    {
        $posted = trim((string)$posted);
        if ('' === $posted
            || filter_var($posted, FILTER_VALIDATE_IP)
            || !filter_var($posted, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || 1 === preg_match('/^localhost(\..*)?$/i', $posted)
            || !$free($posted)
        ) {
            return (string)$ip;
        }
        return $posted;
    }

    /**
     * The storage group a new node joins: the asked one when it exists, else
     * the lowest id. Digits only: (int) would read "3abc" as group 3.
     *
     * @param int[] $groupIDs The ids of the groups that exist.
     * @param mixed $asked    The posted storagegroupID.
     *
     * @return int 0 when no group exists
     */
    public static function groupId(array $groupIDs, $asked)
    {
        if (count($groupIDs) < 1) {
            return 0;
        }
        $asked = (string)$asked;
        if (ctype_digit($asked) && in_array((int)$asked, $groupIDs, true)) {
            return (int)$asked;
        }
        return min($groupIDs);
    }

    /**
     * A count field (maxClients, bandwidth): digits only, else the default.
     *
     * @param mixed $value   The posted value.
     * @param int   $default The value for a missing or non-numeric field.
     *
     * @return int
     */
    public static function count($value, $default)
    {
        $value = (string)$value;
        return ctype_digit($value) ? (int)$value : (int)$default;
    }

    /**
     * Why an address is not one a node record may be moved to, or null.
     *
     * Loopback, link-local and other reserved ranges are never a storage
     * node's address. An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is refused
     * outright. PHP 7.4's reserved-range flag lets ::ffff:127.0.0.1 through,
     * and holdsAddress() maps it to 127.0.0.1, which this machine holds. The
     * duplicate check compares strings, so the mapped spelling would also slip
     * past it. A node's address is stored in its plain form. PHP 8's
     * reserved-range flag already refuses every mapped address, so only the
     * PHP 7.4 lane can catch a regression here.
     *
     * @param string $ip The address.
     *
     * @return string|null the reason, or null when the address is usable
     */
    public static function addressRefusal($ip)
    {
        $ip = (string)$ip;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return "$ip is not an IP address";
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)) {
            return "$ip is a loopback or reserved address";
        }
        $packed = @inet_pton($ip);
        if (16 === strlen((string)$packed)
            && 0 === strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12)
        ) {
            return "$ip is an IPv4-mapped address; give the IPv4 address";
        }
        return null;
    }

    /**
     * Is a value fit to store as an interface? A Linux interface name: at most
     * 15 characters, none of them a shell or SQL metacharacter. The empty
     * string means "keep the stored one" and passes.
     *
     * @param string $interface The interface.
     *
     * @return bool
     */
    public static function interfaceOk($interface)
    {
        return '' === (string)$interface
            || 1 === preg_match('/^[A-Za-z0-9_.:@-]{1,15}$/', (string)$interface);
    }

    /**
     * The record a newNode registers. Only the fields registerNewNode() has
     * always written: isMaster, the key and the TLS pin are not among them, so
     * a body that names them changes none. The caller makes it a plain INSERT
     * with plainInsert() (#2928): the fallback name is the IP, and a node
     * registered once under that IP keeps the name after a move. The upsert
     * overwrote that node's IP, paths and credentials.
     *
     * @param array  $f       The posted fields.
     * @param string $ip      The address.
     * @param string $name    The name, from name().
     * @param int    $groupID The storage group.
     *
     * @return StorageNode not yet a plain INSERT, not yet saved
     */
    public static function newRecord(array $f, $ip, $name, $groupID)
    {
        return (new StorageNode())
            ->set('name', (string)$name)
            ->set('path', (string)($f['path'] ?? ''))
            ->set('ftppath', (string)($f['ftppath'] ?? ''))
            ->set('snapinpath', (string)($f['snapinpath'] ?? ''))
            ->set('sslpath', (string)($f['sslpath'] ?? ''))
            ->set('ip', (string)$ip)
            ->set('maxClients', self::count($f['maxClients'] ?? '', 10))
            ->set('user', (string)($f['user'] ?? ''))
            ->set('pass', (string)($f['pass'] ?? ''))
            ->set('interface', (string)($f['interface'] ?? ''))
            // 0 is no replication limit (#3443).
            ->set('bandwidth', self::count($f['bandwidth'] ?? '', 0))
            ->set('webroot', (string)($f['webroot'] ?? '/'))
            ->set('storagegroupID', (int)$groupID)
            ->set('isEnabled', '1');
    }
}
