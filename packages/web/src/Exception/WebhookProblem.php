<?php
/**
 * The refusal the webhook endpoint service throws.
 *
 * PHP version 7.4+
 *
 * @category WebhookProblem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The refusal FOG\Webhook\Endpoints throws (ADR 0051 section 6).
 *
 * One endpoint service serves two callers: the REST routes and the
 * Webhooks page. Each one turns this error into its own answer. It carries
 * the HTTP status, the stable problem code of ADR 0049, and the field a
 * validation refusal names. A separate class, caught by instanceof, keeps a
 * database error from being taken for a refusal.
 *
 * @category WebhookProblem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookProblem extends \Exception
{
    /**
     * The HTTP status the caller answers with.
     *
     * @var int
     */
    public $status;

    /**
     * The problem code (ADR 0049), for example validation.invalid.
     *
     * @var string
     */
    public $problemCode;

    /**
     * The request field a validation refusal is about, or ''.
     *
     * @var string
     */
    public $field;

    /**
     * Builds the refusal.
     *
     * @param string $message     The text for the client.
     * @param int    $status      The HTTP status.
     * @param string $problemCode The problem code.
     * @param string $field       The field, for a validation refusal.
     */
    public function __construct(
        $message,
        $status,
        $problemCode,
        $field = ''
    ) {
        parent::__construct((string)$message);
        $this->status = (int)$status;
        $this->problemCode = (string)$problemCode;
        $this->field = (string)$field;
    }
}
