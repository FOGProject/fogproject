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
 * Route::runMatches() runs, in the same order. V2Handler::missing() comes after
 * them: on v1 a missing object passes, and the operation finds it.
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
     * How json_encode() writes each v2 answer.
     */
    const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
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
            if ($route['secret'] && $id) {
                // Before a stored answer is sent again: the caller may have
                // lost the object since.
                V2Scope::assertVisible($route['class'], $id);
            }
            // Before the key, the query and the body: a malformed request
            // must not tell a missing object from a hidden one (#3769).
            $missing = $id ? V2Handler::missing($route, $id) : null;
            if ('POST' === $route['method']) {
                // For a missing object it only repeats what the same request
                // got. Only a create answers its path and the new ID as the
                // Location. The image of create-wim-edition is not under the
                // path of the action (#4143).
                $body = RouteEntityWrite::_idempotencyBody();
                if ('cancel' === $route['op'] && 'task' === $route['class']
                    && isset($_SERVER['HTTP_FOG_TASK_CONFIRMATION'])
                ) {
                    $body .= "\nFOG-Task-Confirmation: " . $_SERVER['HTTP_FOG_TASK_CONFIRMATION'];
                }
                Idempotency::begin(
                    'POST',
                    Route::$_logicalRequestPath,
                    $body,
                    'create' === $route['op'] ? self::base() . $path : '',
                    $route['secret'],
                    null !== $missing
                );
            }
            if (null !== $missing) {
                throw $missing;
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
            // A stream is a finished answer (HTTPResponseCodes::spoolRows()).
            null === $body ? '' : (is_resource($body) ? $body : json_encode($body, self::JSON))
        );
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
