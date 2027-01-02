<?php
/**
 * What a system of a host last reported for a client certificate (#4440).
 *
 * PHP version 7.4+
 *
 * @category CertificateStatus
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One result of the agent (ADR 0073): a host, a system of that host and a
 * certificate. Only FOG\Agent\CertificateSet writes it, and the API reads it.
 *
 * @category CertificateStatus
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CertificateStatus extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'certificateStatus';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'cstID',
        'hostID' => 'cstHostID',
        'certificateID' => 'cstCertificateID',
        'os' => 'cstOS',
        'status' => 'cstStatus',
        'reason' => 'cstReason',
        'sha256' => 'cstSha256',
        'checked' => 'cstChecked'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'certificateID'
    ];
}
