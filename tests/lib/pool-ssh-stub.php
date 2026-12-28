<?php
/**
 * A stub in place of the ssh program, for the tests of PoolReader and
 * StoragePools (#3995). It writes down what it was given, and answers with a
 * piece of shell that the test sets.
 *
 * Included, never run. FogTestHarness::boot() comes first.
 */

use FOG\Items\StorageNode;

final class PoolSshStub
{
    /** The text of the key file. It must be nowhere else. */
    const KEY_TEXT = 'PRIVATE-KEY-CANARY';

    /** @var string */
    public static $dir = '';

    /** @var string|null niSshHostKeys of every node. */
    public static $hostKeys = null;

    /** @var string[] snpPath of every node. */
    public static $pools = [];

    /**
     * Puts the stub first in PATH, sets the key file, and installs a fake
     * database.
     */
    public static function install(): void
    {
        self::$dir = (string)tempnam(sys_get_temp_dir(), 'fog-pool-ssh-');
        unlink(self::$dir);
        mkdir(self::$dir . '/bin', 0700, true);
        $dir = self::$dir;
        $pid = getmypid();
        register_shutdown_function(static function () use ($dir, $pid): void {
            if (getmypid() === $pid) {
                exec('rm -rf ' . escapeshellarg($dir));
            }
        });
        file_put_contents($dir . '/key', self::KEY_TEXT);
        file_put_contents($dir . '/bin/ssh', <<<SH
#!/bin/bash
cd '$dir' || exit 99
echo \$\$ >pid
echo x >>starts
n=\$(wc -l <starts)
printf '%s\\n' "\$@" >argv
for a in "\$@"; do
    if [[ \$a == UserKnownHostsFile=* ]]; then
        file=\${a#*\\"} file=\${file%\\"}
        { echo "\$file"; stat -c %a "\$file"; cat "\$file"; } >known
    fi
done
cat >"stdin.\$n"
. ./answer
SH
        );
        chmod($dir . '/bin/ssh', 0755);
        putenv('PATH=' . $dir . '/bin:' . getenv('PATH'));
        FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', $dir . '/key');
        self::$hostKeys = self::hostKey();
        $db = FogTestHarness::fakeDb();
        $db->pdo->rowCount = 50;
        $db->pdo->rowFactory = static function (array $columns, int $n) {
            if (['niSshHostKeys'] === $columns) {
                return 1 === $n ? [self::$hostKeys] : null;
            }
            // FETCH_COLUMN gives plain values.
            return ['snpPath'] === $columns ? (self::$pools[$n - 1] ?? null) : null;
        };
    }

    public static function hostKey(string $type = 'ssh-ed25519'): string
    {
        return $type . ' ' . base64_encode(pack('N', strlen($type)) . $type . str_repeat('x', 32));
    }

    public static function node(int $id = 5, string $ip = '192.0.2.7', int $port = 2222): StorageNode
    {
        $node = new StorageNode();
        $node->set('id', $id)->set('ip', $ip)->set('sshport', $port)->set('user', 'fogproject')
            ->set('pass', 'PASSWORD-CANARY')->set('path', '/images');
        return $node;
    }

    /** Sets what the stub does, and forgets the earlier starts. */
    public static function answer(string $shell): void
    {
        file_put_contents(self::$dir . '/answer', $shell);
        array_map('unlink', array_merge(
            (array)glob(self::$dir . '/st*'),
            (array)glob(self::$dir . '/pid'),
            (array)glob(self::$dir . '/argv'),
            (array)glob(self::$dir . '/known')
        ));
    }

    /** Sets a text that the stub prints with status 0. */
    public static function says(string $text): void
    {
        file_put_contents(self::$dir . '/text', $text);
        self::answer('cat text');
    }

    /** How often ssh was started since the last answer(). */
    public static function starts(): int
    {
        return count(@file(self::$dir . '/starts') ?: []);
    }

    /**
     * Does the last ssh end? A killed process can need a moment. A zombie has
     * ended, and PHP takes it away later.
     */
    public static function isGone(): bool
    {
        $pid = (int)(self::lines('pid')[0] ?? 0);
        for ($i = 0; $pid > 0 && $i < 1000; ++$i) {
            $stat = (string)@file_get_contents("/proc/$pid/stat");
            if ('' === $stat || 1 === preg_match('/\) [ZX] [^)]*$/D', $stat)) {
                return true;
            }
            usleep(10000);
        }
        return false;
    }

    /** A file that the stub wrote, as lines. */
    public static function lines(string $file): array
    {
        return (array)file(self::$dir . '/' . $file, FILE_IGNORE_NEW_LINES);
    }

    /**
     * The lines of a good folder, as bin/fog-pool-read.sh prints them.
     *
     * @param array $change key => value, a list of values, or null for no line.
     */
    public static function folder(int $n, string $path, array $change = []): string
    {
        $enc = str_replace(' ', '\\040', $path);
        $lines = $change + [
            'realpath' => $path,
            'mount' => 'UUID="abcd-1234" TARGET="/data" FSTYPE="ext4"',
            'size' => '1000 300 700',
            'owned' => 'yes',
            'writable' => 'yes',
            'dev' => 'yes',
            'marks' => 'yes',
            'etab' => ["$enc *(ro,fsid=2)", "$enc/dev *(rw,fsid=3)"]
        ];
        $text = '';
        foreach ($lines as $key => $values) {
            foreach (null === $values ? [] : (array)$values as $value) {
                $text .= "$n\t$key\t$value\n";
            }
        }
        return $text;
    }

    /** A whole answer with some folders in it. */
    public static function whole(string $folders): string
    {
        return "fog-pool-read 1\n0\thome\t/home/fogproject\n"
            . "0\tmount\tUUID=\"9999-0000\" TARGET=\"/\" FSTYPE=\"xfs\"\n" . $folders . "end\n";
    }
}
