<?php
/**
 * The world of the tests of ImageMoveJob (#3128): the rig of the engine jobs
 * with two pools on node 1, and what the nodes say about them.
 *
 * Image 1 is at `win11` in pool 51 (n1). A move takes it to pool 52 (n1-extra).
 * tests/image-current-move-db.test.php and
 * tests/image-current-move-sftp-db.test.php use it.
 *
 * A test that requires this file must name FOG_TEST_DSN in its own source and
 * skip before requiring.
 */

require_once __DIR__ . '/image-engine-job-rig.php';
require_once __DIR__ . '/pool-ssh-stub.php';

use FOG\Items\Image;
use FOG\Service\NodeWrites;
use FOG\Util\ImageMoveJob;
use FOG\Util\StoragePaths;
use FOG\Util\StorePlaces;
use FOG\Util\StoreUser;

class MoveRig
{
    const FROM = 51;
    const TO = 52;
    /** @var IejRig */
    public $r;
    /** @var string the two pools */
    public $from;
    /** @var string */
    public $to;
    /** @var string the path of image 1 */
    public $path;
    /** @var string the folder of the stub in place of ssh */
    private $_stub;

    public function __construct(IejRig $r)
    {
        $this->r = $r;
        $this->from = $r->root . '/n1';
        $this->to = $r->root . '/n1-extra';
        NodeWrites::useForTest(null, false);
        $this->_stub = PoolSshStub::installWorld();
        PoolSshStub::useWorld($this->_stub);
    }

