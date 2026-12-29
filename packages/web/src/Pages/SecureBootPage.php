<?php
/**
 * Secure Boot.
 *
 * PHP version 7.4+
 *
 * @category SecureBootPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;
use FOG\Boot\SecureBootState;

/**
 * Secure Boot.
 *
 * Its own node rather than a tab on the About/FOG Configuration page, so it
 * can sit in the sidebar's Imaging section with the other boot pages.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `secureboot` onto `settings`, exactly what `about` maps to, so whoever
 * could read it before still can.
 *
 * @category SecureBootPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SecureBootPage extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'secureboot';
    /**
     * Initializes the Secure Boot page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Secure Boot');
        parent::__construct($this->name);
    }
    /**
     * The node's default entry point.
     *
     * secureBoot() stays public so ?node=secureboot&sub=secureBoot, the sub
     * name the page had under About, still works.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->secureBoot();
    }
    /**
     * Show the Secure Boot page.
     *
     * Two open cards, the state of this server and the steps for a computer,
     * then a card with the background in closed sections. Nothing here is
     * secret: the kit contains the public certificate only, which is the thing
     * you are meant to distribute.
     *
     * @return void
     */
    public function secureBoot()
    {
        $kitdir = FOG_WEB_DIR . DS . 'service/secureboot';
        if (!file_exists($kitdir . DS . 'MOK.der')) {
            // The installer generates a signing key by default, so reaching
            // here means it was declined with --no-secure-boot or generation
            // failed -- not that the admin simply never passed the flags.
            // Pointing them at the installer log is what actually helps.
            echo $this->_box(
                _('This server'),
                '<p>' . self::_strong(_('Not signed.')) . ' ' . self::_fill(
                    _('This server does not sign its FOS kernels for Secure Boot. Unless you chose %s, run the installer again. Then look in the installation log for a key generation error or a signing error.'),
                    self::_code('--no-secure-boot')
                ) . '</p>',
                ['color' => 'info']
            );
            return;
        }
        $haveAuth = true;
        foreach (['PK.auth', 'KEK.auth', 'db.auth'] as $file) {
            if (!file_exists($kitdir . DS . $file)) {
                $haveAuth = false;
                break;
            }
        }
        echo $this->_box(
            _('This server'),
            $this->_serverCard($kitdir, $haveAuth),
            ['color' => 'info']
        );
        echo $this->_box(
            _('Enroll a computer'),
            $this->_enrollCard($haveAuth)
        );
        echo $this->_box(
            _('More information'),
            $this->_moreCard($haveAuth)
        );
    }
    /**
     * Card 1: the state of this server, the fingerprints and the kit.
     *
     * @param string $kitdir   the folder of the enrollment kit
     * @param bool   $haveAuth whether the three .auth files are there
     *
     * @return string
     */
    private function _serverCard(string $kitdir, bool $haveAuth): string
    {
        $out = '<p>' . self::_badge('success', _('Signed')) . ' ' . self::_fill(
            _('This server signs its FOS kernels for UEFI Secure Boot. Each computer must trust the certificate of this server one time.')
        ) . '</p><p>';
        if ($haveAuth) {
            $out .= self::_badge('success', _('Ready')) . ' '
                . self::_fill(_('Automatic enrollment is ready.'));
        } else {
            $out .= self::_badge('warning', _('Not ready')) . ' '
                . self::_fill(_('Automatic enrollment is not ready. You can still enroll a computer by hand. See "Why automatic enrollment is not ready" below.'));
        }
        $out .= '</p>';
        // Read through SecureBootState rather than computed here, so that the
        // string on this page and the string each host's enrollment record is
        // compared against are the same string by construction.
        $out .= self::_copyField(
            'secureboot-sha256',
            _('Certificate fingerprint, SHA-256.'),
            _('The USB script shows this value.'),
            SecureBootState::serverFingerprint()
        );
        // MokManager's "View key" screen prints SHA-1, not SHA-256.
        $out .= self::_copyField(
            'secureboot-sha1',
            _('Certificate fingerprint, SHA-1.'),
            _('The blue MOK Manager screen shows this value under "View key".'),
            strtoupper(
                implode(':', str_split(hash_file('sha1', $kitdir . DS . 'MOK.der'), 2))
            )
        );
        $out .= self::_warning(
            _('Compare the fingerprint before you confirm a key on a computer.'),
            self::_fill(_('If it is not the same as here, do not confirm. This check stops you from trusting the wrong key, from a USB stick and from the network.'))
        );
        $kiturl = rtrim(self::getSetting('FOG_WEB_ROOT'), '/')
            . '/service/secureboot';
        $kitfiles = [
            'MOK.der' => _('%s (the certificate)'),
            'fog-enroll-mok.sh' => _('%s (the USB script)'),
            'fog-enroll-mok.desktop' => _('%s (starts the script)')
        ];
        $links = [];
        foreach ($kitfiles as $file => $text) {
            if (!file_exists($kitdir . DS . $file)) {
                continue;
            }
            $links[] = self::_fill(
                $text,
                '<a href="' . \Initiator::e($kiturl . '/' . $file) . '">'
                . self::_code($file) . '</a>'
            );
        }

        return $out . '<p>' . self::_strong(_('Downloads:')) . ' '
            . implode(', ', $links) . '</p>';
    }
    /**
     * Card 2: the steps for a computer.
     *
     * @param bool $haveAuth whether the three .auth files are there
     *
     * @return string
     */
    private function _enrollCard(bool $haveAuth): string
    {
        return '<p>' . self::_fill(
            _('A computer needs this one time. Choose the way by the state of its firmware.')
        ) . '</p>'
            . ($haveAuth ? $this->_setupModeWay() : '')
            . $this->_attendedWay()
            . self::_warning(
                _('Before you start a computer from the network with Secure Boot on, check the DHCP boot file.'),
                self::_fill(
                    _('It must be the shim, %1$s. The file %2$s is signed only by this server, so a computer that does not have this server\'s certificate in %3$s refuses it. When FOG runs your DHCP server, FOG sets the file. For arm64, and for HTTPS netboot with a private CA, see "DHCP boot files for Secure Boot" below.'),
                    self::_code('secureboot/snponly-shimx64.efi'),
                    self::_code('snponly.efi'),
                    self::_code('db')
                )
            )
            . '<p>' . self::_fill(
                _('All steps are in the guide: %s'),
                '<a href="https://docs.fogproject.org/en/latest/secure-boot-signing" target="_blank">'
                . \Initiator::e(_('Secure Boot: signing FOS with your own key')) . '</a>'
            ) . '</p>';
    }
    /**
     * The steps for a computer in Setup Mode.
     *
     * @return string
     */
    private function _setupModeWay(): string
    {
        // "Custom mode" beside "Setup Mode" deliberately: the second is the
        // UEFI spec's term, but Dell, HP, Lenovo and AMI menus almost all show
        // the first, so an admin who looks for "Setup Mode" does not find it.
        return self::_heading(_('The computer is in Setup Mode'))
            . '<p>' . self::_fill(
                _('Nobody has to confirm anything at the computer. You need no USB stick and no password, and no blue screen opens.')
            ) . '</p>'
            . self::_list('ol', [
                self::_fill(_('If the disk uses BitLocker, save the recovery key first. New Secure Boot keys can start BitLocker recovery.')),
                self::_fill(_('Open the firmware of the computer and put it in Setup Mode. Most firmware calls this "Custom mode". If the firmware can remove only the platform key (PK), for example with "Reset to Setup Mode", use that. "Erase all Secure Boot settings" or "Clear Secure Boot keys" also deletes the keys of the maker, and FOG cannot bring them back.')),
                self::_fill(_('Schedule the task "Enroll Secure Boot" for the host or the group.')),
                self::_fill(_('The computer starts FOS, enrolls the keys and finishes. Secure Boot can turn on at the next start. If it does not, turn it on in the firmware.'))
            ])
            . self::_warning(
                _('Secure Boot off is not Setup Mode.'),
                self::_fill(_('A computer with Secure Boot off still has its platform key and refuses the new keys. The task then only makes a request, and someone must confirm it at the computer.'))
            );
    }
    /**
     * The steps for a computer that is not in Setup Mode.
     *
     * @return string
     */
    private function _attendedWay(): string
    {
        // One phrase for each way, with the bold tags as placeholders: the bold
        // part is not a sentence that a translator can word alone.
        $starts = self::_list('ul', [
            self::_fill(
                _('%1$sSecure Boot is off:%2$s schedule the task "Enroll Secure Boot" for the host or the group. Write down the one-time password that the computer shows. Let the computer start from the network again.'),
                '<strong>',
                '</strong>'
            ),
            self::_fill(
                _('%1$sFrom the boot menu:%2$s open "Secure Boot Enrollment" and choose "Enroll Secure Boot Key (MOK attended setup)". It gets the certificate over the network.'),
                '<strong>',
                '</strong>'
            ),
            self::_fill(
                _('%1$sWith a USB stick:%2$s see "Enroll with a USB stick" below.'),
                '<strong>',
                '</strong>'
            )
        ]);

        return self::_heading(_('The computer is not in Setup Mode'))
            . '<p>' . self::_fill(
                _('Someone must be at the computer. Secure Boot can be on or off.')
            ) . '</p>'
            . self::_list('ol', [
                self::_fill(_('Set the DHCP boot file to the shim first (see below), also when Secure Boot is off. Without the shim, the blue screen does not open after the task.')),
                self::_fill(_('Start the enrollment in one of these ways:')) . $starts,
                self::_fill(
                    _('The blue MOK Manager screen opens. Press a key at once. Choose "Enroll MOK". After the boot menu, choose "Enroll key from disk" and %s.'),
                    self::_code('MOK.der')
                ),
                self::_fill(_('Open "View key" and compare the fingerprint with this page.')),
                self::_fill(_('Choose "Continue" and "Yes". Enter the one-time password if the screen asks for it. Restart.'))
            ])
            . self::_warning(
                _('Be at the computer before you start.'),
                self::_fill(_('The blue screen closes after about 10 seconds with no key, and the computer starts without the new key. The request is then gone, and you must make it again. The screen also restarts the computer after a few minutes with no input. FOG cannot change these times.'))
            )
            . self::_warning(
                _('Secure Boot is already on, and the computer does not trust this server?'),
                self::_fill(
                    _('The task cannot run there, because the computer does not start FOS. Use the boot menu or the USB stick. For HTTPS netboot with a private CA, only the USB stick works, and only when this server has the folder %s. See "HTTPS netboot with a certificate from a private CA" below.'),
                    self::_code('secureboot-local/')
                )
            );
    }
    /**
     * Card 3: the background, each part in a closed section.
     *
     * @param bool $haveAuth whether the three .auth files are there
     *
     * @return string
     */
    private function _moreCard(bool $haveAuth): string
    {
        // The installer stages secureboot-local/ (Microsoft's shim in front of
        // this server's own signed loader) when the iPXE rebuild with the CA is
        // on and the loader was signed (#2441). Its shim is the file this page
        // keys on: the directory is made only after the loader is signed, and
        // it is removed when the rebuild is turned off, so the file's presence
        // says the chain is really there. Read from the TFTP root setting, as
        // the PXE Health page does.
        $tftproot = rtrim(trim((string)self::getSetting('FOG_TFTP_ROOT_DIR')), '/');
        $staged = static function (string $file) use ($tftproot): bool {
            return '' !== $tftproot
                && is_file($tftproot . '/secureboot-local/' . $file);
        };
        $localchain = $staged('snponly-shimx64.efi');
        // arm64 is staged only when the rebuild made its loader, so its own
        // shim is checked; otherwise arm64 keeps the TFTP-root loader, as DHCP
        // and PXE Health do.
        $arm64local = $staged('arm64-efi/snponly-shimaa64.efi');
        // The ipxe-stem alternative is offered only when its shims are staged
        // in the same shape as the snponly ones: each shim is staged only
        // beside its own loader. The rebuild makes both stems, so this is the
        // normal case.
        $ipxelocal = $staged('ipxe-shimx64.efi');
        $ipxearmlocal = $staged('arm64-efi/ipxe-shimaa64.efi');
        $ipxepair = $ipxelocal && $ipxearmlocal === $arm64local;

        return ($haveAuth ? '' : $this->_whyNotReady())
            . $this->_usbSection()
            . $this->_setupModeSection()
            . $this->_attendedSection()
            . self::_section(
                _('DHCP boot files for Secure Boot'),
                $this->_bootFiles($localchain, $arm64local, $ipxepair)
            )
            . self::_section(
                _('HTTPS netboot with a certificate from a private CA'),
                $this->_privateCa($localchain, $arm64local)
            );
    }
    /**
     * Why the .auth files can be absent.
     *
     * Reports the CONDITION, not a cause (GH-1266). The page cannot see which
     * cause applied; the installer can, and says so on every run, so this
     * points there instead of guessing.
     *
     * @return string
     */
    private function _whyNotReady(): string
    {
        return self::_section(
            _('Why automatic enrollment is not ready'),
            '<p>' . self::_fill(
                _('The files %1$s, %2$s and %3$s are not on this server. There are three possible reasons:'),
                self::_code('PK.auth'),
                self::_code('KEK.auth'),
                self::_code('db.auth')
            ) . '</p>'
            . self::_list('ul', [
                self::_fill(_('The enrollment material is off for this installation, or there is no signing key. So the installer made no platform keys.')),
                self::_fill(
                    _('The package %s is not installed, and the installer could not build it from source.'),
                    self::_code('efitools')
                ),
                self::_fill(_('The installer could not build the files.'))
            ])
            . '<p>' . self::_fill(
                _('Run the installer again. Read what it prints under "Publishing Secure Boot variable updates". It names the reason.')
            ) . '</p>'
        );
    }
    /**
     * The steps with a USB stick.
     *
     * @return string
     */
    private function _usbSection(): string
    {
        return self::_section(
            _('Enroll with a USB stick'),
            self::_list('ol', [
                self::_fill(_('Put a normal Ubuntu or Debian live image on a USB stick. Copy all three files from "Downloads" to the same stick.')),
                self::_fill(_('Start the computer from the stick. Leave Secure Boot on. You do not have to change the firmware.')),
                self::_fill(
                    _('Run %s from the stick. Compare the fingerprint that it shows with the SHA-256 on this page. Choose a one-time password when the script asks.'),
                    self::_code('fog-enroll-mok.desktop')
                ),
                self::_fill(_('Restart, confirm the key on the blue screen, and enter that password. If the blue screen does not open, start from the same stick again, or from the network with the shim. A start of Windows does not open it.'))
            ])
        );
    }
    /**
     * What Setup Mode is, and which keys FOG enrolls.
     *
     * @return string
     */
    private function _setupModeSection(): string
    {
        return self::_section(
            _('What Setup Mode is, and which keys FOG enrolls'),
            '<p>' . self::_fill(
                _('A computer is in Setup Mode when its platform key is cleared. Most firmware shows this as "Custom" or "Custom mode". Only then can FOG write the Secure Boot keys.')
            ) . '</p><p>' . self::_fill(
                _('You open the firmware one time for each computer. On many computers you can turn Secure Boot on in the same visit. It takes effect after the enrollment.')
            ) . '</p><p>' . self::_fill(
                _('This server then becomes the owner of the platform. FOG enrolls the certificates of Microsoft together with its own. You cannot leave them out. Microsoft signs the shim, the first file that FOG starts with Secure Boot on. Without these certificates, neither FOG nor Windows can start on the computer with Secure Boot on.')
            ) . '</p>'
        );
    }
    /**
     * Why someone must be at the computer.
     *
     * @return string
     */
    private function _attendedSection(): string
    {
        return self::_section(
            _('Why someone must be at the computer'),
            '<p>' . self::_fill(
                _('The signing on this server is done. What is left is one step for each computer. Someone at the computer must confirm it, so a server cannot make a computer trust a key from a distance. Only a computer in Setup Mode needs no confirmation.')
            ) . '</p><p>' . self::_fill(
                _('Secure Boot can be off when you enroll the key. So you can enroll all computers first, and turn Secure Boot on later.')
            ) . '</p><p>' . self::_fill(
                _('Use "Enroll Secure Boot Key (MOK attended setup)" in the boot menu to answer a request that waits, or for a computer that cannot start FOS. It can also read the certificate from a USB stick.')
            ) . '</p>'
        );
    }
    /**
     * The DHCP boot files.
     *
     * Two signed chains are staged, mirroring the snponly/ipxe choice every
     * other install has. shim resolves its second stage from its OWN filename,
     * so switching chains is purely a DHCP change.
     *
     * @param bool $localchain whether secureboot-local/ is staged
     * @param bool $arm64local whether it has the arm64 shim
     * @param bool $ipxepair   whether it has the ipxe shims in the same shape
     *
     * @return string
     */
    private function _bootFiles(
        bool $localchain,
        bool $arm64local,
        bool $ipxepair
    ): string {
        $rows = [
            [
                self::_fill(_('HTTP netboot, or HTTPS netboot with a public certificate')),
                self::_code('secureboot/snponly-shimx64.efi'),
                self::_code('secureboot/arm64-efi/snponly-shimaa64.efi')
            ],
            [
                self::_fill(_('The same, when the boot file loads but the network does not start')),
                self::_code('secureboot/ipxe-shimx64.efi'),
                self::_code('secureboot/arm64-efi/ipxe-shimaa64.efi')
            ]
        ];
        $private = self::_fill(_('HTTPS netboot with a private CA'));
        if ($localchain) {
            $rows[] = [
                $private,
                self::_code('secureboot-local/snponly-shimx64.efi'),
                self::_code(
                    $arm64local
                    ? 'secureboot-local/arm64-efi/snponly-shimaa64.efi'
                    : 'arm64-efi/snponly.efi'
                )
            ];
            if ($ipxepair) {
                $rows[] = [
                    self::_fill(_('The same, when the network does not start')),
                    self::_code('secureboot-local/ipxe-shimx64.efi'),
                    self::_code(
                        $arm64local
                        ? 'secureboot-local/arm64-efi/ipxe-shimaa64.efi'
                        : 'arm64-efi/ipxe.efi'
                    )
                ];
            }
        } else {
            $dbonly = _('%1$s (only with the certificate of this server in %2$s)');
            $rows[] = [
                $private,
                self::_fill($dbonly, self::_code('snponly.efi'), self::_code('db')),
                self::_fill($dbonly, self::_code('arm64-efi/snponly.efi'), self::_code('db'))
            ];
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
        }

        return '<div class="table-responsive"><table class="table">'
            . '<thead><tr><th>' . \Initiator::e(_('When')) . '</th>'
            . '<th>x64</th><th>arm64</th></tr></thead>'
            . '<tbody>' . $body . '</tbody></table></div>'
            . '<p>' . self::_fill(
                _('The second file of each pair uses the network drivers of iPXE. The first one uses the network driver of the firmware.')
            ) . '</p><p>' . self::_fill(
                _('The installer puts these files on each server, also with an HTTPS web interface. The web interface and netboot have separate protocol settings. A public certificate on a full host name needs no other iPXE.')
            ) . '</p>';
    }
    /**
     * HTTPS netboot with a certificate from a private CA.
     *
     * Upstream's signed iPXE carries no TRUST=, so it fails with
     * ipxe.org/0216eb8f. A file with no shim in front of it needs the
     * certificate in db: the firmware never reads the MOK list.
     *
     * @param bool $localchain whether secureboot-local/ is staged
     * @param bool $arm64local whether it has the arm64 shim
     *
     * @return string
     */
    private function _privateCa(bool $localchain, bool $arm64local): string
    {
        $out = '<p>' . self::_fill(
            _('Do not use the files in %s. Their iPXE cannot trust a private CA. It stops at the boot menu with "Permission denied".'),
            self::_code('secureboot/')
        ) . '</p>';
        if (!$localchain) {
            return $out . '<p>' . self::_fill(
                _('This server has no files with a shim for this case. Run the installer with %1$s. It makes the folder %2$s, or it says why it cannot. Without that folder, only the files in the main TFTP folder can have your CA, and a computer with Secure Boot on starts them only when the certificate of this server is in %3$s. The MOK list is not enough.'),
                self::_code('--rebuild-ipxe-with-my-ca'),
                self::_code('secureboot-local/'),
                self::_code('db')
            ) . '</p>';
        }
        $out .= '<p>' . self::_fill(
            _('This server has its own files for this case. The shim of Microsoft starts the iPXE that has your CA. The computer needs the key of this server first. It is in the MOK list, or in %s when the computer was enrolled in Setup Mode.'),
            self::_code('db')
        ) . '</p>';
        if (!$arm64local) {
            $out .= '<p>' . self::_fill(
                _('There is no shim for arm64 here. An arm64 computer with Secure Boot on needs the certificate of this server in %s. The MOK list is not enough.'),
                self::_code('db')
            ) . '</p>';
        }

        return $out;
    }
    /**
     * A translated text, escaped, with markup in the place of each %s. With
     * no markup it is the escaped text, so a % in a translation is safe.
     *
     * @param string $text    the translated text
     * @param string ...$html the markup for each placeholder
     *
     * @return string
     */
    private static function _fill(string $text, string ...$html): string
    {
        $text = \Initiator::e($text);

        return $html ? vsprintf($text, $html) : $text;
    }
    /**
     * A file name or another value that a user types or reads.
     *
     * @param string $value the value
     *
     * @return string
     */
    private static function _code(string $value): string
    {
        return '<code>' . \Initiator::e($value) . '</code>';
    }
    /**
     * A translated text in bold.
     *
     * @param string $text the translated text
     *
     * @return string
     */
    private static function _strong(string $text): string
    {
        return '<strong>' . \Initiator::e($text) . '</strong>';
    }
    /**
     * The title of one way to enroll.
     *
     * @param string $text the translated title
     *
     * @return string
     */
    private static function _heading(string $text): string
    {
        return '<h5 class="mt-4">' . \Initiator::e($text) . '</h5>';
    }
    /**
     * A state badge.
     *
     * @param string $color success or warning
     * @param string $text  the translated state
     *
     * @return string
     */
    private static function _badge(string $color, string $text): string
    {
        return '<span class="badge text-bg-' . $color . '">'
            . \Initiator::e($text) . '</span>';
    }
    /**
     * A list.
     *
     * @param string   $tag   ol or ul
     * @param string[] $items the markup of each item
     *
     * @return string
     */
    private static function _list(string $tag, array $items): string
    {
        return '<' . $tag . '><li>' . implode('</li><li>', $items)
            . '</li></' . $tag . '>';
    }
    /**
     * A warning. It stays outside of the closed sections.
     *
     * @param string $lead the translated bold text
     * @param string $html the rest, as markup
     *
     * @return string
     */
    private static function _warning(string $lead, string $html): string
    {
        return '<div class="alert alert-warning">' . self::_strong($lead)
            . ' ' . $html . '</div>';
    }
    /**
     * A closed section. The native element, because a collapsed AdminLTE card
     * does not open after FOG's own navigation.
     *
     * @param string $title the translated title
     * @param string $html  the markup of the section
     *
     * @return string
     */
    private static function _section(string $title, string $html): string
    {
        return '<details class="mb-3"><summary>' . \Initiator::e($title)
            . '</summary><div class="mt-2">' . $html . '</div></details>';
    }
    /**
     * A read-only value with a Copy button (fog.secureboot.list.js).
     *
     * @param string $id    the ID of the field
     * @param string $label the translated label
     * @param string $help  the translated help text
     * @param string $value the value
     *
     * @return string
     */
    private static function _copyField(
        string $id,
        string $label,
        string $help,
        string $value
    ): string {
        return '<div class="mb-3">'
            . '<label class="form-label" for="' . $id . '">'
            . self::_strong($label) . '</label>'
            . '<div class="input-group">'
            . '<input type="text" class="form-control font-monospace" id="' . $id . '"'
            . ' readonly value="' . \Initiator::e($value) . '">'
            . '<button type="button" class="btn btn-outline-secondary secureboot-copy"'
            . ' data-field="' . $id . '"'
            . ' data-copied="' . \Initiator::e(_('Copied.')) . '"'
            . ' data-copy-failed="' . \Initiator::e(_('Could not copy. Select and copy the value manually.')) . '">'
            . \Initiator::e(_('Copy')) . '</button></div>'
            . '<div class="form-text">' . \Initiator::e($help) . '</div>'
            . '<div class="form-text" id="' . $id . '-status" role="status"></div>'
            . '</div>';
    }
}
