<?php
/**
 * A node with the real bin/fog-image-move.php behind a real sshd, for the tests
 * of a move (#3128). The home folder of the user is a temporary one.
 *
 * Load it after FogTestHarness::boot().
 */

require_once __DIR__ . '/store-sshd-rig.php';

/** The real client. Only the home folder and the place of fog.conf differ. */
class MoveSshdSsh extends StoreIdSsh
{
    public function __call($func, $args)
    {
        // The SFTP server starts in the home folder that the system has.
        return 'sftp_realpath' === $func ? self::$work . '/home' : parent::__call($func, $args);
    }

    public function sftpUrl($path)
    {
        return parent::sftpUrl('/etc/fog/fog.conf' === $path ? self::$work . '/fog.conf' : $path);
    }
}

/**
 * Starts the sshd, and installs the program as the installer does. The folder
 * of FOG has a space and a quote in its name.
 *
 * While the file `hold` is there, `sync -f` does not end, so a copy goes on.
 * It writes its process ID to `child`.
 *
 * @return array [string the temporary folder, int the port, string the user]
 */
function moveSshdStart(string $what): array
{
    $started = storeSshdStart($what, 'home');
    $work = $started[0];
    mkdir("$work/home", 0700);
    mkdir("$work/fog dir's/bin", 0755, true);
    $program = "$work/fog dir's/bin/fog-image-move";
    file_put_contents($program, '#!' . PHP_BINARY . "\n" . file_get_contents(dirname(__DIR__, 2) . '/bin/fog-image-move.php'));
    chmod($program, 0755);
    file_put_contents("$work/fog.conf", "## Start of FOG\nfogprogramdir='$work/fog dir'\\''s'\n");
    file_put_contents("$work/bin/sync", "#!/bin/sh\nif [ x-f = \"x\$1\" ]; then\necho \$\$ >$work/child\n"
        . "while [ -e $work/hold ]; do /usr/bin/sleep 0.05; done\nfi\nPATH=/usr/bin:/bin exec sync \"\$@\"\n");
    chmod("$work/bin/sync", 0755);
    // Nothing goes on after the test.
    register_shutdown_function(static function () use ($work): void {
        @unlink("$work/hold");
    });
    return $started;
}

/** Signs in to the sshd as a storage node does. */
function moveSshdSession(string $user, int $port): MoveSshdSsh
{
    $ssh = new MoveSshdSsh();
    if (!FogTestHarness::callStatic('FOG\\Items\\StorageNode', 'openSftp', [$ssh, $user, 'p', '127.0.0.1', $port])) {
        throw new \RuntimeException('no session with the sshd of the test');
    }
    return $ssh;
}

/** Waits until something is true, for a few seconds. */
function moveUntil(callable $is, int $seconds = 20): bool
{
    for ($i = 0; $i < $seconds * 50; ++$i) {
        clearstatcache();
        if ($is()) {
            return true;
        }
        usleep(20000);
    }
    return false;
}
