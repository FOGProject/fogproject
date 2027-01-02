<?php
/**
 * One item of a bundle: a software entry, a snapin or a printer (#2707).
 *
 * PHP version 7.4+
 *
 * @category BundleItem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One item of a bundle: a software entry, a snapin or a printer (#2707).
 *
 * @category BundleItem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BundleItem extends FOGController
{
    /**
     * The kinds of item a bundle holds.
     */
    const TYPES = [
        self::TYPE_SOFTWARE,
        self::TYPE_SNAPIN,
        self::TYPE_PRINTER,
        self::TYPE_CERTIFICATE
    ];
    /**
     * The type of a software item.
     */
    const TYPE_SOFTWARE = 'software';
    /**
     * The type of a snapin item.
     */
    const TYPE_SNAPIN = 'snapin';
    /**
     * The type of a printer item.
     */
    const TYPE_PRINTER = 'printer';
    /**
     * The type of a client certificate item (#4440). To put one in or take
     * one out needs certificate.edit (FOG\Assign\CertificateGrants).
     */
    const TYPE_CERTIFICATE = 'certificate';
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'bundleItems';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'biID',
        'bundleID' => 'biBundleID',
        'type' => 'biType',
        'itemID' => 'biItemID',
        'sequence' => 'biSequence',
        // 'present' or 'absent' for a software item; empty (NULL) uses the
        // entry's own state, as a group link does. Empty for any other type.
        'state' => 'biState'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'bundleID',
        'type',
        'itemID'
    ];
    /**
     * Saves, refusing a type that is not software, snapin, printer or
     * certificate, a bad state, a state on an item that is not software, and
     * a certificate that does not exist.
     *
     * Here and not only on the page, because the REST API sets fields
     * directly.
     *
     * @throws \Exception code 400 for a refused type or state
     *
     * @return object|bool
     */
    public function save()
    {
        $type = (string)$this->get('type');
        if (!in_array($type, self::TYPES, true)) {
            throw new \Exception(
                _('Type must be software, snapin, printer or certificate.'),
                400
            );
        }
        $state = (string)$this->get('state');
        if (self::TYPE_SOFTWARE !== $type && '' !== $state) {
            throw new \Exception(
                _('Only a software item can have a state.'),
                400
            );
        }
        try {
            Software::assertLinkState($state);
        } catch (\Exception $e) {
            // assertLinkState() throws with no code; this is a bad request.
            throw new \Exception($e->getMessage(), 400);
        }
        if (self::TYPE_PRINTER === $type) {
            return self::$DB->transaction(function () {
                Printer::lockForBundleAssignment((int)$this->get('itemID'));
                return parent::save();
            });
        }
        // A certificate that cannot be read must not become a shorter list
        // later (ADR 0073), so a missing one is refused here.
        if (self::TYPE_CERTIFICATE === $type
            && !(new Certificate((int)$this->get('itemID')))->isValid()
        ) {
            throw new \Exception(_('A referenced object does not exist.'), 400);
        }
        if (self::TYPE_CERTIFICATE === $type) {
            return self::$DB->transaction(function () {
                Certificate::lockForBundleAssignment((int)$this->get('itemID'));
                return parent::save();
            });
        }
        return parent::save();
    }
}
