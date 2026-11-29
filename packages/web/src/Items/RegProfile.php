<?php
/**
 * A Quick Registration Profile (#2201).
 *
 * PHP version 7.4+
 *
 * @category RegProfile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Boot\Registration;
use FOG\Managers\RegProfileManager;
use FOG\Router\Route;

/**
 * A Quick Registration Profile (#2201).
 *
 * A named set of the FOG_QUICKREG_* values. The boot option
 * `regprofile=<slug>` picks one for a registration.
 *
 * @category RegProfile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RegProfile extends FOGController
{
    /**
     * The slug rule: lower case letters, digits and hyphens, 64 at most,
     * starting with a letter or a digit.
     */
    const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';
    /**
     * The profiles table.
     *
     * @var string
     */
    protected $databaseTable = 'regProfiles';
    /**
     * The profile fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rpID',
        'name' => 'rpName',
        'slug' => 'rpSlug',
        'description' => 'rpDesc',
        'mask' => 'rpMask',
        'nextNumber' => 'rpNextNumber',
        'imageID' => 'rpImageID',
        'productKey' => 'rpProductKey',
        'deploy' => 'rpDeploy',
        'enabled' => 'rpEnabled',
        'createdTime' => 'rpCreatedTime',
        'createdBy' => 'rpCreatedBy'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'slug',
        'mask'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'groups'
    ];
    /**
     * Loads the groups a host registered through this profile joins.
     *
     * @return void
     */
    protected function loadGroups()
    {
        $find = ['regprofileID' => $this->get('id')];
        $this->set(
            'groups',
            (array) Route::getIds('regprofilegroup', $find, 'groupID')
        );
    }
    /**
     * Add groups to the profile.
     *
     * @param array $addArray The group ids to add.
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addRemItem('groups', (array) $addArray, 'merge');
    }
    /**
     * Remove groups from the profile.
     *
     * @param array $removeArray The group ids to remove.
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->addRemItem('groups', (array) $removeArray, 'diff');
    }
    /**
     * How many of these ids name a row of the table.
     *
     * A direct count, not Route::getCount(): the question is whether the
     * row exists, not whether the signed-in user may see it.
     *
     * @param string $table  the table (a literal from this class)
     * @param string $column the id column (a literal from this class)
     * @param array  $ids    the ids to look for
     *
     * @return int
     */
    private static function _countRows($table, $column, array $ids)
    {
        $params = [];
        $marks = [];
        foreach (array_values($ids) as $i => $id) {
            $marks[] = ':id' . $i;
            $params[':id' . $i] = (int) $id;
        }
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `total` FROM `' . $table . '` WHERE `'
            . $column . '` IN (' . implode(',', $marks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return (int) ($rows[0]['total'] ?? 0);
    }
    /**
     * Refuses a profile registration cannot use.
     *
     * Here and not only on the page, because the REST API sets fields
     * directly and never sees the page's checks.
     *
     * @throws \InvalidArgumentException on the first thing wrong
     *
     * @return void
     */
    private function _assertUsable()
    {
        $slug = (string) $this->get('slug');
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            throw new \InvalidArgumentException(
                _(
                    'The slug may hold lower case letters, digits and '
                    . 'hyphens, must start with a letter or a digit, and '
                    . 'may be 64 characters at most.'
                )
            );
        }
        if ((new RegProfileManager())->exists(
            $slug,
            $this->get('id'),
            'slug'
        )) {
            throw new \InvalidArgumentException(
                _('A profile already uses this slug.')
            );
        }
        if (Registration::maskPaddingLength($this->get('mask')) < 1) {
            throw new \InvalidArgumentException(
                _(
                    'The hostname mask needs at least one * for the '
                    . 'host number.'
                )
            );
        }
        $next = $this->get('nextNumber');
        if ('' !== (string) $next
            && false === filter_var(
                $next,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0]]
            )
        ) {
            throw new \InvalidArgumentException(
                _('The next number must be a whole number, zero or more.')
            );
        }
        $imageID = $this->get('imageID');
        if ('' !== (string) $imageID && null !== $imageID) {
            $id = filter_var(
                $imageID,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if (false === $id
                || self::_countRows('images', 'imageID', [$id]) < 1
            ) {
                throw new \InvalidArgumentException(
                    _('The image does not exist.')
                );
            }
        }
        if ($this->isDirty('groups')) {
            $groups = array_values(
                array_unique(self::positiveIntIds($this->get('groups')))
            );
            if (count($groups)
                && self::_countRows('groups', 'groupID', $groups)
                    !== count($groups)
            ) {
                throw new \InvalidArgumentException(
                    _('A group in the list does not exist.')
                );
            }
        }
    }
    /**
     * Moves the counter, if it still holds the value the caller saw.
     *
     * A compare-and-set: the UPDATE matches only while rpNextNumber equals
     * $shown. Registrations that claimed numbers since then have moved it,
     * and overwriting would hand their numbers out again.
     *
     * @param mixed $new   the number the administrator wants next
     * @param mixed $shown the number the page showed when it loaded
     *
     * @throws \InvalidArgumentException when the value is bad or the counter
     *                                   moved since the page loaded
     *
     * @return object
     */
    public function changeNextNumber($new, $shown)
    {
        $options = ['options' => ['min_range' => 0]];
        $newInt = filter_var($new, FILTER_VALIDATE_INT, $options);
        $shownInt = filter_var($shown, FILTER_VALIDATE_INT, $options);
        if (false === $newInt || false === $shownInt) {
            throw new \InvalidArgumentException(
                _('The next number must be a whole number, zero or more.')
            );
        }
        $res = self::$DB->query(
            'UPDATE `regProfiles` SET `rpNextNumber`=:new '
            . 'WHERE `rpID`=:id AND `rpNextNumber`=:shown',
            [],
            [
                ':new' => $newInt,
                ':id' => (int) $this->get('id'),
                ':shown' => $shownInt
            ]
        );
        if ($res->error || $res->affectedRows() < 1) {
            $rows = self::$DB->query(
                'SELECT `rpNextNumber` AS `current` FROM `regProfiles` '
                . 'WHERE `rpID`=:id',
                [],
                [':id' => (int) $this->get('id')]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            throw new \InvalidArgumentException(
                sprintf(
                    _(
                        'The next number changed after this page loaded. '
                        . 'It is now %s. Reload the page and try again.'
                    ),
                    (string) ($rows[0]['current'] ?? '?')
                )
            );
        }
        $this->data['nextNumber'] = $newInt;
        return $this;
    }
    /**
     * Stores the profile and writes its group links.
     *
     * @throws \InvalidArgumentException when the profile is not usable
     *
     * @return object|bool false when the row itself did not save
     */
    public function save()
    {
        $this->_assertUsable();
        // The main write never carries rpNextNumber for a stored profile.
        // Registrations claim numbers with their own atomic UPDATE, and
        // FOGController::save() writes every field it holds, so a save made
        // from a stale copy (any tab of the edit page) would set the counter
        // back and let two machines get one name. changeNextNumber() is the
        // only way to move it. A new profile has no claims yet and writes it.
        $fields = $this->databaseFields;
        if ($this->get('id')) {
            unset($this->databaseFields['nextNumber']);
        }
        try {
            $saved = parent::save();
        } finally {
            $this->databaseFields = $fields;
        }
        // Propagated, not discarded, as Software::save() does.
        if (!$saved) {
            return false;
        }
        return $this
            ->assocSetter('RegProfileGroup', 'group', true)
            ->load();
    }
}
