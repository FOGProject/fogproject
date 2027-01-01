<?php
/**
 * Image archive manager class
 *
 * PHP version 7.4+
 *
 * @category ImageArchiveManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Exception\DeployRefused;
use FOG\Items\Architecture;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimImport;

/**
 * Image archive manager class
 *
 * The collection side of the archive tier (schema step 558, #2331).
 *
 * @category ImageArchiveManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageArchiveManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'imageArchive';
    /**
     * An open source holds its exact archive row through preparation and use.
     */
    private const DEPLOY_HOLD = 'EXISTS (SELECT 1 FROM `imageDeploySources`'
        . ' WHERE `idsArchiveID` = `iaID` AND `idsState` IN (\'preparing\', \'ready\'))';
    /**
     * How long directoryIdentity() may take for one path, and
     * nodeIDsWithPath() for all of them, in seconds.
     *
     * @var int
     */
    const STAT_SECONDS = 5;
    const STAT_TOTAL_SECONDS = 30;
    /**
     * The killed children of directoryIdentity() that did not end, by path.
     *
     * @var resource[]
     */
    private static $_hungStats = [];

    /**
     * Lock archives before checking their sources in the parent delete transaction.
     *
     * @param int[] $ids Locked image or storage-node IDs.
     * @param bool $storageNodes Whether the IDs name storage nodes.
     * @return array|null The first open deployment owner, if any.
     */
    public function openDeploymentForDelete(array $ids, bool $storageNodes): ?array
    {
        if (!$ids) {
            return null;
        }
        $db = self::$DB->link();
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The archive delete guard requires a transaction');
        }
        $parent = $storageNodes ? '`iaNodeID`' : '`iaImageID`';
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $archives = $db->prepare(
            'SELECT `iaID` FROM `imageArchive` WHERE ' . $parent . ' IN (' . $marks . ') ORDER BY `iaID` FOR UPDATE'
        );
        $archives->execute($ids);
        $archiveIDs = $archives->fetchAll(\PDO::FETCH_COLUMN);
        if (!$archiveIDs) {
            return null;
        }
        $marks = implode(',', array_fill(0, count($archiveIDs), '?'));
        $sources = $db->prepare(
            'SELECT `idsOwnerType`, `idsOwnerID` FROM `imageDeploySources` WHERE `idsArchiveID` IN (' . $marks . ')'
            . " AND `idsState` IN ('preparing', 'ready') ORDER BY `idsID` LIMIT 1 FOR UPDATE"
        );
        $sources->execute($archiveIDs);
        $owner = $sources->fetch(\PDO::FETCH_ASSOC);
        return false === $owner ? null : $owner;
    }

    /**
     * The image settings read by the native boot and sender paths.
     *
     * @param Image $image The image at capture or legacy deployment selection.
     *
     * A NULL compress, format, osID or archID is stored as JSON null. Format 0
     * is Partclone Gzip, so 0 is a real value and stays 0. archID is the
     * architecture a deploy of this generation is checked against (#3402).
     * wimIndex and wimAppliedBytes belong to the WIM file (#3574), so a
     * restore of this generation needs its own two values.
     *
     * @return array<string, int|string|null>
     */
    public static function captureSettings($image): array
    {
        $nullable = static function ($value): ?int {
            return is_numeric($value) ? (int)$value : null;
        };
        return [
            'imageTypeID' => (int)$image->get('imageTypeID'),
            'imagePartitionTypeID' => (int)$image->get('imagePartitionTypeID'),
            'format' => $nullable($image->get('format')),
            'compress' => $nullable($image->get('compress')),
            'osID' => $nullable($image->get('osID')),
            'engine' => (string)$image->get('engine'),
            'archID' => $nullable($image->get('archID')),
            'wimIndex' => (int)$image->get('wimIndex'),
            'wimAppliedBytes' => (int)$image->get('wimAppliedBytes'),
        ];
    }

    /**
     * The settings a native deploy of an archived generation uses, or null
     * when its engine is not Partclone.
     *
     * The one rule of what FOG offers and what it refuses. A generation with
     * no recorded settings, or none for the engine, has those of the image.
     *
     * @param string|null $recorded The iaCaptureSettings of the generation.
     * @param array       $legacy   captureSettings() of the image. The engine
     *                              alone is enough to ask only whether.
     *
     * @throws \JsonException When the recorded text is damaged.
     *
     * @return array|null
     */
    public static function partcloneSettings(?string $recorded, array $legacy): ?array
    {
        $settings = null === $recorded
            ? $legacy
            : json_decode($recorded, true, 512, JSON_THROW_ON_ERROR);
        return is_array($settings) && ImagingEngine::PARTCLONE === ($settings['engine'] ?? $legacy['engine'])
            ? $settings
            : null;
    }

    /**
     * The recorded capture settings of an archived generation.
     *
     * @param int $imageID    The image.
     * @param int $generation The archived generation.
     * @param int $nodeID     The node that holds the archive.
     *
     * @throws \JsonException When the recorded text is damaged.
     *
     * @return mixed the decoded JSON, an array when it is right; [] when none
     *               was recorded, and false when the node has no such archive
     */
    private function _archivedSettings(int $imageID, int $generation, int $nodeID)
    {
        $query = self::$DB->link()->prepare(
            'SELECT `iaCaptureSettings` FROM `imageArchive`'
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ? AND `iaNodeID` = ? AND `iaState` = 'archived'"
        );
        $query->execute([$imageID, $generation, $nodeID]);
        $recorded = $query->fetch(\PDO::FETCH_NUM);
        // Unbuffered: an open cursor fails the next read of the caller.
        $query->closeCursor();
        if (false === $recorded) {
            return false;
        }
        return null === $recorded[0] ? [] : json_decode((string)$recorded[0], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The architecture name of an archived generation; empty is unknown.
     *
     * The rule of a unicast deploy (#3402): a recorded null is unknown, and a
     * snapshot without the key uses the current image.
     *
     * @param Image $image      The image.
     * @param int   $generation The archived generation.
     * @param int   $nodeID     The node that holds the archive.
     *
     * @throws DeployRefused When the node holds no such archive.
     *
     * @return string
     */
    public function generationArchName(Image $image, int $generation, int $nodeID): string
    {
        $settings = $this->_archivedSettings((int)$image->get('id'), $generation, $nodeID);
        if (false === $settings) {
            throw new DeployRefused(_('The archive generation is unavailable on the serving node'));
        }
        if (!is_array($settings)) {
            throw new DeployRefused(_('The archived generation is unavailable for native multicast'));
        }
        return self::settingsArchName($image, $settings);
    }

    /**
     * The architecture name some capture settings record; empty is unknown.
     *
     * A recorded null or 0 is unknown. Settings without the key use the
     * current image. A recorded ID whose row cannot be read is refused:
     * an empty name would let every host through.
     *
     * @param Image $image    The image.
     * @param array $settings The capture settings of the generation.
     *
     * @throws DeployRefused When the recorded architecture cannot be read.
     *
     * @return string
     */
    public static function settingsArchName(Image $image, array $settings): string
    {
        if (!array_key_exists('archID', $settings)) {
            return (string)$image->get('arch')->get('name');
        }
        $archID = (int)$settings['archID'];
        if ($archID < 1) {
            return '';
        }
        $name = (string)(new Architecture($archID))->get('name');
        if ('' === $name) {
            throw new DeployRefused(
                sprintf(_('The architecture recorded with this generation (ID %d) cannot be read'), $archID)
            );
        }
        return $name;
    }

    /**
     * The WIM values of an archived generation (#3574).
     *
     * They belong to the archived file, so the values of the current image
     * can be wrong for it. A generation with no recorded values is a FOG
     * capture: index 1, and no applied size.
     *
     * @param int $imageID    The image.
     * @param int $generation The archived generation.
     * @param int $nodeID     The node that holds the archive.
     *
     * @return int[] [wimIndex, wimAppliedBytes]
     */
    public function generationWim(int $imageID, int $generation, int $nodeID): array
    {
        try {
            $settings = $this->_archivedSettings($imageID, $generation, $nodeID);
        } catch (\JsonException $e) {
            // An old row can hold ''. No import wrote it.
            $settings = [];
        }
        return [(int)($settings['wimIndex'] ?? 1), (int)($settings['wimAppliedBytes'] ?? 0)];
    }

    /**
     * Record the settings after a successful capture generation save.
     *
     * @param Image      $image   The captured image.
     * @param array|null $wimFile ['size', 'mtime'] of an imported WIM file
     *                            (#3574). A capture gives none, which removes
     *                            those of an import before it.
     *
     * @return void
     */
    public function recordCaptureSettings($image, ?array $wimFile = null): void
    {
        $generation = (int)$image->get('generation');
        $snapshot = ['generation' => $generation, 'settings' => self::captureSettings($image)];
        if (null !== $wimFile) {
            // Beside the settings, not in them: capturedSettings() adds it
            // for an archive, with the file that went there.
            $snapshot['wimFile'] = $wimFile;
        }
        self::$DB->link()->prepare(
            'UPDATE `images` SET `imageCaptureSettings` = ?'
            . ' WHERE `imageID` = ? AND `imageGeneration` = ?'
        )->execute([
            json_encode($snapshot, JSON_THROW_ON_ERROR),
            (int)$image->get('id'),
            $generation,
        ]);
    }

    /**
     * The image.wim that the import of this generation read (#3574).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation of the import.
     *
     * @return int[] ['size', 'mtime']; [] when none is on record for it
     */
    public function importedWimFile(int $imageID, int $generation): array
    {
        $query = self::$DB->link()->prepare('SELECT `imageCaptureSettings` FROM `images` WHERE `imageID` = ?');
        $query->execute([$imageID]);
        $raw = $query->fetchColumn();
        $query->closeCursor();
        $snapshot = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($snapshot) && $generation === ($snapshot['generation'] ?? null)
            ? self::_wimFile($snapshot)
            : [];
    }

    /**
     * The file of the import in a snapshot of recordCaptureSettings().
     *
     * @param array $snapshot The decoded snapshot.
     *
     * @return int[] as importedWimFile()
     */
    private static function _wimFile(array $snapshot): array
    {
        $file = $snapshot['wimFile'] ?? null;
        if (!is_array($file) || !is_int($file['size'] ?? null) || !is_int($file['mtime'] ?? null)) {
            return [];
        }
        return ['size' => $file['size'], 'mtime' => $file['mtime']];
    }

    /**
     * Retrieve only settings recorded for the generation being replaced.
     *
     * @param int $imageID The image.
     * @param int $generation The archived generation.
     * @param callable|null $wimFound Gives ['size', 'mtime'] of the image.wim
     *                                that goes to the archive, or []. Asked
     *                                only for an imported file.
     *
     * @return string|null The settings JSON, or null for a legacy generation.
     */
    public function capturedSettings(int $imageID, int $generation, ?callable $wimFound = null): ?string
    {
        $query = self::$DB->link()->prepare('SELECT `imageCaptureSettings` FROM `images` WHERE `imageID` = ?');
        $query->execute([$imageID]);
        $raw = $query->fetchColumn();
        $snapshot = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($snapshot) || ($snapshot['generation'] ?? null) !== $generation
            || !is_array($snapshot['settings'] ?? null)
        ) {
            return null;
        }
        $settings = $snapshot['settings'];
        if ((int)($settings['wimAppliedBytes'] ?? 0) > 0) {
            // For whyNotDeployable(). The capture overwrites the row of the
            // image, and the archive does not keep the time of a file.
            $settings['wimFile'] = self::_wimFile($snapshot);
            $settings['wimFound'] = null === $wimFound ? [] : $wimFound();
        }
        return json_encode($settings, JSON_THROW_ON_ERROR);
    }

    /**
     * Why the checksums of an archived generation may not let a deploy use it
     * (#3619).
     *
     * The rule of the first verification (ImageVerify::verifyFolder()): the
     * size and the time of an imported file must be those that the import
     * read, and an import with no file on record counts as changed. Its index
     * is then not of this file. The second rule is WimImport::isUnknown(): an
     * import can have lost its settings. Settings that are missing alone say
     * nothing, because a capture of an older release has none. Only the names
     * are at hand here, so an old image.json beside another image.wim passes.
     * The first verification of the restored image reads it, and so does the
     * WinPE script before it changes a disk.
     *
     * @param int   $imageID    The image.
     * @param int   $generation The archived generation.
     * @param array $files      Its files, relative path => any.
     * @param bool  $proven     Its files equal a manifest that was recorded
     *                          for it, so an import did not change.
     *
     * @throws \PDOException     When the row cannot be read.
     * @throws \RuntimeException When there is no such archive.
     *
     * @return string The text for the admin; '' when a deploy may use it.
     */
    public function whyNotDeployable(int $imageID, int $generation, array $files, bool $proven = false): string
    {
        $query = self::$DB->link()->prepare(
            'SELECT `iaCaptureSettings`, `imageEngine` FROM `imageArchive`'
            . ' LEFT JOIN `images` ON `imageID` = `iaImageID` WHERE `iaImageID` = ? AND `iaGeneration` = ?'
        );
        $query->execute([$imageID, $generation]);
        $row = $query->fetch(\PDO::FETCH_NUM);
        $query->closeCursor();
        if (false === $row) {
            throw new \RuntimeException('The archived generation is gone');
        }
        $settings = json_decode((string)$row[0], true);
        $appliedBytes = is_array($settings) ? (int)($settings['wimAppliedBytes'] ?? 0) : 0;
        if (WimImport::isUnknown((string)$row[1], $appliedBytes, $files)) {
            return WimImport::unknownText();
        }
        if ($proven || $appliedBytes < 1) {
            return '';
        }
        $file = $settings['wimFile'] ?? [];
        return [] === $file || $file !== ($settings['wimFound'] ?? []) ? WimImport::changedText() : '';
    }

    /**
     * Take an archive hold for an already-authorized task or session.
     *
     * The archive-row lock serializes with the guarded trim and delete
     * updates. Call inside the caller's transaction to commit the owner and
     * its hold together. No public API exposes this operation.
     *
     * @param int    $imageID    The source image.
     * @param int    $generation The requested generation, including zero.
     * @param int    $nodeID     The resolved serving node.
     * @param string $ownerType  Task or multicast session.
     * @param int    $ownerID    The existing owner ID.
     * @param string $root       Root returned by the storage resolver.
     * @param array<string, int|string> $legacySettings Current image settings for old archives.
     *
     * @return int The new source ID.
     */
    public function holdForDeployment(
        int $imageID,
        int $generation,
        int $nodeID,
        string $ownerType,
        int $ownerID,
        ?string $root,
        array $legacySettings
    ): int {
        if ($imageID < 1 || $generation < 0 || $nodeID < 1 || $ownerID < 1
            || !in_array($ownerType, ['task', 'session'], true)
        ) {
            throw new \InvalidArgumentException('Invalid archive deployment source');
        }
        $db = self::$DB->link();
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('Archive deployment source requires a transaction');
        }
        $row = $this->lockDeploymentArchive($imageID, $generation, $nodeID);
        $root = $root ?? self::deploymentStore($nodeID, $row)['path'];
        if ('/' !== substr($root, 0, 1)) {
            throw new DeployRefused(_('Archived deployment storage is unavailable'));
        }
        $settings = $row['iaCaptureSettings'] ?? json_encode($legacySettings, JSON_THROW_ON_ERROR);
        // A host can join a session later. Pin the architecture it was
        // created with, so a change of the image does not decide that join.
        if ('session' === $ownerType && array_key_exists('archID', $legacySettings)) {
            $settings = json_encode(
                json_decode((string)$settings, true, 512, JSON_THROW_ON_ERROR) + ['archID' => $legacySettings['archID']],
                JSON_THROW_ON_ERROR
            );
        }
        $source = $db->prepare(
            'INSERT INTO `imageDeploySources` (`idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`)'
            . ' VALUES (?, ?, ?, ?, ?)'
        );
        $source->execute([(int)$row['iaID'], $ownerType, $ownerID, $root, $settings]);
        return (int)$db->lastInsertId();
    }

    /**
     * Lock the selected archive before the caller writes its task.
     *
     * The image row comes first (#3643): a delete of the image locks the
     * image and then its archives. With the same order here, the two cannot
     * deadlock on these rows.
     *
     * @throws DeployRefused when FOG changes the engine of the image, or the
     *                       archive is not there
     *
     * @return array The locked archive ID and capture settings.
     */
    public function lockDeploymentArchive(int $imageID, int $generation, int $nodeID): array
    {
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The archive lock requires a transaction');
        }
        $refusal = Image::changingRefusal($imageID, ' LOCK IN SHARE MODE');
        if ('' !== $refusal) {
            throw new DeployRefused($refusal);
        }
        $archive = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaCaptureSettings`, `iaPathID` FROM `imageArchive`'
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ? AND `iaNodeID` = ? AND `iaState` = 'archived'"
            . ' FOR UPDATE'
        );
        $archive->execute([$imageID, $generation, $nodeID]);
        $row = $archive->fetch(\PDO::FETCH_ASSOC);
        $archive->closeCursor();
        if (false === $row) {
            throw new DeployRefused('The archive generation is unavailable on the serving node');
        }
        return $row;
    }

    /**
     * Accept an outcome from the worker on the source's serving node.
     *
     * A stale report cannot change a terminal source or reopen its hold.
     *
     * @param int    $sourceID The source being prepared.
     * @param int    $nodeID   The authorized reporting node.
     * @param string $state    The preparation outcome.
     *
     * @return bool Whether the source was changed.
     */
    public function deploymentPrepared(int $sourceID, int $nodeID, string $state, ?int $poolID = null): bool
    {
        if ($sourceID < 1 || $nodeID < 1 || !in_array($state, ['ready', 'failed'], true)) {
            return false;
        }
        return self::$DB->transaction(static function () use ($sourceID, $nodeID, $state, $poolID) {
            $db = self::$DB->link();
            $archive = $db->prepare(
                'SELECT a.`iaID` FROM `imageArchive` a WHERE a.`iaNodeID` = ? AND a.`iaPathID` <=> ?'
                . ' AND a.`iaID` = (SELECT `idsArchiveID` FROM `imageDeploySources` WHERE `idsID` = ?)'
                . ('ready' === $state ? " AND a.`iaState` = 'archived'" : '') . ' FOR UPDATE'
            );
            $archive->execute([$nodeID, $poolID, $sourceID]);
            $archiveID = $archive->fetchColumn();
            $archive->closeCursor();
            if (false === $archiveID) {
                return false;
            }
            $change = $db->prepare(
                "UPDATE `imageDeploySources` SET `idsState` = ? WHERE `idsID` = ? AND `idsArchiveID` = ? AND `idsState` = 'preparing'"
            );
            $change->execute([$state, $sourceID, $archiveID]);
            return 1 === $change->rowCount();
        });
    }

    /**
     * Read the Preparing deployment sources from the database or its node view.
     * A database error propagates so a caller cannot sweep an empty keep list.
     *
     * @param int[] $nodeIDs The serving nodes.
     * @return array<int, array<string, mixed>> Sources indexed by ID.
     */
    public function deploymentSources(array $nodeIDs): array
    {
        if (!$nodeIDs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($nodeIDs), '?'));
        $query = self::$DB->link()->prepare(
            'SELECT s.`idsID`, s.`idsRoot`, s.`idsState`, a.`iaNodeID`, a.`iaImageID`, a.`iaGeneration`, a.`iaState`, a.`iaPathID`'
            . ' FROM `imageDeploySources` s JOIN `imageArchive` a ON a.`iaID` = s.`idsArchiveID`'
            . ' WHERE a.`iaNodeID` IN (' . $marks . ')'
            // Only Preparing rows: the worker acts on nothing else, and a
            // terminal row stays in the table, so an unfiltered read grows
            // with every deployment and runs on every look.
            . " AND s.`idsState` = 'preparing' ORDER BY s.`idsID`"
        );
        $query->execute($nodeIDs);
        $sources = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sources[(int)$row['idsID']] = $row;
        }
        return $sources;
    }

    /**
     * Check an on-disk source ID against all nodes before discarding its tree.
     *
     * @phpstan-impure
     */
    public function deploymentSourceOpen(int $sourceID): bool
    {
        $query = self::$DB->link()->prepare(
            "SELECT 1 FROM `imageDeploySources` WHERE `idsID` = ? AND `idsState` IN ('preparing', 'ready')"
        );
        $query->execute([$sourceID]);
        return false !== $query->fetchColumn();
    }

    /**
     * Resolve settings for an already-authorized owner using a freshly resolved root.
     * Missing or invalid source data refuses archived delivery.
     *
     * @phpstan-impure
     *
     * @return array|null The bound source ID, generation and decoded settings.
     */
    public function readyDeployment(
        string $ownerType,
        int $ownerID,
        int $nodeID,
        ?string $root,
        ?int $imageID = null,
        bool $checkLocalMount = false
    ): ?array {
        $query = self::$DB->link()->prepare(
            'SELECT s.`idsID`, s.`idsRoot`, s.`idsSettings`, a.`iaGeneration`, a.`iaPathID`'
            . ' FROM `imageDeploySources` s JOIN `imageArchive` a ON a.`iaID` = s.`idsArchiveID`'
            . " WHERE s.`idsOwnerType` = ? AND s.`idsOwnerID` = ? AND a.`iaNodeID` = ?"
            . " AND s.`idsState` = 'ready' AND a.`iaState` = 'archived'"
            . (null === $imageID ? '' : ' AND a.`iaImageID` = ?')
        );
        $query->execute(null === $imageID ? [$ownerType, $ownerID, $nodeID] : [$ownerType, $ownerID, $nodeID, $imageID]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (false === $row) {
            return null;
        }
        $store = null === $root ? self::deploymentStore($nodeID, $row, $checkLocalMount) : null;
        if (($store['path'] ?? $root) !== $row['idsRoot']) {
            return null;
        }
        $settings = json_decode((string)$row['idsSettings'], true);
        if (!is_array($settings)) {
            return null;
        }
        return [
            'id' => (int)$row['idsID'],
            'generation' => (int)$row['iaGeneration'],
            'settings' => self::decodeDeploymentSettings($settings),
        ] + (null === $store ? [] : ['root' => $store['path'], 'ftppath' => $store['ftppath']]);
    }

    /**
     * List selectable generations and indicate which recorded settings.
     *
     * A generation that a deploy refuses for its engine, or whose settings
     * cannot be read, is not in the list (#3718).
     *
     * @return array<int, bool> Generation => whether settings were recorded.
     */
    public function deploymentChoices(int $imageID): array
    {
        $query = self::$DB->link()->prepare(
            "SELECT `iaGeneration`, `iaCaptureSettings`, `imageEngine` FROM `imageArchive`"
            . " JOIN `images` ON `imageID` = `iaImageID`"
            . " WHERE `iaImageID` = ? AND `iaState` = 'archived' ORDER BY `iaGeneration` DESC"
        );
        $query->execute([$imageID]);
        $choices = [];
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as [$generation, $recorded, $engine]) {
            try {
                $settings = self::partcloneSettings($recorded, ['engine' => $engine]);
            } catch (\JsonException $error) {
                continue;
            }
            if (null !== $settings) {
                $choices[(int)$generation] = null !== $recorded;
            }
        }
        return $choices;
    }

    /**
     * The text of an archived generation in a form.
     *
     * @param int  $generation The generation.
     * @param bool $recorded   Whether its capture settings are recorded, as
     *                         deploymentChoices() returns it.
     *
     * @return string
     */
    public static function generationLabel(int $generation, bool $recorded): string
    {
        return sprintf(
            $recorded
                ? _('Archived generation %d')
                : _('Archived generation %d (settings not recorded)'),
            $generation
        );
    }

    /**
     * An archived generation as an option of a multicast form.
     *
     * Multicast needs the capture manifest, so a generation without one is
     * disabled and says why.
     *
     * @param int      $generation The generation.
     * @param bool     $recorded   Whether its capture settings are recorded.
     * @param int|null $size       The bytes in its manifest, null for none.
     * @param string[] $details    More text, between the label and the reason.
     *
     * @return array{label: string, disabled: bool}
     */
    public static function multicastOption(int $generation, bool $recorded, ?int $size, array $details = []): array
    {
        $parts = array_merge([self::generationLabel($generation, $recorded)], $details);
        if (null === $size) {
            $parts[] = _('Unavailable: multicast needs a capture manifest');
        }
        return ['label' => implode(' · ', array_filter($parts)), 'disabled' => null === $size];
    }

    /**
     * Nodes that have the requested generation available for preparation.
     *
     * @return int[]
     */
    public function deploymentNodeIDs(int $imageID, int $generation): array
    {
        $query = self::$DB->link()->prepare(
            "SELECT `iaNodeID` FROM `imageArchive` WHERE `iaImageID` = ?"
            . " AND `iaGeneration` = ? AND `iaState` = 'archived'"
        );
        $query->execute([$imageID, $generation]);
        return array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The capture settings pinned for an owner, in any source state.
     *
     * @param string $ownerType task or session.
     * @param int    $ownerID   The owner.
     *
     * @return array|null Null when the owner has no readable source.
     */
    public function deploymentSettings(string $ownerType, int $ownerID): ?array
    {
        $query = self::$DB->link()->prepare(
            'SELECT `idsSettings` FROM `imageDeploySources` WHERE `idsOwnerType` = ? AND `idsOwnerID` = ?'
            . ' ORDER BY `idsID` DESC LIMIT 1'
        );
        $query->execute([$ownerType, $ownerID]);
        $settings = json_decode((string)$query->fetchColumn(), true);
        // Unbuffered: an open cursor fails the caller's next read.
        $query->closeCursor();
        return is_array($settings) ? self::decodeDeploymentSettings($settings) : null;
    }

    /**
     * Whether the owner's exact pinned source is still being prepared.
     *
     * @param int    $ownerID    The owner.
     * @param int    $imageID    The image.
     * @param int    $nodeID     The node that holds the generation.
     * @param int    $generation The archived generation.
     * @param string $root       The storage root of the image on that node.
     * @param string $ownerType  task or session.
     *
     * @return bool
     */
    public function deploymentPreparing(
        int $ownerID,
        int $imageID,
        int $nodeID,
        int $generation,
        ?string $root,
        string $ownerType = 'task',
        bool $checkLocalMount = false
    ): bool {
        $query = self::$DB->link()->prepare(
            'SELECT s.`idsRoot`, a.`iaPathID` FROM `imageDeploySources` s JOIN `imageArchive` a ON a.`iaID` = s.`idsArchiveID`'
            . " WHERE s.`idsOwnerType` = ? AND s.`idsOwnerID` = ? AND s.`idsState` = 'preparing'"
            . " AND a.`iaImageID` = ? AND a.`iaNodeID` = ? AND a.`iaGeneration` = ? AND a.`iaState` = 'archived'"
        );
        $query->execute([$ownerType, $ownerID, $imageID, $nodeID, $generation]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        return false !== $row && ($root ?? self::deploymentStore($nodeID, $row, $checkLocalMount)['path']) === $row['idsRoot'];
    }

    /**
     * Resolve the historical store for a deployment. The archive owns the
     * binding even when Current has moved to another store.
     *
     * @return array{path: string, ftppath: string, poolID: ?int, uuid: ?string}
     */
    public static function deploymentStore(int $nodeID, array $archive, bool $checkLocalMount = false): array
    {
        try {
            return StoragePaths::archiveStore(
                $nodeID,
                isset($archive['iaPathID']) ? (int)$archive['iaPathID'] : null,
                $checkLocalMount
            );
        } catch (\PDOException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            throw new DeployRefused(StoragePaths::screenText($error, new StorageNode($nodeID)), 0, $error);
        }
    }

    /**
     * Whether the owner's source could not be prepared. Nothing tries a
     * failed source again, so its owner can never start.
     *
     * @param string $ownerType task or session.
     * @param int    $ownerID   The owner.
     *
     * @return bool
     *
     * @phpstan-impure
     */
    public function deploymentFailed(string $ownerType, int $ownerID): bool
    {
        $query = self::$DB->link()->prepare(
            "SELECT 1 FROM `imageDeploySources` WHERE `idsOwnerType` = ? AND `idsOwnerID` = ? AND `idsState` = 'failed'"
        );
        $query->execute([$ownerType, $ownerID]);
        return false !== $query->fetchColumn();
    }

    /**
     * End sources whose owner disappeared or left the native active states.
     * Run on the main server. This releases the archive hold before disk cleanup.
     *
     * A session also owns its source while one of its tasks is queued or in
     * progress. udp-sender's exit completes the session, but its clients still
     * read the folder until each one checks out. The link is
     * taskMulticastSessionID: a cancel or a complete deletes association rows,
     * and MulticastSession::moveTask() moves the link with a site child.
     *
     * @phpstan-impure
     *
     * @return int The number of sources ended.
     */
    public function reconcileDeploymentOwners(): int
    {
        $states = array_merge((array)TaskState::getQueuedStates(), [(int)TaskState::getProgressState()]);
        $marks = implode(',', array_fill(0, count($states), '?'));
        $update = self::$DB->link()->prepare(
            "UPDATE `imageDeploySources` s SET s.`idsState` = 'done'"
            . " WHERE s.`idsState` IN ('preparing', 'ready') AND ("
            . " (s.`idsOwnerType` = 'task' AND NOT EXISTS (SELECT 1 FROM `tasks` t"
            . ' WHERE t.`taskID` = s.`idsOwnerID` AND t.`taskStateID` IN (' . $marks . ')))'
            . " OR (s.`idsOwnerType` = 'session' AND NOT EXISTS (SELECT 1 FROM `multicastSessions` m"
            . ' WHERE m.`msID` = s.`idsOwnerID` AND m.`msState` IN (' . $marks . '))'
            . ' AND NOT EXISTS (SELECT 1 FROM `tasks` t'
            . ' WHERE t.`taskMulticastSessionID` = s.`idsOwnerID` AND t.`taskStateID` IN (' . $marks . '))))'
        );
        $update->execute(array_merge($states, $states, $states));
        return $update->rowCount();
    }

    /**
     * Return the native settings from a captured settings payload.
     *
     * JSON null means absent, so the native default applies. Every integer
     * passes through, 0 included: format 0 is Partclone Gzip.
     *
     * @param array $settings The decoded source snapshot.
     * @return array The settings, unchanged.
     */
    public static function decodeDeploymentSettings(array $settings): array
    {
        return $settings;
    }
    /**
     * The rows of some nodes in one state, oldest generation first (S2).
     *
     * @param int[]  $nodeIDs The nodes.
     * @param string $state   The state.
     * @param int[]  $storeIDs The store keys for a work pass (0 is legacy).
     *                         An empty list keeps all stores for sweep protection.
     *
     * @return array each ['id', 'imageID', 'generation', 'pendingPath',
     *               'poolID'], ints but the path; the pool ID is null in the
     *               legacy store; by generation, then id
     */
    public function rowsInState(array $nodeIDs, $state, array $storeIDs = [])
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        if (count($nodeIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaImageID`, `iaGeneration`, `iaPendingPath`, `iaPathID`'
            . ' FROM `imageArchive` WHERE `iaState` = ? AND `iaNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
            . ($storeIDs ? ' AND COALESCE(`iaPathID`, 0) IN ('
                . implode(',', array_fill(0, count($storeIDs), '?')) . ')' : '')
            . ' ORDER BY `iaGeneration`, `iaID`'
        );
        $st->execute(array_merge([(string)$state], $nodeIDs, array_values($storeIDs)));
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'imageID' => (int)$row['iaImageID'],
                'generation' => (int)$row['iaGeneration'],
                'pendingPath' => (string)$row['iaPendingPath'],
                'poolID' => null === $row['iaPathID'] ? null : (int)$row['iaPathID']
            ];
        }
        return $rows;
    }
    /**
     * Whether any image has its own archive keep number above 0 (#2857).
     * The node service reads it with IMAGEARCHIVEGENERATIONS to know that
     * the archive is on, so it claims no folder on an install that never
     * turned the archive on.
     *
     * @return bool
     */
    public function anyImageKeeps()
    {
        $st = self::$DB->link()->query(
            'SELECT 1 FROM `images` WHERE `imageArchiveKeep` > 0 LIMIT 1'
        );
        return false !== $st && false !== $st->fetchColumn();
    }
    /**
     * Every node record that can own data on this store. Disabled nodes
     * still own their archives, and a configured alias can name the same
     * directory as the node that runs the sweep. A node with a path that
     * cannot be checked counts too: keeping too much only leaves an orphan.
     * So does one with another folder that has no .mntcheck: it can be the
     * mount point of this store.
     *
     * @param string $ftppath The root the worker is about to sweep.
     *
     * @throws \RuntimeException when the root itself cannot be checked: the
     *                           caller does not sweep (fails closed)
     *
     * @return int[] The node IDs.
     */
    public function nodeIDsWithPath($ftppath)
    {
        $want = rtrim((string)$ftppath, '/') ?: '/';
        $end = microtime(true) + static::STAT_TOTAL_SECONDS;
        list($root) = static::directoryIdentity($want, static::STAT_SECONDS);
        if (null === $root || '' === $root) {
            throw new \RuntimeException(sprintf(_('The folder %s cannot be read.'), $want));
        }
        $seen = [];
        $ids = [];
        $st = self::$DB->link()->query(
            'SELECT n.ngmID, n.ngmRootPath, n.ngmFTPPath, p.snpPath, p.snpFtpPath'
            . ' FROM nfsGroupMembers n LEFT JOIN storageNodePaths p ON p.snpNodeID = n.ngmID'
        );
        foreach ($st->fetchAll(\PDO::FETCH_NUM) as $row) {
            $id = (int)array_shift($row);
            foreach ($row as $path) {
                if (isset($ids[$id])) {
                    break;
                }
                if (null === $path || '' === $path) {
                    continue;
                }
                $path = rtrim((string)$path, '/') ?: '/';
                if ($path === $want) {
                    $ids[$id] = $id;
                    break;
                }
                if (!array_key_exists($path, $seen)) {
                    // Many dead mounts must not hold up the service: past
                    // the total time the rest counts as not checkable.
                    $left = min(static::STAT_SECONDS, $end - microtime(true));
                    $seen[$path] = $left > 0 ? static::directoryIdentity($path, $left) : [null, false];
                }
                list($identity, $isMounted) = $seen[$path];
                if (null === $identity || $root === $identity || ('' !== $identity && !$isMounted)) {
                    $ids[$id] = $id;
                }
            }
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
    /**
     * Every node record with a storage pool on the disk of this store (#4000).
     * Another machine can mount the disk under another path, and
     * nodeIDsWithPath() looks at the paths on this machine only.
     *
     * The disk is the one with the given UUID, and each one that a pool record
     * at this path names: the own folder of a node gives no UUID, but the pool
     * record of that folder can have one. A disabled pool counts too.
     *
     * @param string      $ftppath The root the worker is about to sweep.
     * @param string|null $uuid    The recorded UUID of the store, if it has one.
     *
     * @return int[] The node IDs.
     */
    public function nodeIDsWithDisk(string $ftppath, ?string $uuid): array
    {
        $want = rtrim($ftppath, '/');
        $rows = self::$DB->link()->query(
            'SELECT snpNodeID, snpFilesystemUUID, snpPath, snpFtpPath FROM storageNodePaths'
        )->fetchAll(\PDO::FETCH_NUM);
        $disks = [strtolower((string)$uuid) => true];
        foreach ($rows as [, $disk, $path, $ftp]) {
            if (in_array($want, [rtrim((string)$path, '/'), rtrim((string)$ftp, '/')], true)) {
                $disks[strtolower((string)$disk)] = true;
            }
        }
        unset($disks['']);
        $ids = [];
        foreach ($rows as [$nodeID, $disk]) {
            if (isset($disks[strtolower((string)$disk)])) {
                $ids[(int)$nodeID] = (int)$nodeID;
            }
        }
        return array_values($ids);
    }
    /**
     * Which directory a path is, links followed, and whether .mntcheck, the
     * installer's mount marker, is in it. A child process asks, because a
     * stat() on a dead hard NFS mount never returns.
     *
     * @param string $path    The path.
     * @param float  $seconds How long the child may take.
     *
     * @return array [string|null "<device>:<inode>", '' when nothing is
     *               there, null when that cannot be told; bool whether the
     *               marker is there, false when that cannot be told]
     */
    protected static function directoryIdentity(string $path, float $seconds): array
    {
        // A killed child that still hangs on the mount answers for its path,
        // so a dead mount does not collect one more child with each pass.
        if (isset(self::$_hungStats[$path]) && proc_get_status(self::$_hungStats[$path])['running']) {
            return [null, false];
        }
        unset(self::$_hungStats[$path]);
        if (!function_exists('proc_open')) {
            return [null, false];
        }
        $proc = @proc_open(
            ['stat', '-L', '-c', '%d:%i:%f', '--', $path, $path . '/.mntcheck'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            '/',
            ['PATH' => getenv('PATH') ?: '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C']
        );
        if (!is_resource($proc)) {
            return [null, false];
        }
        $text = [1 => '', 2 => ''];
        $end = microtime(true) + $seconds;
        for ($open = $pipes; $open && ($left = $end - microtime(true)) > 0;) {
            $read = $open;
            $write = $except = null;
            // A signal ends the wait early; the loop then waits again.
            if (!@stream_select($read, $write, $except, (int)$left, (int)(fmod($left, 1) * 1000000))) {
                continue;
            }
            foreach ($read as $n => $pipe) {
                $chunk = (string)fread($pipe, 8192);
                $text[$n] .= $chunk;
                if ('' === $chunk) {
                    unset($open[$n]);
                }
            }
        }
        if ($open) {
            proc_terminate($proc, 9);
        }
        array_map('fclose', $pipes);
        // Never proc_close(): it waits for ever for a child that a dead mount
        // holds. The release of $proc does not wait.
        for ($i = 0; ($running = proc_get_status($proc)['running']) && $i < 100; ++$i) {
            usleep(10000);
        }
        if ($running) {
            self::$_hungStats[$path] = $proc;
        }
        if ($open) {
            return [null, false];
        }
        // The text decides, not the exit status: the service can reap the
        // child first, and then the status is lost. One line for the path,
        // which is a directory (mode 4xxx), then one for the marker, which is
        // a regular file (mode 8xxx). The marker alone is no identity: the
        // path itself gave an error.
        if (1 === preg_match('/^(\d+:\d+):4[0-9a-f]{3}(\n\d+:\d+:8[0-9a-f]{3})?$/D', trim($text[1]), $found)) {
            return [$found[1], isset($found[2])];
        }
        // Only stat's own words, for both: a missing stat command says the
        // same, and the marker is also not there when the path has an error.
        $gone = 'stat: .*: (?:No such file or directory|Not a directory)';
        return [1 === preg_match("/^$gone\n$gone\$/sD", trim($text[2])) ? '' : null, false];
    }

    /** @return array<int, string> Images whose engine-change job still owns their files. */
    public function changingImagesForSweep(): array
    {
        $st = self::$DB->link()->prepare('SELECT imageID, imagePath FROM images WHERE imageDataState = ?');
        $st->execute([\FOG\Util\ImagingEngine::DATA_CHANGING]);
        return $st->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
    /**
     * The generations whose recipe folders the sweep keeps: every row of
     * the nodes, in any state but `deleting`.
     *
     * @param int[] $nodeIDs The nodes that share one ftppath.
     *
     * @return string[] "<imageID>/<generation>", sorted
     */
    public function keepList(array $nodeIDs)
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        if (count($nodeIDs) < 1) {
            return [];
        }
        // A `deleting` generation with a restore queued, running or placing
        // is kept too, until the restore ends (S3).
        $st = self::$DB->link()->prepare(
            "SELECT `iaImageID`, `iaGeneration` FROM `imageArchive`"
            . " WHERE (`iaState` <> 'deleting' OR EXISTS (SELECT 1 FROM `imageRestore`"
            . ' WHERE `irSourceImageID` = `iaImageID` AND `irGeneration` = `iaGeneration`'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . '))'
            . ' OR ' . self::DEPLOY_HOLD . ')'
            . ' AND `iaNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
        );
        $st->execute($nodeIDs);
        $keep = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $keep[] = (int)$row['iaImageID'] . '/' . (int)$row['iaGeneration'];
        }
        sort($keep, SORT_STRING);
        return $keep;
    }
    /**
     * The archived generations of the images in Recently Deleted, on these
     * nodes (#3158, D5). Their rows left with the image and are in its saved
     * copy; a restore puts them back. Until the entry goes, the archive
     * sweep keeps their recipe folders and their pending folders, as it
     * keeps the files of a deleted image. 'pending' also holds the paths of
     * the saved broken rows of every node, as brokenPaths() does.
     *
     * @param int[] $nodeIDs The nodes.
     *
     * @throws \RuntimeException when an entry cannot be read: the caller
     *                           does not sweep (fails closed)
     *
     * @return array ['keep' => "<imageID>/<generation>"[], 'pending' => path[]]
     */
    public function binnedKeep(array $nodeIDs)
    {
        $nodes = array_flip(array_map('intval', $nodeIDs));
        $keep = [];
        $pending = [];
        if (!$nodes) {
            return ['keep' => $keep, 'pending' => $pending];
        }
        $st = self::$DB->link()->prepare(
            "SELECT `doID`, `doType`, `doName`, `doDeletedAt`, `doSnapshot` FROM `deletedObjects` WHERE `doType` = 'image'"
            . " AND `doSnapshot` LIKE '%\"imageArchive\"%'"
        );
        $st->execute();
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $entry) {
            // Exact: the column collation matches 'IMAGE' to 'image'.
            if ('image' !== $entry['doType']) {
                continue;
            }
            $snapshot = json_decode((string)$entry['doSnapshot'], true);
            if (!is_array($snapshot)) {
                throw new \RuntimeException(sprintf(
                    _('A saved image in Recently Deleted cannot be read: %s. To end this, open Recently Deleted and delete that entry for good.'),
                    RecycleBin::entryLabel($entry)
                ));
            }
            foreach ((array)($snapshot['tables']['imageArchive'] ?? []) as $row) {
                // As brokenPaths(), of any node: a restore brings the row back.
                if ('broken' === ($row['iaState'] ?? '') && '' !== (string)($row['iaPendingPath'] ?? '')) {
                    $pending[] = (string)$row['iaPendingPath'];
                }
                if (!isset($nodes[(int)($row['iaNodeID'] ?? 0)]) || 'deleting' === ($row['iaState'] ?? '')) {
                    continue;
                }
                $keep[] = (int)$row['iaImageID'] . '/' . (int)$row['iaGeneration'];
                if ('pending' === ($row['iaState'] ?? '') && '' !== (string)($row['iaPendingPath'] ?? '')) {
                    $pending[] = (string)$row['iaPendingPath'];
                }
            }
        }
        return ['keep' => $keep, 'pending' => $pending];
    }
    /**
     * Marks a pending row archived, with the bytes it added to the store.
     *
     * @param int $id    The row.
     * @param int $bytes The bytes newly stored.
     *
     * @return void
     */
    public function markArchived($id, $bytes)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'archived', `iaBytes` = ?,"
            . " `iaPendingPath` = '' WHERE `iaID` = ? AND `iaState` = 'pending'"
        )->execute([(int)$bytes, (int)$id]);
    }
    /**
     * Marks a pending row broken, so it is not archived: its folder is gone,
     * or a capture is about to delete it. A folder that is still at its path,
     * or comes back there, is whole: see putBack().
     *
     * @param int $id The row.
     *
     * @return void
     */
    public function markBroken($id)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'broken'"
            . " WHERE `iaID` = ? AND `iaState` = 'pending'"
        )->execute([(int)$id]);
    }
    /**
     * Puts a broken row back to pending: its waiting copy is there after all
     * (#3494).
     *
     * @param int $id The row.
     *
     * @return bool true when the row changed
     */
    public function putBack($id)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'pending'"
            . " WHERE `iaID` = ? AND `iaState` = 'broken' AND `iaPendingPath` <> ''"
        );
        $st->execute([(int)$id]);
        return $st->rowCount() > 0;
    }
    /**
     * The pending paths of the broken rows of every node (#3494). What is at
     * such a path is a whole copy: the capture renames a copy before it
     * deletes it (ImageArchiveStore::DROP).
     *
     * @return string[]
     */
    public function brokenPaths()
    {
        return array_map('strval', self::$DB->link()->query(
            "SELECT `iaPendingPath` FROM `imageArchive`"
            . " WHERE `iaState` = 'broken' AND `iaPendingPath` <> ''"
        )->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * Marks an archived generation broken: a restore found a store chunk
     * missing or wrong (S3).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return void
     */
    public function markBrokenArchived($imageID, $generation, ?int $nodeID = null, ?int $poolID = null)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'broken'"
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ? AND `iaState` = 'archived'"
            . ' AND (? IS NULL OR `iaNodeID` = ?) AND (`iaPathID` = ? OR (`iaPathID` IS NULL AND ? IS NULL))'
        )->execute([(int)$imageID, (int)$generation, $nodeID, $nodeID, $poolID, $poolID]);
    }
    /**
     * Marks the unprotected archived generations of an image beyond the
     * newest $keep as `deleting`. $keep below 1 trims nothing.
     *
     * @param int $imageID The image.
     * @param int $keep    How many unprotected archived generations to keep.
     *
     * @return int How many rows were marked
     */
    public function trim($imageID, $keep)
    {
        return $this->markTrimmed($this->trimCandidates($imageID, $keep));
    }
    /**
     * The archive rows a trim would remove: the unprotected `archived`
     * generations of an image beyond the newest $keep (S5). A protected
     * generation is not a candidate and does not count toward $keep.
     *
     * @param int $imageID The image.
     * @param int $keep    How many unprotected archived generations to keep.
     *
     * @return int[] the iaID values; none when $keep is below 1
     */
    public function trimCandidates($imageID, $keep)
    {
        if ((int)$keep < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            "SELECT `iaID` FROM `imageArchive` WHERE `iaImageID` = ?"
            . " AND `iaState` = 'archived' AND `iaProtected` = 0"
            . " ORDER BY `iaGeneration` DESC"
        );
        $st->execute([(int)$imageID]);
        return array_slice(
            array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)),
            (int)$keep
        );
    }
    /**
     * The unprotected waiting copies of an image in one store of a node, the
     * newest first (#3494): the `pending` rows, and the `broken` ones that
     * still name a pending folder. The capture counts them against the keep
     * number.
     *
     * @param int   $imageID  The image.
     * @param int   $nodeID   The node.
     * @param int[] $storeIDs The store keys of the capture (0 is legacy). Not
     *                        as in rowsInState(): an empty list gives nothing,
     *                        because the caller deletes what this gives (#4000).
     *
     * @return array each ['id' => int, 'generation' => int, 'broken' => bool,
     *               'pendingPath' => string]
     */
    public function waitingCopies($imageID, $nodeID, array $storeIDs)
    {
        if (!$storeIDs) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            "SELECT `iaID`, `iaGeneration`, `iaState`, `iaPendingPath` FROM `imageArchive`"
            . " WHERE `iaImageID` = ? AND `iaNodeID` = ?"
            . ' AND COALESCE(`iaPathID`, 0) IN (' . implode(',', array_fill(0, count($storeIDs), '?')) . ')'
            . " AND `iaState` IN ('pending', 'broken') AND `iaPendingPath` <> ''"
            . " AND `iaProtected` = 0 ORDER BY `iaGeneration` DESC"
        );
        $st->execute(array_merge([(int)$imageID, (int)$nodeID], array_values($storeIDs)));
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'generation' => (int)$row['iaGeneration'],
                'broken' => 'broken' === $row['iaState'],
                'pendingPath' => (string)$row['iaPendingPath']
            ];
        }
        return $rows;
    }
    /**
     * Whether the history has a row of a generation, in any state (#3494).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return bool
     */
    public function hasGeneration($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `imageArchive` WHERE `iaImageID` = ? AND `iaGeneration` = ?'
        );
        $st->execute([(int)$imageID, (int)$generation]);
        return (int)$st->fetchColumn() > 0;
    }
    /**
     * Deletes the row of a waiting copy. The caller marked it broken, then
     * has seen its pending folder gone (#3494).
     *
     * @param int $id The row.
     *
     * @return void
     */
    public function dropBroken($id)
    {
        self::$DB->link()->prepare(
            "DELETE FROM `imageArchive` WHERE `iaID` = ? AND `iaState` = 'broken'"
        )->execute([(int)$id]);
    }
    /**
     * The `pending` rows of every other node (#3494).
     *
     * @param int[] $nodeIDs The nodes to leave out.
     * @param bool $managed Select pinned copies instead of legacy copies.
     *
     * @return list<array{id: int, nodeID: int, poolID: ?int, pendingPath: string, created: string}>
     */
    public function pendingElsewhere(array $nodeIDs, bool $managed = false)
    {
        $nodeIDs = array_map('intval', $nodeIDs);
        $rows = [];
        $st = self::$DB->link()->query(
            "SELECT `iaID`, `iaNodeID`, `iaPathID`, `iaPendingPath`, `iaCreated` FROM `imageArchive`"
            . " WHERE `iaState` = 'pending' AND `iaPathID` IS " . ($managed ? 'NOT NULL' : 'NULL')
            . ' ORDER BY `iaID`'
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!in_array((int)$row['iaNodeID'], $nodeIDs, true)) {
                $rows[] = [
                    'id' => (int)$row['iaID'],
                    'nodeID' => (int)$row['iaNodeID'],
                    'poolID' => isset($row['iaPathID']) ? (int)$row['iaPathID'] : null,
                    'pendingPath' => (string)$row['iaPendingPath'],
                    'created' => (string)$row['iaCreated']
                ];
            }
        }
        return $rows;
    }

    /**
     * A takeover needs positive identity proof on both mounted paths.
     * Sweep deliberately uses a broader test to keep uncertain references.
     */
    public static function sameMountedStore(string $first, string $second): bool
    {
        [$left, $leftMounted] = static::directoryIdentity($first, static::STAT_SECONDS);
        if (null === $left || '' === $left || !$leftMounted) {
            return false;
        }
        [$right, $rightMounted] = $first === $second
            ? [$left, $leftMounted]
            : static::directoryIdentity($second, static::STAT_SECONDS);
        return $rightMounted && $left === $right;
    }
    /**
     * Gives a waiting copy to another node, only while it still waits and
     * still belongs to the first one (#3494).
     *
     * @param int $id   The row.
     * @param int $from The node it must belong to.
     * @param int $to   The node that gets it.
     * @param int|null $fromPool The expected store of the current owner.
     * @param int|null $toPool The checked store on the receiving node.
     *
     * @return bool true when the row changed
     */
    public function takeOver($id, $from, $to, ?int $fromPool, ?int $toPool)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaNodeID` = ?, `iaPathID` = ?"
            . " WHERE `iaID` = ? AND `iaNodeID` = ? AND `iaState` = 'pending'"
            . ' AND (`iaPathID` = ? OR (`iaPathID` IS NULL AND ? IS NULL))'
            . ' AND (? IS NULL OR EXISTS (SELECT 1 FROM `storageNodePaths` WHERE `snpID` = ? AND `snpNodeID` = ?))'
        );
        $st->execute([(int)$to, $toPool, (int)$id, (int)$from, $fromPool, $fromPool, $toPool, $toPool, (int)$to]);
        return $st->rowCount() > 0;
    }
    /**
     * What tells the only copy of a generation from a leftover in the pending
     * folder (#3494): the images by path, and the generations whose history
     * entry is past `pending`.
     *
     * Every image counts, whatever its groups or its site: keeping too much
     * only leaves a folder, keeping too little deletes a copy. An image in
     * Recently Deleted counts too, with the history entries in its saved
     * copy: a restore brings it back. One statement reads both, so an image
     * that is deleted or restored meanwhile is always in one of them.
     *
     * @throws \RuntimeException when an entry cannot be read: the caller
     *                           does not sweep (fails closed)
     *
     * @return array [path as StorageNode::plainPath() gives it => int[] image
     *               ids, "<imageID>/<generation>" => true]
     */
    public function pathsAndSettled()
    {
        $paths = [];
        $settled = [];
        $st = self::$DB->link()->query(
            'SELECT `imageID`, `imagePath`, NULL AS `doID`, NULL AS `doType`, NULL AS `doName`, NULL AS `doDeletedAt`,'
            . ' NULL AS `doSnapshot` FROM `images`'
            . " UNION ALL SELECT 0, '', `doID`, `doType`, `doName`, `doDeletedAt`, `doSnapshot`"
            . " FROM `deletedObjects` WHERE `doType` = 'image'"
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (null !== $row['doType']) {
                // Exact: the column collation matches 'IMAGE' to 'image'.
                if ('image' !== $row['doType']) {
                    continue;
                }
                $saved = $row;
                $snapshot = json_decode((string)$saved['doSnapshot'], true);
                $row = $snapshot['root']['row'] ?? null;
                if (!isset($row['imageID'], $row['imagePath'])) {
                    throw new \RuntimeException(sprintf(
                        _('A saved image in Recently Deleted cannot be read: %s. To end this, open Recently Deleted and delete that entry for good.'),
                        RecycleBin::entryLabel($saved)
                    ));
                }
                foreach ((array)($snapshot['tables']['imageArchive'] ?? []) as $entry) {
                    if ('pending' !== ($entry['iaState'] ?? 'pending')) {
                        $settled[(int)$entry['iaImageID'] . '/' . (int)$entry['iaGeneration']] = true;
                    }
                }
            }
            $paths[StorageNode::plainPath((string)$row['imagePath'])][] = (int)$row['imageID'];
        }
        $st = self::$DB->link()->query(
            "SELECT `iaImageID`, `iaGeneration` FROM `imageArchive` WHERE `iaState` <> 'pending'"
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $settled[(int)$row['iaImageID'] . '/' . (int)$row['iaGeneration']] = true;
        }
        return [$paths, $settled];
    }
    /**
     * Marks some archive rows `deleting`.
     *
     * The statement re-checks the state and the protection, so a protect
     * that lands after trimCandidates() read the row wins (S5).
     *
     * @param int[] $ids The iaID values.
     *
     * @return int How many rows were marked
     */
    public function markTrimmed(array $ids)
    {
        $ids = array_values(array_map('intval', $ids));
        if (count($ids) < 1) {
            return 0;
        }
        $mark = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'deleting'"
            . " WHERE `iaState` = 'archived' AND `iaProtected` = 0 AND `iaID` IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ')'
            // Never a generation with a restore queued, running or placing.
            . ' AND NOT EXISTS (SELECT 1 FROM `imageRestore`'
            . ' WHERE `irSourceImageID` = `iaImageID` AND `irGeneration` = `iaGeneration`'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . '))'
            . ' AND NOT ' . self::DEPLOY_HOLD
        );
        $mark->execute($ids);
        return $mark->rowCount();
    }

    /** The move's candidates and active holds. The caller has locked the image. */
    public function lockArchiveMoveRows(int $imageID, int $nodeID): array
    {
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The archive move requires a transaction');
        }
        $st = self::$DB->link()->prepare(
            'SELECT iaID, iaGeneration, iaPathID, iaState, (' . self::DEPLOY_HOLD
            . ' OR EXISTS (SELECT 1 FROM imageRestore WHERE irSourceImageID = iaImageID'
            . ' AND irGeneration = iaGeneration AND irState IN (' . ImageRestoreManager::openStatesSql() . '))) AS held'
            . ' FROM imageArchive WHERE iaImageID = ? AND iaNodeID = ? ORDER BY iaID FOR UPDATE'
        );
        $st->execute([$imageID, $nodeID]);
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $rows;
    }

    /** The recorded archive bindings of a single image, by node and pool. */
    public function archiveMoveBindings(int $imageID): array
    {
        $st = self::$DB->link()->prepare(
            "SELECT DISTINCT iaNodeID, iaPathID FROM imageArchive WHERE iaImageID = ? AND iaState = 'archived'"
            . ' ORDER BY iaNodeID, iaPathID'
        );
        $st->execute([$imageID]);
        $bindings = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $bindings[(int)$row['iaNodeID']][] = isset($row['iaPathID']) ? (int)$row['iaPathID'] : null;
        }
        return $bindings;
    }
    /**
     * Deletes a `deleting` generation's rows: its manifest rows, then its
     * archive row. The caller has seen its recipe folder gone, or its storage
     * node is disabled and FOGImageVerify deletes the folder when the node is
     * enabled again, because no row keeps it (ImageEngineJob).
     *
     * @param array $row ['id', 'imageID', 'generation'], as rowsInState()
     *                   gives them.
     *
     * @return void
     */
    public function dropGeneration(array $row)
    {
        self::$DB->link()->prepare(
            'DELETE FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` = ?'
        )->execute([(int)$row['imageID'], (int)$row['generation']]);
        self::$DB->link()->prepare(
            "DELETE FROM `imageArchive` WHERE `iaID` = ? AND `iaState` = 'deleting'"
        )->execute([(int)$row['id']]);
    }
    /**
     * Every archive row of one image, oldest generation first (S3).
     *
     * @param int $imageID The image.
     *
     * @return array each ['id', 'generation', 'nodeID', 'state', 'bytes',
     *               'created', 'protected', 'label']; ints but the state,
     *               the date, the flag (bool) and the label
     */
    public function forImage($imageID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`,'
            . ' `iaCreated`, `iaProtected`, `iaLabel` FROM `imageArchive`'
            . ' WHERE `iaImageID` = ?'
            . ' ORDER BY `iaGeneration`, `iaID`'
        );
        $st->execute([(int)$imageID]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'generation' => (int)$row['iaGeneration'],
                'nodeID' => (int)$row['iaNodeID'],
                'state' => (string)$row['iaState'],
                'bytes' => (int)$row['iaBytes'],
                'created' => (string)$row['iaCreated'],
                'protected' => 1 === (int)$row['iaProtected'],
                'label' => (string)$row['iaLabel']
            ];
        }
        return $rows;
    }
    /**
     * The sweep time of the store statistics row of some nodes (S6).
     * The key matches the store that writeStats() writes. Legacy FTP uses 0.
     *
     * @param int[] $nodeIDs The nodes.
     * @param int   $storeID The pool ID or 0 for the legacy FTP store.
     *
     * @return array nodeID => iasAt; a node with no row is left out
     */
    public function statsAt(array $nodeIDs, int $storeID = 0)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (count($nodeIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `iasNodeID`, `iasAt` FROM `imageArchiveStats` WHERE `iasStoreID` = ? AND `iasNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
        );
        $st->execute(array_merge([$storeID], $nodeIDs));
        $at = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $at[(int)$row['iasNodeID']] = (int)$row['iasAt'];
        }
        return $at;
    }
    /**
     * Writes the store statistics row of each node, whole (S6). The nodes
     * share one ftppath, so they share one store and get the same numbers.
     * REPLACE works on MySQL, MariaDB and SQLite alike. A disabled pool gets
     * its numbers too: the sweep still deletes there (#4000).
     *
     * @param int[] $nodeIDs The nodes.
     * @param array $stats   ['chunks', 'bytes', 'logical', 'at'], ints, from
     *                       ImageArchiveStore::readStats().
     * @param int|null $poolID The storage pool of the store; null for the
     *                         node's own folder.
     *
     * @return void
     */
    public function writeStats(array $nodeIDs, array $stats, ?int $poolID = null)
    {
        $st = self::$DB->link()->prepare(
            'REPLACE INTO `imageArchiveStats`'
            . ' (`iasNodeID`, `iasChunks`, `iasBytes`, `iasLogical`, `iasAt`, `iasStoreID`)'
            . (null === $poolID
                ? ' VALUES (?, ?, ?, ?, ?, ?)'
                : ' SELECT `snpNodeID`, ?, ?, ?, ?, `snpID` FROM `storageNodePaths`'
                    . ' WHERE `snpID` = ? AND `snpNodeID` = ?')
        );
        $numbers = [(int)$stats['chunks'], (int)$stats['bytes'], (int)$stats['logical'], (int)$stats['at']];
        foreach (array_unique(array_map('intval', $nodeIDs)) as $nodeID) {
            $st->execute(
                null === $poolID ? array_merge([$nodeID], $numbers, [0]) : array_merge($numbers, [$poolID, $nodeID])
            );
        }
    }
    /**
     * The archive status of some nodes, for the storage overviews (S4).
     *
     * One row per node that holds any imageArchive row, in any state. A node
     * with no row is left out, so the caller can tell "no archive" from "an
     * archive with nothing kept yet".
     *
     * @param int[] $nodeIDs The nodes.
     *
     * Each node also gets `store` (S6): the sum of its store statistics,
     * or null when it has none.
     *
     * @return array nodeID => ['kept' => archived rows, 'size' => their
     *               iaBytes summed and formatted, 'pending' => pending rows,
     *               'store' => null or ['bytes' => formatted size on disk,
     *               'chunks' => int, 'saving' => int percent or null]]
     */
    public function nodeSummaries(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (!$nodeIDs) {
            return [];
        }
        // The ids are cast to int above, so they are safe to write inline.
        // One statement: the archive counts per node, with the node's store
        // statistics joined on.
        $rows = self::$DB->query(
            'SELECT `a`.*, `s`.`iasChunks` AS `chunks`, `s`.`iasBytes` AS `storeBytes`, '
            . '`s`.`iasLogical` AS `logical` FROM (SELECT `iaNodeID` AS `node`, '
            . "SUM(`iaState` = 'archived') AS `kept`, "
            . "SUM(CASE WHEN `iaState` = 'archived' THEN `iaBytes` ELSE 0 END) AS `bytes`, "
            . "SUM(`iaState` = 'pending') AS `pending` "
            . 'FROM `imageArchive` WHERE `iaNodeID` IN ('
            . implode(',', $nodeIDs) . ') GROUP BY `iaNodeID`) AS `a` '
            . 'LEFT JOIN (SELECT `iasNodeID`, SUM(`iasChunks`) AS `iasChunks`, '
            . 'SUM(`iasBytes`) AS `iasBytes`, SUM(`iasLogical`) AS `iasLogical` '
            . 'FROM `imageArchiveStats` WHERE `iasNodeID` IN (' . implode(',', $nodeIDs)
            // A pool on the node's own folder is the store of the row 0.
            . ') AND NOT EXISTS (SELECT 1 FROM `storageNodePaths` '
            . 'JOIN `nfsGroupMembers` ON `ngmID` = `snpNodeID` '
            . 'WHERE `snpID` = `iasStoreID` AND `snpNodeID` = `iasNodeID` '
            . "AND BINARY TRIM(TRAILING '/' FROM `snpFtpPath`) = BINARY TRIM(TRAILING '/' FROM `ngmFTPPath`)"
            . ') GROUP BY `iasNodeID`) AS `s` ON `s`.`iasNodeID` = `a`.`node`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $store = null;
            if (null !== $row['chunks']) {
                $bytes = (int)$row['storeBytes'];
                $logical = (int)$row['logical'];
                // A saving only means something against a known, larger
                // full size; otherwise the line ends at the chunk count.
                $store = [
                    'bytes' => self::formatByteSize($bytes),
                    'chunks' => (int)$row['chunks'],
                    'saving' => $logical > 0 && $bytes <= $logical
                        ? 100 - (int)round(100 * $bytes / $logical)
                        : null
                ];
            }
            $out[(int)$row['node']] = [
                'kept' => (int)$row['kept'],
                'size' => self::formatByteSize((int)$row['bytes']),
                'pending' => (int)$row['pending'],
                'store' => $store
            ];
        }
        return $out;
    }
    /**
     * The archive line of one node's summary, translated whole (S6): the
     * line of S4, then the store size and chunk count when the node has
     * store statistics, then the saving when there is one.
     *
     * @param array $summary One value of nodeSummaries().
     *
     * @return string
     */
    public static function summaryText(array $summary)
    {
        $store = $summary['store'] ?? null;
        if (!is_array($store)) {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting');
        } elseif (null === $store['saving']) {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting; store {bytes} on disk, {chunks} chunks');
        } else {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting; store {bytes} on disk, {chunks} chunks, saving {pct}% against full copies');
        }
        return strtr(
            $text,
            [
                '{kept}' => (string)$summary['kept'],
                '{size}' => (string)$summary['size'],
                '{pending}' => (string)$summary['pending'],
                '{bytes}' => (string)($store['bytes'] ?? ''),
                '{chunks}' => (string)($store['chunks'] ?? ''),
                '{pct}' => (string)($store['saving'] ?? '')
            ]
        );
    }
    /**
     * Marks one generation `deleting`, so S2 removes it (S3).
     *
     * One statement, so the checks and the write cannot be split by a
     * rival: a `pending` generation is not touched (the service is still
     * moving it), and neither is a protected one (S5) or one that has a
     * restore `queued`, `running` or `placing`.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return bool true when the row is now `deleting`
     */
    public function markDeleting($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'deleting'"
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ?"
            . " AND `iaState` IN ('archived', 'broken') AND `iaProtected` = 0"
            . ' AND NOT EXISTS (SELECT 1 FROM `imageRestore`'
            . ' WHERE `irSourceImageID` = ? AND `irGeneration` = ?'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . '))'
            . ' AND NOT ' . self::DEPLOY_HOLD
        );
        $st->execute(
            [(int)$imageID, (int)$generation, (int)$imageID, (int)$generation]
        );
        return $st->rowCount() > 0;
    }
    /**
     * Sets the protection or the label of one generation (S5).
     *
     * One statement on the state, so a trim that marked the row `deleting`
     * first wins: the row is no longer `archived` or `broken`, and nothing
     * is written.
     *
     * @param int         $imageID    The image.
     * @param int         $generation The generation.
     * @param bool|null   $protected  The new flag, or null to leave it.
     * @param string|null $label      The new label, or null to leave it.
     *
     * @return bool true when the row was changed or already held the values
     */
    public function setPolicy($imageID, $generation, $protected, $label)
    {
        $set = [];
        $args = [];
        if (null !== $protected) {
            $set[] = '`iaProtected` = ?';
            $args[] = $protected ? 1 : 0;
        }
        if (null !== $label) {
            $set[] = '`iaLabel` = ?';
            $args[] = (string)$label;
        }
        $args[] = (int)$imageID;
        $args[] = (int)$generation;
        $st = self::$DB->link()->prepare(
            'UPDATE `imageArchive` SET ' . implode(', ', $set)
            . ' WHERE `iaImageID` = ? AND `iaGeneration` = ?'
            . " AND `iaState` IN ('archived', 'broken')"
        );
        $st->execute($args);
        // MySQL counts a row that already holds the values as unchanged, so
        // the caller re-reads the row when this is false.
        return $st->rowCount() > 0;
    }
}
