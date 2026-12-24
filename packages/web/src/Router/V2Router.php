<?php
/**
 * The dispatcher of /api/v2.
 *
 * PHP version 7.4+
 *
 * @category V2Router
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;

/**
 * Matches a v2 request, runs the gates and prints the answer (ADR 0050).
 *
 * RouteAuth::_openV2() signed the caller in already. The gates are the ones
 * Route::runMatches() runs, in the same order.
 *
 * @category V2Router
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Router extends FOGBase
{
    /**
     * The URL of v2: the webroot and the prefix, with no slash at the end.
     *
     * @return string
     */
    public static function base()
    {
        return Route::$_webrootbase . ApiVersion::V2_SEGMENT;
    }
    /**
     * Answers the request and ends it.
     *
     * @return void
     */
    public static function run()
    {
        $path = (string)substr(Route::$_logicalRequestPath, strlen(self::base()));
        list($route, $id, $allowed) = V2Routes::match((string)self::$reqmethod, $path);
        if (null === $route) {
            self::_unmatched($allowed);
        }
        // Read by Problem, the entity tag, the audit row and the metrics.
        Route::$matches = [
            'target' => null,
            'params' => '' === $route['class'] ? [] : ['class' => $route['class'], 'id' => $id],
            'name' => $route['route']
        ];
        Authorization::requireApiPermission(
            Authorization::resolveApiPermission($route['route'], $route['class']),
            $route['class'],
            $id,
            $route['route']
        );
        Authorization::requireApiObjectScope($route['class'], $id);
        // A list of a service class is read as every other list is.
        $scope = ReadScope::forRoute('list' === $route['op'] ? 'list' : $route['route'], $route['class']);
        try {
            if ($route['secret']) {
                self::_refuseKey();
            } elseif ('POST' === $route['method']) {
                Idempotency::begin(
                    'POST',
                    Route::$_logicalRequestPath,
                    RouteEntityWrite::_idempotencyBody(),
                    self::base() . $path
                );
            }
            list($status, $body, $headers) = V2Handler::handle($scope, $route, $id);
        } catch (\Exception $e) {
            RouteResponse::sendProblem($scope, RouteProblem::caught($e));
            return;
        }
        RouteResponse::sendEntityTag($scope);
        foreach ($headers as $line) {
            header($line, false);
        }
        if ($route['secret']) {
            header('Cache-Control: no-store');
        }
        RouteResponse::sendResponse(
            $status,
            null === $body
                ? ''
                : json_encode(
                    $body,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                )
        );
    }
    /**
     * Refuses an Idempotency-Key on an operation that answers a secret.
     *
     * The store of the keys keeps the answer body for a day. A key that is
     * ignored would promise a safe retry, so it is a 422 and nothing runs.
     *
     * @throws RouteProblem 422.
     *
     * @return void
     */
    private static function _refuseKey()
    {
        if (null !== RouteRequest::requestHeader(Idempotency::SERVER_KEY)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                'idempotency.key_refused',
                _('This operation answers a secret, and the store of the keys would keep it. Send the request without an Idempotency-Key.')
            );
        }
    }
    /**
     * Answers a request no route matches: 405 for a known path, else 404.
     *
     * A caller who may not view the class gets the 403 a matched route gives,
     * as on v1 (#2691).
     *
     * @param array $allowed Method => route, for the path.
     *
     * @return void
     */
    private static function _unmatched(array $allowed)
    {
        if (!count($allowed)) {
            RouteResponse::sendResponse(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound(''));
        }
        $known = reset($allowed);
        $class = $known['class'];
        if ('' !== $class) {
            // A service class with no list is seen by whoever may use the path.
            $list = V2Routes::SERVICES[$class]['routes']['list']
                ?? (isset(V2Routes::SERVICES[$class]) ? $known['route'] : 'list');
            $view = Authorization::resolveApiPermission($list, $class);
            if (!Authorization::can($view)) {
                Authorization::requireApiPermission($view, $class, 0, $list);
            }
        }
        $verbs = array_keys($allowed);
        if (in_array('GET', $verbs, true)) {
            $verbs[] = 'HEAD';
        }
        RouteResponse::refuse(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            'request.method_not_allowed',
            _('Method not allowed.'),
            ['Allow: ' . implode(', ', $verbs)]
        );
    }
}
