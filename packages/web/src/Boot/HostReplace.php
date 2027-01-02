<?php
/**
 * Replace Existing Host: moves a host record to the hardware of a PXE client.
 *
 * PHP version 7.4+
 *
 * @category HostReplace
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Agent\Seat;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\LoginRateLimit;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Base\SmbiosIdentity;
use FOG\Exception\MacTie;
use FOG\Items\Host;
use FOG\Items\Inventory;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Util\WimEdition;
use FOG\Webhook\EntityEvents;

/**
 * The server side of FOS's Replace Existing Host (#3049).
 *
 * A technician swaps a PC. The new machine PXE boots, signs in with a FOG
 * account and names the host it replaces. This class keeps that host's
 * record (name, image, groups, snapins, printers, AD settings, site) and
 * moves the hardware-bound parts to the new machine: its MACs, its firmware
 * identity and every key that was issued to the old one.
 *
 * Every guard fails closed. A database error, an unknown host, a host out of
 * the account's sites, an active task or a MAC or firmware that belongs to
 * another host refuses with a `#!no` line and changes nothing. The first line
 * of the body is the verdict, and FOS never evaluates the rest.
 *
 * @category HostReplace
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostReplace extends FOGBase
{
    /**
     * The database lock that serializes two replaces. _lockName() adds the
     * database, because a lock name counts for the whole database server.
     */
    const LOCK = 'fog_host_replace';
    /**
     * The hardware columns of the old machine; the tags (primary user,
     * other tags) are not listed and stay.
     */
    const INVENTORY_BLANK = [
        'sysman', 'sysproduct', 'sysversion', 'sysserial', 'sysuuid',
        'systype', 'biosversion', 'biosvendor', 'biosdate', 'mbman',
        'mbproductname', 'mbversion', 'mbserial', 'mbasset', 'cpuman',
        'cpuversion', 'cpucurrent', 'cpumax', 'mem', 'caseman', 'casever',
        'caseserial', 'caseasset', 'memserials', 'gpuvendors', 'gpuproducts',
        'hdmodel', 'hdserial', 'hdfirmware',
    ];
    /**
     * The firmware field => inventory column.
     */
    const IDENTITY_COLUMNS = [
        'sysuuid' => 'iSystemUUID',
        'sysserial' => 'iSysserial',
        'mbserial' => 'iMbserial',
        'caseasset' => 'iCaseasset',
        'memserials' => 'iMemSerials',
    ];
    /**
     * The id of the signed-in FOG account.
     *
     * @var int
     */
    private $_uid = 0;
    /**
     * The name of the signed-in FOG account.
     *
     * @var string
     */
    private $_username = '';
    /**
     * Handle the request.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->handle();
    }
    /**
     * Answer the request. Public so a test can drive it.
     *
     * @return void
     */
    public function handle(): void
    {
        try {
            $this->_run();
        } catch (\DomainException $e) {
            echo self::_line($e->getMessage());
        } catch (\Throwable $e) {
            error_log('FOG replace host: ' . self::shortName($e) . ': ' . $e->getMessage());
            echo '#!no Could not complete the request; nothing was changed.';
        }
    }
    /**
     * A body line with every control character replaced by a space.
     *
     * @param string $text the text
     *
     * @return string
     */
    private static function _line($text): string
    {
        return (string)preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$text);
    }
    /**
     * A refusal, to be answered as it is.
     *
     * @param string $text the whole verdict line
     *
     * @return \DomainException
     */
    private static function _refuse($text): \DomainException
    {
        return new \DomainException((string)$text);
    }
    /**
     * Run a statement. A database error throws, so no guard reads a failed
     * query as an empty answer.
     *
     * @param string $sql    the statement
     * @param array  $params the bound values
     *
     * @throws \RuntimeException
     * @return object the result
     */
    private static function _query($sql, array $params = [])
    {
        $res = self::$DB->query($sql, [], $params);
        if (false !== $res->error) {
            throw new \RuntimeException('replace host query failed');
        }
        return $res;
    }
    /**
     * The name of the lock, for this database only.
     *
     * @return string
     */
    private static function _lockName(): string
    {
        return self::LOCK . '_' . md5(self::$DB->dbName());
    }
    /**
     * The rows of a SELECT.
     *
     * @param string $sql    the statement
     * @param array  $params the bound values
     *
     * @throws \RuntimeException
     * @return array
     */
    private static function _rows($sql, array $params = []): array
    {
        $rows = self::_query($sql, $params)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        return is_array($rows) ? $rows : [];
    }
    /**
     * A request field that FOS base64-encodes.
     *
     * @param string $name       the field
     * @param bool   $postedOnly read the POST body only, never the query
     *                           string: a credential in a URL lands in
     *                           access logs
     *
     * @return string|bool the decoded text, false if it is not base64
     */
    private static function _field($name, $postedOnly = false)
    {
        $raw = $postedOnly
            ? filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW)
            : self::rawRequestParam($name, '');
        return self::decodeCredential(trim((string)$raw));
    }
    /**
     * The whole request.
     *
     * @return void
     */
    private function _run(): void
    {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            throw self::_refuse('#!no POST only');
        }
        if (!self::getSetting('FOG_REGISTRATION_ENABLED')) {
            throw self::_refuse('#!no Registration is disabled on this server.');
        }
        $action = trim((string)self::rawRequestParam('action', ''));
        if (!in_array($action, ['preview', 'commit'], true)) {
            throw self::_refuse('#!no Unknown action.');
        }
        $this->_authenticate();
        $name = self::_field('host');
        $name = false === $name ? '' : $name;
        if (!$this->_mayEditHosts()) {
            $this->_deny('That FOG account may not edit hosts.', 0, $name);
            throw self::_refuse('#!no That FOG account may not edit hosts.');
        }
        $hostID = $this->_target($name);
        if ($hostID < 1) {
            $this->_deny('No host named ' . $name . ' in your sites.', 0, $name);
            throw self::_refuse(
                '#!no No host named ' . $name . ' in your sites.'
            );
        }
        Host::assertRegularAssignments([$hostID]);
        $name = $this->_nameOf($hostID, $name);
        $macs = $this->_newMacs();
        // A retry of a commit whose answer was lost. It comes before the
        // active-task guard: a commit that queued a deploy leaves a task,
        // and the retry must still answer #!ok and write nothing.
        if ('commit' === $action) {
            try {
                $replayed = $this->_alreadyReplaced($hostID, $macs);
            } catch (\RuntimeException $e) {
                throw self::_refuse(
                    '#!no Could not check ' . $name . '; nothing was changed.'
                );
            }
            if ($replayed) {
                echo "#!ok\n"
                    . self::_line('This computer is already ' . $name . '.');
                return;
            }
        }
        $this->_assertNoActiveTask($hostID, $name);
        $this->_assertMacsFree($hostID, $macs);
        $smbios = Registration::smbiosFromRequest();
        $filter = SmbiosIdentity::usable($smbios);
        $this->_assertFirmwareFree($hostID, $filter);
        if ('preview' === $action) {
            $this->_preview($hostID, $name, $filter);
            return;
        }
        $this->_commit($hostID, $name, $macs, $smbios, $filter);
    }
    /**
     * The login: the lockout, the credential, the account.
     * A trust check. The lockout file is the one checkcredentials.php uses.
     *
     * @return void
     */
    private function _authenticate(): void
    {
        $ip = LoginRateLimit::remoteIP();
        if (LoginRateLimit::locked($ip)) {
            throw self::_refuse('#!rl');
        }
        // decodeCredential(), as checkcredentials.php: not stripAndDecode(),
        // which HTML-escapes what it decodes. A field that is not base64
        // does not count toward the lockout.
        $username = self::_field('username', true);
        $password = self::_field('password', true);
        if (false === $username || false === $password || '' === $username) {
            throw self::_refuse('#!il');
        }
        $User = (new User())->authenticate($username, $password);
        if (!$User->isValid() || (int)$User->get('id') < 1) {
            LoginRateLimit::recordBad($ip, (string)$username);
            throw self::_refuse('#!il');
        }
        LoginRateLimit::clear($ip, (string)$username);
        $this->_uid = (int)$User->get('id');
        $this->_username = (string)($User->get('name') ?: $username);
    }
    /**
     * Whether the account may edit hosts. A trust check.
     *
     * @return bool
     */
    private function _mayEditHosts(): bool
    {
        return $this->_uid > 0
            && Authorization::can('host.edit', $this->_uid);
    }
    /**
     * Write the audit row of a refusal.
     *
     * @param string $why     the reason
     * @param int    $hostID  the host, 0 for none
     * @param string $label   the name asked for
     *
     * @return void
     */
    private function _deny($why, $hostID, $label): void
    {
        Audit::record(
            [
                'outcome' => Audit::DENIED,
                'subjectLabel' => Audit::fit(self::_line($label), 50),
                'text' => 'replace host refused: ' . $why,
            ] + $this->_auditRow((int)$hostID)
        );
    }
    /**
     * The audit fields every row of a replace shares.
     *
     * @param int $hostID the host, 0 for none
     *
     * @return array
     */
    private function _auditRow($hostID): array
    {
        return [
            'type' => 'host.replace',
            'createdBy' => $this->_username,
            'authSource' => 'ipxe',
            'subjectType' => 'host',
            'subjectID' => (int)$hostID,
            'permission' => 'host.edit',
            'renderable' => 1,
        ];
    }
    /**
     * The host to replace. A trust check.
     *
     * A name that is not safe, a missing host, a pending host and a host
     * outside the account's sites all answer 0, so the refusal reads the
     * same. The user id is always an int: a null would read as "no
     * principal" on this machine endpoint and bypass the site scope.
     *
     * @param string $name the hostname
     *
     * @return int the host id, 0 for none
     */
    private function _target($name): int
    {
        if ('' === $name || !(new Host())->isHostnameSafe($name)) {
            return 0;
        }
        try {
            $rows = self::_rows(
                'SELECT `hostID` FROM `hosts` WHERE `hostName` = :n'
                . ' AND `hostPending` = 0 LIMIT 2',
                [':n' => $name]
            );
        } catch (\RuntimeException $e) {
            return 0;
        }
        if (1 !== count($rows)) {
            return 0;
        }
        $hostID = (int)$rows[0]['hostID'];
        if ($hostID < 1
            || !Authorization::objectInScope('host', $hostID, (int)$this->_uid)
        ) {
            return 0;
        }
        return $hostID;
    }
    /**
     * The stored spelling of a host's name.
     *
     * @param int    $hostID the host
     * @param string $asked  the name the technician typed
     *
     * @return string
     */
    private function _nameOf($hostID, $asked): string
    {
        $rows = self::_rows(
            'SELECT `hostName` FROM `hosts` WHERE `hostID` = :id',
            [':id' => (int)$hostID]
        );
        return count($rows) ? (string)$rows[0]['hostName'] : (string)$asked;
    }
    /**
     * Whether the host has a queued or running task. A trust check.
     *
     * @param int $hostID the host
     *
     * @throws \RuntimeException when the database refuses
     * @return bool
     */
    private function _hasActiveTask($hostID): bool
    {
        $states = array_map(
            'intval',
            self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            )
        );
        if (!count($states)) {
            return true;
        }
        $rows = self::_rows(
            'SELECT COUNT(*) AS `c` FROM `tasks` WHERE `taskHostID` = :id'
            . ' AND `taskStateID` IN (' . implode(',', $states) . ')',
            [':id' => (int)$hostID]
        );
        return !count($rows) || (int)$rows[0]['c'] > 0;
    }
    /**
     * Refuse when the host has an active task, or when that is unknown.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     *
     * @return void
     */
    private function _assertNoActiveTask($hostID, $name): void
    {
        try {
            $active = $this->_hasActiveTask($hostID);
        } catch (\RuntimeException $e) {
            throw self::_refuse(
                '#!no Could not check the tasks of ' . $name
                . '; nothing was changed.'
            );
        }
        if ($active) {
            throw self::_refuse(
                '#!no ' . $name . ' has an active task. Cancel it first.'
            );
        }
    }
    /**
     * The MACs of this computer, as the request names them.
     *
     * @return array lowercase, the first is the primary
     */
    private function _newMacs(): array
    {
        try {
            $macs = self::getHostItem(false, true, true, true);
        } catch (MacTie $e) {
            // The MACs are good. _assertMacsFree() names the one that
            // another host owns.
            $macs = self::$requestMacs;
        } catch (\Throwable $e) {
            $macs = [];
        }
        $macs = array_values(
            array_unique(array_map('strtolower', array_map('strval', (array)$macs)))
        );
        if (!count($macs)) {
            throw self::_refuse('#!no No usable MAC address on this computer.');
        }
        return $macs;
    }
    /**
     * The first of these MACs that another host owns, or null. Pending
     * rows count. A trust check.
     *
     * @param int   $hostID the host being replaced
     * @param array $macs   the MACs
     *
     * @throws \RuntimeException when the database refuses
     * @return string|null
     */
    private function _macOwnedElsewhere($hostID, array $macs)
    {
        $params = [':id' => (int)$hostID];
        $marks = [];
        foreach (array_values($macs) as $i => $mac) {
            $marks[] = ':m' . $i;
            $params[':m' . $i] = (string)$mac;
        }
        $rows = self::_rows(
            'SELECT `hmMAC`, `hmHostID` FROM `hostMAC`'
            . ' WHERE `hmMAC` IN (' . implode(',', $marks) . ')'
            . ' AND `hmHostID` <> :id LIMIT 1',
            $params
        );
        return count($rows) ? strtolower((string)$rows[0]['hmMAC']) : null;
    }
    /**
     * Refuse when a MAC belongs to another host, or that is unknown.
     *
     * @param int   $hostID the host
     * @param array $macs   the MACs
     *
     * @return void
     */
    private function _assertMacsFree($hostID, array $macs): void
    {
        try {
            $owned = $this->_macOwnedElsewhere($hostID, $macs);
        } catch (\RuntimeException $e) {
            throw self::_refuse(
                '#!no Could not check the MAC addresses; nothing was changed.'
            );
        }
        if (null !== $owned) {
            throw self::_refuse(
                '#!no MAC ' . $owned . ' belongs to another host.'
            );
        }
    }
    /**
     * Whether the firmware identity matches another host. A trust check.
     *
     * Stricter than SmbiosIdentity::pick() on the whole table: pick()
     * answers null for a tie, which would let a conflict through. Each
     * other host is scored on its own, and one that scores refuses. It runs
     * whatever FOG_HOST_IDENTIFY_SMBIOS says.
     *
     * @param int   $hostID the host being replaced
     * @param array $filter SmbiosIdentity::usable() of the request
     *
     * @throws \RuntimeException when the database refuses
     * @return bool
     */
    private function _firmwareOwnedElsewhere($hostID, array $filter): bool
    {
        if (!count($filter)) {
            return false;
        }
        $params = [':id' => (int)$hostID];
        $or = [];
        $i = 0;
        // Both forms: an earlier version stored the HTML-escaped one (#4546).
        foreach (SmbiosIdentity::storedForms($filter) as $field => $forms) {
            if (!isset(self::IDENTITY_COLUMNS[$field])) {
                continue;
            }
            foreach ((array)$forms as $value) {
                $or[] = '`' . self::IDENTITY_COLUMNS[$field] . '` = :f' . $i;
                $params[':f' . $i] = (string)$value;
                $i++;
            }
        }
        if (!count($or)) {
            return false;
        }
        $rows = self::_rows(
            'SELECT `iHostID` AS `hostID`, `iSystemUUID` AS `sysuuid`,'
            . ' `iSysserial` AS `sysserial`, `iMbserial` AS `mbserial`,'
            . ' `iCaseasset` AS `caseasset`, `iMemSerials` AS `memserials`'
            . ' FROM `inventory` INNER JOIN `hosts` ON `hostID` = `iHostID`'
            . ' WHERE `iHostID` <> :id AND `hostPending` = 0'
            . ' AND (' . implode(' OR ', $or) . ')',
            $params
        );
        foreach ($rows as $row) {
            if (null !== SmbiosIdentity::pick($filter, [$row])) {
                return true;
            }
        }
        return false;
    }
    /**
     * Refuse when the firmware matches another host, or that is unknown.
     *
     * @param int   $hostID the host
     * @param array $filter SmbiosIdentity::usable() of the request
     *
     * @return void
     */
    private function _assertFirmwareFree($hostID, array $filter): void
    {
        try {
            $owned = $this->_firmwareOwnedElsewhere($hostID, $filter);
        } catch (\RuntimeException $e) {
            throw self::_refuse(
                '#!no Could not check the firmware; nothing was changed.'
            );
        }
        if ($owned) {
            throw self::_refuse(
                "#!no This computer's firmware matches another host."
            );
        }
    }
    /**
     * The MACs the host holds now: primary first, then the rest sorted.
     *
     * @param int $hostID the host
     *
     * @throws \RuntimeException when the database refuses
     * @return array lowercase
     */
    private function _macsOf($hostID): array
    {
        $rows = self::_rows(
            'SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = :id'
            . ' ORDER BY `hmPrimary` DESC, `hmMAC` ASC',
            [':id' => (int)$hostID]
        );
        return array_map(
            function ($row) {
                return strtolower((string)$row['hmMAC']);
            },
            $rows
        );
    }
    /**
     * Whether the posted confirmation no longer matches the host. A trust
     * check.
     *
     * @param int $hostID the host
     *
     * @throws \RuntimeException when the database refuses
     * @return bool
     */
    private function _confirmationStale($hostID): bool
    {
        $expect = self::_field('expectmacs');
        if (false === $expect || '' === $expect) {
            return true;
        }
        return implode(',', $this->_macsOf($hostID)) !== $expect;
    }
    /**
     * Whether the host already has exactly these MACs: a retry of a commit
     * whose answer was lost. A trust check.
     *
     * @param int   $hostID the host
     * @param array $macs   the posted MACs
     *
     * @throws \RuntimeException when the database refuses
     * @return bool
     */
    private function _alreadyReplaced($hostID, array $macs): bool
    {
        $have = $this->_macsOf($hostID);
        $want = $macs;
        sort($have);
        sort($want);
        return count($have) > 0 && $have === $want;
    }
    /**
     * Refuse when the posted confirmation is stale, or that is unknown.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     *
     * @return void
     */
    private function _assertConfirmed($hostID, $name): void
    {
        try {
            $stale = $this->_confirmationStale($hostID);
        } catch (\RuntimeException $e) {
            throw self::_refuse(
                '#!no Could not check ' . $name . '; nothing was changed.'
            );
        }
        if ($stale) {
            throw self::_refuse(
                '#!no ' . $name . ' changed since you confirmed it.'
                . ' Start again.'
            );
        }
    }
    /**
     * The name of a hardware model.
     *
     * @param int $modelID the model id, 0 for none
     *
     * @throws \RuntimeException when the database refuses
     * @return string '' for none or an unknown id
     */
    private static function _modelName($modelID): string
    {
        if ($modelID < 1) {
            return '';
        }
        $rows = self::_rows(
            'SELECT `hwmName` FROM `hardwareModels` WHERE `hwmID` = :m',
            [':m' => (int)$modelID]
        );
        return count($rows) ? (string)$rows[0]['hwmName'] : '';
    }
    /**
     * Whether the account may queue a deploy of this image. A trust check.
     *
     * An image that uses the WIM file of another image needs both images in
     * the scope of the account (#3571).
     *
     * @param int $imageID The image of the host.
     *
     * @return bool
     */
    private function _mayDeploy($imageID): bool
    {
        return Authorization::canTaskType(TaskType::DEPLOY, (int)$this->_uid)
            && WimEdition::mayGive((int)$imageID, (int)$this->_uid);
    }
    /**
     * When the host was replaced, as stored, for service/inventory.php. A
     * trust check: the answer opens the tokenless inventory window.
     *
     * @param int $hostID the host
     *
     * @return string '' when never replaced or when the read fails
     */
    public static function replacedAt($hostID): string
    {
        try {
            $rows = self::_rows(
                'SELECT `hostReplacedTime` FROM `hosts` WHERE `hostID` = :id',
                [':id' => (int)$hostID]
            );
        } catch (\Throwable $e) {
            return '';
        }
        return count($rows) ? (string)($rows[0]['hostReplacedTime'] ?? '') : '';
    }
    /**
     * Answer a preview: what would change, and nothing changes.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     * @param array  $filter SmbiosIdentity::usable() of the request
     *
     * @return void
     */
    private function _preview($hostID, $name, array $filter): void
    {
        $Host = new Host((int)$hostID);
        $image = $Host->getImage();
        $imageName = $image->isValid() ? (string)$image->get('name') : 'none';
        $imageID = $image->isValid() ? (int)$image->get('id') : 0;
        $groupRows = self::_rows(
            'SELECT `groupID`, `groupName` FROM `groupMembers`'
            . ' INNER JOIN `groups` ON `groupID` = `gmGroupID`'
            . ' WHERE `gmHostID` = :id ORDER BY `groupName`',
            [':id' => (int)$hostID]
        );
        $ids = array_map(
            function ($row) {
                return (int)$row['groupID'];
            },
            $groupRows
        );
        $visible = SiteScope::filterInScope('group', $ids, (int)$this->_uid);
        $names = [];
        foreach ($groupRows as $row) {
            if (in_array((int)$row['groupID'], $visible, true)) {
                $names[] = (string)$row['groupName'];
            }
        }
        $hidden = count($ids) - count($names);
        $groups = implode(', ', $names);
        if ($hidden > 0) {
            $groups .= ('' === $groups ? '' : ' ')
                . '(+' . $hidden . ' outside your sites)';
        }
        $hostRow = self::_rows(
            'SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = :id',
            [':id' => (int)$hostID]
        );
        $model = self::_modelName(
            count($hostRow) ? (int)$hostRow[0]['hostHardwareModelID'] : 0
        );
        if ('' === $model) {
            $model = 'none';
        }
        $deploy = 1;
        $note = '';
        if (!$this->_mayDeploy($imageID)) {
            $deploy = 0;
            $note = 'that account may not deploy';
        } elseif (!$image->isValid()) {
            $deploy = 0;
            $note = 'no image assigned';
        } elseif (!$image->get('isEnabled')) {
            $deploy = 0;
            $note = 'the image is not enabled';
        } elseif (!$image->getStorageGroup()->isValid()) {
            $deploy = 0;
            $note = 'the image is not in a storage group';
        }
        $lines = [
            '#!ok',
            'host=' . $name,
            'image=' . $imageName . ($imageID ? ' (id ' . $imageID . ')' : ''),
            'groups=' . $groups,
            'macs=' . implode(',', $this->_macsOf($hostID)),
            'model=' . $model,
            'firmware=' . (count($filter) ? 'present' : 'none'),
            'deploy=' . $deploy,
            'deploynote=' . $note,
        ];
        echo implode("\n", array_map([self::class, '_line'], $lines));
    }
    /**
     * Commit the replace.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     * @param array  $macs   the new MACs, the first is the primary
     * @param array  $smbios the firmware as posted
     * @param array  $filter SmbiosIdentity::usable() of the request
     *
     * @return void
     */
    private function _commit(
        $hostID,
        $name,
        array $macs,
        array $smbios,
        array $filter
    ): void {
        $hostID = (int)$hostID;
        $this->_assertConfirmed($hostID, $name);
        $doimage = '1' === self::_field('doimage');
        $locked = false;
        try {
            $got = self::_rows(
                'SELECT GET_LOCK(:l, 10) AS `l`',
                [':l' => self::_lockName()]
            );
            $locked = count($got) && 1 === (int)$got[0]['l'];
        } catch (\RuntimeException $e) {
            $locked = false;
        }
        if (!$locked) {
            throw self::_refuse('#!no Another replace is running; try again.');
        }
        try {
            // A commit that waited behind another replace may find the host
            // changed. Check before any seat is removed: seats cannot be
            // put back. The lock is released by the finally below.
            $this->_assertConfirmed($hostID, $name);
            $this->_assertNoActiveTask($hostID, $name);
            $this->_replace($hostID, $name, $macs, $smbios, $filter);
        } finally {
            try {
                // _rows() reads the answer: a statement left open blocks the
                // next one on the unbuffered link (#4671).
                self::_rows('SELECT RELEASE_LOCK(:l)', [':l' => self::_lockName()]);
            } catch (\Throwable $e) {
                error_log('FOG replace host: lock release failed');
            }
        }
        $done = '';
        if ($doimage) {
            $Host = new Host($hostID);
            if (!$this->_mayDeploy($Host->get('imageID'))) {
                $done = 'Done, without imaging: that account may not deploy.';
            } else {
                try {
                    Registration::queueDeploy(
                        $Host,
                        $this->_username,
                        'Replace Host Deploy'
                    );
                } catch (\Exception $e) {
                    // queueDeploy() always throws; the message is the outcome.
                    $done = $e->getMessage();
                } catch (\Throwable $e) {
                    error_log('FOG replace host: deploy not queued: ' . $e->getMessage());
                    $done = 'Done, without imaging: the deploy could not be queued.';
                }
            }
        }
        echo self::_line('#!ok') . "\n"
            . self::_line('' !== $done ? $done : 'Done, without imaging');
    }
    /**
     * The seats, the header, the swap. The lock is held.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     * @param array  $macs   the new MACs
     * @param array  $smbios the firmware as posted
     * @param array  $filter SmbiosIdentity::usable() of the request
     *
     * @return void
     */
    private function _replace(
        $hostID,
        $name,
        array $macs,
        array $smbios,
        array $filter
    ): void {
        // C3. Seat::remove() opens its own transaction, and MySQL commits an
        // open one when another starts, so every seat goes first, and only
        // after each guard passed. A later failure leaves the host without
        // its agent seats and with its old hardware. The agent enrolls
        // again and waits for an administrator.
        $seatText = [];
        try {
            foreach (Seat::forHost($hostID) as $seat) {
                Seat::remove($hostID, (string)$seat['os'], $this->_username);
                $seatText[] = (string)$seat['os'] . ':'
                    . substr((string)$seat['fingerprint'], 0, 16);
            }
        } catch (\Throwable $e) {
            $this->_header($hostID, $name);
            Audit::markOutcome(
                Audit::FAILED,
                'agent seats removed: ' . implode(',', $seatText)
                . '; the next one failed'
            );
            throw self::_refuse(
                '#!no Could not remove the agent seats; nothing else was changed.'
            );
        }
        // C4. Before the transaction, so it survives a rollback.
        $header = $this->_header($hostID, $name);
        $inTx = false;
        try {
            self::_query('START TRANSACTION');
            $inTx = true;
            $lock = self::_rows(
                'SELECT `hostID` FROM `hosts` WHERE `hostID` = :id FOR UPDATE',
                [':id' => $hostID]
            );
            if (1 !== count($lock)) {
                throw self::_refuse('#!no No host named ' . $name . ' in your sites.');
            }
            // C5. Every guard again, under the row lock.
            $this->_assertNoActiveTask($hostID, $name);
            $this->_assertMacsFree($hostID, $macs);
            $this->_assertFirmwareFree($hostID, $filter);
            $this->_assertConfirmed($hostID, $name);
            $this->_swap($hostID, $name, $macs, $smbios, $header, $seatText);
            self::_query('COMMIT');
            $inTx = false;
        } catch (\Throwable $e) {
            if ($inTx) {
                try {
                    self::_query('ROLLBACK');
                } catch (\Throwable $ignored) {
                    // The server rolls back when the connection closes.
                }
            }
            $reason = $e instanceof \DomainException
                ? $e->getMessage()
                : 'Replace failed; nothing was changed.';
            Audit::markOutcome(Audit::FAILED, self::_line($reason));
            if ($e instanceof \DomainException) {
                throw $e;
            }
            error_log('FOG replace host: ' . self::shortName($e) . ': ' . $e->getMessage());
            throw self::_refuse('#!no Replace failed; nothing was changed.');
        }
    }
    /**
     * Write the audit header of the replace.
     *
     * @param int    $hostID the host
     * @param string $name   its name
     *
     * @return mixed the header, or false
     */
    private function _header($hostID, $name)
    {
        return Audit::record(
            [
                'subjectLabel' => $name,
                'text' => 'hardware replaced from PXE by ' . $this->_username,
            ] + $this->_auditRow((int)$hostID)
        );
    }
    /**
     * C6 to C9: the change rows, the MACs, the host row, the inventory.
     *
     * @param int    $hostID   the host
     * @param string $name     its name
     * @param array  $macs     the new MACs
     * @param array  $smbios   the firmware as posted
     * @param mixed  $header   the audit header
     * @param array  $seatText the seats removed
     *
     * @throws \Exception on any failure; the caller rolls back
     * @return void
     */
    private function _swap(
        $hostID,
        $name,
        array $macs,
        array $smbios,
        $header,
        array $seatText
    ): void {
        $hostRow = self::_rows(
            'SELECT `hostPubKey`, `hostSecToken`, `hostArchID`, `hostSbState`,'
            . ' `hostSbEnrolled`, `hostSbEnrollCert`, `hostSbEnrollVia`,'
            . ' `hostHardwareModelID`, `hostHardwareModelManual`'
            . ' FROM `hosts` WHERE `hostID` = :id',
            [':id' => $hostID]
        );
        if (1 !== count($hostRow)) {
            throw new \RuntimeException('host row missing');
        }
        $hostRow = $hostRow[0];
        $oldMacs = $this->_macsOf($hostID);
        $modelText = '';
        if ((int)$hostRow['hostHardwareModelID'] > 0) {
            $modelText = self::_modelName((int)$hostRow['hostHardwareModelID'])
                . ' (id ' . (int)$hostRow['hostHardwareModelID']
                . ', manual ' . (int)$hostRow['hostHardwareModelManual'] . ')';
        }
        $sb = implode(
            '/',
            [
                (string)$hostRow['hostSbState'],
                (string)$hostRow['hostSbEnrolled'],
                (string)$hostRow['hostSbEnrollCert'],
                (string)$hostRow['hostSbEnrollVia'],
            ]
        );
        $Inventory = (new Inventory())->set('hostID', $hostID)->load('hostID');
        if (!$Inventory instanceof Inventory || !$Inventory->isValid()) {
            $Inventory = (new Inventory())->set('hostID', $hostID);
        }
        $stored = SmbiosIdentity::storable($smbios);
        $diff = ['macs' => [implode(',', $oldMacs), implode(',', $macs)]];
        // The firmware identity is not listed here: the inventory save in C9
        // records every inventory field it changes (sysuuid, sysserial,
        // mbserial, caseasset, memserials) on this header. Listing them
        // again wrote each change row twice.
        $more = [
            // The host row holds NULL after C8. An audit change row stores an
            // unredacted NULL as '' (Audit: a real NULL means redacted), so
            // the new value is '' as on the host edit page.
            'hardwareModel' => [$modelText, '(manual 0)'],
            'archID' => [(string)$hostRow['hostArchID'], ''],
            'secureBoot' => [('///' === $sb ? '' : $sb), ''],
            'agentSeats' => [implode(',', $seatText), ''],
            'legacyClientKey' => [
                ('' !== (string)$hostRow['hostPubKey']
                    || '' !== (string)$hostRow['hostSecToken'] ? 'set' : ''),
                '',
            ],
        ];
        foreach ($more as $field => $pair) {
            if ('' !== $pair[0]) {
                $diff[$field] = $pair;
            }
        }
        Audit::changes($header, 'host', $hostID, $diff, $name);
        // C7. The unique hmMAC index is the backstop for two replaces that
        // name one NIC.
        self::_query(
            'DELETE FROM `hostMAC` WHERE `hmHostID` = :id',
            [':id' => $hostID]
        );
        foreach (array_values($macs) as $i => $mac) {
            $res = self::$DB->query(
                'INSERT INTO `hostMAC`'
                . ' (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`)'
                . ' VALUES (:id, :mac, :pri, 0)',
                [],
                [':id' => $hostID, ':mac' => $mac, ':pri' => 0 === $i ? 1 : 0]
            );
            if (false !== $res->error) {
                if (1062 === (int)$res->errorCode) {
                    throw self::_refuse(
                        '#!no MAC ' . $mac . ' belongs to another host.'
                    );
                }
                throw new \RuntimeException('hostMAC insert failed');
            }
        }
        // C8. One targeted UPDATE. Host::save() would rewrite the agent
        // mirror and every dirty field.
        self::_query(
            'UPDATE `hosts` SET `hostPubKey` = \'\', `hostSecToken` = \'\','
            . ' `hostSecTokenPrev` = \'\', `hostSecTime` = NULL,'
            . ' `hostSecVouched` = 0, `hostInfoKey` = NULL,'
            . ' `hostInfoLock` = 0, `hostInfoLockTime` = 0,'
            . ' `hostAuthFailSince` = NULL, `hostAuthFailCode` = \'\','
            . ' `hostAuthFailCount` = 0, `hostAuthFailIP` = \'\','
            . ' `hostSbState` = NULL, `hostSbStateTime` = NULL,'
            . ' `hostSbEnrolled` = NULL, `hostSbEnrollCert` = NULL,'
            . ' `hostSbEnrollVia` = NULL, `hostSbRegistrationPending` = NULL, `hostArchID` = NULL,'
            . ' `hostHardwareModelID` = NULL, `hostHardwareModelManual` = 0,'
            . ' `hostReplacedTime` = :now WHERE `hostID` = :id',
            [':now' => self::storageNow(), ':id' => $hostID]
        );
        // C9. The old machine's hardware goes. The tags are the
        // administrator's and stay.
        foreach (self::INVENTORY_BLANK as $field) {
            $Inventory->set($field, '');
        }
        foreach ($stored as $field => $value) {
            $Inventory->set($field, $value);
        }
        if (!$Inventory->save()) {
            throw new \RuntimeException('inventory save failed');
        }
        // The report belongs to the old machine. The new one has sent only
        // its firmware identity.
        if (!Inventory::recordCollected($hostID, false)) {
            throw new \RuntimeException('inventory time reset failed');
        }
        // #3216: the raw UPDATE above skips Host::save(), so it announces
        // the user-visible change itself, for the fields whose value the
        // UPDATE changed (read into $hostRow above). The rest of that row
        // is bookkeeping (EntityEvents::BOOKKEEPING).
        $replaced = [];
        if (null !== $hostRow['hostArchID']) {
            $replaced[] = 'archID';
        }
        if (null !== $hostRow['hostHardwareModelID']) {
            $replaced[] = 'hardwareModelID';
        }
        if (0 !== (int)$hostRow['hostHardwareModelManual']) {
            $replaced[] = 'hardwareModelManual';
        }
        EntityEvents::updatedMany('host', [$hostID], $replaced);
    }
}
