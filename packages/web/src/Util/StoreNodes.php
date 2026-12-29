<?php
/**
 * The storage nodes in a check of the image store IDs (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreNodes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\StorageNode;
use FOG\Net\FOGSSH;

/**
 * Keeps one session for each node, and what a .mntcheck file held, until
 * clear(). So a pass that deletes many folders signs in to each node once.
 *
 * Both are kept by node ID and address. A node that gets another address is
 * another machine, and the old answers say nothing about it.
 *
 * @category StoreNodes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreNodes extends FOGBase
{
    /**
     * Node ID => its name, address and SSH port. Null before the first read.
     *
     * @var array<int, array{name: string, ip: string, port: int}>|null
     */
    private static $_nodes = null;
    /**
     * _key() => the session, null for a node that does not answer.
     *
     * @var array<string, FOGSSH|null>
     */
    private static $_sessions = [];
    /**
     * _key() => folder => the answer of StoreId::look().
     *
     * @var array<string, array<string, string|null>>
     */
    private static $_answers = [];

    /**
     * Forgets everything, and closes the sessions. Call it at the start of a
     * pass: an old answer must not decide about a delete.
     *
     * @return void
     */
    public static function clear(): void
    {
        foreach (array_filter(self::$_sessions) as $ssh) {
            try {
                $ssh->disconnect();
            } catch (\Throwable $e) {
                // The session is gone already.
                unset($e);
            }
        }
        self::$_sessions = self::$_answers = [];
        self::$_nodes = null;
    }

    /**
     * Reads the names and the addresses of the nodes again. Call it at the
     * start of each check: an admin can change a node during a pass.
     *
     * @return void
     */
    public static function refresh(): void
    {
        self::$_nodes = [];
        $rows = self::$DB->link()->query('SELECT `ngmID`, `ngmMemberName`, `ngmHostname`, `ngmSshPort` FROM `nfsGroupMembers`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $ip, $port)) {
            self::$_nodes[(int)$id] = [
                'name' => (string)$name, 'ip' => trim((string)$ip), 'port' => StorageNode::resolveSshPort($port)
            ];
        }
    }

    /** The name of a node, '' for one that is gone. */
    public static function name(int $nodeID): string
    {
        return self::_node($nodeID)['name'];
    }

    /** The address of a node, '' for one that is gone. */
    public static function address(int $nodeID): string
    {
        return self::_node($nodeID)['ip'];
    }

    /** The SSH port that FOG uses for a node, 0 for one that is gone. */
    public static function port(int $nodeID): int
    {
        return self::_node($nodeID)['port'];
    }

    /**
     * What the .mntcheck of a folder holds, from the kept answers when it is
     * there.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder
     * @param bool   $isLive true to read it again. An answer that decides
     *                       about files is read again before it is used
     *
     * @return string|null as StoreId::look(), and null for a silent node
     */
    public static function look(int $nodeID, string $folder, bool $isLive = false): ?string
    {
        $key = self::_key($nodeID);
        if (!$isLive && array_key_exists($folder, self::$_answers[$key] ?? [])) {
            return self::$_answers[$key][$folder];
        }
        $ssh = self::session($nodeID);
        $answer = null === $ssh ? null : StoreId::look($ssh, $folder);
        if (null !== $ssh && null === $answer && !self::_isOpen($ssh)) {
            // A node can close a session that waits, during a long delete.
            unset(self::$_sessions[$key]);
            $ssh = self::session($nodeID);
            $answer = null === $ssh ? null : StoreId::look($ssh, $folder);
        }
        return self::$_answers[$key][$folder] = $answer;
    }

    /**
     * The session of a node. It is never the shared one: a delete can be open
     * there. A node that does not answer is not asked again until clear().
     *
     * @param int $nodeID the node
     *
     * @return FOGSSH|null null for a node that does not answer
     */
    public static function session(int $nodeID): ?FOGSSH
    {
        $key = self::_key($nodeID);
        if (!array_key_exists($key, self::$_sessions)) {
            $Node = new StorageNode($nodeID);
            $at = self::_node($nodeID);
            self::$_sessions[$key] = $Node->isValid() && '' !== $at['ip'] ? StoreId::connect((object)[
                'user' => $Node->get('user'), 'pass' => $Node->get('pass'), 'ip' => $at['ip'], 'sshport' => $at['port']
            ]) : null;
        }
        return self::$_sessions[$key];
    }

    /** What names a node and its address, for the two maps. */
    private static function _key(int $nodeID): string
    {
        $at = self::_node($nodeID);
        return implode(' ', [$nodeID, $at['ip'], $at['port']]);
    }

    /**
     * A node, as refresh() read it.
     *
     * @return array{name: string, ip: string, port: int}
     */
    private static function _node(int $nodeID): array
    {
        if (null === self::$_nodes) {
            self::refresh();
        }
        return self::$_nodes[$nodeID] ?? ['name' => '', 'ip' => '', 'port' => 0];
    }

    /** Whether the node still answers on a session. */
    private static function _isOpen(FOGSSH $ssh): bool
    {
        try {
            return false !== @$ssh->sftp_stat('/.');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
