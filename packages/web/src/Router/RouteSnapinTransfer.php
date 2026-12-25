<?php

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Items\APIToken;
use FOG\Net\ContentToken;
use FOG\Net\SnapinTransfer;

/** The source-only catalog and grant for Remote FOG snapins. */
final class RouteSnapinTransfer
{
    private static function authorize(): int
    {
        if (!Problem::$strict) {
            throw new RouteProblem(404, Problem::notFound('snapintransfer'));
        }
        if (!SnapinTransfer::isHttps()) {
            throw RouteProblem::coded(403, 'auth.https_required', _('This route needs HTTPS.'));
        }
        $id = RouteAuth::bearerTokenID();
        if ($id < 1) {
            throw RouteProblem::coded(401, 'auth.bearer_required', _('This route needs a Bearer API token.'), ['WWW-Authenticate: Bearer']);
        }
        if (!Authorization::can(SnapinTransfer::PERMISSION) || !SnapinTransfer::explicitScope(new APIToken($id))) {
            throw RouteProblem::coded(403, 'auth.forbidden', _('This token does not allow remote snapin pull.'));
        }
        return $id;
    }

    public static function catalog(): array
    {
        self::authorize();
        $after = filter_input(INPUT_GET, 'after', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (false === $after || false === $limit || is_array($_GET['after'] ?? null) || is_array($_GET['limit'] ?? null)) {
            throw RouteProblem::coded(400, 'request.invalid', _('Use a valid cursor and a limit from 1 to 100.'));
        }
        $cursor = $after ?? 0;
        $limit = $limit ?? 100;
        $scope = Authorization::scopedObjectWhere('snapin', 'sID');
        $where = null === $scope || '' === $scope ? '' : ' AND (' . $scope . ')';
        $items = [];
        do {
            $rows = ContentToken::rows(
                'SELECT sID,sName,sSize,sHash,(sArgs <> \'\' OR sRunWithArgs <> \'\') AS hasArguments'
                . ' FROM snapins WHERE sID>:after AND sAllowRemotePull=1 AND sHash REGEXP :sha AND sSize >= 0'
                . $where . ' ORDER BY sID LIMIT 100',
                [':after' => $cursor, ':sha' => '^[0-9a-fA-F]{128}$']
            );
            foreach ($rows as $row) {
                $cursor = (int)$row['sID'];
                if (Authorization::objectInScope('snapin', $cursor)) {
                    $items[] = SnapinTransfer::summary($row);
                    if (count($items) > $limit) {
                        array_pop($items);
                        return ['data' => $items, 'next' => $items[$limit - 1]['id']];
                    }
                }
            }
        } while (count($rows) === 100);
        return ['data' => $items, 'next' => null];
    }

    public static function grant(int $id): array
    {
        $api = self::authorize();
        $row = SnapinTransfer::current($id);
        if (null === $row || !Authorization::objectInScope('snapin', $id)) {
            throw new RouteProblem(404, Problem::notFound('snapin'));
        }
        $offer = SnapinTransfer::offer($id);
        if (null === $offer) {
            throw RouteProblem::coded(409, 'snapintransfer.no_serving_node', _('No server can serve this snapin over HTTPS.'));
        }
        $grant = SnapinTransfer::mint($row, $offer, $api);
        if (null === $grant) {
            throw RouteProblem::coded(500, 'server.internal', _('The transfer grant could not be saved.'));
        }
        return $grant;
    }
}
