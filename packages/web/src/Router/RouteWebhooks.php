<?php
/**
 * The webhook routes: endpoints, their secret, and their deliveries.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;
use FOG\Exception\WebhookProblem;
use FOG\Webhook\Endpoints;

/**
 * The webhook routes: endpoints, their secret, and their deliveries.
 *
 * FOG\Webhook\Endpoints holds the logic. These handlers read the request and
 * print the answer.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteWebhooks extends FOGBase
{
    /**
     * Answers a webhook refusal and ends the request.
     *
     * The caller cannot tell another owner's endpoint from a missing one: both
     * are 404 with the body of a real miss. Every other refusal carries its
     * stable problem code, and a field refusal also names the field.
     *
     * @param ReadScope $scope The scope of the request.
     * @param WebhookProblem $e The refusal.
     *
     * @return void
     */
    private static function _sendProblem(ReadScope $scope, WebhookProblem $e)
    {
        if (HTTPResponseCodes::HTTP_NOT_FOUND === $e->status) {
            RouteResponse::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('webhook')
            );
            return;
        }
        $extra = '' !== $e->field
            ? RouteEntityWrite::_fieldProblem($e->field, $e->problemCode, $e->getMessage())
            : ['code' => $e->problemCode];
        RouteResponse::setErrorMessage($scope, $e->getMessage(), $e->status, $extra);
    }
    /**
     * Prints one webhook endpoint, or a delivery, as a single object.
     *
     * Through printer(), so the secret strip and the v1 shaping run. The
     * caller names the class for the strip: the row is built without the
     * stored secret fields, and the strip is the second guard. A `secret` key
     * is the plaintext of create and rotate, and is not a stored field.
     *
     * @param ReadScope $scope The scope of the request.
     * @param array  $row       The response object.
     * @param int    $code      The status.
     * @param string $emitClass The class the secret strip and the v1 shaping read.
     *
     * @return void
     */
    private static function _printOne(ReadScope $scope, array $row, $code, $emitClass)
    {
        RoutePrefixShim::_armV1($scope, 'single', $emitClass);
        RouteResponse::printer($scope, $row, $code, $emitClass);
    }
    /**
     * Prints one page of webhook rows in the list shape.
     *
     * @param ReadScope $scope The scope of the request.
     * @param array  $rows      The response rows.
     * @param int    $total     The count over every page.
     * @param int    $start     The first row of this page.
     * @param int    $length    The page size.
     * @param string $emitClass The class that shapes the rows' columns, and that
     *                          the secret strip reads.
     *
     * @return void
     */
    private static function _printList(ReadScope $scope, array $rows, $total, $start, $length, $emitClass)
    {
        $data = RouteListing::paginate(
            $scope,
            [
                'data' => $rows,
                'recordsTotal' => (int)$total,
                'recordsFiltered' => (int)$total
            ],
            ['start' => $start, 'length' => $length]
        );
        $vars = RouteRead::_classVars($emitClass);
        RoutePrefixShim::_armV1(
            $scope,
            'list',
            $emitClass,
            (array)$vars['databaseFields'],
            (string)$vars['databaseTable']
        );
        RouteResponse::printer($scope, $data, HTTPResponseCodes::HTTP_SUCCESS, $emitClass);
    }
    /**
     * Lists the webhook endpoints the caller owns, or all for a '*' holder.
     *
     * @param ReadScope $scope The scope of the request.
     *
     * @return void
     */
    public static function webhookList(ReadScope $scope)
    {
        list($start, $length) = Endpoints::page(
            RouteRequest::queryParam('start'),
            RouteRequest::queryParam('length')
        );
        list($rows, $total) = Endpoints::rows($start, $length);
        self::_printList($scope, $rows, $total, $start, $length, 'webhookendpoint');
    }
    /**
     * Creates a webhook endpoint. The signing secret is in this answer and
     * nowhere else, ever: only its hash and its ciphertext are stored.
     *
     * Idempotency-Key is not read here, on purpose. The replay store keeps
     * the body of the first answer for 24 hours, and that body holds the
     * plaintext secret. A client that must not create twice lists the
     * endpoints first.
     *
     * @param ReadScope $scope The scope of the request.
     *
     * @return void
     */
    public static function webhookCreate(ReadScope $scope)
    {
        $vars = RouteRequest::_requestObject();
        try {
            list($endpoint, $secret) = Endpoints::create(get_object_vars($vars));
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        $row = Endpoints::present($endpoint) + ['secret' => $secret];
        // v1 only: 201 and where the new object lives, as for a generic
        // create (ADR 0050 section 9). Unversioned answers 200.
        if (Problem::$strict) {
            RoutePrefixShim::_v1Location('webhook', $row['id']);
        }
        self::_printOne(
            $scope,
            $row,
            Problem::$strict
                ? HTTPResponseCodes::HTTP_CREATED
                : HTTPResponseCodes::HTTP_SUCCESS,
            'webhookendpoint'
        );
    }
    /**
     * Reads one webhook endpoint.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookGet(ReadScope $scope, $id)
    {
        try {
            $endpoint = Endpoints::findOrFail($id);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        self::_printOne(
            $scope,
            Endpoints::present($endpoint),
            HTTPResponseCodes::HTTP_SUCCESS,
            'webhookendpoint'
        );
    }
    /**
     * Edits a webhook endpoint. PUT and PATCH are this one route.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookUpdate(ReadScope $scope, $id)
    {
        $vars = RouteRequest::_requestObject();
        try {
            $endpoint = Endpoints::update($id, get_object_vars($vars));
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        self::_printOne(
            $scope,
            Endpoints::present($endpoint),
            HTTPResponseCodes::HTTP_SUCCESS,
            'webhookendpoint'
        );
    }
    /**
     * Deletes a webhook endpoint with its deliveries and attempts.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookDelete(ReadScope $scope, $id)
    {
        try {
            Endpoints::delete($id);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        RouteResponse::printer(
            $scope,
            ['id' => (int)$id, 'msg' => _('success')],
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Rotates the signing secret. The new secret is in this answer and
     * nowhere else, ever. The old one keeps working for 24 hours.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookRotate(ReadScope $scope, $id)
    {
        try {
            list($endpoint, $secret) = Endpoints::rotate($id);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        } catch (RouteProblem $e) {
            // Another request has the lock: 503 server.busy.
            RouteResponse::sendProblem($scope, $e);
            return;
        }
        self::_printOne(
            $scope,
            Endpoints::present($endpoint) + ['secret' => $secret],
            HTTPResponseCodes::HTTP_SUCCESS,
            'webhookendpoint'
        );
    }
    /**
     * Queues one test delivery for one endpoint. The sender sends it on its
     * next pass, so the answer is 202 and the delivery is pending.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookTest(ReadScope $scope, $id)
    {
        try {
            $deliveryID = Endpoints::testSend($id);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        RouteResponse::printer(
            $scope,
            ['id' => $deliveryID, 'state' => 'pending'],
            HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
    /**
     * One page of an endpoint's deliveries, newest first.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookDeliveries(ReadScope $scope, $id)
    {
        list($start, $length) = Endpoints::page(
            RouteRequest::queryParam('start'),
            RouteRequest::queryParam('length')
        );
        try {
            list($rows, $total) = Endpoints::deliveries($id, $start, $length);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        // v1 only: attempts[].time leaves as zoned RFC 3339, like every other
        // v1 date-time. The unversioned wire keeps the stored string (ADR 0050).
        if (Problem::$strict) {
            $rows = self::_v1DeliveryTimes($rows);
        }
        self::_printList($scope, $rows, $total, $start, $length, 'webhookdelivery');
    }
    /**
     * Rewrites attempts[].time of delivery rows to v1 spelling.
     *
     * webhookAttempts.watTime is a DATETIME, so V1Shape::dateTimeOut() reads
     * it with the same zone context every other v1 date-time uses. A value it
     * cannot place (the boundary window) answers null, as elsewhere on v1.
     * nextAttempt is not done here: _v1Shape() already shapes it, because it
     * is a databaseFields key of WebhookDelivery (wdlNextAttempt).
     *
     * @param array $rows The rows Endpoints::deliveries() built.
     *
     * @return array
     */
    private static function _v1DeliveryTimes(array $rows)
    {
        $ctx = RoutePrefixShim::_v1Context();
        foreach ($rows as &$row) {
            // Endpoints::deliveries() always sets 'attempts' to an array.
            foreach ($row['attempts'] as $i => $attempt) {
                $row['attempts'][$i]['time'] = V1Shape::dateTimeOut(
                    $attempt['time'],
                    V1Shape::DATETIME,
                    $ctx
                );
            }
        }
        unset($row);
        return $rows;
    }
    /**
     * Puts a dead or delivered delivery back to pending. The sender sends it
     * on its next pass, so the answer is 202.
     *
     * @param ReadScope $scope The scope of the request.
     * @param int $id The delivery.
     *
     * @return void
     */
    public static function webhookRedeliver(ReadScope $scope, $id)
    {
        try {
            Endpoints::redeliver($id);
        } catch (WebhookProblem $e) {
            self::_sendProblem($scope, $e);
            return;
        }
        RouteResponse::printer(
            $scope,
            ['id' => (int)$id, 'state' => 'pending'],
            HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
}
