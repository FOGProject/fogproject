<?php
/**
 * Configure global level module/services.
 * These are things like hostname changer, display, etc...
 *
 * PHP version 7.4+
 *
 * @category ServiceConfigurationPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\ClientModulesPage;
use FOG\Base\FOGPage;
use FOG\Exception\ServerFault;
use FOG\Items\Module;
use FOG\Items\Setting;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Configure global level module/services.
 * These are things like hostname changer, display, etc...
 *
 * @category ServiceConfigurationPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ServiceConfigurationPage extends FOGPage
{
    use ClientModulesPage;

    /**
     * The global module status storage
     *
     * @var array
     */
    private static $_moduleName = [];
    /**
     * The global entry points storage
     *
     * @var array
     */
    private static $_modNames = [];
    /**
     * The actual modules themselves
     *
     * @var array
     */
    private static $_modules = [];
    /**
     * The node this page works off of.
     *
     * @var string
     */
    public $node = 'service';
    /**
     * Initializes the service page.
     *
     * @param string $name The name to start with.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Agent/Client Settings');
        parent::__construct($this->name);
        self::$_moduleName = self::getGlobalModuleStatus();
        self::$_modNames = self::getGlobalModuleStatus(true);
        // Loop the client module options
        self::$_modules = Route::getList(
            'module',
            ['shortName' => array_keys(self::getGlobalModuleStatus())]
        );
    }
    /**
     * Draws the settings of one module.
     *
     * Static, so it is not a sub. ModuleManagement calls it too, and the
     * caller has checked service.view.
     *
     * @param Module $Module the module
     *
     * @return void
     */
    public static function moduleSettings(Module $Module)
    {
        $short = strtolower((string)$Module->get('shortName'));
        $func = 'service' . ucfirst($short);
        // A plugin can add a module that this page does not know. Only the
        // modules of FOG are looked up: the short name is data, and it must
        // not name another service* method, such as a save.
        if (!in_array($short, self::getGlobalModuleStatus(false, true), true)
            || !method_exists(__CLASS__, $func)
        ) {
            echo '<div class="card-body">'
                . _('This module has no settings to configure.') . '</div>';
            return;
        }
        (new self())->{$func}();
    }
    /**
     * The module row with this short name. The display name can change, so it
     * never finds a module.
     *
     * @param string $key the short name
     *
     * @throws \Exception when there is no such row
     *
     * @return object
     */
    private static function _moduleRow($key)
    {
        foreach (self::$_modules as $module) {
            if (0 === strcasecmp($key, (string)$module->shortName)) {
                return $module;
            }
        }
        throw new \Exception(_('This module does not exist.'));
    }
    /**
     * Renders a global module/service settings tab.
     *
     * Every service tab is a CSRF form with the same two checkboxes
     * (Module Enabled / Enabled by Default), drawn inside the card of
     * overviewPane(); only the module it targets, the field id prefix, the
     * FIELDS hook and any extra per-module fields differ.
     *
     * @param string $key         The module shortName (and tab/form slug).
     * @param string $idPrefix    The checkbox id prefix (e.g. 'sc').
     * @param string $hook        The MODULE_*_FIELDS event to fire.
     * @param array  $extraFields Extra label=>input fields appended after
     *                            the enabled/default pair.
     *
     * @return void
     */
    private function _renderModuleTab(
        $key,
        $idPrefix,
        $hook,
        array $extraFields = []
    ) {
        // Explicit: this form is also drawn on node=module.
        $action = '../management/index.php?node=service&sub=edit&tab=service-' . $key;
        $props = ' method="post" action="' . $action . '" ';

        $buttons = '';
        if (self::mayPost('service', 'edit')) {
            $buttons .= self::makeButton(
                $key . '-update',
                _('Update'),
                'btn btn-primary float-end module-settings-update',
                $props
            );
        }
        $Module = self::_moduleRow($key);

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'is' . $idPrefix . 'Enabled',
                _('Module Enabled')
            ) => self::makeInput(
                '',
                'isEnabled',
                '',
                'checkbox',
                'is' . $idPrefix . 'Enabled',
                '',
                false,
                false,
                -1,
                -1,
                (self::$_moduleName[$key] ? ' checked' : '')
            ),
            self::makeLabel(
                $labelClass,
                'is' . $idPrefix . 'Default',
                _('Enabled by Default')
            ) => self::makeInput(
                '',
                'isDefault',
                '',
                'checkbox',
                'is' . $idPrefix . 'Default',
                '',
                false,
                false,
                -1,
                -1,
                ($Module->isDefault ? ' checked' : '')
            )
        ];
        $fields = array_merge($fields, $extraFields);

        self::$HookManager->processEvent(
            $hook,
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Module' => &$Module
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            $key . 'update-form',
            $action,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card-body">';
        echo self::makeInput(
            '',
            'name_' . $Module->id,
            '',
            'hidden',
            '',
            self::$_modNames[$key]
        );
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</form>';
    }
    /**
     * Persists a global module/service settings tab.
     *
     * Toggles the module's global Setting value and its isDefault flag from
     * the posted checkboxes; $extra (if given) runs after both are set but
     * before either is saved, for modules with additional settings.
     *
     * @param string        $key   The module shortName (Setting name key).
     * @param string        $hook  The MODULE_*_POST event to fire.
     * @param callable|null $extra Extra persistence run before the saves.
     *
     * @return void
     */
    private function _saveModuleTab($key, $hook, $extra = null)
    {
        self::checkAuthAndCSRF();
        self::$HookManager->processEvent($hook);
        $Module = new Module(self::_moduleRow($key)->id);
        $Service = (new Setting())
            ->set('name', self::$_modNames[$key])
            ->load('name');
        if (isset($_POST['update'])) {
            $Service->set('value', (int)isset($_POST['isEnabled']));
            $Module->set('isDefault', (int)isset($_POST['isDefault']));
            if (is_callable($extra)) {
                $extra();
            }
            // A failed save is the server's fault, not the user's: 500 (#4640).
            if (!$Service->save()) {
                throw new ServerFault(_('Unable to update global setting'));
            }
            // The same for the module's row (#4640).
            if (!$Module->save()) {
                throw new ServerFault(_('Unable to update module default setting'));
            }
        }
    }
    /**
     * Presents the autologout page.
     *
     * @return void
     */
    public function serviceAutologout()
    {
        $labelClass = 'col-sm-3 col-form-label';

        list(
            $tme,
            $warn
        ) = self::getSetting(
            [
                'FOG_CLIENT_AUTOLOGOFF_MIN',
                'FOG_CLIENT_AUTOLOGOFF_WARN'
            ]
        );

        $this->_renderModuleTab(
            'autologout',
            'alo',
            'MODULE_AUTOLOGOUT_FIELDS',
            [
                self::makeLabel(
                    $labelClass,
                    'updatetme',
                    _('Auto Log Out Time')
                    . '<br/>('
                    . _('in minutes')
                    . ')<br/>('
                    . _('Active at 5 minutes or more')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'tme',
                    '5',
                    'number',
                    'updatetme',
                    $tme
                ),
                self::makeLabel(
                    $labelClass,
                    'updatewarn',
                    _('Warning Before Log Out')
                    . '<br/>('
                    . _('in seconds')
                    . ')<br/>('
                    . _('0 logs the user out with no warning')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'warn',
                    '60',
                    'number',
                    'updatewarn',
                    $warn,
                    false,
                    false,
                    -1,
                    -1,
                    // Below 5 minutes no one is logged out, so no one is
                    // warned.
                    self::fieldWhen(['updatetme' => ['min' => 5]])
                )
            ]
        );
    }
    /**
     * Updates the autologout elements.
     *
     * @return void
     */
    public function serviceAutologoutPost()
    {
        $this->_saveModuleTab(
            'autologout',
            'MODULE_AUTOLOGOUT_POST',
            function () {
                $tme = (int)filter_input(INPUT_POST, 'tme');
                if ($tme < 5) {
                    $tme = 0;
                }
                self::setSetting('FOG_CLIENT_AUTOLOGOFF_MIN', $tme);
                // Clamped rather than refused, and never negative. A warning
                // longer than the timeout is clamped again on the agent, to
                // half the timeout -- the point of doing it in both places
                // is that a policy which arrived wrong must not be able to
                // log a fleet off the moment anybody stops typing.
                $warn = (int)filter_input(INPUT_POST, 'warn');
                if ($warn < 0) {
                    $warn = 0;
                }
                self::setSetting('FOG_CLIENT_AUTOLOGOFF_WARN', $warn);
            }
        );
    }
    /**
     * Presents the client certificate module.
     *
     * @return void
     */
    public function serviceCertificates()
    {
        $this->_renderModuleTab(
            'certificates',
            'cc',
            'MODULE_CERTIFICATES_FIELDS'
        );
    }
    /**
     * Updates the client certificate module.
     *
     * @return void
     */
    public function serviceCertificatesPost()
    {
        $this->_saveModuleTab(
            'certificates',
            'MODULE_CERTIFICATES_POST'
        );
    }
    /**
     * Presents the software management page.
     *
     * @return void
     */
    public function serviceSoftware()
    {
        $labelClass = 'col-sm-3 col-form-label';

        list(
            $drift,
            $bootstrap,
            $nupkg
        ) = self::getSetting(
            [
                'FOG_SOFTWARE_DRIFT_INTERVAL',
                'FOG_SOFTWARE_CHOCO_BOOTSTRAP_URL',
                'FOG_SOFTWARE_CHOCO_NUPKG_URL'
            ]
        );

        $this->_renderModuleTab(
            'software',
            'sw',
            'MODULE_SOFTWARE_FIELDS',
            [
                self::makeLabel(
                    $labelClass,
                    'updatedrift',
                    _('Re-check Interval')
                    . '<br/>('
                    . _('in seconds')
                    . ')<br/>('
                    . _('0 checks only when the assigned set changes')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'drift',
                    '21600',
                    'number',
                    'updatedrift',
                    $drift
                ),
                self::makeLabel(
                    $labelClass,
                    'updatebootstrap',
                    _('Chocolatey Install Script')
                    . '<br/>('
                    . _('empty means never install Chocolatey')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'bootstrap',
                    'https://community.chocolatey.org/install.ps1',
                    'url',
                    'updatebootstrap',
                    $bootstrap
                ),
                self::makeLabel(
                    $labelClass,
                    'updatenupkg',
                    _('Chocolatey Package Source')
                    . '<br/>('
                    . _('optional; for an air-gapped or mirrored install')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'nupkg',
                    '',
                    'url',
                    'updatenupkg',
                    $nupkg
                )
            ]
        );
    }
    /**
     * Updates the software management elements.
     *
     * @return void
     */
    public function serviceSoftwarePost()
    {
        $this->_saveModuleTab(
            'software',
            'MODULE_SOFTWARE_POST',
            function () {
                // Clamped, not refused, and never negative: the agent reads
                // <= 0 as "only re-check when the assigned set changes", so
                // a negative number would silently mean the same thing as 0
                // while showing the admin something else.
                $drift = (int)filter_input(INPUT_POST, 'drift');
                if ($drift < 0) {
                    $drift = 0;
                }
                self::setSetting('FOG_SOFTWARE_DRIFT_INTERVAL', $drift);
                // Both URLs are trimmed on the way out in
                // Agent\SoftwareSet, so trim them on the way in too and an
                // admin who pastes a trailing space does not see the value
                // change under them.
                self::setSetting(
                    'FOG_SOFTWARE_CHOCO_BOOTSTRAP_URL',
                    trim((string)filter_input(INPUT_POST, 'bootstrap'))
                );
                self::setSetting(
                    'FOG_SOFTWARE_CHOCO_NUPKG_URL',
                    trim((string)filter_input(INPUT_POST, 'nupkg'))
                );
            }
        );
    }
    /**
     * Presents the snapin client page.
     *
     * @return void
     */
    public function serviceSnapinclient()
    {
        $this->_renderModuleTab(
            'snapinclient',
            'sc',
            'MODULE_SNAPINCLIENT_FIELDS'
        );
    }
    /**
     * Updates the snapinclient elements.
     *
     * @return void
     */
    public function serviceSnapinclientPost()
    {
        $this->_saveModuleTab(
            'snapinclient',
            'MODULE_SNAPINCLIENT_POST'
        );
    }
    /**
     * Presents the host register page.
     *
     * @return void
     */
    public function serviceHostregister()
    {
        $this->_renderModuleTab(
            'hostregister',
            'hr',
            'MODULE_HOSTREGISTER_FIELDS'
        );
    }
    /**
     * Updates the Host register elements.
     *
     * @return void
     */
    public function serviceHostregisterPost()
    {
        $this->_saveModuleTab(
            'hostregister',
            'MODULE_HOSTREGISTER_POST'
        );
    }
    /**
     * Presents the hostname changer page.
     *
     * @return void
     */
    public function serviceHostnamechanger()
    {
        $this->_renderModuleTab(
            'hostnamechanger',
            'hc',
            'MODULE_HOSTNAMECHANGER_FIELDS'
        );
    }
    /**
     * Updates the Host name changer elements.
     *
     * @return void
     */
    public function serviceHostnamechangerPost()
    {
        $this->_saveModuleTab(
            'hostnamechanger',
            'MODULE_HOSTNAMECHANGER_POST'
        );
    }
    /**
     * Presents the printer manager page.
     *
     * @return void
     */
    public function servicePrintermanager()
    {
        $this->_renderModuleTab(
            'printermanager',
            'pm',
            'MODULE_PRINTERMANAGER_FIELDS'
        );
    }
    /**
     * Updates the printer manager elements.
     *
     * @return void
     */
    public function servicePrintermanagerPost()
    {
        $this->_saveModuleTab(
            'printermanager',
            'MODULE_PRINTERMANAGER_POST'
        );
    }
    /**
     * Presents the task reboot page.
     *
     * @return void
     */
    public function serviceTaskreboot()
    {
        $this->_renderModuleTab(
            'taskreboot',
            'tr',
            'MODULE_TASKREBOOT_FIELDS'
        );
    }
    /**
     * Updates the task reboot elements.
     *
     * @return void
     */
    public function serviceTaskrebootPost()
    {
        $this->_saveModuleTab(
            'taskreboot',
            'MODULE_TASKREBOOT_POST'
        );
    }
    /**
     * Presents the user tracker page.
     *
     * @return void
     */
    public function serviceUsertracker()
    {
        $this->_renderModuleTab(
            'usertracker',
            'ut',
            'MODULE_USERTRACKER_FIELDS'
        );
    }
    /**
     * Updates the user tracker elements.
     *
     * @return void
     */
    public function serviceUsertrackerPost()
    {
        $this->_saveModuleTab(
            'usertracker',
            'MODULE_USERTRACKER_POST'
        );
    }
    /**
     * Presents the powermanagement page.
     *
     * @return void
     */
    public function servicePowermanagement()
    {
        $this->_renderModuleTab(
            'powermanagement',
            // Not 'pm': printer manager already has it, and an ID names a
            // field of one module only.
            'pwm',
            'MODULE_POWERMANAGEMENT_FIELDS'
        );
    }
    /**
     * Updates the power management elements.
     *
     * @return void
     */
    public function servicePowermanagementPost()
    {
        $this->_saveModuleTab(
            'powermanagement',
            'MODULE_POWERMANAGEMENT_POST'
        );
    }
    /**
     * Redirect index page updates.
     *
     * @return void
     */
    public function indexPost()
    {
        self::checkAuthAndCSRF();
        $this->editPost();
    }
    /**
     * Redirect list page updates
     *
     * @return void
     */
    public function listPost()
    {
        self::checkAuthAndCSRF();
        $this->editPost();
    }
    /**
     * Updates the contents as needed.
     *
     * @return void
     */
    public function editPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'SERVICE_EDIT_POST'
        );
        $serverFault = false;
        try {
            global $tab;
            switch ($tab) {
                case 'service-autologout':
                    $this->serviceAutologoutPost();
                    break;
                case 'service-certificates':
                    $this->serviceCertificatesPost();
                    break;
                case 'service-hostnamechanger':
                    $this->serviceHostnamechangerPost();
                    break;
                case 'service-hostregister':
                    $this->serviceHostregisterPost();
                    break;
                case 'service-powermanagement':
                    $this->servicePowermanagementPost();
                    break;
                case 'service-printermanager':
                    $this->servicePrintermanagerPost();
                    break;
                case 'service-snapinclient':
                    $this->serviceSnapinclientPost();
                    break;
                case 'service-software':
                    $this->serviceSoftwarePost();
                    break;
                case 'service-taskreboot':
                    $this->serviceTaskrebootPost();
                    break;
                case 'service-usertracker':
                    $this->serviceUsertrackerPost();
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'SERVICE_EDIT_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Module update success!'),
                    'title' => _('Module Update Success')
                ]
            );
        } catch (\Exception $e) {
            // A failed save is a 500; a refusal stays a 400 (#4640).
            $code = $e instanceof ServerFault
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'SERVICE_EDIT_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Module Update Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg
            ],
            $hook
        );
    }
}
