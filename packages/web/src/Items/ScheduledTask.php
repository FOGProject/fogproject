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
use FOG\Util\FOGCron;
use FOG\Util\ImagingEngine;
use FOG\Util\Timer;
use FOG\Util\WimEdition;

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
     * The schedule types: S is once (delayed), C is cron.
     */
    const TYPES = ['S', 'C'];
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
     * A sent isGroupTask as 0 or 1, or null for a value that is neither.
     *
     * Every write goes through this, by set() or by the API. It reads what a
     * client sends, so "no" is not a group. A stored value is read by get().
     *
     * @param mixed $value the value to read
     *
     * @return int|null
     */
    public static function groupFlag($value)
    {
        if (null === $value || is_bool($value)) {
            return (int)$value;
        }
        $text = is_int($value) || is_string($value)
            ? strtolower((string)$value)
            : null;
        if (in_array($text, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return 1;
        }
        return in_array($text, ['', '0', 'false', 'no', 'n', 'off'], true)
            ? 0
            : null;
    }
    /**
     * Reads isGroupTask as 0 or 1.
     *
     * The column is text, and until the schema step of #3697 runs, a row can
     * hold "y". The scheduler always ran every text but '' and '0' as a
     * group, so this answers the same.
     *
     * @param string $key the key to get
     *
     * @return mixed
     */
    public function get($key = '')
    {
        $value = parent::get($key);

        return 'isGroupTask' === $this->key($key) ? ($value ? 1 : 0) : $value;
    }
    /**
     * Stores only 0 or 1 in isGroupTask (#3697).
     *
     * @param string $key   the key to set
     * @param mixed  $value the value to set
     *
     * @throws \InvalidArgumentException for an isGroupTask that is neither
     *
     * @return object
     */
    public function set($key, $value)
    {
        if ('isGroupTask' === $this->key($key)) {
            $value = self::groupFlag($value);
            if (null === $value) {
                throw new \InvalidArgumentException(
                    _('isGroupTask must be true or false')
                );
            }
        }

        return parent::set($key, $value);
    }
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
        if (!$this->isGroupBased()) {
            Host::assertRegularAssignments([$this->get('hostID')]);
        }
        if (!$this->isActive()
            && ((int)$this->get('id') > 0 || isset($this->dirty['isActive']))
        ) {
            return parent::save();
        }
        $type = $this->getTaskType();
        if (!$type->isImagingTask() && !$type->isMulticast()) {
            return parent::save();
        }
        // The task the schedule creates must pass the creation rule (#3029
        // U5): a WIM image needs a registered host. Judge the image the
        // scheduler's task will carry: a group deploy takes the picked
        // image (Group::createImagePackage()); a host task and a group
        // capture take each host's own image.
        if ($this->isGroupBased()) {
            $hostIDs = array_map('intval', (array)$this->getGroup()->get('hosts'));
            // A stored schedule of a group with no hosts can be older than
            // the check of its image (#3592). An edit of its name or its
            // time is still saved.
            if ($hostIDs || $this->_taskChanged()) {
                Group::assertTaskImagesAllowed(
                    $hostIDs,
                    $type,
                    $type->isDeploy() ? (int)$this->get('imageID') : 0
                );
            }
        } else {
            $Host = $this->getHost();
            $Image = new Image((int)$Host->get('imageID'));
            // The task names the image that holds the file (#3571).
            if (WimEdition::isUnicastDeploy($type)) {
                $Image = WimEdition::forTask($Image)['image'];
            }
            ImagingEngine::assertTaskAllowed(
                $Image,
                (int)$type->get('id'),
                (bool)$type->isMulticast(),
                $Host->isValid() && !$Host->get('pending'),
                false,
                (bool)$type->isCapture(),
                false,
                (int)$Host->get('hardwareModelID')
            );
        }
        return parent::save();
    }
    /**
     * Does this save make a new schedule, or change what the schedule runs?
     *
     * @return bool
     */
    private function _taskChanged(): bool
    {
        // The flags are read as bool elsewhere: 'y' is on, but (int)'y' is 0.
        foreach (['imageID' => 'intval', 'taskTypeID' => 'intval', 'hostID' => 'intval',
            'isGroupTask' => 'boolval', 'isActive' => 'boolval'] as $field => $read
        ) {
            if (!array_key_exists($field, $this->original)
                || $read($this->original[$field]) !== $read($this->get($field))
            ) {
                return true;
            }
        }
        return false;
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
