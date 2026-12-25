<?php
/**
 * The rig of the tests of ImageEngineJob (#3643): a scratch database, storage
 * nodes that are folders on the local disk, and an SSH session to them that
 * can fail.
 *
 * tests/image-engine-job-request-db.test.php and
 * tests/image-engine-job-run-db.test.php use it.
 *
 * Nodes 1 (the master) and 2 are in storage group 1, node 3 is the master of
 * group 2, node 4 is a disabled one in group 1, and node 5 is in group 3,
 * which image 1 is not in. Image 1 (Win11, folder win11) is in groups 1 and 2,
 * and group 2 has the newest copy. Image 2 is another one, and its name must
 * never be in a text.
 *
 * A test that requires this file must name FOG_TEST_DSN in its own source and
 * skip before requiring.
 */

require_once __DIR__ . '/edit-field-db.php';
require_once __DIR__ . '/bin-read-hook.php';

use FOG\Util\ImageEngineChange;
use FOG\Util\ImageEngineJob;

/**
 * Sets up the rig.
 */
class IejRig
{
    /** @var \PDO the connection of the test */
    public $db;
    /** @var \PDO the connection of the framework */
    public $link;
    /** @var string the folder with a folder n1 to n5 for each node */
    public $root;
    /** @var string the name of the scratch database */
    public $database;
    /** @var string the log of the FOGFileDeleter service */
    public $log;

