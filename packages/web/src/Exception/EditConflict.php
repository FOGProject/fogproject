<?php
/**
 * The error a save throws when two users changed the same column.
 *
 * PHP version 7.4+
 *
 * @category EditConflict
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error FOGController::save() throws on an edit conflict (#2693).
 *
 * An edit page sent back what it showed. The user changed a column, and
 * another writer changed the same column since the page loaded. Nothing is
 * written. FOGPagePost::handleEditPost() answers it as HTTP 409. A separate
 * class, caught by instanceof, keeps a database or hook error that happens
 * to carry code 409 from being taken for an edit conflict.
 *
 * @category EditConflict
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class EditConflict extends \Exception
{
    /**
     * One entry per conflicting field, as the thrower built it.
     *
     * A scalar entry: field, yours, theirs, yoursHash, theirsHash,
     * baseHash. A secret entry has no yours or theirs: the thrower strips
     * them, so a value never sits in the exception. A list entry: field,
     * list => true, yours and theirs as ['added' => [], 'removed' => []].
     * FOGPagePost::handleEditPost() turns these into the 409 body.
     *
     * @var array
     */
    private $conflicts = [];

    /**
     * Construct.
     *
     * @param string $message   the sentence for an old page's toast
     * @param array  $conflicts the conflicting fields
     */
    public function __construct($message = '', array $conflicts = [])
    {
        parent::__construct((string)$message);
        $this->conflicts = $conflicts;
    }

    /**
     * The conflicting fields.
     *
     * @return array
     */
    public function conflicts()
    {
        return $this->conflicts;
    }
}
