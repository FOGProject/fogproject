<?php

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\Snapin;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Managers\SnapinManager;
use FOG\Util\RemoteSecret;
use FOG\Util\SyncPathRules;

/** A manual one-shot job and its eventual source-to-local link. */
final class RemoteSnapinPick extends FOGBase
{
    private static function server(int $id, bool $lock = false): array
    {
        return RemotePull::rows('SELECT * FROM remoteServers WHERE rsID=?' . ($lock ? ' FOR UPDATE' : ''), [$id])[0] ?? [];
    }

    private static function proof(array $server): string
    {
        return hash('sha256', serialize([$server['rsURL'], $server['rsPin'], $server['rsTokenCipher']]));
    }

    public static function permissions(int $peer, int $group = 0): void
    {
        if (!FOGService::isMainServer() || Authorization::refuses('remoteserver.edit') || Authorization::refuses('snapin.create')
            || !Authorization::objectInScope('remoteserver', $peer)
            || ($group && !Authorization::objectInScope('storagegroup', $group))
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
            if (Authorization::objectInScope('storagegroup', $id) && self::localMaster($id)) {
                $groups[] = ['id' => $id, 'name' => $row['ngName']];
            }
        }
        return $groups;
    }

    public static function status(int $peer): array
    {
        self::permissions($peer);
        $rows = RemotePull::rows(
            'SELECT rspID,rspSourceID,rspLocalID,rspGroupID,rspState,rspMessage FROM remoteSnapins WHERE rspServerID=?',
            [$peer]
        );
        return array_values(array_filter($rows, static function (array $row): bool {
            return Authorization::objectInScope('storagegroup', (int)$row['rspGroupID'])
                && (!$row['rspLocalID'] || Authorization::objectInScope('snapin', (int)$row['rspLocalID']));
        }));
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
        $parent = dirname($root);
        $filesystem = @stat($root);
        $parentFilesystem = @stat($parent);
        if (!$filesystem || !$parentFilesystem) {
            throw new \RuntimeException(_('The snapin filesystem could not be inspected.'), 409);
        }
        $stage = $filesystem['dev'] === $parentFilesystem['dev']
            ? $parent . '/' . SyncPathRules::SNAPIN_PICK_STAGE . '-' . basename($root)
            : $root . '/' . SyncPathRules::SNAPIN_PICK_STAGE;
        return [$node, $root . '/' . $file, $stage];
    }

