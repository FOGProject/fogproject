<?php
/**
 * The classes of the remote pull database tests that extend FOG classes.
 *
 * Included by rpfBoot() in tests/lib/remote-pull-fixture.php after the test
 * harness has booted, because a class that extends a FOG class cannot be
 * declared before the autoloader exists. Not a test.
 */

use FOG\Service\ImagePull;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\RemotePull;

/**
 * The real remote source with a watch on the task check.
 */
class RpfSource extends ImagePullRemoteSource
{
    /** @var callable|null fn(int $imageID): ?bool replaces the answer when it returns non-null */
    public static $taskHook = null;
    /** @var list<int> the images' imageEnabled at each task check */
    public static $enabledAtCheck = [];
    /** @var callable|null fn() called after the gate, before a finished pull is recorded */
    public static $doneHook = null;

    /**
     * Forgets the recorded checks.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$enabledAtCheck = [];
    }

    public function done(int $generation, array $files, array $stats): string
    {
        if (null !== self::$doneHook) {
            (self::$doneHook)();
        }
        return parent::done($generation, $files, $stats);
    }

    protected function taskActive(int $imageID): bool
    {
        $row = RemotePull::rows('SELECT `imageEnabled` FROM `images` WHERE `imageID` = :i', [':i' => $imageID]);
        self::$enabledAtCheck[] = (int)($row[0]['imageEnabled'] ?? -1);
        if (null !== self::$taskHook) {
            $answer = (self::$taskHook)($imageID);
            if (null !== $answer) {
                return (bool)$answer;
            }
        }
        return parent::taskActive($imageID);
    }
}

/**
 * The real pass with the machine's own lookups replaced: the master is the
 * fixture node, and the token needs no key file.
 */
class RpfRemote extends RemotePull
{
    /** @var object|null the local master node */
    public static $master = null;
    /** @var int[] the storage groups with that master */
    public static $groups = [1];
    /** @var string what remotePin() answers */
    public static $livePin = '';

    protected function master(int $groupID)
    {
        return in_array($groupID, self::$groups, true) ? self::$master : null;
    }
    protected function token(array $server): ?string
    {
        return RPF_API_TOKEN;
    }
    protected function remotePin(string $url): string
    {
        return self::$livePin;
    }
    protected function source(array $srv, array $link, array $grant, $target): ImagePullRemoteSource
    {
        return new RpfSource($this, $srv, $link, $grant, $target);
    }
}

/**
 * The real puller with the node side switched off and the child chosen.
 */
class RpfPull extends ImagePull
{
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }

    public function receiverRoot($node, int $imageID): string
    {
        return (string)$node->ftppath;
    }

    /** @var array|null the child's argv, or null for the shipped script */
    public static $command = null;
    /** @var string the shipped child script */
    public static $script = '';
    /** @var int how often the puller itself asked for the image folder (#3834) */
    public static $folderAsked = 0;
    /** @var int|null the time is up after this many checks; null for the real clock */
    public static $timeChecks = null;

    public function timeUp(): bool
    {
        return null === self::$timeChecks ? parent::timeUp() : --self::$timeChecks < 0;
    }

    protected function folderRefusal($node, int $imageID, string $path, array $nested): ?string
    {
        self::$folderAsked++;
        return parent::folderRefusal($node, $imageID, $path, $nested);
    }
    protected function imageIDs(int $groupID): array
    {
        return [];
    }
    protected function remote(): RemotePull
    {
        return new RpfRemote($this);
    }
    protected function childCommand(): array
    {
        return self::$command ?? [PHP_BINARY, self::$script];
    }
}
