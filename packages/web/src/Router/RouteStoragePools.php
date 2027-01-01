<?php
/**
 * The storage pool routes: list, read, add, change and remove (#4095).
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

use FOG\Base\FOGBase;
use FOG\Util\StoragePools;
use FOG\Util\StoreAttachments;

/**
 * The storage pool routes: list, read, add, change and remove.
 *
 * The rules, the permissions and the scope of the node are in StoragePools.
 * This class only reads the body, and gives a refusal its problem code.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteStoragePools extends FOGBase
{
    /**
     * The pools of a node, with the states that were read last.
     *
     * @param int $nodeID The node.
     *
     * @return array{pools: array<int, array<string, mixed>>}
     */
    public static function pools(int $nodeID): array
    {
        return self::_call(static function () use ($nodeID): array {
            return ['pools' => StoragePools::listing($nodeID)];
        });
    }

    /**
     * The pools of a node, with the states of now.
     *
     * @param int $nodeID The node.
     *
     * @return array{pools: array<int, array<string, mixed>>}
     */
    public static function states(int $nodeID): array
    {
        return self::_call(static function () use ($nodeID): array {
            return ['pools' => StoragePools::readStates($nodeID)];
        });
    }

    /**
     * Refuse a caller who cannot add a pool to this node.
     *
     * The dispatcher calls it before it reads the Idempotency-Key. So a caller
     * who lost the access gets this refusal, not the 422 of Idempotency.
     *
     * @param int $nodeID The node.
     *
     * @return void
     */
    public static function assertCanCreate(int $nodeID): void
    {
        self::_call(static function () use ($nodeID): array {
            StoragePools::assertCanAdd($nodeID);
            return [];
        });
    }

    /**
     * Add a pool.
     *
     * @param int $nodeID The node.
     *
     * @return array<string, mixed> the pool, as pools() gives it, and `notice`
     */
    public static function create(int $nodeID): array
    {
        $body = self::_body(['path', 'minFree', 'sharedFilesystem']);
        if (!is_string($body['path'] ?? null)) {
            throw self::_invalid(_('Send the path of the folder as a text.'));
        }
        $isShared = array_key_exists('sharedFilesystem', $body) ? $body['sharedFilesystem'] : false;
        if (!is_bool($isShared)) {
            throw self::_invalid(_('The value of sharedFilesystem must be true or false.'));
        }
        return self::_call(static function () use ($nodeID, $body, $isShared): array {
            $poolID = StoragePools::add($nodeID, $body['path'], $body['minFree'] ?? 0, $isShared);
            // Before the list: it can change the minimum of the pool.
            $notice = StoreAttachments::attachPool($nodeID, $poolID);
            foreach (StoragePools::listing($nodeID) as $pool) {
                if ($poolID === $pool['id']) {
                    return $pool + ['notice' => $notice];
                }
            }
            // Another request removed it in the meantime.
            throw new \RuntimeException(
                _('This storage pool was not found on the storage node.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        });
    }

    /**
     * Change the minimum, the switch or the default of a pool.
     *
     * @param int $nodeID The node.
     * @param int $poolID The pool.
     *
     * @return array<string, mixed> the pool, and `notice`
     */
    public static function update(int $nodeID, int $poolID): array
    {
        $body = self::_body(['minFree', 'enabled', 'default']);
        if (!$body) {
            throw self::_invalid(_('Send at least one of minFree, enabled and default.'));
        }
        return self::_call(static function () use ($nodeID, $poolID, $body): array {
            return StoragePools::edit($nodeID, $poolID, $body);
        });
    }

    /**
     * Remove a pool.
     *
     * @param int $nodeID The node.
     * @param int $poolID The pool.
     *
     * @return array{notice: ?string}
     */
    public static function delete(int $nodeID, int $poolID): array
    {
        return self::_call(static function () use ($nodeID, $poolID): array {
            return ['notice' => StoragePools::remove($nodeID, $poolID)];
        });
    }

    /**
     * The body, when it is an object that has only these keys.
     *
     * A minimum is a number in JSON. StoragePools also takes the text of a
     * number, because a form sends that.
     *
     * @param string[] $known The keys of the route.
     *
     * @throws RouteProblem code 400
     *
     * @return array<string, mixed>
     */
    private static function _body(array $known): array
    {
        $body = (array)RouteRequest::_requestObject();
        foreach (array_keys($body) as $key) {
            if (!in_array((string)$key, $known, true)) {
                throw self::_invalid(sprintf(_('The body has an unknown key: %s.'), $key));
            }
        }
        if (array_key_exists('minFree', $body) && !is_int($body['minFree'])) {
            throw self::_invalid(StoragePools::minFreeText());
        }
        return $body;
    }

    /** A 400 for a body that the route cannot use. */
    private static function _invalid(string $text): RouteProblem
    {
        return RouteProblem::coded(HTTPResponseCodes::HTTP_BAD_REQUEST, 'storage_pool.invalid', $text);
    }

    /**
     * The answer for a refusal of StoragePools, with its problem code. Null
     * for any other failure.
     *
     * @param \Exception $e What a call of StoragePools threw.
     *
     * @return RouteProblem|null
     */
    public static function refusal(\Exception $e): ?RouteProblem
    {
        $codes = [
            HTTPResponseCodes::HTTP_BAD_REQUEST => 'storage_pool.invalid',
            HTTPResponseCodes::HTTP_NOT_FOUND => 'storage_pool.not_found',
            HTTPResponseCodes::HTTP_CONFLICT => 'storage_pool.conflict'
        ];
        $status = (int)$e->getCode();
        return $e instanceof \PDOException || !isset($codes[$status])
            ? null
            : RouteProblem::coded($status, $codes[$status], $e->getMessage());
    }

    /**
     * What to throw when StoragePools refuses the storage group of an image, or
     * the pool that a create names. v2 documents a 422 there and no 404 (#4164),
     * so it names a field.
     *
     * @param \RuntimeException $e     What the call of StoragePools threw.
     * @param string            $field The v2 field.
     *
     * @return \RuntimeException the same one when it is another failure
     */
    public static function groupRefusal(\RuntimeException $e, string $field): \RuntimeException
    {
        $refusal = self::refusal($e);
        if (null !== $refusal && ApiVersion::isV2()) {
            return V2Entity::refuse([V2Entity::fieldError($field, 'validation.invalid', $e->getMessage())]);
        }
        return $refusal ?? $e;
    }

    /**
     * What to throw when StoragePools cannot give a pool to a new image that asks
     * for Automatic: the 409 of refusal(). On v2 it names the field.
     *
     * @param \RuntimeException $e What the call of StoragePools threw.
     *
     * @return \RuntimeException the same one when it is another failure
     */
    public static function automaticRefusal(\RuntimeException $e): \RuntimeException
    {
        $refusal = self::refusal($e);
        if (null === $refusal || !ApiVersion::isV2()) {
            return $refusal ?? $e;
        }
        $code = 'storage_pool.conflict';
        return RouteProblem::message(
            $e->getMessage(),
            HTTPResponseCodes::HTTP_CONFLICT,
            ['code' => $code, 'errors' => [V2Entity::fieldError('automaticStoragePool', $code, $e->getMessage())]]
        );
    }

    /**
     * Run a call of StoragePools. Its refusal gets a problem code.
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
            if ($e instanceof \PDOException) {
                throw RouteProblem::caughtWrite($e);
            }
            if (HTTPResponseCodes::HTTP_FORBIDDEN === (int)$e->getCode()) {
                throw $e;
            }
            // The emitter logs the text of the 500 and does not send it.
            throw self::refusal($e) ?? RouteProblem::coded(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                'server.internal',
                $e->getMessage()
            );
        }
    }
}
