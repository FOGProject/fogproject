<?php
/**
 * The image store routes: list, read and change (#4248).
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Util\ImageStores;
use FOG\Util\StoragePools;

/**
 * The image store routes: list, read and change.
 *
 * The rules, the permissions and what the user can see are in ImageStores. This
 * class only reads the body, and gives a refusal its problem code.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteImageStores extends FOGBase
{
    /**
     * The problem code of each refusal of ImageStores.
     *
     * @var array<int, string>
     */
    private const CODES = [
        HTTPResponseCodes::HTTP_BAD_REQUEST => 'image_store.invalid',
        HTTPResponseCodes::HTTP_NOT_FOUND => 'image_store.not_found'
    ];

    /**
     * The stores that the user can see.
     *
     * @return array{stores: array<int, array<string, mixed>>}
     */
    public static function stores(): array
    {
        return self::_call(static function (): array {
            return ['stores' => ImageStores::listing()];
        });
    }

    /**
     * One store.
     *
     * @param int $id The store.
     *
     * @return array<string, mixed>
     */
    public static function store(int $id): array
    {
        return self::_call(static function () use ($id): array {
            return ImageStores::one($id);
        });
    }

    /**
     * Change the name or the minimum of free space of a store.
     *
     * @param int $id The store.
     *
     * @return array<string, mixed> the store, as store() gives it
     */
    public static function rename(int $id): array
    {
        // Before the body, as ImageStores does. The route asks only for the edit.
        Authorization::assertPermission('storagenode.view');
        $body = (array)RouteRequest::_requestObject();
        foreach (array_keys($body) as $key) {
            if (!in_array((string)$key, ['name', 'minFree'], true)) {
                throw self::_invalid(sprintf(_('The body has an unknown key: %s.'), $key));
            }
        }
        if (!$body) {
            throw self::_invalid(_('Send at least one of name and minFree.'));
        }
        if (array_key_exists('name', $body) && !is_string($body['name'])) {
            throw self::_invalid(_('Send the name as a text.'));
        }
        if (array_key_exists('minFree', $body) && !is_int($body['minFree'])) {
            throw self::_invalid(StoragePools::minFreeText());
        }
        return self::_call(static function () use ($id, $body): array {
            return ImageStores::edit($id, $body);
        });
    }

    /** A 400 for a body that the route cannot use. */
    private static function _invalid(string $text): RouteProblem
    {
        $status = HTTPResponseCodes::HTTP_BAD_REQUEST;
        return RouteProblem::coded($status, self::CODES[$status], $text);
    }

    /**
     * Run a call of ImageStores. Its refusal gets a problem code.
     *
     * A 403 goes on unchanged: it can carry the scope that the token lacks, and
     * the handler reads it from the exception.
     *
     * @throws \Exception
     */
    private static function _call(callable $call): array
    {
        try {
            return $call();
        } catch (\Exception $e) {
            $status = (int)$e->getCode();
            if ($e instanceof \PDOException) {
                throw RouteProblem::caughtWrite($e);
            }
            if (HTTPResponseCodes::HTTP_FORBIDDEN === $status) {
                throw $e;
            }
            // The emitter logs the text of the 500 and does not send it.
            throw RouteProblem::coded(
                isset(self::CODES[$status]) ? $status : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                self::CODES[$status] ?? 'server.internal',
                $e->getMessage()
            );
        }
    }
}
