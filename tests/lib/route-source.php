<?php
/**
 * The source text of the API router, for tests that read it as text.
 *
 * ADR 0066 split src/Router/Route.php into classes under src/Router/Api/.
 * A test that asserts something about "the router code" (a call it never
 * makes, a guard a handler runs) means all of it, so it reads this and not
 * Route.php alone. The Api classes come first: Route keeps a short
 * forwarder for each public method it moved, so a test that lifts a method
 * body by name finds the real body before the forwarder.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Every router source file: src/Router/Api/*.php in name order, then
 * src/Router/Route.php.
 *
 * @return string[] absolute paths
 */
function fogRouteFiles(): array
{
    $router = dirname(__DIR__, 2) . '/packages/web/src/Router';
    $files = glob($router . '/Api/*.php') ?: [];
    sort($files);
    $files[] = $router . '/Route.php';
    return $files;
}

/**
 * The router source as one string, in fogRouteFiles() order.
 *
 * @return string
 */
function fogRouteSource(): string
{
    $src = '';
    foreach (fogRouteFiles() as $file) {
        $src .= (string)file_get_contents($file);
    }
    return $src;
}

/**
 * The file that holds the real body of a router method: an Api class, or
 * Route.php when the method never moved. A Route forwarder does not count.
 *
 * @param string $name The method name.
 *
 * @return string absolute path, or '' when no file declares it
 */
function fogRouteFileOf(string $name): string
{
    $re = '/^    (?:public |protected |private )?(?:static )?function '
        . preg_quote($name, '/') . '\(/m';
    foreach (fogRouteFiles() as $file) {
        if (preg_match($re, (string)file_get_contents($file))) {
            return $file;
        }
    }
    return '';
}
