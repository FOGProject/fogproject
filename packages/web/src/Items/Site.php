<?php
/**
 * A site: a named group of hosts, users, groups and user groups.
 *
 * PHP version 7.4+
 *
 * @category Site
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGController;
use FOG\Db\PDODB;
use FOG\Managers\SiteGroupMemberManager;
use FOG\Managers\SiteHostMemberManager;
use FOG\Managers\SiteUserGroupMemberManager;
use FOG\Managers\SiteUserMemberManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * A site: a named group of hosts, users, groups and user groups.
 *
 * The row. SiteScope is the policy that reads it -- kept apart because a
 * model is a row with accessors and a boundary decision is not, and
 * because SiteScope must answer during a request that never builds one of
 * these.
 *
 * Originally the Site Control plugin by Fernando Gietz; moved into core so
 * the boundary it enforces is owned by the same code that owns the
 * permission check it sits behind.
 *
 * @category Site
 * @package  FOGProject
 * @author   Fernando Gietz <fernando.gietz@gmail.com>
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Site extends FOGController
{
    /**
     * The table name.
     *
     * @var string
     */
    protected $databaseTable = 'sites';
    /**
     * The table fields.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'siteID',
        'name' => 'siteName',
        'description' => 'siteDesc'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Additional fields.
     *
     * `catchall` is here rather than in $databaseFields, and that placement
     * is load bearing. FOGController::save() can only omit a column -- and
     * so store SQL NULL -- when the FRIENDLY key ends in "id"; for every
     * other key an unset value is coerced to '' and written. `siteCatchAll`
     * is TINYINT UNSIGNED with a CHECK of exactly 1, so '' is rejected
     * outright (MySQL 1366) and the whole INSERT fails.
     *
     * That is not theoretical: with it declared as a database field, every
     * "create site" failed while the page reported success. So the column
     * is not save()-managed at all. makeCatchAll() writes it in SQL, and
     * loadCatchall() reads it.
     *
     * @var array
     */
    protected $additionalFields = [
        'users',
        'hosts',
        'groups',
        'usergroups',
        // The grant side. `usergroups` above means "this user group is an
        // OBJECT in this site"; `grantusergroups` means "members of this
        // user group GET this site". Same pair of ids, opposite question,
        // which is why they are separate tables and separate fields --
        // see SiteUserGroupGrant.
        'grantroles',
        'grantusergroups',
        'catchall'
    ];
    /**
     * The list query.
     *
     * COUNT(DISTINCT ...) because the four LEFT OUTER JOINs multiply each
     * other's rows -- a site with 3 hosts and 2 users produces 6 rows, and
     * a plain COUNT would report 6 of each.
     *
     * @var string
     */
    protected $sqlQueryStr = "SELECT
        COUNT(DISTINCT `shmHostID`) `shmMembers`,
        COUNT(DISTINCT `sumUserID`) `sumMembers`,
        COUNT(DISTINCT `sgmGroupID`) `sgmMembers`,
        COUNT(DISTINCT `sugmUserGroupID`) `sugmMembers`, `%s`
        FROM `%s`
        LEFT OUTER JOIN `siteHostMembers`
        ON `sites`.`siteID` = `siteHostMembers`.`shmSiteID`
        LEFT OUTER JOIN `siteUserMembers`
        ON `sites`.`siteID` = `siteUserMembers`.`sumSiteID`
        LEFT OUTER JOIN `siteGroupMembers`
        ON `sites`.`siteID` = `siteGroupMembers`.`sgmSiteID`
        LEFT OUTER JOIN `siteUserGroupMembers`
        ON `sites`.`siteID` = `siteUserGroupMembers`.`sugmSiteID`
        %s
        GROUP BY `siteID`
        %s
        %s";
    /**
     * The filter query.
     *
     * @var string
     */
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        %s";
    /**
     * The total query.
     *
     * @var string
     */
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`";
    /**
     * Add user to site.
     *
     * @param array $addArray The users to add.
     *
     * @return object
     */
    public function addUser($addArray)
    {
        return $this->addRemItem('users', (array)$addArray, 'merge');
    }
    /**
     * Remove user from site.
     *
     * @param array $removeArray The users to remove.
     *
     * @return object
     */
    public function removeUser($removeArray)
    {
        return $this->addRemItem('users', (array)$removeArray, 'diff');
    }
    /**
     * Add host to site.
     *
     * @param array $addArray The hosts to add.
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem('hosts', (array)$addArray, 'merge');
    }
    /**
     * Remove host from site.
     *
     * @param array $removeArray The hosts to remove.
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem('hosts', (array)$removeArray, 'diff');
    }
    /**
     * Add group to site.
     *
     * @param array $addArray The groups to add.
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addRemItem('groups', (array)$addArray, 'merge');
    }
    /**
     * Remove group from site.
     *
     * @param array $removeArray The groups to remove.
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->addRemItem('groups', (array)$removeArray, 'diff');
    }
    /**
     * Add user group to site.
     *
     * @param array $addArray The user groups to add.
     *
     * @return object
     */
    public function addUserGroup($addArray)
    {
        return $this->addRemItem('usergroups', (array)$addArray, 'merge');
    }
    /**
     * Remove user group from site.
     *
     * @param array $removeArray The user groups to remove.
     *
     * @return object
     */
    public function removeUserGroup($removeArray)
    {
        return $this->addRemItem('usergroups', (array)$removeArray, 'diff');
    }
    /**
     * Grant this site to a role.
     *
     * Everyone holding the role is in scope for this site, including
     * through a user group that holds it -- SiteScope resolves both paths.
     *
     * @param array $addArray The roles to grant to.
     *
     * @return object
     */
    public function addGrantRole($addArray)
    {
        return $this->addRemItem('grantroles', (array)$addArray, 'merge');
    }
    /**
     * Stop granting this site to a role.
     *
     * @param array $removeArray The roles to stop granting to.
     *
     * @return object
     */
    public function removeGrantRole($removeArray)
    {
        return $this->addRemItem('grantroles', (array)$removeArray, 'diff');
    }
    /**
     * Grant this site to a user group.
     *
     * Not the same act as adding the user group to the site: that makes it
     * an object the site contains, this puts its members in scope.
     *
     * @param array $addArray The user groups to grant to.
     *
     * @return object
     */
    public function addGrantUserGroup($addArray)
    {
        return $this->addRemItem('grantusergroups', (array)$addArray, 'merge');
    }
    /**
     * Stop granting this site to a user group.
     *
     * @param array $removeArray The user groups to stop granting to.
     *
     * @return object
     */
    public function removeGrantUserGroup($removeArray)
    {
        return $this->addRemItem(
            'grantusergroups',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Stores/updates the site.
     *
     * @return object
     */
    public function save()
    {
        // Changing the name, the description, the members or the grants of a
        // site that exists is refused here, before parent::save() writes
        // anything, unless the caller is unrestricted or the site is one of
        // their own and not the catch-all. Every path funnels through this
        // save(): the General tab and the six association tabs of the site
        // edit page, REST PUT/PATCH, and the grant tabs of the role and user
        // group pages (assocPostInverse()). A new site (no id yet) has no
        // members to protect.
        if ((int)$this->get('id') > 0) {
            // A rename or a description change is the same decision as a
            // member or grant change, so one loop makes the one decision.
            foreach (
                [
                    'name', 'description',
                    'users', 'hosts', 'groups', 'usergroups',
                    'grantroles', 'grantusergroups'
                ] as $list
            ) {
                if ($this->isDirty($list)) {
                    self::assertCanManage(
                        [(int)$this->get('id')],
                        'site.edit'
                    );
                    break;
                }
            }
            // A restricted caller may add an object to the site only if
            // they can already see it. Adding a host from another site to
            // their own would give them reach over it. Checked before
            // parent::save() writes, so a refusal changes nothing.
            foreach (
                [
                    'users' => 'user', 'hosts' => 'host',
                    'groups' => 'group', 'usergroups' => 'usergroup'
                ] as $list => $node
            ) {
                if (!$this->isDirty($list)) {
                    continue;
                }
                // The added ids are the list against what this object first
                // read (assocBaseline), the same snapshot assocSetter() diffs
                // against. A site built from an array, not loaded from its
                // row, has no snapshot, so that case reads the stored list.
                $stored = array_key_exists($list, $this->assocBaseline)
                    ? $this->assocBaseline[$list]
                    : (new self((int)$this->get('id')))->get($list);
                self::assertCanSee(
                    $node,
                    array_diff(
                        self::positiveIntIds($this->get($list)),
                        self::positiveIntIds($stored)
                    ),
                    (int)$this->get('id')
                );
            }
        }
        // Propagated, not discarded. parent::save() returns false on
        // failure, and an override that returns $this regardless makes
        // every caller's `if (!$obj->save())` unreachable -- the create
        // page then reports "Site added!" over a row that was never
        // written, with the real error only in the history table.
        if (!parent::save()) {
            return false;
        }
        return $this
            ->assocSetter('SiteUserMember', 'user', true)
            ->assocSetter('SiteHostMember', 'host', true)
            ->assocSetter('SiteGroupMember', 'group', true)
            ->assocSetter('SiteUserGroupMember', 'usergroup', true)
            ->assocSetter('SiteRoleGrant', 'grantrole', true)
            ->assocSetter('SiteUserGroupGrant', 'grantusergroup', true)
            ->load();
    }
    /**
     * Is this the catch-all site?
     *
     * @return bool
     */
    public function isCatchAll()
    {
        return null !== $this->get('catchall')
            && '' !== $this->get('catchall');
    }
    /**
     * Makes this site the catch-all, or stops it being one.
     *
     * Not done through save(), and both halves are the reason:
     *
     * `siteCatchAll` is NULL or 1 and nothing else -- a UNIQUE index makes
     * "at most one" a property of the table rather than of this code, and a
     * CHECK constraint rejects 0. save() cannot write either state: it
     * coerces an empty non-"id" field to '' rather than NULL (see the
     * $additionalFields docblock), so turning the flag OFF through it
     * fails the CHECK, and so does creating a site that was never meant to
     * be the catch-all at all.
     *
     * Turning it ON has to clear the incumbent first or the UNIQUE index
     * rejects the write. Done as two statements in one transaction so a
     * failure cannot leave the install with no catch-all at all, which
     * would quietly narrow every unassigned user's view to nothing.
     *
     * The transaction locks this site's row first (#3308). A concurrent
     * delete that took the row is refused here, before the incumbent is
     * cleared, so the install keeps its catch-all.
     *
     * @param bool $on true to make this the catch-all
     *
     * @return object
     */
    public function makeCatchAll($on = true)
    {
        $id = (int)$this->get('id');
        if ($id < 1) {
            throw new \Exception(_('Save the site before setting catch-all'));
        }
        if (!$on) {
            $res = self::$DB->query(
                'UPDATE `sites` SET `siteCatchAll` = NULL '
                . 'WHERE `siteID` = :id',
                [],
                ['id' => $id]
            );
            if (false !== $res->error) {
                throw new \Exception(_('Unable to update the catch-all site'));
            }
            return $this->set('catchall', null);
        }
        self::$DB->transaction(function () use ($id) {
            // A site that is gone cannot take the flag. Refuse before the
            // incumbent is cleared; the rollback keeps its flag.
            $row = self::$DB->query(
                'SELECT `siteID` FROM `sites` WHERE `siteID` = :id FOR UPDATE',
                [],
                ['id' => $id]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$row) {
                throw new \Exception(_('Unable to update the catch-all site'));
            }
            self::$DB->query(
                'UPDATE `sites` SET `siteCatchAll` = NULL '
                . 'WHERE `siteCatchAll` IS NOT NULL AND `siteID` != :id',
                [],
                ['id' => $id]
            );
            self::$DB->query(
                'UPDATE `sites` SET `siteCatchAll` = 1 WHERE `siteID` = :id',
                [],
                ['id' => $id]
            );
        });
        return $this->set('catchall', 1);
    }
    /**
     * Load users.
     *
     * @return void
     */
    protected function loadUsers()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'users',
            (array)Route::getIds('siteusermember', $find, 'userID')
        );
    }
    /**
     * Load groups.
     *
     * @return void
     */
    protected function loadGroups()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'groups',
            (array)Route::getIds('sitegroupmember', $find, 'groupID')
        );
    }
    /**
     * Load user groups.
     *
     * @return void
     */
    protected function loadUsergroups()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'usergroups',
            (array)Route::getIds('siteusergroupmember', $find, 'usergroupID')
        );
    }
    /**
     * Load the roles this site is granted to.
     *
     * @return void
     */
    protected function loadGrantroles()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'grantroles',
            (array)Route::getIds('siterolegrant', $find, 'grantroleID')
        );
    }
    /**
     * Load the user groups this site is granted to.
     *
     * @return void
     */
    protected function loadGrantusergroups()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'grantusergroups',
            (array)Route::getIds(
                'siteusergroupgrant',
                $find,
                'grantusergroupID'
            )
        );
    }
    /**
     * Load the catch-all flag.
     *
     * Read in SQL because `catchall` is not a database field -- see the
     * $additionalFields docblock for why it cannot be one -- so load()
     * would otherwise never populate it and isCatchAll() would answer
     * "no" for the catch-all site itself.
     *
     * @return void
     */
    protected function loadCatchall()
    {
        $id = (int)$this->get('id');
        if ($id < 1) {
            $this->set('catchall', null);
            return;
        }
        $row = self::$DB
            ->query(
                'SELECT `siteCatchAll` AS `flag` FROM `sites` '
                . 'WHERE `siteID` = :id',
                [],
                ['id' => $id]
            )
            ->fetch(\PDO::FETCH_ASSOC)
            ->get();
        $flag = is_array($row) && isset($row['flag']) ? $row['flag'] : null;
        $this->set('catchall', ('' === $flag ? null : $flag));
    }
    /**
     * Load hosts.
     *
     * @return void
     */
    protected function loadHosts()
    {
        $find = ['siteID' => $this->get('id')];
        $this->set(
            'hosts',
            (array)Route::getIds('sitehostmember', $find, 'hostID')
        );
    }
    /**
     * The site ids a host belongs to.
     *
     * The inverse of loadHosts(), for the two callers that hold a host and
     * want its site rather than a site and its hosts.
     *
     * @param int $hostID the host id
     *
     * @return array int site ids
     */
    public static function hostSiteIDs($hostID)
    {
        $hostID = (int)$hostID;
        if ($hostID < 1) {
            return [];
        }
        return array_map(
            'intval',
            (array)Route::getIds('sitehostmember', ['hostID' => $hostID], 'siteID')
        );
    }
    /**
     * The names of the sites a host belongs to, for CSV export.
     *
     * Returns an array although a host has at most one site, because the
     * exporter formats every association label the same way and a bare
     * string would be iterated character by character.
     *
     * @param object $host the host being exported
     *
     * @return array the site names
     */
    public static function hostSiteNames($host)
    {
        $names = [];
        foreach (self::hostSiteIDs($host->get('id')) as $siteID) {
            $site = new Site($siteID);
            if ($site->isValid()) {
                $names[] = $site->get('name');
            }
        }
        return $names;
    }
    /**
     * Puts a host in one site on CSV import, replacing whatever it was in.
     *
     * A host has a single site, so this is a set rather than an add: any
     * existing membership is cleared and only the first resolved id is
     * used. Importing a row whose site column names two sites is a
     * malformed row, not a request for two sites, and taking the first is
     * what the retired Site plugin did.
     *
     * The import reaches this only for a host it has just created: a row
     * that names a host that exists, by name or by mac, fails before its
     * associations are applied. That host is in no site yet, so its row is
     * written directly, as a create form writes a new object's site
     * (FOGPagePost::siteTabPost()). Site::save() would refuse it:
     * assertCanSee() refuses a host in no site to a caller outside the
     * catch-all, so a restricted import into the caller's own site made the
     * host with no site. The site itself is still gated: importText() runs
     * assertCanManage() on every row's site before any row is written.
     *
     * No caller passes a host that is already in a site today. The branch
     * that handles one is defensive: such a host goes through Site::save(),
     * so its gates (assertCanManage() and assertCanSee()) still apply.
     *
     * @param object $host the host being imported
     * @param array  $ids  the resolved site ids
     *
     * @return void
     */
    public static function applyHostSite($host, $ids)
    {
        $hostID = (int)$host->get('id');
        $ids = array_values(array_filter(array_map('intval', (array)$ids)));
        if ($hostID < 1 || count($ids) < 1) {
            return;
        }
        $wanted = $ids[0];
        $currentIDs = self::hostSiteIDs($hostID);
        foreach ($currentIDs as $current) {
            if ($current === $wanted) {
                return;
            }
            (new Site($current))->removeHost([$hostID])->save();
        }
        $site = new Site($wanted);
        if (!$site->isValid()) {
            return;
        }
        if (count($currentIDs) > 0) {
            $site->addHost([$hostID])->save();
            return;
        }
        (new SiteHostMemberManager())->insertBatch(
            ['hostID', 'siteID'],
            [[$hostID, $wanted]]
        );
    }
    /**
     * The site ids a group belongs to.
     *
     * @param int $groupID the group id
     *
     * @return array int site ids
     */
    public static function groupSiteIDs($groupID)
    {
        $groupID = (int)$groupID;
        if ($groupID < 1) {
            return [];
        }
        return array_map(
            'intval',
            (array)Route::getIds('sitegroupmember', ['groupID' => $groupID], 'siteID')
        );
    }
    /**
     * The names of the sites a group belongs to, for export.
     *
     * @param object $group the group being exported
     *
     * @return array the site names
     */
    public static function groupSiteNames($group)
    {
        $names = [];
        foreach (self::groupSiteIDs($group->get('id')) as $siteID) {
            $site = new Site($siteID);
            if ($site->isValid()) {
                $names[] = $site->get('name');
            }
        }
        return $names;
    }
    /**
     * Puts a group the import just created in one site (#2867).
     *
     * Before this, a group import carried no site, so the group belonged to
     * no site. Site scope hides such a group from a site-scoped user, who
     * then could not see the group they had imported, and a host import in
     * the same Pull group could not join it.
     *
     * Mirrors applyHostSite(): the first resolved id only, as the group
     * create form offers one site. A new group is in no site yet, so its row
     * is written directly, as the create form does. The site itself is
     * gated: importText() runs assertCanManage() on every row's site before
     * any row is written. A group already in a site is left alone: the
     * import never changes a group it did not create.
     *
     * @param object $group the group being imported
     * @param array  $ids   the resolved site ids
     *
     * @return void
     */
    public static function applyGroupSite($group, $ids)
    {
        $groupID = (int)$group->get('id');
        $ids = array_values(array_filter(array_map('intval', (array)$ids)));
        if ($groupID < 1 || count($ids) < 1) {
            return;
        }
        if (count(self::groupSiteIDs($groupID)) > 0) {
            return;
        }
        if (!(new Site($ids[0]))->isValid()) {
            return;
        }
        (new SiteGroupMemberManager())->insertBatch(
            ['groupID', 'siteID'],
            [[$groupID, $ids[0]]]
        );
    }
    /**
     * The sites the caller may choose as the destination of an import, for
     * the Pull group site list (#2867).
     *
     * The same answer assertCanManage() gives: every site for an
     * unrestricted caller; for anyone else, their own sites without the
     * catch-all. Empty while the install has no real site, and when the
     * caller's sites cannot be read.
     *
     * @return array [['id' => int, 'name' => string], ...]
     */
    public static function importDestinationSites()
    {
        if (!SiteScope::sitesInUse()) {
            return [];
        }
        $unrestricted = Authorization::isUnrestricted();
        $userID = self::_callerID();
        if (!$unrestricted && $userID < 1) {
            return [];
        }
        $own = $unrestricted ? [] : SiteScope::userSiteIDs($userID);
        // userSiteIDs() sets the flag this reads.
        if (!$unrestricted && SiteScope::sitesUnreadable($userID)) {
            return [];
        }
        $catchAll = SiteScope::catchAllID();
        $sites = [];
        foreach ((array)Route::getList('site') as $site) {
            $id = (int)($site->id ?? 0);
            if ($id < 1) {
                continue;
            }
            // assertCanManage() refuses the catch-all, and any site that is
            // not the caller's own, to everyone but an unrestricted caller.
            if (!$unrestricted && ($id === $catchAll || !in_array($id, $own, true))) {
                continue;
            }
            $sites[] = ['id' => $id, 'name' => (string)($site->name ?? '')];
        }
        return $sites;
    }
    /**
     * The site an imported host or group goes to when its row names none
     * this server has (#2867).
     *
     * Site scope hides an object in no site from a site-scoped user, so such
     * a user who imports one could not see it afterward. The caller's only
     * site is the answer. A caller with several sites, or none, gets a 403
     * before the import writes a row: which site is theirs to say.
     *
     * Answers 0, meaning "leave the object in no site", where site scope
     * would not hide it: an unrestricted caller, an install with no real
     * site, and a caller in the catch-all site. It fails closed when the
     * caller's sites cannot be read.
     *
     * @param string $permission the permission the import needs, for the
     *                           audit row of a refusal
     *
     * @throws \Exception code 403 when the caller has no single site
     *
     * @return int the site id, or 0
     */
    public static function importDefaultSite($permission)
    {
        if (Authorization::isUnrestricted() || !SiteScope::sitesInUse()) {
            return 0;
        }
        $userID = self::_callerID();
        if ($userID > 0 && SiteScope::isUnscoped($userID)) {
            return 0;
        }
        $own = $userID > 0 ? SiteScope::userSiteIDs($userID) : [];
        if (1 === count($own) && !SiteScope::sitesUnreadable($userID)) {
            return (int)$own[0];
        }
        self::auditSiteGate(
            0,
            '',
            $permission,
            Audit::DENIED,
            _('Refused: an imported row names no site, and the caller has no single site'),
            'site.manage'
        );
        throw new \Exception(
            _(
                'Name a site in each row, as site:<name> in the associations '
                . 'column. The import can choose a site only for a user with '
                . 'exactly one site.'
            ),
            HTTPResponseCodes::HTTP_FORBIDDEN
        );
    }
    /**
     * The only site of a user who is limited to one, for a new object that
     * names no site (#3414). An object in no site is hidden from such a user.
     * With several sites, none, or sites that cannot be read, there is no
     * site to choose, so the object is in no site.
     *
     * @return int The site id, or 0 for none.
     */
    public static function onlySite(): int
    {
        $mine = self::_limitedSites();
        return 1 === count((array)$mine) ? (int)$mine[0] : 0;
    }
    /**
     * onlySite() for a form that has a Site field: a user with several sites
     * must choose one there.
     *
     * @throws \Exception 400 when the user has several sites
     *
     * @return int The site id, or 0 for none.
     */
    public static function unnamedSite(): int
    {
        if (count((array)self::_limitedSites()) > 1) {
            throw new \Exception(
                _('Choose a site. You belong to more than one.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return self::onlySite();
    }
    /**
     * What to tell a user whose new object is in no site, or '' when they
     * can see it (#3414).
     *
     * @param bool $several true when nothing let a user with several sites
     *                      choose one
     *
     * @return string
     */
    public static function unsitedNote($several = false): string
    {
        $mine = self::_limitedSites();
        return null === $mine || 1 === count($mine) || ($mine && !$several)
            ? ''
            : _('It is in no site. You cannot see it until an administrator puts it in a site that you are in.');
    }
    /**
     * The sites the acting user is limited to. A failed read answers none.
     *
     * @return int[]|null Null when no site limit applies.
     */
    private static function _limitedSites(): ?array
    {
        $mine = MulticastSession::limitedSites();
        return null !== $mine && SiteScope::sitesUnreadable(self::_callerID())
            ? []
            : $mine;
    }
    /**
     * Puts an object that was just created in a site (#3414).
     *
     * The caller checks the site first, and calls this in the transaction of
     * the create, so the object and its site are stored together or not at
     * all. The row is written directly: Site::save() refuses an object in no
     * site to a user who is limited to sites.
     *
     * @param string $node     host, user, group or usergroup
     * @param int    $objectID the id of the new object
     * @param int    $siteID   the site id; 0 writes nothing
     *
     * @return void
     */
    public static function addNewMember($node, $objectID, $siteID)
    {
        $managers = [
            'host' => SiteHostMemberManager::class,
            'user' => SiteUserMemberManager::class,
            'group' => SiteGroupMemberManager::class,
            'usergroup' => SiteUserGroupMemberManager::class
        ];
        if ($siteID < 1 || $objectID < 1 || !isset($managers[$node])) {
            return;
        }
        (new $managers[$node]())->insertBatch(
            [$node . 'ID', 'siteID'],
            [[(int)$objectID, (int)$siteID]]
        );
    }
    /**
     * Refuses a delete of the catch-all site by anyone but an unrestricted user.
     *
     * Deleting the catch-all site clears the flag, and only an unrestricted
     * user may set or clear it. Called by Route::deletemass() for every
     * site delete, before any write, with the ids the call deletes, so a mass
     * delete that includes the catch-all is refused whole. A refusal writes a
     * DENIED 'site.catchall' audit row. A machine request with no principal
     * is not unrestricted, so it is refused.
     *
     * @param array $ids the site ids being deleted
     *
     * @throws \Exception code 403 when the caller is not unrestricted
     *
     * @return array|null the catch-all site's id and name when this delete
     *                    includes it and the caller may, for
     *                    auditCatchAllDeleted(); null when it does not
     */
    public static function assertCatchAllDeletable(array $ids)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (count($ids) < 1) {
            return null;
        }
        // Read straight from the table. SiteScope::catchAllID() answers 0 on
        // a query error, which would read as "none of these is the catch-all".
        $found = self::_catchAllAmong($ids);
        if (Authorization::isUnrestricted()) {
            // Nothing is refused, so this only feeds the audit row. A lookup
            // that failed still gets a row: the delete may have cleared the
            // flag, and every change of the flag is audited.
            if (null === $found) {
                return [
                    'id' => 0,
                    'name' => '',
                    'text' => _('Site delete by a full-access user; the catch-all check failed, so this delete may have cleared the catch-all site')
                ];
            }
            if (count($found) < 1) {
                return null;
            }
            $catchAllID = (int)$found[0];
            return [
                'id' => $catchAllID,
                'name' => (string)(new self($catchAllID))->get('name')
            ];
        }
        // Fails closed: a lookup that cannot answer refuses the delete.
        if (is_array($found) && count($found) < 1) {
            // None of these is the catch-all. A restricted user may still
            // delete only a site they belong to, and this is the one point
            // every site delete passes through (REST, UI single and mass,
            // Site::destroy()), so the membership rule is checked here and
            // not in a second place. Refuses before any write.
            self::_assertMember($ids, 'site.delete');
            self::_assertSiteRemains($ids);
            return null;
        }
        throw self::_catchAllRefusal($found, 'site.delete', true);
    }
    /**
     * Refuses a delete that leaves no ordinary site.
     *
     * With only the catch-all left, site limits stop for every user
     * (SiteScope::sitesInUse()), so that delete needs full access. A read
     * that fails refuses.
     *
     * @param array $ids the site ids being deleted, positive integers
     *
     * @throws \Exception code 403
     *
     * @return void
     */
    private static function _assertSiteRemains(array $ids)
    {
        // guardSql(): in a delete's transaction the count must see a site
        // that another request deleted before this one got the guard lock.
        $left = self::$DB->query(
            Authorization::guardSql(
                'SELECT COUNT(*) AS `cnt` FROM `sites` WHERE `siteCatchAll` IS NULL '
                . 'AND `siteID` NOT IN (' . implode(',', array_map('intval', $ids)) . ')'
            )
        );
        $row = false === $left->error ? $left->fetch(\PDO::FETCH_ASSOC)->get() : [];
        if ((int)($row['cnt'] ?? 0) > 0) {
            return;
        }
        self::auditSiteGate(
            (int)$ids[0],
            (string)(new self((int)$ids[0]))->get('name'),
            'site.delete',
            Audit::DENIED,
            _('Refused: tried to delete the last site'),
            'site.manage'
        );
        throw new \Exception(
            _('Only a user with full access can delete the last site, because site limits then stop for every user.'),
            HTTPResponseCodes::HTTP_FORBIDDEN
        );
    }
    /**
     * Writes the DENIED row and builds the 403 of a refused change of the
     * catch-all flag itself (SiteManagement). The caller throws what this
     * returns.
     *
     * @param int    $id     the id of the site being edited
     * @param string $name   its name
     * @param bool   $wanted true if the box was ticked
     *
     * @return \Exception code 403
     */
    public static function catchAllFlagRefusal($id, $name, $wanted)
    {
        return self::_refuseCatchAll(
            (int)$id,
            (string)$name,
            'site.edit',
            $wanted
                ? _('Refused: tried to set the catch-all site')
                : _('Refused: tried to clear the catch-all site')
        );
    }
    /**
     * Writes the DENIED row and builds the 403 of a catch-all refusal.
     *
     * The one place both gates (a delete and a change of name, description,
     * members or grants) refuse the catch-all, or refuse because the lookup
     * could not answer. The caller throws what this returns.
     *
     * @param array|null $found      _catchAllAmong()'s answer; null when the
     *                               lookup failed
     * @param string     $permission the permission the action needed
     * @param bool       $deleting   true for a delete, false for a change of
     *                               name, description, members or grants
     *
     * @return \Exception code 403
     */
    private static function _catchAllRefusal($found, $permission, $deleting)
    {
        $catchAllID = is_array($found) ? (int)$found[0] : 0;
        $name = $catchAllID > 0 ? (string)(new self($catchAllID))->get('name') : '';
        $error = null;
        if (!is_array($found)) {
            $audit = _('Refused: could not check for the catch-all site');
            $error = $deleting
                ? _('Only an unrestricted user can delete the catch-all site')
                : _('Could not check for the catch-all site, so the change is refused');
        } elseif ($deleting) {
            $audit = _('Refused: tried to delete the catch-all site');
            $error = _('Only an unrestricted user can delete the catch-all site');
        } else {
            $audit = _('Refused: tried to change the catch-all site');
        }
        return self::_refuseCatchAll($catchAllID, $name, $permission, $audit, $error);
    }
    /**
     * Writes the DENIED 'site.catchall' row and builds the 403.
     *
     * @param int         $id         the site id, 0 if none is known
     * @param string      $name       the site name
     * @param string      $permission the permission the action needed
     * @param string      $audit      the audit row text
     * @param string|null $error      the error text; null for the refusal of
     *                                a change to the catch-all site
     *
     * @return \Exception code 403
     */
    private static function _refuseCatchAll(
        $id,
        $name,
        $permission,
        $audit,
        $error = null
    ) {
        if (null === $error) {
            $error = _('Only an unrestricted user can change the catch-all site');
        }
        self::auditSiteGate($id, $name, $permission, Audit::DENIED, $audit);
        return new \Exception($error, HTTPResponseCodes::HTTP_FORBIDDEN);
    }
    /**
     * Refuses a change to a site's name, description, members or grants by
     * anyone who may not.
     *
     * Not-unrestricted users may change a site's name, description, members
     * or grants only for a site they belong to, and never the catch-all site.
     * A user with full access passes. The refusal is a 403 thrown before the
     * caller writes,
     * with one DENIED audit row. It fails closed: if the catch-all lookup or
     * the caller's own site list cannot answer, the change is refused.
     *
     * The gate is off while the install has no real site (only the
     * catch-all, or none). Site scoping is off then, so a change widens
     * nothing, and the group and user group create pages preselect the
     * catch-all. SiteScope::sitesInUse() answers true when its read fails, so
     * a database fault keeps the gate on. The catch-all flag gate and the
     * catch-all delete gate do not depend on this check.
     *
     * @param array  $siteIDs   the site ids the change touches
     * @param string $permission the permission the change needed
     *
     * @throws \Exception code 403 when the caller may not change them
     *
     * @return void
     */
    public static function assertCanManage(array $siteIDs, $permission)
    {
        $ids = array_values(array_unique(self::positiveIntIds($siteIDs)));
        if (count($ids) < 1 || Authorization::isUnrestricted()) {
            return;
        }
        if (!SiteScope::sitesInUse()) {
            return;
        }
        $found = self::_catchAllAmong($ids);
        if (null === $found || count($found) > 0) {
            throw self::_catchAllRefusal($found, $permission, false);
        }
        self::_assertMember($ids, $permission);
    }
    /**
     * Whether assertCanManage() accepts this site, for a page that decides
     * what to draw. It refuses nothing and writes no audit row.
     *
     * @param int $siteID the site id
     *
     * @return bool
     */
    public static function mayManage($siteID)
    {
        return count(self::manageable([$siteID])) > 0;
    }
    /**
     * The ids among these that assertCanManage() accepts, for a page that
     * decides what to draw. One query for the whole list.
     *
     * @param array $siteIDs the site ids
     *
     * @return array
     */
    public static function manageable(array $siteIDs)
    {
        $ids = array_values(array_unique(self::positiveIntIds($siteIDs)));
        if (Authorization::isUnrestricted() || !SiteScope::sitesInUse()) {
            return $ids;
        }
        return self::_ownSites($ids);
    }
    /**
     * Whether the Site tab of an object accepts any choice from the caller,
     * for a page that decides what to draw.
     *
     * FOGPagePost::siteTabPost() checks every site the object is in and the
     * chosen one. One current site that is refused refuses every choice. An
     * object in no site needs one site that the caller may choose.
     *
     * @param array $current the ids of the sites the object is in
     *
     * @return bool
     */
    public static function mayChangeSitesOf(array $current)
    {
        if (Authorization::isUnrestricted() || !SiteScope::sitesInUse()) {
            return true;
        }
        $current = array_unique(self::positiveIntIds($current));
        if (count($current) > 0) {
            return count(self::_ownSites($current)) === count($current);
        }
        return count(self::_ownSites(SiteScope::userSiteIDs(self::_callerID()))) > 0;
    }
    /**
     * Whether assertCatchAllDeletable() accepts this site, for a page that
     * decides what to draw. It refuses nothing and writes no audit row.
     *
     * @param int $siteID the site id
     *
     * @return bool
     */
    public static function mayDelete($siteID)
    {
        if (Authorization::isUnrestricted()) {
            return true;
        }
        if (count(self::_ownSites([(int)$siteID])) < 1) {
            return false;
        }
        // The last ordinary site needs full access (_assertSiteRemains()).
        $res = self::$DB->query(
            'SELECT COUNT(*) AS `cnt` FROM `sites` '
            . 'WHERE `siteCatchAll` IS NULL AND `siteID` <> :id',
            [],
            ['id' => (int)$siteID]
        );
        $row = false === $res->error ? $res->fetch(\PDO::FETCH_ASSOC)->get() : [];
        return (int)($row['cnt'] ?? 0) > 0;
    }
    /**
     * The ids among these that are the caller's own sites, without the
     * catch-all. A read that fails answers none.
     *
     * @param array $ids the site ids, positive integers
     *
     * @return array
     */
    private static function _ownSites(array $ids)
    {
        $userID = self::_callerID();
        if ($userID < 1 || count($ids) < 1) {
            return [];
        }
        $catchAll = self::_catchAllAmong($ids);
        $own = SiteScope::userSiteIDs($userID);
        if (null === $catchAll || SiteScope::sitesUnreadable($userID)) {
            return [];
        }
        return array_values(array_diff(array_intersect($ids, $own), $catchAll));
    }
    /**
     * Refuses the add of objects the caller cannot already see.
     *
     * The visibility rule is SiteScope::filterInScope(), the one the lists
     * and the single-object loads use: it passes every id for a full-access
     * caller, for a caller in the catch-all, and while no real site exists,
     * and it fails closed when the read fails. A refusal writes a DENIED
     * 'site.manage' audit row.
     *
     * @param string $node   the object type (host|user|group|usergroup)
     * @param array  $ids    the object ids being added
     * @param int    $siteID the site they are added to, for the audit row
     *
     * @throws \Exception code 403 when one is not visible to the caller
     *
     * @return void
     */
    public static function assertCanSee($node, array $ids, $siteID = 0)
    {
        $siteID = (int)$siteID;
        $ids = array_values(array_unique(self::positiveIntIds($ids)));
        if (count($ids) < 1 || Authorization::isUnrestricted()) {
            return;
        }
        $userID = self::_callerID();
        $visible = $userID > 0 ?
            SiteScope::filterInScope($node, $ids, $userID) :
            [];
        $outside = array_values(array_diff($ids, $visible));
        if (count($outside) < 1) {
            return;
        }
        self::auditSiteGate(
            $siteID,
            $siteID > 0 ? (string)(new self($siteID))->get('name') : '',
            $node . '.edit',
            Audit::DENIED,
            sprintf(
                _('Refused: tried to add %s %d, which the caller cannot see'),
                $node,
                $outside[0]
            ),
            'site.manage'
        );
        throw new \Exception(
            _('You can add only the objects you can see to a site'),
            HTTPResponseCodes::HTTP_FORBIDDEN
        );
    }
    /**
     * Refuses site ids the caller does not belong to.
     *
     * The membership half of assertCanManage(), for a caller that has already
     * handled the catch-all (assertCatchAllDeletable()). Uses SiteScope's own
     * list of the caller's sites, direct and inherited. An empty list, or a
     * list that SiteScope could not read, refuses.
     *
     * @param array  $ids        positive site ids
     * @param string $permission the permission the change needed
     *
     * @throws \Exception code 403 when one is not among the caller's sites
     *
     * @return void
     */
    protected static function _assertMember(array $ids, $permission)
    {
        $userID = self::_callerID();
        $own = $userID > 0 ? SiteScope::userSiteIDs($userID) : [];
        $outside = array_values(array_diff($ids, $own));
        if (
            $userID > 0
            && count($outside) < 1
            && !SiteScope::sitesUnreadable($userID)
        ) {
            return;
        }
        $outsideID = count($outside) > 0 ? (int)$outside[0] : (int)$ids[0];
        self::auditSiteGate(
            $outsideID,
            (string)(new self($outsideID))->get('name'),
            $permission,
            Audit::DENIED,
            _('Refused: the site is not one of the caller\'s sites'),
            'site.manage'
        );
        throw new \Exception(
            _('You can change only the sites you belong to'),
            HTTPResponseCodes::HTTP_FORBIDDEN
        );
    }
    /**
     * The signed-in caller's user id, 0 when there is none.
     *
     * @return int
     */
    private static function _callerID()
    {
        return (
            self::$FOGUser instanceof User && self::$FOGUser->isValid() ?
            (int)self::$FOGUser->get('id') :
            0
        );
    }
    /**
     * Which of these site ids is the catch-all, read straight from the table.
     *
     * @param array $ids the site ids, all positive ints, at least one
     *
     * @return array|null the ids that hold the flag; null if the query failed
     */
    protected static function _catchAllAmong(array $ids)
    {
        $params = [];
        foreach ($ids as $i => $id) {
            $params['id' . $i] = (int)$id;
        }
        try {
            // Inside an open transaction a plain read answers from the
            // transaction's snapshot, which can miss a flag committed since
            // (#3377). A locking read answers from the latest committed row.
            $res = self::$DB->query(
                'SELECT `siteID` FROM `sites` WHERE `siteID` IN (:'
                . implode(', :', array_keys($params))
                . ') AND `siteCatchAll` IS NOT NULL'
                . (self::$DB->hasActiveTransaction() ? ' FOR UPDATE' : ''),
                [],
                $params
            );
            if (false !== $res->error) {
                return null;
            }
            $res = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
            if (false !== $res->error) {
                return null;
            }
            $rows = $res->get();
        } catch (\Exception $e) {
            return null;
        }
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['siteID'])) {
                $out[] = (int)$row['siteID'];
            }
        }
        return $out;
    }
    /**
     * Writes one site gate audit row: type site.catchall by default, or
     * site.manage, with the outcome ALLOWED or DENIED.
     *
     * A refusal first marks the request's own gate row denied, because the
     * router skips that for a 403. Whatever the row is, it is written aside,
     * so the change rows later in the request stay on the gate row.
     *
     * @param int    $id         the site id, 0 if none is known
     * @param string $name       the site name
     * @param string $permission the permission the action needed
     * @param string $outcome    an Audit outcome constant
     * @param string $text       the row text
     * @param string $type       the audit type; site.manage for a refusal of
     *                           a site the caller does not belong to
     *
     * @return object|false the AuditLog row, or false if it did not store or
     *                      a refusal is written after the open transaction ends
     */
    public static function auditSiteGate(
        $id,
        $name,
        $permission,
        $outcome,
        $text,
        $type = 'site.catchall'
    ) {
        $row = [
            'type' => $type,
            'subjectType' => 'site',
            'subjectID' => (int)$id,
            'subjectLabel' => (string)$name,
            'permission' => $permission,
            'outcome' => $outcome,
            'text' => $text
        ];
        // A refusal inside the delete's transaction (#3377) is rolled back
        // with it, and its audit row with it. Write the row once the
        // transaction has ended, with the mark on the gate row. The row is
        // then not stored yet, so false.
        $write = static function () use ($outcome, $text, $row) {
            if (Audit::DENIED === $outcome) {
                Audit::markOutcome(Audit::DENIED, $text);
            }
            return Audit::recordAside($row);
        };
        if (Audit::DENIED === $outcome && PDODB::afterTransaction($write)) {
            return false;
        }
        return $write();
    }
    /**
     * Records that an unrestricted user deleted the catch-all site.
     *
     * Called after the delete landed.
     *
     * @param array $info what assertCatchAllDeletable() returned
     *
     * @return void
     */
    public static function auditCatchAllDeleted(array $info)
    {
        // The flag moved with the row; the memo must not answer the old id.
        SiteScope::forgetCaches();
        self::auditSiteGate(
            (int)$info['id'],
            (string)$info['name'],
            'site.delete',
            Audit::ALLOWED,
            (string)($info['text'] ?? _('Cleared the catch-all site (site deleted)'))
        );
    }
    /**
     * Destroy this particular object.
     *
     * @param string $key ignored: a site is always deleted by id (#3377)
     *
     * @return bool
     */
    public function destroy($key = 'id')
    {
        // Any other key would skip deletemass() and its guards.
        return parent::destroy('id');
    }
}
