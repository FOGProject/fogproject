<?php

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\APIToken;
use FOG\Service\RemotePrinterCatalog;

/** Source-side read-only printer metadata for independent FOG servers. */
final class RoutePrinterCatalog
{
    public static function catalog(): array
    {
        if (!Problem::$strict) {
            throw new RouteProblem(404, Problem::notFound('printercatalog'));
        }
        if (!HttpsOnly::requestIsHttps($_SERVER, (string)FOGBase::getSetting('FOG_API_TRUSTED_PROXIES'))) {
            throw RouteProblem::coded(403, 'auth.tls_required', _('This route needs HTTPS.'));
        }
        $id = RouteAuth::bearerTokenID();
        if ($id < 1) {
            throw RouteProblem::coded(401, 'auth.bearer_required', _('This route needs a Bearer API token.'), ['WWW-Authenticate: Bearer']);
        }
        $token = new APIToken($id);
        if (!RemotePrinterCatalog::mayExport($token)) {
            throw RouteProblem::coded(403, 'auth.forbidden', _('This token does not allow printer catalog export.'));
        }
        $after = self::number('after', 0, 2147483647);
        $source = self::number('printer', 0, 2147483647);
        $limit = self::number('limit', 100, 100);
        if ($source && $after) {
            throw RouteProblem::coded(400, 'request.invalid', _('Choose a printer or a cursor.'));
        }
        return RemotePrinterCatalog::export($after, $limit, $source);
    }

    private static function number(string $key, int $default, int $max): int
    {
        $value = RouteRequest::queryParam($key);
        if ($value === null) {
            return $default;
        }
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int)$value > $max) {
            throw RouteProblem::coded(400, 'request.invalid', _('Use a valid printer, cursor or limit.'));
        }
        return (int)$value;
    }
}
