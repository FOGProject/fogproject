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
 * Keeps one session for each node, and what StoreId::look() said, until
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
     * Why a node gives no answer: no connection to it, or it closed or refused
     * the sign-in.
     *
     * @var string
     */
    const OFF = 'off';
    /**
     * The node answers, but FOG cannot read the folder.
     *
     * @var string
     */
    const UNREADABLE = 'unreadable';
    /**
     * Each other reason, and each reason that is not known. The folder can be
     * any store, so nothing may be decided from this null.
     *
     * @var string
     */
    const HUNG = 'hung';
    /**
     * Node ID => its name, address and SSH port, and whether it is enabled.
     * Null before the first read.
     *
     * @var array<int, array{name: string, ip: string, port: int, isEnabled: bool}>|null
     */
    private static $_nodes = null;
    /**
     * Node ID => _key() => the session, null for a node that is OFF.
     *
     * @var array<int, array<string, FOGSSH|null>>
     */
    private static $_sessions = [];
    /**
     * _key() => folder => the answer of StoreId::look(), and why it is null.
     *
     * @var array<string, array<string, array{string|null, string|null}>>
     */
    private static $_answers = [];
    /**
     * _key() => folder => true when FOGSSH::checkAnswers() asked for it.
     *
     * @var array<string, array<string, true>>
     */
    private static $_asked = [];
    /**
     * _key() => folder => when it last hung, in nanoseconds of hrtime(). The
     * folder '' is the whole node. clear() keeps it: each run of a service would
     * wait for the folder again.
     *
     * @var array<string, array<string, int>>
     */
    private static $_hangs = [];
    /**
     * Seconds before a folder that hung is asked for again.
     *
     * @var int
     */
    private static $_waitSeconds = 600;

    /**
     * Forgets everything but the hangs, and closes the sessions. Call it at the
     * start of a pass: an old answer must not decide about a delete.
     *
     * @return void
     */
    public static function clear(): void
    {
        foreach (self::$_sessions as $nodeID => $sessions) {
            foreach (array_filter($sessions) as $key => $ssh) {
                self::_close($nodeID, $key, $ssh);
            }
        }
        self::$_sessions = self::$_answers = self::$_asked = [];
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
        $rows = self::$DB->link()->query('SELECT `ngmID`, `ngmMemberName`, `ngmHostname`, `ngmSshPort`, `ngmIsEnabled` FROM `nfsGroupMembers`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $ip, $port, $isEnabled)) {
            self::$_nodes[(int)$id] = [
                'name' => (string)$name, 'ip' => trim((string)$ip), 'port' => StorageNode::resolveSshPort($port),
                'isEnabled' => '1' === (string)$isEnabled
            ];
        }
    }

    /**
     * The nodes that are enabled, as refresh() read them.
     *
     * @return int[] their IDs
     */
    public static function enabled(): array
    {
        return array_keys(array_filter(self::$_nodes ?? [], static function (array $node): bool {
            return $node['isEnabled'];
        }));
    }

    /**
     * The image folders of each node: its own one and each pool.
     *
     * @return array<int, string[]> by node ID, with no slash at the end
     */
    public static function roots(): array
    {
        $roots = [];
        $rows = self::$DB->link()->query(
            'SELECT `ngmID`, `ngmFTPPath` FROM `nfsGroupMembers`'
            . ' UNION SELECT `snpNodeID`, `snpFtpPath` FROM `storageNodePaths`'
        );
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($nodeID, $path)) {
            // An empty path is no folder.
            if ('' !== trim((string)$path)) {
                $root = rtrim((string)$path, '/');
                $roots[(int)$nodeID][$root] = $root;
            }
        }
        return $roots;
    }

    /**
     * Whether a folder on record is an image folder of its node now. A folder
     * that the node left keeps its record until the next pass.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder on record
     *
     * @return bool true too when FOG cannot read the image folders
     */
    public static function isRoot(int $nodeID, string $folder): bool
    {
        try {
            $roots = self::roots()[$nodeID] ?? [];
        } catch (\Throwable $e) {
            return true;
        }
        return in_array(StorePlaces::spelled($folder), array_map([StorePlaces::class, 'spelled'], $roots), true);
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
     * StoreId::look() for a folder, from the kept answers when it is there.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder
     * @param bool   $isLive true to read it again. An answer that decides
     *                       about files is read again before it is used
     * @param string|null $why is set to OFF, UNREADABLE or HUNG with a null, else
     *                         to null. It is kept with the answer
     *
     * @return string|null as StoreId::look(), and null for a silent node
     */
    public static function look(int $nodeID, string $folder, bool $isLive = false, ?string &$why = null): ?string
    {
        $key = self::_key($nodeID);
        if (!$isLive && array_key_exists($folder, self::$_answers[$key] ?? [])) {
            list($answer, $why) = self::$_answers[$key][$folder];
            return $answer;
        }
        $isClosed = false;
        $answer = self::_lookOnce($nodeID, $folder, $why, $isClosed);
        if ($isClosed) {
            // A node can close a session that waits, during a long delete.
            unset(self::$_sessions[$nodeID][$key], self::$_asked[$key]);
            $answer = self::_lookOnce($nodeID, $folder, $why);
        }
        self::$_answers[$key][$folder] = [$answer, $why];
        return $answer;
    }

    /**
     * One try of look(). UNREADABLE only when the node still answers after it: a
     * null with no other reason is HUNG.
     *
     * @param string|null $why      as look()
     * @param bool        $isClosed is set to true when the node closed the session
     *
     * @return string|null as look()
     */
    private static function _lookOnce(int $nodeID, string $folder, ?string &$why = null, bool &$isClosed = false): ?string
    {
        $isClosed = false;
        $ssh = self::session($nodeID, $folder, $why);
        $answer = null === $ssh ? null : StoreId::look($ssh, $folder);
        if (null !== $ssh && null === $answer) {
            $why = self::_isOpen($ssh) ? self::UNREADABLE : self::HUNG;
            $isClosed = self::HUNG === $why && !$ssh->isStuck();
        }
        return $answer;
    }

    /**
     * Forgets the answers, not the sessions. Call it after a write: a store can
     * be a folder of another node too, under another path.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$_answers = [];
    }

    /**
     * The session of a node. It is never the shared one: a delete can be open
     * there. A node that is OFF is not asked again until clear(). A folder that
     * hangs is asked for again only after $_waitSeconds, also after clear(). The
     * other folders of its node get a new session, unless the node does not
     * answer at all: then it waits as a whole.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder that the caller reads or writes in: the
     *                       first time, it is asked for in a way that can end
     * @param string|null $why is set to OFF or HUNG with a null, else to null
     * @param int    $limit  as StoreId::connect(), for a new session. With less
     *                       than the usual one a person waits, so the node must
     *                       greet before the sign-in
     *
     * @return FOGSSH|null null for a node or a folder that does not answer
     */
    public static function session(int $nodeID, string $folder, ?string &$why = null, int $limit = StoreId::LIMIT): ?FOGSSH
    {
        $why = self::HUNG;
        $key = self::_key($nodeID);
        if (null !== self::hungFolder($nodeID, $folder)) {
            return null;
        }
        if (!array_key_exists($key, self::$_sessions[$nodeID] ?? [])) {
            $Node = new StorageNode($nodeID);
            $at = self::_node($nodeID);
            // A node can hang as a whole after a folder of it did, and a sign-in
            // has no end then. A service never asks this of a node with no hang:
            // see FOGSSH::greets().
            $isTrusted = $limit >= StoreId::LIMIT && [] === (self::$_hangs[$key] ?? []);
            $greets = $isTrusted ? true : StoreId::greets($at['ip'], $at['port']);
            $isOff = false === $greets || !$Node->isValid() || '' === $at['ip'];
            $ssh = $isOff || null === $greets ? null : StoreId::connect((object)[
                'user' => $Node->get('user'), 'pass' => $Node->get('pass'), 'ip' => $at['ip'], 'sshport' => $at['port']
            ], $isOff, $limit);
            if (null === $ssh && !$isOff) {
                self::_keepHang($nodeID, $key, '');
                return null;
            }
            // A node that refuses, as in a restart, is silent until clear() only.
            self::$_sessions[$nodeID][$key] = $ssh;
        }
        $ssh = self::$_sessions[$nodeID][$key];
        if (null === $ssh || isset(self::$_asked[$key][$folder])) {
            $why = null === $ssh ? self::OFF : null;
            return $ssh;
        }
        self::$_asked[$key][$folder] = true;
        $ssh->checkAnswers('' === $folder ? '/' : $folder);
        if ($ssh->isStuck()) {
            self::_close($nodeID, $key, $ssh);
            unset(self::$_sessions[$nodeID][$key]);
            return null;
        }
        // An old hang of this folder, of one above it or of the node is over.
        foreach (array_map('strval', array_keys(self::$_hangs[$key] ?? [])) as $hung) {
            if (self::_isIn($folder, $hung)) {
                unset(self::$_hangs[$key][$hung]);
            }
        }
        $why = null;
        return $ssh;
    }

    /**
     * What hangs, for a folder that is not asked for now: itself, one above it
     * or the whole node.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder
     *
     * @return string|null '' for the whole node, null when it can be asked for
     */
    public static function hungFolder(int $nodeID, string $folder): ?string
    {
        $key = self::_key($nodeID);
        // The last call of the session can be the one that hung.
        $ssh = self::$_sessions[$nodeID][$key] ?? null;
        if (null !== $ssh && $ssh->isStuck()) {
            self::_close($nodeID, $key, $ssh);
            unset(self::$_sessions[$nodeID][$key]);
        }
        foreach (self::$_hangs[$key] ?? [] as $hung => $at) {
            if (hrtime(true) - $at < self::$_waitSeconds * 1e9 && self::_isIn($folder, (string)$hung)) {
                return (string)$hung;
            }
        }
        return null;
    }

    /** Whether a path is a folder, or is in it. */
    private static function _isIn(string $path, string $folder): bool
    {
        return 0 === strpos(rtrim($path, '/') . '/', rtrim($folder, '/') . '/');
    }

    /** Closes a session, and keeps and logs the folder that hung in it. */
    private static function _close(int $nodeID, string $key, FOGSSH $ssh): void
    {
        $path = $ssh->stuckAt();
        try {
            $ssh->disconnect();
        } catch (\Throwable $e) {
            // The session is gone already.
            unset($e);
        }
        if (null === $path) {
            return;
        }
        // The smallest folder that a caller named. A call with no path says
        // nothing about a folder: dirname() gives '' then, the whole node.
        $hung = '';
        foreach (array_map('strval', array_keys(self::$_asked[$key] ?? [])) as $folder) {
            if (self::_isIn($path, $folder) && strlen($folder) > strlen($hung)) {
                $hung = $folder;
            }
        }
        $hung = '' === $hung ? dirname($path) : $hung;
        self::_keepHang($nodeID, $key, $hung);
    }

    /**
     * Keeps and logs a hang.
     *
     * @param string $hung the folder, '' for the whole node
     *
     * @return void
     */
    private static function _keepHang(int $nodeID, string $key, string $hung): void
    {
        // This one counts for each folder in it too.
        foreach (array_map('strval', array_keys(self::$_hangs[$key] ?? [])) as $other) {
            if (self::_isIn($other, $hung)) {
                unset(self::$_hangs[$key][$other]);
            }
        }
        self::$_hangs[$key][$hung] = (int)hrtime(true);
        // The next session asks first again: an SFTP call can wait for ever.
        unset(self::$_asked[$key]);
        self::logFaultOnce(
            sprintf(
                '' === $hung
                    ? _('The storage node %2$s does not answer. FOG asks it again later, and until then a delete that needs it waits. Check that the node works and that its SSH server answers.')
                    : _('The folder %1$s on the storage node %2$s does not answer. FOG asks for it again later, and until then a delete that needs it waits. Check that its disk or its network share answers.'),
                $hung,
                self::name($nodeID)
            ),
            StoreIdPass::DAY
        );
    }

    /** What names a node and its address. */
    private static function _key(int $nodeID): string
    {
        $at = self::_node($nodeID);
        return implode(' ', [$nodeID, $at['ip'], $at['port']]);
    }

    /**
     * A node, as refresh() read it.
     *
     * @return array{name: string, ip: string, port: int, isEnabled: bool}
     */
    private static function _node(int $nodeID): array
    {
        if (null === self::$_nodes) {
            self::refresh();
        }
        return self::$_nodes[$nodeID] ?? ['name' => '', 'ip' => '', 'port' => 0, 'isEnabled' => false];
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
