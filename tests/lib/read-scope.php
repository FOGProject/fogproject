<?php
/**
 * Reaches the ReadScope behind Route's facades, for tests (ADR 0066).
 *
 * Route holds one private scope and has no public way to it, on purpose: a
 * writer could widen a read or misdirect the secret strip. A test seeds and
 * reads it here, by reflection. A test that calls the read core itself makes
 * its own `new ReadScope()` instead.
 *
 * PHP version 7.4+
 */

use FOG\Router\ReadScope;

/**
 * The scope Route's facades pass on.
 *
 * @return ReadScope
 */
function fogRequestScope(): ReadScope
{
    $scope = new \ReflectionMethod('FOG\\Router\\Route', '_scope');
    $scope->setAccessible(true);
    return $scope->invoke(null);
}

/**
 * Sets one property of a scope, private ones included.
 *
 * @param string         $name  The property.
 * @param mixed          $value The value.
 * @param ReadScope|null $scope The scope; Route's own when null.
 *
 * @return void
 */
function fogScopeSet(string $name, $value, ?ReadScope $scope = null): void
{
    $prop = new \ReflectionProperty(ReadScope::class, $name);
    $prop->setAccessible(true);
    $prop->setValue($scope ?? fogRequestScope(), $value);
}

/**
 * Reads one property of a scope, private ones included.
 *
 * @param string         $name  The property.
 * @param ReadScope|null $scope The scope; Route's own when null.
 *
 * @return mixed
 */
function fogScopeGet(string $name, ?ReadScope $scope = null)
{
    $prop = new \ReflectionProperty(ReadScope::class, $name);
    $prop->setAccessible(true);
    return $prop->getValue($scope ?? fogRequestScope());
}

/**
 * Sends a caught exception the way a Route facade does.
 *
 * @param \Throwable $e The exception.
 *
 * @return void
 */
function fogSendCaught(\Throwable $e): void
{
    \FOG\Router\RouteResponse::sendProblem(
        fogRequestScope(),
        \FOG\Router\RouteProblem::caught($e)
    );
}

/**
 * Calls a service the way a Route facade does: a problem it throws is sent.
 *
 * @param callable $service Calls the service.
 *
 * @return mixed What the service returned.
 */
function fogAnswer(callable $service)
{
    try {
        return $service();
    } catch (\FOG\Router\RouteProblem $e) {
        \FOG\Router\RouteResponse::sendProblem(fogRequestScope(), $e);
    }
    return null;
}
