<?php
/**
 * The global settings class.
 *
 * PHP version 7.4+
 *
 * @category Setting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\Route;
use FOG\Util\DebugSshKeys;
use FOG\Util\FirmwareApproval;
use FOG\Util\PasswordPolicy;
use FOG\Util\ServiceLog;
use FOG\Util\StoredSecret;
use FOG\Util\WebLogo;

/**
 * The global settings class.
 *
 * @category Setting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Setting extends FOGController
{
    /**
     * The boot exit types, BIOS and EFI.
     */
    const EXIT_TYPES = [
        'sanboot',
        'grub',
        'grub_first_hdd',
        'grub_first_cdrom',
        'grub_first_found_windows',
        'refind_efi',
        'exit',
    ];
    /**
     * The setting table name.
     *
     * @var string
     */
    protected $databaseTable = 'globalSettings';
    /**
     * The setting fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'settingID',
        'name' => 'settingKey',
        'description' => 'settingDesc',
        'value' => 'settingValue',
        'category' => 'settingCategory'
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
     * Is this key a sealed field (#3156)?
     *
     * Only the value of a setting named in StoredSecret::SETTINGS is sealed,
     * so get('value') opens it and save() seals it, by the row's own name.
     *
     * @param string $key the friendly name, already normalized by key()
     *
     * @return bool
     */
    protected function _isSealedField($key)
    {
        if ('value' !== $key) {
            return false;
        }
        // The raw data first: load() calls this while it fills the row.
        $name = $this->data['name'] ?? $this->get('name');
        return StoredSecret::isSecretSetting(trim((string)$name));
    }
    /**
     * Saves the setting. The FOG_DEBUG_SSH_KEYS value is validated before the
     * write. The audit runs after a successful write, and it covers a rename
     * onto or away from that name, and a create that lands on the key row.
     *
     * The REST create and edit routes save through here. The FOG Settings
     * page writes with insertBatch() and does the same two steps itself.
     * The setting gives root SSH on every machine in a debug task (#2193).
     *
     * @throws \InvalidArgumentException code 400 when the keys do not parse
     *
     * @return bool|object false, or $this as parent::save() returns it
     */
    public function save()
    {
        $this->assertAssignable();
        $id = (int)$this->get('id');
        // The stored row, read from the table: this object already holds the
        // new name and value. A rename changes which row is the key setting,
        // so the name before matters as well as the value.
        $stored = $id > 0 ? new self($id) : null;
        if (strcasecmp(trim((string)$this->get('name')), WebLogo::SETTING) === 0
            || ($stored !== null && strcasecmp((string)$stored->get('name'), WebLogo::SETTING) === 0)
        ) {
            throw new \InvalidArgumentException(_('Manage the organization logo in FOG Configuration.'), 400);
        }
        // The password pattern (#2513): FOG Settings checks it, and so does
        // this, the writer for the REST create and edit routes. Only a new
        // value is checked, so a value stored before the check does not
        // block a rename or a description edit.
        if (PasswordPolicy::PATTERN === trim((string)$this->get('name'))) {
            // Trimmed, as FOGController::save() writes it: the value that
            // is checked is the value that is stored.
            $value = trim((string)$this->get('value'));
            if (null === $stored || $value !== (string)$stored->get('value')) {
                $error = PasswordPolicy::patternError($value);
                if (null !== $error) {
                    // 400, like DebugSshKeys: the caller sent a bad value.
                    throw new \InvalidArgumentException($error, 400);
                }
            }
        }
        // FOG_API_TOKEN is stored as its hash (#3169). The REST create and
        // edit routes save through here, so a value they send is hashed
        // too. A value that already has the prefix is the stored hash (the
        // FOG Settings page hashes before it writes), so it is not hashed
        // twice. Storing a hash string as sent is safe: the check hashes
        // the presented token, so the hash itself never authenticates.
        if ('FOG_API_TOKEN' === trim((string)$this->get('name'))) {
            $value = trim((string)$this->get('value'));
            if (0 !== strpos($value, 'sha256:')) {
                $this->set('value', self::apiTokenHash($value));
            }
        }
        // The firmware approval mode (#2457, phase 3): FOG Settings checks
        // it, and so does this, the writer for the REST create and edit
        // routes. A value other than off or required is refused, so the API
        // cannot store one. FirmwareApproval reads any other stored value as
        // required.
        if (FirmwareApproval::SETTING === trim((string)$this->get('name'))) {
            $value = trim((string)$this->get('value'));
            if (null === $stored || $value !== (string)$stored->get('value')) {
                if (!FirmwareApproval::isValidMode($value)) {
                    throw new \InvalidArgumentException(
                        FirmwareApproval::SETTING . ' ' . _('must be off or required'),
                        400
                    );
                }
            }
        }
        // Firmware with every deploy (#3147), as above.
        if (FirmwareApproval::DEPLOY_SETTING === trim((string)$this->get('name'))) {
            $value = trim((string)$this->get('value'));
            if ((null === $stored || $value !== (string)$stored->get('value'))
                && !in_array($value, FirmwareApproval::DEPLOY_MODES, true)
            ) {
                throw new \InvalidArgumentException(
                    FirmwareApproval::DEPLOY_SETTING . ' ' . _('must be off, before or after'),
                    400
                );
            }
        }
        // The trusted proxy list (schema 568): FOG Settings checks it, and so
        // does this, so the API cannot store a bad entry or a /0 range that
        // would make every client a trusted proxy.
        if ('FOG_API_TRUSTED_PROXIES' === trim((string)$this->get('name'))) {
            $value = trim((string)$this->get('value'));
            if (null === $stored || $value !== (string)$stored->get('value')) {
                try {
                    $value = Role::normalizeNetworks($value);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException(
                        'FOG_API_TRUSTED_PROXIES ' . $e->getMessage(),
                        400
                    );
                }
                foreach (Role::splitNetworks($value) as $entry) {
                    $prefix = explode('/', $entry, 2)[1] ?? null;
                    if (null !== $prefix && 0 === (int)$prefix) {
                        throw new \InvalidArgumentException(
                            'FOG_API_TRUSTED_PROXIES ' . sprintf(
                                _('%s would trust every address.'),
                                $entry
                            ),
                            400
                        );
                    }
                }
            }
        }
        // A service log name (#3924): FOG Settings checks it, and so does
        // this. The stored value counts only for the same setting, so a
        // create and a rename onto such a name are checked too.
        $logName = trim((string)$this->get('name'));
        self::assertLogFileName(
            $logName,
            trim((string)$this->get('value')),
            null !== $stored && $logName === (string)$stored->get('name')
                ? (string)$stored->get('value')
                : null
        );
        // The new name is trimmed because parent::save() trims every string
        // before it writes: " FOG_DEBUG_SSH_KEYS" is stored as the key name.
        // A stored name was trimmed by that same writer, so it compares as is.
        $isKeys = DebugSshKeys::SETTING === trim((string)$this->get('name'));
        $storedIsKeys = null !== $stored
            && DebugSshKeys::SETTING === (string)$stored->get('name');
        if (!$isKeys && !$storedIsKeys) {
            $saved = parent::save();
            // Only a write that landed (#2684): the FOG Settings page
            // (FOGConfigurationPage) clears the settings cache after its
            // write too. Without this, other processes keep the old value
            // until their cache entry expires.
            if ($saved) {
                self::clearSettingsCache();
            }
            return $saved;
        }
        if ($isKeys) {
            $this->set('value', DebugSshKeys::normalize((string)$this->get('value')));
        }
        // The keys before the write. Renaming away: this row's keys. Saving
        // under the key name: the keys the key row holds now, wherever it
        // is. A create, or a rename of another row onto the name, lands on
        // that row through ON DUPLICATE KEY UPDATE (settingKey is unique),
        // so its keys are the ones replaced. No key row: no keys.
        if ($storedIsKeys) {
            $old = DebugSshKeys::normalizeStored((string)$stored->get('value'));
        } else {
            $old = (string)self::storedDebugSshKeys();
        }
        $new = $isKeys ? (string)$this->get('value') : '';
        $saved = parent::save();
        if (!$saved) {
            return false;
        }
        // Same as the plain return path above (#2684).
        self::clearSettingsCache();
        DebugSshKeys::recordChange(
            $old,
            $new,
            $id > 0 ? 'settings.edit' : 'settings.create'
        );
        return $saved;
    }
    /**
     * Refuses a role setting that grants more than the caller holds.
     *
     * The bulk edit asks this before its transaction, so the audit row of a
     * refusal is kept (Route::_joiningUpdate()).
     *
     * @throws \Exception code 403 when the caller may not assign the role
     *
     * @return void
     */
    public function assertAssignable()
    {
        $id = (int)$this->get('id');
        $stored = $id > 0 ? new self($id) : null;
        $name = trim((string)$this->get('name'));
        self::assertRoleSetting(
            $name,
            $this->get('value'),
            null !== $stored && $name === (string)$stored->get('name')
                ? $stored->get('value')
                : ''
        );
    }
    /**
     * Refuses a new value of a setting that gives users a role.
     *
     * The LDAP plugin gives the role named in FOG_PLUGIN_LDAP_ADMIN_ROLE,
     * _USER_ROLE or _NOMATCH_ROLE to users as they sign in. So storing one is
     * a role assignment. The rule goes by the shape of the name, because core
     * does not know which plugins are installed: a plugin setting that holds
     * a role id is named FOG_PLUGIN_<name>_ROLE.
     *
     * @param string $name  the setting name
     * @param mixed  $value the new value
     * @param mixed  $old   the stored value; the same value grants nothing new
     *
     * @throws \Exception code 403 when the caller may not assign the role
     *
     * @return void
     */
    public static function assertRoleSetting($name, $value, $old)
    {
        // Without regard to case: the settingKey collation ignores it, so a
        // row created as fog_plugin_..._role lands on the real one.
        if (preg_match('/^FOG_PLUGIN_\w+_ROLE$/i', $name)
            && (int)$value !== (int)$old
        ) {
            Authorization::assertCanAssignRoles([(int)$value]);
        }
    }
    /**
     * Refuses a new service log name that is not a plain file name (#3924).
     *
     * A service joins the name to its log folder, and most run as root. The
     * rule goes by the end of the setting name, so it covers each service.
     * A bad value stored before this check stays: ServiceLog::fileName()
     * makes the service use its default name.
     *
     * @param string      $name  the setting name
     * @param string      $value the new value, trimmed as it will be stored
     * @param string|null $old   the stored value, which is not refused; null
     *                           when there is none
     *
     * @throws \InvalidArgumentException code 400 when the name is refused
     *
     * @return void
     */
    public static function assertLogFileName($name, $value, $old)
    {
        // Without regard to case, as in assertRoleSetting().
        if (preg_match('/LOGFILENAME$/iD', $name)
            && $value !== $old
            && !ServiceLog::isFileName($value)
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('%s must be a plain file name: not empty, not . or .., and with no slash, backslash or control character'),
                    $name
                ),
                400
            );
        }
    }
    /**
     * The debug SSH keys the key row holds now.
     *
     * The SQL name filter only narrows the candidates: the column collation
     * ignores case and trailing spaces. The loaded name is then compared
     * exactly, as FOGBase::getSetting() reads it. Setting::save() and the
     * REST delete (Route::deletemass()) both use this.
     *
     * @param array|null $ids only these setting ids; null for any row
     *
     * @return string|null the normalized keys, or null when no key row
     *                     matches
     */
    public static function storedDebugSshKeys(?array $ids = null): ?string
    {
        $where = ['name' => DebugSshKeys::SETTING];
        if (null !== $ids) {
            // An empty id list would drop the id filter and match any row.
            if (count($ids) < 1) {
                return null;
            }
            $where['id'] = $ids;
        }
        foreach ((array)Route::getIds('setting', $where) as $rowId) {
            $row = new self($rowId);
            if (DebugSshKeys::SETTING === (string)$row->get('name')) {
                return DebugSshKeys::normalizeStored((string)$row->get('value'));
            }
        }
        return null;
    }
    /**
     * Builds the exit type selectors for us.
     *
     * @param string $name      What to call the form selector (name=)
     * @param string $selected  Which is the selected item.
     * @param bool   $nullField Is there going to be a null starter.
     * @param string $id        ID name to give.
     * @param string $extra     Raw attribute text for the select, such as
     *                          FOGPage::fogField('key'). Not escaped.
     *
     * @return string
     */
    public static function buildExitSelector(
        $name = '',
        $selected = '',
        $nullField = false,
        $id = '',
        $extra = ''
    ) {
        $types = self::EXIT_TYPES;
        if ($nullField) {
            array_unshift(
                $types,
                sprintf(
                    ' - %s -',
                    _('Please Select an option')
                )
            );
        }
        $options = sprintf(
            '<select name="%s" autocomplete="off" class="form-control fog-select2"%s%s>',
            $name,
            (
                $id ? ' id="'
                . $id
                . '"' :
                ''
            ),
            $extra
        );
        foreach ($types as $i => &$viewop) {
            $show = strtoupper($viewop);
            $value = $viewop;
            if ($nullField
                && $i == 0
            ) {
                $show = $viewop;
                $value = '';
            }
            $options .= sprintf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e($value),
                (
                    strtolower($selected) == $value ?
                    ' selected' :
                    ''
                ),
                \Initiator::e($show)
            );
            unset($viewop);
        }
        unset($viewop);
        return $options.'</select>';
    }
}
