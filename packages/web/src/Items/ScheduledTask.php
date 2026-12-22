<?php
/**
 * Scheduled task class.
 *
 * PHP version 7.4+
 *
 * @category ScheduledTask
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\Route;
use FOG\Util\FOGCron;
use FOG\Util\ImagingEngine;
use FOG\Util\Timer;

/**
 * Scheduled task class.
 *
 * @category ScheduledTask
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ScheduledTask extends FOGController
{
    /**
     * The scheduled task table.
     *
     * @var string
     */
    protected $databaseTable = 'scheduledTasks';
    /**
     * The scheduled task fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'stID',
        'name' => 'stName',
        'description' => 'stDesc',
        'type' => 'stType',
        'taskTypeID' => 'stTaskTypeID',
        'minute' => 'stMinute',
        'hour' => 'stHour',
        'dayOfMonth' => 'stDOM',
        'month' => 'stMonth',
        'dayOfWeek' => 'stDOW',
        'isGroupTask' => 'stIsGroup',
        'hostID' => 'stGroupHostID',
        'shutdown' => 'stShutDown',
        'other1' => 'stOther1',
        'other2' => 'stOther2',
        'other3' => 'stOther3',
        'other4' => 'stOther4',
        'other5' => 'stOther5',
        'scheduleTime' => 'stDateTime',
        'isActive' => 'stActive',
        'imageID' => 'stImageID',
        // A scheduled Capture cancels the host's queued snapins first
        // (forum 18325). Own column: stOther1..stOther5 are all in use.
        'cancelSnapins' => 'stCancelSnapins'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'type',
        'taskTypeID',
        'hostID'
    ];
    /**
     * Return the host object.
     *
     * @return object
     */
    public function getHost()
    {
        return new Host($this->get('hostID'));
    }
    /**
     * Return the group object.
     *
     * @return object
     */
    public function getGroup()
    {
        return new Group($this->get('hostID'));
    }
    /**
     * Return the image object.
     *
     * @return object
     */
    public function getImage()
    {
        return new Image($this->get('imageID'));
    }
    /**
     * A schedule and its eventual task must both admit the imaging engine.
     *
     * @return bool|object
     */
    public function save()
    {
        if (!$this->isActive()
            && ((int)$this->get('id') > 0 || isset($this->dirty['isActive']))
        ) {
            return parent::save();
        }
        $type = $this->getTaskType();
        if (!$type->isImagingTask() && !$type->isMulticast()) {
            return parent::save();
        }
        $imageID = (int)$this->get('imageID');
        if ($imageID > 0) {
            ImagingEngine::assertAllowed(new Image($imageID), $type->isMulticast());
        }
        if ($imageID < 1 || $type->isCapture()) {
            if ($this->isGroupBased()) {
                $hosts = (array)$this->getGroup()->get('hosts');
                if ($hosts) {
                    $imageID = self::minId(Route::getIds('host', ['id' => $hosts], 'imageID'));
                    ImagingEngine::assertAllowed(new Image($imageID), $type->isMulticast());
                }
            } else {
                $imageID = (int)$this->getHost()->get('imageID');
                ImagingEngine::assertAllowed(new Image($imageID), $type->isMulticast());
            }
        }
        return parent::save();
    }

    /**
     * Get's the timer (specific to cron really.
     *
     * @return object.
     */
    public function getTimer()
    {
        if ($this->get('type') == 'C') {
            $minute = trim($this->get('minute'));
        } else {
            $minute = trim($this->get('scheduleTime'));
        }
        $hour = trim($this->get('hour'));
        $dom = trim($this->get('dayOfMonth'));
        $month = trim($this->get('month'));
        $dow = trim($this->get('dayOfWeek'));
        return new Timer($minute, $hour, $dom, $month, $dow);
    }
    /**
     * Returns if we are multicast.
     *
     * @return bool
     */
    public function isMulticast()
    {
        return (bool)(new TaskType($this->get('taskTypeID')))
            ->isMulticast();
    }
    /**
     * Returns the scheduled type.
     *
     * @return string
     */
    public function getScheduledType()
    {
        return $this->get('type') == 'C' ? _('Cron') : _('Delayed');
    }
    /**
     * Returns the task type object.
     *
     * @return object
     */
    public function getTaskType()
    {
        return new TaskType($this->get('taskTypeID'));
    }
    /**
     * Returns if this is group based.
     *
     * @return bool
     */
    public function isGroupBased()
    {
        return (bool)$this->get('isGroupTask') > 0;
    }
    /**
     * Returns if active.
     *
     * @return bool
     */
    public function isActive()
    {
        return (bool)$this->get('isActive') > 0;
    }
    /**
     * Gets the next run time.
     *
     * @return string
     */
    public function getTime()
    {
        return self::niceDate()
            ->setTimestamp(
                (
                    $this->get('type') == 'C' ?
                    FOGCron::parse(
                        sprintf(
                            '%s %s %s %s %s',
                            $this->get('minute'),
                            $this->get('hour'),
                            $this->get('dayOfMonth'),
                            $this->get('month'),
                            $this->get('dayOfWeek')
                        )
                    ) :
                    $this->get('scheduleTime')
                )
            )->format('Y-m-d H:i');
    }
    /**
     * Cancels/Removes the tasking.
     *
     * @return bool
     */
    public function cancel()
    {
        return $this->destroy();
    }
}
