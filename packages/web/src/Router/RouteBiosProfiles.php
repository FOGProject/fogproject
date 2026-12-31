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
        return [200, BiosProfileCatalog::editor($modelID), ['Cache-Control: no-store']];
    }

    public static function result(int $taskID): array
    {
        $result = BiosProfileTask::result($taskID);
        if ($result === null) {
            throw RouteProblem::coded(404, 'request.not_found', _('There is no recorded BIOS profile result for this task.'));
        }
        return [200, $result, ['Cache-Control: no-store']];
    }

    public static function revision(int $modelID): array
    {
        $id = RouteRequest::queryParam('revision');
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $id)) {
            throw RouteProblem::coded(400, 'request.invalid', _('Select a BIOS profile revision.'));
        }
        $revision = BiosProfileCatalog::revision($modelID, (int)$id);
        if ($revision === null) {
            throw RouteProblem::coded(404, 'request.not_found', _('The BIOS profile revision was not found.'));
        }
        return [200, ['revision' => $revision['id'], 'profile' => json_decode($revision['body'])], ['Cache-Control: no-store']];
    }

    public static function save(int $modelID): array
    {
        return [201, ['revision' => self::saveBody($modelID, RouteRequest::_requestObject())], []];
    }

    public static function saveBody(int $modelID, \stdClass $body): int
    {
        $fields = ['observation', 'provider', 'name', 'expectedRevision', 'default', 'desired'];
        if (count(get_object_vars($body)) !== count($fields)
            || !is_int($body->observation ?? null) || $body->observation < 1
            || !is_int($body->expectedRevision ?? null) || $body->expectedRevision < 0
            || !is_string($body->provider ?? null) || !is_string($body->name ?? null)
            || !is_bool($body->default ?? null) || !($body->desired ?? null) instanceof \stdClass
        ) {
            throw RouteProblem::coded(400, 'request.invalid', _('Enter a complete BIOS profile revision.'));
        }
        $desired = [];
        foreach (get_object_vars($body->desired) as $key => $value) {
            if (!$value instanceof \stdClass || array_diff(array_keys(get_object_vars($value)), ['mode', 'value'])
                || !is_string($value->mode ?? null)
            ) {
                throw RouteProblem::coded(400, 'request.invalid', _('A managed BIOS value is invalid.'));
            }
            $desired[$key] = get_object_vars($value);
        }
        return BiosProfileCatalog::saveObserved(
            $modelID,
            $body->observation,
            $body->provider,
            $body->name,
            $body->expectedRevision,
            $body->default,
            $desired
        );
    }

    public static function queue(int $hostID): array
    {
        $body = RouteRequest::_requestObject();
        $revision = $body->revision ?? null;
        if (array_diff(array_keys(get_object_vars($body)), ['revision'])
            || ($revision !== null && (!is_int($revision) || $revision < 0))
        ) {
            throw RouteProblem::coded(400, 'request.invalid', _('Select a valid BIOS profile revision.'));
        }
        return [201, ['task' => BiosProfileTask::queue($hostID, $revision)], []];
    }
}
