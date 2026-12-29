<?php

namespace FOG\Router;

use FOG\Service\RemotePrinterCatalog;

/** Source-side read-only printer metadata for independent FOG servers. */
final class RoutePrinterCatalog
{
    /**
     * GET /api/v1/printercatalog: one page of the catalog, or one printer.
     *
     * @throws RouteProblem 400, 401, 403, 404 or 503
     *
     * @return array serverId, data and next
     */
    public static function catalog(): array
    {
        RouteAuth::peerToken(
            'printercatalog',
            [RemotePrinterCatalog::class, 'mayExport'],
            _('This token does not allow printer catalog export.')
        );
        $refusal = _('Use a valid printer, cursor or limit.');
        $after = RouteAuth::peerNumber(RouteRequest::queryParam('after'), 0, 2147483647, $refusal);
        $source = RouteAuth::peerNumber(RouteRequest::queryParam('printer'), 0, 2147483647, $refusal);
        $limit = RouteAuth::peerNumber(RouteRequest::queryParam('limit'), 100, 100, $refusal);
        if ($source && $after) {
            throw RouteProblem::coded(400, 'request.invalid', _('Choose a printer or a cursor.'));
        }
        $server = RemotePrinterCatalog::serverId();
        if ('' === $server) {
            throw RouteProblem::coded(503, 'server.unavailable', _('This server has no export identity yet. Try again later.'));
        }
        return RemotePrinterCatalog::export($server, $after, $limit, $source);
    }
}
