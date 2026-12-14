<?php
/**
 * A software entry: a package a host is held to (design 0003).
 *
 * PHP version 7.4+
 *
 * @category Software
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\Route;

/**
 * A software entry: a package a host is held to (design 0003).
 *
 * @category Software
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Software extends FOGController
{
    /**
     * The software table.
     *
     * @var string
     */
    protected $databaseTable = 'software';
    /**
     * The software fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'swID',
        'name' => 'swName',
        'description' => 'swDesc',
        'backend' => 'swBackend',
        'package' => 'swPackage',
        'version' => 'swVersion',
        'state' => 'swState',
        'source' => 'swSource',
        'args' => 'swArgs',
        'timeout' => 'swTimeout',
        'returnCodes' => 'swReturnCodes',
        'isEnabled' => 'swEnabled',
        'stopSnapins' => 'swStopSnapins',
        'cache' => 'swCache',
        'createdTime' => 'swCreateDate',
        'createdBy' => 'swCreator',
        // The snapin backend (#2793). An entry on any other backend ignores
        // these five. Last, so a headerless CSV keeps the positions it had.
        'installSnapin' => 'swInstallSnapinID',
        'uninstallSnapin' => 'swUninstallSnapinID',
        'detectType' => 'swDetectType',
        'detectValue' => 'swDetectValue',
        'revision' => 'swRevision'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'package'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts'
    ];
    /**
     * The backends a server knows how to describe; the agent decides
     * which it can run.
     */
    const BACKENDS = [
        'choco' => 'Chocolatey',
        'flatpak' => 'Flatpak',
        'snap' => 'Snap',
        // The package is a snapin the entry runs, held to a detection rule
        // and a revision (#2793).
        self::BACKEND_SNAPIN => 'Snapin',
        // winget takes an exact version (--version), so it is pinnable
        // and stays out of UNPINNABLE.
        'winget' => 'WinGet'
    ];
    /**
     * The backends that cannot hold an exact version. These managers pin
     * by commit or revision, not by a version string, so an exact version
     * is refused.
     */
    const UNPINNABLE = ['flatpak', 'snap'];
    /**
     * The backend an empty value means: the swBackend column default.
     */
    const DEFAULT_BACKEND = 'choco';
    /**
     * The backend whose payload is a snapin (#2793).
     */
    const BACKEND_SNAPIN = 'snapin';
    /**
     * The detection rule types of a snapin entry.
     */
    const DETECT_TYPES = ['registry', 'fileversion', 'msi', 'script'];
    /**
     * The longest detection value, the bytes a TEXT column holds.
     */
    const MAX_DETECT_VALUE = 65535;
    /**
     * The one message for a pinned version on an UNPINNABLE backend, so
     * the page and save() say the same thing.
     *
     * @return string
     */
    public static function pinRefusal()
    {
        return _(
            'Flatpak and Snap cannot hold an exact version. '
            . 'Choose any version or latest.'
        );
    }
    /**
     * The states.
     */
    const STATES = ['present', 'absent'];
    /**
     * Refuses a link state (softwareAssoc.swaState, groupSoftwareAssoc
     * .gswaState) that is not empty or one of STATES. Empty means "use the
     * entry's own state" (GH-2129).
     *
     * @param mixed $state the link's state
     *
     * @throws \Exception for any other value
     *
     * @return void
     */
    public static function assertLinkState($state)
    {
        $state = (string)$state;
        if ('' !== $state && !in_array($state, self::STATES, true)) {
            throw new \Exception(_('State must be present, absent or empty.'));
        }
    }
    /**
     * A link state as an override: 'present', 'absent', or null for
     * anything else (empty included), meaning "use the entry's own state".
     *
     * @param mixed $state the link's state as stored or submitted
     *
     * @return string|null
     */
    public static function linkState($state)
    {
        $state = (string)$state;
        return in_array($state, self::STATES, true) ? $state : null;
    }
    /**
     * Removes the entry and everything that hangs off it.
     *
     * @param string $key the key to match on
     *
     * @return object
     */
    public function destroy($key = 'id')
    {
        $find = ['softwareID' => $this->get('id')];
        Route::deletemass('softwareassociation', $find);
        Route::deletemass('groupsoftwareassociation', $find);
        Route::deletemass('softwarestatus', $find);
        // Its items in bundles (#2707), by type: biItemID has no FK.
        Route::deletemass(
            'bundleitem',
            ['itemID' => $this->get('id'), 'type' => BundleItem::TYPE_SOFTWARE]
        );
        return parent::destroy($key);
    }
    /**
     * Loads the directly assigned hosts.
     *
     * @return void
     */
    protected function loadHosts()
    {
        $this->_loadHostIds(
            'softwareassociation',
            ['softwareID' => $this->get('id')],
            'hostID'
        );
    }
    /**
     * Assigns hosts directly.
     *
     * @param array $addArray the host ids
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Unassigns hosts.
     *
     * @param array $removeArray the host ids
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * A stored or posted snapin id as the column holds it: the id, or NULL
     * for '', null and an integer of 0 or less. NULL is the "no snapin"
     * sentinel, never 0.
     *
     * @param mixed $raw the value
     *
     * @return mixed int for an id, null for none, else the value unchanged
     */
    public static function snapinID($raw)
    {
        if (null === $raw || (is_string($raw) && '' === trim($raw))) {
            return null;
        }
        if (is_numeric($raw)) {
            return (int)$raw < 1 ? null : (int)$raw;
        }
        return $raw;
    }
    /**
     * The first rule a snapin entry breaks, or null. The one place the
     * rules live: save() applies them to every writer, REST included, and
     * the edit page applies them to the posted form, so the two say the
     * same thing.
     *
     * @param array $v         package, version, state, installSnapin,
     *                         uninstallSnapin, detectType, detectValue
     * @param bool  $checkInstallRule whether the install snapin rule applies:
     *                                the entry is new, or this save changes
     *                                installSnapin or backend
     * @param bool  $checkAbsentRule  whether the absent rule applies: the
     *                                entry is new, or this save changes
     *                                state, uninstallSnapin or backend
     * @param int   $selfID           this entry's id, 0 when new
     *
     * @return string|null the translated message
     */
    private static function _snapinRefusal(
        array $v,
        $checkInstallRule,
        $checkAbsentRule,
        $selfID
    ) {
        $install = (int)($v['installSnapin'] ?? 0);
        if ($checkInstallRule
            && ($install < 1 || !(new Snapin($install))->isValid())
        ) {
            return _('A snapin entry needs an install snapin.');
        }
        $value = (string)($v['detectValue'] ?? '');
        if (!in_array((string)($v['detectType'] ?? ''), self::DETECT_TYPES, true)
            || '' === $value
        ) {
            return _('A snapin entry needs a detection rule.');
        }
        if (strlen($value) > self::MAX_DETECT_VALUE) {
            return _('The detection rule is too long.');
        }
        if ('latest' === (string)($v['version'] ?? '')) {
            return _(
                'A snapin entry has no source to track; '
                . 'set an exact version or leave it empty.'
            );
        }
        if ($checkAbsentRule
            && 'absent' === (string)($v['state'] ?? '')
            && (int)($v['uninstallSnapin'] ?? 0) < 1
        ) {
            return _('An absent snapin entry needs an uninstall snapin.');
        }
        $package = strtolower((string)($v['package'] ?? ''));
        $others = Route::getIds(
            'software',
            ['backend' => self::BACKEND_SNAPIN],
            ['id', 'package']
        );
        foreach ((array)$others as $other) {
            $other = (array)$other;
            if ((int)($other['id'] ?? 0) !== (int)$selfID
                && strtolower((string)($other['package'] ?? '')) === $package
            ) {
                return _('Another snapin entry already uses this package id.');
            }
        }
        return null;
    }
    /**
     * Which of the two change-gated snapin rules a save must apply. Called
     * only through snapinEntryRefusal(), which save() and the edit page
     * both use.
     *
     * The install snapin rule applies to a new entry and to a save that
     * changes installSnapin or backend. The absent rule applies to a new
     * entry and to a save that changes state, uninstallSnapin or backend.
     * So deleting a snapin, which sets the column to NULL, blocks no later
     * save. Snapin ids are compared after snapinID(), so '' , null and 0
     * are the same "no snapin".
     *
     * @param array $new the entry as it will be written: backend, state,
     *                   installSnapin, uninstallSnapin
     * @param array $old the same keys as stored; empty for a new entry
     *
     * @return array [checkInstallRule, checkAbsentRule], both bool
     */
    private static function _snapinRuleGates(array $new, array $old)
    {
        if ([] === $old || !array_key_exists('backend', $old)) {
            return [true, true];
        }
        $text = function ($row, $key) {
            return (string)($row[$key] ?? '');
        };
        $id = function ($row, $key) {
            return (int)self::snapinID($row[$key] ?? null);
        };
        $backendChanged = $text($new, 'backend') !== $text($old, 'backend');
        $checkInstallRule = $backendChanged
            || $id($new, 'installSnapin') !== $id($old, 'installSnapin');
        $checkAbsentRule = $backendChanged
            || $text($new, 'state') !== $text($old, 'state')
            || $id($new, 'uninstallSnapin') !== $id($old, 'uninstallSnapin');
        return [$checkInstallRule, $checkAbsentRule];
    }
    /**
     * The refusal for a revision that is not a whole number of zero or
     * more, or null. Empty is allowed: it stores the column default.
     *
     * @param mixed $revision the value
     *
     * @return string|null the translated message
     */
    public static function revisionRefusal($revision)
    {
        if ('' !== (string)$revision
            && false === filter_var(
                $revision,
                FILTER_VALIDATE_INT,
                // The column is INT UNSIGNED; a larger value would be
                // clamped silently, because PDODB clears sql_mode. min()
                // keeps the bound an int on 32-bit PHP, where 4294967295
                // is a float that filter_var would wrap.
                ['options' => [
                    'min_range' => 0,
                    'max_range' => min(PHP_INT_MAX, 4294967295)
                ]]
            )
        ) {
            return _('Revision must be a whole number, zero or more.');
        }
        return null;
    }
    /**
     * The one call sequence save() and the edit page both run for a snapin
     * entry: work out which change-gated rules apply, then check them.
     *
     * @param array $new    backend, state, installSnapin, uninstallSnapin,
     *                      package, version, detectType, detectValue
     * @param array $old    the stored backend, state, installSnapin and
     *                      uninstallSnapin; empty for a new entry
     * @param int   $selfID this entry's id, 0 when new
     *
     * @return string|null the translated message
     */
    public static function snapinEntryRefusal(array $new, array $old, $selfID)
    {
        // _snapinRuleGates() reads only backend, state and the two ids.
        list($checkInstallRule, $checkAbsentRule)
            = self::_snapinRuleGates($new, $old);
        return self::_snapinRefusal(
            $new,
            $checkInstallRule,
            $checkAbsentRule,
            $selfID
        );
    }
    /**
     * Applies snapinEntryRefusal() to this entry against the row as it was
     * loaded, as Snapin::save() compares its file.
     *
     * @param string $backend the entry's backend, the default applied
     * @param string $version the entry's version
     *
     * @throws \Exception with the refusal
     *
     * @return void
     */
    private function _assertSnapinEntry($backend, $version)
    {
        $install = $this->get('installSnapin');
        $uninstall = $this->get('uninstallSnapin');
        // A new entry, or one never loaded, has no old row: both rules run.
        $old = (int)$this->get('id') < 1 ? [] : $this->original;
        $why = self::snapinEntryRefusal(
            [
                'backend' => $backend,
                'package' => (string)$this->get('package'),
                'version' => $version,
                'state' => (string)$this->get('state'),
                'installSnapin' => $install,
                'uninstallSnapin' => $uninstall,
                'detectType' => (string)$this->get('detectType'),
                'detectValue' => (string)$this->get('detectValue')
            ],
            $old,
            (int)$this->get('id')
        );
        if (null !== $why) {
            throw new \Exception($why);
        }
    }
    /**
     * Saves, writing the host assignments as rows.
     *
     * @return object|bool false when the row itself did not save
     */
    public function save()
    {
        // The backend rules live here, not only on the page, because the
        // REST API sets fields directly and never sees the page's checks.
        // Empty means the column default, DEFAULT_BACKEND.
        $backend = (string)$this->get('backend') ?: self::DEFAULT_BACKEND;
        if (!array_key_exists($backend, self::BACKENDS)) {
            throw new \Exception(_('Please select a valid backend.'));
        }
        $version = (string)$this->get('version');
        if (in_array($backend, self::UNPINNABLE, true)
            && '' !== $version
            && 'latest' !== $version
        ) {
            throw new \Exception(self::pinRefusal());
        }
        // FOGController turns an empty value into NULL only for a key that
        // ends in "id", and these two do not. A 0 would break the foreign
        // key (error 1452), so NULL, the "no snapin" sentinel, is written
        // for '', null and an integer of 0 or less. This runs for every
        // backend: the column is ignored on any but snapin, but it still
        // has the foreign key.
        foreach (['installSnapin', 'uninstallSnapin'] as $key) {
            $this->set($key, self::snapinID($this->get($key)));
        }
        // The revision column is unsigned, for every backend.
        $why = self::revisionRefusal($this->get('revision'));
        if (null !== $why) {
            throw new \Exception($why);
        }
        if (self::BACKEND_SNAPIN === $backend) {
            $this->_assertSnapinEntry($backend, $version);
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        $this->assocSetter('Software', 'host');
        return $this->load();
    }
}