    /** Puts everything back: image 1 has three files in the old pool. */
    public function seed(string $path = 'win11'): void
    {
        $r = $this->r;
        foreach (['imageMoveJobs', 'imageVerifications', 'nodeIdentities', 'imageStorePlaces', 'fileDeleteTargets', 'fileDeleteQueue', 'syncPaths'] as $table) {
            $r->sql("DELETE FROM `$table`");
        }
        $r->seed();
        $r->setting(['FOG_UUID' => 'one-1']);
        $this->path = $path;
        $r->db->prepare('UPDATE images SET imagePath = ? WHERE imageID = 1')->execute([$path]);
        mkdir($this->to);
        mkdir($r->root . '/home', 0700);
        $pool = $r->db->prepare('INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpDefault)'
            . ' VALUES (?, ?, ?, ?, ?, ?)');
        $pool->execute([self::FROM, 1, $this->from, $this->from, 'aaaa-1111', 1]);
        $pool->execute([self::TO, 1, $this->to, $this->to, 'bbbb-2222', null]);
        $key = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat('k', 32));
        $r->db->prepare('INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint, niSshHostKeys) VALUES (1, ?, ?, ?)')
            ->execute(['key', hash('sha256', '1'), $key]);
        $r->sql('INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState) VALUES (1, 1, 4, \'verified\')');
        // Each store has an ID, so FOG can tell that nobody else has the folder.
        foreach (['n1' => 1, 'n1-extra' => 1, 'n2' => 2, 'n3' => 3, 'n4' => 4, 'n5' => 5] as $name => $nodeID) {
            $this->store($nodeID, $r->root . "/$name");
        }
        $folder = $this->from . '/' . $path;
        mkdir($folder . '/metadata/empty', 0755, true);
        $r->sql('DELETE FROM imageManifestFiles WHERE imfImageID = 1');
        $row = $r->db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)'
            . ' VALUES (1, 4, ?, ?, ?, NOW())');
        foreach (self::FILES as $name => $text) {
            file_put_contents("$folder/$name", $text);
            touch("$folder/$name", 1700000000);
            $row->execute([$name, strlen($text), hash('sha256', $text)]);
        }
        $this->mounted();
        StoreUser::clear();
    }

    const FILES = ['d1p1.img' => 'Current bytes', 'd1.mbr' => 'boot', 'metadata/layout' => 'Partition layout'];

    /** Gives a folder a store ID, on the disk and on record. */
    public function store(int $nodeID, string $folder): void
    {
        $id = md5($folder);
        file_put_contents("$folder/.fog-store-id", "$id\n");
        StorePlaces::store($nodeID, $folder, $id);
    }

    /**
     * What node 1 says about its pools.
     *
     * @param array|null $folders changes for `from` and `to`, as
     *                            PoolSshStub::folder(). Null: no answer
     * @param array      $more    path => changes, for other folders
     */
    public function mounted(?array $folders = [], array $more = []): void
    {
        $said = null === $folders ? null : $more;
        foreach (null === $folders ? [] : ['from', 'to'] as $side) {
            // The usual free space of the stub is less than a move needs.
            $said[$this->$side] = ($folders[$side] ?? []) + ['size' => '9000000000 1000 8000000000'];
        }
        PoolSshStub::world($this->_stub, $said, [$this->from => 'aaaa-1111', $this->to => 'bbbb-2222']);
    }

    /** How often FOG asked a node about its folders, in this test.
     *
     * @phpstan-impure
     */
    public function asks(): int
    {
        return (int)@filesize($this->_stub . '/starts');
    }

    /** One look of the service. The times of a wait are over, unless told.
     *
     * @phpstan-impure
     */
    public function pass(bool $isSettled = true): string
    {
        if ($isSettled) {
            $this->r->sql('UPDATE imageMoveJobs SET imjStateAt = NOW() - INTERVAL 180 SECOND');
        }
        ImageMoveJob::runAll();
        return $this->state();
    }

    /** Looks until the job has this state, '' for no job. */
    public function until(string $state, int $most = 12): bool
    {
        for ($i = 0; $i < $most && $this->state() !== $state; ++$i) {
            $this->pass();
        }
        return $this->state() === $state;
    }

    /** A new world with a job in this state. */
    public function at(string $state): void
    {
        $this->seed();
        ImageMoveJob::request(1, 1, self::TO);
        if (ImageMoveJob::FAILED === $state) {
            $this->until(ImageMoveJob::STAGED);
            $this->r->sql('UPDATE images SET imageGeneration = 5 WHERE imageID = 1');
        }
        if (!$this->until($state)) {
            throw new \RuntimeException("no job in the state $state: " . $this->state() . ' ' . $this->reason());
        }
    }

    /**
     * @phpstan-impure
     */
    public function state(): string
    {
        return (string)$this->r->one('SELECT imjState FROM imageMoveJobs WHERE imjImageID = 1');
    }

    /**
     * @phpstan-impure
     */
    public function reason(): string
    {
        return (string)$this->r->one('SELECT imjReason FROM imageMoveJobs WHERE imjImageID = 1');
    }

    /**
     * @phpstan-impure
     */
    public function isFenced(): bool
    {
        return 0 < (int)$this->r->one('SELECT COUNT(*) FROM imageOnNode WHERE ionMoving = 1');
    }

    /** The pool that is recorded for image 1 on node 1.
     *
     * @phpstan-impure
     */
    public function pool(): int
    {
        return (int)(StoragePaths::assignedPool(1, 1) ?? self::FROM);
    }

    /** The last audit row of a move, as "type text".
     *
     * @phpstan-impure
     */
    public function audit(): string
    {
        return (string)$this->r->one("SELECT CONCAT(alType, ' ', alText) FROM auditLog WHERE alType LIKE 'image.move.%' ORDER BY alID DESC LIMIT 1");
    }

    /** The private folder of the job, 'new' or 'old'.
     *
     * @phpstan-impure
     */
    public function aside(string $kind): string
    {
        $plan = json_decode((string)$this->r->one('SELECT imjPlan FROM imageMoveJobs WHERE imjImageID = 1'), true);
        return ('new' === $kind ? $this->to : $this->from) . "/.chunks/fog-one-1/move/$plan[token]-$kind";
    }

    /** Does this folder have all files of the image, and no other? */
    public static function isWhole(string $folder): bool
    {
        return self::tree($folder) === self::FILES + ['metadata/empty/' => ''];
    }

    /** Is the copy in the recorded pool whole? */
    public function isRecordedWhole(): bool
    {
        return self::isWhole((self::TO === $this->pool() ? $this->to : $this->from) . '/' . $this->path);
    }

    /**
     * Each file of a folder with its text, and each empty folder.
     *
     * @phpstan-impure
     */
    public static function tree(string $folder, string $below = ''): array
    {
        clearstatcache();
        $names = is_dir($folder) ? array_diff((array)scandir($folder), ['.', '..']) : [];
        if ([] === $names) {
            return '' === $below ? [] : [$below => ''];
        }
        $found = [];
        foreach ($names as $name) {
            $path = "$folder/$name";
            if (is_dir($path) && !is_link($path)) {
                $found += self::tree($path, "$below$name/");
            } else {
                $found[$below . $name] = is_link($path) ? 'link' : (string)file_get_contents($path);
            }
        }
        ksort($found);
        return $found == self::FILES + ['metadata/empty/' => ''] ? self::FILES + ['metadata/empty/' => ''] : $found;
    }

    /** Does an image delete get a refusal? */
    public static function isDeleteRefused(): bool
    {
        try {
            Image::assertNoneMoving([1]);
            return false;
        } catch (\Exception $error) {
            return 409 === $error->getCode();
        }
    }
}
