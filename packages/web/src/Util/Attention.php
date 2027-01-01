<?php
/**
 * What is wrong now, for the "Needs attention" card of the Dashboard (#4370).
 *
 * PHP version 7.4+
 *
 * @category Attention
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\HostDiskHealthManager;
use FOG\Router\Route;

/**
 * One line for each kind of problem that exists now (#4370).
 *
 * The router checks no permission for the Dashboard, so each line checks its
 * own here, before its query. A count holds only what the signed-in user may
 * see. A count that cannot be read is null, never 0: the card must not say
 * that all is well when it does not know.
 *
 * @category Attention
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Attention extends FOGBase
{
    /**
     * How long nodes() starts the check of one more node, in seconds.
     *
     * @var int
     */
    const NODE_SECONDS = 10;
    /**
     * The lines of counts() in their order, each with its permission and its
     * link.
     *
     * @var array
     */
    const LINES = [
        'tasks' => ['task.view', '?node=task&sub=recent&state=failed'],
        // f is the base64 of 'disk health'.
        'disks' => ['host.view', '?node=report&sub=file&f=ZGlzayBoZWFsdGg%3D'],
        // f is the base64 of 'image integrity'.
        'images' => ['image.view', '?node=report&sub=file&f=aW1hZ2UgaW50ZWdyaXR5'],
        'hosts' => ['host.view', '?node=host&sub=pending'],
        'macs' => ['host.view', '?node=host&sub=pendingMacs'],
        'agents' => ['host.view', '?node=host&sub=pendingAgents']
    ];
    /**
     * The clock of nodes(). Null uses microtime(). A test sets a callable
     * that returns seconds.
     *
     * @var callable|null
     */
    public static $now = null;

    /**
     * Every line but the storage nodes. SQL only: it asks no other machine.
     *
     * @throws \RuntimeException when the permissions cannot be read
     *
     * @return array ['items' => list of _item()]
     */
    public static function counts(): array
    {
        $items = [];
        foreach (self::LINES as $key => [$permission, $url]) {
            if (!self::_may($permission)) {
                continue;
            }
            $count = self::_read(
                $key,
                static function () use ($key): ?int {
                    return self::_count($key);
                }
            );
            if (0 !== $count) {
                $items[] = self::_item($key, $count, $url);
            }
        }

        return ['items' => $items];
    }
    /**
     * The storage node line. It asks each enabled node, up to two seconds a
     * node, so the caller closes the session first.
     *
     * @throws \RuntimeException when the permissions cannot be read
     *
     * @return array ['items' => list of _item()], and 'partial' => true when
     *               the time was over before every node was asked
     */
    public static function nodes(): array
    {
        if (!self::_may('storagenode.view')) {
            return ['items' => []];
        }
        $down = [];
        $partial = false;
        $count = self::_read(
            'nodes',
            static function () use (&$down, &$partial): int {
                $ids = [];
                foreach (StorageNode::visibleRows(['isEnabled']) as $row) {
                    if (1 === (int)$row['isEnabled']) {
                        $ids[] = (int)$row['id'];
                    }
                }
                // So that a short time does not leave out the same nodes.
                shuffle($ids);
                $start = self::_now();
                foreach ($ids as $id) {
                    if (self::_now() - $start >= self::NODE_SECONDS) {
                        $partial = true;
                        break;
                    }
                    if (!(new StorageNode($id))->get('online')) {
                        $down[] = $id;
                    }
                }

                return count($down);
            }
        );
        $answer = ['items' => []];
        if (0 !== $count) {
            $answer['items'][] = self::_item(
                'nodes',
                $count,
                1 === $count
                    ? '?node=storagenode&sub=edit&id=' . $down[0]
                    : '?node=storagenode&sub=list'
            );
        }
        if ($partial) {
            $answer['partial'] = true;
        }

        return $answer;
    }
    /**
     * Whether the user holds the permission of a line.
     *
     * A failed read of the permissions looks like "holds none", and an answer
     * with no line would then say that all is well.
     *
     * @param string $permission the permission
     *
     * @throws \RuntimeException when the permissions cannot be read
     *
     * @return bool
     */
    private static function _may(string $permission): bool
    {
        if (Authorization::can($permission)) {
            return true;
        }
        if (Authorization::permissionsUnreadable((int)self::$FOGUser->get('id'))) {
            throw new \RuntimeException('the permissions of the user cannot be read');
        }

        return false;
    }
    /**
     * Runs one count. Null when any read of it failed.
     *
     * The site rules and the custom task types are queries too, and some of
     * them turn a failed read into "no rows". So this compares the number of
     * failed queries and asks SiteScope, beside the error that each count
     * reads itself.
     *
     * @param string   $key  the line, for the log
     * @param callable $work returns the count, or null
     *
     * @return int|null
     */
    private static function _read(string $key, callable $work): ?int
    {
        // The flags last for the request. An earlier line that could not read
        // the sites must not hide this one.
        if (self::_sitesUnread()) {
            SiteScope::forgetCaches();
        }
        $failed = PDODB::$failedQueries;
        // A failed read of Route throws here. It ends the request otherwise.
        Route::$_rethrowDepth++;
        try {
            $count = $work();
        } catch (\Throwable $e) {
            self::logFault('Needs attention, ' . $key . ': ' . $e->getMessage());
            return null;
        } finally {
            Route::$_rethrowDepth--;
        }

        return PDODB::$failedQueries === $failed && !self::_sitesUnread() ? $count : null;
    }
    /**
     * Whether a read of the sites of the user failed. SiteScope then shows
     * nothing, which is not the same as "there is nothing".
     *
     * @return bool
     */
    private static function _sitesUnread(): bool
    {
        $userID = (int)self::$FOGUser->get('id');

        return SiteScope::sitesUnreadable($userID) || SiteScope::boundaryUnreadable($userID);
    }
    /**
     * One count, of the rows that the signed-in user may see.
     *
     * @param string $key one of LINES
     *
     * @return int|null null when the query failed
     */
    private static function _count(string $key): ?int
    {
        switch ($key) {
            case 'tasks':
                return self::_failedTasks();
            case 'disks':
                // As the Disk Health report. visibleSql('host') also hides
                // temporary hosts, which the report shows.
                return HostDiskHealthManager::issueHostCount(
                    Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                );
            case 'images':
                return ImageIntegrity::damagedCount(Route::visibleSql('image'));
            case 'hosts':
                return self::_number(
                    "SELECT COUNT(*) AS `total` FROM `hosts` WHERE `hosts`.`hostPending` = '1'"
                    . Route::visibleSql('host')
                );
            case 'macs':
                return self::_number(
                    "SELECT COUNT(*) AS `total` FROM `hostMAC` WHERE `hostMAC`.`hmPending` = '1'"
                    . Route::visibleSql('macaddressassociation')
                );
            case 'agents':
                return self::_number(
                    'SELECT COUNT(*) AS `total` FROM `agentEnrollment`'
                    . " WHERE `agentEnrollment`.`aeState` = 'pending'"
                    . Route::visibleSql('agentenrollment')
                );
        }
        return null;
    }
    /**
     * The tasks that failed in the last 24 hours and were not done again.
     *
     * Done again: the same host has a newer Complete task of the same type,
     * or both are deploys. A task with no host has no "same host".
     *
     * @return int|null null when the query failed
     */
    private static function _failedTasks(): ?int
    {
        $deploys = implode(',', TaskType::deployIDs(TaskType::OR_THROW));

        return self::_number(
            'SELECT COUNT(*) AS `total` FROM `tasks`'
            . ' WHERE `tasks`.`taskStateID` = ' . (int)TaskState::getFailedState()
            . ' AND `tasks`.`taskStateChangedTime` >= :cutoff'
            . ' AND NOT EXISTS (SELECT 1 FROM `tasks` AS `done`'
            . ' WHERE `done`.`taskHostID` = `tasks`.`taskHostID`'
            . ' AND `done`.`taskHostID` > 0'
            . ' AND `done`.`taskID` > `tasks`.`taskID`'
            . ' AND `done`.`taskStateID` = ' . (int)TaskState::getCompleteState()
            . ' AND (`done`.`taskTypeID` = `tasks`.`taskTypeID`'
            . " OR (`done`.`taskTypeID` IN ($deploys) AND `tasks`.`taskTypeID` IN ($deploys))))"
            . Route::visibleSql('task'),
            [':cutoff' => self::niceDate('-24 hours')->format('Y-m-d H:i:s')]
        );
    }
    /**
     * Runs a statement that selects one number as `total`.
     *
     * @param string $sql    the statement
     * @param array  $params the bound values
     *
     * @return int|null null when the query failed
     */
    private static function _number(string $sql, array $params = []): ?int
    {
        $total = self::$DB->query($sql, [], $params)->fetch()->get('total');

        return self::$DB->error ? null : (int)$total;
    }
    /**
     * One line of the card.
     *
     * @param string   $key   the line
     * @param int|null $count the count, or null when it cannot be read
     * @param string   $url   the page that shows the rows
     *
     * @return array key and count, and with a count also text and url
     */
    private static function _item(string $key, ?int $count, string $url): array
    {
        $item = ['key' => $key, 'count' => $count];
        if (null === $count) {
            return $item;
        }

        return $item + ['text' => sprintf(self::_text($key, $count), $count), 'url' => $url];
    }
    /**
     * The text of a line, with %d for the count.
     *
     * @param string $key   the line
     * @param int    $count the count
     *
     * @return string
     */
    private static function _text(string $key, int $count): string
    {
        switch ($key) {
            case 'tasks':
                return ngettext(
                    '%d task failed in the last 24 hours',
                    '%d tasks failed in the last 24 hours',
                    $count
                );
            case 'nodes':
                return ngettext(
                    '%d storage node does not answer',
                    '%d storage nodes do not answer',
                    $count
                );
            case 'disks':
                return ngettext(
                    '%d computer has a failing or hot disk',
                    '%d computers have a failing or hot disk',
                    $count
                );
            case 'images':
                return ngettext(
                    '%d image has a copy that failed its check or cannot be read',
                    '%d images have a copy that failed its check or cannot be read',
                    $count
                );
            case 'hosts':
                return ngettext('%d pending host', '%d pending hosts', $count);
            case 'macs':
                return ngettext('%d pending MAC', '%d pending MACs', $count);
            case 'agents':
                return ngettext('%d pending agent', '%d pending agents', $count);
        }

        return '%d';
    }
    /**
     * The time now, in seconds.
     *
     * @return float
     */
    private static function _now(): float
    {
        return (float)(null === self::$now ? microtime(true) : (self::$now)());
    }
}
