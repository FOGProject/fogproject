<?php
/**
 * Reads the state of storage folders on their node, over SSH (#3995).
 *
 * PHP version 7.4+
 *
 * @category PoolReader
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Items\StorageNode;

/**
 * Starts bin/fog-pool-read.sh on a node with the key that can only read
 * (ADR 0070), and turns its text into facts.
 *
 * The node must show one of the host keys that it reported itself
 * (NodeSshHostKeys). With none there is no sign-in. There is no fallback to the
 * password or to the key of FOGSSH.
 *
 * It uses the ssh program and not php-ssh2: ssh2_fingerprint() has SHA-256 only
 * in newer versions, and no key type works with every libssh2 and every sshd.
 *
 * No permission is checked here: see StoragePools, which is the only caller.
 *
 * @category PoolReader
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class PoolReader extends FOGBase
{
    /**
     * The most bytes that one read takes from ssh.
     *
     * @var int
     */
    const MAX_BYTES = 65536;
    /**
     * The most folders of one request to the script.
     *
     * @var int
     */
    const MAX_PATHS = 32;
    /**
     * The first line of the answer.
     *
     * @var string
     */
    const HEAD = "fog-pool-read 1\n";
    /**
     * The private key. The installer makes it on the main server. A test sets
     * another file.
     *
     * @var string
     */
    private static $_keyFile = '/etc/fog/ssh/fog_pool_read_key';
    /**
     * The seconds for one read, all sign-ins together. A test sets fewer.
     *
     * @var int
     */
    private static $_seconds = 15;

    /**
     * The facts of some folders of a node.
     *
     * `why` is null, or one of the reasons of StoragePools::whyText(). The facts
     * of a folder are null when there are none, and ['hung' => true] when the
     * folder does not answer. Nothing is thrown for a node that does not answer.
     *
     * `real` has the real path of each folder that said one, also when it has no
     * facts: an automount gives a mount line that _mount() does not read.
     *
     * @param StorageNode $node  The node.
     * @param string[]    $paths The folders. An empty list starts nothing.
     *
     * @return array{at: int, why: ?string, home: ?string, root: ?array, facts: array, real: array<string, string|null>}
     */
    public static function read(StorageNode $node, array $paths): array
    {
        $answer = ['at' => time(), 'why' => null, 'home' => null, 'root' => null, 'facts' => [], 'real' => []];
        $asked = [];
        foreach ($paths as $path) {
            $answer['facts'][$path] = $answer['real'][$path] = null;
            $plain = rtrim((string)$path, '/');
            // The script refuses the whole request for one bad folder.
            if (self::_isPath($plain)) {
                $asked[$plain][] = $path;
            }
        }
        if (!$asked) {
            return $answer;
        }
        $id = (int)$node->get('id');
        $address = trim((string)$node->get('ip'), '[]');
        $hostKeys = self::_hostKeys($id);
        if (!is_readable(self::$_keyFile)) {
            $answer['why'] = 'nokey';
        } elseif (!self::_hasSsh()) {
            // The same action helps: the installer installs the program.
            error_log("FOG pool read: node $id: this server has no ssh program");
            $answer['why'] = 'nokey';
        } elseif (false === filter_var($address, FILTER_VALIDATE_IP)) {
            $answer['why'] = 'address';
        } elseif ('' === $hostKeys) {
            $answer['why'] = 'nohostkey';
        }
        if (null !== $answer['why']) {
            return $answer;
        }
        // Mode 0600. tempnam() takes the temporary folder of the system when it
        // cannot write in the cache folder.
        $known = @tempnam(FOG_CACHE_DIR, 'fog-known-');
        try {
            if (false === $known || strlen($hostKeys) !== @file_put_contents($known, $hostKeys)) {
                error_log("FOG pool read: node $id: cannot write its host keys to a temporary file");
                $answer['why'] = 'unreachable';
                return $answer;
            }
            $command = self::_command($node, $address, $known);
            $end = hrtime(true) / 1e9 + self::$_seconds;
            $room = self::MAX_BYTES;
            foreach (array_chunk(array_keys($asked), self::MAX_PATHS) as $group) {
                [$lines, $answer['why']] = self::_ask($id, $command, $group, $end, $room);
                if (null === $lines) {
                    break;
                }
                $answer['home'] = self::_one($lines[0] ?? [], 'home');
                $answer['root'] = self::_mount(self::_one($lines[0] ?? [], 'mount'));
                foreach ($group as $n => $plain) {
                    foreach ($asked[$plain] as $path) {
                        $answer['facts'][$path] = self::_folder($lines[$n + 1] ?? []);
                        $answer['real'][$path] = self::_one($lines[$n + 1] ?? [], 'realpath');
                    }
                }
            }
        } finally {
            if (false !== $known) {
                @unlink($known);
            }
        }
        return $answer;
    }

    /** The folders where ssh is looked for. PHP-FPM can have no PATH. */
    private static function _searchPath(): string
    {
        return getenv('PATH') ?: '/usr/sbin:/usr/bin:/sbin:/bin';
    }

    /** Is there an ssh program on this server? */
    private static function _hasSsh(): bool
    {
        foreach (explode(':', self::_searchPath()) as $folder) {
            if (is_file("$folder/ssh") && is_executable("$folder/ssh")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does the script accept a folder? The pattern is the one of
     * _storagePoolPlanLineValid() in lib/common/functions.sh.
     */
    private static function _isPath(string $path): bool
    {
        return strlen($path) <= 4096
            && 1 === preg_match('~\A(/[A-Za-z0-9._ -]+)+\z~', $path)
            && !array_intersect(['.', '..'], explode('/', $path));
    }

    /** Can read() ask for this folder? One that it cannot ask for has no facts. */
    public static function canAsk(string $path): bool
    {
        return self::_isPath(rtrim($path, '/'));
    }

    /** The known_hosts lines of a node, empty when it reported no host key. */
    private static function _hostKeys(int $id): string
    {
        $st = self::$DB->link()->prepare('SELECT `niSshHostKeys` FROM `nodeIdentities` WHERE `niNodeID` = ?');
        $st->execute([$id]);
        $text = '';
        foreach (explode("\n", (string)$st->fetchColumn()) as $key) {
            // A line with a marker or a second name is no host key.
            $text .= NodeSshHostKeys::isKey($key) ? "fog-node-$id $key\n" : '';
        }
        return $text;
    }

    /**
     * The ssh command, as an argument list. No shell reads it.
     *
     * @return string[]
     */
    private static function _command(StorageNode $node, string $address, string $known): array
    {
        $command = [
            'ssh', '-F', '/dev/null', '-T', '-i', self::$_keyFile,
            '-p', (string)$node->sshPort(), '-l', (string)$node->get('user')
        ];
        $options = [
            'BatchMode=yes',
            'IdentitiesOnly=yes',
            'IdentityAgent=none',
            'PreferredAuthentications=publickey',
            'StrictHostKeyChecking=yes',
            'UpdateHostKeys=no',
            // In quotes: ssh reads a space as the start of a second file.
            'UserKnownHostsFile="' . $known . '"',
            'GlobalKnownHostsFile=/dev/null',
            'HostKeyAlias=fog-node-' . (int)$node->get('id'),
            'ClearAllForwardings=yes',
            'ConnectTimeout=5'
        ];
        foreach ($options as $option) {
            array_push($command, '-o', $option);
        }
        return array_merge($command, ['--', $address, 'pool-facts 1']);
    }

    /**
     * One sign-in: the lines of the answer by folder number and key, or null
     * and the reason.
     *
     * @param string[] $command The ssh command.
     * @param string[] $paths   The folders, checked by _isPath().
     * @param float    $end     When the read must end, in seconds of hrtime().
     * @param int      $room    The bytes that are left of MAX_BYTES.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private static function _ask(int $id, array $command, array $paths, float $end, int &$room): array
    {
        [$out, $err, $status, $isLate] = self::_run($command, implode("\n", $paths) . "\n", $end, $room);
        $body = self::_body($out);
        $lines = null === $body ? null : self::_lines($body);
        if (null !== $lines) {
            return [$lines, null];
        }
        // 255 is the status of ssh itself. It is lost when a service reaps the
        // child first, and then the text decides.
        $isSsh = 255 === $status || (-1 === $status && '' !== $err);
        if (null !== self::_start($out) || $room <= 0) {
            $why = 'badanswer';
        } elseif ($isLate) {
            $why = 'unreachable';
        } elseif ($isSsh && 1 === preg_match('/^Host key verification failed\./m', $err)) {
            $why = 'hostkey';
        } elseif ($isSsh && 1 === preg_match('/Permission denied \(|Too many authentication failures/', $err)) {
            $why = 'refused';
        } else {
            $why = $isSsh ? 'unreachable' : 'badanswer';
        }
        // A part of the text can come from the node. The reason of ssh is at the
        // end, after a banner.
        $text = substr(trim((string)preg_replace('/[^\x20-\x7e]+/', ' ', $err)), -500);
        error_log("FOG pool read: node $id: $why" . ($isLate ? ', out of time' : ", ssh status $status") . ('' === $text ? '' : ": $text"));
        return [null, $why];
    }

    /**
     * Runs ssh until the answer has its end, ssh ends, or a limit is reached.
     *
     * @param string[] $command The command and its arguments.
     *
     * @return array{0: string, 1: string, 2: int, 3: bool} Output, error text,
     *   exit status (-1 when it is not known), and whether the time was over.
     */
    private static function _run(array $command, string $input, float $end, int &$room): array
    {
        $pipes = [];
        $proc = !function_exists('proc_open') ? false : @proc_open(
            $command,
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            '/',
            ['PATH' => self::_searchPath(), 'LC_ALL' => 'C']
        );
        if (!is_resource($proc)) {
            return ['', 'the ssh program cannot be started', -1, false];
        }
        stream_set_blocking($pipes[0], false);
        $text = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $left = $end - hrtime(true) / 1e9;
        while ($open && $room > 0 && $left > 0 && null === self::_body($text[1])) {
            $read = $open;
            $write = isset($pipes[0]) ? [$pipes[0]] : [];
            $except = null;
            // A signal ends the wait early; the loop then waits again.
            if (@stream_select($read, $write, $except, (int)$left, (int)(fmod($left, 1) * 1000000))) {
                if ($write) {
                    // Nothing is sent when ssh is gone. Its text says why.
                    $sent = (int)@fwrite($pipes[0], $input);
                    $input = $sent > 0 ? (string)substr($input, $sent) : '';
                    if ('' === $input) {
                        fclose($pipes[0]);
                        unset($pipes[0]);
                    }
                }
                foreach ($read as $n => $pipe) {
                    $chunk = (string)fread($pipe, max(1, min(8192, $room)));
                    $text[$n] .= $chunk;
                    $room -= strlen($chunk);
                    if ('' === $chunk) {
                        unset($open[$n]);
                    }
                }
            }
            $left = $end - hrtime(true) / 1e9;
        }
        if ($open) {
            proc_terminate($proc, 9);
        }
        array_map('fclose', $pipes);
        // Never proc_close(): it waits for ever for a child that hangs. The
        // release of $proc does not wait.
        for ($i = 0; ($state = proc_get_status($proc))['running'] && $i < 100; ++$i) {
            usleep(10000);
        }
        if ($state['running']) {
            proc_terminate($proc, 9);
        }
        return [$text[1], $text[2], $state['running'] ? -1 : (int)$state['exitcode'], $open && $left <= 0];
    }

    /** Where the first line of the script is. Text of a .bashrc can be before it. */
    private static function _start(string $out): ?int
    {
        $start = strpos("\n" . $out, "\n" . self::HEAD);
        return false === $start ? null : $start;
    }

    /** The text between the first line and the line `end`, null when one is missing. */
    private static function _body(string $out): ?string
    {
        $start = self::_start($out);
        if (null === $start) {
            return null;
        }
        $start += strlen(self::HEAD);
        $stop = strpos($out, "\nend\n", $start - 1);
        return false === $stop ? null : (string)substr($out, $start, max(0, $stop + 1 - $start));
    }

    /**
     * The values by folder number and key, null when a line is not one of the
     * script. A value that is not UTF-8 makes its folder bad: JSON has no form
     * for it.
     */
    private static function _lines(string $body): ?array
    {
        $lines = [];
        foreach ('' === $body ? [] : explode("\n", rtrim($body, "\n")) as $line) {
            if (1 !== preg_match('/\A(\d{1,2})\t([a-z]+)\t(.*)\z/', $line, $m)) {
                return null;
            }
            $lines[(int)$m[1]][1 === preg_match('//u', $m[3]) ? $m[2] : 'bad'][] = $m[3];
        }
        return $lines;
    }

    /** The value of a key that has one line, null when it has none or more. */
    private static function _one(array $lines, string $key): ?string
    {
        return 1 === count($lines[$key] ?? []) ? $lines[$key][0] : null;
    }

    /**
     * The facts of one folder, or null when a line is missing or wrong. A folder
     * that did not answer in time has no lines.
     */
    private static function _folder(array $lines): ?array
    {
        if (!$lines || ['hung' => ['yes']] === $lines) {
            return ['hung' => true];
        }
        $real = self::_one($lines, 'realpath');
        $mount = self::_mount(self::_one($lines, 'mount'));
        $size = self::_one($lines, 'size');
        if (isset($lines['bad']) || null === $real || null === $mount || null === $size
            || 1 !== preg_match('/\A(?:(-|-?\d+) (-|-?\d+) (-|-?\d+))?\z/', $size, $bytes)
        ) {
            return null;
        }
        $facts = ['realpath' => $real] + $mount;
        foreach (['total', 'used', 'free'] as $n => $key) {
            $number = filter_var($bytes[$n + 1] ?? '', FILTER_VALIDATE_INT);
            $facts[$key] = false === $number ? null : $number;
        }
        foreach (['owned', 'writable', 'dev', 'marks'] as $key) {
            $value = self::_one($lines, $key);
            if ('yes' !== $value && 'no' !== $value) {
                return null;
            }
            $facts[$key] = 'yes' === $value;
        }
        $isUnreadable = ['unreadable'] === ($lines['etab'] ?? null);
        foreach (['etab', 'poolexports', 'showmount'] as $key) {
            if (!isset($lines[$key]) && ('etab' === $key || $isUnreadable)) {
                return null;
            }
            $facts[$key] = array_values(array_diff($lines[$key] ?? [], ['']));
        }
        if ($isUnreadable) {
            $facts['etab'] = null;
        }
        return $facts;
    }

    /**
     * The parts of a line of findmnt -P. An empty text gives empty parts.
     *
     * @return array{uuid: string, target: string, type: string}|null
     */
    private static function _mount(?string $text): ?array
    {
        $m = ['', '', '', ''];
        // Mounts on top of each other give one line each, and the script puts
        // them in one. When all are the same disk, the first line says it all,
        // as in StoragePaths::filesystemUuid(). A value has no bare quote.
        $text = null === $text ? null : (string)preg_replace('/\A(UUID="[^"]+" TARGET="[^"]*" FSTYPE="[^"]*")\1+\z/', '$1', $text);
        if (null === $text
            || ('' !== $text && 1 !== preg_match('/\AUUID="([^"]*)" TARGET="([^"]*)" FSTYPE="([^"]*)"\z/', $text, $m))
        ) {
            return null;
        }
        // findmnt writes a quote and each byte that is not ASCII as \xHH.
        $target = (string)preg_replace_callback('/\\\\x([0-9a-f]{2})/i', static function (array $hex): string {
            return chr((int)hexdec($hex[1]));
        }, $m[2]);
        return 1 !== preg_match('//u', $target) ? null : ['uuid' => $m[1], 'target' => $target, 'type' => $m[3]];
    }
}
