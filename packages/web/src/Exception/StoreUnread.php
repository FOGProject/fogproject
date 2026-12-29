<?php
/**
 * Nobody can tell whether an image needs a folder through another storage node.
 *
 * PHP version 7.4+
 *
 * @category StoreUnread
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error StoreUser::folderUser() throws (#4177). The reasons:
 *
 *  - a storage node is off, or a folder or .mntcheck file cannot be read;
 *  - a disk that had an ID shows another one or none, so it is possibly not
 *    mounted;
 *  - a folder has the ID of a store, and a probe file cannot tell whether it is
 *    that store, or this is a preview, which writes none;
 *  - more folders than StoreUser::PROBES have a .mntcheck file to check;
 *  - a folder has a .mntcheck file with no ID, and a known store does not show
 *    its ID now;
 *  - the node of the folder got another address or SSH port;
 *  - an image or a node that can need the folder changed during the check.
 *
 * Its code is the ID of the storage node to look at, as in
 * StoragePaths::folderNeededBy(). The preview of an engine change needs a class
 * of its own for it: there the only reason is an address that does not resolve.
 *
 * @category StoreUnread
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StoreUnread extends \DomainException
{
    /**
     * The node does not say what a folder is.
     *
     * @var string
     */
    const UNREAD = 'unread';
    /**
     * Two folders have one ID, and nobody can tell whether they are one folder.
     *
     * @var string
     */
    const SAME_ID = 'same_id';
    /**
     * Too many folders have a .mntcheck file to check.
     *
     * @var string
     */
    const LIMIT = 'limit';
    /**
     * Another reason. The message has it.
     *
     * @var string
     */
    const OTHER = 'other';
    /**
     * One of the constants, for a text of the caller's own. The message can
     * name nodes that a user may not see.
     *
     * @var string
     */
    public $reason;

    /**
     * @param string $message the text for the log
     * @param int    $nodeID  the storage node to look at
     * @param string $reason  one of the constants
     */
    public function __construct(string $message, int $nodeID, string $reason = self::UNREAD)
    {
        parent::__construct($message, $nodeID);
        $this->reason = $reason;
    }
}
