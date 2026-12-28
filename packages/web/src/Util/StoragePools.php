<?php
/**
 * The state of the storage folders of a node (#3995).
 *
 * PHP version 7.4+
 *
 * @category StoragePools
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\StorageNode;
use FOG\Net\PoolReader;
use FOG\Router\MetricsCache;

/**
 * Asks a node about its storage folders, at most once a minute, and says what
 * the answer means for a pool.
 *
 * Nothing here checks a permission. The caller does that first: a read that
 * signs in to a node (facts()) needs `storagenode.edit`. The one exception is
 * spaceRefusal(). It takes its paths from the database and returns only free
 * space. lastFacts() and state() sign in nowhere.
 *
 * @category StoragePools
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoragePools extends FOGBase
{
    /**
     * How many seconds an answer is kept.
     *
     * @var int
     */
    const KEEP = 60;
    /**
     * How many seconds to wait for another reader of the same node. Longer than
     * its read (PoolReader::SECONDS), so two readers never start two ssh.
     *
     * @var int
     */
    const WAIT = 20;

    /**
     * The facts of some folders of a node, in the shape of PoolReader::read().
     *
     * A read asks for all recorded folders of the node too, because its answer
     * takes the place of the one that was kept.
     *
     * @param StorageNode $node  The node.
     * @param string[]    $paths The folders.
     * @param bool        $fresh True always asks the node. False takes the answer
     *                           of the last minute when it has these folders.
     *
     * @return array
     */
    public static function facts(StorageNode $node, array $paths, bool $fresh): array
    {
        $name = self::_name($node);
        $read = static function () use ($node, $paths): array {
            return PoolReader::read($node, array_values(array_unique(array_merge(self::_recorded($node), $paths))));
        };
        if ($fresh) {
            return MetricsCache::remember($name, 0, self::WAIT, $read);
        }
        $answer = MetricsCache::remember($name, self::KEEP, self::WAIT, $read);
        if (self::_hasPaths($answer, $paths)) {
            return $answer;
        }
        return MetricsCache::remember($name, 0, self::WAIT, static function () use ($name, $paths, $read): array {
            // Another reader can have asked for the same folders in the wait.
            $kept = MetricsCache::last($name);
            $isNew = null !== $kept && abs(time() - $kept['at']) < self::KEEP;
            return $isNew && self::_hasPaths($kept, $paths) ? $kept : $read();
        });
    }

    /**
     * The answer that was read last, of any age, or null. It starts nothing.
     *
     * @param StorageNode $node The node.
     *
     * @return array|null
     */
    public static function lastFacts(StorageNode $node): ?array
    {
        return MetricsCache::last(self::_name($node));
    }

    /**
     * What a user reads for a reason that there are no facts.
     *
     * @param string $why The reason.
     *
     * @return string Empty for an unknown reason
     */
    public static function whyText(string $why): string
    {
        $texts = [
            'nokey' => _('This server has no key to read storage folders. Run the installer on this server.'),
            'address' => _('Enter the IP address of this node on the General tab, then run its installer.'),
            'hung' => _('This folder does not answer. Check its disk on the node.'),
            'nouuid' => _('FOG cannot read a filesystem UUID for this folder. Check the filesystem of its disk on the node.'),
            'nohostkey' => _('Run the installer on this node. If its node key waits for approval, approve it first.'),
            'hostkey' => _('The SSH host key of this node changed. Run the installer on this node, if you expected that.'),
            'refused' => _('Run the installer on this node. If that does not help, allow key sign-in for its storage account in sshd, and check `AuthorizedKeysFile` and `ForceCommand`.'),
            'unreachable' => _('The node does not answer over SSH.'),
            'badanswer' => _('The node gave no usable answer. Run the installer on this node.')
        ];
        return $texts[$why] ?? '';
    }

    /**
     * What an answer means for one pool. The first match wins: disabled,
     * unknown, notmounted, notready, notexported, belowminimum, ready.
     *
     * The node's own folder works with no recorded UUID, as a symbolic link and
     * without a pool export. So those are not judged for it.
     *
     * @param array      $pool   `path`, `own`, `filesystemUUID`, `enabled` and
     *                           `minFree`, as in a row of the pool list.
     * @param array|null $answer The whole answer of facts() or lastFacts(), null
     *                           when nothing was read yet.
     *
     * @return array{key: string, why: ?string, problem: ?string, at: ?int, total: ?int, used: ?int, free: ?int, exported: ?bool}
     */
    public static function state(array $pool, ?array $answer): array
    {
        $state = [
            'key' => 'unknown', 'why' => null, 'problem' => null, 'at' => $answer['at'] ?? null,
            'total' => null, 'used' => null, 'free' => null, 'exported' => null
        ];
        if (!$pool['enabled']) {
            return ['key' => 'disabled'] + $state;
        }
        if (null === $answer) {
            return $state;
        }
        $path = rtrim((string)$pool['path'], '/');
        $facts = $answer['facts'][$pool['path']] ?? $answer['facts'][$path] ?? null;
        if (null === $facts) {
            return ['why' => $answer['why'] ?? 'badanswer'] + $state;
        }
        if (isset($facts['hung'])) {
            return ['why' => 'hung'] + $state;
        }
        if ('' === $facts['realpath']) {
            return ['key' => 'notmounted'] + $state;
        }
        $uuid = strtolower((string)$pool['filesystemUUID']);
        if ('' === $facts['uuid'] && !($pool['own'] && '' === $uuid)) {
            return ['why' => 'nouuid'] + $state;
        }
        // The folder is on another disk, so its space is not the space of the pool.
        if ('' !== $uuid && strtolower($facts['uuid']) !== $uuid) {
            return ['key' => 'notmounted'] + $state;
        }
        foreach (['total', 'used', 'free'] as $key) {
            $state[$key] = $facts[$key];
        }
        if (!$pool['own']) {
            $state['exported'] = self::_isExported($path, $facts);
        }
        if (!$pool['own'] && $facts['realpath'] !== $path) {
            $state['problem'] = 'link';
        } elseif (!$pool['own'] && '' === $uuid) {
            $state['problem'] = 'uuid';
        } elseif (!$facts['owned']) {
            $state['problem'] = 'owner';
        } elseif (!$facts['writable']) {
            $state['problem'] = 'writable';
        } elseif (!$facts['dev']) {
            $state['problem'] = 'dev';
        }
        if (null !== $state['problem']) {
            $state['key'] = 'notready';
        } elseif (!$pool['own'] && !($state['exported'] && $facts['marks'])) {
            $state['key'] = 'notexported';
        } elseif (null !== $facts['free'] && $facts['free'] < (int)$pool['minFree']) {
            $state['key'] = 'belowminimum';
        } else {
            $state['key'] = 'ready';
        }
        return $state;
    }

    /** Does the node export the folder and its dev? */
    private static function _isExported(string $path, array $facts): bool
    {
        if (null !== $facts['etab']) {
            return StoragePaths::hasExportPair($path, implode("\n", $facts['etab']));
        }
        // The script writes a space of showmount as exports(5) does.
        $mountd = str_replace('\\040', ' ', implode("\n", $facts['showmount']));
        return StoragePaths::hasExportPair($path, implode("\n", $facts['poolexports']))
            && StoragePaths::hasMountdPair($path, $mountd);
    }

    /** The name of the kept answer of a node. */
    private static function _name(StorageNode $node): string
    {
        return 'pool-facts-' . (int)$node->get('id');
    }

    /**
     * The folders that FOG has for a node: its own one and each pool, also a
     * disabled one.
     *
     * @return string[]
     */
    private static function _recorded(StorageNode $node): array
    {
        $st = self::$DB->link()->prepare('SELECT `snpPath` FROM `storageNodePaths` WHERE `snpNodeID` = ? ORDER BY `snpID`');
        $st->execute([(int)$node->get('id')]);
        return array_merge([(string)$node->get('path')], array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** Did an answer come from a read that asked for all of these folders? */
    private static function _hasPaths(array $answer, array $paths): bool
    {
        return !array_diff_key(array_flip($paths), $answer['facts']);
    }
}
