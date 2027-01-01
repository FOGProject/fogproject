<?php
/**
 * One more address of a storage node (#2152).
 *
 * PHP version 7.4+
 *
 * @category NodeAddress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Util\StoragePaths;

/**
 * One more address of a storage node (#2152).
 *
 * The node's own address (ngmHostname) stays its primary address. A row
 * here adds another one, for example the IPv6 address of an IPv4 node, so
 * a multicast session can be sent in either family. The address is always
 * an IP literal in canonicalIP() form: a hostname is refused, because FOS
 * resolves a name itself and picks a family on its own on a dual-stack
 * network. The family is derived from the address on every save.
 *
 * @category NodeAddress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeAddress extends FOGController
{
    /**
     * The IP family of a multicast session (multicastSessions.msFamily) and
     * of an address (naFamily). Auto is a session's family only: the node's
     * primary address decides.
     */
    const FAMILY_AUTO = 0;
    const FAMILY_IPV4 = 4;
    const FAMILY_IPV6 = 6;
    /**
     * Address ranges a node address may not be in, with the reason each is
     * refused. Every server lists its own loopback addresses (getIPAddress()
     * always adds 127.0.0.1 and 127.0.1.1), so a loopback row would make
     * every server that shares the database match this node and take its
     * group's trusted CIDRs. The other ranges are never a node's own
     * unicast address.
     *
     * @var array
     */
    const REFUSED_RANGES = [
        '127.0.0.0/8' => 'loopback',
        '0.0.0.0/32' => 'unspecified',
        '224.0.0.0/4' => 'multicast',
        '169.254.0.0/16' => 'linklocal',
        '::1/128' => 'loopback',
        '::/128' => 'unspecified',
        'ff00::/8' => 'multicast',
        'fe80::/10' => 'linklocal',
        // An IPv4-mapped address stays 16 bytes after canonicalIP(), so the
        // IPv4 ranges above never match it (::ffff:127.0.0.1). Refuse the
        // whole range; the plain IPv4 form is checked as IPv4.
        '::ffff:0:0/96' => 'ipv4mapped',
    ];
    /**
     * The nodeAddresses table.
     *
     * @var string
     */
    protected $databaseTable = 'nodeAddresses';
    /**
     * The nodeAddresses fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'naID',
        'storagenodeID' => 'naStorageNodeID',
        'address' => 'naAddress',
        'family' => 'naFamily',
        'interface' => 'naInterface'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'storagenodeID',
        'address',
        // Derived by save(), never left to a column default.
        'family'
    ];
    /**
     * The IP family of an address: 4, 6, or 0 when it is not an IP literal.
     *
     * @param mixed $address the address
     *
     * @return int
     */
    public static function familyOf($address)
    {
        $address = self::canonicalIP($address);
        if (false !== filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::FAMILY_IPV4;
        }
        if (self::isIPv6($address)) {
            return self::FAMILY_IPV6;
        }
        return self::FAMILY_AUTO;
    }
    /**
     * Whether a value names one IP family (4 or 6), not Auto.
     *
     * @param mixed $family the value
     *
     * @return bool
     */
    public static function isFamily($family)
    {
        return in_array(
            (int)$family,
            [self::FAMILY_IPV4, self::FAMILY_IPV6],
            true
        );
    }
    /**
     * Why an IP literal cannot be a node address, or '' when it can.
     *
     * @param string $address a canonical IP literal
     *
     * @return string the translated refusal, or ''
     */
    public static function refusal($address)
    {
        foreach (self::REFUSED_RANGES as $cidr => $kind) {
            if (!self::ipInCidr($address, $cidr)) {
                continue;
            }
            switch ($kind) {
                case 'loopback':
                    return _('A loopback address cannot be a storage node address');
                case 'unspecified':
                    return _('An unspecified address cannot be a storage node address');
                case 'multicast':
                    return _('A multicast address cannot be a storage node address');
                case 'linklocal':
                    return _('A link-local address cannot be a storage node address');
                case 'ipv4mapped':
                    return _('Enter an IPv4-mapped address as plain IPv4');
                default:
                    // A kind added to REFUSED_RANGES with no message here.
                    throw new \LogicException(
                        sprintf('Unknown refused range kind: %s', $kind)
                    );
            }
        }
        return '';
    }
    /**
     * Refuses to add, change or delete a node's address without full access:
     * a node's address says which machine the server trusts as that node, as
     * StorageNode::FULL_ACCESS_FIELDS does for the primary one. A run with no
     * signed-in user is not limited.
     *
     * @throws \Exception code 403
     *
     * @return void
     */
    public static function assertMayChange()
    {
        Authorization::assertActorPermission(
            '*',
            _('Only a user with full access can add, change or remove a storage node address.')
        );
    }
    /**
     * assertMayChange() for a new row, or a change of the address or the node.
     *
     * @throws \Exception code 403
     *
     * @return void
     */
    public function assertAssignable()
    {
        $id = (int)$this->get('id');
        $stored = $id > 0 ? new self($id) : null;
        if (null === $stored
            || !$stored->isValid()
            || self::canonicalIP($this->get('address')) !== self::canonicalIP($stored->get('address'))
            || (int)$this->get('storagenodeID') !== (int)$stored->get('storagenodeID')
        ) {
            self::assertMayChange();
        }
    }
    /**
     * Deletes the address. Route::deletemass() makes the same check.
     *
     * @param string $key the key to remove
     *
     * @throws \Exception code 403
     *
     * @return bool|object
     */
    public function destroy($key = 'id')
    {
        self::assertMayChange();
        return parent::destroy($key);
    }
    /**
     * Stores the address, refusing one that is not an IP literal or that
     * the node already holds.
     *
     * Checked here, so every writer is covered. The duplicate check is
     * explicit: the unique key alone could let a save overwrite the other
     * row instead of refusing.
     *
     * @throws \Exception code 409 when the address joins two storage nodes, and
     *                    a folder of one overlaps a storage pool of the other
     *
     * @return bool
     */
    public function save()
    {
        $this->assertAssignable();
        if ((int)$this->get('storagenodeID') < 1) {
            throw new \Exception(_('A storage node is required'));
        }
        $address = self::canonicalIP($this->get('address'));
        $family = self::familyOf($address);
        if (!self::isFamily($family)) {
            throw new \Exception(
                _('The address must be an IPv4 or IPv6 address, not a hostname')
            );
        }
        $refusal = self::refusal($address);
        if ('' !== $refusal) {
            throw new \Exception($refusal);
        }
        $ids = Route::getIds(
            'nodeaddress',
            [
                'storagenodeID' => (int)$this->get('storagenodeID'),
                'address' => $address
            ]
        );
        foreach ((array)$ids as $id) {
            if ((int)$id !== (int)$this->get('id')) {
                throw new \Exception(_('This storage node already has that address'));
            }
        }
        $interface = trim((string)$this->get('interface'));
        $this->set('address', $address)
            ->set('family', $family)
            ->set('interface', '' === $interface ? null : $interface);
        if (!DatabaseManager::tableColumns('storageNodePaths')) {
            return parent::save();
        }
        // The address can say that two records are one machine. So this is the
        // check of StorageNode::save(), on the stored rows (#3995).
        $state = [$this->data, $this->original, $this->dirty, $this->editWritten];
        $saved = null;
        try {
            StoragePaths::lookUpNames();
            return self::$DB->transaction(function () use (&$saved) {
                $places = StoragePaths::lockPlaces();
                $saved = parent::save();
                if (!$saved) {
                    throw new \RuntimeException(_('The storage node address could not be saved'));
                }
                StoragePaths::assertStoresApart((int)$this->get('storagenodeID'), $places);
                return $saved;
            });
        } catch (\Throwable $e) {
            [$this->data, $this->original, $this->dirty, $this->editWritten] = $state;
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            if ($e instanceof \PDOException) {
                self::logFault($e->getMessage());
                // For the reference on a page's 500 (#4627).
                Problem::noteFailedSave(self::faultText($e->getMessage()));
                return false;
            }
            if (false === $saved) {
                return false;
            }
            throw $e;
        }
    }
}
