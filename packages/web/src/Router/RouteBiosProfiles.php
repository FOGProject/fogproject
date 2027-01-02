<?php

declare(strict_types=1);

namespace FOG\Router;

use FOG\Util\BiosProfileCatalog;
use FOG\Util\BiosProfileTask;

/** Native v2 operations for the model catalog and registered comparison. */
final class RouteBiosProfiles
{
    public static function read(int $modelID): array
    {
        $profiles = BiosProfileCatalog::profiles($modelID);
        foreach ($profiles as &$profile) {
            $profile['profile'] = self::_revisionBody($profile['profile']);
        }
        unset($profile);
        return [200, ['profiles' => $profiles], ['Cache-Control: no-store']];
    }

    public static function observations(int $modelID, int $limit, string $cursor): array
    {
        $page = BiosProfileCatalog::observations($modelID, $limit, $cursor);
        foreach ($page['data'] as &$row) {
            $row['providers'] = array_values($row['providers']);
            foreach ($row['providers'] as &$provider) {
                foreach ($provider['settings'] as &$field) {
                    $current = $field['current'];
                    unset($field['current']);
                    $field += self::_typedValue($current);
                }
                unset($field);
            }
            unset($provider);
        }
        unset($row);
        $page['links'] = [
            'next' => $page['page']['nextCursor'] === null ? null : RouteQuery::cursorUrl($page['page']['nextCursor']),
            'prev' => $page['page']['prevCursor'] === null ? null : RouteQuery::cursorUrl($page['page']['prevCursor']),
        ];
        return [200, $page, ['Cache-Control: no-store']];
    }

    public static function result(int $taskID): array
    {
        $result = BiosProfileTask::result($taskID);
        if ($result === null) {
            throw RouteProblem::message(_('There is no recorded BIOS profile result for this task.'), 404);
        }
        $result['settings'] = self::_records($result['settings']);
        return [200, $result, ['Cache-Control: no-store']];
    }

    public static function revision(int $modelID, int $profileID, int $revisionID): array
    {
        $revision = BiosProfileCatalog::revision($modelID, $revisionID, $profileID);
        if ($revision === null) {
            throw RouteProblem::message(_('The BIOS profile revision was not found.'), 404);
        }
        return [200, [
            'revision' => $revision['id'],
            'profile' => self::_revisionBody(json_decode($revision['body'], false, 16, JSON_THROW_ON_ERROR)),
        ], ['Cache-Control: no-store']];
    }

    public static function save(int $modelID, ?int $profileID): array
    {
        $revision = self::saveBody($modelID, RouteRequest::_requestObject(), $profileID);
        $profileID = $profileID ?? BiosProfileCatalog::profileOfRevision($revision);
        return [201, ['id' => $profileID, 'revision' => $revision], [
            'Location: ' . V2Router::base() . '/hardware-models/' . $modelID . '/bios-profiles/'
            . $profileID . '/revisions/' . $revision,
        ]];
    }

    public static function saveBody(int $modelID, \stdClass $body, ?int $profileID = null): int
    {
        $fields = ['observation', 'provider', 'name', 'expectedRevision', 'default', 'desired'];
        if (count(get_object_vars($body)) !== count($fields)
            || !is_int($body->observation ?? null) || $body->observation < 1
            || !is_int($body->expectedRevision ?? null) || $body->expectedRevision < 0
            || !is_string($body->provider ?? null) || !is_string($body->name ?? null)
            || !is_bool($body->default ?? null) || !is_array($body->desired ?? null)
            || ($profileID === null && $body->expectedRevision !== 0)
        ) {
            throw RouteProblem::message(_('Enter a complete BIOS profile revision.'), 400);
        }
        $desired = [];
        foreach ($body->desired as $value) {
            if (!$value instanceof \stdClass || array_diff(array_keys(get_object_vars($value)), ['id', 'mode', 'textValue', 'integerValue'])
                || !is_string($value->mode ?? null) || !is_string($value->id ?? null)
                || isset($desired[$value->id])
                || (property_exists($value, 'textValue') && !is_string($value->textValue))
                || (property_exists($value, 'integerValue') && !is_int($value->integerValue))
                || (isset($value->textValue) && isset($value->integerValue))
            ) {
                throw RouteProblem::message(_('A managed BIOS value is invalid or repeated.'), 400);
            }
            $desired[$value->id] = ['mode' => $value->mode, 'value' => $value->textValue ?? $value->integerValue ?? null];
        }
        return BiosProfileCatalog::saveObserved(
            $modelID,
            $body->observation,
            $body->provider,
            $body->name,
            $body->expectedRevision,
            $body->default,
            $desired,
            $profileID
        );
    }

    public static function change(int $modelID, int $profileID, bool $delete): array
    {
        $name = null;
        if (!$delete) {
            $body = RouteRequest::_requestObject();
            if (count(get_object_vars($body)) !== 1 || !is_string($body->name ?? null)) {
                throw RouteProblem::message(_('Enter a valid BIOS profile name.'), 400);
            }
            $name = $body->name;
        }
        BiosProfileCatalog::change($modelID, $profileID, $name);
        return [204, null, []];
    }

    private static function _revisionBody(\stdClass $profile): array
    {
        $desired = self::_records($profile->desired);
        foreach ($desired as &$entry) {
            $value = $entry['value'];
            unset($entry['value']);
            $entry += self::_typedValue($value);
        }
        unset($entry);
        return ['target' => $profile->target, 'desired' => $desired];
    }

    private static function _typedValue($value): array
    {
        return is_int($value) ? ['integerValue' => $value] : (is_string($value) ? ['textValue' => $value] : []);
    }

    /** Convert the comparison and desired-value indexes to API records. */
    private static function _records($values): array
    {
        $rows = [];
        foreach ((array)$values as $id => $entry) {
            $rows[] = ['id' => $id] + (array)$entry;
        }
        return $rows;
    }
}
