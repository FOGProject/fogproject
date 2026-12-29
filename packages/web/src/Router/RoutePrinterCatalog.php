<?php

namespace FOG\Router;

use FOG\Service\RemotePrinterCatalog;

/** Source-side read-only printer metadata for independent FOG servers. */
final class RoutePrinterCatalog
{
    public static function catalog(): array
    {
        RouteAuth::peerToken(
            'printercatalog',
            [RemotePrinterCatalog::class, 'mayExport'],
            _('This token does not allow printer catalog export.')
        );
        $after = self::number(RouteRequest::queryParam('after'), 0, 2147483647);
        $source = self::number(RouteRequest::queryParam('printer'), 0, 2147483647);
        $limit = self::number(RouteRequest::queryParam('limit'), 100, 100);
        if ($source && $after) {
            throw RouteProblem::coded(400, 'request.invalid', _('Choose a printer or a cursor.'));
        }
        $server = RemotePrinterCatalog::serverId();
        if ('' === $server) {
            throw RouteProblem::coded(503, 'server.unavailable', _('This server has no export identity yet. Try again later.'));
        }
        return RemotePrinterCatalog::export($server, $after, $limit, $source);
    }

    /** The value of a query parameter that must be a positive whole number. */
    private static function number(?string $value, int $default, int $max): int
    {
        if ($value === null) {
            return $default;
        }
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int)$value > $max) {
            throw RouteProblem::coded(400, 'request.invalid', _('Use a valid printer, cursor or limit.'));
        }
        return (int)$value;
    }
}
