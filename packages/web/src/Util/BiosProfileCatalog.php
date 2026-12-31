<?php

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Router\HTTPResponseCodes;
use FOG\Service\NodeWrites;

/**
 * Stores model-local BIOS profile revisions. A task may resolve a catalog
 * head when queued and must subsequently load that exact revision by ID.
 */
final class BiosProfileCatalog extends FOGBase
{
    /** Lists model profile heads and eligible observations for the editor. */
    public static function editor(int $modelID): array
    {
        Authorization::assertPermission('hardwaremodel.view');
        Authorization::assertApiObjectScope('hardwaremodel', $modelID);
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $heads = self::_execute(
            $pdo,
            'SELECT p.`hbpName` AS name, p.`hbpDefaultModelID` AS modelDefault, r.`hbrID` AS revision, r.`hbrBody` AS body '
            . 'FROM `hardwareModelBiosProfiles` p JOIN `hardwareModelBiosProfileRevisions` r '
            . 'ON r.`hbrProfileID` = p.`hbpID` AND r.`hbrID` = (SELECT MAX(n.`hbrID`) '
            . 'FROM `hardwareModelBiosProfileRevisions` n WHERE n.`hbrProfileID` = p.`hbpID`) '
            . 'WHERE p.`hbpModelID` = ? ORDER BY p.`hbpName`',
            [$modelID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $profiles = array_map(static function (array $row): array {
            return [
                'name' => $row['name'],
                'default' => $row['modelDefault'] !== null,
                'revision' => (int)$row['revision'],
                'profile' => json_decode($row['body'], false, 16, JSON_THROW_ON_ERROR),
            ];
        }, $heads);
        return ['profiles' => $profiles, 'observations' => self::_observations($modelID, null)];
    }

    /**
     * The browser/API supplies an observation reference, never its capability
     * data. Recheck that the actor may read its originating host.
     *
     * @param array<string, array<string, mixed>> $desired
     */
    public static function saveObserved(
        int $modelID,
        int $observationID,
        string $provider,
        string $name,
        int $expectedRevision,
        bool $makeDefault,
        array $desired
    ): int {
        Authorization::assertPermission('hardwaremodel.edit');
        Authorization::assertApiObjectScope('hardwaremodel', $modelID);
        $observations = self::_observations($modelID, $observationID);
        $data = $observations[0]['providers'][$provider] ?? null;
        if ($data === null) {
            throw new \RuntimeException(_('The BIOS capability observation is unavailable.'), 404);
        }
        return self::save(
            $modelID,
            $name,
            $expectedRevision,
            $makeDefault,
            $data['target'],
            $desired,
            ['schema' => 1, 'settings' => $data['settings']] + $data['target']
        );
    }

    /** @return array<int, array> */
    private static function _observations(int $modelID, ?int $observationID): array
    {
        if (Authorization::refuses('host.view')) {
            return [];
        }
        $scope = Authorization::scopedObjectWhere('host', 'o.`bpoHostID`');
        $sql = 'SELECT o.`bpoID`, o.`bpoObserved`, o.`bpoBody` FROM `biosProfileObservations` o '
            . 'JOIN `hosts` h ON h.`hostID` = o.`bpoHostID` AND h.`hostHardwareModelID` = o.`bpoModelID` '
            . 'WHERE o.`bpoModelID` = ?';
        $parameters = [$modelID];
        if ($observationID !== null) {
            $sql .= ' AND o.`bpoID` = ?';
            $parameters[] = $observationID;
        }
        if ($scope !== null) {
            $sql .= ' AND (' . $scope . ')';
        }
        $sql .= ' ORDER BY o.`bpoID` DESC LIMIT 24';
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $rows = self::_execute($pdo, $sql, $parameters)->fetchAll(\PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            return [
                'id' => (int)$row['bpoID'],
                'observedAt' => gmdate('c', (int)$row['bpoObserved']),
                'providers' => json_decode($row['bpoBody'], true, 32, JSON_THROW_ON_ERROR),
            ];
        }, $rows);
    }

    /**
     * Save a revision validated against one server-selected discovery report.
     * The caller resolves the report from an authorized host observation.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $desired
     * @param array<string, mixed> $discovery
     */
    public static function save(
        int $modelID,
        string $name,
        int $expectedRevision,
        bool $makeDefault,
        array $target,
        array $desired,
        array $discovery
    ): int {
        Authorization::assertPermission('hardwaremodel.edit');
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Edit BIOS profiles on the main server.'), HTTPResponseCodes::HTTP_FORBIDDEN);
        }
        $name = trim($name);
        if ($name === '' || strlen($name) > 128 || preg_match('/\A[^\p{C}]+\z/uD', $name) !== 1) {
            throw new \InvalidArgumentException(_('Enter a valid BIOS profile name.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $settings = BiosProfileComparison::settings($target, $discovery);
        if ($settings === null || count($desired) > 512) {
            throw new \InvalidArgumentException(_('Select a compatible BIOS discovery report.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $managed = [];
        foreach ($desired as $id => $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException(_('A managed BIOS value is invalid.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
            $mode = array_key_exists('mode', $entry) ? $entry['mode'] : 'unmanaged';
            $value = $entry['value'] ?? null;
            if ($mode === 'unmanaged') {
                continue;
            }
            $setting = $settings[$id] ?? [];
            if (!in_array($mode, ['required', 'optional'], true)
                || !BiosProfileComparison::accepts($value, $setting)
                || !BiosProfileComparison::accepts($setting['current'] ?? null, $setting)
            ) {
                throw new \InvalidArgumentException(_('A managed BIOS value is unsupported.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
            $managed[$id] = ['mode' => $mode, 'value' => $value];
        }
        $body = json_encode([
            'target' => array_intersect_key($target, array_flip(['vendor', 'model', 'variant', 'firmware', 'provider'])),
            'desired' => (object)$managed,
        ], JSON_THROW_ON_ERROR);

        return self::$DB->retryTransaction(static function () use ($modelID, $name, $expectedRevision, $makeDefault, $body): int {
            /** @var \PDO $pdo */
            $pdo = self::$DB->link();
            $model = self::_execute($pdo, 'SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = ? FOR UPDATE', [$modelID]);
            $modelName = $model->fetchColumn();
            $model->closeCursor();
            if ($modelName === false) {
                throw new \InvalidArgumentException(_('Hardware model not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
            }
            $profile = self::_execute(
                $pdo,
                'SELECT `hbpID` FROM `hardwareModelBiosProfiles` WHERE `hbpModelID` = ? AND `hbpName` = ?',
                [$modelID, $name]
            );
            $profileID = (int)$profile->fetchColumn();
            $profile->closeCursor();
            $head = self::_execute(
                $pdo,
                'SELECT MAX(`hbrID`) FROM `hardwareModelBiosProfileRevisions` WHERE `hbrProfileID` = ?',
                [$profileID]
            );
            $revision = (int)$head->fetchColumn();
            $head->closeCursor();
            if ($revision !== $expectedRevision) {
                throw new \RuntimeException(_('The BIOS profile changed. Reload it before saving.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            if ($profileID === 0) {
                self::_execute($pdo, 'INSERT INTO `hardwareModelBiosProfiles` (`hbpModelID`, `hbpName`) VALUES (?, ?)', [$modelID, $name]);
                $profileID = (int)$pdo->lastInsertId();
            }
            self::_execute($pdo, 'INSERT INTO `hardwareModelBiosProfileRevisions` (`hbrProfileID`, `hbrBody`) VALUES (?, ?)', [$profileID, $body]);
            $revisionID = (int)$pdo->lastInsertId();
            if ($makeDefault) {
                self::_execute($pdo, 'UPDATE `hardwareModelBiosProfiles` SET `hbpDefaultModelID` = NULL WHERE `hbpDefaultModelID` = ?', [$modelID]);
            }
            self::_execute(
                $pdo,
                'UPDATE `hardwareModelBiosProfiles` SET `hbpDefaultModelID` = ? WHERE `hbpID` = ? AND `hbpModelID` = ?',
                [$makeDefault ? $modelID : null, $profileID, $modelID]
            );
            if (!Audit::recordAside([
                'type' => 'hardwaremodel.biosprofile',
                'subjectType' => 'hardwaremodel',
                'subjectID' => $modelID,
                'subjectLabel' => (string)$modelName,
                'permission' => 'hardwaremodel.edit',
                'affectedCount' => 1,
                'renderable' => 1,
                'text' => json_encode([
                    'profile' => $name, 'before' => $revision, 'after' => $revisionID, 'default' => $makeDefault,
                ], JSON_THROW_ON_ERROR),
            ])) {
                throw new \RuntimeException(_('Could not audit the BIOS profile revision.'));
            }
            return $revisionID;
        });
    }

    /**
     * Resolve a specific model-bound revision. If no revision is supplied,
     * resolve the model default's current head for a newly queued task.
     * The caller must authorize the model view or the bound task first.
     *
     * @return array{id: int, body: string}|null
     */
    public static function revision(int $modelID, ?int $revisionID = null): ?array
    {
        $sql = 'SELECT r.`hbrID`, r.`hbrBody` FROM `hardwareModelBiosProfiles` p '
            . 'JOIN `hardwareModelBiosProfileRevisions` r ON r.`hbrProfileID` = p.`hbpID` '
            . 'WHERE p.`hbpModelID` = ? AND ';
        $sql .= $revisionID === null
            ? 'p.`hbpDefaultModelID` = ? ORDER BY r.`hbrID` DESC LIMIT 1'
            : 'r.`hbrID` = ?';
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $statement = self::_execute($pdo, $sql, [$modelID, $revisionID ?? $modelID]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        return $row === false ? null : ['id' => (int)$row['hbrID'], 'body' => (string)$row['hbrBody']];
    }

    /** @param array<int, int|string|null> $parameters */
    private static function _execute(\PDO $pdo, string $sql, array $parameters): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new \RuntimeException(_('Could not access the BIOS profile catalog.'));
        }
        return $statement;
    }
}