    private static function localMaster(int $group): ?StorageNode
    {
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
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)
            || Snapin::fileNamedAtLocation($settings['snapinfileexist'], $settings['storagegroup'], $node)
        ) {
            throw new \RuntimeException(_('A file already exists with this name in the storage group.'), 409);
        }
    }

    public static function queue(int $peer, int $source, array $input): array
    {
        $settings = self::settings($input);
        $group = $settings['storagegroup'];
        self::permissions($peer, $group);
        $server = self::server($peer);
        $entry = (new RemoteSnapinSource($server))->grant($source)['snapin'];
        if ($entry['name'] !== ($input['sourceName'] ?? null) || $entry['sha512'] !== ($input['sourceHash'] ?? null)) {
            throw new \RuntimeException(_('The source has a different name or file. Reload the catalog and review the pick.'), 409);
        }
        if ($entry['hasArguments'] && trim($settings['args']) === '' && trim($settings['rwa']) === ''
            && ($input['noArgs'] ?? '') !== '1') {
            throw new \RuntimeException(_('Enter local arguments or confirm that none are needed.'), 400);
        }
        $argumentsConfirmed = ($input['noArgs'] ?? '') === '1' || trim($settings['args']) !== '' || trim($settings['rwa']) !== '';
        return self::$DB->retryTransaction(static function () use ($peer, $source, $group, $settings, $entry, $server, $argumentsConfirmed): array {
            $current = self::server($peer, true);
            if (!$current || self::proof($server) !== self::proof($current)) {
                throw new \RuntimeException(_('The pairing changed. Review it before picking a snapin.'), 409);
            }
            $link = RemotePull::rows('SELECT * FROM remoteSnapins WHERE rspServerID=? AND rspSourceID=? FOR UPDATE', [$peer, $source])[0] ?? null;
            if ($link && $link['rspState'] !== 'failed') {
                if ($link['rspSourceName'] !== $entry['name'] || $link['rspHash'] !== $entry['sha512']) {
                    throw new \RuntimeException(_('The source has a different name or file. Review the existing pick.'), 409);
                }
                if (!Authorization::objectInScope('storagegroup', (int)$link['rspGroupID'])
                    || ($link['rspLocalID'] && !Authorization::objectInScope('snapin', (int)$link['rspLocalID']))
                ) {
                    throw new \RuntimeException(_('You do not have permission to view this pick.'), 403);
                }
                return ['id' => (int)$link['rspID'], 'state' => $link['rspState']];
            }
            [$node, $path, $directory] = self::target($group, $settings['snapinfileexist']);
            self::free($settings, $node, $path);
            $encoded = RemoteSecret::encrypt(json_encode([
                'fields' => $settings, 'pair' => self::proof($current), 'path' => $path,
                'directory' => $directory, 'node' => (int)$node->get('id'), 'argumentsConfirmed' => $argumentsConfirmed,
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

    private static function assumeUser(int $user, int $peer, int $group): void
    {
        $actor = new User($user);
        if (!$actor->isValid() || $actor->isDisabled()) {
            throw new \RuntimeException(_('The requesting user was disabled or deleted.'), 403);
        }
        self::$FOGUser = $actor;
        Authorization::resetCache();
        SiteScope::forgetCaches();
        self::permissions($peer, $group);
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
        $stage = $config ? $config['directory'] . '/' . $id . '.part' : '';
        $path = $config['path'] ?? '';
        $file = null;
        $committed = $job['rspState'] === 'cleanup';
        try {
            if (!$config || $job['rspState'] !== 'queued') {
                throw new \RuntimeException(_('The previous snapin pick was stopped.'));
            }
            RemotePull::write("UPDATE remoteSnapins SET rspState='running' WHERE rspID=?", [$id]);
            self::assumeUser($actor, $peer, $group);
            [$node, $target, $directory] = self::target($group, $config['fields']['snapinfileexist']);
            $server = self::server($peer);
            if (!$server || self::proof($server) !== $config['pair'] || $target !== $path
                || $directory !== $config['directory'] || (int)$node->get('id') !== $config['node']
            ) {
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
            if (!is_dir($directory) && (!@mkdir($directory, 0700) || !@chmod($directory, 0700))) {
                throw new \RuntimeException(_('The private snapin staging directory could not be created.'));
            }
            $stageDirectory = @lstat($directory);
            if (!$stageDirectory || ($stageDirectory['mode'] & 0177777) !== 040700
                || $stageDirectory['uid'] !== posix_geteuid() || !($file = @fopen($stage, 'x+b'))
            ) {
                throw new \RuntimeException(_('The private snapin staging file could not be created.'));
            }
            RemoteSnapinSource::download($grant, $file);
            self::$DB->transaction(static function () use ($id, $peer, $actor, $group, $config, $node, $path, $stage, $source): void {
                $server = self::server($peer, true);
                if (!$server || self::proof($server) !== $config['pair']) {
                    throw new \RuntimeException(_('The pairing changed during the download.'));
                }
                self::assumeUser($actor, $peer, $group);
                [$master, $target, $stagingDirectory] = self::target($group, $config['fields']['snapinfileexist']);
                if ($target !== $path || $stagingDirectory !== $config['directory']
                    || (int)$master->get('id') !== (int)$node->get('id')
                ) {
                    throw new \RuntimeException(_('The storage master changed during the download.'));
                }
                self::free($config['fields'], $master, $path);
                self::setFileOwnership($stage, dirname($target));
                // link() is atomic and refuses an existing pathname. Keep the
                // staging name as proof of ownership until the DB commit.
                if (!@link($stage, $path)) {
                    throw new \RuntimeException(_('The verified snapin file could not be published without overwriting a file.'));
                }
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
                // Only messages authored by this path are displayed; database
                // messages can contain submitted values and must stay private.
                // class-name consumer: only our plain runtime errors, never database subclasses.
                $message = get_class($error) === \RuntimeException::class ? $error->getMessage() : _('The snapin pick failed.');
                self::cleanup($stage, $path, false);
                RemotePull::write("UPDATE remoteSnapins SET rspState='failed',rspMessage=?,rspSettings=NULL WHERE rspID=?", [$message, $id]);
                self::audit($id, $peer, $actor, 'failed', Audit::FAILED);
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
        if ($committed) {
            self::cleanup($stage, $path, true);
            RemotePull::write("UPDATE remoteSnapins SET rspState='complete',rspSettings=NULL WHERE rspID=?", [$id]);
        }
    }

    private static function cleanup(string $stage, string $path, bool $committed): void
    {
        if ($stage === '' || !is_file($stage) || is_link($stage)) {
            return;
        }
        clearstatcache();
        $from = @lstat($stage);
        $to = @lstat($path);
        if (!$committed && $from && $to && $from['ino'] === $to['ino'] && $from['dev'] === $to['dev']) {
            if (!@unlink($path)) {
                throw new \RuntimeException(_('Could not remove the incomplete snapin file.'));
            }
        }
        if (!@unlink($stage)) {
            throw new \RuntimeException(_('Could not remove the private snapin staging file.'));
        }
    }

    private static function setFileOwnership(string $stage, string $root): void
    {
        $owner = @stat($root);
        $file = @stat($stage);
        if (!$owner || !$file || ($file['uid'] !== $owner['uid'] && !@chown($stage, $owner['uid']))
            || ($file['gid'] !== $owner['gid'] && !@chgrp($stage, $owner['gid']))
            || !@chmod($stage, 0644)
        ) {
            throw new \RuntimeException(_('The verified snapin file could not be prepared for the storage account.'));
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
