<?php

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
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
        // FOG_API_ALLOW_HTTP does not open this route: the grant is a credential.
        if (!HttpsOnly::requestIsHttps($_SERVER, (string)FOGBase::getSetting('FOG_API_TRUSTED_PROXIES'))) {
            throw RouteProblem::coded(403, 'auth.tls_required', _('This route needs HTTPS.'));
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

    /**
     * The value of a query parameter that must be a positive whole number.
     *
     * @param mixed $value   What the request sent, or null.
     * @param int   $default The value when the request does not send it.
     * @param int   $max     The largest value.
     *
     * @throws RouteProblem 400 for any other value.
     */
    private static function positive($value, int $default, int $max): int
    {
        if (null === $value) {
            return $default;
        }
        if (!is_string($value) || 1 !== preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int)$value > $max) {
            throw RouteProblem::coded(400, 'request.invalid', _('Use a valid cursor and a limit from 1 to 100.'));
        }
        return (int)$value;
    }

    public static function catalog(): array
    {
        self::authorize();
        $cursor = self::positive(RouteRequest::queryParam('after'), 0, 2147483647);
        $limit = self::positive(RouteRequest::queryParam('limit'), 100, 100);
        $scope = Authorization::scopedObjectWhere('snapin', 'sID');
        $where = null === $scope || '' === $scope ? '' : ' AND (' . $scope . ')';
        $items = [];
        $next = null;
        do {
            $rows = ContentToken::rows(
                'SELECT sID,sName,sSize,sHash,(sArgs <> \'\' OR sRunWithArgs <> \'\') AS hasArguments'
                . ' FROM snapins WHERE sID>:after AND sAllowRemotePull=1 AND sHash REGEXP :sha AND sSize >= 0'
                . $where . ' ORDER BY sID LIMIT 100',
                [':after' => $cursor, ':sha' => '^[0-9a-fA-F]{128}$']
            );
            foreach ($rows as $row) {
                $cursor = (int)$row['sID'];
                if (!Authorization::objectInScope('snapin', $cursor)) {
                    continue;
                }
                if (count($items) === $limit) {
                    $next = $items[$limit - 1]['id'];
                    break 2;
                }
                $items[] = SnapinTransfer::summary($row);
            }
        } while (count($rows) === 100);
        $offers = SnapinTransfer::offers(array_column($items, 'id'));
        foreach ($items as &$item) {
            $item['transferable'] = isset($offers[$item['id']]);
        }
        unset($item);
        return ['data' => $items, 'next' => $next];
    }

    public static function grant(int $id): array
    {
        $api = self::authorize();
        $row = SnapinTransfer::current($id);
        if (null === $row || !Authorization::objectInScope('snapin', $id)) {
            throw new RouteProblem(404, Problem::notFound('snapin'));
        }
        $offer = SnapinTransfer::offers([$id])[$id] ?? null;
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
