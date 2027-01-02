<?php

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\ETag;
use FOG\Router\RouteQuery;
use FOG\Service\NodeWrites;

/**
 * Stores model-local BIOS profile revisions. A task may resolve a catalog
 * head when queued and must subsequently load that exact revision by ID.
 */
final class BiosProfileCatalog extends FOGBase
{
    public const EDIT = 'biosprofile.edit';

    /** A model profile is shared by every site that uses the model. */
    public static function assertChangeable(int $modelID): void
    {
        Authorization::assertPermission(self::EDIT);
        Authorization::assertApiObjectScope('hardwaremodel', $modelID);
        if (NodeWrites::active() || Authorization::scopedObjectIDs('host') !== null) {
            throw new \RuntimeException(_('BIOS profiles are shared across sites. Ask an administrator.'), 403);
        }
    }

    /** A model delete also detaches active profiles from the catalog. */
    public static function assertModelsDeletable(array $ids): void
    {
        $pdo = self::$DB->link();
        foreach (array_unique(array_map('intval', $ids)) as $modelID) {
            $row = self::_execute(
                $pdo,
                'SELECT `hbpID` FROM `hardwareModelBiosProfiles` WHERE `hbpModelID` = ? LIMIT 1',
                [$modelID]
            );
            $hasProfiles = $row->fetchColumn() !== false;
            $row->closeCursor();
            if ($hasProfiles) {
                self::assertChangeable($modelID);
            }
        }
    }

    /** Lists model profile heads and eligible observations for the editor. */
    public static function editor(int $modelID, int $limit = 24, string $cursor = ''): array
    {
        $profiles = self::profiles($modelID);
        $page = self::observations($modelID, $limit, $cursor);
        return ['profiles' => $profiles, 'observations' => $page['data'], 'observationPage' => $page['page']];
    }

