<?php
/**
 * A group's client certificate grant (#4440).
 *
 * PHP version 7.4+
 *
 * @category GroupCertificateAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * A group's client certificate grant (ADR 0073). Every member host gets the
 * certificate: Assign\Resolver reads it, and nothing is copied onto a host.
 * To add or remove a row needs certificate.edit
 * (FOG\Assign\CertificateGrants).
 *
 * @category GroupCertificateAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class GroupCertificateAssociation extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'groupCertificateAssoc';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'gcaID',
        'groupID' => 'gcaGroupID',
        'certificateID' => 'gcaCertificateID'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'groupID',
        'certificateID'
    ];
}
