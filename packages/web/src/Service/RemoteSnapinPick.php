<?php

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Exception\DuplicateKey;
use FOG\Exception\SnapinFileProtected;
use FOG\Items\RecycleBin;
use FOG\Items\Snapin;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Managers\SnapinManager;
use FOG\Util\RemoteSecret;
use FOG\Util\StoragePools;
use FOG\Util\SyncPathRules;

/**
 * A manual one-shot job and its eventual source-to-local link.
 *
 * The worker runs as root, and the storage account owns the snapin folder. So
 * root opens, changes and removes nothing there: the child of the image pull
 * (FOGSyncReplicator/imagepull.php) does that as the storage account.
 */
final class RemoteSnapinPick extends FOGBase
{
    /**
     * Makes the image pull whose child writes the file: fn(): ImagePull. Null
     * uses the one of this machine. A test sets it.
     *
     * @var callable|null
     */
    public static $puller = null;

    private static function server(int $id, bool $lock = false): array
    {
        return RemotePull::rows('SELECT * FROM remoteServers WHERE rsID=?' . ($lock ? ' FOR UPDATE' : ''), [$id])[0] ?? [];
    }

    private static function proof(array $server): string
    {
        return hash('sha256', serialize([$server['rsURL'], $server['rsPin'], $server['rsTokenCipher']]));
    }

    /** The pairing, when it is on and is still the one of the request. */
    private static function paired(int $peer, string $proof, string $changed, bool $lock = false): array
    {
        $server = self::server($peer, $lock);
        if ($server && (int)$server['rsEnabled'] !== 1) {
            throw new \RuntimeException(_('The pairing is turned off.'), 409);
        }
        if (!$server || self::proof($server) !== $proof) {
            throw new \RuntimeException($changed, 409);
        }
        return $server;
    }

    /** It does not ask about the storage group: target() refuses a hidden one. */
    public static function permissions(int $peer): void
    {
        if (!FOGService::isMainServer() || Authorization::refuses('remoteserver.edit') || Authorization::refuses('snapin.create')
            || !Authorization::objectInScope('remoteserver', $peer)
        ) {
            throw new \RuntimeException(_('You do not have permission to pick this snapin into this storage group.'), 403);
        }
    }

    public static function catalog(int $peer, int $after): array
    {
        self::permissions($peer);
        return (new RemoteSnapinSource(self::server($peer)))->catalog($after);
    }

    public static function groups(): array
    {
        $groups = [];
        foreach (RemotePull::rows('SELECT ngID,ngName FROM nfsGroups ORDER BY ngName') as $row) {
            $id = (int)$row['ngID'];
            if (self::localMaster($id)) {
                $groups[] = ['id' => $id, 'name' => $row['ngName']];
            }
        }
        return $groups;
    }

    public static function status(int $peer): array
    {
        self::permissions($peer);
        $rows = RemotePull::rows(
            'SELECT rspID,rspSourceID,rspSourceName,rspHash,rspLocalID,sName,rspGroupID,rspState,rspMessage'
            . ' FROM remoteSnapins LEFT JOIN snapins ON sID=rspLocalID WHERE rspServerID=?',
            [$peer]
        );
        $rows = array_values(array_filter($rows, static function (array $row): bool {
            return Authorization::objectInScope('storagegroup', (int)$row['rspGroupID'])
                && (!$row['rspLocalID'] || Authorization::objectInScope('snapin', (int)$row['rspLocalID']));
        }));
        // A stored message can name the folder of the master node (#4174).
        foreach ($rows as &$row) {
            if (null !== StoragePools::hiddenGroup([(int)$row['rspGroupID']])) {
                $row['rspMessage'] = '';
            }
        }
        unset($row);
        // The current name of a local snapin is for a user who can view it.
        // Nothing is refused here, so nothing goes in the audit log.
        if (!Authorization::can('snapin.view')) {
            foreach ($rows as &$row) {
                $row['sName'] = '';
            }
            unset($row);
        }
        return $rows;
    }

