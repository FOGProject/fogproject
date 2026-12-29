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
     * Show the Secure Boot enrollment page.
     *
     * Displays the certificate fingerprint and links to the enrollment kit, so
     * a technician has something to check the key against before trusting it
     * on a machine. Nothing here is secret: the kit contains the public
     * certificate only, which is the thing you are meant to distribute.
     *
     * @return void
     */
    public function secureBoot()
    {
        $kitdir = FOG_WEB_DIR . DS . 'service/secureboot';
        $certfile = $kitdir . DS . 'MOK.der';
        $kiturl = rtrim(self::getSetting('FOG_WEB_ROOT'), '/')
            . '/service/secureboot';
        if (!file_exists($certfile)) {
            // The installer generates a signing key by default, so reaching
            // here means it was declined with --no-secure-boot or generation
            // failed -- not that the admin simply never passed the flags.
            // Pointing them at the installer log is what actually helps.
            echo $this->_box(
                _('Secure Boot'),
                '<p>' . sprintf(
                    '%s. %s <code>--no-secure-boot</code>, %s.',
                    _('Secure Boot kernel signing is not configured on this server'),
                    _('Unless it was declined with'),
                    _(
                        're-run the installer and check the installation log '
                        . 'for a key generation or signing failure'
                    )
                ) . '</p>',
                ['color' => 'info']
            );
            return;
        }
        // The SHA-256 of the DER bytes IS the certificate fingerprint, so no
        // openssl round trip is needed to show the value a technician will
        // compare against.
        //
        // Read through SecureBootState rather than computed here, so that the
        // string on this page and the string each host's enrollment record is
        // compared against are the same string by construction. They agreed
        // when both were written out longhand; "they agree today" is not the
        // same property as "they cannot disagree".
        $fingerprint = SecureBootState::serverFingerprint();
        // MokManager's own "View key" screen -- the only thing shown when
        // enrolling from the PXE menu, which never runs fog-enroll-mok.sh --
        // prints a SHA-1 fingerprint, not SHA-256. Show both so either
        // enrollment route has a value on this page to check against.
        $fingerprintSha1 = strtoupper(
            implode(':', str_split(hash_file('sha1', $certfile), 2))
        );
        $body = '<p>' . sprintf(
            '%s. %s.',
            _('FOS kernels on this server are signed for UEFI Secure Boot'),
            _(
                'Each client needs this certificate enrolled once, by someone '
                . 'physically at the machine'
            )
        ) . '</p>';
        $body .= '<p><strong>' . _('Certificate SHA-256') . '</strong></p>';
        $body .= '<pre>' . \Initiator::e($fingerprint) . '</pre>';
        $body .= '<p>' . _(
            'Check this value against what the enrollment tool shows before '
            . 'confirming, whether the certificate reached the client on a '
            . 'USB stick or over the network. That comparison is what stops '
            . 'the wrong key being trusted.'
        ) . '</p>';
        $body .= '<p><strong>' . _('Certificate SHA-1') . '</strong></p>';
        $body .= '<pre>' . \Initiator::e($fingerprintSha1) . '</pre>';
        $body .= '<p>' . _(
            'This is what MokManager\'s own View key screen shows after '
            . 'enrolling from the PXE menu -- that route never runs the '
            . 'script above, so check it against this value instead.'
        ) . '</p>';
        $body .= '<p><strong>' . _('Enrollment kit') . '</strong></p>';
        $body .= '<p>' . _(
            'For a live-USB enrollment, copy all three files onto a USB '
            . 'stick, boot the client from a stock Ubuntu or Debian live '
            . 'image with Secure Boot left ON, and run the launcher. No '
            . 'firmware changes are needed.'
        ) . '</p>';
        $body .= '<ul>';
        $kitfiles = ['MOK.der', 'fog-enroll-mok.sh', 'fog-enroll-mok.desktop'];
        foreach ($kitfiles as $file) {
            if (!file_exists($kitdir . DS . $file)) {
                continue;
            }
            $body .= sprintf(
                '<li><a href="%1$s/%2$s">%2$s</a></li>',
                \Initiator::e($kiturl),
                \Initiator::e($file)
            );
        }
        $body .= '</ul>';
        $body .= '<p>' . sprintf(
            '%s <a href="%s" target="_blank">%s</a>.',
            _(
                'Full step-by-step instructions for this and for enrolling '
                . 'straight from the PXE boot menu, with no USB stick, are '
                . 'in the Secure Boot guide:'
            ),
            \Initiator::e('https://docs.fogproject.org/en/latest/secure-boot-signing'),
            _('Secure Boot: signing FOS with your own key')
        ) . '</p>';
        echo $this->_box(_('Secure Boot'), $body, ['color' => 'info']);

        // Automatic enrollment card, placed above the manual steps because it is
        // the path that scales: it finishes on the client with nobody at the
        // keyboard. Its one precondition -- Setup Mode -- is a firmware setting
        // an admin has to know to look for, and stating it here is the only
        // place they will see it before scheduling the task against a fleet.
        $authvars = ['PK.auth', 'KEK.auth', 'db.auth'];
        $haveAuth = true;
        foreach ($authvars as $file) {
            if (!file_exists($kitdir . DS . $file)) {
                $haveAuth = false;
                break;
            }
        }
        if (!$haveAuth) {
            // Reports the CONDITION, not a cause. This used to assert that
            // efitools was missing, which is only one of three ways the blobs
            // can be absent -- and the least likely on a server that has the
            // package installed. A server with efitools present and PK/KEK on
            // disk still got told to install efitools (GH-1266). The page
            // cannot see which cause applied; the installer can, and now says
            // so on every run, so this points there instead of guessing.
            $auto = '<p>' . _(
                'This server has not published the automatic Secure Boot '
                . 'enrollment blobs (PK.auth, KEK.auth and db.auth), so '
                . 'automatic enrollment is unavailable. There are three '
                . 'reasons that happens:'
            ) . '</p>';
            $auto .= '<ul>';
            $auto .= '<li>' . _(
                'Secure Boot enrollment material is switched off for this '
                . 'install, or no signing key is configured -- so no platform '
                . 'keys were minted.'
            ) . '</li>';
            // One msgid with a placeholder rather than sentence fragments
            // glued together: a translator needs the whole sentence to word it.
            $auto .= '<li>' . sprintf(
                _(
                    'The %s package is not installed and could not be built '
                    . 'from source.'
                ),
                '<code>efitools</code>'
            ) . '</li>';
            $auto .= '<li>' . _(
                'Building the blobs failed.'
            ) . '</li>';
            $auto .= '</ul>';
            $auto .= '<p>' . _(
                'Re-run the installer and read what it prints under '
                . '"Publishing Secure Boot variable updates" -- it names '
                . 'which of the three applied here.'
            ) . '</p>';
            $auto .= '<p>' . _(
                'The manual enrollment steps below are unaffected.'
            ) . '</p>';
            echo $this->_box(
                _('Automatic enrollment (Setup/Custom Mode)'),
                $auto,
                ['color' => 'warning']
            );
        } else {
            $auto = '<p>' . sprintf(
                '%s. %s.',
                _(
                    'Clients in Setup Mode can be enrolled by scheduling the '
                    . '"Enroll Secure Boot" task -- no USB stick, no live image, '
                    . 'no MOK Manager screen and no password'
                ),
                _('The task finishes on the client with nobody at the keyboard')
            ) . '</p>';
            $auto .= '<p><strong>'
                . _('What Setup Mode means (firmware usually calls it "Custom")')
                . '</strong></p>';
            // Named both ways deliberately. "Setup Mode" is the UEFI spec's term
            // and the one the SetupMode variable uses, but Dell, HP, Lenovo and
            // AMI menus almost all label it "Custom" -- so an admin searching
            // their own firmware for "Setup Mode" does not find it.
            $auto .= '<p>' . _(
                'Setup Mode -- shown as "Custom" or "Custom mode" in most '
                . 'firmware menus -- is the state a machine is in when its '
                . 'platform key has been cleared, and it is the only state in '
                . 'which these databases can be written. Turning Secure Boot OFF '
                . 'is not the same thing and does not help: a machine with Secure '
                . 'Boot disabled still has a platform key, and still refuses the '
                . 'write. Look for "Custom mode", "Erase all Secure Boot '
                . 'settings" or "Clear Secure Boot keys" in the firmware.'
            ) . '</p>';
            $auto .= '<p>' . _(
                'That is one visit to the firmware screen per machine, once, '
                . 'and it can be the same visit that turns Secure Boot on '
                . 'afterward.'
            ) . '</p>';
            $auto .= '<p><strong>' . _('What gets enrolled') . '</strong></p>';
            $auto .= '<p>' . _(
                'This server becomes the platform owner, so Microsoft\'s '
                . 'published CA certificates are enrolled alongside FOG\'s own. '
                . 'That is not optional: Microsoft signs the shim in FOG\'s own '
                . 'Secure Boot PXE chain, so a database without it would stop '
                . 'this server from booting the very clients it enrolled, as '
                . 'well as breaking Windows.'
            ) . '</p>';
            $auto .= '<p>' . _(
                'Clients already enforcing Secure Boot cannot run this task -- '
                . 'they will not boot FOS in the first place. Use the manual '
                . 'steps below for those.'
            ) . '</p>';
            echo $this->_box(
                _('Automatic enrollment (Setup/Custom Mode)'),
                $auto,
                ['color' => 'success']
            );
        }

        // Second card: the actual procedure. The card above answers "is this
        // configured and what is the key", which is the reference half. Full
        // per-client steps for both enrollment routes live in the linked guide
        // now rather than being duplicated here -- this card is the summary
        // and the gotchas that matter regardless of which route is used.
        $steps = '<p>' . _(
            'Signing is already done on this server. The remaining work is '
            . 'per-client and has to be done by someone at the machine -- that '
            . 'is what makes enrollment a deliberate act rather than something '
            . 'a server can do to a client remotely.'
        ) . '</p>';
        $steps .= '<p>' . _(
            'Two routes are covered in the guide linked above: a live USB '
            . 'with the kit above, or PXE-booting the client and choosing '
            . 'Enroll Secure Boot Key, which now fetches MOK.der over the '
            . 'network on its own, with no USB stick needed.'
        ) . '</p>';
        $steps .= '<p>' . _(
            'Secure Boot does not need to be enabled on a client to enroll '
            . 'its key -- either route works the same way with it off, '
            . 'which lets you stage enrollment fleet-wide before ever '
            . 'turning it on.'
        ) . '</p>';
        $steps .= '<p>' . _(
            'The Enroll Secure Boot task type does all of this for you: '
            . 'schedule it against a host or a group from Task Scheduling '
            . 'and the client boots FOS, which stages the request itself -- '
            . 'or enrolls outright with nothing to confirm, if the machine is '
            . 'in Setup Mode. The Enroll Secure Boot Key menu item stays for '
            . 'answering a pending request by hand, or for enrolling from '
            . 'local media on a machine FOS cannot boot.'
        ) . '</p>';
        $steps .= '<p>' . _(
            'Whichever route is used, MokManager -- the blue enrollment '
            . 'screen -- has its own timeouts FOG cannot change: it gives '
            . 'up and boots normally if nothing is pressed within about 10 '
            . 'seconds of appearing, and reboots if left idle partway '
            . 'through for a few minutes. Be at the console before '
            . 'starting.'
        ) . '</p>';
        $steps .= '<p><strong>' . _('To PXE boot with Secure Boot on')
            . '</strong></p>';
        $steps .= '<p>' . sprintf(
            '%s <code>secureboot/snponly-shimx64.efi</code>. %s.',
            _('Point your DHCP boot filename at'),
            _(
                'That is the signed chain staged by the installer; the default '
                . 'boot file is unsigned and a Secure Boot client will refuse it. '
                . 'This applies to HTTP netboot and to HTTPS netboot with a '
                . 'publicly-issued certificate -- see below for a private CA'
            )
        ) . '</p>';
        // Two signed chains are staged, mirroring the snponly/ipxe choice
        // every non-Secure-Boot install already has. shim resolves its second
        // stage from its OWN filename, so switching chains is purely a DHCP
        // change -- there is nothing to rename server-side. Documented here
        // because a site whose firmware SNP is broken otherwise has no way to
        // know a fallback exists.
        $steps .= '<p>' . sprintf(
            '%s <code>secureboot/ipxe-shimx64.efi</code> %s.',
            _(
                'If that chain loads but the network never comes up, the '
                . 'firmware\'s own UEFI network stack is at fault. Point the '
                . 'boot filename at'
            ),
            _(
                'instead, which uses iPXE\'s built-in NIC drivers rather than '
                . 'the firmware\'s. Arm64 clients use the files under '
                . 'secureboot/arm64-efi/'
            )
        ) . '</p>';
        // This used to say Secure Boot PXE and HTTPS were mutually exclusive,
        // because downloadipxesecureboot() skipped the staging entirely on an
        // HTTPS install. It no longer does, and the claim was wrong even then:
        // upstream iPXE defines CROSSCERT unconditionally, so its signed
        // binaries validate a publicly-issued certificate with no rebuild and
        // no embedded CA. Only a private CA forces a choice, and the answer
        // there is to leave netboot on HTTP -- which has nothing to do with
        // whether a signed chain is available. See downloadipxesecureboot().
        //
        // Stated rather than detected: the web request's own scheme says nothing
        // about the install's $httpproto or its netboot protocol, so guessing
        // here would be worse than telling the admin what to check.
        //
        // The private-CA case used to be left implicit here, and the advice
        // above then pointed those sites at a chain that cannot fetch
        // boot.php: upstream's signed iPXE carries no TRUST=, so it fails
        // with ipxe.org/0216eb8f. The installer stopped handing it out in
        // that mode (_sbChainReachesBoot, GH-2064); this says the same.
        $steps .= '<p>' . _(
            'These binaries are staged on every install, HTTPS included. An '
            . 'HTTPS web interface has no bearing on netboot, which has its own '
            . 'protocol setting. HTTPS netboot only needs a rebuilt iPXE when '
            . 'the certificate comes from a private CA -- a publicly-issued one '
            . 'on an FQDN needs no rebuild and keeps the signed shim.'
        ) . '</p>';
        // The installer stages secureboot-local/ (Microsoft's shim in front of
        // this server's own signed loader) when the iPXE rebuild with the CA is
        // on and the loader was signed (#2441). Its shim is the file this page
        // keys on: the directory is made only after the loader is signed, and
        // it is removed when the rebuild is turned off, so the file's presence
        // says the chain is really there. Read from the TFTP root setting, as
        // the PXE Health page does. With no such file the text below is the
        // pre-#2441 guidance.
        $tftproot = rtrim(trim((string)self::getSetting('FOG_TFTP_ROOT_DIR')), '/');
        $localchain = '' !== $tftproot && is_file(
            $tftproot . '/secureboot-local/snponly-shimx64.efi'
        );
        if ($localchain) {
            // arm64 is staged only when the rebuild made its loader, so its
            // own shim is checked; otherwise arm64 keeps the TFTP-root loader,
            // as DHCP and PXE Health do.
            $arm64local = is_file(
                $tftproot . '/secureboot-local/arm64-efi/snponly-shimaa64.efi'
            );
            // One msgid, with the file names passed in as %s: the markup stays
            // out of the translation and the sentence is translated whole.
            $steps .= '<p>' . sprintf(
                _(
                    'With HTTPS netboot and a private CA, do not use the '
                    . 'secureboot/ chain: upstream\'s signed iPXE cannot trust '
                    . 'that CA and stops at the boot menu with "Permission '
                    . 'denied". This server stages its own chain for that '
                    . 'case. Point the boot filename at %1$s instead (arm64: '
                    . '%2$s). Microsoft\'s signed shim loads the iPXE that '
                    . 'carries your CA. A Secure Boot client needs this '
                    . 'server\'s MOK enrolled, or this server\'s certificate in '
                    . 'db when the machine is in Setup Mode.'
                ),
                '<code>secureboot-local/snponly-shimx64.efi</code>',
                $arm64local
                    ? '<code>secureboot-local/arm64-efi/snponly-shimaa64.efi</code>'
                    : '<code>arm64-efi/snponly.efi</code>'
            );
            // No arm64 shim staged: arm64 gets FOG's loader with no shim in
            // front of it, and firmware never reads MokList, so say so.
            if (!$arm64local) {
                $steps .= ' ' . _(
                    'arm64 has no shim here, so a Secure Boot arm64 client '
                    . 'needs this server\'s certificate in db; the MOK alone '
                    . 'is not enough.'
                );
            }
            // The ipxe-stem alternative is offered only when its shims are
            // staged in the same shape as the snponly ones above: each shim
            // is staged only beside its own loader, and a bare loader would
            // contradict the shim sentence. The rebuild makes both stems, so
            // this is the normal case.
            $ipxelocal = is_file($tftproot . '/secureboot-local/ipxe-shimx64.efi');
            $ipxearmlocal = is_file(
                $tftproot . '/secureboot-local/arm64-efi/ipxe-shimaa64.efi'
            );
            if ($ipxelocal && $ipxearmlocal === $arm64local) {
                $steps .= ' ' . sprintf(
                    _('If the network never comes up, use %1$s instead (arm64: %2$s).'),
                    '<code>secureboot-local/ipxe-shimx64.efi</code>',
                    $arm64local
                        ? '<code>secureboot-local/arm64-efi/ipxe-shimaa64.efi</code>'
                        : '<code>arm64-efi/ipxe.efi</code>'
                );
            }
            $steps .= '</p>';
        } else {
            $steps .= '<p>' . sprintf(
                _(
                    'With HTTPS netboot and a private CA, do not use the '
                    . 'secureboot/ chain: upstream\'s signed iPXE cannot trust '
                    . 'that CA and stops at the boot menu with "Permission '
                    . 'denied". Point the boot filename at %1$s in the TFTP '
                    . 'root instead (arm64: %2$s). The rebuilt iPXE carries '
                    . 'your CA and is signed with this server\'s key, so a '
                    . 'Secure Boot client needs this server\'s MOK enrolled '
                    . 'before it can netboot.'
                ),
                '<code>snponly.efi</code>',
                '<code>arm64-efi/snponly.efi</code>'
            ) . '</p>';
        }
        echo $this->_box(_('What to do next'), $steps);
    }
}
