<?php
/**
 * Gives every folder a filesystem UUID, for the tests of managed storage
 * pools: StoragePaths::filesystemUuid() asks findmnt, and the filesystem of a
 * test machine can have none (tmpfs, overlay).
 *
 * @param string $dir an existing folder for the stub
 *
 * @return string the UUID
 */
function findmntStub(string $dir): string
{
    file_put_contents($dir . '/findmnt', "#!/bin/sh\necho abcd-1234\n");
    chmod($dir . '/findmnt', 0755);
    putenv('PATH=' . $dir . ':' . getenv('PATH'));
    return 'abcd-1234';
}