    /**
     * Boots the framework and makes the database.
     *
     * @param string $label    the name of the test, for the database
     * @param string $database a database that is there, for a child process
     */
    public function __construct(string $label, string $database = '')
    {
        if ('' === $database) {
            $pdo = efdBoot($label);
            $this->database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        } else {
            FogTestHarness::boot($label);
            $this->database = $database;
            $pdo = efdConnect($database);
            efdBind($pdo, $database);
        }
        error_reporting(E_ERROR | E_PARSE);
        require_once __DIR__ . '/image-engine-job-ssh.php';
        $this->link = $pdo;
        // The fixture rows give only the columns that matter here.
        $pdo->exec("SET SESSION sql_mode = ''");
        // As PDODB opens it: a read that is left open breaks the next one.
        $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $this->db = efdConnect($this->database);
        $this->db->exec("SET SESSION sql_mode = ''");
        FogTestHarness::setStatic('FOGBase', 'FOGSSH', new IejSsh());
        FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IejProbe());
        // No node is this server, so each one is asked for its SSH port.
        FogTestHarness::setStatic('FOGBase', 'ips', []);
        $this->root = (string)tempnam(sys_get_temp_dir(), 'iej');
        unlink($this->root);
        mkdir($this->root);
        $this->log = $this->root . '.queue.log';
        FogTestHarness::setStatic('FOGService', 'log', $this->log);
        // The errors that a test causes go to a file, not between the results.
        ini_set('error_log', $this->root . '.log');
        foreach (['', '.log', '.queue.log'] as $suffix) {
            register_shutdown_function('widRemove', $this->root . $suffix);
        }
        if ('' === $database) {
            $this->_fixed();
        }
    }
    /**
     * The rows that no case changes.
     *
     * @return void
     */
    private function _fixed(): void
    {
        $this->sql("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3')");
        $this->sql("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
        $this->sql(
            'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
            . " VALUES (1, 'Everything', 'all')"
        );
        $this->sql("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
        $this->sql("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'secret-host', 1)");
    }
    /**
     * Puts everything back: no file, no job, both images.
     *
     * @return void
     */
    public function seed(): void
    {
        foreach (array_diff(scandir($this->root), ['.', '..']) as $name) {
            widRemove($this->root . '/' . $name);
        }
        foreach ([
            'nfsGroupMembers', 'storageNodePaths', 'images', 'imageGroupAssoc', 'tasks', 'imageManifestFiles',
            'imageArchive', 'imageRestore', 'imageDeploySources', 'imageEngineJobs', 'imageOnNode', 'multicastSessions',
            'remoteImages', 'bootPins', 'contentTransfers', 'auditLog', 'globalSettings', 'deletedObjects', 'fileHashes'
        ] as $table) {
            $this->sql("DELETE FROM `$table`");
        }
        foreach ([1 => [1, 1, 1], 2 => [1, 0, 1], 3 => [2, 1, 1], 4 => [1, 0, 0], 5 => [3, 1, 1]] as $id => $row) {
            $this->addNode($id, ...$row);
        }
        $this->sql(
            'INSERT INTO `images` (`imageID`, `imageName`, `imageDesc`, `imagePath`, `imageSize`, `imageTypeID`,'
            . ' `imagePartitionTypeID`, `imageOSID`, `imageFormat`, `imageCompress`, `imageEnabled`, `imageReplicate`,'
            . ' `imageServerSize`, `imageGeneration`, `imageEngine`, `imageCaptureSettings`, `imageWimIndex`,'
            . ' `imageWimAppliedBytes`) VALUES'
            . " (1, 'Win11', 'kept', 'win11', '100:200', 1, 1, 1, '2', 9, 1, 1, 77, 4, 'partclone', '{\"a\":1}', 3, 9),"
            . " (2, 'secret-image', 'x', 'office', '5:6', 1, 1, 1, '2', 9, 1, 1, 7, 4, 'partclone', '{\"b\":1}', 1, 0)"
        );
        $this->sql(
            'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`, `igaNewest`, `igaNewestSince`)'
            . " VALUES (1, 1, 1, 0, NULL), (1, 2, 0, 1, '2030-01-01 00:00:00'), (2, 1, 1, 1, '2030-01-01 00:00:00')"
        );
        $this->sql(
            'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
            . " VALUES (1, 4, 'd1p1.img', 7, 'x', NOW()), (2, 4, 'd1p1.img', 7, 'x', NOW())"
        );
        $this->sql(
            'INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpExpires`) VALUES'
            . " (1, 'a', 'image', 1, '2099-01-01'), (2, 'b', 'image', 2, '2099-01-01')"
        );
        $this->sql(
            'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`)'
            . " VALUES ('a', 1, 4, 1, 1, '2099-01-01'), ('b', 2, 4, 1, 1, '2099-01-01')"
        );
        $this->setting(['FILEDELETEQUEUEGLOBALENABLED' => '1', 'IMAGEVERIFYGLOBALENABLED' => '1']);
        $this->may('*');
        IejSsh::reset();
        IejProbe::$silent = [];
        file_put_contents($this->log, '');
    }
    /**
     * Adds a storage node and its folder.
     *
     * @param int $id       its ID, and the last number of its address
     * @param int $group    its storage group
     * @param int $isMaster 1 for a master node
     * @param int $enabled  1 for an enabled one
     *
     * @return void
     */
    public function addNode(int $id, int $group, int $isMaster, int $enabled): void
    {
        mkdir($this->root . "/n$id");
        touch($this->root . "/n$id/.mntcheck");
        $this->db->prepare(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
            . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'u', 'p', 10)"
        )->execute([
            $id, "node$id", $group, (string)$isMaster, $this->root . "/n$id", $this->root . "/n$id",
            (string)$enabled, "10.0.0.$id"
        ]);
    }
    /**
     * Runs statements.
     *
     * @param string ...$statements the SQL of each
     *
     * @return void
     */
    public function sql(string ...$statements): void
    {
        array_map([$this->db, 'exec'], $statements);
    }
    /**
     * Reads one value.
     *
     * @param string $query the SQL
     *
     * @return mixed
     *
     * @phpstan-impure
     */
    public function one(string $query)
    {
        return $this->db->query($query)->fetchColumn();
    }
    /**
     * Changes a storage node.
     *
     * @param int    $id  the node
     * @param string $set the columns, as SQL
     *
     * @return void
     */
    public function node(int $id, string $set): void
    {
        $this->sql("UPDATE `nfsGroupMembers` SET $set WHERE `ngmID` = $id");
    }
    /**
     * Stores settings, and forgets the ones that were read.
     *
     * @param array $values key => value
     *
     * @return void
     */
    public function setting(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->db->prepare('DELETE FROM `globalSettings` WHERE `settingKey` = ?')->execute([$key]);
            $this->db->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')
                ->execute([$key, $value]);
        }
        FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    }
    /**
     * Sets what the signed-in user may do. Without storagenode.view every
     * storage node is hidden from them.
     *
     * @param string ...$permissions the permissions, '*' for all
     *
     * @return void
     */
    public function may(string ...$permissions): void
    {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
    }
    /**
     * Writes files below the root folder, each with its folder.
     *
     * @param string ...$files such as n1/win11/d1p1.img
     *
     * @return void
     */
    public function put(string ...$files): void
    {
        foreach ($files as $file) {
            $file = $this->root . '/' . $file;
            is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
            file_put_contents($file, 'x');
        }
    }
    /**
     * Is there anything at this path?
     *
     * @param string $path below the root folder
     *
     * @return bool
     *
     * @phpstan-impure
     */
    public function has(string $path): bool
    {
        clearstatcache();
        return file_exists($this->root . '/' . $path);
    }
    /**
     * Adds an archived generation of image 1.
     *
     * @param int    $generation its number
     * @param int    $nodeID     its storage node
     * @param string $state      iaState
     * @param int    $protected  1 for a protected one
     *
     * @return void
     */
    public function archive(int $generation, int $nodeID = 1, string $state = 'archived', int $protected = 0): void
    {
        $this->sql(
            'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaProtected`)'
            . " VALUES (1, $generation, $nodeID, '$state', $protected)"
        );
        $this->sql(
            'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
            . " VALUES (1, $generation, 'd1p1.img', 7, 'x', NOW())"
        );
    }
    /**
     * A call of a method of this rig that waits: a step for a table of cases.
     *
     * @param string $method the method, such as put, sql or archive
     *
     * @return \Closure it takes the arguments, and gives the step
     */
    public function step(string $method): \Closure
    {
        return function (...$of) use ($method): \Closure {
            return function () use ($method, $of): void {
                $this->$method(...$of);
            };
        };
    }
    /**
     * Several steps as one.
     *
     * @param callable ...$steps the steps, in order
     *
     * @return \Closure
     */
    public static function steps(callable ...$steps): \Closure
    {
        return static function () use ($steps): void {
            foreach ($steps as $step) {
                $step();
            }
        };
    }
    /**
     * Every row that a refusal must not change.
     *
     * @return array table => rows
     *
     * @phpstan-impure
     */
    public function world(): array
    {
        $all = [];
        foreach ([
            'images', 'imageGroupAssoc', 'imageManifestFiles', 'imageArchive', 'bootPins', 'contentTransfers',
            'imageEngineJobs', 'hosts', 'auditLog'
        ] as $table) {
            $all[$table] = $this->db->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $all;
    }
    /**
     * The row of image 1.
     *
     * @return array column => value, as text
     *
     * @phpstan-impure
     */
    public function image(): array
    {
        return array_map(static function ($value) {
            return null === $value ? null : (string)$value;
        }, $this->db->query('SELECT * FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_ASSOC));
    }
    /**
     * The job of image 1, with its JSON decoded.
     *
     * @return array|null null for none
     *
     * @phpstan-impure
     */
    public function job(): ?array
    {
        $row = $this->db->query('SELECT * FROM `imageEngineJobs` WHERE `iejImageID` = 1')->fetch(\PDO::FETCH_ASSOC);
        if (false === $row) {
            return null;
        }
        $row['iejPlaces'] = json_decode($row['iejPlaces'], true);
        $row['iejReason'] = json_decode((string)$row['iejReason'], true);
        return $row;
    }
    /**
     * The state of the place of each node in the job.
     *
     * @return array node ID => state, the first node for a place of more
     *
     * @phpstan-impure
     */
    public function places(): array
    {
        $states = [];
        foreach ($this->job()['iejPlaces'] ?? [] as $place) {
            $states[$place['nodeIDs'][0]] = $place['state'];
        }
        return $states;
    }
    /**
     * The state of the job and its reason, as 'state code node what'.
     *
     * @return string '' for no job
     *
     * @phpstan-impure
     */
    public function now(): string
    {
        $job = $this->job();
        if (null === $job) {
            return '';
        }
        $reason = $job['iejReason'] ?? [];
        return rtrim(implode(' ', [
            $job['iejState'],
            $reason['code'] ?? '-',
            ($reason['nodeID'] ?? 0) ?: '',
            str_replace($this->root . '/', '', $reason['what'] ?? '')
        ]));
    }
    /**
     * What a call answers, or 'code text' of what it throws.
     *
     * @param callable $call the call
     *
     * @return mixed
     */
    public function ask(callable $call)
    {
        try {
            return $call();
        } catch (\Exception $e) {
            return $e->getCode() . ' ' . $e->getMessage();
        }
    }
    /**
     * The preview of image 1 with its data.
     *
     * @return array|string as ask()
     *
     * @phpstan-impure
     */
    public function preview()
    {
        return $this->ask(static function () {
            return ImageEngineChange::preview(1, true);
        });
    }
    /**
     * Asks for a job for image 1.
     *
     * @param string|null $token  the token, null for that of a new preview
     * @param string      $engine the engine
     *
     * @return array|string as ask()
     *
     * @phpstan-impure
     */
    public function request(?string $token = null, string $engine = 'wim')
    {
        $token = $token ?? ($this->preview()['token'] ?? '');
        return $this->ask(static function () use ($token, $engine) {
            return ImageEngineJob::request(1, $engine, $token);
        });
    }
    /**
     * Calls one of view(), retry() and cancel() for image 1.
     *
     * @param string $method the method
     *
     * @return array|string|null as ask()
     *
     * @phpstan-impure
     */
    public function call(string $method)
    {
        return $this->ask(static function () use ($method) {
            return ImageEngineJob::$method(1);
        });
    }
    /**
     * Runs one pass of the service, and forgets what the last one did.
     *
     * @return string|null as ask()
     *
     * @phpstan-impure
     */
    public function pass()
    {
        IejSsh::$hosts = IejSsh::$deletes = [];
        IejSsh::$closes = 0;
        return $this->ask([ImageEngineJob::class, 'runAll']);
    }
    /**
     * Makes the time since every place was clean longer. The clock is that of
     * the database, so the row moves.
     *
     * @param int $seconds how long ago
     *
     * @return void
     */
    public function settled(int $seconds = 121): void
    {
        $this->sql("UPDATE `imageEngineJobs` SET `iejCleaned` = NOW() - INTERVAL $seconds SECOND WHERE `iejCleaned` IS NOT NULL");
    }
    /**
     * The audit rows of the changes.
     *
     * @return array[] each type, outcome, actor, source, permission, text
     *
     * @phpstan-impure
     */
    public function audits(): array
    {
        return $this->db->query(
            'SELECT `alType`, `alOutcome`, `alCreatedBy`, `alAuthSource`, `alPermission`, `alText` FROM `auditLog`'
            . " WHERE `alType` LIKE 'image.engine.%' ORDER BY `alID`"
        )->fetchAll(\PDO::FETCH_NUM);
    }
    /**
     * Makes a statement fail, until the work is done.
     *
     * @param string   $verb  INSERT, UPDATE or DELETE
     * @param string   $table the table
     * @param string   $when  the condition, as SQL
     * @param callable $work  what runs in that time
     *
     * @return mixed what the work returns
     */
    public function failing(string $verb, string $table, string $when, callable $work)
    {
        $this->sql(
            "CREATE TRIGGER `iej_no` BEFORE $verb ON `$table` FOR EACH ROW BEGIN IF $when THEN"
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF; END"
        );
        try {
            return $work();
        } finally {
            $this->sql('DROP TRIGGER `iej_no`');
        }
    }
    /**
     * Runs work while another connection holds the lock of image 1.
     *
     * @param callable $work what runs in that time
     *
     * @return mixed what the work returns
     */
    public function busy(callable $work)
    {
        // Written out: a rename in one place would let a capture and a job
        // run at the same time.
        $name = $this->db->quote('fog_landing_' . md5($this->database . '|image|1'));
        $this->one("SELECT GET_LOCK($name, 0)");
        try {
            return $work();
        } finally {
            $this->one("SELECT RELEASE_LOCK($name)");
        }
    }
}
