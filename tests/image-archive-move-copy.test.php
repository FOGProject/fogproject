<?php
/**
 * One real archive-move child copies and verifies one archive generation.
 * Its fixture has an unrelated destination recipe that uses the same chunk.
 */

use FOG\Util\ImageArchiveStore;

if (8 !== PHP_INT_SIZE || !function_exists('posix_geteuid') || 0 === posix_geteuid()) {
    echo "SKIP  the chunk index child needs 64-bit PHP and an unprivileged user\n";
    exit(0);
}

$repo = dirname(__DIR__);
$chunker = $repo . '/packages/web/src/Util/ImageChunker.php';
require_once $chunker;
require_once $repo . '/packages/web/src/Util/ImageArchiveStore.php';

$base = tempnam(sys_get_temp_dir(), 'fog-archive-move-');
if (false === $base || !unlink($base) || !mkdir($base)) {
    throw new \RuntimeException('Cannot create archive fixture');
}

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new \RuntimeException($message);
    }
    echo "PASS  $message\n";
};

try {
    $from = $base . '/from';
    $to = $base . '/to';
    $foreign = $base . '/foreign';
    $uuid = '44360000-0000-4000-8000-000000000001';
    $server = ImageArchiveStore::serverDir($uuid);
    $archive = '.chunks/' . $server;
    $files = ['shared.img' => 'shared archive data', 'directory/new.img' => 'source-only archive data'];
    $expected = [];
    foreach ($files as $name => $bytes) {
        $expected[$name] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }
    foreach ([$from, $to, $foreign] as $root) {
        mkdir($root);
        touch($root . '/.mntcheck');
    }
    mkdir($from . '/' . $archive . '/pending/source.gen4/directory', 0755, true);
    foreach ($files as $name => $bytes) {
        file_put_contents($from . '/' . $archive . '/pending/source.gen4/' . $name, $bytes);
    }
    mkdir($to . '/' . $archive . '/pending/other.gen2', 0755, true);
    file_put_contents($to . '/' . $archive . '/pending/other.gen2/shared.img', $files['shared.img']);
    $source = new ImageArchiveStore($from, $server);
    $target = new ImageArchiveStore($to, $server);
    $other = new ImageArchiveStore($foreign, $server);
    $check($source->ingest($archive . '/pending/source.gen4', 42, 4), 'Create source recipes');
    $check($target->ingest($archive . '/pending/other.gen2', 43, 2), 'Create a destination recipe that shares a chunk');
    $check($other->claim($uuid, '4436-test-other-machine', 'archive-test'), 'Create a foreign owner');

    $move = static function (string $destination, array $manifest, string $targetUuid = '') use ($repo, $chunker, $from, $server, $uuid): array {
        $command = [PHP_BINARY, $repo . '/packages/service/lib/chunk-index.php', $chunker,
            $from, 'archive-move-copy', $server, $uuid, '42', '4', $destination, $targetUuid];
        $log = tmpfile();
        if (false === $log) {
            throw new \RuntimeException('Cannot open archive copy log');
        }
        try {
            $payload = json_encode($manifest, JSON_THROW_ON_ERROR);
            $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes);
            if (!is_resource($proc)) {
                throw new \RuntimeException('Cannot start the archive copy child');
            }
            fwrite($pipes[0], $payload);
            fclose($pipes[0]);
            $status = proc_close($proc);
            rewind($log);
            return [$status, (string)stream_get_contents($log)];
        } finally {
            fclose($log);
        }
    };

    $bad = $expected;
    $bad['shared.img']['sha256'] = str_repeat('0', 64);
    [$status] = $move($to, $bad);
    $check(0 !== $status && null === ImageArchiveStore::readDone($to, $server, 42, 4), 'A wrong manifest publishes no destination recipe');
    [$status, $log] = $move($foreign, $expected);
    $check(0 !== $status && false !== strpos($log, 'archive-test'), 'Refuse a foreign owner and identify it');
    [$status] = $move($from, $expected);
    $check(0 !== $status, 'Refuse the same store as the destination');
    [$status] = $move($to, $expected, $uuid);
    $check(0 !== $status, 'Refuse a destination with a mismatched filesystem UUID');

    $sha = $expected['shared.img']['sha256'];
    $chunk = $archive . '/store/' . substr($sha, 0, 2) . '/' . substr($sha, 2, 2) . '/' . $sha;
    $sourceMarker = file_get_contents($from . '/' . $archive . '/archive/42/4/.done');
    $otherRecipe = file_get_contents($to . '/' . $archive . '/archive/43/2/shared.img.idx');
    file_put_contents($to . '/' . $chunk, str_repeat('x', $expected['shared.img']['size']));
    [$status, $log] = $move($to, $expected);
    $check(0 === $status, 'Copy the missing chunks and recipes' . ('' === trim($log) ? '' : ': ' . trim($log)));
    $check($files['shared.img'] === file_get_contents($to . '/' . $chunk), 'Repair an existing corrupt chunk of the correct length');
    $check($otherRecipe === file_get_contents($to . '/' . $archive . '/archive/43/2/shared.img.idx'), 'Preserve the other recipe using the repaired chunk');

    touch($to . '/' . $chunk, 946684800);
    [$status, $log] = $move($to, $expected);
    clearstatcache(true, $to . '/' . $chunk);
    if (0 !== $status) {
        throw new \RuntimeException(trim($log));
    }
    $check(946684800 === filemtime($to . '/' . $chunk), 'Retry reuses a verified chunk');
    $check($sourceMarker === file_get_contents($from . '/' . $archive . '/archive/42/4/.done')
        && $files['shared.img'] === file_get_contents($from . '/' . $chunk), 'Keep the original recipe and chunk');

    file_put_contents($from . '/' . $chunk, str_repeat('x', $expected['shared.img']['size']));
    [$status] = $move($to, $expected);
    $check(0 !== $status && $files['shared.img'] === file_get_contents($to . '/' . $chunk), 'A corrupt source cannot replace a known-good destination chunk');
} finally {
    $entries = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($base);
}
