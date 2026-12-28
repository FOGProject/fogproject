<?php
/**
 * The SSH host keys of each storage node, as the node reported them (#3995).
 *
 * PHP version 7.4+
 *
 * @category NodeSshHostKeys
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Net;

use FOG\Base\FOGBase;

/**
 * The main server signs in to a node with the pool read key only when the node
 * shows one of these host keys (ADR 0070).
 *
 * A node sends them in a report that it signs with its approved node key
 * (operation sshHostKeys of NodeReportOps). They are never read from the
 * network. They are in the column niSshHostKeys of the key, one on each line,
 * and go when an admin approves another node key.
 *
 * @category NodeSshHostKeys
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NodeSshHostKeys extends FOGBase
{
    /**
     * The most keys of one machine.
     *
     * @var int
     */
    const MAX_KEYS = 8;
    /**
     * The most bytes of all keys of one machine.
     *
     * @var int
     */
    const MAX_BYTES = 8192;
    /**
     * The types of a host key.
     *
     * @var string[]
     */
    const TYPES = [
        'ssh-ed25519',
        'ssh-rsa',
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
    ];

    /**
     * Is a text one host key: a known type and base64, and no other text?
     *
     * @param mixed $line The text.
     *
     * @return bool
     */
    public static function isKey($line): bool
    {
        if (!is_string($line) || 1 !== preg_match('/\A([a-z0-9-]+) ([A-Za-z0-9+\/]+={0,2})\z/', $line, $m)
            || !in_array($m[1], self::TYPES, true)
        ) {
            return false;
        }
        // The key names its type again, after the length of the name.
        return 0 === strpos((string)base64_decode($m[2], true), pack('N', strlen($m[1])) . $m[1]);
    }

    /**
     * Checks a list of host keys. One wrong key refuses the whole list.
     *
     * @param mixed $keys The list as sent.
     *
     * @return string|null The text for the column, or null
     */
    public static function parse($keys): ?string
    {
        if (!is_array($keys) || count($keys) < 1 || count($keys) > self::MAX_KEYS
            || count(array_filter($keys, [self::class, 'isKey'])) !== count($keys)
        ) {
            return null;
        }
        $text = implode("\n", $keys);
        return strlen($text) > self::MAX_BYTES ? null : $text;
    }

    /**
     * Stores the host keys of one machine.
     *
     * The write names the node key again. An admin can approve another one after
     * the request was checked, and the machine of the old key must not store then.
     *
     * A first report does not replace a remembered key that it does not have: it
     * waits on the storage node page (SshKnownKeys::holdReport()). The answer is
     * true then too, because the node did nothing wrong.
     *
     * @param int[]  $nodes       The node records of its approved key.
     * @param string $fingerprint The fingerprint of that key.
     * @param mixed  $keys        The list as sent (see parse()).
     *
     * @return bool false when the report is refused
     */
    public static function store(array $nodes, string $fingerprint, $keys): bool
    {
        $text = self::parse($keys);
        if (null === $text || count($nodes) < 1) {
            return false;
        }
        return SshKnownKeys::atomic(static function () use ($nodes, $fingerprint, $text): bool {
            // A first contact that runs now must see this report, or be seen by
            // holdReport(): SshKnownKeys::remember() takes the same locks.
            SshKnownKeys::lockReports($nodes);
            if (SshKnownKeys::holdReport($nodes, $fingerprint, explode("\n", $text))) {
                return true;
            }
            $where = ' WHERE `niNodeID` IN (' . implode(',', array_fill(0, count($nodes), '?')) . ')'
                . ' AND `niFingerprint` = ?';
            $bind = array_merge(array_values($nodes), [$fingerprint]);
            $link = self::$DB->link();
            $link->prepare('UPDATE `nodeIdentities` SET `niSshHostKeys` = ?' . $where)->execute(array_merge([$text], $bind));
            // The count of the UPDATE is 0 when the same keys are there already.
            $st = $link->prepare('SELECT COUNT(*) FROM `nodeIdentities`' . $where);
            $st->execute($bind);
            $isStored = (int)$st->fetchColumn() > 0;
            $st->closeCursor();
            if ($isStored) {
                SshKnownKeys::forget($nodes, explode("\n", $text));
            }
            return $isStored;
        });
    }

    /**
     * The public host keys of this machine.
     *
     * The installer asks as root. On a storage node the services, which run as
     * root too, and the web user ask as well (SshKnownKeys::at()). "sshd -T"
     * gives the web user no answer, so it gets the .pub files in /etc/ssh, which
     * everybody can read. When those cannot be read, or sshd uses a key from
     * another folder, a page of the node does not sign in at an address that the
     * node does not own.
     *
     * @return string[] Empty when none can be read
     */
    public static function ofThisMachine(): array
    {
        return self::read(self::_sshdHostKeys() ?: (array)glob('/etc/ssh/ssh_host_*_key'));
    }

    /**
     * The public keys that lie beside private host keys. A key of another
     * type is left out: the main server refuses a list that has one.
     *
     * @param string[] $files The private key files. They are not opened.
     *
     * @return string[]
     */
    public static function read(array $files): array
    {
        $keys = [];
        foreach ($files as $file) {
            $text = is_file($file . '.pub') ? (string)file_get_contents($file . '.pub') : '';
            // The type and the key. The comment after them is not sent.
            $key = implode(' ', array_slice(explode(' ', trim($text)), 0, 2));
            if (self::isKey($key)) {
                $keys[$key] = $key;
            }
        }
        return array_slice(array_values($keys), 0, self::MAX_KEYS);
    }

    /**
     * The host key files that sshd uses, from "sshd -T".
     *
     * @return string[] Empty when sshd gives no answer
     */
    private static function _sshdHostKeys(): array
    {
        foreach (['/usr/sbin/sshd', '/usr/local/sbin/sshd', '/usr/bin/sshd'] as $sshd) {
            if (!is_executable($sshd) || !function_exists('proc_open')) {
                continue;
            }
            // -C: without it an old sshd refuses a file with a Match block.
            $proc = @proc_open(
                [$sshd, '-T', '-C', 'user=root,host=localhost,addr=127.0.0.1'],
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );
            if (!is_resource($proc)) {
                continue;
            }
            $text = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($proc);
            preg_match_all('/^hostkey (\/.+)$/mi', $text, $found);
            return $found[1];
        }
        return [];
    }
}
