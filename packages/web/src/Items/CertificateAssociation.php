<?php
/**
 * A host's client certificate grant (#4440).
 *
 * PHP version 7.4+
 *
 * @category CertificateAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * A host's client certificate grant (ADR 0073). To add or remove a row needs
 * certificate.edit (FOG\Assign\CertificateGrants).
 *
 * @category CertificateAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CertificateAssociation extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'certificateAssoc';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'caID',
        'hostID' => 'caHostID',
        'certificateID' => 'caCertificateID'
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