    private static function settings(array $input): array
    {
        $name = trim((string)($input['name'] ?? ''));
        $file = trim((string)($input['file'] ?? ''));
        $group = (int)($input['group'] ?? 0);
        $type = (string)($input['type'] ?? '');
        $run = trim((string)($input['run'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200 || $file === '' || strlen($file) > 255
            || strpbrk($file, '/\\') !== false || $group < 1 || !in_array($type, ['0', '1'], true)
            || $run === '' || mb_strlen($run) > 245 || mb_strlen((string)($input['rwa'] ?? '')) > 200
        ) {
            throw new \RuntimeException(_('Enter a name, plain file name, storage group, snapin type and run-with program.'), 400);
        }
        // Snapin::save() refuses it too, but only after the download.
        if (SyncPathRules::hasControlChar($name)) {
            throw new \RuntimeException(
                sprintf(_('The snapin name %s has a control character.'), addcslashes($name, "\0..\37\177")),
                400
            );
        }
        return [
            'snapin' => $name, 'snapinfileexist' => Snapin::sanitizeSnapinFileName($file),
            'storagegroup' => $group, 'packtype' => $type, 'rw' => $run,
            'args' => (string)($input['args'] ?? ''), 'rwa' => (string)($input['rwa'] ?? ''),
            'os' => (string)($input['os'] ?? ''),
            'toReplicate' => '1',
        ];
    }

    private static function target(int $group, string $file): array
    {
        $node = self::localMaster($group);
        $root = $node ? realpath((string)$node->get('snapinpath')) : false;
        if ($root === false || $root === '/' || !is_dir($root)) {
            throw new \RuntimeException(_('The storage group needs a local master with a snapin directory.'), 409);
        }
        return [$node, $root . '/' . $file];
    }

    /**
     * The master node of a group on this machine. A group that the user cannot
     * see, or whose master node the user cannot see, reads as a missing one
     * (#4174).
     */
    private static function localMaster(int $group): ?StorageNode
    {
        if (null !== StoragePools::hiddenGroup([$group])) {
            return null;
        }
        $ids = RemotePull::rows(
            'SELECT ngmID FROM nfsGroupMembers WHERE ngmGroupID=? AND ngmIsMasterNode=? AND ngmIsEnabled=? ORDER BY ngmID',
            [$group, '1', '1']
        );
        $local = self::getIPAddress();
        foreach ($ids as $row) {
            $id = (int)$row['ngmID'];
            $node = new StorageNode($id);
            if ($node->isValid() && Authorization::objectInScope('storagenode', $id)
                && in_array(self::resolveHostname((string)$node->get('ip')), $local, true)
            ) {
                return $node;
            }
        }
        return null;
    }

    private static function free(array $settings, $node, string $path): void
    {
        if ((new SnapinManager())->exists($settings['snapin'])) {
            throw new \RuntimeException(_('A snapin already exists with this name!'), 409);
        }
        try {
            // Before the look at the disk: a snapin in Recently Deleted keeps
            // its file, and its refusal says what to do (#3910). When that
            // file is gone, a restore would run the picked one.
            Snapin::assertFileFree($settings['snapinfileexist'], $settings['storagegroup'], $node, 'file');
            clearstatcache(true, $path);
            $taken = file_exists($path) || is_link($path);
        } catch (DuplicateKey $e) {
            $taken = true;
        }
        if ($taken) {
            throw new \RuntimeException(_('A file already exists with this name in the storage group.'), 409);
        }
    }

    public static function queue(int $peer, int $source, array $input): array
    {
        $settings = self::settings($input);
        $group = $settings['storagegroup'];
        self::permissions($peer);
        $server = self::server($peer);
        $entry = (new RemoteSnapinSource($server))->grant($source)['snapin'];
        // FOG trims each posted value, so the name of the source loses its outer
        // spaces here too (#4397).
        if (trim($entry['name']) !== trim((string)($input['sourceName'] ?? '')) || $entry['sha512'] !== ($input['sourceHash'] ?? null)) {
            throw new \RuntimeException(_('The source has a different name or file. Reload the catalog and review the pick.'), 409);
        }
        if ($entry['hasArguments'] && trim($settings['args']) === '' && trim($settings['rwa']) === ''
            && ($input['noArgs'] ?? '') !== '1') {
            throw new \RuntimeException(_('Enter local arguments or confirm that none are needed.'), 400);
        }
        $argumentsConfirmed = ($input['noArgs'] ?? '') === '1' || trim($settings['args']) !== '' || trim($settings['rwa']) !== '';
        return self::$DB->retryTransaction(static function () use ($peer, $source, $group, $settings, $entry, $server, $argumentsConfirmed): array {
            $current = self::paired($peer, self::proof($server), _('The pairing changed. Review it before picking a snapin.'), true);
            $link = RemotePull::rows('SELECT * FROM remoteSnapins WHERE rspServerID=? AND rspSourceID=? FOR UPDATE', [$peer, $source])[0] ?? null;
            if ($link && $link['rspState'] !== 'failed') {
                if ($link['rspSourceName'] !== $entry['name'] || $link['rspHash'] !== $entry['sha512']) {
                    throw new \RuntimeException(
                        'complete' === $link['rspState']
                            ? _('Changed on the remote server. Delete the local snapin to pick it again.')
                            : _('The source has a different name or file. Wait until the running pick ends.'),
                        409
                    );
                }
                if (!Authorization::objectInScope('storagegroup', (int)$link['rspGroupID'])
                    || ($link['rspLocalID'] && !Authorization::objectInScope('snapin', (int)$link['rspLocalID']))
                ) {
                    throw new \RuntimeException(_('You do not have permission to view this pick.'), 403);
                }
                return ['id' => (int)$link['rspID'], 'state' => $link['rspState']];
            }
            [$node, $path] = self::target($group, $settings['snapinfileexist']);
            self::free($settings, $node, $path);
            $encoded = RemoteSecret::encrypt(json_encode([
                'fields' => $settings, 'pair' => self::proof($current), 'path' => $path,
                'node' => (int)$node->get('id'), 'argumentsConfirmed' => $argumentsConfirmed,
            ], JSON_THROW_ON_ERROR));
            $user = (int)self::$FOGUser->get('id');
            if ($link) {
                RemotePull::write('DELETE FROM remoteSnapins WHERE rspID=?', [(int)$link['rspID']]);
            }
            RemotePull::write(
                'INSERT INTO remoteSnapins (rspServerID,rspSourceID,rspSourceName,rspHash,rspSize,rspUserID,rspGroupID,rspSettings,rspState)'
                . " VALUES (?,?,?,?,?,?,?,?,'queued')",
                [$peer, $source, $entry['name'], $entry['sha512'], $entry['size'], $user, $group, $encoded]
            );
            $id = (int)self::$DB->link()->lastInsertId();
            if (!self::audit($id, $peer, $user, 'queued', Audit::ALLOWED)) {
                throw new \RuntimeException(_('The remote snapin pick could not be audited.'));
            }
            return ['id' => $id, 'state' => 'queued'];
        });
    }

    private static function audit(int $job, int $peer, int $user, string $state, string $outcome): bool
    {
        return (bool)Audit::recordAside([
            'type' => 'remote.snapin.pick', 'subjectType' => 'remoteserver', 'subjectID' => $peer,
            'createdBy' => (new User($user))->get('name') ?: '#' . $user,
            'authSource' => 'worker', 'permission' => 'remoteserver.edit',
            'outcome' => $outcome, 'text' => sprintf('Snapin pick %d: %s', $job, $state),
        ]);
    }

    public static function hasDue(): bool
    {
        return (bool)RemotePull::rows("SELECT rspID FROM remoteSnapins WHERE rspState IN ('queued','running','cleanup') LIMIT 1");
    }

    /**
     * A disabled pick may copy its verified file to its own group's nodes.
     * Leave unrelated disabled snapins and inter-group copies to the normal rules.
     */
    public static function disabledCopiesInGroup(int $group): array
    {
        if (!FOGService::isMainServer() || !DatabaseManager::getColumns('remoteSnapins', 'rspLocalID')) {
            return [];
        }
        return array_map('intval', array_column(RemotePull::rows(
            'SELECT rspLocalID FROM remoteSnapins JOIN snapins ON sID=rspLocalID'
            . ' JOIN snapinGroupAssoc ON sgaSnapinID=sID AND sgaStorageGroupID=rspGroupID AND sgaPrimary=1'
            . " WHERE rspGroupID=? AND rspState='complete' AND sEnabled=0 AND sReplicate=1",
            [$group]
        ), 'rspLocalID'));
    }

    private static function assumeUser(int $user, int $peer): void
    {
        $actor = new User($user);
        if (!$actor->isValid() || $actor->isDisabled()) {
            throw new \RuntimeException(_('The requesting user was disabled or deleted.'), 403);
        }
        self::$FOGUser = $actor;
        Authorization::resetCache();
        SiteScope::forgetCaches();
        self::permissions($peer);
    }

    /** One cycle under a connection-scoped lock, also used to recover stopped jobs. */
    public static function runOne(): void
    {
        if (!FOGService::isMainServer()) {
            return;
        }
        $key = 'fog-snapin-pick-' . substr(hash('sha256', (string)self::$DB->link()->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        if (!(int)array_values(RemotePull::rows('SELECT GET_LOCK(?,0)', [$key])[0])[0]) {
            return;
        }
        $previous = self::$FOGUser;
        try {
            $job = RemotePull::rows("SELECT * FROM remoteSnapins WHERE rspState IN ('running','cleanup','queued') ORDER BY rspState='queued',rspID LIMIT 1")[0] ?? null;
            if ($job) {
                self::runJob($job);
            }
            self::sweep();
        } finally {
            self::$FOGUser = $previous;
            Authorization::resetCache();
            SiteScope::forgetCaches();
            RemotePull::rows('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }

    private static function runJob(array $job): void
    {
        $id = (int)$job['rspID'];
        $peer = (int)$job['rspServerID'];
        $actor = (int)$job['rspUserID'];
        $group = (int)$job['rspGroupID'];
        $config = json_decode(RemoteSecret::decrypt($job['rspSettings']) ?? '', true);
        $path = $config['path'] ?? '';
        $child = null;
        $committed = $job['rspState'] === 'cleanup';
        try {
            if (!$config || $job['rspState'] !== 'queued') {
                throw new \RuntimeException(_('The previous snapin pick was stopped.'));
            }
            RemotePull::write("UPDATE remoteSnapins SET rspState='running' WHERE rspID=?", [$id]);
            self::assumeUser($actor, $peer);
            [$node, $target] = self::target($group, $config['fields']['snapinfileexist']);
            $server = self::paired($peer, $config['pair'], _('The pairing or storage master changed.'));
            if ($target !== $path || (int)$node->get('id') !== $config['node']) {
                throw new \RuntimeException(_('The pairing or storage master changed.'));
            }
            self::free($config['fields'], $node, $path);
            $grant = (new RemoteSnapinSource($server))->grant((int)$job['rspSourceID']);
            $source = $grant['snapin'];
            if ($source['name'] !== $job['rspSourceName'] || $source['sha512'] !== $job['rspHash'] || $source['size'] !== (int)$job['rspSize']) {
                throw new \RuntimeException(_('The source has a different name or file. Review the pick.'));
            }
            if ($source['hasArguments'] && !$config['argumentsConfirmed']) {
                throw new \RuntimeException(_('Enter local arguments or confirm that none are needed.'));
            }
            $child = self::puller();
            $child->snapinStart($config['fields']['snapin'], ['snapin' => [
                'root' => dirname($path), 'id' => $id, 'file' => basename($path),
                'size' => $source['size'], 'sha512' => $source['sha512'],
            ]]);
            self::answer($child, 'ready', dirname($path));
            RemoteSnapinSource::download($grant, [$child, 'snapinSend']);
            self::answer($child, 'wrote', dirname($path));
            // Before the transaction: its reads would not see a row that the
            // delete worker takes meanwhile. The name is checked first: a
            // refused pick must leave the old delete in the queue.
            self::free($config['fields'], $node, $path);
            Snapin::takeBackDeletes([basename($path)], $group, $node);
            self::$DB->transaction(static function () use ($id, $peer, $actor, $group, $config, $node, $path, $child, $source): void {
                self::paired($peer, $config['pair'], _('The pairing changed during the download.'), true);
                self::assumeUser($actor, $peer);
                [$master, $target] = self::target($group, $config['fields']['snapinfileexist']);
                if ($target !== $path || (int)$master->get('id') !== (int)$node->get('id')) {
                    throw new \RuntimeException(_('The storage master changed during the download.'));
                }
                self::free($config['fields'], $master, $path);
                // The child links the file, which refuses an existing name.
                // The staging name stays until the commit: it proves which
                // published file is ours.
                $child->snapinSend(json_encode(['publish' => true]) . "\n");
                self::answer($child, 'published', dirname($path));
                $snapin = Snapin::uploadAndCreate($config['fields'], [], $source);
                RemotePull::write("UPDATE remoteSnapins SET rspLocalID=?,rspState='cleanup' WHERE rspID=?", [(int)$snapin->get('id'), $id]);
                if (!self::audit($id, $peer, $actor, 'complete', Audit::ALLOWED)) {
                    throw new \RuntimeException(_('The snapin pick could not be audited.'));
                }
            });
            $committed = true;
        } catch (\Throwable $error) {
            if (!$committed) {
                self::logFailure($error);
                // The answer to a COMMIT can get lost, so the row says what
                // happened. The lock waits for a commit that still runs. A
                // failed read leaves every file to the next pass. A row that
                // is gone (a deleted pairing) leaves them to sweep().
                $row = RemotePull::rows('SELECT rspState FROM remoteSnapins WHERE rspID=? FOR UPDATE', [$id])[0] ?? null;
                if (!$row) {
                    return;
                }
                $committed = $row['rspState'] === 'cleanup';
            }
            if (!$committed) {
                // Only messages authored by this path are displayed; database
                // messages can contain submitted values and must stay private.
                // class-name consumer: only our plain runtime errors, never database subclasses.
                $message = get_class($error) === \RuntimeException::class ? $error->getMessage() : _('The snapin pick failed.');
                if ($error instanceof SnapinFileProtected) {
                    // Its own text can name a snapin that not every reader of
                    // this job may see (#3910).
                    $message = _('A snapin in Recently Deleted needs this file name, or FOG deletes an old file of this name now. Delete the snapin there for good, use another file name, or try again later. If the check failed, the FOG error log has the cause.');
                }
                if ($child) {
                    $child->snapinEnd();
                }
                if ($path !== '') {
                    self::drop(dirname($path), $id, [basename($path)]);
                }
                RemotePull::write(
                    "UPDATE remoteSnapins SET rspState='failed',rspMessage=?,rspSettings=NULL WHERE rspID=?",
                    [mb_substr($message, 0, 255), $id]
                );
                self::audit($id, $peer, $actor, 'failed', Audit::FAILED);
            }
        } finally {
            if ($child) {
                $child->snapinEnd();
            }
        }
        if ($committed) {
            if ($path !== '') {
                self::drop(dirname($path), $id, []);
            }
            RemotePull::write("UPDATE remoteSnapins SET rspState='complete',rspSettings=NULL WHERE rspID=?", [$id]);
        }
    }

    private static function puller(): ImagePull
    {
        return self::$puller ? (self::$puller)() : FOGService::imagePull(static function (string $line): void {
        });
    }

    /** Reads one answer of the child, or throws the reason it gives instead. */
    private static function answer(ImagePull $child, string $want, string $root): array
    {
        $reply = $child->snapinRead();
        if (isset($reply[$want])) {
            return $reply;
        }
        if (isset($reply['taken'])) {
            throw new \RuntimeException(_('The verified snapin file could not be published without overwriting a file.'));
        }
        if (is_array($reply['nospace'] ?? null)) {
            throw new \RuntimeException(sprintf(
                _('Not enough free space on %1$s for the pull: it needs %2$s and %3$s is free'),
                addcslashes($root, "\0..\37\177"),
                self::formatByteSize((int)($reply['nospace']['need'] ?? 0) + ImagePull::FREE_RESERVE),
                self::formatByteSize((int)($reply['nospace']['free'] ?? 0))
            ));
        }
        throw new \RuntimeException(sprintf(
            _('The snapin file could not be stored: %s'),
            (string)($reply['failed'] ?? 'an unexpected reply')
        ));
    }

    /** One message to a child of its own, and its one answer. */
    private static function ask(string $root, array $message, string $want): array
    {
        $child = self::puller();
        try {
            $child->snapinStart('', $message);
            return self::answer($child, $want, $root);
        } finally {
            $child->snapinEnd();
        }
    }

    /** Whether a snapin folder has the staging folder of a pick. */
    private static function staged(string $root): bool
    {
        $stage = $root . '/' . SyncPathRules::SNAPIN_PICK_STAGE;
        clearstatcache(true, $stage);
        return @lstat($stage) !== false;
    }

    /**
     * Removes the staged file of a job, and those of $files that are the same
     * file. It throws when they stay, so the job is tried again.
     */
    private static function drop(string $root, int $id, array $files): void
    {
        if (self::staged($root)) {
            self::ask($root, ['snapindrop' => ['root' => $root, 'id' => $id, 'files' => $files]], 'done');
        }
    }

    /**
     * Removes what a stopped worker left of a job that has no row: a deleted
     * pairing takes its jobs with it. The caller holds the worker lock.
     */
    private static function sweep(): void
    {
        $seen = [];
        foreach (RemotePull::rows('SELECT ngmHostname,ngmSnapinPath FROM nfsGroupMembers') as $node) {
            $root = (string)$node['ngmSnapinPath'] === '' ? false : realpath($node['ngmSnapinPath']);
            if ($root === false || isset($seen[$root]) || !self::staged($root)
                || !in_array(self::resolveHostname((string)$node['ngmHostname']), self::getIPAddress(), true)
            ) {
                continue;
            }
            $seen[$root] = true;
            foreach (self::ask($root, ['snapinleft' => ['root' => $root]], 'left')['left'] as $left) {
                if (RemotePull::rows('SELECT rspID FROM remoteSnapins WHERE rspID=?', [(int)$left['id']])) {
                    continue;
                }
                // A file that any snapin names stays, wherever that snapin is,
                // and so does one that a snapin in Recently Deleted needs.
                self::drop($root, (int)$left['id'], array_values(array_filter(
                    $left['files'],
                    static fn (string $file): bool => !RemotePull::rows(
                        "SELECT sID FROM snapins WHERE sFilePath=? OR sFilePath LIKE CONCAT('%/',?) LIMIT 1",
                        [$file, $file]
                    ) && !self::binNeeds($file)
                )));
            }
        }
    }

    /**
     * Whether a snapin in Recently Deleted needs the file (#3910). Yes when
     * nobody can tell: a file too many is better than a restore without one.
     */
    private static function binNeeds(string $file): bool
    {
        $needs = [];
        try {
            return RecycleBin::itemNeedsPath('snapin', $file, $needs, false);
        } catch (\Throwable $e) {
            self::logFault(sprintf('Check of Recently Deleted for the snapin file %s: %s', $file, $e->getMessage()));
            return true;
        }
    }

    public static function logFailure(\Throwable $error): void
    {
        // class-name consumer: log only the exception type, never its message or trace.
        $type = get_class($error);
        if (strpos($type, '@') !== false) {
            $type = 'anonymous exception';
        }
        self::logFault(sprintf('Remote snapin worker failed (%s).', $type));
    }
}
