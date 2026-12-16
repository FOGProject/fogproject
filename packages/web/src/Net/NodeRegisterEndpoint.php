<?php
/**
 * The main server's side of a storage node's registration (#2987).
 *
 * PHP version 7.4+
 *
 * @category NodeRegisterEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Exception\DuplicateKey;
use FOG\Items\StorageNode;

/**
 * Registers a storage node, and changes its credentials and its address, for
 * a node that cannot write `nfsGroupMembers` (service/noderegister.php;
 * ADR 0060).
 *
 * The body is JSON, {"command": ..., "fields": {...}}. There are two proofs.
 *
 *  - newNode and nodePass: an HMAC-SHA256 keyed with the storage password
 *    (FOG_STORAGENODE_MYSQLPASS), the proof service/nodecert.php takes. It
 *    covers the command, the path, the time, a nonce and the hash of the
 *    body. The headers are X-FOG-Node-Time, X-FOG-Node-Nonce and
 *    X-FOG-Node-Mac. A node that has no record yet has no key, so this is
 *    the only proof it can give.
 *  - nodeIp: the signature of the node's approved report key, the one
 *    NodeReportEndpoint takes (X-FOG-Node-Key, -Time, -Nonce, -Sig). The
 *    storage password alone is refused: every node holds it.
 *
 * The time must be within NodeIdentity::TIME_WINDOW seconds of the master's
 * clock. A nonce works once. An HMAC nonce is stored with the marker
 * 'hmac:<source address>' in the fingerprint column of nodeReportNonces.
 *
 * What each command may do, whatever the body asks for:
 *
 *  - newNode: the `ip` field equals the source address. A record at that
 *    address is a repeat and changes nothing. The name is the posted one when
 *    it is usable and free, else the address. The group is the posted one
 *    when it exists, else the lowest id. `isMaster` is never set, and the
 *    key and the TLS pin are never read from the request.
 *  - nodePass: only the records whose address is the source address, and
 *    only their user and password.
 *  - nodeIp: only the records of the key's set at `oldip`, only their
 *    address and interface. The new address is the source address, and no
 *    other record holds it.
 *
 * Every refusal is a specific 4xx with a JSON error, and one log line. The
 * answer never carries a stored password. A 404 is never sent: a node reads a
 * 404 as "this main server is older than the node", and falls back to its
 * direct database write for one release.
 *
 * @category NodeRegisterEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeRegisterEndpoint extends FOGBase
{
    /**
     * The largest body, in bytes.
     *
     * @var int
     */
    const MAX_BODY = 65536;
    /**
     * The commands.
     *
     * @var string[]
     */
    const COMMANDS = ['newNode', 'nodePass', 'nodeIp'];

    /**
     * The string an HMAC proof covers.
     *
     * @param string $command The command.
     * @param string $path    The URL path of the request.
     * @param int    $time    The unix time.
     * @param string $nonce   64 hex characters.
     * @param string $body    The request body.
     *
     * @return string
     */
    public static function canonical($command, $path, $time, $nonce, $body)
    {
        return "noderegister\n" . $command . "\nPOST\n" . $path . "\n" . (int)$time
            . "\n" . $nonce . "\n" . hash('sha256', (string)$body);
    }

    /**
     * The HMAC proof of a request.
     *
     * @param string $secret  The storage password.
     * @param string $command The command.
     * @param string $path    The URL path.
     * @param int    $time    The unix time.
     * @param string $nonce   64 hex characters.
     * @param string $body    The body.
     *
     * @return string 64 hex characters
     */
    public static function mac($secret, $command, $path, $time, $nonce, $body)
    {
        return hash_hmac(
            'sha256',
            self::canonical($command, $path, $time, $nonce, $body),
            (string)$secret
        );
    }

    /**
     * Answers one request.
     *
     * @param array         $headers  The request headers, lowercase names.
     * @param string        $method   The request method.
     * @param string        $path     The URL path the request was sent to.
     * @param string        $body     The raw body.
     * @param int           $now      The master's unix time.
     * @param string        $remoteIP The source address of the request.
     * @param string|null   $secret   The storage password; the setting when null.
     * @param callable|null $log      Takes one line; error_log() when null.
     *
     * @return array [int HTTP code, array JSON body]
     */
    public static function handle(
        array $headers,
        $method,
        $path,
        $body,
        $now,
        $remoteIP,
        $secret = null,
        ?callable $log = null
    ) {
        $log = $log ?? static function (string $line): void {
            error_log($line);
        };
        $remoteIP = (string)$remoteIP;
        $refuse = static function (int $code, string $why, string $command = '') use ($log, $remoteIP) {
            $log(
                sprintf(
                    'FOG noderegister: %s from %s refused (%d): %s',
                    '' === $command ? 'a request' : $command,
                    addcslashes($remoteIP, "\0..\37\177"),
                    $code,
                    $why
                )
            );
            return [$code, ['error' => $why]];
        };
        if ('POST' !== $method) {
            return $refuse(405, 'POST only');
        }
        if (strlen((string)$body) > self::MAX_BODY) {
            return $refuse(413, 'too large');
        }
        if (!filter_var($remoteIP, FILTER_VALIDATE_IP)) {
            return $refuse(403, 'the source address is not an IP address');
        }
        $doc = json_decode((string)$body, true);
        $command = is_array($doc) ? (string)($doc['command'] ?? '') : '';
        $fields = is_array($doc) && is_array($doc['fields'] ?? null) ? $doc['fields'] : null;
        if (!in_array($command, self::COMMANDS, true) || null === $fields) {
            return $refuse(400, 'bad request');
        }
        foreach ($fields as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                return $refuse(400, 'bad request', $command);
            }
        }
        $time = (string)($headers['x-fog-node-time'] ?? '');
        $nonce = (string)($headers['x-fog-node-nonce'] ?? '');
        if (1 !== preg_match('/^[0-9]{1,12}$/', $time)
            || !NodeIdentity::isFingerprint($nonce)
            || abs((int)$now - (int)$time) > NodeIdentity::TIME_WINDOW
        ) {
            return $refuse(401, 'unauthorized', $command);
        }
        $keySet = null;
        if ('nodeIp' === $command) {
            // The report key, and only it: the storage password is no proof
            // of which node is calling.
            $fp = (string)($headers['x-fog-node-key'] ?? '');
            $sig = (string)($headers['x-fog-node-sig'] ?? '');
            if ('' === $fp && '' !== (string)($headers['x-fog-node-mac'] ?? '')) {
                return $refuse(
                    403,
                    'a change of address needs the report key of the node',
                    $command
                );
            }
            $known = NodeIdentity::isFingerprint($fp) && '' !== $sig
                ? NodeIdentity::lookup($fp)
                : null;
            if (null === $known
                || !NodeIdentity::verify($known['key'], $path, (int)$time, $nonce, $body, $sig)
                || !NodeIdentity::useNonce($nonce, $fp, (int)$time, (int)$now)
            ) {
                return $refuse(401, 'unauthorized', $command);
            }
            $keySet = $known['nodeIDs'];
        } else {
            $secret = $secret ?? (string)FOGCore::getSetting('FOG_STORAGENODE_MYSQLPASS');
            if ('' === (string)$secret) {
                return $refuse(503, 'node registration is not configured', $command);
            }
            $mac = (string)($headers['x-fog-node-mac'] ?? '');
            if (!NodeIdentity::isFingerprint($mac)
                || !hash_equals(self::mac($secret, $command, $path, (int)$time, $nonce, $body), $mac)
                // After the proof, so a stranger cannot fill the table.
                || !NodeIdentity::useNonce($nonce, 'hmac:' . $remoteIP, (int)$time, (int)$now)
            ) {
                return $refuse(401, 'unauthorized', $command);
            }
        }
        if ('newNode' === $command) {
            $result = self::_newNode($fields, $remoteIP);
        } elseif ('nodePass' === $command) {
            $result = self::_nodePass($fields, $remoteIP);
        } else {
            $result = self::_nodeIp($fields, $remoteIP, (array)$keySet);
        }
        if (200 !== $result[0]) {
            return $refuse($result[0], $result[1], $command);
        }
        return [200, ['ok' => true, 'changed' => $result[1]]];
    }

    /**
     * The node record ids at an address.
     *
     * @param string $ip The address.
     *
     * @return int[]
     */
    private static function _idsAt($ip)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ngmID` FROM `nfsGroupMembers` WHERE `ngmHostname` = ? ORDER BY `ngmID`'
        );
        $st->execute([(string)$ip]);
        $ids = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $ids;
    }

    /**
     * Is a node name free?
     *
     * @param string $name The name.
     *
     * @return bool
     */
    private static function _nameFree($name)
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `nfsGroupMembers` WHERE `ngmMemberName` = ? LIMIT 1'
        );
        $st->execute([(string)$name]);
        $taken = $st->fetchColumn();
        $st->closeCursor();
        return false === $taken;
    }

    /**
     * The name a new node is called: the posted one when it is a usable host
     * name and free, else the address (nodeRegistrationName() of
     * maintenance/create_update_node.php).
     *
     * @param string $posted The posted name.
     * @param string $ip     The address.
     *
     * @return string
     */
    private static function _name($posted, $ip)
    {
        $posted = trim((string)$posted);
        if ('' === $posted
            || filter_var($posted, FILTER_VALIDATE_IP)
            || !filter_var($posted, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || 1 === preg_match('/^localhost(\..*)?$/i', $posted)
            || !self::_nameFree($posted)
        ) {
            return $ip;
        }
        return $posted;
    }

    /**
     * Command newNode.
     *
     * @param array  $f        The fields.
     * @param string $remoteIP The source address.
     *
     * @return array [int code, bool changed|string reason]
     */
    private static function _newNode(array $f, $remoteIP)
    {
        $ip = trim((string)($f['ip'] ?? ''));
        if ($ip !== $remoteIP) {
            return [403, 'a node registers only the address it calls from'];
        }
        // A repeat: the installer checks first, and a re-run has nothing to add.
        if (count(self::_idsAt($ip)) > 0) {
            return [200, false];
        }
        $st = self::$DB->link()->query('SELECT `ngID` FROM `nfsGroups` ORDER BY `ngID`');
        $groupIDs = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        if (count($groupIDs) < 1) {
            return [409, 'no storage group exists to put this node in'];
        }
        $groupID = min($groupIDs);
        $asked = (string)($f['storagegroupID'] ?? '');
        if (ctype_digit($asked) && in_array((int)$asked, $groupIDs, true)) {
            $groupID = (int)$asked;
        }
        $maxClients = (string)($f['maxClients'] ?? '');
        $bandwidth = (string)($f['bandwidth'] ?? '');
        // Only the fields registerNewNode() writes. isMaster, the key and the
        // TLS pin are not among them, so a body that names them changes none.
        $saving = (new StorageNode())
            ->set('name', self::_name($f['name'] ?? '', $ip))
            ->set('path', (string)($f['path'] ?? ''))
            ->set('ftppath', (string)($f['ftppath'] ?? ''))
            ->set('snapinpath', (string)($f['snapinpath'] ?? ''))
            ->set('sslpath', (string)($f['sslpath'] ?? ''))
            ->set('ip', $ip)
            ->set('maxClients', ctype_digit($maxClients) ? (int)$maxClients : 10)
            ->set('user', (string)($f['user'] ?? ''))
            ->set('pass', (string)($f['pass'] ?? ''))
            ->set('interface', (string)($f['interface'] ?? ''))
            ->set('bandwidth', ctype_digit($bandwidth) ? (int)$bandwidth : 1)
            ->set('webroot', (string)($f['webroot'] ?? '/'))
            ->set('storagegroupID', $groupID)
            ->set('isEnabled', '1')
            ->plainInsert();
        try {
            $saved = $saving->save();
        } catch (DuplicateKey $e) {
            return [409, 'another storage node already has the name this node would register under'];
        }
        return $saved ? [200, true] : [500, 'the main server did not save the new node record'];
    }

    /**
     * Command nodePass.
     *
     * @param array  $f        The fields.
     * @param string $remoteIP The source address.
     *
     * @return array [int code, bool changed|string reason]
     */
    private static function _nodePass(array $f, $remoteIP)
    {
        $ip = trim((string)($f['ip'] ?? ''));
        if ($ip !== $remoteIP) {
            return [403, 'a node sets credentials only for the address it calls from'];
        }
        $ids = self::_idsAt($ip);
        if (count($ids) < 1) {
            return [409, 'no storage node is registered at this address'];
        }
        $user = trim((string)($f['user'] ?? ''));
        $pass = trim((string)($f['pass'] ?? ''));
        $db = self::$DB->link();
        $changed = false;
        foreach ($ids as $id) {
            $st = $db->prepare(
                'UPDATE `nfsGroupMembers` SET `ngmUser` = ?, `ngmPass` = ?'
                . ' WHERE `ngmID` = ? AND `ngmHostname` = ?'
                . ' AND (`ngmUser` <> ? OR `ngmPass` <> ?)'
            );
            $st->execute([$user, $pass, $id, $ip, $user, $pass]);
            $changed = $changed || $st->rowCount() > 0;
        }
        return [200, $changed];
    }

    /**
     * Is an address one a node record may be moved to?
     *
     * @param string $ip The address.
     *
     * @return bool
     */
    private static function _movable($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // An IPv4-mapped address is stored in its plain form only.
        $packed = @inet_pton($ip);
        return !(16 === strlen((string)$packed)
            && 0 === strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12));
    }

    /**
     * Command nodeIp.
     *
     * @param array  $f        The fields.
     * @param string $remoteIP The source address.
     * @param int[]  $keySet   The node records the key is bound to.
     *
     * @return array [int code, bool changed|string reason]
     */
    private static function _nodeIp(array $f, $remoteIP, array $keySet)
    {
        $old = trim((string)($f['oldip'] ?? ''));
        $ip = trim((string)($f['ip'] ?? ''));
        $interface = trim((string)($f['interface'] ?? ''));
        if (!filter_var($old, FILTER_VALIDATE_IP) || !self::_movable($ip)) {
            return [400, 'both addresses must be usable IP addresses'];
        }
        if ($ip !== $remoteIP) {
            return [403, 'a node moves its record only to the address it calls from'];
        }
        if ('' !== $interface && 1 !== preg_match('/^[A-Za-z0-9_.:@-]{1,15}$/', $interface)) {
            return [400, 'the interface is not an interface name'];
        }
        $mine = array_values(array_intersect(self::_idsAt($old), array_map('intval', $keySet)));
        if (count($mine) < 1) {
            return [403, 'the key of this node is bound to no record at that address'];
        }
        if ($old === $ip) {
            return [200, false];
        }
        if (count(self::_idsAt($ip)) > 0) {
            return [409, 'another storage node is already registered at that address'];
        }
        $db = self::$DB->link();
        foreach ($mine as $id) {
            if ('' !== $interface) {
                $st = $db->prepare(
                    'UPDATE `nfsGroupMembers` SET `ngmHostname` = ?, `ngmInterface` = ?'
                    . ' WHERE `ngmID` = ? AND `ngmHostname` = ?'
                );
                $st->execute([$ip, $interface, $id, $old]);
            } else {
                $st = $db->prepare(
                    'UPDATE `nfsGroupMembers` SET `ngmHostname` = ? WHERE `ngmID` = ? AND `ngmHostname` = ?'
                );
                $st->execute([$ip, $id, $old]);
            }
        }
        return [200, true];
    }
}
