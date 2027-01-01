<?php
/**
 * A storage node that accepts each move (#3128), for the tests of the page and
 * of the API. The pools are folders on the local disk, and nothing is copied: a
 * test writes the state of the job into its row.
 *
 * tests/image-current-move-db.test.php has the copy and every fault of a node.
 *
 * Load it after FogTestHarness::boot().
 */

require_once __DIR__ . '/image-engine-job-ssh.php';

class MoveYesSsh extends IejSsh
{
    public function hasMoveProgram(): bool
    {
        return true;
    }

    public function stopMove(string $token): void
    {
    }

    public function readSmallFile(string $path, int $maxBytes): ?string
    {
        return is_file($path) ? (string)file_get_contents($path) : null;
    }

    public function currentMoveFilesystem(string $one, string $other): bool
    {
        return true;
    }

    public function isSameFolder(string $one, string $other): bool
    {
        return $one === $other;
    }

    public function assertCurrentMoveMounts(string $root, string $folder): void
    {
    }

    public function __call($func, $args)
    {
        return 'sftp_realpath' === $func ? realpath($args[0]) : parent::__call($func, $args);
    }
}
