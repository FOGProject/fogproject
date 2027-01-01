<?php
/**
 * The image deploy policy: whether a deploy needs a verified copy.
 *
 * PHP version 7.4+
 *
 * @category DeployPolicy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\StorageGroup;
use FOG\Items\TaskLog;
use FOG\Managers\ImageManifestFileManager;

/**
 * Decides what a deploy does when the copy of the image on its node is not
 * verified (#2429, phase 2).
 *
 * One global setting, IMAGEVERIFYDEPLOYPOLICY, holds the mode:
 *
 *  - off: no change in behavior. No verification query runs.
 *  - warn: the deploy goes ahead on the node it would have used. A copy that
 *    is not verified leaves one line in the FOG log and in the task's log.
 *  - require: a deploy uses only a node whose copy is verified. A node with no
 *    verified copy is never handed to a client.
 *
 * "Verified" is the rule in copyIsVerified(), and nothing else decides it. A
 * copy is verified when the node's imageVerifications row is verified at the
 * image's current generation, and, when IMAGEVERIFYVALIDDAYS is above 0, its
 * files were read within that many days. Not Verified, Pending, Stale,
 * Expired, Failed, Unavailable and no row at all are not verified.
 *
 * The rule has two layers. Selection (filterCandidates()) steers a node pick
 * to a verified node, so a group with one good node still deploys. The
 * hand-off (assertNodeVerified()) is the guarantee: every place that gives FOS a node
 * calls it last, on the node it is about to give.
 *
 * @category DeployPolicy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DeployPolicy extends FOGBase
{
    /**
     * The globalSettings key of the mode.
     *
     * @var string
     */
    const SETTING = 'IMAGEVERIFYDEPLOYPOLICY';
    /**
     * Mode: the deploy is not checked.
     *
     * @var string
     */
    const OFF = 'off';
    /**
     * Mode: the deploy goes ahead, and an unverified copy is logged.
     *
     * @var string
     */
    const WARN = 'warn';
    /**
     * Mode: the deploy needs a verified copy.
     *
     * @var string
     */
    const REQUIRE = 'require';
    /**
     * The legacy image rule.
     *
     * An image captured before image verification existed has generation 0,
     * and no node has a row for it until an administrator asks for a Verify.
     * False: such an image has no verified copy, so Require Verified refuses it
     * until someone verifies it. True would let a generation 0 image with no
     * row deploy. This is the one place that decision is made. See
     * copyIsVerified().
     *
     * @var bool
     */
    const LEGACY_UNVERIFIED_IS_VERIFIED = false;
    /**
     * The warn scopes already written, so a deploy leaves one line however
     * often its path asks. The key is the caller's scope, a task or a
     * multicast session.
     *
     * @var array
     */
    private static $_warned = [];
    /**
     * The mode, from the setting.
     *
     * @return string One of OFF, WARN or REQUIRE. An unknown value is OFF.
     */
    public static function mode()
    {
        $mode = strtolower(trim((string)self::getSetting(self::SETTING)));
        if (self::WARN === $mode || self::REQUIRE === $mode) {
            return $mode;
        }
        return self::OFF;
    }
    /**
     * Whether the mode is Off. A caller asks this first, so that Off builds
     * no argument and loads nothing.
     *
     * @return bool
     */
    public static function isOff()
    {
        return self::OFF === self::mode();
    }
    /**
     * Whether the mode is Require Verified.
     *
     * @return bool
     */
    public static function isRequired()
    {
        return self::REQUIRE === self::mode();
    }
    /**
     * The image a deploy reads, for the policy.
     *
     * @param bool   $isImaging Whether the task images a disk.
     * @param object $Task      The task.
     * @param object $TaskType  The task type.
     * @param object $Image     The task's image.
     *
     * @return int|null The image id; null for a capture and for a task that
     *                  images nothing, which have no copy to read.
     */
    public static function deployImageID($isImaging, $Task, $TaskType, $Image)
    {
        if (!$isImaging || $Task->isCapture() || $TaskType->isCapture()) {
            return null;
        }
        return (int)$Image->get('id');
    }
    /**
     * The rule: is one node's copy of an image verified?
     *
     * @param string|null $state           ivState; null when the node has no row
     * @param int         $generation      ivGeneration of the row
     * @param int         $imageGeneration The image's current generation
     * @param string|null $readAt          ivReadAt of the row, null if unknown
     * @param string|null $cutoff          Reads before this are too old; null
     *                                     when IMAGEVERIFYVALIDDAYS is 0
     *
     * @return bool
     */
    public static function copyIsVerified(
        $state,
        $generation,
        $imageGeneration,
        $readAt = null,
        $cutoff = null
    ) {
        // The legacy image branch. A generation 0 image with no row for the
        // node has never been checked. LEGACY_UNVERIFIED_IS_VERIFIED says
        // what that means; the answer is not derived from the state below.
        if (null === $state && 0 === (int)$imageGeneration) {
            return self::LEGACY_UNVERIFIED_IS_VERIFIED;
        }
        // An Expired copy (read too long ago) is not Verified.
        return ImageIntegrity::VERIFIED === ImageIntegrity::derive(
            $state,
            $generation,
            $imageGeneration,
            $readAt,
            $cutoff
        );
    }
    /**
     * What each node's copy of one image is, in one query.
     *
     * @param int   $imageID The image.
     * @param array $nodeIDs The storage node ids to read.
     *
     * @return array nodeID => ['verified' => bool, 'state' => string], the
     *               state being a key of ImageIntegrity::STATES. Every id in
     *               $nodeIDs has an entry.
     */
    public static function nodeStates($imageID, array $nodeIDs)
    {
        $ids = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (count($ids) < 1) {
            return [];
        }
        $binds = [':image' => (int)$imageID];
        $marks = [];
        foreach ($ids as $i => $id) {
            $marks[] = ':n' . $i;
            $binds[':n' . $i] = $id;
        }
        $rows = self::$DB->query(
            'SELECT `images`.`imageGeneration` AS `imggen`, '
            . '`imageVerifications`.`ivNodeID` AS `nid`, '
            . '`imageVerifications`.`ivState` AS `state`, '
            . '`imageVerifications`.`ivGeneration` AS `gen`, '
            . '`imageVerifications`.`ivReadAt` AS `readat` '
            . 'FROM `images` '
            . 'LEFT OUTER JOIN `imageVerifications` ON '
            . '`imageVerifications`.`ivImageID` = `images`.`imageID` '
            . 'AND `imageVerifications`.`ivNodeID` IN ('
            . implode(',', $marks) . ') '
            . 'WHERE `images`.`imageID` = :image',
            [],
            $binds
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $imageGeneration = 0;
        $have = [];
        foreach ($rows as $row) {
            $imageGeneration = (int)$row['imggen'];
            if (null !== $row['nid']) {
                $have[(int)$row['nid']] = $row;
            }
        }
        // The validity period: null when IMAGEVERIFYVALIDDAYS is 0, so the
        // result is the one it was before the setting existed. A cached
        // setting read, not a query.
        $cutoff = ImageIntegrity::validCutoff();
        $out = [];
        foreach ($ids as $id) {
            $row = $have[$id] ?? null;
            $state = null === $row ? null : (string)$row['state'];
            $generation = null === $row ? 0 : (int)$row['gen'];
            $readAt = null === $row ? null : $row['readat'];
            $out[$id] = [
                'verified' => self::copyIsVerified(
                    $state,
                    $generation,
                    $imageGeneration,
                    $readAt,
                    $cutoff
                ),
                'state' => ImageIntegrity::derive(
                    $state,
                    $generation,
                    $imageGeneration,
                    $readAt,
                    $cutoff
                )
            ];
        }
        return $out;
    }
    /**
     * The nodes whose copy of an image is verified for its current generation.
     *
     * @param int   $imageID The image.
     * @param array $nodeIDs The candidate storage node ids.
     *
     * @return array The subset, as ints, in the order given.
     */
    public static function verifiedNodeIDs($imageID, array $nodeIDs)
    {
        $out = [];
        $states = self::nodeStates($imageID, $nodeIDs);
        foreach ($nodeIDs as $id) {
            if (!empty($states[(int)$id]['verified'])) {
                $out[] = (int)$id;
            }
        }
        return $out;
    }
    /**
     * The candidate nodes a deploy may pick from.
     *
     * Under Require Verified the verified subset. Under Off and Warn the input
     * unchanged, and no verification query runs.
     *
     * @param int   $imageID The image.
     * @param array $nodeIDs The candidate storage node ids.
     *
     * @return array
     */
    public static function filterCandidates($imageID, array $nodeIDs)
    {
        if (!self::isRequired()) {
            return $nodeIDs;
        }
        return self::verifiedNodeIDs($imageID, $nodeIDs);
    }
    /**
     * The message of a refusal when no node of a group has a verified copy.
     *
     * @param int    $imageID   The image.
     * @param string $groupName The storage group.
     *
     * @return string
     */
    public static function noVerifiedCopyMessage($imageID, $groupName)
    {
        return sprintf(
            _('Image %s has no verified copy on any node in storage group %s (policy Require Verified)'),
            WimEdition::shownName((int)$imageID),
            $groupName
        ) . self::_whyUnchecked((int)$imageID);
    }
    /**
     * Refuses a deploy of an image that has no verified copy in any of its
     * storage groups.
     *
     * The creation layer of a group deploy: it gives the person who makes
     * the tasks a clear reason at once. It asks about every group the image
     * is in, not one, because a plugin routes each host to a group at PXE
     * boot and the verified copy may sit in a group the task does not name.
     * The hand-off check stays the guarantee for the node FOS is given.
     * Under Off and Warn it does nothing and runs no query.
     *
     * The refusal does not name an image that the user may not see: see
     * scopedText().
     *
     * @param object $Image The image the tasks deploy.
     *
     * @throws DeployRefused When no node of any of its groups is verified.
     *
     * @return void
     */
    public static function assertImageHasVerifiedCopy($Image)
    {
        if (!self::isRequired()) {
            return;
        }
        $nodeIDs = [];
        foreach ((array)$Image->get('storagegroups') as $groupID) {
            $nodeIDs = array_merge(
                $nodeIDs,
                (new StorageGroup((int)$groupID))->deployNodeIDs()
            );
        }
        $imageID = (int)$Image->get('id');
        if (count(self::verifiedNodeIDs($imageID, $nodeIDs)) < 1) {
            throw new DeployRefused(
                self::scopedText(
                    sprintf(
                        _('Image %s has no verified copy on any storage node (policy Require Verified)'),
                        WimEdition::shownName($imageID, (string)$Image->get('name'))
                    ) . self::_whyUnchecked($imageID),
                    _('The image has no verified copy on any storage node (policy Require Verified)'),
                    ['image' => WimEdition::shownID($imageID)]
                )
            );
        }
    }
    /**
     * Writes the Warn line for a copy that is not verified, once for a scope.
     *
     * Only Warn writes. Off and Require return before any query, and a
     * Require refusal is assertNodeVerified()'s. The scope is the caller's:
     * a task at its check-in, or a multicast session at its sender start.
     * That makes one line for a deploy, on the one path every deploy takes.
     *
     * @param object      $Image       The image the task deploys.
     * @param object      $StorageNode The node FOS gets.
     * @param string      $scope       What the line is once for, such as
     *                                 'task 12' or 'session 4'.
     * @param object|null $Task        The task, for its log; null for none.
     *
     * @return string|null The line written, for a caller with its own log
     *                     (the multicast daemon); null when nothing was.
     */
    public static function warnIfUnverified(
        $Image,
        $StorageNode,
        $scope,
        $Task = null
    ) {
        if (self::WARN !== self::mode() || isset(self::$_warned[$scope])) {
            return null;
        }
        $label = self::_unverifiedLabel($Image, $StorageNode);
        if (null === $label) {
            return null;
        }
        self::$_warned[$scope] = true;
        $line = sprintf(
            _('Image %s on node %s is not verified (%s); deploying anyway (policy Warn)'),
            WimEdition::shownName((int)$Image->get('id'), (string)$Image->get('name')),
            $StorageNode->get('name'),
            $label
        );
        self::info($line);
        if ($Task && $Task->isValid()) {
            TaskLog::recordState($Task, $line);
        }
        return $line;
    }
    /**
     * The check on one node: refuses under Require Verified and does nothing
     * else. Every place that gives FOS a node, or starts a sender, calls it
     * on the node it is about to give.
     *
     * Warn is not written here. That line belongs to warnIfUnverified(), at
     * the one point every deploy passes.
     *
     * The refusal always names the image and the node, for the machine paths.
     * Where a user gets the text, call assertTaskVerified() or
     * assertSessionVerified().
     *
     * @param object $Image       The image the task deploys.
     * @param object $StorageNode The node the task would use.
     * @param bool   $isMulticast True when the node is a session's master.
     *
     * @throws DeployRefused Under Require Verified, for an unverified copy.
     *
     * @return void
     */
    public static function assertNodeVerified(
        $Image,
        $StorageNode,
        $isMulticast = false
    ) {
        if (!self::isRequired()) {
            return;
        }
        $label = self::_unverifiedLabel($Image, $StorageNode);
        if (null !== $label) {
            throw self::_refusal($Image, $StorageNode, $label, $isMulticast);
        }
    }
    /**
     * The text of a refusal, for the user who gets it (#4647).
     *
     * A user can start a task that uses an object they may not see. One
     * hidden object removes every name. The text with the names then goes to
     * the fault log, so an administrator can still find it.
     *
     * @param string $named   The text with the names.
     * @param string $unnamed The text without the names of $objects.
     * @param array  $objects The objects to ask about: node => id.
     *
     * @return string
     */
    public static function scopedText($named, $unnamed, array $objects)
    {
        foreach ($objects as $node => $id) {
            if (!Authorization::objectInScope($node, $id)) {
                self::logFault($named);
                return $unnamed;
            }
        }
        return $named;
    }
    /**
     * The check on the node a listener chose for a task: assertNodeVerified()
     * with a text for the user (#4647).
     *
     * @param object $Image       The image the task deploys.
     * @param object $StorageNode The node the task would use.
     *
     * @throws DeployRefused Under Require Verified, for an unverified copy.
     *
     * @return void
     */
    public static function assertTaskVerified($Image, $StorageNode)
    {
        self::_assertVerifiedForUser(
            $Image,
            $StorageNode,
            false,
            _('The image is not verified on the storage node that this deploy would use; the deploy is refused (policy Require Verified)')
        );
    }
    /**
     * The check on the master node of a multicast session, when the session
     * or its tasks are made or changed (#4643): assertNodeVerified() with a
     * text for the user.
     *
     * @param object $Image       The image the session sends.
     * @param object $StorageNode The node that sends it.
     *
     * @throws DeployRefused Under Require Verified, for an unverified copy.
     *
     * @return void
     */
    public static function assertSessionVerified($Image, $StorageNode)
    {
        self::_assertVerifiedForUser(
            $Image,
            $StorageNode,
            true,
            _('The image is not verified on the master node of the storage group; the multicast session is refused (policy Require Verified)')
        );
    }
    /**
     * assertNodeVerified(), with the refusal put through scopedText().
     *
     * @param object $Image       The image.
     * @param object $StorageNode The node.
     * @param bool   $isMulticast True when the node is a session's master.
     * @param string $unnamed     The refusal without names.
     *
     * @throws DeployRefused Under Require Verified, for an unverified copy.
     *
     * @return void
     */
    private static function _assertVerifiedForUser(
        $Image,
        $StorageNode,
        $isMulticast,
        $unnamed
    ) {
        try {
            self::assertNodeVerified($Image, $StorageNode, $isMulticast);
        } catch (DeployRefused $e) {
            throw new DeployRefused(
                self::scopedText(
                    $e->getMessage(),
                    $unnamed,
                    [
                        'image' => WimEdition::shownID((int)$Image->get('id')),
                        'storagenode' => $StorageNode->get('id')
                    ]
                )
            );
        }
    }
    /**
     * The state label of an unverified copy on a node.
     *
     * @param object $Image       The image.
     * @param object $StorageNode The node.
     *
     * @return string|null The label, null when the copy is verified.
     */
    private static function _unverifiedLabel($Image, $StorageNode)
    {
        $nodeID = (int)$StorageNode->get('id');
        $states = self::nodeStates((int)$Image->get('id'), [$nodeID]);
        if (!empty($states[$nodeID]['verified'])) {
            return null;
        }
        return ImageIntegrity::label(
            $states[$nodeID]['state'] ?? ImageIntegrity::NOT_VERIFIED
        );
    }
    /**
     * The refusal for an unverified copy on one node.
     *
     * @param object $Image       The image.
     * @param object $StorageNode The node.
     * @param string $label       The state label.
     * @param bool   $isMulticast True when the node is a session's master.
     *
     * @return DeployRefused
     */
    private static function _refusal($Image, $StorageNode, $label, $isMulticast)
    {
        // The image that the person picked (#3571).
        $name = WimEdition::shownName((int)$Image->get('id'), (string)$Image->get('name'));
        return new DeployRefused(
            ($isMulticast
                ? sprintf(
                    _('Image %s on master node %s is not verified (%s); the multicast session is refused (policy Require Verified)'),
                    $name,
                    $StorageNode->get('name'),
                    $label
                )
                : sprintf(
                    _('Image %s on node %s is not verified (%s); the deploy is refused (policy Require Verified)'),
                    $name,
                    $StorageNode->get('name'),
                    $label
                )) . self::_whyUnchecked((int)$Image->get('id'))
        );
    }
    /**
     * Why FOG checks no copy of an image, for the end of a refusal (#4582).
     *
     * With two enabled masters in the source group no master records the
     * manifest of a new capture, so no copy can be verified.
     *
     * @param int $imageID The image.
     *
     * @return string '' when that is not the cause, or it cannot be read.
     */
    private static function _whyUnchecked(int $imageID): string
    {
        try {
            // An image with a manifest of its generation is checked.
            if (!ImageSource::hasManyMasters($imageID)
                || (new ImageManifestFileManager())->hasGeneration(
                    $imageID,
                    (int)(new Image($imageID))->get('generation')
                )
            ) {
                return '';
            }
        } catch (\Throwable $e) {
            // The refusal stands without its reason.
            return '';
        }
        return '. ' . _('FOG does not check this image, because the storage group has more than one master node. Keep only one master node.');
    }
}