    public static function profiles(int $modelID): array
    {
        Authorization::assertPermission('hardwaremodel.view');
        Authorization::assertApiObjectScope('hardwaremodel', $modelID);
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $heads = self::_execute(
            $pdo,
            'SELECT p.`hbpID` AS id, p.`hbpName` AS name, p.`hbpDefaultModelID` AS modelDefault, '
            . 'r.`hbrID` AS revision, r.`hbrBody` AS body '
            . 'FROM `hardwareModelBiosProfiles` p JOIN `hardwareModelBiosProfileRevisions` r '
            . 'ON r.`hbrProfileID` = p.`hbpID` AND r.`hbrID` = (SELECT MAX(n.`hbrID`) '
            . 'FROM `hardwareModelBiosProfileRevisions` n WHERE n.`hbrProfileID` = p.`hbpID`) '
            . 'WHERE p.`hbpModelID` = ? ORDER BY p.`hbpName`, p.`hbpID`',
            [$modelID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $profiles = array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'default' => $row['modelDefault'] !== null,
                'revision' => (int)$row['revision'],
                'profile' => json_decode($row['body'], false, 16, JSON_THROW_ON_ERROR),
            ];
        }, $heads);
        return $profiles;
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
        array $desired,
        ?int $profileID = null
    ): int {
        self::assertChangeable($modelID);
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
            ['schema' => 1, 'settings' => $data['settings']] + $data['target'],
            $profileID,
            $observationID
        );
    }

    /** Native cursor envelope over scoped, stable observation ids. */
    public static function observations(int $modelID, int $limit, string $cursor): array
    {
        Authorization::assertPermission('hardwaremodel.view');
        Authorization::assertApiObjectScope('hardwaremodel', $modelID);
        ETag::key();
        $spec = 'id:desc';
        $bind = 'biosProfileObservations/' . $modelID;
        $from = $cursor === '' ? null : RouteQuery::cursorRead($cursor, $spec, 1, $bind);
        $back = ($from['d'] ?? null) === 'p';
        return self::$DB->retryTransaction(static function () use ($modelID, $limit, $spec, $bind, $from, $back): array {
            [$sql, $parameters] = self::_observationQuery($modelID);
            $pdo = self::$DB->link();
            $count = self::_execute($pdo, 'SELECT COUNT(*) ' . $sql, $parameters);
            $total = (int)$count->fetchColumn();
            $count->closeCursor();
            if ($from !== null) {
                $sql .= $back ? ' AND o.`bpoID` > ?' : ' AND o.`bpoID` < ?';
                $parameters[] = (int)$from['k'][0];
            }
            $sql .= ' ORDER BY o.`bpoID` ' . ($back ? 'ASC' : 'DESC') . ' LIMIT ' . ($limit + 1);
            $data = self::_observationRows($sql, $parameters);
            $more = count($data) > $limit;
            if ($more) {
                array_pop($data);
            }
            if ($back) {
                $data = array_reverse($data);
            }
            $next = $data && ($back || $more) ? RouteQuery::cursorMake($spec, [end($data)['id']], 'n', $bind) : null;
            $prev = $data && ($back ? $more : $from !== null)
                ? RouteQuery::cursorMake($spec, [$data[0]['id']], 'p', $bind) : null;
            return ['data' => $data, 'page' => [
                'limit' => $limit, 'returned' => count($data), 'total' => $total,
                'nextCursor' => $next, 'prevCursor' => $prev,
            ]];
        });
    }

    private static function _observationQuery(int $modelID): array
    {
        $scope = Authorization::refuses('host.view') ? '1 = 0'
            : Authorization::scopedObjectWhere('host', 'o.`bpoHostID`');
        $sql = 'FROM `biosProfileObservations` o '
            . 'JOIN `hosts` h ON h.`hostID` = o.`bpoHostID` AND h.`hostHardwareModelID` = o.`bpoModelID` '
            . 'WHERE o.`bpoModelID` = ?';
        $parameters = [$modelID];
        if ($scope !== null) {
            $sql .= ' AND (' . $scope . ')';
        }
        return [$sql, $parameters];
    }

    /** @return array<int, array> */
    private static function _observations(int $modelID, int $observationID): array
    {
        [$sql, $parameters] = self::_observationQuery($modelID);
        return self::_observationRows($sql . ' AND o.`bpoID` = ?', array_merge($parameters, [$observationID]));
    }

    /** @return array<int, array> */
    private static function _observationRows(string $sql, array $parameters): array
    {
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $rows = self::_execute($pdo, 'SELECT o.`bpoID`, o.`bpoObserved`, o.`bpoBody` ' . $sql, $parameters)->fetchAll(\PDO::FETCH_ASSOC);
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
        array $discovery,
        ?int $profileID = null,
        ?int $sourceObservationID = null
    ): int {
        self::assertChangeable($modelID);
        $name = trim($name);
        if ($name === '' || strlen($name) > 128 || preg_match('/\A[^\p{C}]+\z/uD', $name) !== 1) {
            throw new \InvalidArgumentException(_('Enter a valid BIOS profile name.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        if ($profileID === null && $expectedRevision !== 0) {
            throw new \InvalidArgumentException(_('Select the BIOS profile ID before saving a revision.'), 400);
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
            $managed[$id] = ['mode' => $mode, 'type' => $setting['type'], 'value' => $value];
        }
        $body = json_encode([
            'target' => BiosProfileComparison::targetIdentity($target),
            'desired' => (object)$managed,
            'observationId' => $sourceObservationID,
        ], JSON_THROW_ON_ERROR);

        return self::$DB->retryTransaction(static function () use ($modelID, $name, $expectedRevision, $makeDefault, $body, $profileID): int {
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
                'SELECT `hbpID`, `hbpName` FROM `hardwareModelBiosProfiles` WHERE `hbpModelID` = ? AND '
                . ($profileID === null ? '`hbpName` = ?' : '`hbpID` = ?'),
                [$modelID, $profileID ?? $name]
            );
            $row = $profile->fetch(\PDO::FETCH_ASSOC);
            $profile->closeCursor();
            if ($profileID !== null && $row === false) {
                throw new \RuntimeException(_('The BIOS profile was not found.'), 404);
            }
            if ($profileID === null && $row !== false) {
                throw new \RuntimeException(_('This BIOS profile name is already in use.'), 409);
            }
            if ($profileID !== null && $row['hbpName'] !== $name) {
                throw new \RuntimeException(_('The BIOS profile name changed. Reload it before saving.'), 409);
            }
            $profileID = (int)($row['hbpID'] ?? 0);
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
                'permission' => self::EDIT,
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
    public static function revision(int $modelID, ?int $revisionID = null, ?int $profileID = null): ?array
    {
        $sql = 'SELECT r.`hbrID`, r.`hbrBody` FROM `hardwareModelBiosProfiles` p '
            . 'JOIN `hardwareModelBiosProfileRevisions` r ON r.`hbrProfileID` = p.`hbpID` '
            . 'WHERE p.`hbpModelID` = ? AND ';
        $sql .= $revisionID === null
            ? 'p.`hbpDefaultModelID` = ? ORDER BY r.`hbrID` DESC LIMIT 1'
            : 'r.`hbrID` = ?';
        /** @var \PDO $pdo */
        $pdo = self::$DB->link();
        $parameters = [$modelID, $revisionID ?? $modelID];
        if ($profileID !== null && $revisionID !== null) {
            $sql .= ' AND p.`hbpID` = ?';
            $parameters[] = $profileID;
        }
        $statement = self::_execute($pdo, $sql, $parameters);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        return $row === false ? null : ['id' => (int)$row['hbrID'], 'body' => (string)$row['hbrBody']];
    }

    /** A task already authorized against its own immutable binding. */
    public static function pinnedRevision(int $id): ?array
    {
        $statement = self::_execute(
            self::$DB->link(),
            'SELECT `hbrBody` FROM `hardwareModelBiosProfileRevisions` WHERE `hbrID` = ?',
            [$id]
        );
        $body = $statement->fetchColumn();
        $statement->closeCursor();
        return $body === false ? null : ['id' => $id, 'body' => (string)$body];
    }

    public static function profileOfRevision(int $id): int
    {
        $row = self::_execute(
            self::$DB->link(),
            'SELECT `hbrProfileID` FROM `hardwareModelBiosProfileRevisions` WHERE `hbrID` = ?',
            [$id]
        );
        $profileID = (int)$row->fetchColumn();
        $row->closeCursor();
        return $profileID;
    }

    /** A null name archives the profile and detaches the model default. */
    public static function change(int $modelID, int $profileID, ?string $name): void
    {
        self::assertChangeable($modelID);
        if ($name !== null) {
            $name = trim($name);
            if ($name === '' || strlen($name) > 128 || preg_match('/\A[^\p{C}]+\z/uD', $name) !== 1) {
                throw new \InvalidArgumentException(_('Enter a valid BIOS profile name.'), 400);
            }
        }
        self::$DB->retryTransaction(static function () use ($modelID, $profileID, $name): void {
            $pdo = self::$DB->link();
            $model = self::_execute($pdo, 'SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = ? FOR UPDATE', [$modelID]);
            $modelName = $model->fetchColumn();
            $model->closeCursor();
            $profile = self::_execute(
                $pdo,
                'SELECT `hbpName` FROM `hardwareModelBiosProfiles` WHERE `hbpID` = ? AND `hbpModelID` = ?',
                [$profileID, $modelID]
            );
            $oldName = $profile->fetchColumn();
            $profile->closeCursor();
            if ($modelName === false || $oldName === false) {
                throw new \RuntimeException(_('The BIOS profile was not found.'), 404);
            }
            if ($name === null) {
                self::_execute(
                    $pdo,
                    'UPDATE `hardwareModelBiosProfiles` SET `hbpModelID` = NULL, `hbpDefaultModelID` = NULL WHERE `hbpID` = ?',
                    [$profileID]
                );
            } else {
                $existing = self::_execute(
                    $pdo,
                    'SELECT `hbpID` FROM `hardwareModelBiosProfiles` WHERE `hbpModelID` = ? AND `hbpName` = ? AND `hbpID` <> ?',
                    [$modelID, $name, $profileID]
                );
                $conflict = $existing->fetchColumn() !== false;
                $existing->closeCursor();
                if ($conflict) {
                    throw new \RuntimeException(_('This BIOS profile name is already in use.'), 409);
                }
                self::_execute($pdo, 'UPDATE `hardwareModelBiosProfiles` SET `hbpName` = ? WHERE `hbpID` = ?', [$name, $profileID]);
            }
            if (!Audit::recordAside([
                'type' => 'hardwaremodel.biosprofile',
                'subjectType' => 'hardwaremodel',
                'subjectID' => $modelID,
                'subjectLabel' => (string)$modelName,
                'permission' => self::EDIT,
                'affectedCount' => 1,
                'renderable' => 1,
                'text' => json_encode(['profile' => $profileID, 'before' => $oldName, 'after' => $name], JSON_THROW_ON_ERROR),
            ])) {
                throw new \RuntimeException(_('Could not audit the BIOS profile change.'));
            }
        });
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
