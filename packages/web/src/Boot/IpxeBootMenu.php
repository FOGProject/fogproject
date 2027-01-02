<?php
/**
 * iPXE boot menu for the FOG PXE system
 *
 * PHP version 7.4+
 *
 * @category IpxeBootMenu
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Agent\MachineIdentity;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\SmbiosIdentity;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Exception\MacTie;
use FOG\Items\Architecture;
use FOG\Items\BootPin;
use FOG\Items\HardwareModel;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Inventory;
use FOG\Items\Ipxe;
use FOG\Items\KeySequence;
use FOG\Items\MulticastSession;
use FOG\Items\MulticastSessionAssociation;
use FOG\Items\NodeAddress;
use FOG\Items\PXEMenuOptions;
use FOG\Items\PxeMenuPassword;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Items\WinpeMedia;
use FOG\Managers\HostManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Net\NetworkScopes;
use FOG\Net\NetworkServices;
use FOG\Net\SiteBootFiles;
use FOG\Net\TaskBootArm;
use FOG\Router\Route;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\ArchiveUnicast;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareCompliance;
use FOG\Util\HardwareCatalogJson;
use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;
use FOG\Util\PxeMenuOrder;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;
use FOG\Util\WinpeStore;
use FOG\Util\ImagingEngine;

/**
 * iPXE boot menu for the FOG PXE system
 *
 * Named for what it builds: an iPXE script, and nothing else. The generic
 * name it carried until 1.6.0-beta told readers otherwise for years.
 *
 * @category IpxeBootMenu
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class IpxeBootMenu extends BootMenuBase
{
    /**
     * The line a client sees when a menu it asked for is refused: a hidden
     * submenu, or an item a network rule hides (#2313). One constant, so the
     * two refusals cannot drift apart.
     */
    const MENU_REFUSED = 'echo That menu is not available.';
    /**
     * The re-chain after a refusal in a standalone script (the advanced-menu
     * gate), which has no _chainParams(). It carries the client-type values
     * the menu filters on, so the redrawn menu hides the same entries:
     * Secure Boot (platform) and WinPE on 32-bit UEFI (buildarch, #2969).
     * Single quotes: iPXE, not PHP, expands ${...}.
     */
    const MENU_RECHAIN = 'chain -ar ${boot-url}/service/ipxe/boot.php'
        . '?arch=${arch}&platform=${platform}&buildarch=${buildarch}';
    /**
     * The init string
     *
     * @var string
     */
    private $_initrd;
    private $_captureInit = '';
    private $_captureCompatible = null;
    private $_clientCaptureTask = 0;
    private const CAPTURE_ITEM = 'fog.captureimage';
    /**
     * The imgfetch line that loads the kernel from a site node (#2892 phase
     * 2), or '' when the kernel comes from this server. Kept apart from
     * _kernel so a plugin on IPXE_EDIT sees one `kernel ...` line.
     *
     * @var string
     */
    private $_kernelFetch = '';
    /**
     * The scope and node seams of the WinPE node pick, memoized per request.
     *
     * @var array|null
     */
    private $_winpeIo = null;
    /**
     * WinPE media id => the node pick (an array or null), once made.
     *
     * @var array
     */
    private $_winpePicks = [];
    /**
     * The two-command init fetch (the node first, this server as the
     * fallback), or '' when the init comes from this server. Kept apart from
     * _initrd, which stays the one `imgfetch <name>` line a plugin on
     * IPXE_EDIT has always seen. _initrdLine() emits it in the place of
     * _initrd only while _initrd is still that unchanged line.
     *
     * @var string
     */
    private $_initrdFetch = '';
    /**
     * The `imgfetch <name>` line _initrd had when it was built, to tell a
     * plugin's rewrite from the default.
     *
     * @var string
     */
    private $_initrdDefault = '';
    /**
     * The boot url string
     *
     * @var string
     */
    private $_booturl;
    /**
     * Whether a BOOT_ITEM_NEW_SETTINGS hook moved the web server (#2988).
     *
     * @var bool
     */
    private $_hookMovedWeb = false;
    /**
     * The mem disk string
     *
     * @var string
     */
    private $_memdisk;
    /**
     * The memtest string
     *
     * @var string
     */
    private $_memtest;
    /**
     * The web string
     *
     * @var string
     */
    private $_web;
    /**
     * The kernel line's web= address and bare pin, from FosTlsPin::kernelWeb()
     * (#2906). A WIM task's transport guard reads them (#3029).
     *
     * @var array [string web, string pin]
     */
    private $_kernelWeb = ['', ''];
    /**
     * The default choice
     *
     * @var string
     */
    private $_defaultChoice;
    /**
     * The boot exit type
     *
     * @var string
     */
    private $_bootexittype;
    /**
     * The log level string
     *
     * @var string
     */
    private $_loglevel;
    /**
     * The shutdown string
     *
     * @var string
     */
    private $_shutdown;
    /**
     * The path string
     *
     * @var string
     */
    private $_path;
    /**
     * The hidden menu storage
     *
     * @var bool
     */
    private $_hiddenmenu;
    /**
     * The timeout of the menu
     *
     * @var int
     */
    private $_timeout;
    /**
     * The key sequance storage
     *
     * @var string
     */
    private $_KS;
    /**
     * The selectable exit types
     *
     * @var array
     */
    private static $_exitTypes = [];
    /**
     * The resolved architecture profile, memoised by _arch()
     *
     * @var array|null
     */
    private static $_archProfile = null;
    /**
     * Lines to show the operator about how this boot was resolved
     *
     * @var array
     */
    private $_notices = [];
    /**
     * The name of the FOG account that signed in on this request, '' when
     * nobody did. The posted username does not say it: a directory plugin can
     * sign a person in to an account that has another name. The name of a task
     * creator is also an address for mail and a link to the account.
     *
     * @var string
     */
    private $_signedInName = '';
    /**
     * The menu items that have a password (#2254), read once per request.
     * Null until _protectedIDs() reads it.
     *
     * @var int[]|null
     */
    private $_protected = null;
    /**
     * True when the read of the passwords failed. Every item is then
     * treated as protected, so a database fault cannot put a protected
     * script in a menu in the clear.
     *
     * @var bool
     */
    private $_protectAll = false;
    /**
     * The protected item ids whose passwords the script being built posts
     * on to boot.php (#2254). Set by a handler gate that verified them, and
     * for the length of one _menuOpt() script. The chains that script
     * builds carry `param menupass<id> ${mp<id>}` for each, or the handler
     * on the other end would refuse the technician who typed the password.
     *
     * @var int[]
     */
    private $_carry = [];
    /**
     * The audit row of the boot PIN whose join or deploy runs now, with what
     * its text names: the PIN id, the MAC, the word for the scope ('join' for
     * a session PIN, 'deploy' for an image PIN) and the suffix. Null when no
     * PIN runs, and as soon as _endPinRow() has written the result.
     *
     * @var array|null
     */
    private $_pinRow = null;
    /**
     * Why falseTasking() last refused, for the audit row of a deploy by
     * hardware model (#3584).
     *
     * @var string
     */
    private $_refusedReason = '';
    /**
     * While true, falseTasking() refuses when BootToken::issue() gives no
     * token, and the creation rule gets no boot token, so it refuses a WIM
     * image (#3576). Only the deploy by hardware model sets it: it has no
     * login and no boot PIN (#3584).
     *
     * @var bool
     */
    private $_requireToken = false;
    /**
     * While true, the task of falseTasking() shuts the machine down after the
     * deploy. Only the deploy by hardware model sets it, from the flag of the
     * model (#3584). A multicast join takes the flag of its session.
     *
     * @var bool
     */
    private $_shutdownAfter = false;
    /**
     * While true, _filterMenus() keeps fog.deploymodel, so the request gate
     * of deployModel() does not judge the images (#3584).
     *
     * @var bool
     */
    private $_keepDeployModel = false;
    /**
     * Everything that varies with the booting machine's architecture.
     *
     * iPXE tells us what it is: default.ipxe posts "param arch ${arch}",
     * derived from ${buildarch} (with a cpuid promotion of a 32-bit build
     * running on a 64-bit CPU), and every chain this class emits carries it
     * forward. The value is therefore the architecture of the iPXE binary
     * DHCP handed the machine -- see the option-93 classes the installer
     * writes into dhcpd.conf -- not a guess.
     *
     * This used to be six separate stripos() tests of the arch parameter
     * scattered through the file, one beside each thing that varies, so
     * adding an architecture meant finding all of them and an architecture
     * FOG has no kernel for silently got the x86_64 one. One table instead:
     * every consumer looks its answer up here.
     *
     * 'warn' is set only when the client named an architecture FOG ships no
     * FOS kernel for. An ABSENT arch is not that -- plenty of internal
     * chains post no arch at all -- so it resolves to x86_64 silently, the
     * behavior that has always been in place.
     *
     * @return array the profile for this request
     */
    /**
     * Records the architecture this machine just reported.
     *
     * FOG has always been told this and never kept it, so nothing away from a
     * live boot -- a host edit page, a group kernel assignment, a deploy task
     * -- could know what kind of machine it was dealing with. That is the gap
     * _fileFitsArch() below has to paper over with a filename guess, and it is
     * why an x86 image could be sent to an ARM host with nothing able to
     * object. See schema step 369.
     *
     * Three things this deliberately does NOT do:
     *
     * 1. It does not trust the profile. _arch() falls back to x86_64 when no
     *    arch arrives at all, which is right for picking a kernel and wrong
     *    for recording a fact -- it would stamp x86_64 on every host booting
     *    an iPXE too old to send the parameter. Only a raw value that IS one
     *    of the three FOG builds for is stored.
     *
     * 2. It does not feed the boot decision. boot.php is unauthenticated by
     *    necessity, so this value is attacker-controlled; the kernel is still
     *    chosen from the live request every time. That is what keeps a
     *    poisoned value costing a wrong warning on a form rather than an
     *    unbootable machine.
     *
     * 3. It does not write unless the value changed. This runs on every PXE
     *    boot of every host, so the steady state is a comparison.
     *
     * @return void
     */
    private static function _recordHostArch()
    {
        if (!self::$Host instanceof Host || !self::$Host->isValid()) {
            return;
        }
        $raw = strtolower(trim((string)self::requestParam('arch', '')));
        // The whitelist is the point, not a formality: this is the only
        // guard between an unauthenticated request body and a stored value.
        if (!in_array($raw, ['i386', 'x86_64', 'arm64'], true)) {
            return;
        }
        // Resolve to a row rather than storing the string (schema step 372).
        // idFromName() deliberately never creates one: this is the only
        // caller that runs unauthenticated, and a row created here would be a
        // row created by anything that can reach boot.php. 0 means the seed
        // was deleted, and the right answer to that is to record nothing.
        $archID = Architecture::idFromName($raw);
        if ($archID < 1) {
            return;
        }
        if ($archID === (int)self::$Host->get('archID')) {
            return;
        }
        // A storage node writes nothing (#2988, ADR 0062): it sends the
        // checked name and the main server resolves the row.
        if (NodeWrites::route(
            ['op' => 'hostBoot', 'host' => (int)self::$Host->get('id'), 'arch' => $raw]
        )) {
            (new HostManager())->update(
                ['id' => self::$Host->get('id')],
                '',
                ['archID' => $archID]
            );
        }
        self::$Host->set('archID', $archID);
    }
    /**
     * Record what this machine just said about its own Secure Boot state.
     *
     * The same seam as _recordHostArch() and for the same reason: this is the
     * only moment FOG hears it. FOS could report it too -- and does, when the
     * enrollment task runs -- but FOS runs when someone schedules a task, which
     * for most hosts is never. iPXE runs on every PXE boot.
     *
     * The classification lives in SecureBootState so that the one place the
     * wire format is understood is also the one place that is tested. Read
     * with filter_input() rather than requestParam() because iPXE posts
     * these three and the read must stay POST only and raw: requestParam()
     * would also fall back to GET and would return the boot-trimmed value.
     * The difference between an absent param (null) and an empty one ('') is
     * load-bearing: an absent param means a default.ipxe written before this
     * shipped, and reads as "never reported"; an empty one is a real
     * observation from a machine with no EFI variables.
     *
     * Writes on EVERY boot, not only on change, which is the one place this
     * deliberately differs from _recordHostArch(). The timestamp is half the
     * value -- "this host was enforcing as of eight months ago" is a
     * different fact from "as of this morning", and an unchanged state that
     * never restamps cannot say which. A PXE boot is a rare event compared
     * with the client check-in that writes hostLastCheckin, so the cost is
     * one UPDATE per netboot.
     *
     * UNKNOWN writes NOTHING. A server that has not re-run the installer
     * since this shipped serves a default.ipxe that sends neither param, and
     * stamping a time onto an observation nobody made would turn "we have
     * never heard from this host" into "we heard nothing from it, recently".
     *
     * Advisory only. boot.php is unauthenticated by necessity, so everything
     * read here is attacker-controlled: it drives targeting, filtering and
     * display, and nothing else ever reads it as a security control. The
     * boot decision keeps reading the live request, exactly as step 369
     * requires for hostArch. See ADR 0029.
     *
     * @return void
     */
    private static function _recordSecureBootState()
    {
        if (!self::$Host instanceof Host || !self::$Host->isValid()) {
            return;
        }
        $state = SecureBootState::fromBootRequest(
            filter_input(INPUT_POST, 'platform'),
            filter_input(INPUT_POST, 'secureboot'),
            filter_input(INPUT_POST, 'setupmode')
        );
        if (SecureBootState::UNKNOWN === $state) {
            return;
        }
        $now = self::niceDate()->format('Y-m-d H:i:s');
        // A storage node writes nothing (#2988, ADR 0062): the main server
        // stamps the time itself.
        if (NodeWrites::route(
            ['op' => 'hostBoot', 'host' => (int)self::$Host->get('id'), 'sbstate' => $state]
        )) {
            (new HostManager())->update(
                ['id' => self::$Host->get('id')],
                '',
                ['sbstate' => $state, 'sbstatetime' => $now]
            );
        }
        self::$Host->set('sbstate', $state);
        self::$Host->set('sbstatetime', $now);
    }
    private static function _arch()
    {
        if (null !== self::$_archProfile) {
            return self::$_archProfile;
        }
        $x86 = [
            'id' => 'x86_64',
            'label' => '64-bit x86',
            'isArm' => false,
            'kernelKey' => 'FOG_TFTP_PXE_KERNEL',
            'initKey' => 'FOG_PXE_BOOT_IMAGE',
            'grubBinary' => 'grub.exe',
            'grubConfigFlag' => '--config-file',
            'refindBinary' => 'refind_x64.efi',
            'refindConf' => true,
            'mokManager' => 'secureboot/mmx64.efi',
            // Memtest86+ 6.0 and later is one file that a legacy BIOS boots
            // through the Linux boot protocol and UEFI boots as a PE, so
            // the same binary serves both firmwares (#321). '' means "the
            // FOG_MEMTEST_KERNEL setting", which names the 64-bit build.
            'memtest' => true,
            'memtestBinary' => '',
            'warn' => '',
        ];
        $profiles = [
            'x86_64' => $x86,
            'i386' => array_merge(
                $x86,
                [
                    'id' => 'i386',
                    'label' => '32-bit x86',
                    'kernelKey' => 'FOG_TFTP_PXE_KERNEL_32',
                    'initKey' => 'FOG_PXE_BOOT_IMAGE_32',
                    'refindBinary' => 'refind_ia32.efi',
                    // No signed 32-bit UEFI shim exists to chain to.
                    'mokManager' => '',
                    // The 32-bit build. Not a setting: nothing else about
                    // the i386 profile is configurable either.
                    'memtestBinary' => 'mt86plus_i586',
                ]
            ),
            'arm64' => array_merge(
                $x86,
                [
                    'id' => 'arm64',
                    'label' => '64-bit ARM',
                    'isArm' => true,
                    'kernelKey' => 'FOG_TFTP_PXE_KERNEL_ARM',
                    'initKey' => 'FOG_PXE_BOOT_IMAGE_ARM',
                    'grubBinary' => 'grub_aa64.exe',
                    // --configfile, not --config-file. Kept as it has always
                    // been emitted rather than "corrected" to match the x86
                    // spelling: which one grub_aa64.exe accepts is a property
                    // of that binary, and changing it here would be a silent
                    // behavior change on the one path that cannot be tested
                    // from an x86 machine.
                    'grubConfigFlag' => '--configfile',
                    'refindBinary' => 'refind_aa64.efi',
                    // The arm build chains rEFInd directly; there is no
                    // aarch64 refind.conf staged beside it to imgfetch.
                    'refindConf' => false,
                    // arm64's MokManager is mmaa64.efi, NOT mmx64.efi -- the
                    // binary is named for the architecture it runs on, and
                    // fog-ipxe stages it under that name. Chaining to
                    // arm64-efi/mmx64.efi is a file that has never existed.
                    'mokManager' => 'secureboot/arm64-efi/mmaa64.efi',
                    // Memtest86+ publishes no aarch64 build, so there is
                    // nothing to boot here.
                    'memtest' => false,
                    'memtestBinary' => '',
                ]
            ),
        ];
        $raw = strtolower(trim((string)self::requestParam('arch', '')));
        if ('' === $raw || 'x86_64' === $raw) {
            self::$_archProfile = $profiles['x86_64'];
            return self::$_archProfile;
        }
        if ('i386' === $raw) {
            self::$_archProfile = $profiles['i386'];
            return self::$_archProfile;
        }
        $profile = false !== stripos($raw, 'arm')
            ? $profiles['arm64']
            : $profiles['x86_64'];
        // Anything that is not one of the three FOG builds a kernel for.
        // arm32 lands here too: it matches on 'arm' and so is handed the
        // aarch64 files, which is the same thing that used to happen
        // silently -- the difference is that the operator is now told, on
        // screen, why the boot is about to fail.
        if (!in_array($raw, ['x86_64', 'i386', 'arm64'], true)) {
            $profile['warn'] = sprintf(
                'echo FOG ships no boot kernel for %s -- trying the %s one.',
                self::_echoSafe($raw),
                $profile['id']
            );
        }
        self::$_archProfile = $profile;

        return self::$_archProfile;
    }
    /**
     * Whether a kernel or init filename belongs to this machine's
     * architecture.
     *
     * A per-host or per-group kernel/init override is a bare filename with
     * no architecture in it, and `hosts` stores no architecture at all, so
     * nothing at edit time can warn an admin that the kernel they picked is
     * wrong for some of the machines it will reach. Setting a kernel on a
     * mixed group therefore handed an x86 bzImage to every ARM member,
     * silently, undoing the arch selection made moments earlier.
     *
     * Only the arm/non-arm split is policed. i386 code runs on x86_64, so a
     * deliberate 32-bit override is a legitimate choice and is left alone;
     * aarch64 and x86 are not the same instruction set in either direction,
     * so an override across that line can only ever fail to boot.
     *
     * The test is the `arm` filename prefix -- the convention every kernel
     * and init FOG ships follows (arm_Image, arm_init.cpio.gz). Note this is
     * now the ONLY name-based rule about these files:
     * FOGPage::kernelFileList() used to key off names too, and no longer
     * does -- it reads each file's own header magic. A custom-named arm64
     * kernel is therefore classified correctly for the dropdown and still
     * judged by its prefix here, so an arm kernel not called arm* is the one
     * case this cannot police.
     *
     * @param string $file the stored override
     *
     * @return bool
     */
    private static function _fileFitsArch($file)
    {
        $file = trim((string)$file);
        if ('' === $file) {
            return true;
        }

        return (0 === stripos(basename($file), 'arm')) === self::_arch()['isArm'];
    }
    /**
     * Applies a host's kernel/init override to the arch-selected default.
     *
     * @param string $field   'kernel' or 'init'
     * @param string $default what the architecture profile selected
     *
     * @return string the filename to boot
     */
    private function _hostOverride($field, $default)
    {
        $override = trim((string)self::$Host->get($field));
        if ('' === $override) {
            return $default;
        }
        if (self::_fileFitsArch($override)) {
            return $override;
        }
        // Say so on screen rather than just ignoring it: from the operator's
        // side an ignored override and an honored one look identical, and
        // the machine that is misconfigured is the one that needs telling.
        $this->_notices[] = sprintf(
            'echo Ignoring host %s %s -- this machine is %s. Using %s.',
            $field,
            self::_echoSafe($override),
            self::_arch()['label'],
            self::_echoSafe($default)
        );

        return $default;
    }
    /**
     * Builds the std class property and value items as appropriate
     *
     * $seen carries the iPXE variable names already emitted, so a caller
     * making more than one call in a row does not emit the same `set` twice.
     * It is needed because the host and the inventory are separate records
     * that share column names: `Route::getList('inventory')` joins the host
     * name in as `hostname` for the Inventory grid, and the host record
     * supplies the same variable from its own `name`. Both were emitted, and
     * an iPXE `set` is last-wins, so the value the menu actually used came
     * from whichever record was read second rather than from the host.
     * First occurrence wins here, and the host is read first, which is the
     * right precedence: the host record is the authority on its own name.
     *
     * @param object $object the record to build variables from
     * @param array  $seen   variable names already emitted, updated in place
     *
     * @return array
     */
    public static function generateIpxeItems($object, array &$seen = [])
    {
        $ignore_keys = [
            'description',
            'id',
            'hostID',
            'DT_RowId',
            'createdTime',
            'deleteDate',
            'sec_time',
            'deployed',
            'hostLink',
            'token',
            'tokenlock',
            'tokenlocktime',
            'ADUser',
            'ADPass',
            'ADOU',
            'ADDomain',
            'createdBy',
            // FOG's own record of what this machine reported, and of what was
            // enrolled on it. Not secret -- the machine is the source of the
            // first and can read the second off its own firmware -- but there
            // is nothing in the menu that consumes them, and echoing a
            // host's own report back at it is five `set` lines of noise in
            // every menu FOG serves. Excluded so the ledger stays one-way.
            'sbstate',
            'sbstatetime',
            'sbenrolled',
            'sbenrollcert',
            'sbenrollvia',
        ];
        // service/ipxe/boot.php is unauthenticated by necessity -- a booting
        // NIC has no credential to present -- so what leaves here is the only
        // control available. The hand-maintained list above had drifted from
        // the router's and was emitting pub_key (the host's symmetric AES-256
        // session key, not a public key), sec_tok, productKey and
        // ADPassLegacy to anyone who POSTed a known mac. Source the secret
        // names from the router's own tiers so the two lists cannot drift
        // again when a new secret field is added.
        // Reported by Aisle Research (086 / 4.28.2).
        // Both tiers: the 'always' tier holds the secrets no client may
        // read back at all, which this endpoint least of all -- it is the
        // unauthenticated one. Iterating only the first tier would let a
        // field silently leave this blocklist the moment it was promoted to
        // the stricter tier, which is the exact drift this loop exists to
        // prevent.
        // Via sensitiveFieldMap() rather than the raw properties, so a
        // secret a plugin declares through API_SENSITIVE_FIELDS is blocked
        // here too. Reading the properties direct would silently exempt
        // every plugin-declared field from the one unauthenticated endpoint.
        foreach (Route::sensitiveFieldMap() as $tier) {
            foreach ($tier as $fields) {
                $ignore_keys = array_merge($ignore_keys, $fields);
            }
        }
        $output = [];
        foreach ($object as $property => $value) {
            /**
             * Absent, not merely falsy. '0' is falsy in PHP and meaningful
             * in iPXE, and skipping it meant a host with enforce=0 emitted
             * no `set enforce` at all -- indistinguishable from a host where
             * the field does not apply. Conditional menus in iPXE are built
             * on isset/iseq, so a flag that cannot be read as false is a
             * flag that cannot be branched on, which is half of what GH-572
             * asked for.
             */
            if (in_array($property, $ignore_keys)
                || is_object($value)
                || null === $value
                || '' === $value
                || [] === $value
            ) {
                continue;
            }
            if (is_array($value)) {
                $count = 0;
                foreach ($value as $item) {
                    // ?expand reaches this endpoint too, and an expanded
                    // relation is an array of objects. Interpolating one is a
                    // fatal ("could not be converted to string"), which turned
                    // ?expand=all into an unauthenticated 500.
                    if (!is_scalar($item)) {
                        continue;
                    }
                    $safe = self::_setSafe($item);
                    if ('' === $safe) {
                        continue;
                    }
                    // $count advances only on an emission, so the indices
                    // stay contiguous for a consumer walking macs0..macsN.
                    $name = "{$property}{$count}";
                    if (isset($seen[$name])) {
                        continue;
                    }
                    $seen[$name] = true;
                    $output[] = "set {$name} {$safe}";
                    $count++;
                }
            } else {
                if ($property == 'name') {
                    $property = 'host' . $property;
                }
                $safe = self::_setSafe($value);
                if ('' === $safe) {
                    continue;
                }
                if (isset($seen[$property])) {
                    continue;
                }
                $seen[$property] = true;
                $output[] = "set {$property} {$safe}";
            }
        }

        return $output;
    }
    /**
     * Makes a value safe to interpolate into an iPXE `set` line.
     *
     * The same threat as _echoSafe() below, over a different character set.
     * An iPXE script is newline-delimited commands with `&&`, `||` and a
     * `;` that is a word of its own as in-line separators, and
     * Initiator::sanitizeOutput() collapses a RUN of whitespace to its first
     * character rather than removing newlines -- so a newline, or a bare
     * `&&`, inside a value ends the `set` and begins a new command that iPXE
     * then runs.
     *
     * Which is reachable: boot.php is unauthenticated by necessity, and
     * service/inventory.php authenticates by MAC alone, so the values these
     * lines carry are not all under an admin's control. Unsanitized, a
     * stored separator ended the `set` and left whatever followed it running
     * as its own command -- emitted above the menu, so before the operator
     * sees anything.
     *
     * `$`, `{` and `}` go for a lesser reason: iPXE expands ${...} at use, so
     * a stored value could otherwise read back another variable in the menu.
     *
     * A whitelist is not usable here the way it is for _echoSafe(). Those
     * values are architecture names and filenames; these are SMBIOS strings,
     * image names, memory sizes and dates, which legitimately carry spaces,
     * slashes, commas and colons. So what is removed is exactly iPXE's own
     * syntax, and the value is length-capped so one long field cannot push
     * the rest of the menu off screen.
     *
     * `echo` lines that print an error message use it too, for the same
     * reason: a message carries colons and translated letters, so only
     * iPXE's own syntax is removed.
     *
     * @param mixed $value the value to render
     *
     * @return string
     */
    private static function _setSafe($value)
    {
        /**
         * Before the cast, not after: (string)false is '' and would be
         * dropped by the caller's empty check, silently reintroducing the
         * very omission the falsy guard above was widened to fix.
         */
        if (is_bool($value)) {
            $value = (int)$value;
        }
        $value = preg_replace(
            '/[\x00-\x1F\x7F&|${}]/',
            '',
            (string)$value
        );
        // After the removal and the cut, because both can uncover one. A
        // `;` that ends a word is plain text to iPXE, and messages have it. A
        // backslash after it can go at the end, so it does not count.
        $value = preg_replace('/(?<![^ ]);\\\\*(?![^ ])/', '', substr($value, 0, 255));

        // A trailing backslash continues an iPXE line onto the next one, so
        // it would swallow the command after this line. Trim it after the
        // cut, which can itself land on one. The space goes too: the output
        // filter drops a space at the end of a line.
        return rtrim(trim($value), ' \\');
    }
    /**
     * Initializes the boot menu class
     *
     * @param MacTie|null $tie the tie that the lookup of the MAC addresses
     *                         ended in, with no host in self::$Host
     *
     * @return void
     */
    public function __construct(?MacTie $tie = null)
    {
        parent::__construct();
        // Before every other rule, so what follows sees one host or none.
        $asked = null !== $tie;
        if ($asked) {
            $hostID = HostManager::settleMacTie($tie, self::_requestedIdentity(), 'boot');
            if (0 !== $hostID) {
                // Null is a new computer: no host, as for an unknown MAC.
                self::$Host = new Host((int)$hostID);
                $tie = null;
            }
        }
        // Before anything else uses it: the machine has just told us
        // what it is, and this is the only moment FOG ever hears it.
        // Identity first -- the two records below write onto the host.
        // A temporary firmware host with live or unresolved work keeps its
        // MAC. When it has no such work, the firmware may name a registered
        // computer that uses the same adapter. Nothing is recorded on a
        // temporary host.
        if (null === $tie
            && null === self::_maintenanceMode()
            && !(self::$Host->isMaintenanceOnly() && self::$Host->hasMaintenanceWork())
        ) {
            // A tie has already asked the hardware, by its own rules.
            if (!$asked) {
                self::_applySmbiosIdentity();
            }
            if (!self::$Host->isMaintenanceOnly()) {
                self::_recordHostArch();
                self::_recordSecureBootState();
            }
        }
        $arch = self::_arch();
        /**
         * GH: the arch-specific grub binary used to be swapped in AFTER the
         * $grub array below had already been sprintf()'d from the x86 one,
         * so the aarch64 branch was dead code and an ARM client choosing any
         * grub exit type was handed grub.exe. Resolving the architecture
         * first is what makes that branch actually reach the exit types.
         */
        $grubChain = sprintf(
            'chain -ar ${boot-url}/service/ipxe/%s %s="%%s"',
            $arch['grubBinary'],
            $arch['grubConfigFlag']
        );

        /** Booting to hard disk via sanboot
         * The default for both FOG_BOOT_EXIT_TYPE and FOG_EFI_BOOT_EXIT_TYPE, and
         * the fallback below when neither names a type this class knows. UEFI used
         * to default to refind_efi instead, because iPXE's sanboot could not then
         * boot the next UEFI boot entry and leaving FOG meant chainloading rEFInd
         * over HTTP to do it. It can now, so the third-party boot manager buys
         * nothing -- see the migration labeled 337 in commons/schema.php.
         * reset console to detected display resolution first to avoid graphical anamolies
         * --drive 0 will boot the first drive found with an efi boot file at the default file path of \EFI\Boot\bootx64.efi (side note, removable install media is found before local disks)
         * could add additional linux detections per distro like `sanboot --drive 0 --no-describe --extra \EFI\rocky` and EFI\centos and EFI\debian etc. but need an || entry for every distro.
         * If the --drive 0 option fails to find a boot option it then just tries the first 3 found local drives sequentially, after that it will fail if it hasn't booted.
         * See also https://ipxe.org/cmd/console and https://ipxe.org/cmd/sanboot
         *
         * `--drive 0` is a UEFI-only idea. Under BIOS, iPXE passes the number
         * straight to int13, where 0x00 is the first FLOPPY and hard disks
         * start at 0x80 -- so a legacy client spends its first exit attempt
         * trying to boot a floppy that is not there:
         *
         *   Booting from SAN device 0x00
         *   Boot from SAN device 0x00 failed: Input/output error
         *   Booting from SAN device 0x80
         *
         * That is a regression, not a design: the string was
         * `--drive 0x80 || 0x81 || 0x82` until 558368119 (2024-07) prepended
         * the EFI probe for every platform. The `|| 0x80` behind it means the
         * machine usually still boots, which is why it went unnoticed -- but
         * the failed int13 attempt is not free on every firmware, and the
         * error it prints sends people hunting a disk fault that is not there.
         *
         * Gate on platform, not arch, and only where the platform is
         * positively known NOT to be EFI -- ${platform} is absent from some
         * older chain URLs, and EFI is the safe assumption when it is missing
         * (an EFI client handed the BIOS string loses the \EFI\Boot probe;
         * a BIOS client handed the EFI string is what this fixes).
        */

        $sanbootDrives = 'sanboot --no-describe --drive 0x80 || sanboot --no-describe --drive 0x81 || sanboot --no-describe --drive 0x82';
        $sanboot = 'console && sanboot --drive 0 --no-describe || ' . $sanbootDrives;
        if (self::hasRequestParam('platform') && self::requestParam('platform') != 'efi') {
            $sanboot = 'console && ' . $sanbootDrives;
        }
        $grub = [
            'basic' => sprintf(
                $grubChain,
                'rootnoverify (hd0);chainloader +1'
            ),
            '1cd' => sprintf(
                $grubChain,
                'cdrom --init;map --hook;root (cd0);chainloader (cd0)"'
            ),
            '1fw' => sprintf(
                $grubChain,
                'find --set-root /BOOTMGR;chainloader /BOOTMGR"'
            )
        ];
        /**
         * The generic refind.efi is preferred over the arch-suffixed build
         * when one is staged, but only where the arch-suffixed name would
         * have been refind_x64.efi -- the unsuffixed binary is an x86_64
         * one, so substituting it for the ia32 or aa64 build would hand the
         * machine a loader it cannot execute.
         */
        $refindfile = $arch['refindBinary'];
        if ('refind_x64.efi' === $refindfile
            && file_exists(FOG_WEB_DIR . '/service/ipxe/refind.efi')
        ) {
            $refindfile = 'refind.efi';
        }
        $refind = sprintf(
            'chain -ar ${boot-url}/service/ipxe/%s',
            $refindfile
        );
        if ($arch['refindConf']) {
            $refind = sprintf(
                'imgfetch ${boot-url}/service/ipxe/refind.conf%s%s',
                "\n",
                $refind
            );
        }
        if ($arch['warn']) {
            $this->_notices[] = $arch['warn'];
        }
        self::$_exitTypes = [
            'sanboot' => $sanboot,
            'grub' => $grub['basic'],
            'grub_first_hdd' => $grub['basic'],
            'grub_first_cdrom' => $grub['1cd'],
            'grub_first_found_windows' => $grub['1fw'],
            'refind_efi' => $refind,
            'exit' => 'exit 0',
        ];
        list(
            $webserver,
            $curroot
        ) = self::getSetting(['FOG_WEB_HOST','FOG_WEB_ROOT']);
        /**
         * GH-529: FOG_WEB_ROOT was read and then immediately overwritten with a
         * literal '/fog/', so every boot URL handed to iPXE ignored the setting
         * -- this is why a custom webroot broke PXE booting (GH-502).
         *
         * Normalize instead of trusting the stored form: the value has been
         * written by the installer, by hand in FOG Settings, and by older
         * versions, so it turns up with and without either slash. $curroot is
         * the path form ('/fog/') used to build absolute URLs; $bootroot is the
         * bare form ('fog') because the iPXE template already supplies the
         * separator in '${fog-ip}/${fog-webroot}'.
         *
         * basename() used to produce that bare form, which also meant a nested
         * webroot such as '/apps/fog/' silently collapsed to 'fog'. trim keeps
         * every segment.
         */
        $bootroot = trim((string)$curroot, '/');
        $curroot = '/' . ($bootroot === '' ? '' : $bootroot . '/');
        /**
         * BOOT_ITEM_NEW_SETTINGS passes 'webroot' by reference, but no
         * $webroot was ever assigned, so PHP created it at the call and
         * every plugin reading it saw NULL. Bind it to the bare form that
         * accompanies 'webserver' in the same payload -- the value
         * 'set fog-webroot' emits -- so the argument means what its name
         * says.
         */
        $webroot = $bootroot;
        // An IPv6 literal is bracketed where it is the host part of a URL.
        // service/winpe/config.php builds the same address (#3029).
        $this->_web = WinpeConfig::webUrl(
            (string)self::$httpproto,
            $webserver,
            $curroot
        );
        /**
         * setmacto is the MAC FOS forces onto whichever interface it manages
         * to reach us on, so it has to be the MAC iPXE actually booted with.
         * ${net0/mac} was wrong on any machine whose first enumerated NIC has
         * no link: iPXE gets its lease over the NIC that does, FOS then
         * rewrites that NIC to the unplugged one's MAC and the re-DHCP fails.
         * ${netX} is iPXE's alias for the last opened network device, so it
         * follows the interface that got us here and still resolves to net0
         * on a single-NIC machine.
         */
        $Send['booturl'] = [
            '#!ipxe',
            // Bracketed: the template below builds '://${fog-ip}/'.
            'set fog-ip ' . self::urlHost($webserver),
            sprintf('set fog-webroot %s', $bootroot),
            'set boot-url '
            . self::$httpproto
            . '://${fog-ip}/${fog-webroot}',
            'set setmacto ${netX/mac}',
        ];
        if (self::$Host->isValid()) {
            // The machine behind the MAC of a temporary firmware host may be
            // a registered one, so its identity is not stored there either.
            if (!self::$Host->isMaintenanceOnly()) {
                self::_recordBootIdentifiers();
            }
            // getItem(), not indiv(): a miss answers null rather than
            // reaching breakHead()'s exit, which on a boot request means the
            // machine gets a truncated iPXE script instead of a menu.
            $host = Route::getItem('host', self::$Host->get('id'));
            // Shared across both calls, host first. The inventory list joins
            // the host name in as `hostname` for the Inventory grid, so both
            // records offer that variable and an iPXE `set` is last-wins --
            // the menu was reading the inventory's copy, not the host's.
            $seen = [];
            if ($host) {
                $host_items = self::generateIpxeItems($host, $seen);
                foreach ($host_items as $item) {
                    $Send['hostinfo'][] = $item;
                }
            }
            $inventory = Route::getList(
                'inventory',
                ['hostID' => self::$Host->get('id')]
            );
            if (!empty($inventory)) {
                $inventory_items = self::generateIpxeItems($inventory[0], $seen);
                foreach ($inventory_items as $item) {
                    $Send['inventoryinfo'][] = $item;
                }
            }
        }
        $host_field_test = 'biosexit';
        $global_field_test = 'FOG_BOOT_EXIT_TYPE';
        if (self::hasRequestParam('platform') && self::requestParam('platform') == 'efi') {
            $host_field_test = 'efiexit';
            $global_field_test = 'FOG_EFI_BOOT_EXIT_TYPE';
        }
        $StorageNodeID = self::minId(Route::getIds('storagenode', ['isEnabled' => 1, 'isMaster' => 1]));
        $StorageNode = new StorageNode($StorageNodeID);
        $serviceNames = [
            'FOG_EFI_BOOT_EXIT_TYPE',
            'FOG_KERNEL_ARGS',
            'FOG_KERNEL_DEBUG',
            'FOG_KERNEL_LOGLEVEL',
            'FOG_KERNEL_RAMDISK_SIZE',
            'FOG_KEYMAP',
            'FOG_KEY_SEQUENCE',
            'FOG_MEMTEST_KERNEL',
            'FOG_PXE_HIDDENMENU_TIMEOUT',
            'FOG_PXE_MENU_HIDDEN',
            'FOG_PXE_MENU_TIMEOUT',
            // Named by the architecture profile rather than fetching all
            // six and choosing afterward, so there is exactly one place
            // that decides which kernel an architecture boots.
            $arch['kernelKey'],
            $arch['initKey'],
        ];
        list(
            $exit,
            $kernelArgs,
            $kernelDebug,
            $kernelLogLevel,
            $kernelRamDisk,
            $keymap,
            $keySequence,
            $memtest,
            $hiddenTimeout,
            $hiddenmenu,
            $menuTimeout,
            $bzImage,
            $imagefile
        ) = self::getSetting($serviceNames);
        $memdisk = 'memdisk';
        // Before HOST_EDIT_SETTINGS, so a plugin that repoints $memtest at
        // its own node (Location does) repoints the right file.
        if ('' !== $arch['memtestBinary']) {
            $memtest = $arch['memtestBinary'];
        }
        $loglevel = $kernelLogLevel;
        $ramsize = $kernelRamDisk;
        $timeout = (
            $hiddenmenu > 0 && empty(self::requestParam('menuAccess')) ?
            $hiddenTimeout :
            $menuTimeout
        ) * 1000;
        $keySequence = (
            $hiddenmenu > 0 && empty(self::requestParam('menuAccess')) ?
            $keySequence :
            ''
        );
        /**
         * A host (or the group that wrote to it) can name its own kernel and
         * init, and that override deliberately wins over the arch default --
         * but only where it CAN win. See _fileFitsArch(): an x86 filename on
         * an ARM client, or the reverse, is an override that cannot boot, and
         * taking it silently discarded the correct arch-selected kernel that
         * had just been chosen.
         *
         * Say so on screen rather than just ignoring it: from the operator's
         * side an ignored override and an honored one look identical, and
         * the machine that is misconfigured is the one that needs telling.
         */
        $bzImage = $this->_hostOverride('kernel', $bzImage);
        $imagefile = $this->_hostOverride('init', $imagefile);
        $StorageGroup = $StorageNode->getStorageGroup();
        $exit = trim(
            (
                self::$Host->get($host_field_test) ?:
                self::getSetting($global_field_test)
            )
        );
        if (!$exit || !in_array($exit, array_keys(self::$_exitTypes))) {
            $exit = 'sanboot';
        }
        $initrd = $imagefile;
        $hookInitrd = $initrd;
        // What the hook starts from. A plugin that changes any of these has
        // chosen where the boot files come from (the Location plugin points
        // them at its own node), and the scope rule below leaves it alone.
        $beforeHook = [$bzImage, $imagefile, $initrd, $webserver];
        if (self::$Host->isValid()) {
            self::$HookManager->processEvent(
                'BOOT_ITEM_NEW_SETTINGS',
                [
                    'Host' => &self::$Host,
                    'StorageGroup' => &$StorageGroup,
                    'StorageNode' => &$StorageNode,
                    'webserver' => &$webserver,
                    'webroot' => &$webroot,
                    'memtest' => &$memtest,
                    'memdisk' => &$memdisk,
                    'bzImage' => &$bzImage,
                    'imagefile' => &$imagefile,
                    'initrd' => &$initrd,
                    'loglevel' => &$loglevel,
                    'ramsize' => &$ramsize,
                    'keymap' => &$keymap,
                    'timeout' => &$timeout,
                    'keySequence' => &$keySequence,
                ]
            );
        }
        /**
         * 'initrd' and 'imagefile' are both passed to the hook by
         * reference, and this used to reassign $initrd = $imagefile
         * unconditionally -- so a plugin that set 'initrd' had its value
         * discarded on the very next line, while one that set 'imagefile'
         * was honored. Nothing said which of the two to write to, and
         * the one named after the thing being chosen was the dead one.
         *
         * Follow 'imagefile' only when the hook left 'initrd' alone, so
         * the working argument keeps working and the documented one
         * starts to. With no plugin listening both are equal here and
         * this is a no-op, which is what the golden file pins.
         */
        if ($initrd === $hookInitrd) {
            $initrd = $imagefile;
        }
        /**
         * Boot files from a site node (#2892 phase 2). A scope with its
         * Boot files switch on sends the FOS kernel and init to a node the
         * master has proved holds the same bytes. Only bare file names
         * qualify: a host override or a plugin that wrote a URL chose its
         * own source. Any miss leaves the relative names, which iPXE
         * resolves against this server, exactly as before.
         */
        $siteBoot = null;
        if ([$bzImage, $imagefile, $initrd, $webserver] === $beforeHook
            && basename($bzImage) === $bzImage
            && basename($initrd) === $initrd
        ) {
            $siteBoot = SiteBootFiles::pick(
                (string)self::$remoteaddr,
                SiteBootFiles::isHttpsBoot() ? 'https' : 'http',
                [$bzImage, $initrd],
                [],
                self::$Host
            );
            if (null !== $siteBoot) {
                SiteBootFiles::logPick($siteBoot, (string)self::$remoteaddr);
            }
        }
        $this->_timeout = $timeout;
        $this->_hiddenmenu = ($hiddenmenu && empty(self::requestParam('menuAccess')));
        $this->_bootexittype = self::$_exitTypes[$exit];
        $this->_loglevel = "loglevel=$loglevel";
        $this->_KS = new KeySequence($keySequence);
        $this->_booturl = self::$httpproto
            . '://' . self::urlHost($webserver) . '/fog/service';
        $this->_hookMovedWeb = ($webserver !== $beforeHook[3]);
        $this->_memdisk = "kernel $memdisk initrd=$memtest";
        // The bare file, not "initrd $memtest": _memtestChoice() boots it
        // with kernel or chain, and memdisk is no longer part of that path.
        // _memdisk is still built and still handed to IPXE_EDIT because a
        // custom entry may chain a floppy or ISO image through it.
        $this->_memtest = $memtest;
        $StorageNodes = Route::getList(
            'storagenode',
            ['ip' => [$webserver, self::resolveHostname($webserver)]]
        );
        if (count($StorageNodes) < 1) {
            $StorageNodes = Route::getList('storagenode');
            foreach ($StorageNodes as &$StorageNode) {
                $hostname = self::resolveHostname($StorageNode->ip);
                if ($hostname == $webserver
                    || $hostname == self::resolveHostname($webserver)
                ) {
                    $StorageNode = new StorageNode($StorageNode->id);
                    break;
                }
                $StorageNode = new StorageNode(0);
            }
            if (!$StorageNode->isValid()) {
                $storageNodeIDs = Route::getIds(
                    'storagenode',
                    ['isMaster' => 1]
                );
                if (count($storageNodeIDs ?: []) < 1) {
                    $storageNodeIDs = Route::getIds('storagenode', false);
                }
                $StorageNode = new StorageNode(self::minId($storageNodeIDs));
            }
        } else {
            $first = array_shift($StorageNodes);
            $StorageNode = new StorageNode($first->id);
        }
        if ($StorageNode->isValid()) {
            $Send['storage-ip'] = [
                sprintf(
                    'set storage-ip %s',
                    trim($StorageNode->get('ip'))
                )
            ];
            $this->_storage = sprintf(
                'storage=%s:/%s/ fosscripts=%d storageip=%s',
                // Bracketed in the NFS target only; storageip stays bare.
                self::urlHost($StorageNode->get('ip')),
                trim($StorageNode->get('path'), '/'),
                // The group of this node: FOS fetches its scripts from the
                // FOG server for it (service/fosscripts.php).
                (int)$StorageNode->get('storagegroupID'),
                trim($StorageNode->get('ip'))
            );
        }
        // Ahead of the task, the menu and the registration (#4477).
        if ($this->_loadNetworkDriver()) {
            return;
        }
        /**
         * Outside the guard above, which it used to sit inside. This is the
         * only _parseMe() in the constructor and it flushes the whole header
         * -- '#!ipxe' first of all, then fog-ip, fog-webroot, boot-url,
         * setmacto and the host/inventory variables. An install with no
         * enabled storage node therefore emitted a script with no shebang,
         * which iPXE rejects outright: not a menu missing its imaging
         * options, but a machine that does not boot, and no clue on screen
         * as to why. Only storage-ip is genuinely conditional, so only
         * storage-ip is built under the condition.
         */
        $this->_parseMe($Send);
        if (null !== $tie) {
            $this->_printMacTie();
        }
        // The kernel line's web= and fogpin= only (#2906): a storage node that
        // renders this menu over http gives FOS https and the main server's
        // stored pin for the web host. _web, boot-url and fog-ip stay as is.
        list($kernelWeb, $kernelPin) = FosTlsPin::kernelWeb($this->_web);
        // A WIM task's transport guard reads the same pair (#3029).
        $this->_kernelWeb = [$kernelWeb, WinpeConfig::barePin((string)$kernelPin)];
        // On a site node, the kernel is fetched under the name fogkern, from
        // the node first and then, if the node does not answer, from this
        // server. `kernel fogkern` then selects the image just fetched. The
        // timeout is iPXE's no-progress limit, so a node that is down costs
        // seconds. The init line gets the same fallback below.
        // The fetch is its own field, emitted before the kernel line by
        // _kernelLines(): the IPXE_EDIT hook still gets `kernel` as the one
        // `kernel ...` line it always was.
        $this->_kernelFetch = '';
        $kernelTarget = $bzImage;
        if (null !== $siteBoot) {
            $this->_kernelFetch = sprintf(
                "imgfetch --name fogkern --timeout 10000 %s%s"
                . " || imgfetch --name fogkern %s",
                $siteBoot['base'],
                $bzImage,
                $bzImage
            );
            $kernelTarget = 'fogkern';
        }
        $this->_kernel = sprintf(
            'kernel %s %s initrd=%s root=/dev/ram0 rw '
            . 'ramdisk_size=%s%sweb=%s%s consoleblank=0%s rootfstype=ext4%s%s '
            . '%s nvme_core.default_ps_max_latency_us=0 '
            . 'setmacto=${setmacto}%s',
            $kernelTarget,
            $this->_loglevel,
            basename($initrd),
            $ramsize,
            strlen($keymap) ? sprintf(' keymap=%s ', $keymap) : ' ',
            $kernelWeb,
            $kernelPin,
            $kernelDebug ? ' debug' : ' ',
            $kernelArgs ? sprintf(' %s', self::stripContentArgs($kernelArgs)) : '',
            (
                self::$Host->isValid() && self::$Host->get('kernelArgs') ?
                sprintf(' %s', self::stripContentArgs(self::$Host->get('kernelArgs'))) :
                ''
            ),
            $this->_storage,
            self::_reachedOverIpv6() ? ' ipv6boot=1' : ''
        );
        // _initrd is the plain `imgfetch <name>` line in every case. With a
        // node, the node attempt is its own field that takes the line's place
        // (see _initrdLine()), so there is exactly one image for the init
        // and a plugin that rewrites _initrd is not followed by a node fetch.
        $this->_initrd = "imgfetch $initrd";
        $this->_captureInit = (string)$initrd;
        $this->_initrdDefault = $this->_initrd;
        $this->_initrdFetch = null === $siteBoot
            ? ''
            : sprintf(
                'imgfetch --timeout 10000 %s%s || imgfetch %s',
                $siteBoot['base'],
                $initrd,
                $initrd
            );
        self::$HookManager
            ->processEvent('BOOT_MENU_ITEM');
        $PXEMenuID = self::maxId(Route::getIds('pxemenuoptions', ['default' => 1]));
        $defaultMenu = new PXEMenuOptions($PXEMenuID);
        // The countdown picks an item on the top menu, by the label
        // _menuOpt() writes. An item inside a submenu, or a submenu, is no
        // item the countdown can boot (#2254); PXEMenuOptions::save()
        // refuses both, and this covers a row written some other way.
        $menuname = (
            $defaultMenu->isValid() && $defaultMenu->canBeDefault() ?
            IpxeScriptCheck::menuLabel($defaultMenu->get('name')) :
            'fog.local'
        );
        unset($defaultMenu);
        self::_getDefaultMenu(
            $this->_timeout,
            $menuname,
            $this->_defaultChoice
        );
        $this->_ipxeLog();
        if (self::hasRequestParam('archiveBoot')) {
            $token = self::requestParam('archiveBoot');
            $this->_bootPxeArchive(is_string($token) ? $token : '');
            return;
        }
        if (self::hasRequestParam('captureMenu') && self::hasRequestParam('username')) {
            $this->verifyCreds();
            return;
        }
        if (self::$Host->isValid() && self::$Host->get('task')->isValid()) {
            $this->getTasking();
            exit();
        }
        self::$HookManager->processEvent(
            'ALTERNATE_BOOT_CHECKS'
        );
        if (self::hasRequestParam('username')) {
            $this->verifyCreds();
        } elseif (self::hasRequestParam('bootpin')) {
            // A boot PIN (#2213). Posted with no username, so it cannot be
            // confused with a login, and it is tried here, ahead of the
            // anonymous branches below.
            $this->bootPin();
        } elseif (self::hasRequestParam('key')) {
            // A key posted with no username writes nothing (#2645). The
            // key hop now carries the login and reaches keyset() through
            // verifyCreds(); this branch stays so a menu cached before that
            // gets a clear message, not a silent write.
            $this->keyset();
        } elseif (self::hasRequestParam('sbenroll')) {
            // Ahead of the unregistered branch: an unregistered machine can
            // enroll the key too, it just has no host record to write.
            $this->sbEnroll();
        } elseif (self::hasRequestParam('deploymodel')) {
            // Deploy by hardware model (#3584). Posted with no login, and
            // only served to an unregistered or pending machine.
            $this->deployModel();
        } elseif (self::hasRequestParam('menuitem')) {
            // A submenu (#2254). Ahead of the unregistered branch, so a host
            // with no record can open one too: what it may see is decided in
            // menuItem(), by the same regMenu rule as the top menu.
            $this->menuItem();
        } elseif (!self::$Host->isValid()) {
            $this->printDefault();
        } else {
            $this->getTasking();
        }
    }
    /**
     * Loads ipxe.efi, for a computer whose hardware model asks for the network
     * driver of iPXE (#4477).
     *
     * Only default.ipxe posts netchip, so this answers the first request of a
     * boot. The chain at the end posts none, and gets the normal answer.
     *
     *  - ipxe.efi has no driver of its own for every adapter. It then uses the
     *    firmware driver again, and would load itself forever. The word
     *    fog-netdriver is the command line of the second iPXE, which has it as
     *    the image <CMDLINE>. imgfree succeeds only when that image exists.
     *    Else it prints "no such image", and iPXE has no silent test. So the
     *    line before it says that the message is normal (#4575).
     *  - The image is freed on the good path too: iPXE gives every loaded
     *    image to the kernel as an initrd. With no name, imgfree frees every
     *    image and prints nothing.
     *  - Never a shim: it loads the file that DHCP named, so it starts
     *    snponly.efi again, forever. ipxe.efi alone loads with Secure Boot on,
     *    because the first shim is still active.
     *  - When the chain fails, the boot goes on with the firmware driver.
     *
     * @return bool true when it printed the answer
     */
    private function _loadNetworkDriver(): bool
    {
        if (!self::hasRequestParam('netchip') || 'efi' !== self::requestParam('platform')) {
            return false;
        }
        try {
            $file = self::_networkDriverFile();
            if ('' === $file || !self::_wantsNetworkDriver()) {
                return false;
            }
            $lines = ['#!ipxe', 'imgfree ||'];
            // The firmware driver. Another name is a driver of iPXE.
            if (in_array(self::requestParam('netchip'), ['SNP', 'NII', 'MNP'], true)) {
                $lines = [
                    '#!ipxe',
                    'echo A message about a missing image CMDLINE is normal here.',
                    'imgfree <CMDLINE> && goto fognetdriver ||',
                    'isset ${next-server} || goto fognetdriver',
                    'echo Loading ipxe.efi for this hardware model...',
                    'chain --autofree tftp://${next-server}/' . $file . ' fog-netdriver ||',
                    ':fognetdriver',
                ];
            }
            // A relative URL: the server that got this request gives the normal
            // answer too, also a storage node, or when a plugin moved _booturl.
            $lines = array_merge(
                $lines,
                $this->_chainParams([], false),
                [':bootme', 'chain -ar boot.php##params']
            );
        } catch (\Throwable $e) {
            self::logFault('The network driver of a hardware model could not be read: ' . $e->getMessage());
            return false;
        }
        echo implode("\n", $lines), "\n";
        return true;
    }
    /**
     * The ipxe.efi beside the boot file that DHCP names for this computer.
     *
     * @return string '' when the boot file is not known, or is ipxe already
     */
    private static function _networkDriverFile(): string
    {
        $key = 'NET_boot_uefi64';
        if (self::_isEfi32()) {
            $key = 'NET_boot_uefi32';
        } elseif (self::_arch()['isArm']) {
            $key = 'NET_boot_arm64';
        }
        $name = (string)((new NetworkServices())->config()[$key] ?? '');
        $folder = substr($name, 0, (int)strrpos('/' . $name, '/'));
        $last = (string)substr($name, strlen($folder));
        return '' === $last || 0 === strpos($last, 'ipxe') ? '' : $folder . 'ipxe.efi';
    }
    /**
     * Whether the hardware model of this computer has ipxeDriver on: the model
     * of its host, else the one that its SMBIOS strings match.
     *
     * @return bool
     */
    private static function _wantsNetworkDriver(): bool
    {
        // First, so a server that does not use the setting matches nothing.
        $query = self::$DB->link()->prepare('SELECT `hwmID` FROM `hardwareModels` WHERE `hwmIpxeDriver` = 1');
        $query->execute();
        $models = array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
        if (!$models) {
            return false;
        }
        $modelID = self::$Host->isValid() ? (int)self::$Host->get('hardwareModelID') : 0;
        if ($modelID < 1) {
            [$manufacturer, $sources] = self::_reportedModelIdentity();
            $match = HardwareModelMatcher::match($manufacturer, $sources, HardwareModelAssignment::catalog());
            $modelID = (int)$match['modelID'];
        }
        return in_array($modelID, $models, true);
    }
    /**
     * Makes a value safe to interpolate into an iPXE `echo` line.
     *
     * boot.php is unauthenticated by necessity -- a booting NIC has no
     * credential to present -- so the arch parameter is attacker-controlled,
     * and the notices below are the first thing in this class ever to echo
     * it back. iPXE scripts are newline-delimited commands, and
     * Initiator::sanitizeOutput() collapses a RUN of whitespace to its
     * first character rather than removing newlines, so a lone "\n" in a
     * request value survives into the emitted script as a command
     * separator. Anything past it would be executed by iPXE -- a chain to
     * an attacker's URL, for one.
     *
     * Whitelist rather than escape: these values are architecture names and
     * kernel/init filenames, so the safe set is small and known, and there
     * is no iPXE escaping mechanism to lean on (its tokenizer strips quotes
     * outright, which is why nothing here is quoted). Length-capped as well,
     * so a long value cannot push the rest of the menu off screen.
     *
     * @param string $value the value to render
     *
     * @return string
     */
    private static function _echoSafe($value)
    {
        $value = preg_replace(
            '/[^A-Za-z0-9._-]/',
            '',
            (string)$value
        );

        return substr((string)$value, 0, 64);
    }
    /**
     * Whether the client reached this server over IPv6. FOS reads the
     * ipv6boot=1 kernel argument this drives, to bring IPv6 up. The name is
     * not ipv6=1: FOS exports each kernel argument as a shell variable, and
     * busybox udhcpc's script reads $ipv6 as an address. An IPv4 client
     * that a dual-stack socket reports as ::ffff:a.b.c.d is IPv4 still, so
     * an IPv4-mapped address does not count.
     *
     * @return bool
     */
    private static function _reachedOverIpv6()
    {
        $bin = @inet_pton((string)self::$remoteaddr);
        return is_string($bin)
            && 16 === strlen($bin)
            && "\0\0\0\0\0\0\0\0\0\0\xff\xff" !== substr($bin, 0, 12);
    }
    /**
     * Whether a kernel-argument string asks for debug mode.
     *
     * @param string $args the argument string to test
     *
     * @return bool
     */
    private static function _wantsDebug($args)
    {
        return (bool)preg_match(
            '#isdebug=yes|mode=debug|mode=onlydebug#i',
            (string)$args
        );
    }
    /**
     * The lines that establish ${arch} at the top of an emitted script.
     *
     * ${buildarch} is the architecture iPXE itself was built for. The cpuid
     * test promotes a 32-bit iPXE running on a 64-bit CPU to x86_64, which
     * is what lets a machine that was handed the i386 binary still boot the
     * 64-bit FOS kernel. Identical to what default.ipxe does before the
     * very first chain, and repeated here because each script this class
     * emits is evaluated fresh.
     *
     * @return array
     */
    private static function _archDetect()
    {
        return [
            'set arch ${buildarch}',
            'iseq ${arch} i386 && cpuid --ext 29 && set arch x86_64 ||',
        ];
    }
    /**
     * The `param` lines that post the typed menu passwords of some items.
     *
     * @param int[] $ids the protected item ids
     *
     * @return string[]
     */
    private static function _passLines(array $ids)
    {
        return array_map(
            function ($id) {
                return 'param menupass' . (int)$id . ' ${mp' . (int)$id . '}';
            },
            $ids
        );
    }
    /**
     * The iPXE lines that forget the typed menu passwords of some items.
     *
     * @param int[] $ids the protected item ids
     *
     * @return string[]
     */
    private static function _clearLines(array $ids)
    {
        return array_map(
            function ($id) {
                return 'clear mp' . (int)$id;
            },
            $ids
        );
    }
    /**
     * The POST body carried by every chain back into boot.php.
     *
     * This was open-coded at seven call sites, each with its own slightly
     * different ordering and its own subset of the common params, which is
     * how two of them came to omit ${platform} -- the value printDefault()
     * gates the Secure Boot menu entries on, so the follow-up request could
     * not tell UEFI from BIOS. Order is not significant to iPXE (these all
     * become POST fields), so one canonical order serves every caller.
     *
     * The mac1..mac7 lines are conditional because iPXE errors on an unset
     * variable; jumping to :bootme on the first absent NIC is how the
     * original avoided that, and it is preserved exactly. The enumeration
     * used to stop at net2, which made a host registered under only its
     * fourth NIC invisible to the lookup in boot.php.
     *
     * macboot is ${netX/mac}, iPXE's alias for the device it booted from,
     * and is an ADDITION to mac0 rather than a replacement -- netX is a
     * pointer at one of net0..netN, so substituting it would drop net0 from
     * the set on a machine that booted off net1. boot.php unions every mac*
     * field and array_unique()s the result, so the overlap is free. It is
     * emitted above the net1..net7 chain because that chain short-circuits
     * to :bootme on the first absent interface, which on a single-NIC
     * machine is net1.
     *
     * product/manufacturer/ipxever/filename ride along because _ipxeLog()
     * keys its lookup on file+product+manufacturer+mac. default.ipxe posts
     * them; this block did not, so every re-chain failed to match the row
     * the first request had written and inserted a fresh blank one instead.
     *
     * @param array $params call-specific 'param ...' lines
     * @param bool  $tail   emit the :bootme label and the chain itself.
     *                      False where the caller shares one :bootme across
     *                      several blocks.
     * @param bool  $toMain the chain carries a login or makes a write: see
     *                      _bootChain()
     * @param bool  $carryPass carry menu passwords proved in this request
     *
     * @return array
     */
    private function _chainParams(array $params = [], $tail = true, $toMain = false, $carryPass = true)
    {
        // A chain that posts a menu password goes to the main server on a
        // node: the node cannot verify it (ADR 0063).
        $withPass = $this->_postsPass($params);
        $toMain = $toMain || $withPass;
        // The passwords this request proved, posted on (#2254). One line
        // each, and none that the caller already wrote.
        if ($carryPass) {
            $params = array_merge(
                $params,
                array_values(array_diff(self::_passLines($this->_carry), $params))
            );
        }
        $block = array_merge(
            [
                'params',
                'param mac0 ${net0/mac}',
                'param arch ${arch}',
                ...self::_platformParams(),
                'param product ${product}',
                'param manufacturer ${manufacturer}',
                'param ipxever ${version}',
                'param filename ${filename}',
            ],
            $params,
            [
                ...self::_smbiosParams(),
                'isset ${netX/mac} && param macboot ${netX/mac} ||',
                'isset ${net1/mac} && param mac1 ${net1/mac} || goto bootme',
                'isset ${net2/mac} && param mac2 ${net2/mac} || goto bootme',
                'isset ${net3/mac} && param mac3 ${net3/mac} || goto bootme',
                'isset ${net4/mac} && param mac4 ${net4/mac} || goto bootme',
                'isset ${net5/mac} && param mac5 ${net5/mac} || goto bootme',
                'isset ${net6/mac} && param mac6 ${net6/mac} || goto bootme',
                'isset ${net7/mac} && param mac7 ${net7/mac} || goto bootme',
            ]
        );
        if (!$tail) {
            // The caller's shared :bootme stays local, so a chain with a
            // password jumps to :bootlogin, the label of the main server.
            return $withPass
                ? str_replace('goto bootme', 'goto bootlogin', $block)
                : $block;
        }

        return array_merge(
            $block,
            array_merge(
                ['goto bootme', ':bootme'],
                // The page has no shared :bootlogin: an item script that
                // posts a password jumps to this one.
                $withPass ? [':bootlogin'] : [],
                [$this->_bootChain($toMain)]
            )
        );
    }
    /**
     * The chain back into boot.php.
     *
     * A storage node writes nothing to the database and cannot check an
     * account (#2988, ADR 0062), so a chain that carries a login, or that
     * ends in a tasking or another write, goes to the main server, not to the
     * node that rendered the menu. The client posts the account there and
     * the main server checks it, as it always does, and makes the write.
     * ${boot-url} is the main server's FOG_WEB_HOST and web root, set at the
     * top of every script before any plugin can move the host, in the scheme
     * of the request. A chain without a login stays where it was.
     *
     * @param bool $toMain true for a login or a write
     *
     * @return string
     */
    private function _bootChain($toMain = false)
    {
        // A plugin hook that moved the web server (the Location plugin sends
        // a host to its node) makes _booturl a node even on the main server,
        // so the second hop of a login flow would land on the node: send it
        // to ${boot-url} there too.
        $base = $this->_serviceBase($toMain);
        return "chain -ar $base/ipxe/boot.php##params";
    }
    /**
     * The base URL of a chain: the main server on a node (or when a plugin
     * moved the web server) for a chain that carries a login, a menu
     * password or a boot PIN, else this server's own _booturl.
     *
     * @param bool $toMain true when the chain carries one of those
     *
     * @return string
     */
    private function _serviceBase($toMain)
    {
        return ($toMain && $this->_loginToMain())
            ? '${boot-url}/service'
            : $this->_booturl;
    }
    /**
     * Whether a list of iPXE lines posts a menu password.
     *
     * @param array $lines the lines
     *
     * @return bool
     */
    private static function _hasPassLine(array $lines)
    {
        return (bool)preg_grep('/^param menupass\d+\b/', $lines);
    }
    /**
     * The jump after a chain block built without a tail: the label of the
     * main server when the block posts a password on a node.
     *
     * @param array $params the call-specific param lines
     *
     * @return string
     */
    private function _bootTarget(array $params)
    {
        return $this->_postsPass($params) ? 'goto bootlogin' : 'goto bootme';
    }
    /**
     * The labels above the one chain that several no-tail blocks share.
     *
     * A block with a carried menu password jumps to :bootlogin, not :bootme.
     * The chain below these labels must go to the main server.
     *
     * @return string[]
     */
    private function _bootmeLabels(): array
    {
        return $this->_postsPass([])
            ? [':bootme', ':bootlogin']
            : [':bootme'];
    }
    /**
     * Whether a chain block posts a menu password that the main server must
     * check: on a node (or when a plugin moved the web server), with a
     * carried or a typed password. The one test for _chainParams() and
     * _bootTarget(), so a block's chain and its jump cannot split.
     *
     * @param array $params the call-specific param lines
     *
     * @return bool
     */
    private function _postsPass(array $params)
    {
        return $this->_loginToMain()
            && (count($this->_carry) > 0 || self::_hasPassLine($params));
    }
    /**
     * Whether a chain that carries a login goes to ${boot-url}, the main
     * server, instead of _booturl (#2988): on a storage node, or when a
     * plugin hook moved the web server to a node. One test for the menu
     * items, the :bootlogin label and the other login chains, so they
     * cannot drift.
     *
     * @return bool
     */
    private function _loginToMain()
    {
        return NodeWrites::active() || $this->_hookMovedWeb;
    }
    /**
     * Sets the default menu item
     *
     * @param int    $timeout the timeout interval
     * @param string $name    the name to default to
     * @param mixed  $default the default item to set
     *
     * @return void
     */
    private static function _getDefaultMenu($timeout, $name, &$default)
    {
        $default = sprintf(
            'choose --default %s --timeout %s target && goto ${target}',
            $name,
            $timeout
        );
    }
    /**
     * Log's the current ipxe request
     *
     * @return void
     */
    private function _ipxeLog()
    {
        $filename = self::hasRequestParam('filename') ? trim(basename(self::requestParam('filename'))) : '';
        $product = self::hasRequestParam('product') ? trim(self::requestParam('product')) : '';
        $manufacturer = self::hasRequestParam('manufacturer') ? trim(self::requestParam('manufacturer')) : '';
        $findWhere = [
            'file' => sprintf('%s', $filename ? $filename : ''),
            'product' => sprintf('%s', $product ? $product : ''),
            'manufacturer' => sprintf('%s', $manufacturer ? $manufacturer : ''),
            'mac' => (
                self::$Host->isValid() ?
                self::$Host->get('mac')->__toString() :
                ''
            ),
        ];
        $version = self::hasRequestParam('ipxever') ? trim(self::requestParam('ipxever')) : '';
        // A storage node writes nothing (#2988, ADR 0062). The main server
        // takes the MAC from the host.
        if (!NodeWrites::route(
            [
                'op' => 'ipxeLog',
                'host' => self::$Host->isValid() ? (int)self::$Host->get('id') : 0,
                'product' => $findWhere['product'],
                'manufacturer' => $findWhere['manufacturer'],
                'file' => $findWhere['file'],
                'version' => $version,
            ]
        )) {
            return;
        }
        $id = Route::getIds(
            'ipxe',
            $findWhere
        );
        $id = count($id ?: []) ? max($id) : 0;
        (new Ipxe($id))
            ->set('product', $findWhere['product'])
            ->set('manufacturer', $findWhere['manufacturer'])
            ->set('mac', $findWhere['mac'])
            ->set('success', 1)
            ->set('failure', 0)
            ->set('file', $findWhere['file'])
            ->set('version', $version)
            ->save();
    }
    /**
     * The boot chaining function
     *
     * @param bool $debug        to show debu gor not
     * @param bool $shortCircuit to force display
     *
     * @return void
     */
    private function _chainBoot($debug = false, $shortCircuit = false)
    {
        if (!$this->_hiddenmenu || $shortCircuit) {
            $Send['chainnohide'] = array_merge(
                self::_archDetect(),
                // menuAccess, capital A. The hidden-menu branch below posts
                // 'menuaccess' instead, and the two are read at different
                // points -- the constructor tests menuAccess when deciding
                // the prompt timeout, verifyCreds() tests menuaccess after
                // a login. PHP request keys are case-sensitive, so these
                // are two distinct flags and neither may be folded into
                // the other.
                $this->_chainParams(
                    [
                        'param menuAccess 1',
                        "param debug $debug",
                    ]
                )
            );
        } else {
            $KSKey = (
                $this->_KS->isValid() ?
                trim($this->_KS->get('ascii')) :
                '0x1b'
            );
            $KSName = (
                $this->_KS->isValid() ?
                trim($this->_KS->get('name')) :
                'Escape'
            );
            $Send['chainhide'] = array_merge(
                self::_archDetect(),
                [
                    "iseq \${platform} efi && set key 0x1b || set key $KSKey",
                    "iseq \${platform} efi && set keyName ESC || "
                    . "set keyName $KSName",
                    "prompt --key \${key} --timeout $this->_timeout "
                    . "Booting... (Press \${keyName} to access the menu) && "
                    . "goto menuAccess || $this->_bootexittype",
                    ':menuAccess',
                    'login',
                ],
                // menuaccess, lower case -- see the note in the branch above.
                $this->_chainParams(
                    [
                        'param username ${username}',
                        'param password ${password}',
                        'param menuaccess 1',
                        "param debug $debug",
                    ],
                    true,
                    true
                )
            );
        }
        $this->_parseMe($Send);
    }
    /**
     * Print if this host is image ignored
     *
     * @return void
     */
    protected function _printImageIgnored()
    {
        $this->_say(
            'ignored',
            ['echo The MAC Address is set to be ignored for imaging tasks'],
            15,
            false
        );
        $this->printDefault();
    }
    /**
     * Prints the refusal of a deploy by the image deploy policy (#2429)
     *
     * Says why, for fifteen seconds, then shows the default menu. Like
     * _printImageIgnored() it is followed by a return in getTasking(), so no
     * kernel line goes out after it.
     *
     * @param string $reason why the policy refused
     *
     * @return void
     */
    protected function _printDeployRefused($reason)
    {
        if ($this->_clientCaptureTask > 0) {
            $this->_captureStop((string)$reason);
            return;
        }
        // First: with FOG_NO_MENU on, printDefault() ends the request.
        $this->_refusedReason = (string)$reason;
        $this->_endPinRow(Audit::DENIED, $reason);
        $this->_say(
            'deployrefused',
            ['echo ' . self::_setSafe($reason)],
            15,
            false
        );
        $this->printDefault();
    }

    /**
     * Tells a computer that FOG cannot tell which host it is (#4506).
     *
     * No menu and no task: both could be those of another computer. It then
     * leaves FOG by the exit type of the server, as the default menu entry
     * does. Without that, a computer that boots from the network first never
     * reaches its own disk until an administrator corrects the MACs.
     *
     * @return void
     */
    private function _printMacTie()
    {
        $lines = [];
        foreach (MacTie::publicText() as $line) {
            $lines[] = 'echo ' . self::_setSafe($line);
        }
        $this->_say('mactie', $lines, 15, false);
        $this->noMenu();
    }

    /**
     * Retry the registered host's task after a short preparation interval.
     */
    protected function _printArchivePreparing($reason)
    {
        $this->_say('archivepreparing', ['echo ' . self::_setSafe($reason)], 15);
    }
    /**
     * Prints a memtest tasking for the host
     *
     * No '|| goto MENU' tail: a tasked boot has no menu to return to. On an
     * architecture without a Memtest86+ build this says why and stops, rather than
     * dropping the machine to a bare iPXE prompt with no explanation.
     *
     * @return void
     */
    protected function _printMemtestTasking()
    {
        $Send = [];
        $Send['memtest'] = $this->_memtestChoice('');
        $this->_parseMe($Send);
    }

    /**
     * Prepare the native WinPE loader for an eligible live task.
     *
     * The caller gives the renderer the fields that name the task, as its
     * second argument: the MAC of the host and the task ID (#4563), or the
     * boot token of a task with no host (#3576). iPXE posts them for fog.ini,
     * and service/winpe/config.php writes them in that file. A task with no
     * host is made after the media is found, so its token is not known here.
     *
     * @return callable|null
     */
    protected function _winpeTaskRenderer(): ?callable
    {
        $media = WinpeMedia::forWimTask(self::_arch()['isArm'], self::_isEfi32());
        if (null === $media || !self::_isPinnedWinpeBoot()) {
            return null;
        }
        $mediaID = (int)$media->get('id');
        return function (bool $verificationPending = false, array $post = []) use ($mediaID): void {
            if ($verificationPending) {
                $this->_printWimVerificationWait();
                return;
            }
            // The files the FOG WinPE script needs (#3029 U2): the script
            // (U4), the winpeshl.ini that starts it, and fog.ini
            // (service/winpe/config.php). From the pinned https origin, as
            // `initrd -n`: on UEFI the trailing name of `initrd <url> <name>`
            // does not rename a file, and WinPE then stops with 0xc000000f.
            $lines = $this->_winpeLines($mediaID, true, [
                'fogwinpe.ps1' => "$this->_booturl/winpe/fogwinpe.ps1",
                'winpeshl.ini' => "$this->_booturl/winpe/winpeshl.ini",
                'fog.ini' => "$this->_booturl/winpe/config.php##params",
            ]);
            // Directly before the line of fog.ini, the last one. iPXE posts
            // the list to that one URL, so no value is in a URL.
            $params = ['params'];
            foreach (array_filter($post) as $field => $value) {
                $params[] = "param $field $value";
            }
            array_splice($lines, -1, 0, $params);
            $lines[] = 'boot';
            $lines = array_map(static function (string $line): string {
                return $line . ' || goto winpetaskfailed';
            }, $lines);
            $lines[] = ':winpetaskfailed';
            $lines[] = 'echo ' . self::_setSafe(_('Could not boot the WinPE task media.'));
            $lines[] = 'sleep 15';
            $lines[] = 'exit';
            $this->_parseMe(['winpetask' => $lines]);
        };
    }
    /**
     * Wait for the selected copy to verify. Retry runs the live task lookup
     * again, including storage selection and all WinPE boot checks.
     *
     * @return void
     */
    private function _printWimVerificationWait(): void
    {
        $lines = array_merge(MenuBackground::current()->titleLines(
            self::_setSafe(_('Waiting for WIM image verification'))
        ), [
            'item --key r wimverifyretry ' . self::_setSafe(_('Retry deployment')),
            'item --key x wimverifyexit ' . self::_setSafe(_('Exit iPXE')),
            // An unattended deploy has nobody to choose: after the timeout
            // the default retries, so the boot checks again on its own.
            // 15 seconds, as the deploy refusal screen waits.
            'choose --default wimverifyretry --timeout 15000 wimverifychoice'
            . ' || goto wimverifyexit',
            'goto ${wimverifychoice}',
            ':wimverifyretry',
        ]);
        $retry = $this->_chainParams([], true, true);
        $retry[count($retry) - 1] .= ' || goto wimverifyerror';
        $this->_parseMe(['wimverifywait' => array_merge($lines, $retry, [
            ':wimverifyerror',
            'echo ' . self::_setSafe(_('Could not contact the FOG server to retry the deployment.')),
            'sleep 15',
            ':wimverifyexit',
            'exit',
        ])]);
    }
    /** A reserved MAC with a granted write boots only into readback. */
    public function getTasking()
    {
        if (self::$Host->isValid()) {
            $task = self::$Host->get('task');
            if ($task->isValid() && $task->isCapture()
                && ClientCapture::taskReceipt((int)$task->get('id'))['user'] > 0
            ) {
                $this->_clientCaptureTask = (int)$task->get('id');
                if (!$this->_clientCaptureCompatible() || self::$Host->get('mac')->isImageIgnored()) {
                    $this->_captureStop(_('A compatible FOS init is required for this capture.'));
                    return;
                }
            }
        }
        if (!self::$renderOnly && self::$Host->isMaintenanceOnly()
            && 'https' === parse_url($this->_kernelWeb[0], PHP_URL_SCHEME)
        ) {
            $mac = (string)(self::$requestMacs[0] ?? '');
            try {
                $nvramTask = null;
                $nvramScopeHash = null;
                $proof = MaintenanceInventory::resume(self::$Host, $mac, $nvramTask, $nvramScopeHash);
            } catch (\Throwable $e) {
                self::logFault('FOG: could not resume temporary firmware verification: ' . self::shortName($e));
                $proof = null;
            }
            if ($proof !== null) {
                $this->_kernel = str_replace($this->_storage, '', $this->_kernel);
                // Without mac=, FOS sends the MAC of every card it has, and
                // the proof is bound to this one.
                $args = [
                    'mac=' . $mac,
                    'mode=fwmaintenanceverify',
                    'fwmaintenance=verify',
                    BootToken::FIELD . '=' . $proof,
                ];
                if ($nvramTask !== null) {
                    $args[] = 'fwnvramtask=' . $nvramTask;
                    if ($nvramScopeHash !== null) {
                        $args[] = 'fwnvramhash=' . $nvramScopeHash;
                    }
                }
                $this->_printTasking($args);
                return;
            }
        }
        parent::getTasking();
    }

    /**
     * Prints the current tasking for the host
     *
     * @param array $kernelArgsArray the kernel args data
     *
     * @return void
     */
    protected function _printTasking($kernelArgsArray, array $messages = [])
    {
        if ($this->_clientCaptureTask > 0) {
            $this->_bootClientCapture($kernelArgsArray, $messages, $this->_clientCaptureTask);
            return;
        }
        $kernelArgs = self::flattenKernelArgs($kernelArgsArray);
        $Send['task'][(
            self::$Host->isValid() ?
            self::$Host->get('task')->get('typeID') :
            1
        )] = array_merge(
            $messages,
            $this->_kernelLines("$this->_kernel $kernelArgs"),
            [$this->_initrdLine(), 'boot']
        );
        $this->_parseMe($Send);
    }

    private function _clientCaptureCompatible(): bool
    {
        if (null === $this->_captureCompatible) {
            $this->_captureCompatible = ClientCapture::compatibleInit($this->_captureInit);
        }
        return $this->_captureCompatible;
    }

    private function _bootClientCapture(array $args, array $messages, int $taskID): void
    {
        $lines = ['clear username', 'clear password'];
        if ($this->_clientCaptureCompatible() && $this->_initrd === $this->_initrdDefault) {
            // FOS identifies the disk before any array starts, so the kernel
            // may not start an old software RAID either.
            if (!in_array('raid=noautodetect', $args, true)) {
                $args[] = 'raid=noautodetect';
            }
            $kernelArgs = self::flattenKernelArgs($args);
            foreach ($this->_kernelLines("$this->_kernel $kernelArgs clientcapture=$taskID") as $line) {
                $lines[] = $line . ' || goto capturehold';
            }
            $lines[] = $this->_initrdLine() . ' || goto capturehold';
            $lines[] = 'boot || goto capturehold';
        }
        $this->_parseMe(['clientcaptureboot' => array_merge($messages, $lines, [
            ':capturehold',
            'echo ' . self::_setSafe(_('The capture could not boot a compatible FOS. The local operating system will stay stopped.')),
            ':capturewait',
            'sleep 3600 || goto capturewait',
            'goto capturewait',
        ])]);
    }
    /**
     * The lines that load the kernel: the site node fetch when there is one,
     * then the kernel line.
     *
     * @param string $kernelLine the `kernel ...` line, with its own suffix
     *
     * @return string[]
     */
    private function _kernelLines($kernelLine)
    {
        return '' === $this->_kernelFetch
            ? [$kernelLine]
            : [$this->_kernelFetch, $kernelLine];
    }
    /**
     * The line that loads the init. The node fetch replaces _initrd only
     * while a plugin has left _initrd as built: a plugin that rewrote it
     * chose its own source, and its line is emitted alone.
     *
     * @return string
     */
    private function _initrdLine()
    {
        return ('' !== $this->_initrdFetch
            && $this->_initrd === $this->_initrdDefault)
            ? $this->_initrdFetch
            : (string)$this->_initrd;
    }
    /**
     * Allows user to specify a product key at the ipxe menu
     *
     * @return void
     */
    public function keyreg()
    {
        $Send['keyreg'] = array_merge(
            self::_archDetect(),
            [
                'echo -n Please enter the product key : ',
                'read key',
            ],
            $this->_chainParams(
                [
                    'param key ${key}',
                    // The key hop carries the login the way a session join
                    // does (_sessChain), so keyset() can check the account
                    // (#2645). It goes to the main server, which checks the
                    // account and changes the key (#2988).
                    'param username ${username}',
                    'param password ${password}',
                ],
                true,
                true
            )
        );
        $this->_parseMe($Send);
    }
    /**
     * Checks that a session is valid and integrates the host to that
     * tasking.
     *
     * @param int|null $userID The account that signed in at the menu, whose
     *                         site scope the session's image has to be in
     *                         (#2641)
     *
     * @return void
     */
    public function sesscheck($userID = null)
    {
        try {
            $this->_sessFind($userID);
        } catch (\Throwable $e) {
            $this->_sessError($e);
        }
    }
    /**
     * The work of sesscheck(), which shows what this throws.
     *
     * @param int|null $userID see sesscheck()
     *
     * @return void
     */
    private function _sessFind($userID)
    {
        // The operator has already been told the name does not exist and
        // answered the size and wait prompts, so this is a create, not a
        // lookup.
        if (self::hasRequestParam('sessclients')) {
            $this->sesscreate($userID);
            return;
        }
        // cancel() and complete() blank msName, so an empty name is not a
        // harmless miss -- it can match a real row, and it would create a
        // session nobody could ever name to join.
        $sessname = self::_sessName();
        if ('' === $sessname) {
            $this->_sessRename();
            return;
        }
        // While an archived session has the name, a registered host gets the
        // choice of Host::sessionsByName(), the one createImagePackage()
        // makes. A machine with no host has no image and no group to compare,
        // so the oldest archived session wins, when no other session of the
        // name sends something else. One with no size counts too: the
        // "create it" prompt below would start the Current image.
        $archived = MulticastSession::liveArchivedByName($sessname);
        $registered = self::$Host->isValid() && !self::$Host->get('pending');
        $hostID = self::$Host->isValid() ? (int)self::$Host->get('id') : 0;
        // A pending host can have a site (#3535). A session of another site
        // is kept only for the refusal, when no session takes the host.
        $foreign = null;
        if ($hostID && !$registered) {
            $foreign = $archived[0] ?? null;
            $archived = array_values(array_filter($archived, static function ($session) use ($hostID) {
                return MulticastSession::acceptsHost((int)$session->get('id'), $hostID);
            }));
        }
        $named = $archived[0] ?? null;
        $hasArchived = null !== $named;
        $refusal = '';
        if ($hasArchived && $registered && !self::$Host->getImage()->isValid()) {
            // A host with no image can still join a Current session, which
            // gives it one.
            $named = null;
            $refusal = _('Image is not valid');
        } elseif ($hasArchived && $registered) {
            $tasktype = Route::getItem('tasktype', TaskType::MULTICAST);
            if (!$tasktype) {
                $this->_noTaskType(TaskType::MULTICAST);
                return;
            }
            try {
                $named = self::$Host->sessionsByName($tasktype, $sessname)[0] ?? null;
            } catch (\Exception $e) {
                $this->_sessError($e);
                return;
            }
            // It ended since the read above. The list below would pick a
            // Current session of any image.
            if (!$named) {
                $this->_sessFail(_('The archived multicast session is unavailable for this host'));
                return;
            }
        }
        // The name is in a list, so it is read as plain text, as
        // Host::namedSessionFilter() reads it for the join (#3431).
        $Sessions = Route::getList(
            'multicastsession',
            [
                'name' => [$sessname],
                'stateID' => self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                ),
            ]
        );
        if ($hasArchived && !$registered) {
            // The machine has no image to choose by, so all sessions of the
            // name must send the same thing.
            $sent = [];
            foreach (array_filter((array)$Sessions) as $row) {
                if ($hostID && !MulticastSession::acceptsHost((int)$row->id, $hostID)) {
                    continue;
                }
                $found = new MulticastSession($row->id);
                $sent[json_encode([(int)$found->get('image'), $found->archiveGeneration()])] = true;
            }
            if (count($sent) > 1) {
                $this->_sessFail(_('More than one multicast session has that name and they do not send the same image or generation'));
                return;
            }
        }
        $MulticastSession = new MulticastSession(0);
        // The image this host is set to receive; 0 for a host with none.
        $ownImage = self::$Host->isValid() && !self::$Host->get('pending')
            ? (int)self::$Host->get('imageID')
            : 0;
        $best = 16;
        foreach ($Sessions as $Found) {
            // An archived session is only taken as itself, above.
            if ($Found->sessclients < 1
                || null !== (new MulticastSession($Found->id))->archiveGeneration()
            ) {
                continue;
            }
            // Several sessions can have this name (#3431). One that sends the
            // host's own image comes first: any other would write the wrong
            // image. Then one in the storage group this host is served from,
            // because the join looks there. Then an open one: a started one
            // is kept only for the refusal below.
            $Session = new MulticastSession($Found->id);
            $taken = !$hostID
                || MulticastSession::acceptsHost((int)$Found->id, $hostID);
            $serves = $this->_servesHost($Session);
            // Another site's session in another storage group is not this
            // host's to join, so the name is free for its own (#3535).
            if (!$taken && !$serves) {
                continue;
            }
            // One of another site comes last: it is kept only for the refusal.
            $rank = ($taken ? 0 : 8)
                + ($ownImage > 0 && (int)$Session->get('image') !== $ownImage ? 4 : 0)
                + ($serves ? 0 : 2)
                + ($Session->isJoinable() ? 0 : 1);
            if ($rank < $best) {
                $best = $rank;
                $MulticastSession = $Session;
            }
        }
        $MulticastSession = $named ?: $MulticastSession;
        if ($foreign && !$MulticastSession->isValid()) {
            $MulticastSession = $foreign;
        }
        if ('' !== $refusal && !$MulticastSession->isValid()) {
            $this->_sessFail($refusal);
            return;
        }
        if (!$MulticastSession->isValid()) {
            // No such session. Rather than dumping the operator back out,
            // offer to create it -- but only with a size and a wait, since
            // a session with neither can never be joined by anyone else.
            $this->_sessChain(
                [
                    'echo No session found with that name.',
                    'echo -n Clients expected to join, including this one '
                    . '(0 to re-enter the name) > ',
                    'read sessclients',
                    // 0 goes back to the name, so it needs no wait.
                    'iseq ${sessclients} 0 || echo -n Minutes to wait for them before starting > ',
                    'iseq ${sessclients} 0 || read sessminutes',
                ],
                [
                    'param sessname ${sessname}',
                    'param sessclients ${sessclients}',
                    'param sessminutes ${sessminutes}',
                ]
            );
            return;
        }
        if (!$MulticastSession->isJoinable()) {
            $this->_sessRename(
                [
                    'echo That session has already started and can no '
                    . 'longer be joined.',
                    'sleep 15',
                ]
            );
            return;
        }
        $this->multijoin($MulticastSession->get('id'), null, $userID);
    }
    /**
     * Shows why a multicast task was refused, then returns to the menu.
     *
     * @param string $reason  the reason
     * @param string $outcome how a boot PIN join ended: refused, or
     *                        Audit::FAILED for an error
     *
     * @return void
     */
    private function _sessFail($reason, $outcome = Audit::DENIED)
    {
        $this->_endPinRow($outcome, $reason);
        $this->_say('sessfail', ['echo ' . self::_setSafe($reason)], 15);
    }
    /**
     * Shows why a task was not made, then returns to the menu.
     *
     * @param \Throwable $error what the task threw
     *
     * @return void
     */
    private function _sessError(\Throwable $error)
    {
        $this->_sessFail(
            self::_failText($error),
            DeployRefused::isRefusal($error) ? Audit::DENIED : Audit::FAILED
        );
    }
    /**
     * Writes how the join of a session boot PIN, or the deploy of an image
     * boot PIN, ended to its audit row.
     *
     * Called where the join or deploy is decided, before the result is
     * printed: a plugin on IPXE_EDIT can throw, and a screen can end the
     * request. Does nothing when no boot PIN runs. The first result counts: a
     * later one is about the screen, not about the join or deploy.
     *
     * @param string $outcome one of the Audit outcomes
     * @param string $detail  why it was refused, or for Audit::ALLOWED the
     *                        words between the PIN and the MAC. An allowed
     *                        image PIN always reads "used to deploy by host":
     *                        falseTasking() serves both scopes and says
     *                        "joined by host"
     *
     * @return void
     */
    private function _endPinRow($outcome, $detail)
    {
        if (null === $this->_pinRow) {
            return;
        }
        list($header, $pinID, $mac, $word, $suffix) = $this->_pinRow;
        $this->_pinRow = null;
        if (Audit::DENIED === $outcome) {
            $detail = "matched but the $word was refused: $detail;";
        } elseif (Audit::FAILED === $outcome) {
            $detail = "matched but the $word failed;";
        } elseif ('deploy' === $word) {
            $detail = 'used to deploy by host';
        }
        // The text is set here and not given to markOutcome(), because
        // markOutcome() never replaces a text that is there. It saves the row.
        if ($header) {
            $header->set(
                'text',
                sprintf('pin=%d %s mac=%s%s', $pinID, $detail, $mac, $suffix)
            );
        }
        Audit::restoreCurrent($header);
        Audit::markOutcome($outcome);
    }
    /**
     * What the screen says about a task that was not made.
     *
     * A refusal says its reason, and so does a plain exception with no
     * database text ("Failed to create task"). Any other error goes to the
     * log, because anybody can read the screen.
     *
     * @param \Throwable $error what the task threw
     *
     * @return string
     */
    private static function _failText(\Throwable $error)
    {
        if (DeployRefused::isRefusal($error) || DeployRefused::isPlainRefusal($error)) {
            return $error->getMessage();
        }
        self::logFault($error->getMessage());
        return _('The server could not create the task. The reason is in the server log.');
    }
    /**
     * Is a session in the storage group that serves this host its image?
     *
     * @param MulticastSession $Session the session
     *
     * @return bool true for a host that is not registered too: it takes the
     *              session itself, whatever the group is
     */
    private function _servesHost(MulticastSession $Session)
    {
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            return true;
        }
        $tasktype = Route::getItem('tasktype', TaskType::MULTICAST);
        if (!$tasktype) {
            return false;
        }
        try {
            $target = self::$Host->resolveStorageTarget(
                $Session->getImage(),
                $tasktype,
                true
            );
        } catch (\Exception $e) {
            // No group serves the host this image.
            return false;
        }
        return (int)$target['node']->get('storagegroupID')
            === (int)$Session->get('storagegroupID');
    }
    /**
     * Builds and sends an iPXE chain back into the session join flow.
     *
     * @param array $pre         lines emitted before the params block
     * @param array $extraParams additional param lines to carry back
     *
     * @return void
     */
    private function _sessChain($pre, $extraParams = [])
    {
        $Send['checksession'] = array_merge(
            $pre,
            self::_archDetect(),
            $this->_chainParams(
                array_merge(
                    [
                        'param sessionJoin 1',
                        // iPXE keeps these set after the initial login, so
                        // every hop back into this flow stays
                        // authenticated. Without them the follow-up request
                        // arrived anonymous and the session lookup ran with
                        // no idea who was asking.
                        'param username ${username}',
                        'param password ${password}',
                    ],
                    $extraParams
                ),
                true,
                true
            )
        );
        $this->_parseMe($Send);
    }
    /**
     * Sends the operator back to the session name prompt.
     *
     * @param array $pre lines emitted before the prompt
     *
     * @return void
     */
    private function _sessRename($pre = [])
    {
        $this->_sessChain(
            array_merge(
                $pre,
                [
                    'echo -n Please enter the session name to join > ',
                    'read sessname',
                ]
            ),
            ['param sessname ${sessname}']
        );
    }
    /**
     * Creates a named multicast session from a booting machine.
     *
     * Reached when the operator answered the size and wait prompts after
     * naming a session that does not exist yet. Both answers are required:
     * sessclients is what lets anyone else join the session by name and
     * what udp-sender holds for, and the wait is the window in which they
     * can do it.
     *
     * @return void
     */
    /**
     * Tells the operator a seeded task type is missing, on screen.
     *
     * The three createImagePackage() callers below fetch a task type by its
     * seeded id. getItem() answers null when the row is gone, where indiv()
     * used to reach breakHead()'s exit -- which on a boot request truncates
     * the iPXE script mid-stream, so the machine drops to a bare prompt with
     * nothing said about why. See ADR 0011.
     *
     * @param int $id The task type id that could not be loaded.
     *
     * @return void
     */
    private function _noTaskType($id)
    {
        $this->_endPinRow(Audit::FAILED, '');
        $this->_say(
            'fail',
            [
                '#!ipxe',
                sprintf(
                    'echo Task type %d is missing from this server.',
                    $id
                ),
            ],
            5,
            false
        );
    }
    /**
     * The multicast session name typed at the iPXE prompt.
     *
     * Read from the iPXE body, because iPXE sends "+" unescaped and PHP would
     * read it as a space (#2445). Trimmed and NUL-stripped, as the
     * boot-sanitized requestParam() read it before.
     *
     * @return string
     */
    private static function _sessName()
    {
        return trim(
            str_replace("\0", '', (string)IpxeForm::param('sessname', ''))
        );
    }
    /**
     * Creates a multicast session from the console, or joins one by name.
     *
     * @param int|null $userID the account that signed in at the menu, for
     *                         the image scope checks (#2641). Null skips them.
     *
     * @return void
     */
    public function sesscreate($userID = null)
    {
        $sessname = self::_sessName();
        $expected = (int)self::requestParam('sessclients');
        $minutes = self::hasRequestParam('sessminutes')
            ? (int)self::requestParam('sessminutes')
            : 0;
        if ('' === $sessname || $expected < 1 || $minutes < 1) {
            $this->_sessRename();
            return;
        }
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            $this->_sessRename(
                [
                    'echo Only a registered host can create a session.',
                    'sleep 3',
                ]
            );
            return;
        }
        // The session multicasts the host's own image, so that image must be
        // in the signed-in account's scope, as for Deploy Image (#2641).
        $hostImage = (int)self::$Host->get('imageID');
        if (null !== $userID
            && $hostImage >= 1
            && !BootPin::imageInScope($hostImage, $userID)
        ) {
            $this->_say(
                'sessimageoutofscope',
                ['echo That image is not in a site this account manages.']
            );
            return;
        }
        // createImagePackage() joins an existing session with this name if
        // it finds one, and that session carries its own image.
        if ($this->_refuseSessionNameOutOfScope($sessname, $userID)) {
            return;
        }
        // sesscheck() found no session of this name, so an archived one is
        // new. The operator asked for a new session, not for that one.
        if (MulticastSession::liveArchivedByName($sessname)) {
            $this->_sessFail(_('An archived multicast session has taken that name. Join it by its name or use another name.'));
            return;
        }
        $shutdown = self::_wantsShutdown(self::_extraArgs());
        $isdebug = self::_wantsDebug(self::_extraArgs());
        $tasktype = Route::getItem('tasktype', TaskType::MULTICAST);
        if (!$tasktype) {
            $this->_noTaskType(TaskType::MULTICAST);
            return;
        }
        try {
            self::$Host->createImagePackage(
                $tasktype,
                $sessname,
                $shutdown,
                $isdebug,
                -1,
                false,
                $this->_signedInName,
                '',
                true,
                true,
                false,
                false,
                $expected,
                $minutes * 60
            );
            $this->_chainBoot(false, true);
        } catch (\Exception $e) {
            $this->_sessError($e);
        }
    }
    /**
     * Refuses a join by name when a joinable session with that name carries
     * an image outside the account's site scope (#2641).
     *
     * Host::createImagePackage() joins by name inside the host's own storage
     * group. That is not always the session this menu found or showed, so
     * every joinable session with the name is checked. A session whose image
     * is gone (id 0) has no image to scope and is not refused. A session that
     * does not take the host is skipped: the join never picks it (#3535).
     *
     * @param string   $name   the session name the join uses
     * @param int|null $userID the signed-in account; null skips the check
     * @param int      $image  the image of the chosen session, checked too
     *
     * @return bool true when refused; the refusal is already printed
     */
    private function _refuseSessionNameOutOfScope($name, $userID, $image = 0)
    {
        if (null === $userID) {
            return false;
        }
        // In a list: a '%' in a plain value is a wildcard (#3431).
        $Sessions = Route::getList(
            'multicastsession',
            [
                'name' => [$name],
                'stateID' => self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                ),
            ]
        );
        $imageIDs = [$image];
        $hostID = (int)self::$Host->get('id');
        foreach ((array)$Sessions as $Session) {
            if ($hostID && !MulticastSession::acceptsHost((int)$Session->id, $hostID)) {
                continue;
            }
            $imageIDs[] = (int)(new MulticastSession($Session->id))
                ->getImage()
                ->get('id');
        }
        foreach (array_unique($imageIDs) as $imageID) {
            if ($imageID >= 1 && !BootPin::imageInScope($imageID, $userID)) {
                $this->_endPinRow(Audit::DENIED, 'the image is outside the requester site scope');
                $this->_say(
                    'sessimageoutofscope',
                    ['echo That session\'s image is not in a site this account manages.'],
                    15
                );
                return true;
            }
        }
        return false;
    }
    /**
     * Asks user what the name of the session is they want to join
     *
     * @return void
     */
    public function sessjoin()
    {
        // Same prompt and same chain as every other return into this flow,
        // which is what carries the credentials forward. The hand-rolled
        // block this replaced forwarded neither them nor sessionJoin, so
        // the name the operator typed came back to an anonymous request.
        $this->_sessRename();
    }
    /**
     * Makes a value safe to print on an iPXE `echo` line from a name.
     *
     * A session or image name is typed by whoever created it, so it is not
     * trusted: iPXE reads `&&` and `||` as command separators and `${...}`
     * as a setting, and a newline starts a new command. Whitelist, not
     * escape, for the reason _echoSafe() gives. Wider than _echoSafe(),
     * because a name has spaces and brackets in it.
     *
     * @param string $value the name
     *
     * @return string
     */
    private static function _nameSafe($value)
    {
        return substr(
            preg_replace('/[^A-Za-z0-9 ._()+,@-]/', '', (string)$value),
            0,
            64
        );
    }
    /**
     * The MAC the booting NIC posted, lower case, or an empty string.
     *
     * @return string
     */
    private static function _postedMac()
    {
        foreach (['macboot', 'mac0'] as $field) {
            $mac = trim((string)self::requestParam($field, ''));
            if ('' !== $mac) {
                return strtolower(explode('|', $mac)[0]);
            }
        }
        return '';
    }
    /**
     * Joins a multicast session by boot PIN (#2213).
     *
     * Two posts reach this. The first carries the PIN and sessionPinJoin and
     * is answered with a confirm menu: the session name, its image and what
     * happens after the deploy, so the technician sees what the PIN opens
     * before anything is created. The second carries sessionPinConfirm and
     * joins. Both resolve the PIN and re-verify everything, because the
     * confirm post is an ordinary POST that a client can send without ever
     * having seen the menu.
     *
     * The PIN is the only credential. Nothing here reads a username or a
     * password: the join runs as the administrator who requested the PIN,
     * who is checked again now, at use. A PIN is never printed back; it is
     * posted from the iPXE variable `bootpin`, which is cleared on every
     * refusal and before the join starts.
     *
     * @return void
     */
    public function bootPin()
    {
        // The image scope (#2213) has its own confirm and its own task, and
        // its own menu item to refuse an unregistered host against.
        if (self::hasRequestParam('imagePinDeploy')
            || self::hasRequestParam('imagePinConfirm')
        ) {
            $this->bootPinImage();
            return;
        }
        // The same rule as the join by name, against this item's own row,
        // and the PIN is looked up in the session scope only.
        $found = $this->_pinResolve(
            BootPin::SCOPE_SESSION,
            'fog.multijoinpin'
        );
        if (null === $found) {
            return;
        }
        // From here the hash matched, so every refusal is plain and is not
        // counted as a wrong PIN: the technician typed the right digits.
        list($row, $mac) = $found;
        list($requester, $session) = $this->_pinParties($row);
        // A PIN acts with its requester's authority, so a disabled
        // requester's PIN stops with the account (#3158 U5a). The
        // technician reads the message a lost permission shows.
        if ($requester->isValid() && $requester->isDisabled()) {
            $this->_pinRefused(
                $row,
                $mac,
                'requester account is disabled',
                'The account that requested this PIN may no longer start '
                . 'multicast tasks.'
            );
            return;
        }
        if (!$requester->isValid()
            || $requester->isAPIOnly()
            || !$requester->can('task.task')
            || !Authorization::canTaskType(
                TaskType::MULTICAST,
                (int)$requester->get('id')
            )
        ) {
            $this->_pinRefused(
                $row,
                $mac,
                'requester lost permission to start multicast tasks',
                'The account that requested this PIN may no longer start '
                . 'multicast tasks.'
            );
            return;
        }
        if (!BootPin::sessionOpen($session)) {
            $this->_pinRefused(
                $row,
                $mac,
                'session not joinable',
                'That session can no longer be joined.'
            );
            return;
        }
        // The PIN carries the requester's rights, so the host must be in the
        // requester's site scope, as for the console login (#2641). Before
        // the confirm menu, the audit row and any join.
        if ($this->_hostOutOfScope((int)$requester->get('id'))) {
            $this->_pinRefused(
                $row,
                $mac,
                'host outside the requester site scope',
                'This host is not in a site this account manages.'
            );
            return;
        }
        if (self::$Host->isValid()
            && !MulticastSession::acceptsHost(
                (int)$session->get('id'),
                (int)self::$Host->get('id')
            )
        ) {
            $this->_pinRefused(
                $row,
                $mac,
                'session of another site',
                'That session belongs to another site.'
            );
            return;
        }
        if (!self::hasRequestParam('sessionPinConfirm')
            || !self::requestParam('sessionPinConfirm')
        ) {
            $this->_pinConfirm($session);
            return;
        }
        // Before the join: the change log rows of the task and of the join
        // attach to this row. multijoin() writes how the join ended.
        BootPin::audit(
            Audit::BOOTPIN_USED,
            BootPin::SCOPE_SESSION,
            (int)$row['targetID'],
            sprintf('pin=%d matched, join requested by host mac=%s', $row['id'], $mac),
            [
                'createdBy' => (string)$requester->get('name'),
                'authSource' => 'boot-pin'
            ]
        );
        $this->_pinRow = [Audit::current(), $row['id'], $mac, 'join', ''];
        // The PIN has done its job; do not leave it in the iPXE variables
        // for the rest of the boot.
        $this->_parseMe(['clearpin' => ['clear bootpin']]);
        try {
            // The session's image must be in the requester's scope, as for a
            // join at the menu (#2641): the PIN carries that account's rights.
            $this->multijoin(
                (int)$row['targetID'],
                (string)$requester->get('name'),
                (int)$requester->get('id')
            );
        } catch (\Throwable $e) {
            $this->_sessError($e);
        }
    }
    /**
     * Loads the two records a matched PIN stands for.
     *
     * Its own method so a test can hand bootPin() a requester and a session
     * without a database behind the models.
     *
     * @param array $row the resolved PIN row
     *
     * @return array the requesting User, then the MulticastSession
     */
    protected function _pinParties(array $row)
    {
        return [
            new User($row['userID']),
            new MulticastSession($row['targetID'])
        ];
    }
    /**
     * Reads the posted PIN and resolves it in one scope.
     *
     * The part both scopes share, so the lockout cannot differ between them:
     * the item is refused for a host that may not see it, an empty entry is
     * a slip and is not counted, a locked key is answered before the PIN is
     * looked at, and a wrong PIN is counted. Each of those says so on the
     * screen and audits it, and returns null.
     *
     * @param string $scope    the BootPin scope the PIN must have
     * @param string $itemName the pxemenuoptions name of the menu item
     *
     * @return array|null the resolved PIN row and the MAC posted, or null
     *                    when this has already answered the client
     */
    private function _pinResolve($scope, $itemName)
    {
        // The same rule as the matching item, against its own row. Refused
        // before the PIN is looked at, so a host that may not see the item
        // cannot use it to guess.
        if ($this->_refuseNotVisible($itemName)
            || $this->_refuseUnregistered($itemName)
        ) {
            return null;
        }
        // The menu gate of the item, before the PIN is looked at (#2254).
        if ($this->_refuseMenuPassword($itemName)) {
            return null;
        }
        $pin = trim((string)self::requestParam('bootpin', ''));
        if ('' === $pin) {
            // An empty entry is a slip of the Enter key, not a guess. It
            // cannot match a PIN, so it is not counted.
            $this->_say(
                'bootpinempty',
                ['echo Enter the PIN.', 'clear bootpin']
            );
            return null;
        }
        $mac = self::_postedMac();
        $found = BootPin::resolve(
            $pin,
            $scope,
            self::$remoteaddr,
            $mac
        );
        if ('locked' === $found['result']) {
            BootPin::audit(
                Audit::BOOTPIN_REJECTED,
                $scope,
                0,
                sprintf('locked out: %s, mac=%s', $found['key'], $mac),
                [
                    'outcome' => Audit::DENIED,
                    'authSource' => 'boot-pin'
                ]
            );
            $this->_say(
                'bootpinlocked',
                [
                    'echo Too many wrong PINs. Wait a few minutes and try again.',
                    'clear bootpin'
                ],
                5
            );
            return null;
        }
        if ('ok' !== $found['result']) {
            BootPin::audit(
                Audit::BOOTPIN_REJECTED,
                $scope,
                0,
                sprintf('wrong PIN, mac=%s', $mac),
                [
                    'outcome' => Audit::DENIED,
                    'authSource' => 'boot-pin'
                ]
            );
            $this->_say(
                'bootpinwrong',
                ['echo That PIN is not valid.', 'clear bootpin']
            );
            return null;
        }
        return [$found['pin'], $mac];
    }
    /**
     * Refuses a PIN that matched, says why on screen, and audits it.
     *
     * @param array  $row    the resolved PIN row
     * @param string $mac    the MAC the client posted
     * @param string $reason what the audit row says
     * @param string $screen what the client screen says
     * @param string $scope  the scope of the PIN
     *
     * @return void
     */
    private function _pinRefused(
        $row,
        $mac,
        $reason,
        $screen,
        $scope = BootPin::SCOPE_SESSION
    ) {
        BootPin::audit(
            Audit::BOOTPIN_REJECTED,
            $scope,
            (int)$row['targetID'],
            sprintf(
                'pin=%d matched but refused: %s; not counted as a wrong PIN; mac=%s',
                $row['id'],
                $reason,
                $mac
            ),
            [
                'outcome' => Audit::DENIED,
                'authSource' => 'boot-pin'
            ]
        );
        $this->_say(
            'bootpinrefused',
            ["echo $screen", 'clear bootpin'],
            5
        );
    }
    /**
     * What a session sends: its image, and the generation of an archived one.
     *
     * @param MulticastSession $session the session
     *
     * @return string
     */
    private static function _sessionImageText(MulticastSession $session)
    {
        $generation = $session->archiveGeneration();
        return 'Image: ' . self::_nameSafe($session->getImage()->get('name'))
            . (null === $generation ? '' : ", archived generation $generation");
    }
    /**
     * Shows what a PIN opens and asks the technician to confirm.
     *
     * "Join" posts the PIN again with sessionPinConfirm. "Back" clears the
     * PIN and posts the boot menu request with no PIN, which draws the menu.
     *
     * @param MulticastSession $session the session the PIN opens
     *
     * @return void
     */
    private function _pinConfirm(MulticastSession $session)
    {
        $shutdown = (bool)$session->get('shutdown')
            || self::_wantsShutdown(self::_extraArgs());
        // The facts are menu items, not echo lines: `menu` clears the screen
        // on a real client, so anything echoed before it is never seen. An
        // `item --gap` line is drawn inside the menu and cannot be chosen.
        $Send['bootpinconfirm'] = array_merge(
            self::_archDetect(),
            MenuBackground::current()->titleLines('Join this multicast session?'),
            [
                'item --gap Multicast session: '
                . self::_nameSafe($session->get('name')),
                'item --gap ' . self::_sessionImageText($session),
                'item --gap After the deploy: '
                . ($shutdown ? 'Shutdown' : 'Reboot'),
                'item --gap',
                'item --key j pinjoin Join',
                'item --key b pinback Back',
                'choose --default pinjoin pinchoice || goto pinback',
                'goto ${pinchoice}',
                ':pinjoin',
            ],
            $this->_chainParams(
                [
                    'param bootpin ${bootpin}',
                    'param sessionPinConfirm 1',
                ],
                false
            ),
            [
                'goto bootme',
                ':pinback',
                'clear bootpin',
            ],
            $this->_chainParams([], false),
            [
                ...$this->_bootmeLabels(),
                // The PIN session join makes a tasking: the main server does.
                $this->_bootChain(true),
            ]
        );
        $this->_parseMe($Send);
    }
    /**
     * Deploys one image by boot PIN (#2213).
     *
     * Two posts reach this, as for a session PIN. The first carries the PIN
     * and imagePinDeploy and is answered with a confirm menu: the image, its
     * OS and what happens after the deploy. The second carries imagePinConfirm
     * and makes the task. Both resolve the PIN and re-verify everything,
     * because the confirm post is an ordinary POST that a client can send
     * without ever having seen the menu.
     *
     * An unattended PIN (#2639) makes the task on the first post, with no
     * confirm menu. Every check before the menu still runs first.
     *
     * The PIN is the only credential, and the task runs as the administrator
     * who requested it, who is checked again now. The host's own assigned
     * image is not changed: the task carries the PIN's image.
     *
     * @return void
     */
    public function bootPinImage()
    {
        $found = $this->_pinResolve(BootPin::SCOPE_IMAGE, 'fog.deployimagepin');
        if (null === $found) {
            return;
        }
        // From here the hash matched, so every refusal is plain and is not
        // counted as a wrong PIN.
        list($row, $mac) = $found;
        list($requester, $image) = $this->_pinImageParties($row);
        // A disabled requester's PIN stops with the account (#3158 U5a).
        if ($requester->isValid() && $requester->isDisabled()) {
            $this->_pinRefused(
                $row,
                $mac,
                'requester account is disabled',
                'The account that requested this PIN may no longer start '
                . 'deploy tasks.',
                BootPin::SCOPE_IMAGE
            );
            return;
        }
        if (!$requester->isValid()
            || $requester->isAPIOnly()
            || !$requester->can('task.task')
            || !Authorization::canTaskType(
                TaskType::DEPLOY,
                (int)$requester->get('id')
            )
        ) {
            $this->_pinRefused(
                $row,
                $mac,
                'requester lost permission to start deploy tasks',
                'The account that requested this PIN may no longer start '
                . 'deploy tasks.',
                BootPin::SCOPE_IMAGE
            );
            return;
        }
        $gone = '';
        if (!$image->isValid()) {
            $gone = 'image no longer exists';
        } elseif (!$image->get('isEnabled')) {
            $gone = 'image not enabled';
        } elseif (!BootPin::imageInScope(
            (int)$row['targetID'],
            (int)$requester->get('id')
        )) {
            $gone = 'image outside the requester site scope';
        }
        if ('' !== $gone) {
            $this->_pinRefused(
                $row,
                $mac,
                $gone,
                'That image is no longer available.',
                BootPin::SCOPE_IMAGE
            );
            return;
        }
        // The same host check as the console login (#2641), before the
        // confirm menu and before any task.
        if ($this->_hostOutOfScope((int)$requester->get('id'))) {
            $this->_pinRefused(
                $row,
                $mac,
                'host outside the requester site scope',
                'This host is not in a site this account manages.',
                BootPin::SCOPE_IMAGE
            );
            return;
        }
        // An unattended PIN (#2639) skips the confirm menu, as a posted
        // imagePinConfirm=1 does. Only here, after every check above has
        // passed. The flag comes from the stored row that _pinResolve()
        // returned, never from a request parameter.
        $unattended = 1 === (int)($row['unattended'] ?? 0);
        $generation = null;
        if (self::hasRequestParam('archiveGeneration')) {
            try {
                if ($unattended && 'current' !== self::requestParam('archiveGeneration')) {
                    throw new DeployRefused(_('An unattended PIN deploys the current image'));
                }
                $generation = $this->_pxeArchiveGeneration($image);
            } catch (\Exception $error) {
                $this->_pxeArchiveRefusal($error);
                return;
            }
        }
        if (!$unattended
            && (!self::hasRequestParam('imagePinConfirm')
            || !self::requestParam('imagePinConfirm'))
        ) {
            if ($this->_pxeArchiveMenu($image, [
                'param bootpin ${bootpin}',
                'param imagePinConfirm 1',
            ], [
                'item --gap OS: ' . self::_nameSafe($image->getOS()->get('name')),
                'item --gap After the deploy: ' . (self::_wantsShutdown(self::_extraArgs()) ? 'Shutdown' : 'Reboot'),
            ])) {
                return;
            }
            $this->_pinImageConfirm($image);
            return;
        }
        // Before the deploy: the change log rows of the task attach to this
        // row. The deploy can still refuse or fail, so the row says only that
        // it was asked for until _endPinRow() writes how it ended.
        $suffix = $unattended ? ' unattended=1' : '';
        BootPin::audit(
            Audit::BOOTPIN_USED,
            BootPin::SCOPE_IMAGE,
            (int)$row['targetID'],
            sprintf('pin=%d matched, deploy requested by host mac=%s', $row['id'], $mac)
            . $suffix,
            [
                'createdBy' => (string)$requester->get('name'),
                'authSource' => 'boot-pin'
            ]
        );
        $this->_pinRow = [Audit::current(), $row['id'], $mac, 'deploy', $suffix];
        // The PIN has done its job; do not leave it in the iPXE variables
        // for the rest of the boot.
        $this->_parseMe(['clearpin' => ['clear bootpin']]);
        try {
            if (null !== $generation) {
                $this->_startPxeArchive($image, $generation, (string)$requester->get('name'));
                return;
            }
            // An unattended PIN never asks for the target disk (#2640): nobody
            // is at the console to answer, and the menu would time out.
            $this->deployImagePin(
                $image,
                (string)$requester->get('name'),
                !$unattended
            );
        } finally {
            // No path said that a task exists, so the row must not read as a
            // deploy. Does nothing when the result is already written.
            $this->_endPinRow(Audit::FAILED, '');
        }
    }
    /**
     * Loads the two records a matched image PIN stands for.
     *
     * Its own method so a test can hand bootPinImage() a requester and an
     * image without a database behind the models.
     *
     * @param array $row the resolved PIN row
     *
     * @return array the requesting User, then the Image
     */
    protected function _pinImageParties(array $row)
    {
        return [
            new User($row['userID']),
            new Image($row['targetID'])
        ];
    }
    /**
     * The task type row, by id. Its own method so a test can hand one in.
     *
     * Route::getItem() runs the whole router query path (getIds(), indiv(),
     * the site-scope hooks), which the fake database of the boot PIN menu
     * test does not model. The other getItem('tasktype') callers in this
     * class are not covered by a test that runs them, so they need no seam.
     * This caller does, because the image PIN test drives it end to end.
     *
     * @param int $id the task type id
     *
     * @return object|null
     */
    protected function _taskTypeItem($id)
    {
        return Route::getItem('tasktype', $id);
    }
    /**
     * Makes the Deploy task for a host that used an image PIN.
     *
     * Not setTasking(): that sets the host's own imageID. Here the host is
     * untouched and createImagePackage() is told which image the task
     * carries. A host that is not registered, or is pending, is imaged the
     * way Deploy Image images it, through falseTasking().
     *
     * @param Image  $Image    the image the PIN names
     * @param string $username the administrator who requested the PIN, and
     *                         the owner of the task
     * @param bool   $askDisk  false for an unattended PIN: the deploy never
     *                         asks for the target disk (#2640)
     *
     * @return void
     */
    public function deployImagePin(Image $Image, $username, $askDisk = true)
    {
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            try {
                $this->falseTasking('', $Image, $username, $askDisk);
            } catch (\Throwable $e) {
                // For example a storage group with no node.
                $this->_sessError($e);
            }
            return;
        }
        $shutdown = self::_wantsShutdown(self::_extraArgs());
        $isdebug = self::_wantsDebug(self::_extraArgs());
        try {
            $tasktype = $this->_taskTypeItem(TaskType::DEPLOY);
            if (!$tasktype) {
                $this->_noTaskType(TaskType::DEPLOY);
                return;
            }
            self::$Host->createImagePackage(
                $tasktype,
                'AutoRegTask',
                $shutdown,
                $isdebug,
                -1,
                false,
                (string)$username,
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                NodeAddress::FAMILY_AUTO,
                0,
                (int)$Image->get('id'),
                $askDisk ? $this->_consoleDiskSelect($Image) : 0
            );
            $this->_endPinRow(Audit::ALLOWED, 'used to deploy by host');
            $this->_chainBoot(false, true);
        } catch (\Exception $e) {
            $this->_endPinRow(
                DeployRefused::isRefusal($e) ? Audit::DENIED : Audit::FAILED,
                $e->getMessage()
            );
            // The message can carry the image name, which the PIN chose.
            // _setSafe(), not _nameSafe(): strip iPXE syntax only, so the
            // technician still reads the whole message (colons, accents).
            $this->_say(
                'fail',
                [
                    '#!ipxe',
                    sprintf('echo %s', self::_setSafe(self::_failText($e))),
                ],
                3,
                false
            );
        }
    }
    /**
     * The disk-select mode of a boot-menu Deploy Image for a registered
     * host (#2640).
     *
     * 2 (FOS or the WinPE script asks for the target disk when several
     * qualify) when FOG_DISKSELECT_CONSOLE is on, the image is not a
     * multiple-disk (mpa) image, and the host has no Host Primary Disk. A
     * Host Primary Disk is an explicit admin choice and wins; FOS and the
     * WinPE script also skip the menu then. Otherwise 0.
     *
     * @param Image $Image the image the task deploys
     *
     * @return int 0 or 2
     */
    private function _consoleDiskSelect(Image $Image)
    {
        if (1 !== (int)self::getSetting('FOG_DISKSELECT_CONSOLE')
            || 'mpa' === $Image->getImageType()->get('type')
            || '' !== trim((string)self::$Host->get('kernelDevice'))
        ) {
            return 0;
        }
        return 2;
    }
    /**
     * Shows what an image PIN deploys and asks the technician to confirm.
     *
     * "Deploy" posts the PIN again with imagePinConfirm. "Back" clears the PIN
     * and posts the boot menu request with no PIN, which draws the menu.
     *
     * @param Image $image the image the PIN names
     *
     * @return void
     */
    private function _pinImageConfirm(Image $image)
    {
        $shutdown = self::_wantsShutdown(self::_extraArgs());
        // The facts are menu items, not echo lines, for the reason
        // _pinConfirm() gives: `menu` clears the screen.
        $Send['bootpinimageconfirm'] = array_merge(
            self::_archDetect(),
            MenuBackground::current()->titleLines('Deploy this image?'),
            [
                'item --gap Image: '
                . self::_nameSafe($image->get('name')),
                'item --gap OS: '
                . self::_nameSafe($image->getOS()->get('name')),
                'item --gap After the deploy: '
                . ($shutdown ? 'Shutdown' : 'Reboot'),
                'item --gap',
                'item --key d pindeploy Deploy',
                'item --key b pinback Back',
                'choose --default pindeploy pinchoice || goto pinback',
                'goto ${pinchoice}',
                ':pindeploy',
            ],
            $this->_chainParams(
                [
                    'param bootpin ${bootpin}',
                    'param imagePinConfirm 1',
                ],
                false
            ),
            [
                'goto bootme',
                ':pinback',
                'clear bootpin',
            ],
            $this->_chainParams([], false),
            [
                ...$this->_bootmeLabels(),
                // The PIN deploy makes a tasking: the main server does.
                $this->_bootChain(true),
            ]
        );
        $this->_parseMe($Send);
    }
    /**
     * False taskings are taskings for hosts that may not be
     * registered to the FOG Server.  This function allows actions
     * still occur
     *
     * @param mixed       $mc       If the task is a multicast or not
     * @param mixed       $Image    The image to use for this false tasking
     * @param string|null $username Who the task is for. Null takes the
     *                              account that signed in at the menu. A boot
     *                              PIN has no sign-in, and passes the account
     *                              that requested the PIN.
     * @param bool        $askDisk  false for an unattended Boot PIN: the
     *                              deploy never asks for the target disk
     *                              (#2640)
     *
     * @return bool|null false when it was refused, null while the archived
     *                   generation is being prepared
     */
    public function falseTasking(
        $mc = false,
        $Image = false,
        $username = null,
        $askDisk = true
    ) {
        /** @var Host|null $host */
        $host = self::$Host;
        if ($host && $host->isMaintenanceOnly()) {
            $this->_endPinRow(Audit::DENIED, 'This host is reserved for firmware maintenance.');
            $this->_say('maintenanceonly', ['echo This host is reserved for firmware maintenance.']);
            return false;
        }
        if (!$host || !$host->isValid() || $host->get('pending')) {
            $reason = self::_hostlessFirmwareRefusal();
            if ('' !== $reason) {
                $this->_printDeployRefused($reason);
                return false;
            }
        }
        $this->_kernel = str_replace(
            $this->_storage,
            '',
            $this->_kernel
        );
        $TaskType = new TaskType(1);
        $shutdown = $this->_shutdownAfter;
        if ($mc) {
            $Image = $mc->getImage();
            $TaskType = new TaskType(8);
            $shutdown = (bool)$mc->get('shutdown');
        }
        $archive = null;
        if ($mc && null !== $mc->archiveGeneration()) {
            if (!$mc->isJoinable()) {
                $this->_printDeployRefused(_('That session can no longer be joined'));
                return false;
            }
            try {
                // A pending host has a row, so its architecture is known.
                if (self::$Host->isValid()) {
                    self::$Host->assertCanRunSession($mc);
                }
                $archive = $mc->archivedSource();
            } catch (ArchivePreparing $error) {
                $this->_endPinRow(
                    Audit::ALLOWED,
                    'matched but the host has not joined yet: the archived generation is being prepared;'
                );
                $this->_printArchivePreparing($error->getMessage());
                return null;
            } catch (DeployRefused $error) {
                $this->_printDeployRefused($error->getMessage());
                return false;
            }
        }
        // The task of an edition names the image that holds its file (#3571).
        $edition = [];
        if (!$mc && $Image instanceof Image) {
            try {
                $edition = WimEdition::forTask($Image);
            } catch (DeployRefused $error) {
                $this->_printDeployRefused($error->getMessage());
                return false;
            }
            $Image = $edition['image'];
            unset($edition['image']);
        }
        // A login or a boot PIN lets a WIM image pass here with no registered
        // host: its boot token authorizes the task (#3576). A deploy by
        // hardware model has neither, so the creation rule refuses it.
        $reason = null !== $archive ? '' : ImagingEngine::taskRefusal(
            $Image,
            (int)$TaskType->get('id'),
            (bool)$mc,
            false,
            false,
            (bool)$TaskType->isCapture(),
            !$mc && !$this->_requireToken
        );
        if ('' !== $reason) {
            $this->_printDeployRefused($reason);
            return false;
        }
        $serviceNames = [
            'FOG_DISABLE_CHKDSK',
            'FOG_DISK_HEALTH_CHECK',
            'FOG_DISKSELECT_CONSOLE',
            'FOG_KERNEL_ARGS',
            'FOG_KERNEL_DEBUG',
            'FOG_MULTICAST_RENDEZVOUS',
            'FOG_NONREG_DEVICE'
        ];
        list(
            $chkdsk,
            $diskcheck,
            $diskselConsole,
            $kargs,
            $kdebug,
            $mcastrdv,
            $nondev
        ) = self::getSetting($serviceNames);
        // The session flag, or the hardware model flag (#3584), is the task's
        // own flag: BootToken::issue() copies it to the task, and an admin can
        // change it while the task runs. The other sources are fixed at boot,
        // so FOS must keep the kernel line for them (#2286).
        // The shutdown=1 token has these sources: that flag, the task type
        // and extraargs. FOG_KERNEL_ARGS is on the line as itself.
        $taskShutdown = $shutdown;
        $shutdown = $shutdown
            || self::_wantsShutdown($TaskType->get('kernelArgs'))
            || self::_wantsShutdown(self::_extraArgs());
        // The kernel line gets the host's kernel arguments whenever the host
        // is valid (see the _kernel build), for example a pending host that
        // takes Quick Image or joins a session. They are fixed at boot too.
        $hostArgs = self::$Host->isValid() ? (string)self::$Host->get('kernelArgs') : '';
        $shutdownForced = self::_shutdownForced(
            $TaskType->get('kernelArgs'),
            self::_extraArgs(),
            $kargs,
            $hostArgs
        );
        $StorageGroup = $Image->getStorageGroup();
        $StorageNode = null;
        // A multicast join streams from the master of the session's own
        // group, where its sender runs (#2429). FOS
        // reads the image's partition files from `storage=`, and takes the
        // rendezvous address from `storageip=` unless `mcastrdv=` is set
        // (funcs.sh, writeImage()), while the sender runs on that master. A
        // session saved with no valid group falls back to the image's.
        if ($mc) {
            $sessionGroup = new StorageGroup($mc->get('storagegroupID'));
            if ($sessionGroup->isValid()) {
                $StorageGroup = $sessionGroup;
            }
        }
        // A unicast deploy takes the least-loaded site node of its client's
        // network scope, as getTasking() does, and its group with it: the
        // boot token below records the node's own group. No overflow step
        // here, as before. This path has no Task yet, so it cannot call
        // BootMenuBase::scopeNodeFor(); its `!$mc` gate is the same rule
        // for a boot that is always an imaging deploy.
        if (null !== $archive) {
            $StorageNode = $mc->siteNode();
            if (null === $StorageNode) {
                $this->_printDeployRefused(_('The multicast sender is unavailable'));
                return false;
            }
        }
        if (!$mc) {
            $scopeHit = self::scopeNode(
                $Image,
                (string)self::$remoteaddr,
                [],
                null,
                self::$Host,
                false,
                true
            );
            if ($scopeHit) {
                list($StorageGroup, $StorageNode) = $scopeHit;
            }
        }
        try {
            if (!$StorageNode) {
                $StorageNode = $mc
                    ? $StorageGroup->getMasterStorageNode()
                    : $StorageGroup->getOptimalStorageNode(
                        (int)$Image->get('id')
                    );
            }
            // The hand-off (#2429): last, on the node the boot token and the
            // kernel line below give to FOS. This path has no Task yet.
            if (null === $archive) {
                DeployPolicy::assertNodeVerified($Image, $StorageNode, (bool)$mc);
            }
        } catch (DeployRefused $e) {
            $this->_printDeployRefused($e->getMessage());
            return false;
        }
        try {
            $storageRoot = $archive['root'] ?? StoragePaths::resolve(
                $Image,
                $StorageNode,
                FosTlsPin::ownsHost((string)$StorageNode->get('ip'))
            )['path'];
        } catch (\PDOException $error) {
            self::logFault($error->getMessage());
            $this->_printDeployRefused(_('The server could not resolve the image storage.'));
            return false;
        } catch (\RuntimeException $error) {
            $this->_printDeployRefused(StoragePaths::screenText($error, $StorageNode));
            return false;
        }
        // #2640: ask for the target disk when several qualify. Not on a
        // multicast join or an mpa image, not for an unattended Boot PIN, and
        // not when FOG_NONREG_DEVICE names the disk: that is the admin's
        // explicit choice.
        $askForDisk = $askDisk
            && !$mc
            && 1 === (int)$diskselConsole
            && 'mpa' !== $Image->getImageType()->get('type')
            && !$nondev;
        $createdBy = null === $username
            ? $this->_signedInName
            : (string)$username;
        // The creation rule let this WIM image through, and FOS cannot run
        // it. Not for a session: an archived one follows its own settings, and
        // the image can have another engine now.
        if (!$mc && ImagingEngine::WIM === $Image->get('engine')) {
            return $this->_wimFalseTasking(
                $TaskType,
                $Image,
                $StorageNode,
                $createdBy,
                $shutdown || $shutdownForced,
                ['diskselect' => $askForDisk ? 2 : 0] + $edition,
                implode(' ', [$TaskType->get('kernelArgs'), self::_extraArgs(), $kargs, $hostArgs])
            );
        }
        $osid = $Image->get('osID');
        $osfamily = $Image->getOSFamily();
        // A multicast session sent in one IP family (#2152): storage=,
        // storageip=, ftp= and the rendezvous check all use the node's
        // literal of that family. Auto keeps the primary address. With no
        // session, it is the node's address in the client's network (#4182).
        try {
            $storageip = $mc
                ? self::sessionNodeAddress(
                    $StorageNode->get('id'),
                    $StorageNode->get('ip'),
                    $mc->get('family')
                )
                : self::nodeAddressForClient(
                    (int)$StorageNode->get('id'),
                    (string)$StorageNode->get('ip'),
                    (string)self::$remoteaddr
                );
        } catch (\Exception $e) {
            // The message can name a node or session; strip iPXE syntax so
            // it stays one echo line, as the deploy error paths do.
            $this->_refusedReason = (string)$e->getMessage();
            $this->_endPinRow(Audit::DENIED, $e->getMessage());
            $this->_say('mcfamilyfail', ['echo ' . self::_setSafe($e->getMessage())], 15);
            return false;
        }
        // The host is bracketed after escapeshellcmd(), which would put a
        // backslash before each bracket. A name or IPv4 address is unchanged.
        $storage = self::urlHost(
            escapeshellcmd(trim($storageip))
        ) . escapeshellcmd(
            sprintf(
                ':/%s/%s',
                trim($storageRoot, '/'),
                ''
            )
        );
        $mcastrdv = self::mcastRdvForNode($mcastrdv, $storageip);
        // As taskKernelArgs() and the sender decide it.
        if (null !== $archive && $mc->skipsRendezvous()) {
            $mcastrdv = '';
        }
        $img = escapeshellcmd($archive['path'] ?? $Image->get('path'));
        $imgFormat = (int)$Image->get('format');
        $imgType = self::typeCode($Image->getImageType()->get('type'));
        $imgPartitionType = self::typeCode($Image->getPartitionType());
        if (null !== $archive) {
            $values = self::imageValues($Image, $archive['settings'], self::getSetting('FOG_PIGZ_COMP'));
            list($imgFormat, $imgType, $imgPartitionType, $osid, $osfamily) = $values;
        }
        $imgid = $Image->get('id');
        $chkdsk = self::chkdskFlag($chkdsk);
        $ftp = $storageip;
        $port = ($mc ? $mc->get('port') : null);
        // A false tasking is by definition a machine that may not be
        // registered, and getHostItem() leaves an invalid Host(0) rather
        // than null, so isValid() is the test for which side to take.
        //
        // The unregistered side is the one that matters here, because it is
        // the ONLY side setTasking() reaches -- it calls falseTasking()
        // precisely when the host is invalid. It reads self::$requestMacs
        // rather than a 'mac' request field: the iPXE menu posts
        // mac0/macboot/mac1..mac7 and NEVER a field spelt 'mac', so reading
        // one left the argument just as empty as the missing assignment this
        // replaced (GH-1767). getHostItem() has already merged and
        // normalized every one of those fields, which makes it the only
        // place the address is actually available here.
        //
        // One address, not the merged list: FOS parses /proc/cmdline with
        // `eval "export ${var}"` (funcs.sh), so a '|'-joined value would be
        // read as a pipeline rather than as a value.
        //
        // The pending filter can drop every address. The task then takes the
        // first one the machine sent: a task with no address is one that no
        // later request of FOS can find, and FOS waits in line forever.
        $mac = self::$Host->isValid()
            ? (string) self::$Host->get('mac')
            : (string) (self::$requestMacs[0] ?? self::$postedMacs[0] ?? '');
        // A false tasking is a real hostless Task found by a single-use
        // boot token, so FOS can report progress for it (forum 18086). It
        // comes before _printTasking() because that call may end the
        // request. null means the task could not be saved: a deploy boots
        // as it did before this existed, with no token and no report. A
        // multicast join does not: the session does not count that machine.
        $fogtoken = BootToken::issue(
            $TaskType,
            $Image,
            $StorageNode,
            $mac,
            $createdBy,
            $mc ?: null,
            // The first IP that boots the task owns its FOS secrets (#2607).
            (string)self::$remoteaddr,
            $taskShutdown
        );
        if ($mc && null === $fogtoken) {
            $this->_sessFail(_('Failed to join the multicast session'), Audit::FAILED);
            return false;
        }
        // A deploy with no login never boots without a token (#3584).
        if ($this->_requireToken && null === $fogtoken) {
            $this->_printDeployRefused(_('The deploy task could not be saved.'));
            return false;
        }
        $this->_endPinRow(Audit::ALLOWED, 'joined by host');
        $kernelArgsArray = [
            "mac=$mac",
            "ftp=$ftp",
            "storage=$storage",
            "fosscripts=" . (int)$StorageNode->get('storagegroupID'),
            "storageip=$storageip",
            "osid=$osid",
            "osfamily=$osfamily",
            "irqpoll",
            "chkdsk=$chkdsk",
            "img=$img",
            "imgType=$imgType",
            "imgPartitionType=$imgPartitionType",
            "imgid=$imgid",
            "imgFormat=$imgFormat",
            [
                'value' => 'shutdown=1',
                'active' => $shutdown
            ],
            [
                'value' => 'shutdownforced=1',
                'active' => $shutdownForced
            ],
            [
                'value' => "mcastrdv=$mcastrdv",
                'active' => !empty($mcastrdv)
            ],
            [
                'value' => "hostless=1",
                // A pending host has a row but cannot check in as a host, so
                // it images as an unregistered one.
                'active' => !self::$Host
                    || !self::$Host->isValid()
                    || self::$Host->get('pending'),
            ],
            [
                'value' => "fogtoken=$fogtoken",
                'active' => null !== $fogtoken,
            ],
            [
                'value' => "port=$port mc=yes",
                'active' => $mc,
            ],
            [
                // FOS sizes udp-receiver's --start-timeout from this.
                'value' => sprintf(
                    'mcastMaxWait=%d',
                    $mc ? $mc->maxwaitMinutes() : 0
                ),
                'active' => (bool)$mc,
            ],
            [
                // A false tasking is always a deploy (type 1 or 8), so only
                // the setting decides (#2354).
                'value' => "diskcheck=$diskcheck",
                'active' => in_array($diskcheck, ['warn', 'block'], true),
            ],
            [
                // With FOG_NONREG_DEVICE, fdrive= below names the disk.
                'value' => 'diskselect=multi',
                'active' => $askForDisk,
            ],
            // A false tasking is always a deploy, alone or in a session.
            self::cleanBootEntriesArg($Image),
            self::cleanOrphanedBootEntriesArg($Image),
            self::fastStartupOffArg($Image),
            [
                'value' => 'debug',
                'active' => $kdebug,
            ],
            [
                'value' => 'fdrive='.$nondev,
                'active' => $nondev,
            ],
            $TaskType->get('kernelArgs'),
            $kargs
        ];
        if (null !== $archive) {
            $kernelArgsArray = array_merge(
                $kernelArgsArray,
                self::archiveArgs($storage, $storageip, $img, (int)$imgid, $values),
                [
                    "port=$port",
                    [
                        'value' => "mcastrdv=$mcastrdv",
                        'active' => !empty($mcastrdv)
                    ]
                ]
            );
        }
        $this->_printTasking($kernelArgsArray);
        return true;
    }
    /**
     * The first kernel argument that names the target disk, asks for it, or
     * stops for a person, '' when there is none.
     *
     * WinPE has no kernel line. A registered host gets these arguments in the
     * answer of service/hostinfo.php, but service/winpe/taskinfo.php does not
     * send them. The deploy would then erase a disk that the admin did not
     * choose, or not wait, so it is refused (#3576).
     *
     * @param string $args the kernel arguments of every source
     *
     * @return string
     */
    private static function _wimLostArgument(string $args): string
    {
        $found = preg_match(
            '#(?:^|\s)(fdrive|diskselect|isdebug(?==yes)|mode(?==(?:only)?debug))=\S#i',
            $args,
            $match
        );
        return 1 === $found ? strtolower($match[1]) : '';
    }
    /**
     * Boots WinPE for the WIM deploy of a computer with no host record
     * (#3576).
     *
     * The WinPE script finds its task by the boot token alone, so with no
     * saved token nothing boots. Every test runs before the task is made, so
     * a refusal leaves no task behind.
     *
     * A copy that waits for its verification is a plain refusal: the retry of
     * that wait screen loses the login and the image.
     *
     * @param TaskType    $TaskType    the task type, a unicast deploy
     * @param Image       $Image       the image that holds the file
     * @param StorageNode $StorageNode the node that serves it
     * @param string      $createdBy   the owner of the task
     * @param bool        $shutdown    shut down after the deploy. All of its
     *                                 sources: WinPE has no kernel line
     * @param array       $wim         the WIM fields of BootToken::issue()
     * @param string      $args        the kernel arguments of every source
     *
     * @return bool false when it was refused
     */
    private function _wimFalseTasking(
        TaskType $TaskType,
        Image $Image,
        StorageNode $StorageNode,
        string $createdBy,
        bool $shutdown,
        array $wim,
        string $args
    ): bool {
        $mac = self::_postedMac();
        $argument = self::_wimLostArgument($args);
        if ($this->_loginToMain()) {
            $reason = _('A WIM deploy to an unregistered computer must start from the main FOG server.');
        } elseif (1 !== preg_match('/\A[0-9a-f]{2}(:[0-9a-f]{2}){5}\z/', $mac)) {
            $reason = _('This computer sent no valid network address.');
        } elseif (self::_wantsDebug(self::_extraArgs())) {
            // The task has no debug flag, so the deploy would not stop for
            // the person before it erases the disk.
            $reason = _('WIM images support only deploy and capture tasks.');
        } elseif ('' !== $argument) {
            $reason = sprintf(
                // TRANSLATORS: %s is a kernel argument, for example fdrive.
                _('A WIM deploy to an unregistered computer cannot use the kernel argument %s. Register the computer, or remove the argument.'),
                $argument
            );
        } elseif (!$Image->get('isEnabled')) {
            // taskinfo.php would refuse it too, after WinPE has started.
            $reason = _('Image is not enabled');
        } else {
            $reason = $this->_winpeClientRefusal();
        }
        $winpe = '' === $reason ? $this->_winpeTaskRenderer() : null;
        if (null === $winpe) {
            $this->_printDeployRefused(
                '' !== $reason
                    ? $reason
                    : _('No complete WinPE media is set to "Use for WIM imaging".')
            );
            return false;
        }
        list($web, $pin) = $this->_winpeWeb();
        // The transport test compares the node with the one of the task.
        $reason = ImagingEngine::wimTransportRefusal(
            (new Task())->set('storagenodeID', (int)$StorageNode->get('id')),
            $TaskType,
            $Image,
            $StorageNode,
            $web,
            $pin
        );
        if ('' !== $reason) {
            $this->_printDeployRefused($reason);
            return false;
        }
        // No boot address: WinPE takes no FOS secrets, so the task is never
        // armed for them (#2607). The card that booted, not the first card of
        // the machine: WinPE does not send a card with no cable.
        $token = BootToken::issue(
            $TaskType,
            $Image,
            $StorageNode,
            $mac,
            $createdBy,
            null,
            '',
            $shutdown,
            $wim
        );
        if (null === $token) {
            $this->_printDeployRefused(_('The deploy task could not be saved.'));
            return false;
        }
        $this->_endPinRow(Audit::ALLOWED, 'joined by host');
        $winpe(false, [BootToken::FIELD => $token]);
        return true;
    }
    /**
     * Deploys the image of the hardware model of this machine (#3584).
     *
     * No login. Only an unregistered or pending machine is served: a
     * registered one is refused here even when it posts the request without
     * the menu entry. The model is matched from the SMBIOS strings the machine
     * posts, and the image must be an enabled image of that model. The pick
     * from a list posts the strings and the image id again, and both are
     * checked again: the posted id alone is never trusted. The task is the
     * hostless task of falseTasking(), so no host row is written.
     *
     * @return void
     */
    public function deployModel()
    {
        if (self::getSetting('FOG_NO_MENU')) {
            $this->noMenu();
        }
        // The gates must not hide the entry because the last image is gone:
        // the machine then reads that sentence below, not "must register".
        $this->_keepDeployModel = true;
        if ($this->_refuseNotVisible('fog.deploymodel')
            || $this->_refuseUnregistered('fog.deploymodel')
        ) {
            $this->_keepDeployModel = false;
            return;
        }
        // _refuseUnregistered() lets a registered host pass.
        if (self::_isRegisteredMachine()) {
            $this->_keepDeployModel = false;
            $this->_say(
                'deploymodelregistered',
                [
                    'echo ' . self::_setSafe(
                        _('Deploy by Hardware Model is for a computer that is not registered.')
                    )
                ]
            );
            return;
        }
        $refused = $this->_refuseMenuPassword('fog.deploymodel');
        $this->_keepDeployModel = false;
        if ($refused) {
            return;
        }
        // IpxeForm: iPXE sends "+" unescaped. The strings are whatever the
        // machine says, so their length is capped.
        [$manufacturer, $sources] = self::_reportedModelIdentity();
        // What the audit row says the machine reported.
        $reported = [];
        foreach (['manufacturer' => $manufacturer] + $sources as $name => $value) {
            $reported[] = $name . '="'
                . substr((string)preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 64)
                . '"';
        }
        $reported = implode(' ', $reported);
        if (!self::$postedMacs) {
            $this->_refuseModelDeploy(
                _('This computer sent no valid network address.'),
                0,
                '',
                $reported
            );
            return;
        }
        // The pending filter can drop every address. The task still needs one.
        if (!self::$requestMacs) {
            self::$requestMacs = self::$postedMacs;
        }
        try {
            if (!self::_hasModelImages()) {
                $this->_refuseModelDeploy(
                    _('No hardware model has an enabled image.'),
                    0,
                    '',
                    $reported
                );
                return;
            }
            $match = HardwareModelMatcher::match(
                $manufacturer,
                $sources,
                HardwareModelAssignment::catalog()
            );
            $modelID = (int)$match['modelID'];
            $reason = $match['reason'];
            if (HardwareModelMatcher::MATCHED !== $reason) {
                $this->_refuseModelDeploy(
                    HardwareModelMatcher::BLANK === $reason
                        ? _('This computer reports no hardware model strings.')
                        : _('No hardware model matches this computer.'),
                    0,
                    '',
                    $reported
                );
                return;
            }
            $model = new HardwareModel($modelID);
            $modelName = (string)$model->get('name');
            $registration = self::_modelRegistrationRefusal($modelID);
            if ('' !== $registration) {
                $this->_refuseModelDeploy(
                    $registration,
                    $modelID,
                    $modelName,
                    $reported
                );
                return;
            }
            $images = [];
            foreach (
                HardwareCatalogJson::rows(
                    'SELECT `imageID`, `imageName` '
                    . 'FROM `hardwareModelImageAssoc` '
                    . 'INNER JOIN `images` ON `imageID` = `hmiaImageID` '
                    . 'WHERE `hmiaModelID` = ? AND `imageEnabled` = 1 '
                    . 'ORDER BY `imageName`',
                    [$modelID]
                ) as $row
            ) {
                $images[(int)$row['imageID']] = (string)$row['imageName'];
            }
            if (!$images) {
                $this->_refuseModelDeploy(
                    _('The hardware model of this computer has no enabled image.'),
                    $modelID,
                    $modelName,
                    $reported
                );
                return;
            }
            $picked = IpxeForm::param('imageID', '');
            if ('' !== $picked) {
                if (!is_string($picked)
                    || !ctype_digit($picked)
                    || !isset($images[(int)$picked])
                ) {
                    $this->_refuseModelDeploy(
                        _('That image is not one of the images of this hardware model.'),
                        $modelID,
                        $modelName,
                        $reported
                    );
                    return;
                }
                $imageID = (int)$picked;
            } elseif (1 === count($images)) {
                $imageID = (int)key($images);
            } else {
                $this->_printModelImages($images);
                return;
            }
            $this->_refusedReason = '';
            $this->_requireToken = true;
            $this->_shutdownAfter = (bool)$model->get('shutdown');
            try {
                $started = $this->falseTasking(
                    false,
                    new Image($imageID),
                    Audit::MACHINE_ACTOR
                );
            } finally {
                $this->_requireToken = false;
                $this->_shutdownAfter = false;
            }
            $this->_auditModelDeploy(
                $started ? Audit::MODEL_DEPLOY_STARTED : Audit::MODEL_DEPLOY_REFUSED,
                $started ? Audit::ALLOWED : Audit::DENIED,
                'image',
                $imageID,
                $modelName . ': ' . $images[$imageID],
                ($started
                    ? 'deploy by hardware model started;'
                    : 'deploy by hardware model refused: ' . $this->_refusedReason . ';')
                . ' model ' . $modelID . ' (' . $modelName . '), image '
                . $imageID . ' (' . $images[$imageID] . '); ' . $reported
            );
        } catch (\Throwable $e) {
            $this->_auditModelDeploy(
                Audit::MODEL_DEPLOY_REFUSED,
                DeployRefused::isRefusal($e) ? Audit::DENIED : Audit::FAILED,
                'hardwaremodel',
                0,
                '',
                'deploy by hardware model failed: ' . $e->getMessage() . '; '
                . $reported
            );
            $this->_sessError($e);
        }
    }
    /**
     * The machine identity carried by iPXE for model matching.
     *
     * @return array manufacturer and the five rule sources
     */
    private static function _reportedModelIdentity(): array
    {
        $read = static function (string $key): string {
            $value = IpxeForm::param($key, '');
            return is_string($value) ? substr($value, 0, 255) : '';
        };
        return [$read('manufacturer'), [
            'sysproduct' => $read('product'),
            'sysversion' => $read('sysversion'),
            'mbproductname' => $read('mbproductname'),
            'sysserial' => $read('sysserial'),
            'caseasset' => $read('caseasset'),
        ]];
    }
    /**
     * Require registration when a hostless deployment reports a model with
     * firmware minimums. Resolve the model with the native rule ordering.
     *
     * @return string the refusal, or an empty string when no minimum applies
     */
    private static function _hostlessFirmwareRefusal(): string
    {
        [$manufacturer, $sources] = self::_reportedModelIdentity();
        if ('' === implode('', $sources)) {
            return '';
        }
        $match = HardwareModelMatcher::match($manufacturer, $sources, HardwareModelAssignment::catalog());
        return HardwareModelMatcher::MATCHED === $match['reason']
            ? self::_modelRegistrationRefusal((int)$match['modelID'])
            : '';
    }
    /**
     * Describe the required registration for a matched model.
     *
     * @param int $modelID the model found by the server
     *
     * @return string the refusal, or an empty string when no minimum applies
     */
    private static function _modelRegistrationRefusal(int $modelID): string
    {
        return FirmwareCompliance::NO_REQUIREMENT !== FirmwareCompliance::forModel($modelID, null)['status']
            ? _('Register this computer before deploying it. Its hardware model requires firmware verification.')
            : '';
    }
    /**
     * Says why a deploy by hardware model was refused, and records it.
     *
     * @param string $sentence  the plain sentence the machine shows
     * @param int    $modelID   the matched model, 0 for none
     * @param string $modelName its name
     * @param string $reported  the strings the machine reported
     *
     * @return void
     */
    private function _refuseModelDeploy($sentence, $modelID, $modelName, $reported)
    {
        $this->_auditModelDeploy(
            Audit::MODEL_DEPLOY_REFUSED,
            Audit::DENIED,
            'hardwaremodel',
            $modelID,
            $modelName,
            'deploy by hardware model refused: ' . $sentence . ' ' . $reported
        );
        $this->_say('deploymodelrefused', ['echo ' . self::_setSafe($sentence)]);
    }
    /**
     * Writes the audit row of a deploy by hardware model.
     *
     * No credential was presented, so the row names the machine actor and no
     * permission.
     *
     * @param string $type        the Audit type
     * @param string $outcome     the Audit outcome
     * @param string $subjectType image or hardwaremodel
     * @param int    $subjectID   its id, 0 for none
     * @param string $label       the names of the model and the image
     * @param string $text        what happened
     *
     * @return void
     */
    private function _auditModelDeploy($type, $outcome, $subjectType, $subjectID, $label, $text)
    {
        $mac = (string)(self::$requestMacs[0] ?? '');
        Audit::record(
            [
                'type' => $type,
                'subjectType' => $subjectType,
                'subjectID' => (int)$subjectID,
                'subjectLabel' => $label,
                'outcome' => $outcome,
                'affectedCount' => Audit::ALLOWED === $outcome ? 1 : 0,
                'renderable' => 1,
                'text' => $text . ('' === $mac ? '' : ' mac ' . $mac),
                'createdBy' => Audit::MACHINE_ACTOR,
                'authSource' => Audit::SOURCE_ANONYMOUS
            ]
        );
    }
    /**
     * The list of the images of a model, when it has more than one.
     *
     * A pick posts the image id and the SMBIOS strings again.
     *
     * @param array $images image id => image name
     *
     * @return void
     */
    private function _printModelImages(array $images)
    {
        $Send['ImageListing'] = [
            'goto MENU',
            ':MENU',
            'menu',
        ];
        foreach ($images as $id => $name) {
            $Send['ImageListing'][] = sprintf(
                'item img%d %s (%d)',
                $id,
                self::_setSafe($name),
                $id
            );
        }
        $Send['ImageListing'][] = 'item return Return to menu';
        // Escape returns to the menu, never into the first image below.
        $Send['ImageListing'][] = 'choose target && goto ${target} || goto return';
        foreach ($images as $id => $name) {
            $Send[sprintf('pathofimage%d', $id)] = array_merge(
                [
                    sprintf(':img%d', $id),
                    sprintf('set imageID %d', $id),
                ],
                // _chainParams() adds the serial number and the asset tag.
                $this->_chainParams(
                    [
                        'param deploymodel 1',
                        'param imageID ${imageID}',
                    ],
                    false
                ),
                // Never on into the next image.
                ['goto bootme']
            );
        }
        $Send['returnmenu'] = array_merge(
            [':return'],
            $this->_chainParams([], false)
        );
        // Both labels: a chain with a menu password jumps to :bootlogin.
        $Send['bootmefunc'] = [
            ':bootme',
            ':bootlogin',
            $this->_bootChain(true),
            'goto MENU',
        ];
        $this->_parseMe($Send);
    }
    /**
     * Prints the image list for the ipxe menu
     *
     * @param int|null $userID The account whose site scope the list obeys
     *                         (#2641). Null lists every image, as before.
     *
     * @return void
     */
    public function printImageList($userID = null)
    {
        $Send['ImageListing'] = [
            'goto MENU',
            ':MENU',
            'menu',
        ];
        $defItem = 'choose target && goto ${target}';
        // The menu item and its :label. Never the image path: two images can
        // have one path, and iPXE goes to the first of two equal labels, so
        // the second image would deploy the first. A path can also be the
        // name of another label ("return") or have a space.
        $label = static function ($Image): string {
            return 'image' . (int)$Image->id;
        };
        $imgFind = ['isEnabled' => 1];
        if (!self::getSetting('FOG_IMAGE_LIST_MENU')) {
            if (!self::$Host->isValid()
                || !self::$Host->getImage()->isValid()
            ) {
                $imgFind = false;
            } else {
                $imgFind['id'] = self::$Host->getImage()->get('id');
            }
        }
        if ($imgFind === false) {
            $Images = false;
        } else {
            $Images = Route::getList(
                'image',
                $imgFind
            );
            $Images = array_values(array_filter((array)$Images, static function ($Image) use ($userID) {
                // A new OS-detecting image can still be awaiting its first capture.
                // Keep definitions with a configured OS or known generation so
                // their existing archive selection and refusal rules still apply.
                if ((int)($Image->dataState ?? 0) === ImagingEngine::DATA_AWAITING
                    && !(int)($Image->osID ?? 0) && !(int)($Image->generation ?? 0)
                ) {
                    return false;
                }
                // Use the same scope check as setTasking(), including plugin hooks.
                return null === $userID || BootPin::imageInScope((int)$Image->id, $userID);
            }));
        }
        if (!$Images) {
            $this->_say(
                'NoImages',
                [
                    'echo Host is not valid, host has no image assigned, or'
                    . ' there are no images defined on the server.',
                ]
            );
        } else {
            array_map(
                function ($Image) use (&$Send, &$defItem, $label) {
                    $Send['ImageListing'][] = sprintf(
                        'item %s %s (%s)',
                        $label($Image),
                        self::_setSafe($Image->name),
                        $Image->id
                    );
                    if (!self::$Host->isValid()) {
                        return;
                    }
                    if (!self::$Host->getImage()->isValid()) {
                        return;
                    }
                    if (self::$Host->getImage()->get('id') === $Image->id) {
                        $defItem = sprintf(
                            'choose --default %s --timeout %d target && '
                            . 'goto ${target}',
                            $label($Image),
                            $this->_timeout
                        );
                    }
                },
                (array)$Images
            );
            $Send['ImageListing'][] = 'item return Return to menu';
            $Send['ImageListing'][] = $defItem;
            array_map(
                function ($Image) use (&$Send, $label) {
                    $Send[sprintf(
                        'pathofimage%s',
                        $Image->name
                    )] = array_merge(
                        [
                            sprintf(
                                ':%s',
                                $label($Image)
                            ),
                            sprintf(
                                'set imageID %d',
                                $Image->id
                            ),
                        ],
                        // No tail: every image block jumps to the single
                        // :bootme emitted once below.
                        $this->_chainParams(
                            [
                                'param imageID ${imageID}',
                                'param qihost 1',
                                'param username ${username}',
                                'param password ${password}',
                            ],
                            false
                        ),
                        // A machine with net1 to net7 takes none of the
                        // jumps above, and would run on into the next image.
                        ['goto bootme']
                    );
                },
                (array)$Images
            );
            $Send['returnmenu'] = array_merge(
                [':return'],
                $this->_chainParams([], false)
            );
            $Send['bootmefunc'] = [
                ...$this->_bootmeLabels(),
                // The session list carries the login: the main server.
                $this->_bootChain(true),
                'goto MENU',
            ];
            $this->_parseMe($Send);
        }
    }
    /**
     * Joins the host with a session
     *
     * @param int    $msid     the session to join
     * @param string $username who the tasking is for. Null takes the
     *                         account that signed in at the menu. A join by
     *                         boot PIN has no sign-in, and passes the account
     *                         that requested the PIN.
     * @param int|null $userID The account that signed in at the menu, whose
     *                         site scope the session's image has to be in
     *                         (#2641). A join by boot PIN passes the account
     *                         that requested the PIN. Null skips the check.
     *
     * @return bool|null whether the machine joined; null while the archived
     *                   generation is being prepared
     */
    public function multijoin($msid, $username = null, $userID = null)
    {
        $MultiSess = new MulticastSession($msid);
        if (!$MultiSess->isValid()) {
            $this->_endPinRow(Audit::DENIED, 'the session cannot be read');
            return false;
        }
        $msImage = $MultiSess->getImage()->get('id');
        // Before the host is changed and before any task, for a registered
        // host and for falseTasking() alike. A host served from another storage
        // group joins by name, so every session with this name is checked,
        // not only this one.
        if ($this->_refuseSessionNameOutOfScope($MultiSess->get('name'), $userID, (int)$msImage)) {
            return false;
        }
        // Here too, so a pending host, which takes falseTasking(), is refused
        // like any other (#3535). A session of another storage group is not
        // the one a registered host joins by name, so it does not refuse.
        if (self::$Host->isValid()
            && !MulticastSession::acceptsHost(
                (int)$MultiSess->get('id'),
                (int)self::$Host->get('id')
            )
            && $this->_servesHost($MultiSess)
        ) {
            $this->_endPinRow(Audit::DENIED, 'the session belongs to another site');
            $this->_say(
                'sessothersite',
                ['echo That session belongs to another site.']
            );
            return false;
        }
        if (self::$Host->isValid() && !self::$Host->get('pending')) {
            $h_Image = 0;
            $Image = self::$Host->getImage();
            if ($Image instanceof Image) {
                $h_Image = self::$Host->getImage()->get('id');
            }
            if ($msImage != $h_Image) {
                // A Current session gives the host its image. An archived one
                // is for hosts that already have it. Compared here, because
                // createImagePackage() sees the image set below.
                if (null !== $MultiSess->archiveGeneration()) {
                    $this->_sessFail(_('That multicast session does not send the image of this host'));
                    return false;
                }
                self::$Host
                    ->set('imagename', $MultiSess->getImage())
                    ->set('imageID', $msImage);
            }
        }
        $shutdown = self::_wantsShutdown(self::_extraArgs());
        $isdebug = self::_wantsDebug(self::_extraArgs());
        if (self::$Host->isValid() && !self::$Host->get('pending')) {
            $tasktype = Route::getItem('tasktype', TaskType::MULTICAST);
            if (!$tasktype) {
                $this->_endPinRow(Audit::FAILED, '');
                $this->_noTaskType(TaskType::MULTICAST);
                return false;
            }
            try {
                self::$Host->createImagePackage(
                    $tasktype,
                    $MultiSess->get('name'),
                    $shutdown,
                    $isdebug,
                    -1,
                    false,
                    null === $username
                        ? $this->_signedInName
                        : (string)$username,
                    '',
                    $MultiSess,
                    true
                );
            } catch (\Exception $e) {
                $this->_sessError($e);
                return false;
            }
            $this->_endPinRow(Audit::ALLOWED, 'joined by host');
            $this->_chainBoot(false, true);
            return true;
        }
        // No host record says which image this machine gets, so the screen
        // does.
        $this->_say(
            'sessjoining',
            [
                'echo Joining multicast session: '
                . self::_nameSafe($MultiSess->get('name')),
                'echo ' . self::_sessionImageText($MultiSess),
            ],
            3,
            false
        );
        try {
            return $this->falseTasking($MultiSess, false, $username);
        } catch (\Exception $e) {
            // For example a storage group with no node.
            $this->_sessError($e);
            return false;
        }
    }
    /**
     * Set's the product key
     *
     * Writes only for an account that signed in on this request (#2645):
     * verifyCreds() passes it in. Called with no account it refuses. It also
     * refuses a pending host, an account without host.edit, and a host
     * outside the account's site scope, in that order.
     *
     * @param object|null $tmpUser the account that signed in at the menu
     *
     * @return void
     */
    public function keyset($tmpUser = null)
    {
        if (!self::$Host->isValid()) {
            return;
        }
        // The key hop carries the login. A key with no valid account behind
        // it is the old anonymous write, and it is refused.
        if (!is_object($tmpUser) || !$tmpUser->isValid()) {
            $this->_say(
                'keylogin',
                ['echo Sign in to update the product key.']
            );
            return;
        }
        // The key is the answer to the fog.keyreg item, so its password
        // gates this write too (#2254).
        if ($this->_refuseNotVisible('fog.keyreg')
            || $this->_refuseMenuPassword('fog.keyreg')
        ) {
            return;
        }
        // The product key is a host edit, in the web UI as here.
        if (!$tmpUser->can('host.edit')) {
            $this->_say(
                'nokeyperm',
                ['echo That account may not edit hosts.']
            );
            return;
        }
        // A pending host gets no write. _refuseOutOfScope() exempts it because
        // tasking goes through falseTasking(), but this writes the host's own
        // row, so the scope check below must not be skipped for it.
        if (self::$Host->get('pending')) {
            $this->_say(
                'keypending',
                ['echo This host must be registered before its product key can be set.']
            );
            return;
        }
        if ($this->_refuseOutOfScope($tmpUser)) {
            return;
        }
        // Aisle 029: boot.php is unauthenticated and the request is neither escaped
        // nor stripAndDecode'd on this path, so this was a raw write of arbitrary
        // attacker bytes into hostProductKey (which the Host Export table then
        // rendered unescaped). Use the same contract the host/group save paths
        // already enforce rather than inventing a second rule. An explicitly
        // empty key is still accepted so clearing a key from the iPXE prompt
        // keeps working; only non-empty malformed input is refused, and it
        // reuses the existing keychangefail branch so the iPXE chain still
        // gets a message.
        // Read raw: a key of " " must reach productKeyIsValid() as sent and be
        // refused, not trim to '' and clear the stored key.
        $key = (string)IpxeForm::param('key', '');
        if ($key !== '' && !self::productKeyIsValid($key)) {
            $this->_say('keychangefail', ['echo Failed to change key']);
            return;
        }
        // A storage node writes nothing (#2988, ADR 0062). The key hop of
        // fog.keyreg carries the login, and on a node it chains to the main
        // server (keyreg(), _bootChain()), so this write runs there.
        $update = self::$Host->getManager()->update(
            ['id' => self::$Host->get('id')],
            '',
            ['productKey' => self::productKeyFormat($key)]
        );
        if (!$update) {
            $this->_say('keychangefail', ['echo Failed to change key']);
            return;
        }
        $this->_say('keychangesuccess', ['echo Successfully changed key']);
    }
    /**
     * Says something on screen and chains back into the boot menu.
     *
     * The "echo a line or two, sleep, _parseMe(), _chainBoot()" shape was
     * open-coded at every point that has to refuse something -- a bad
     * login, a key that would not save, an account without task rights,
     * a server with no images. One spelling of it means the sleep cannot
     * drift between them and a caller cannot forget the _chainBoot() that
     * puts the operator back somewhere useful.
     *
     * @param string $key   the $Send key, kept distinct per caller so a
     *                      plugin listening on IPXE_EDIT can still tell
     *                      which message it is looking at
     * @param array  $lines the message, without the trailing sleep
     * @param int    $sleep seconds to leave it on screen
     * @param bool   $chain chain back into the menu afterward
     *
     * @return void
     */
    private function _say($key, array $lines, $sleep = 3, $chain = true)
    {
        $Send = [$key => array_merge($lines, ["sleep $sleep"])];
        $this->_parseMe($Send);
        if ($chain) {
            $this->_chainBoot();
        }
    }
    /**
     * Parses the information for us
     *
     * @param array $Send the data to parse
     *
     * @return void
     */
    private function _parseMe($Send)
    {
        /**
         * Anything _arch() or _hostOverride() decided the operator needs to
         * know, emitted once, on whichever path actually runs. Appended
         * rather than prepended because the very first batch through here
         * opens with '#!ipxe', which has to stay the first line of the
         * script; and drained so a later batch does not repeat them.
         */
        if (count($this->_notices ?: []) > 0) {
            $Send['archnotices'] = $this->_notices;
            $this->_notices = [];
        }
        self::$HookManager->processEvent(
            'IPXE_EDIT',
            [
                'ipxe' => &$Send,
                'Host' => &self::$Host,
                'kernel' => &$this->_kernel,
                'initrd' => &$this->_initrd,
                'booturl' => &$this->_booturl,
                'memdisk' => &$this->_memdisk,
                'memtest' => &$this->_memtest,
                'web' => &$this->_web,
                'defaultChoice' => &$this->_defaultChoice,
                'bootexittype' => &$this->_bootexittype,
                'storage' => &$this->_storage,
                'shutdown' => &$this->_shutdown,
                'path' => &$this->_path,
                'timeout' => &$this->_timeout,
                'KS' => $this->_KS
            ]
        );
        if (count($Send ?: []) > 0) {
            array_walk_recursive(
                $Send,
                function ($val, $key) {
                    printf('%s%s', implode("\n", (array)$val), "\n");
                }
            );
        }
    }
    /**
     * For advancemenu if we require login
     *
     * @return void
     */
    public function advLogin()
    {
        $Send['advancedlogin'] = [
            "chain -ar $this->_booturl/ipxe/advanced.php"
        ];
        if (count($this->_carry) > 0) {
            // advanced.php checks the passwords again, so they go with it.
            $Send['advancedlogin'] = array_merge(
                ['params', 'param mac0 ${net0/mac}'],
                self::_passLines($this->_carry),
                ["chain -ar " . $this->_serviceBase(true)
                    . "/ipxe/advanced.php##params"]
            );
        }
        $this->_parseMe($Send);
    }
    /**
     * Sets menus up with isdebug options
     *
     * @return void
     */
    private function _debugAccess()
    {
        $Send['debugaccess'] = array_merge(
            $this->_kernelLines("$this->_kernel isdebug=yes irqpoll"),
            [$this->_initrdLine(), "boot"]
        );
        $this->_parseMe($Send);
    }
    /**
     * May this account start a task of this type from the menu?
     *
     * Says why not on the client screen when it may not.
     *
     * @param object $tmpUser the account that signed in at the menu
     * @param int    $typeID  the ttID
     *
     * @return bool
     */
    private function _mayStart($tmpUser, $typeID)
    {
        if (Authorization::canTaskType($typeID, (int)$tmpUser->get('id'))) {
            return true;
        }
        $names = Authorization::taskTypeNames();
        // iPXE prints the echo line as is. Keep the name to plain text.
        $name = preg_replace(
            '/[^A-Za-z0-9 +\-]/',
            '',
            (string)($names[(int)$typeID] ?? $typeID)
        );
        $this->_say(
            'notasktypeperm',
            ["echo That account may not start {$name} tasks."]
        );
        return false;
    }
    /**
     * Is this host in a site the account manages (#2641)?
     *
     * The web UI and the REST API refuse a host outside the account's site
     * scope, so a task made from the menu has to as well. An invalid
     * (unregistered) host and a pending host return false before the scope
     * is asked: they are imaged through falseTasking(), make no host-bound
     * task, and have no host to scope. Says why not on the client screen
     * when a registered host is out of scope.
     *
     * @param object $tmpUser the account that signed in at the menu
     *
     * @return bool true when the menu refused
     */
    private function _refuseOutOfScope($tmpUser)
    {
        if (!$this->_hostOutOfScope((int)$tmpUser->get('id'))) {
            return false;
        }
        $this->_say(
            'hostoutofscope',
            ['echo This host is not in a site this account manages.']
        );
        return true;
    }
    /**
     * Is the registered host outside this account's site scope (#2641)?
     *
     * Shared by the console login and the boot PIN paths. An unregistered
     * or pending host has no host-bound task: it is imaged through
     * falseTasking(), so there is no host to scope and this is false.
     *
     * @param int $userID the account whose scope is asked
     *
     * @return bool true when the host is registered and out of scope
     */
    private function _hostOutOfScope($userID)
    {
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            return false;
        }
        return !Authorization::objectInScope(
            'host',
            (int)self::$Host->get('id'),
            (int)$userID
        );
    }
    /**
     * The menu item, task type and task name of a firmware menu entry.
     *
     * Only the two types the menu offers. Secure Boot dbx Update stays off
     * the menu on purpose: a wrong dbx can stop the machine booting.
     *
     * @param mixed $fwtype the posted fwtype value
     *
     * @return array|null item, type and name, or null for any other value
     */
    private static function _firmwareItem($fwtype)
    {
        // Strict: a loose match would let a non-string value pass.
        if ('inventory' === $fwtype) {
            return [
                'item' => 'fog.fwinventory',
                'type' => TaskType::FIRMWARE_INVENTORY,
                'name' => 'iPXE Firmware Inventory',
            ];
        }
        if ('update' === $fwtype) {
            return [
                'item' => 'fog.fwupdate',
                'type' => TaskType::FIRMWARE_UPDATE,
                'name' => 'iPXE Firmware Update',
            ];
        }
        return null;
    }
    /**
     * Makes the Firmware Inventory or Firmware Update task of the host.
     *
     * The caller has done the menu refusals and the permission check. This
     * refuses a host that is not registered or is pending, and a host that
     * already has an active task of any type (createImagePackage() would
     * reuse that task, not refuse it). The task boots through getTasking()
     * with the kernel arguments of its own type, so this builds no kernel
     * line. Any other createImagePackage() error is shown and the menu
     * returns, as for Deploy Image.
     *
     * @param int    $typeID   the task type
     * @param string $taskName the name of the task
     *
     * @return void
     */
    private function _firmwareTasking($typeID, $taskName)
    {
        // _refuseUnregistered() asks what the menu shows, and an
        // administrator can show these items to a host with no record. A
        // firmware task is for a registered host only: the report needs the
        // record, and a pending host cannot check in. No falseTasking() path.
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            $this->_say(
                'fwmustregister',
                ['echo This host must be registered before it can start a firmware task.']
            );
            return;
        }
        // createImagePackage() refuses an active task only for an imaging
        // type. For a firmware type it keeps the task the host has, and
        // _chainBoot() would then boot that task, so refuse here, whatever
        // type the task is.
        if (self::$Host->get('task')->isValid()) {
            $this->_say(
                'fwactive',
                ['echo This host already has an active task.']
            );
            return;
        }
        try {
            $tasktype = $this->_taskTypeItem($typeID);
            if (!$tasktype) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $typeID
                    )
                );
            }
            self::$Host->createImagePackage(
                $tasktype,
                $taskName,
                false,
                false,
                -1,
                false,
                $this->_signedInName
            );
            $this->_chainBoot(false, true);
        } catch (\Exception $e) {
            // The message is shown and the menu returns.
            $this->_say(
                'fwfail',
                [sprintf('echo %s', self::_setSafe(self::_failText($e)))]
            );
        }
    }

    /**
     * The mode of a request for a temporary firmware task, or null for any
     * other request. The constructor and verifyCreds() both ask here.
     *
     * @return string|null
     */
    private static function _maintenanceMode(): ?string
    {
        if (!self::requestParam('fwTask')) {
            return null;
        }
        // These credential targets take priority in verifyCreds(). A host
        // cannot turn off their usual identity handling by adding fwTask.
        foreach (['advLog', 'keyreg', 'key', 'qihost', 'sessionJoin'] as $earlier) {
            if (self::hasRequestParam($earlier)) {
                return null;
            }
        }
        return MaintenanceInventory::requestedMode(IpxeForm::param('fwtype', ''));
    }
    /**
     * Authenticate under the existing menu rules and boot the allowed task.
     * A pending or registered host cannot take the temporary path.
     *
     * @param User   $technician Authenticated FOG user.
     * @param string $mode       The requested maintenance mode.
     */
    private function _maintenanceFirmware($technician, string $mode): void
    {
        if (self::$Host->isValid() || !MaintenanceInventory::enabled($mode)) {
            $this->_menuRefused();
            return;
        }
        if ($mode === MaintenanceInventory::UPDATE
            && 'https' !== parse_url($this->_kernelWeb[0], PHP_URL_SCHEME)
        ) {
            $this->_say('fwmaintenancetransport', ['echo Temporary firmware updates require HTTPS.']);
            return;
        }
        // The same order as the firmware tasks of a registered host.
        $item = MaintenanceInventory::MENUS[$mode];
        if ($this->_refuseNotVisible($item)
            || $this->_refuseUnregistered($item)
            || $this->_refuseMenuPassword($item)
            || !$this->_mayStart($technician, MaintenanceInventory::taskType($mode))
        ) {
            return;
        }
        $visitor = self::$Host;
        $args = [];
        $queued = null;
        try {
            // The kernel line is built before the commit: a failure there
            // leaves no temporary host and no task.
            $prepare = static function (Host $host, Task $task, string $proof) use (&$args, $mode): void {
                self::$Host = $host;
                // No node: the task reads no image, so FOS uses the FOG server.
                $args = array_values(array_filter(
                    self::taskKernelArgs($task, $task->getTaskType(), $task->getImage(), new StorageNode(), null, ''),
                    static function ($arg) use ($mode): bool {
                        return 'taskinfo=1' !== $arg
                            && !($mode === MaintenanceInventory::UPDATE && $arg === 'mode=fwupdate');
                    }
                ));
                $args[] = $mode === MaintenanceInventory::UPDATE ? 'mode=fwmaintenanceupdate' : 'mode=firmware';
                $args[] = 'fwmaintenance=' . $mode;
                if ($mode === MaintenanceInventory::UPDATE) {
                    $args[] = 'mac=' . $task->get('mac');
                }
                $args[] = BootToken::FIELD . '=' . $proof;
            };
            $identity = self::_requestedIdentity();
            if ($mode === MaintenanceInventory::UPDATE) {
                foreach (['sysman' => 'manufacturer', 'sysproduct' => 'product',
                    'sysversion' => 'sysversion', 'mbproductname' => 'mbproductname'] as $name => $field
                ) {
                    $identity[$name] = IpxeForm::param($field, '');
                }
            }
            [, $queued, , $sameIdentity] = MaintenanceInventory::start(
                $technician,
                self::$requestMacs,
                $mode,
                $identity,
                $prepare
            );
            $this->_kernel = str_replace($this->_storage, '', $this->_kernel);
            $messages = $sameIdentity ? ['echo Warning: another host reports a matching SMBIOS identity.'] : [];
            $this->_printTasking($args, $messages);
        } catch (\Throwable $e) {
            self::$Host = $visitor;
            $faults = [$e];
            if ($queued) {
                // A plugin hook can fail after the commit. This machine does
                // not boot the task, so end it: a canceled task with no
                // report lets its temporary host and MAC go at once. When
                // this fails too, the task scheduler ends them later.
                try {
                    $queued->cancel();
                    Host::reapEndedMaintenance();
                } catch (\Throwable $cleanup) {
                    $faults[] = $cleanup;
                }
            }
            foreach ($faults as $fault) {
                // The class and the place only: a message can hold SQL values.
                self::logFault(sprintf(
                    'FOG: temporary firmware task failed: %s at %s:%d',
                    self::shortName($fault),
                    basename($fault->getFile()),
                    $fault->getLine()
                ));
            }
            // The raw proof and SQL errors are never shown on the menu.
            $this->_say('fwmaintenancefailed', ['echo Could not start temporary firmware maintenance.']);
        }
    }
    /**
     * Verifies credentials for us
     *
     * @return void
     */
    public function verifyCreds()
    {
        /** @var Host|null $host */
        $host = self::$Host;
        if ($host && $host->isMaintenanceOnly()) {
            $this->_say('maintenanceonly', ['echo This host is reserved for firmware maintenance.']);
            return;
        }
        list(
            $advLogin,
            $noMenu
        ) = self::getSetting(['FOG_ADVANCED_MENU_LOGIN', 'FOG_NO_MENU']);
        if ($noMenu) {
            $this->noMenu();
        }
        // The password of the item this request is for, if it has one (#2254).
        // The posted menupass values are the proof, so a direct post does not
        // get around the stub. For advLog, keyreg, key and debugAccess it is asked
        // here, before any credential is read. Deploy (qihost), join
        // (sessionJoin) and firmware (fwTask) are asked inside their own
        // branch, after the login and after _refuseUnregistered(): a host
        // that is refused anyway gets no counted check, and no answer that
        // tells a right guess from a wrong one.
        foreach (self::_credentialItems((bool)$advLogin) as $itemName) {
            if ($this->_refuseNotVisible($itemName)
                || $this->_refuseMenuPassword($itemName)
            ) {
                return;
            }
        }
        // authenticateOnly: iPXE holds no cookie, so a session established
        // here could never be presented back -- it would just be an
        // authenticated session nobody owns. The isValid() test below is
        // the whole point of the call.
        // iPXE sends "+" unescaped and PHP would read it as a space (#2445).
        // It holds the lockout of the boot sign-ins (#3633): a locked address
        // gets the answer of a wrong password.
        $tmpUser = self::authenticateOnly(
            IpxeForm::param('username', ''),
            IpxeForm::param('password', '')
        );
        if ($tmpUser->isValid()) {
            $this->_signedInName = (string)$tmpUser->get('name');
            self::$HookManager
                ->processEvent('ALTERNATE_LOGIN_BOOT_MENU_PARAMS');
            if ($advLogin && self::hasRequestParam('advLog') && self::requestParam('advLog')) {
                $this->advLogin();
            }
            if (self::hasRequestParam('keyreg') && self::requestParam('keyreg')) {
                $this->keyreg();
            } elseif (self::hasRequestParam('key')) {
                // The key hop of fog.keyreg (#2645), with the login.
                $this->keyset($tmpUser);
            } elseif (self::hasRequestParam('captureMenu')) {
                $this->_clientCaptureMenu($tmpUser);
            } elseif (self::hasRequestParam('qihost') && self::requestParam('qihost')) {
                // Refused before any Task or token exists: the menu does not
                // show Deploy Image to this host, so it may not post it.
                if ($this->_refuseNotVisible('fog.deployimage')
                    || $this->_refuseUnregistered('fog.deployimage')
                    || $this->_refuseMenuPassword('fog.deployimage')
                ) {
                    return;
                }
                // Quick image is a deploy, so the account needs the Deploy
                // task type (GH-1878). It used to need only a password.
                if (!$this->_mayStart($tmpUser, TaskType::DEPLOY)) {
                    return;
                }
                if ($this->_refuseOutOfScope($tmpUser)) {
                    return;
                }
                $this->_selectPxeDeploy(
                    self::requestParam('imageID', ''),
                    (int)$tmpUser->get('id')
                );
            } elseif (self::hasRequestParam('sessionJoin') && self::requestParam('sessionJoin')) {
                // Same refusal as qihost, for the join item.
                if ($this->_refuseNotVisible('fog.multijoin')
                    || $this->_refuseUnregistered('fog.multijoin')
                    || $this->_refuseMenuPassword('fog.multijoin')
                ) {
                    return;
                }
                // Joining or creating a session builds real tasking against
                // a host, so holding a valid password is not enough -- the
                // account has to actually be allowed to task. Unrestricted
                // accounts short-circuit inside can() and are unaffected.
                if (!$tmpUser->can('task.task')) {
                    $this->_say(
                        'nosessperm',
                        ['echo That account may not join multicast sessions.']
                    );
                    return;
                }
                if (!$this->_mayStart($tmpUser, TaskType::MULTICAST)) {
                    return;
                }
                if ($this->_refuseOutOfScope($tmpUser)) {
                    return;
                }
                // The name can arrive with the credentials, in which case
                // there is nothing left to prompt for.
                if (self::hasRequestParam('sessname')) {
                    $this->sesscheck((int)$tmpUser->get('id'));
                } else {
                    $this->sessjoin();
                }
            } elseif (self::hasRequestParam('fwTask') && self::requestParam('fwTask')) {
                // Firmware Inventory and Firmware Update (#2457, phase 5).
                // The type is read first: it names the item and the task
                // type, so an unknown value is refused before any check that
                // needs them and before any task exists.
                $maintenanceMode = self::_maintenanceMode();
                if (null !== $maintenanceMode) {
                    $this->_maintenanceFirmware($tmpUser, $maintenanceMode);
                    return;
                }
                $fw = self::_firmwareItem(IpxeForm::param('fwtype', ''));
                if (null === $fw) {
                    $this->_say(
                        'fwunknown',
                        ['echo Unknown firmware task.']
                    );
                    return;
                }
                // The same order as Deploy Image: the item is hidden from
                // this network, then from an unregistered or pending host
                // (no host means no record for the report, so there is no
                // falseTasking() path), then the item password.
                if ($this->_refuseNotVisible($fw['item'])
                    || $this->_refuseUnregistered($fw['item'])
                    || $this->_refuseMenuPassword($fw['item'])
                ) {
                    return;
                }
                // The account needs the task type permission, the check the
                // web UI and Deploy Image use.
                if (!$this->_mayStart($tmpUser, $fw['type'])) {
                    return;
                }
                if ($this->_refuseOutOfScope($tmpUser)) {
                    return;
                }
                $this->_firmwareTasking($fw['type'], $fw['name']);
            } elseif (self::hasRequestParam('menuaccess') && self::requestParam('menuaccess')) {
                //unset($this->_hiddenmenu);
                $this->_hiddenmenu = false;
                $this->_chainBoot(true);
            } elseif (self::hasRequestParam('debugAccess') && self::requestParam('debugAccess')) {
                // A FOS debug shell is the Debug task's power without the
                // task row, so it takes the same task type.
                if (!$this->_mayStart($tmpUser, TaskType::DEBUG)) {
                    return;
                }
                $this->_debugAccess();
            } else {
                $this->printDefault();
            }
        } else {
            if (self::hasRequestParam('captureMenu')) {
                $this->_captureStop(_('Invalid login.'));
                return;
            }
            $this->_say(
                'invalidlogin',
                [
                    'echo Invalid login!',
                    'clear username',
                    'clear password',
                ]
            );
        }
    }
    private function _capturePost(array $params): array
    {
        $post = $this->_chainParams(array_merge([
            'param username ${username}',
            'param password ${password}',
        ], $params), true, true);
        $post[count($post) - 1] .= ' || goto captureleave';
        return str_replace(['bootlogin', 'bootme'], ['capturepost', 'capturepost'], array_values(
            array_diff($post, [':bootlogin'])
        ));
    }

    private function _clientCaptureMenu(\FOG\Items\User $user): void
    {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            $this->_captureStop(_('Capture Image requires a boot menu submission.'));
            return;
        }
        $host = self::$Host;
        $menus = self::_byID($this->_visibleMenus());
        $visible = false;
        foreach ($menus as $item) {
            if ($item->name === self::CAPTURE_ITEM && self::_parentsVisible($item, $menus)) {
                $visible = true;
                break;
            }
        }
        if (!$visible || !ClientCapture::mayCapture($host, $user)) {
            $this->_captureStop(_('Capture Image is unavailable for this host or account.'));
            return;
        }
        if ($this->_refuseMenuPassword(self::CAPTURE_ITEM)) {
            return;
        }
        $action = (string)self::requestParam('captureMenu', '');
        try {
            if (in_array($action, ['confirm', 'overwrite', 'cancel'], true)) {
                $token = (string)self::requestParam('captureToken', '');
                $result = ClientCapture::confirm($host, $user, $token, $action);
                if (isset($result['overwrite'])) {
                    $this->_captureConfirmation(
                        [_('Replace image') . ' ' . $result['overwrite'] . '?'],
                        $token,
                        'overwrite',
                        _('Replace image and start capture')
                    );
                } elseif (isset($result['task'])) {
                    $fresh = new Host($host->get('id'));
                    if ((int)$fresh->get('task')->get('id') !== $result['task']) {
                        $this->_captureStop(_('This confirmation has already been used.'));
                        return;
                    }
                    self::$Host = $fresh;
                    $this->getTasking();
                } elseif (isset($result['alreadyStarted'])) {
                    $this->_captureStop(_('This capture already has a task. Manage it under Active Tasks.'));
                } else {
                    $this->_captureStop(_('Capture canceled.'));
                }
                return;
            }
            if ($host->get('task')->isValid()) {
                $this->_captureStop(_('This host already has an active task.'));
                return;
            }
            if ($action === 'new') {
                $this->_captureNewForm($user);
                return;
            }
            if ($action === 'list') {
                $this->_captureImageList($user);
                return;
            }
            if ($action === 'existing') {
                $image = new Image((int)self::requestParam('captureImage', 0));
                if (!ClientCapture::mayUseImage($image, $user, $host)) {
                    $this->_captureStop(_('That image is unavailable for capture.'));
                    return;
                }
                $selection = ClientCapture::selection($image);
            } elseif ($action === 'prepare') {
                $group = (int)self::requestParam('captureGroup', 0);
                $image = ClientCapture::draftImage(
                    (string)IpxeForm::param('captureName', ''),
                    (string)IpxeForm::param('captureDescription', ''),
                    0,
                    $group,
                    $user
                );
                $selection = ClientCapture::selection($image, $group);
            } else {
                $this->_captureStop(_('Unknown capture request.'));
                return;
            }
            if (!Authorization::objectInScope('storagegroup', $selection['group'], (int)$user->get('id'))) {
                $this->_captureStop(_('The capture storage group is unavailable for this account.'));
                return;
            }
            $token = ClientCapture::prepare($host, $user, $selection);
            $this->_captureConfirmation([
                _('Source host') . ' ' . $host->get('name'),
                ($selection['image'] ? _('Existing image') : _('New image')) . ' ' . $selection['name'],
                _('Image path') . ' ' . $selection['path'],
                _('Description') . ' ' . $selection['description'],
                _('Operating system') . ' ' . ($selection['os']
                    ? (new \FOG\Items\OS($selection['os']))->get('name')
                    : _('Detect from the selected disk')),
                _('Image type') . ' ' . (new \FOG\Items\ImageType($selection['type']))->get('name'),
                _('Storage group') . ' ' . (new StorageGroup($selection['group']))->get('name'),
            ], $token, 'confirm', $selection['image'] ? _('Continue to overwrite confirmation') : _('Start capture'));
        } catch (\Throwable $error) {
            // A native refusal can include the name of another host or image.
            self::logFault('Capture Image: ' . $error->getMessage());
            $this->_captureStop(_('Capture could not start. Check the FOG server log for the reason.'));
        }
    }

    private function _captureImageList(\FOG\Items\User $user): void
    {
        $lines = MenuBackground::current()->titleLines(self::_setSafe(_('Capture Image')));
        foreach ((array)Route::getList('image', ['isEnabled' => 1], 'AND', 'name') as $row) {
            if (ClientCapture::mayUseImage(new Image((int)$row->id), $user, self::$Host)) {
                $lines[] = 'item ' . (int)$row->id . ' ' . self::_setSafe($row->name);
            }
        }
        if ($user->can('image.create')) {
            $lines[] = 'item new ' . self::_setSafe(_('Create an image'));
        }
        $lines = array_merge($lines, [
            'item cancel ' . self::_setSafe(_('Cancel')),
            'choose captureImage || goto captureleave',
            'iseq ${captureImage} cancel && goto captureleave ||',
            'set captureNext existing',
            'iseq ${captureImage} new && set captureNext new ||',
        ], $this->_capturePost(['param captureMenu ${captureNext}', 'param captureImage ${captureImage}']));
        $this->_parseMe(['captureimages' => $this->_captureLeave($lines)]);
    }

    private function _captureNewForm(\FOG\Items\User $user): void
    {
        if (!$user->can('image.create')) {
            $this->_captureStop(_('This account may not create images.'));
            return;
        }
        $lines = [
            'echo ' . self::_setSafe(_('Enter a name for the new image.')),
            'clear captureName',
            'read captureName || goto captureleave',
            'echo ' . self::_setSafe(_('Enter a description, or press Enter to leave it blank.')),
            'clear captureDescription',
            'read captureDescription || clear captureDescription',
            ...MenuBackground::current()->titleLines(self::_setSafe(_('Storage group'))),
        ];
        foreach ((array)Route::getList('storagegroup', [], 'AND', 'name') as $group) {
            if (Authorization::objectInScope('storagegroup', (int)$group->id, (int)$user->get('id'))) {
                $lines[] = 'item ' . (int)$group->id . ' ' . self::_setSafe($group->name);
            }
        }
        $lines = array_merge($lines, [
            'item cancel ' . self::_setSafe(_('Cancel')),
            'choose captureGroup || goto captureleave',
            'iseq ${captureGroup} cancel && goto captureleave ||',
        ], $this->_capturePost([
            'param captureMenu prepare',
            'param captureName ${captureName}',
            'isset ${captureDescription} && param captureDescription ${captureDescription} ||',
            'param captureGroup ${captureGroup}',
        ]));
        $this->_parseMe(['capturenew' => $this->_captureLeave($lines)]);
    }

    private function _captureConfirmation(array $details, string $token, string $action, string $label): void
    {
        $lines = MenuBackground::current()->titleLines(self::_setSafe(_('Confirm capture')));
        foreach ($details as $detail) {
            $lines[] = 'item --gap ' . self::_setSafe($detail);
        }
        $lines = array_merge($lines, [
            'item ' . $action . ' ' . self::_setSafe($label),
            'item cancel ' . self::_setSafe(_('Cancel')),
            'choose --default cancel captureAction || set captureAction cancel',
        ], $this->_capturePost(['param captureMenu ${captureAction}', 'param captureToken ' . $token]));
        $this->_parseMe(['captureconfirmation' => $this->_captureLeave($lines)]);
    }

    private function _captureLeave(array $lines): array
    {
        return array_merge($lines, [
            ':captureleave',
            'clear username',
            'clear password',
            'echo ' . self::_setSafe(_('Restart into network boot to choose another operation.')),
            ':captureleavewait',
            'sleep 3600 || goto captureleavewait',
            'goto captureleavewait',
        ]);
    }

    private function _captureStop(string $text): void
    {
        $this->_parseMe(['capturestop' => $this->_captureLeave(['echo ' . self::_setSafe($text)])]);
    }

    /**
     * Select a source after the console login and host checks.
     */
    private function _selectPxeDeploy($imageID, int $userID): void
    {
        $submitted = self::hasRequestParam('archiveGeneration');
        if (!$submitted && (!$imageID || 1 !== (int)self::getSetting('FOG_PXE_ARCHIVE_DEPLOY'))) {
            $this->setTasking($imageID, $userID);
            return;
        }
        try {
            $id = filter_var($imageID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $id || !BootPin::imageInScope($id, $userID)) {
                throw new DeployRefused(_('That image is not in a site this account manages.'));
            }
            $image = new Image($id);
            if ($submitted) {
                $generation = $this->_pxeArchiveGeneration($image);
                if (null !== $generation) {
                    $this->_startPxeArchive($image, $generation, $this->_signedInName);
                    return;
                }
            } elseif ($this->_pxeArchiveMenu($image, [
                'param imageID ' . (int)$image->get('id'),
                'param qihost 1',
                'param username ${username}',
                'param password ${password}',
            ])) {
                return;
            }
            $this->setTasking($imageID, $userID);
        } catch (\Exception $error) {
            $this->_pxeArchiveRefusal($error);
        }
    }

    /**
     * Validate the posted choice against the image authorized in this request.
     */
    private function _pxeArchiveGeneration(Image $image): ?int
    {
        $choice = self::requestParam('archiveGeneration', 'current');
        if ('current' === $choice) {
            return null;
        }
        if (1 !== (int)self::getSetting('FOG_PXE_ARCHIVE_DEPLOY')) {
            throw new DeployRefused(_('Archived deployment from PXE is disabled'));
        }
        $generation = is_string($choice) && 1 === preg_match('/^(0|[1-9][0-9]*)$/D', $choice)
            ? filter_var($choice, FILTER_VALIDATE_INT) : false;
        $imageID = (int)$image->get('id');
        if (false === $generation || !$image->isValid() || !$image->get('isEnabled')
            || !(new ImageArchiveManager())->deploymentNodeIDs($imageID, $generation)
            || !(new ImageManifestFileManager())->hasGeneration($imageID, $generation)
        ) {
            throw new DeployRefused(_('The selected archive generation is unavailable'));
        }
        return $generation;
    }

    /**
     * Offer archive rows with a capture manifest on the authorized image.
     */
    private function _pxeArchiveMenu(Image $image, array $params, array $details = []): bool
    {
        if (1 !== (int)self::getSetting('FOG_PXE_ARCHIVE_DEPLOY')
            || !$image->isValid() || !$image->get('isEnabled')
        ) {
            return false;
        }
        try {
            $imageID = (int)$image->get('id');
            $archives = new ImageArchiveManager();
            $recorded = $archives->deploymentChoices($imageID);
            $manifests = new ImageManifestFileManager();
            $items = [];
            foreach (array_reverse($archives->forImage($imageID)) as $row) {
                $generation = $row['generation'];
                if ('archived' !== $row['state'] || isset($items[$generation])
                    || !array_key_exists($generation, $recorded)
                ) {
                    continue;
                }
                $bytes = $manifests->generationSize($imageID, $generation);
                if (null === $bytes) {
                    continue;
                }
                $label = sprintf(
                    _('Generation %1$d - %2$s - %3$s bytes - Verified during preparation'),
                    $generation,
                    $row['created'],
                    number_format($bytes, 0)
                );
                if ('' !== $row['label']) {
                    $label .= ' - ' . $row['label'];
                }
                if (!$recorded[$generation]) {
                    $label .= ' - ' . _('settings not recorded');
                }
                $items[$generation] = sprintf('item %d %s', $generation, self::_setSafe($label));
            }
        } catch (\Exception $error) {
            $this->_pxeArchiveRefusal($error);
            return true;
        }
        if (!$items) {
            return false;
        }
        $this->_parseMe([
            'archivegenerationmenu' => array_merge(
                self::_archDetect(),
                MenuBackground::current()->titleLines(self::_setSafe(_('Select image generation'))),
                [
                    'item --gap ' . self::_nameSafe($image->get('name')),
                ],
                $details,
                ['item current ' . self::_setSafe(_('Current'))],
                array_values($items),
                [
                    'item archiveback ' . self::_setSafe(_('Back')),
                    'choose --default current archiveGeneration || goto archiveback',
                    'iseq ${archiveGeneration} archiveback && goto archiveback ||',
                ],
                $this->_chainParams(
                    array_merge($params, self::_extraArgsLine(), ['param archiveGeneration ${archiveGeneration}']),
                    false,
                    true
                ),
                [
                    'goto bootlogin',
                    ':archiveback',
                    'clear bootpin',
                    'clear username',
                    'clear password',
                ],
                $this->_chainParams([], false),
                [':bootme', ':bootlogin', $this->_bootChain(true)]
            ),
        ]);
        return true;
    }

    /**
     * The extraargs of this request as a param line, so that a shutdown or a
     * debug that a menu item asks for survives one more menu.
     *
     * @return string[] One line, or none.
     */
    private static function _extraArgsLine(): array
    {
        $extra = trim(self::_setSafe(self::_extraArgs()), " \"\\");
        return '' === $extra ? [] : ['param extraargs "' . $extra . '"'];
    }

    /**
     * Queue the native archived unicast task and enter its normal boot flow.
     */
    private function _startPxeArchive(Image $image, int $generation, string $owner): void
    {
        try {
            if (NodeWrites::active()) {
                throw new DeployRefused(_('Archived PXE deployment must start on the main server'));
            }
            $type = $this->_taskTypeItem(TaskType::DEPLOY);
            if (!$type) {
                $this->_noTaskType(TaskType::DEPLOY);
                return;
            }
            $extra = self::_extraArgs();
            if (!self::$Host->isValid() || self::$Host->get('pending')) {
                $this->_queueHostlessArchive($image, $generation, $owner, $type, $extra);
                return;
            }
            $disk = 1 === (int)self::getSetting('FOG_DISKSELECT_CONSOLE')
                && '' === trim((string)self::$Host->get('kernelDevice')) ? 2 : 0;
            self::$Host->createImagePackage(
                $type,
                'AutoRegTask',
                self::_wantsShutdown($extra),
                self::_wantsDebug($extra),
                -1,
                false,
                $owner,
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                NodeAddress::FAMILY_AUTO,
                0,
                (int)$image->get('id'),
                $disk,
                false,
                $generation
            );
            $this->_endPinRow(Audit::ALLOWED, 'used to deploy by host');
            $this->_chainBoot(false, true);
        } catch (\Exception $error) {
            $this->_pxeArchiveRefusal($error);
        }
    }

    /**
     * Select a serving node for a hostless task after login or PIN approval.
     */
    private function _queueHostlessArchive(Image $image, int $generation, string $owner, $type, string $extra): void
    {
        $reason = self::_hostlessFirmwareRefusal();
        if ('' !== $reason) {
            throw new DeployRefused($reason);
        }
        $nodes = (new ImageArchiveManager())->deploymentNodeIDs((int)$image->get('id'), $generation);
        $scope = self::scopeNode(
            $image,
            (string)self::$remoteaddr,
            [],
            static function ($group, $node) use ($nodes): bool {
                return in_array((int)$node->get('id'), $nodes, true)
                    && 1 === (int)$node->get('isEnabled') && (int)$node->get('maxClients') > 0;
            },
            self::$Host,
            // The archive is verified during preparation. Current is not a candidate.
            true,
            // One client reads it over NFS, so an extra address counts (#4182).
            true
        );
        $node = null !== $scope ? $scope[1] : self::$Host->resolveStorageTarget($image, $type, false, $generation)['node'];
        // Prefer an address the MAC filter keeps. When it drops every one,
        // take what the machine sent: the retry looks the task up by that.
        $macs = array_map('strtolower', array_map('strval', self::$requestMacs ?: self::$postedMacs));
        $mac = self::_postedMac();
        if (!in_array($mac, $macs, true)) {
            $mac = (string)(reset($macs) ?: '');
        }
        $arch = self::$Host->isValid()
            ? (string)self::$Host->get('arch')->get('name')
            : (string)self::requestParam('arch', '');
        $askDisk = 1 === (int)self::getSetting('FOG_DISKSELECT_CONSOLE')
            && '' === trim((string)self::getSetting('FOG_NONREG_DEVICE'));
        $token = BootToken::issueArchive(
            $image,
            $node,
            $generation,
            $mac,
            $owner,
            $arch,
            self::_wantsShutdown($extra),
            self::_wantsDebug($extra),
            $askDisk
        );
        $this->_endPinRow(Audit::ALLOWED, 'used to deploy by host');
        $this->_bootPxeArchive($token);
    }

    /**
     * Resume the same authorized hostless task using its existing boot token.
     * Preparing sends a timed retry and never prints a FOS kernel line.
     */
    private function _bootPxeArchive(string $token): void
    {
        try {
            if (NodeWrites::active()
                || 1 !== (int)self::getSetting('FOG_PXE_ARCHIVE_DEPLOY')
                || (self::$Host->isValid() && !self::$Host->get('pending'))
            ) {
                throw new DeployRefused(_('The archived boot task is no longer available for this client'));
            }
            $task = BootToken::taskFor(self::$postedMacs, $token);
            if (!$task->isValid() || !ArchiveUnicast::selected($task)) {
                throw new DeployRefused(_('The archived boot task is no longer available for this client'));
            }
            $this->_printHostlessArchive($task, strtolower(trim($token)));
        } catch (ArchivePreparing $error) {
            $this->_parseMe([
                'archivebootretry' => array_merge(
                    ['clear bootpin', 'echo ' . self::_setSafe($error->getMessage()), 'sleep 15'],
                    $this->_chainParams(['param archiveBoot ' . strtolower(trim($token))], true, true, false)
                ),
            ]);
        } catch (\Exception $error) {
            $this->_pxeArchiveRefusal($error);
        }
    }

    /**
     * Build the FOS boot line from the verified native archive task.
     */
    private function _printHostlessArchive(Task $task, string $token): void
    {
        $node = new StorageNode((int)$task->get('storagenodeID'));
        $type = $task->getTaskType();
        $image = $task->getImage();
        $host = self::$Host;
        self::$Host = new Host();
        try {
            // service/hostinfo.php answers a registered host only, so FOS uses
            // the values on this line, as falseTasking() sends them.
            $args = array_values(array_filter(
                self::taskKernelArgs($task, $type, $image, $node, null, ''),
                static function ($arg): bool {
                    return 'taskinfo=1' !== $arg;
                }
            ));
            // The iPXE kernel line carries the arguments of a pending host.
            if ($host->isValid() && self::_wantsShutdown($host->get('kernelArgs'))) {
                $args[] = 'shutdownforced=1';
            }
            $device = (string)self::getSetting('FOG_NONREG_DEVICE');
            if ('' !== $device) {
                $args[] = 'fdrive=' . $device;
            }
            $args[] = 'mac=' . $task->get('mac');
            $args[] = 'hostless=1';
            $args[] = 'fogtoken=' . $token;
            TaskBootArm::arm((int)$task->get('id'), (string)self::$remoteaddr, true, (string)$task->get('mac'));
            $this->_kernel = str_replace($this->_storage, '', $this->_kernel);
            $this->_printTasking($args);
        } finally {
            self::$Host = $host;
        }
    }

    /**
     * Expose deployment refusals without sending database faults to iPXE.
     */
    private function _pxeArchiveRefusal(\Exception $error): void
    {
        $this->_endPinRow(
            DeployRefused::isRefusal($error) ? Audit::DENIED : Audit::FAILED,
            $error->getMessage()
        );
        if ($error instanceof DeployRefused) {
            $message = $error->getMessage();
        } else {
            self::logFault($error->getMessage());
            $message = _('The server could not start the archived deployment.');
        }
        $this->_say('archivegenerationrefused', ['clear bootpin', 'echo ' . self::_setSafe($message)], 15);
    }

    /**
     * Sets a tasking element as needed
     *
     * @param mixed    $imgID  The image id to associate
     * @param int|null $userID The account that signed in at the menu, whose
     *                         site scope the image has to be in (#2641)
     *
     * @return void
     */
    public function setTasking($imgID = '', $userID = null)
    {
        $shutdown = self::_wantsShutdown(self::_extraArgs());
        $isdebug = self::_wantsDebug(self::_extraArgs());
        if (!$imgID) {
            $this->printImageList($userID);
            return;
        }
        // The image is the account's choice, so this holds for an
        // unregistered or pending host too.
        if (!BootPin::imageInScope((int)$imgID, $userID)) {
            $this->_say(
                'imageoutofscope',
                ['echo That image is not in a site this account manages.']
            );
            return;
        }
        // A pending host is imaged as an unregistered one: a normal task
        // for it can never check in.
        if (!self::$Host->isValid() || self::$Host->get('pending')) {
            try {
                $this->falseTasking('', new Image($imgID));
            } catch (\Throwable $e) {
                // For example a storage group with no node.
                $this->_sessError($e);
            }
            return;
        }
        if (self::$Host->getImage()->get('id') != $imgID) {
            self::$Host
                ->set('imageID', $imgID)
                ->set('imagename', new Image($imgID));
        }
        if (!self::$Host->getImage()->isValid()) {
            return;
        }
        try {
            $tasktype = Route::getItem('tasktype', TaskType::DEPLOY);
            if (!$tasktype) {
                // Thrown rather than handed to _noTaskType(): the catch below
                // already renders a message from the exception, and this is
                // the one of the three sites that has one.
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        TaskType::DEPLOY
                    )
                );
            }
            self::$Host->createImagePackage(
                $tasktype,
                'AutoRegTask',
                $shutdown,
                $isdebug,
                -1,
                false,
                $this->_signedInName,
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                NodeAddress::FAMILY_AUTO,
                0,
                0,
                // #2640: ask for the target disk when several qualify.
                $this->_consoleDiskSelect(self::$Host->getImage())
            );
            $this->_chainBoot(false, true);
        } catch (\Exception $e) {
            // The message can carry an image name: strip iPXE syntax only
            // (_setSafe), so the whole message still reaches the screen.
            $this->_say(
                'fail',
                [
                    '#!ipxe',
                    sprintf('echo %s', self::_setSafe(self::_failText($e))),
                ],
                3,
                false
            );
        }
    }
    /**
     * No menu definition
     *
     * @return void
     */
    public function noMenu()
    {
        $Send['nomenu'] = [
            "$this->_bootexittype"
        ];
        $this->_parseMe($Send);
        exit();
    }
    /**
     * Generates a menu item listing
     *
     * @param object $option the menu item to work with
     * @param string $desc   the description
     *
     * @return array
     */
    private function _menuItem($option, $desc)
    {
        $name = IpxeScriptCheck::menuLabel($option->name);
        $hotkey = ' ';
        if ($option->hotkey) {
            if ($option->keysequence) {
                $hotkey = sprintf(
                    ' --key %s ',
                    $option->keysequence
                );
            }
        }
        return ["item{$hotkey}{$name} {$desc}"];
    }
    /**
     * The options of the menu
     *
     * A protected item (#2254) is a stub at every level: its own script, or
     * its menu, is never in a menu. Choosing it asks for the password and
     * posts it to boot.php, which checks the password of every protected
     * item on the path (menuItem()). Only that check, through $unlocked,
     * gets the script itself.
     *
     * @param object $option   the menu item to work with
     * @param mixed  $type     the type of the menu
     * @param array  $path     the protected item ids on the way to the menu
     *                         this item is drawn in, top down, the menu
     *                         itself last when it is protected
     * @param bool   $unlocked true once every password on the path matched
     *
     * @return array
     */
    private function _menuOpt($option, $type, array $path = [], $unlocked = false)
    {
        $name = IpxeScriptCheck::menuLabel($option->name);
        $name = trim(":$name");
        $type = trim($type);
        $Send = [$name];
        $id = (int)$option->id;
        if (!$unlocked && $this->_isProtected($id)) {
            $needsHttps = self::_httpsRefusal();
            if ('' !== $needsHttps) {
                // The password travels in the clear on this boot, so it is
                // not asked for: it never leaves the client.
                return array_merge(
                    $Send,
                    ["echo $needsHttps", 'sleep 5', 'goto MENU']
                );
            }
            // login asks for a username and a password; the username is
            // ignored. Both are cleared at once, so the password stays in
            // the menu variable only, and never rides a later request that
            // posts ${username} or ${password}.
            $path[] = $id;
            return array_merge(
                $Send,
                [
                    'login',
                    'set mp' . $id . ' ${password}',
                    'clear password',
                    'clear username'
                ],
                $this->_chainParams(
                    $this->_submenuParams($id, $path),
                    false
                ),
                [$this->_bootTarget($this->_submenuParams($id, $path))]
            );
        }
        if ((int)($option->submenu ?? 0) === 1) {
            // A submenu is not a script of its own: choosing it asks
            // boot.php for that menu. Its Parameters are not used. The
            // passwords of the protected menus above it go along, or the
            // server would refuse this request.
            return array_merge(
                $Send,
                $this->_chainParams(
                    $this->_submenuParams($id, $path),
                    false
                ),
                [$this->_bootTarget($this->_submenuParams($id, $path))]
            );
        }
        // The script of an item that runs: it posts the passwords it was
        // opened with, to the handler that checks them again (#2254). The
        // path is the menus above it that are protected, and the item itself
        // when it is and was just unlocked.
        $savedCarry = $this->_carry;
        $this->_carry = $path;
        if ($unlocked && $this->_isProtected($id)) {
            $this->_carry[] = $id;
        }
        try {
            return $this->_menuScript($option, $type, $Send);
        } finally {
            $this->_carry = $savedCarry;
        }
    }
    /**
     * The script of one item that runs, after the password stubs.
     *
     * @param object $option the menu item
     * @param string $type   the extra kernel arguments
     * @param array  $Send   the label line so far
     *
     * @return array
     */
    private function _menuScript($option, $type, array $Send)
    {
        if (self::CAPTURE_ITEM === $option->name) {
            return $this->_captureLeave(array_merge(
                $Send,
                ['login || goto captureleave'],
                $this->_capturePost(['param captureMenu list'])
            ));
        }
        // A WinPE entry (#2914) boots wimboot with the media's three files;
        // its Parameters are not used. _filterMenus() has already dropped an
        // entry whose media is missing or incomplete, and every ARM entry.
        // The initrd names are wimboot's. On UEFI the trailing `<name>` does
        // not rename a file (#3029 U0): the media lines work because each
        // URL already ends in that name, and wimboot matches names without
        // case. An injected file with another URL name needs `initrd -n`.
        $winpeID = (int)($option->winpeID ?? 0);
        if ($winpeID > 0) {
            $lines = $this->_winpeLines($winpeID);
            $lines[] = 'boot || goto MENU';
            return self::fastmerge($Send, $lines);
        }
        $params = array_filter(
            array_map(
                'trim',
                explode(
                    "\n",
                    $option->params
                )
            )
        );
        if (count($params ?: [])) {
            if ($type) {
                $index = array_search('params', $params);
                if ($index !== false && is_numeric($index)) {
                    self::arrayInsertAfter(
                        $index,
                        $params,
                        'extra',
                        "param extraargs \"$type\""
                    );
                }
            }
            // The passwords and the platform and SMBIOS fields go in right
            // after `params`. The script jumps to :bootme at the first
            // absent NIC, so a line after its NIC lines is not sent (#3553).
            $lines = array_values($params);
            $withPass = [];
            foreach ($lines as $i => $line) {
                $withPass[] = $line;
                if ('params' === $line) {
                    $withPass = array_merge(
                        $withPass,
                        self::_passLines($this->_carry),
                        self::_missingParams(array_slice($lines, $i + 1))
                    );
                }
            }
            $params = $withPass;
            // An item that asks for a login (its script holds a `login`
            // line) or for a boot PIN (`read bootpin`), or that posts
            // deploymodel (it makes a tasking), chains to the main server on
            // a storage node, so the account or the PIN is checked and the
            // tasking is made there (#2988).
            // Match the command anywhere on a line (`login || goto MENU`)
            // and an item that reads or passes the account or PIN itself.
            $toMain = $this->_loginToMain()
                && (bool)preg_grep(
                    '/(^|[\s;|&])login(\s|$)|\bread\s+bootpin\b'
                    . '|\bparam\s+(username|password|bootpin|menupass\d+|deploymodel)\b/',
                    (array)$params
                );
            $params = trim(implode("\n", (array)$params));
            if ($toMain) {
                $params = str_replace('goto bootme', 'goto bootlogin', $params);
            }
            // Real newlines, one command per line. This used to be written
            // with '\n' inside SINGLE quotes, which PHP emits as a literal
            // backslash-n, so iPXE received one line -- `param sysuuid
            // ${uuid}\ngoto bootme` -- and stored the whole remainder as the
            // sysuuid VALUE. That is why the UUID regex on the write side
            // never matched a menu-item request and only the first request
            // of a boot (default.ipxe) ever recorded anything (#198).
            // A script with no plain `params` line has no place for the
            // fields above, so its SMBIOS lines stay here at the end.
            if (!in_array('params', $withPass, true)) {
                $params .= "\n" . implode("\n", self::_smbiosParams());
            }
            $params .= "\n" . ($toMain ? 'goto bootlogin' : 'goto bootme');
            $Send = self::fastmerge($Send, [$params]);
        }
        // Keyed on pxeName, NOT pxeID.
        //
        // pxeMenu has an auto_increment primary key and is user-writable from
        // iPXE Menu Customization, so "the next free id" is only ever true of
        // a pristine install. Any site that had added a custom menu item held
        // id 14 already, the seeding INSERT was silently ignored (INSERT
        // IGNORE against a taken primary key does nothing), and the item never
        // appeared -- while a fresh install got it every time. Worse in the
        // other direction: keying the behavior on the id meant that site's
        // OWN custom entry would have started chaining to MokManager.
        //
        // Matching on the name removes the id from the contract entirely, so
        // the row can be seeded with whatever id auto_increment hands out and
        // nothing has to be moved out of the way.
        //
        // The numeric cases below are left alone deliberately: 1, 2 and 11 are
        // seeded by the very first pxeMenu INSERT, which every install on
        // earth ran before any admin could have added a row, so their ids are
        // settled history rather than an assumption.
        if ('fog.enrollsecureboot' === $option->name) {
            return self::fastmerge($Send, $this->_enrollSecureBootChoice());
        }
        switch ($option->id) {
            case 1:
                $Send = self::fastmerge(
                    $Send,
                    ["$this->_bootexittype || goto MENU"]
                );
                break;
            case 2:
                $Send = self::fastmerge($Send, $this->_memtestChoice());
                break;
            case 11:
                $Send = self::fastmerge(
                    $Send,
                    count($this->_carry) > 0
                    // advanced.php checks the passwords too.
                    ? array_merge(
                        ['params', 'param mac0 ${net0/mac}'],
                        self::_passLines($this->_carry),
                        [
                            'chain -ar ' . $this->_serviceBase(true)
                            . '/ipxe/advanced.php##params || goto MENU'
                        ]
                    )
                    : [
                        "chain -ar $this->_booturl/ipxe/advanced.php || "
                        . "goto MENU"
                    ]
                );
                break;
            default:
                if (!$params) {
                    $confirmReboot = self::intermediateRebootArg();
                    if ($confirmReboot !== '') {
                        $type .= " $confirmReboot";
                        // Keep the registration-only flag for FOS with #303.
                        if (preg_match('/(?:^|\s)mode=(?:manreg|autoreg)(?:\s|$)/', $type)) {
                            $type .= ' sbregconfirmreboot=1';
                        }
                    }
                    $Send = self::fastmerge(
                        $Send,
                        array_merge(
                            // irqpoll as every task has it (#4588).
                            $this->_kernelLines(
                                "$this->_kernel $this->_loglevel $type irqpoll"
                            ),
                            [$this->_initrdLine(), 'boot || goto MENU']
                        )
                    );
                }
        }
        return $Send;
    }
    /**
     * The memtest boot lines, or a refusal on an architecture that has no
     * Memtest86+ build.
     *
     * Memtest86+ 6.0 and later is a single file that boots two ways: a
     * legacy BIOS loads it through the Linux boot protocol, so iPXE boots
     * it with `kernel`; UEFI firmware loads it as a PE, so iPXE boots it
     * with `chain`. Which one this client needs is what ${platform} says.
     * The memdisk chain this replaced (memdisk + a Memtest86+ 5.01 ISO)
     * was a 16-bit loader that UEFI clients refused with "Exec format
     * error" (#321).
     *
     * `chain` does not return on success, so on UEFI the lines after it
     * are only reached on failure. The BIOS branch is jumped over rather
     * than left to `||` fall-through, because `iseq ... && chain ... ||
     * kernel ...` would run the BIOS loader on a UEFI client whose chain
     * had just failed.
     *
     * _filterMenus() normally keeps the menu entry off an ARM screen
     * entirely, so the refusal is only reached by a scheduled memtest task
     * (which is created server-side, where the host's architecture is not
     * knowable) or by a site that pointed a custom entry at this behavior.
     *
     * @param string $onFail what to append when the boot fails or is refused
     *
     * @return array
     */
    private function _memtestChoice($onFail = ' || goto MENU')
    {
        if (!self::_arch()['memtest']) {
            return [
                sprintf(
                    'echo Memtest86+ publishes no build for %s, so it '
                    . 'cannot run here.',
                    self::_arch()['label']
                ),
                'sleep 5' . $onFail,
            ];
        }

        return [
            'iseq ${platform} efi && goto fog.memtest.efi ||',
            "kernel $this->_memtest",
            'boot' . $onFail,
            ':fog.memtest.efi',
            "chain $this->_memtest" . $onFail,
        ];
    }
    /**
     * Builds the iPXE choice for pxeID 14, "Enroll Secure Boot Key".
     *
     * Always shown (pxeRegOnly=2), so a technician never has to repoint a
     * client's boot file just to enroll its MOK -- the same signed
     * snponly.efi/shim chain every other client reaches already gets them
     * here. If this server never configured kernel signing there is
     * nothing to enroll, so this returns a message rather than attempting
     * a chain to a target that was never staged.
     *
     * The choice itself does not chain MokManager. It chains back to
     * boot.php with `sbenroll`, and sbEnroll() answers with the MokManager
     * script. That round trip is the only moment the server hears that
     * this machine is enrolling, so it is where the host record is written
     * (#1869). Without it, MokManager enrolled the key and the host page
     * still said "Never reported".
     *
     * @return array
     */
    private function _enrollSecureBootChoice()
    {
        $refusal = $this->_enrollSecureBootRefusal();
        if ($refusal) {
            return array_merge($refusal, ['sleep 5', 'goto MENU']);
        }

        return array_merge(
            $this->_chainParams(['param sbenroll 1'], false),
            [$this->_bootTarget(['param sbenroll 1'])]
        );
    }
    /**
     * Why this machine cannot enroll the key from the menu, or [] if it can.
     *
     * Shared by the menu choice and sbEnroll(), because sbEnroll() is a
     * request anyone can send and must refuse the same cases.
     *
     * @return array the echo lines, without a sleep
     */
    private function _enrollSecureBootRefusal()
    {
        if (!file_exists(FOG_WEB_DIR . DS . 'service/secureboot' . DS . 'MOK.der')) {
            return [
                'echo Secure Boot signing is not configured on this FOG '
                . 'server.',
                'echo Nothing to enroll -- returning to the menu...',
            ];
        }
        // An empty mokManager is an architecture with no signed shim to
        // chain -- 32-bit UEFI today. The per-arch binary name lives in
        // _arch(); this only has to know whether there is one.
        $arch = self::_arch();
        if (!$arch['mokManager']) {
            return [
                sprintf(
                    'echo No signed Secure Boot shim exists for %s UEFI.',
                    $arch['label']
                ),
                'echo Returning to the menu...',
            ];
        }

        return [];
    }
    /**
     * Records the enrollment attempt, then chains MokManager.
     *
     * The answer to the `sbenroll` request _enrollSecureBootChoice() makes.
     *
     * MokManager (mmx64.efi) only shows its "Enroll key from disk" menu
     * when it is the boot target itself -- shim only invokes it when a
     * pending MOK request already exists, which nothing here stages -- so
     * this chains to it directly rather than through the normal shim gate.
     *
     * This is a separate response, not part of the menu script, so there is
     * no MENU label to fall back to. A failed chain returns to the menu
     * through _chainBoot() instead.
     *
     * @return void
     */
    public function sbEnroll()
    {
        // The item's password gates the request it posts (#2254).
        if ($this->_refuseNotVisible('fog.enrollsecureboot')
            || $this->_refuseMenuPassword('fog.enrollsecureboot')
        ) {
            return;
        }
        $refusal = $this->_enrollSecureBootRefusal();
        if ($refusal) {
            $this->_say('sbenrollrefused', $refusal, 5);
            return;
        }
        self::_recordMokPending();
        $mmTarget = "$this->_booturl/" . self::_arch()['mokManager'];
        // iPXE's EFI filesystem driver exposes every image it has downloaded
        // -- kernel, initrd, or a plain imgfetch like this one -- to any EFI
        // app that enumerates SimpleFileSystemProtocol handles. MokManager's
        // own "Enroll key from disk" browser does exactly that, and a normal
        // netboot already puts bzImage/init.xz in front of it this way, so
        // fetching MOK.der here makes it selectable too, without a USB stick
        // -- confirmed on physical hardware. Keep the USB fallback text below
        // regardless, in case a given machine's MokManager only walks handles
        // backed by a real block device.
        $this->_say(
            'sbenroll',
            [
                "imgfetch $this->_booturl/secureboot/MOK.der MOK.der || "
                . "echo Could not fetch MOK.der over the network.",
                // No quotes in the text: iPXE's tokenizer treats them as
                // quoting and strips them, so they would vanish anyway.
                'echo MOK.der has been downloaded into memory as MOK.der --',
                'echo look for it under Enroll key from disk.',
                'echo MokManager gives up after about 10 seconds with no',
                'echo keypress, and reboots if left idle for a few minutes --',
                'echo be ready before it appears.',
                'echo If it is not listed there, have MOK.der on a',
                'echo FAT-formatted USB stick in this machine instead.',
                'sleep 8',
                "chain -ar $mmTarget || goto sbenrollfail",
                ':sbenrollfail',
                'echo Could not load the Secure Boot enrollment menu.',
            ],
            5
        );
    }
    /**
     * Write `mok-pending` and this server's certificate onto the host.
     *
     * `mok-pending` because that is all the server knows: MokManager was
     * opened for this certificate. Nothing reports whether the technician
     * finished the enrollment. The host page tells the admin how to confirm
     * it (#1869).
     *
     * A confirmed record of the certificate served today is left alone.
     * That is db, trusted, mok or manual with a matching fingerprint. A
     * second attempt on a machine that already trusts the key must not
     * downgrade that record to "not confirmed". Everything else is
     * overwritten: no record, an earlier pending attempt, or a record of
     * a superseded certificate, which is the re-enrollment case.
     *
     * Advisory, like everything boot.php writes. This request is
     * unauthenticated, so anyone who knows a MAC can send it. The worst it
     * can write is "an enrollment was started and not confirmed", and it
     * can never overwrite a confirmed one. See ADR 0029.
     *
     * @return void
     */
    private static function _recordMokPending()
    {
        if (!self::$Host->isValid()) {
            return;
        }
        $served = SecureBootState::serverFingerprint();
        if ('' === $served) {
            return;
        }
        $fresh = SecureBootState::enrollmentFreshness(
            self::$Host->get('sbenrollcert'),
            $served
        );
        if (SecureBootState::FRESH === $fresh
            && 'mok-pending' !== (string)self::$Host->get('sbenrollvia')
        ) {
            return;
        }
        // A storage node writes nothing (#2988, ADR 0062): it sends the
        // fingerprint it served, and the main server stamps the time.
        if (!NodeWrites::route(
            ['op' => 'hostMok', 'host' => (int)self::$Host->get('id'), 'cert' => $served]
        )) {
            return;
        }
        (new HostManager())->update(
            ['id' => self::$Host->get('id')],
            '',
            [
                'sbenrolled' => self::niceDate()->format('Y-m-d H:i:s'),
                'sbenrollvia' => 'mok-pending',
                'sbenrollcert' => $served,
            ]
        );
    }
    /**
     * Drops the menu entries this machine could not act on.
     *
     * Three reasons, one pass. They were three near-identical
     * array_filter() blocks; the reasons differ, the mechanism does not.
     *
     * Every one matches on pxeName, NEVER pxeID. pxeMenu is user-writable
     * from iPXE Menu Customization and has an auto_increment primary key,
     * so the seeded rows only sit at their documented ids on a pristine
     * install. Keyed by id, a site whose own custom entry happened to land
     * on 14, 15 or 2 would have had THAT entry hidden instead.
     *
     * @param array $Menus the menu rows to filter
     *
     * @return array
     */
    private function _filterMenus($Menus)
    {
        $hide = [];
        foreach ((array)$Menus as $captureEntry) {
            if ($captureEntry->name === self::CAPTURE_ITEM
                && (!self::$Host->isValid() || self::$Host->get('pending')
                    || self::$Host->isMaintenanceOnly() || !$this->_clientCaptureCompatible())
            ) {
                $hide[] = self::CAPTURE_ITEM;
                break;
            }
        }
        /**
         * "Enroll Secure Boot Key (MOK attended setup)" and its unattended
         * sibling are both meaningless on a legacy BIOS boot: there is no
         * UEFI variable store to enroll into, so every route out of them --
         * MokManager, and the FOS task behind mode=enrollsb -- can only
         * fail. Both carry pxeRegOnly=2 so a technician never has to
         * repoint a client's boot file to reach them, and that "always
         * shown" is what puts them in front of BIOS clients too.
         *
         * Gate on platform, not arch: ia32 UEFI is still UEFI (it gets a
         * different refusal, with its own reason, in
         * _enrollSecureBootChoice()), and a 64-bit CPU booted in CSM mode
         * is not UEFI at all -- so arch answers a different question than
         * the one being asked here.
         *
         * Only hide when the platform is positively known not to be EFI.
         * default.ipxe and every chain this class emits post
         * "param platform ${platform}", so it is reliably present; but an
         * absent value means unknown, and hiding a working option from a
         * UEFI client is a worse failure than showing a dead one to a BIOS
         * client.
         *
         * FOS keeps its own check (fog.enrollsb refuses BIOS/CSM
         * explicitly). This is not redundant: a task scheduled server-side
         * cannot know how the host will next boot, and a host that is BIOS
         * today may be UEFI tomorrow. This hides what cannot work; FOS
         * explains what happened.
         */
        if (self::hasRequestParam('platform')
            && self::requestParam('platform') != 'efi'
        ) {
            $hide[] = 'fog.enrollsecureboot';
            $hide[] = 'fog.enrollsecurebootunattended';
        }
        /**
         * The unattended enroll (mode=enrollsb) only auto-enrolls when
         * PK.auth, KEK.auth and db.auth all exist in service/secureboot/ --
         * fog-build-sb-authvars' output, the same directory MOK.der already
         * lives in. Without all three the task type itself has nothing
         * valid to write and refuses (see schema step 323), so hide the PXE
         * entry point rather than advertise a choice that can only fail.
         * The attended item is unaffected: it only ever needed MOK.der,
         * checked separately inside _enrollSecureBootChoice().
         */
        $authDir = FOG_WEB_DIR . DS . 'service/secureboot' . DS;
        if (!file_exists($authDir . 'PK.auth')
            || !file_exists($authDir . 'KEK.auth')
            || !file_exists($authDir . 'db.auth')
        ) {
            $hide[] = 'fog.enrollsecurebootunattended';
        }
        /**
         * Memtest86+ publishes no aarch64 build, so on ARM the entry could
         * only ever drop the machine back to the menu with an iPXE error. Hidden
         * here rather than refused inside _menuOpt() for the same reason
         * the Secure Boot items are: an option that cannot work should not
         * be on the menu. _menuOpt() keeps its own guard for the case where
         * a site has pointed a custom entry at the same behavior.
         */
        if (!self::_arch()['memtest']) {
            $hide[] = 'fog.memtest';
        }
        // Deploy by hardware model (#3584): only where there is an image to
        // deploy, and never for a registered host. Asked only when the entry
        // is among the rows.
        foreach ((array)$Menus as $Menu) {
            if (!$this->_keepDeployModel
                && 'fog.deploymodel' === $Menu->name
                && !self::_modelImagesOffered()
            ) {
                $hide[] = 'fog.deploymodel';
                break;
            }
        }
        /**
         * A WinPE entry (#2914) is hidden when its media cannot boot: the
         * row is gone, or a file is missing (!isComplete()). Without this an
         * entry with no params falls through to a FOS boot in
         * _menuScript(), which is not what the entry names. wimboot is an
         * x86 program, so the entry is hidden on ARM too. Matched by pxeID,
         * unlike the names above: a custom entry has no seeded name. A
         * hidden default falls back in _countdownChoice(). The shipped
         * wimboot is not a 32-bit UEFI program either (#2969), so the entry
         * is hidden there too. ${arch} cannot tell: the cpuid upgrade makes
         * a 64-bit CPU on 32-bit UEFI firmware report x86_64. The iPXE
         * binary's own ${buildarch} (i386 for bin-i386-efi) and ${platform}
         * (efi) can. An absent value means unknown, so the entry shows, as
         * it does for an iPXE binary that does not post buildarch.
         */
        $hideIDs = [];
        foreach ((array)$Menus as $Menu) {
            $maintenanceMode = array_search($Menu->name, MaintenanceInventory::MENUS, true);
            if ($maintenanceMode !== false
                && (self::$Host->isValid() || !MaintenanceInventory::enabled($maintenanceMode)
                    || ($maintenanceMode === MaintenanceInventory::UPDATE
                        && 'https' !== parse_url($this->_kernelWeb[0], PHP_URL_SCHEME)))
            ) {
                $hideIDs[(int)$Menu->id] = true;
                continue;
            }
            $winpeID = (int)($Menu->winpeID ?? 0);
            if ($winpeID < 1) {
                continue;
            }
            if (self::_arch()['isArm'] || self::_isEfi32()
                || !self::_winpeUsable($winpeID)
            ) {
                $hideIDs[(int)$Menu->id] = true;
            }
        }
        if (count($hide ?: []) < 1 && count($hideIDs) < 1) {
            return $Menus;
        }

        return array_values(
            array_filter(
                (array)$Menus,
                function ($Menu) use ($hide, $hideIDs) {
                    return !in_array($Menu->name, $hide, true)
                        && !isset($hideIDs[(int)$Menu->id]);
                }
            )
        );
    }

    /**
     * Whether this machine can be offered Deploy by Hardware Model (#3584):
     * some model holds an enabled image, and the machine is not registered.
     *
     * @return bool
     */
    private static function _modelImagesOffered(): bool
    {
        return self::_hasModelImages() && !self::_isRegisteredMachine();
    }

    /**
     * Whether any hardware model holds an enabled image (#3584).
     *
     * @return bool
     */
    private static function _hasModelImages(): bool
    {
        return 0 < (int)self::$DB->query(
            'SELECT COUNT(*) AS `c` FROM `hardwareModelImageAssoc` '
            . 'INNER JOIN `images` ON `imageID` = `hmiaImageID` '
            . 'WHERE `imageEnabled` = 1'
        )->fetch()->get('c');
    }

    /**
     * Whether the machine of this request is a registered one (#3584).
     *
     * The menu filter and deployModel() both ask here, so what is shown and
     * what is allowed cannot differ. A pending host is not registered. A
     * machine is registered when:
     *  - the request resolved to a host;
     *  - the firmware is read and names a host, in `log` mode too;
     *  - a posted address belongs to a host, whatever the flags of the
     *    address are. One exception: the firmware is read and it
     *    contradicts that host (MachineIdentity::hardwareClash()). Another
     *    machine then uses the address, such as a shared USB adapter.
     *
     * @return bool
     */
    private static function _isRegisteredMachine(): bool
    {
        if (self::$Host->isValid() && !self::$Host->get('pending')) {
            return true;
        }
        $ids = self::_requestedIdentity();
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        $firmware = 'off' !== $mode;
        // resolveHostBySmbios() never answers a pending host.
        if ($firmware
            && strlen(implode('', $ids))
            && HostManager::resolveHostBySmbios($ids)
        ) {
            return true;
        }
        if (!self::$postedMacs) {
            return false;
        }
        $hostIDs = Route::getIds(
            'macaddressassociation',
            ['mac' => self::$postedMacs],
            'hostID'
        );
        foreach (array_unique(array_map('intval', (array)$hostIDs)) as $hostID) {
            $Host = new Host($hostID);
            if (!$Host->isValid() || $Host->get('pending')) {
                continue;
            }
            if ($firmware
                && null !== MachineIdentity::hardwareClash($hostID, $ids, $mode)
            ) {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * Why this client cannot boot WinPE for a WIM task, '' when it can.
     *
     * wimboot runs on x86_64 BIOS and 64-bit UEFI only, the same test that
     * hides a WinPE menu entry. The boot origin must be https with a pin,
     * because the injected files carry the pin and the script that wipes
     * the disk.
     *
     * @return string
     */
    protected function _winpeClientRefusal(): string
    {
        if (self::_arch()['isArm'] || self::_isEfi32()) {
            return parent::_winpeClientRefusal();
        }
        if (!$this->_isPinnedWinpeBoot()) {
            return _('WIM imaging needs an https boot address with a TLS pin for the FOG server.');
        }
        return '';
    }

    /**
     * The web address and bare pin this boot gives WinPE: the kernel line's
     * web= and fogpin=, which service/winpe/config.php also serves.
     *
     * @return array [string web, string pin]
     */
    protected function _winpeWeb(): array
    {
        return $this->_kernelWeb;
    }

    /**
     * Whether this client is 32-bit UEFI, which wimboot does not run on.
     *
     * @return bool
     */
    private static function _isEfi32(): bool
    {
        return 'efi' === strtolower(trim((string)self::requestParam('platform', '')))
            && 'i386' === strtolower(trim((string)self::requestParam('buildarch', '')));
    }

    /**
     * Require a native TLS pin for the actual HTTPS boot origin.
     *
     * @return bool
     */
    private function _isPinnedWinpeBoot(): bool
    {
        if ('https' !== parse_url($this->_booturl, PHP_URL_SCHEME)) {
            return false;
        }
        list($url, $pinArg) = FosTlsPin::kernelWeb($this->_booturl);
        $prefix = ' fogpin=';
        return $url === $this->_booturl
            && 0 === strpos($pinArg, $prefix)
            && FosTlsPin::isPin(substr($pinArg, strlen($prefix)));
    }

    /**
     * The native wimboot payload, shared by a menu item and a host task.
     *
     * @param int   $mediaID    The selected media
     * @param bool  $forWimTask Keep task assets on the admitted HTTPS origin
     * @param array $inject     name => URL of the files to inject, each
     *                          fetched as `initrd -n <name> <url>`
     *
     * @return array
     */
    private function _winpeLines(int $mediaID, bool $forWimTask = false, array $inject = []): array
    {
        $base = "$this->_booturl/ipxe/winpe/$mediaID";
        $site = $forWimTask ? null : $this->_winpeSite($mediaID);
        $lines = ["kernel $this->_booturl/ipxe/wimboot"];
        // Prefer a site node whose media the master verified (#2914).
        foreach (['bcd' => 'BCD', 'sdi' => 'boot.sdi', 'wim' => 'boot.wim'] as $key => $name) {
            $master = "$base/" . WinpeStore::FILENAMES[$key];
            if (null === $site) {
                $lines[] = "initrd $master $name";
                continue;
            }
            $lines[] = sprintf(
                'initrd --timeout 10000 %s%s %s || initrd %s %s',
                $site['base'],
                SiteBootFiles::urlPath(SiteBootFiles::winpeFileName($mediaID, $key)),
                $name,
                $master,
                $name
            );
        }
        // -n names the file for UEFI, which ignores the trailing name. The
        // trailing name is the CPIO name on BIOS, where iPXE wraps an
        // initrd in a CPIO header only when it has one; without it wimboot
        // stops with "Bad CPIO magic" (#3029 U4 lab).
        foreach ($inject as $name => $url) {
            $lines[] = "initrd -n $name $url $name";
        }
        return $lines;
    }
    /**
     * The site node that serves one WinPE media to this client, or null.
     *
     * The scope and node lookups run once per request, whatever the number
     * of WinPE entries, and each media is picked once.
     *
     * @param int $id the winpeMedia id
     *
     * @return array|null nodeID and base
     */
    private function _winpeSite($id)
    {
        if (array_key_exists($id, $this->_winpePicks)) {
            return $this->_winpePicks[$id];
        }
        if (null === $this->_winpeIo) {
            $scope = null;
            $nodes = null;
            $this->_winpeIo = [
                // A pinned host's scope decides, as for the boot files
                // (#2959); no host or an invalid one uses the address.
                'scope' => function ($ip, ?Host $Host = null) use (&$scope) {
                    if (null === $scope) {
                        $scope = [NetworkScopes::scopeForHost(
                            $Host,
                            $ip,
                            (new NetworkScopeManager())->all()
                        )];
                    }
                    return $scope[0];
                },
                'siteNodes' => function ($ip, ?Host $Host = null) use (&$nodes) {
                    if (null === $nodes) {
                        $nodes = NetworkScopes::siteNodesForHost($Host, $ip);
                    }
                    return $nodes;
                },
            ];
        }
        $pick = SiteBootFiles::pickWinpe(
            (string)self::$remoteaddr,
            SiteBootFiles::isHttpsBoot() ? 'https' : 'http',
            (int)$id,
            $this->_winpeIo,
            self::$Host
        );
        if (null !== $pick) {
            SiteBootFiles::logPick($pick, (string)self::$remoteaddr);
        }
        return $this->_winpePicks[$id] = $pick;
    }
    /**
     * Whether a WinPE media row exists and holds all three files.
     *
     * @param int $id the winpeMedia id
     *
     * @return bool
     */
    private static function _winpeUsable($id)
    {
        $media = new WinpeMedia((int)$id);
        return $media->isValid() && $media->isComplete();
    }
    /**
     * The pxemenuoptions regMenu values this host is shown.
     *
     * 0 is not registered, 1 registered, 2 all, 6 pending, and 3, 4 and 5 are
     * debug, advanced and advanced-login. The menu builder and the refusal in
     * _refuseUnregistered() both call this, so what the menu hides is exactly
     * what the handlers refuse.
     *
     * @return array
     */
    private static function _visibleRegMenus()
    {
        list(
            $AdvLogin,
            $Advanced,
            $regEnabled
        ) = self::getSetting(
            [
                'FOG_ADVANCED_MENU_LOGIN',
                'FOG_PXE_ADVANCED',
                'FOG_REGISTRATION_ENABLED',
            ]
        );
        $RegArrayOfStuff = [
            (
                self::$Host->isValid() ?
                (
                    self::$Host->get('pending') ?
                    6 :
                    1
                ) :
                0
            ),
            2
        ];
        if (!$regEnabled) {
            $RegArrayOfStuff = array_diff($RegArrayOfStuff, [0]);
        }
        if (self::hasRequestParam('debug')) {
            $RegArrayOfStuff[] = 3;
        }
        if ($Advanced) {
            $RegArrayOfStuff[] = (
                $AdvLogin ?
                5 :
                4
            );
        }
        // Ints, so the refusal can compare strictly.
        return array_map('intval', array_values($RegArrayOfStuff));
    }
    /**
     * Refuses a request for a menu item that a network rule hides from this
     * client (#2313), whatever kind of host it is.
     *
     * A client can post an item's name without ever drawing the item, so
     * every handler that acts on an item by name asks here, before any
     * side effect. The rows of that name go through the two network filters
     * of _visibleMenus() (a limited entry, a bound profile's entry). The
     * request passes when one of them is left and every submenu above it is
     * left too. A name with no row is not refused: that is not a network
     * decision, and the handlers keep their own answer for it. The other
     * reasons _visibleMenus() hides an entry are not asked here, so no
     * handler changes for an install that limits no entry.
     *
     * @param string $itemName the pxemenuoptions name of the item
     *
     * @return bool true when it said no, so the caller must stop
     */
    private function _refuseNotVisible($itemName)
    {
        if (!self::_hiddenByNetwork($itemName)) {
            return false;
        }
        $this->_menuRefused();
        return true;
    }
    /**
     * Whether a network rule hides every row of a menu item from this
     * client (#2313).
     *
     * Static, so service/ipxe/advanced.php asks it with no menu object. The
     * limits and the bound profiles are read once each. When the limits
     * cannot be read it fails closed: every item that has a row is hidden,
     * because a read that says "none" would show a limited entry to every
     * network.
     *
     * @param string $itemName the pxemenuoptions name of the item
     *
     * @return bool
     */
    private static function _hiddenByNetwork($itemName)
    {
        $scopes = new NetworkScopeManager();
        $limits = $scopes->menuLimits();
        $bound = $scopes->bound();
        // Nothing is limited and no profile is bound: no network rule can
        // hide the item, so the rows are not read.
        if ([] === $limits && [] === $bound) {
            return false;
        }
        $all = (array)Route::getList('pxemenuoptions', [], 'AND', 'id');
        $named = array_filter(
            $all,
            function ($Menu) use ($itemName) {
                return $Menu->name === $itemName;
            }
        );
        if ([] === $named) {
            return false;
        }
        $shown = self::_byID(
            self::_dropLimitedMenus(
                self::_dropBoundProfileMenus($all, $bound),
                $limits
            )
        );
        foreach ($named as $Menu) {
            if (isset($shown[(int)$Menu->id])
                && self::_parentsVisible($Menu, $shown)
            ) {
                return false;
            }
        }
        return true;
    }
    /**
     * Refuses a deploy or join the menu does not show an unregistered host.
     *
     * Hiding a menu item is not access control: iPXE posts qihost=1 and
     * sessionJoin=1 back with a login, and a client can send either without
     * ever drawing the item. So the handlers ask the same question the menu
     * builder does. A registered host is never refused here. For any other
     * host, at least one row with that name must be visible, as in
     * printDefault(). It fails closed: a missing row is hidden from
     * everyone, so it is refused.
     *
     * @param string $itemName the pxemenuoptions name of the item
     *
     * @return bool true when it said no, so the caller must stop
     */
    private function _refuseUnregistered($itemName)
    {
        if (self::$Host->isValid() && !self::$Host->get('pending')) {
            return false;
        }
        $visible = self::_visibleRegMenus();
        // A row inside a submenu counts only when every submenu above it is
        // shown too: a hidden submenu hides its items (#2254).
        $byID = self::_byID($this->_visibleMenus());
        foreach (Route::getList('pxemenuoptions', ['name' => $itemName]) as $row) {
            if (in_array((int)$row->regMenu, $visible, true)
                && self::_parentsVisible($row, $byID)
            ) {
                return false;
            }
        }
        $this->_say(
            'mustregister',
            ['echo This host must be registered before it can be imaged.']
        );
        return true;
    }
    /**
     * Menu rows keyed by id, for _parentsVisible().
     *
     * @param array $Menus the rows
     *
     * @return array
     */
    private static function _byID(array $Menus)
    {
        $byID = [];
        foreach ($Menus as $Menu) {
            $byID[(int)$Menu->id] = $Menu;
        }
        return $byID;
    }
    /**
     * Refuses a handler request for an item that has a password (#2254).
     *
     * A password on an item, or on a submenu above it, gates the item's
     * script and every server path that acts on the item by name: the menu
     * stub is not the only way in, because a client can post qihost=1 and
     * the rest without ever drawing the item. So each handler asks here,
     * right after _refuseUnregistered() and before it reads a credential or
     * a PIN. An item with no password on its path is unchanged.
     *
     * The rows of that name this host is shown are the candidates. If one
     * carries no password on its path, the item is open. Otherwise one of
     * them must pass PxeMenuPassword::verifyPath() with the posted
     * menupass<id> values, in the order of the menu: HTTPS, the lock, then
     * the hash, with one failure counted. A name that no visible row has
     * falls back to every row of that name: what a request can add to the
     * query (debug=1) is not a boundary. A name with no row is not gated.
     *
     * @param string $itemName the pxemenuoptions name of the item
     *
     * @return bool true when it said no, so the caller must stop
     */
    private function _refuseMenuPassword($itemName)
    {
        $ids = $this->_protectedIDs();
        if (!$this->_protectAll && [] === $ids) {
            return false;
        }
        $byID = [];
        foreach ($this->_visibleMenus() as $Menu) {
            $byID[(int)$Menu->id] = $Menu;
        }
        $pick = self::_gatePick(
            self::_gateCandidates(
                [$itemName],
                $this->_protectAll ? null : $ids,
                $byID
            )
        );
        if (null === $pick) {
            return false;
        }
        // Already proved on this request: verifyCreds() asks the key item
        // before the login, and keyset() asks it again (#2645). The second
        // ask must not count or audit the same password twice.
        if ([] === array_diff($pick['path'], $this->_carry)) {
            return false;
        }
        if (!$this->_menuPasswordsOk($pick['id'], $pick['path'])) {
            return true;
        }
        // Proved. The chains this request builds post the same passwords.
        $this->_carry = array_values(
            array_unique(array_merge($this->_carry, $pick['path']))
        );
        return false;
    }
    /**
     * The rows of some names that a request could be for, each with the
     * protected items on its path.
     *
     * @param string[]   $names      the pxemenuoptions names
     * @param int[]|null $protected  the protected ids, null for every item
     * @param array      $visibleByID the rows this host is shown, by id
     *
     * @return array [] when the item is open or has no row, else a list of
     *               ['id' => row id, 'path' => protected ids, top down,
     *               the row itself last when it is protected]
     */
    private static function _gateCandidates(
        array $names,
        $protected,
        array $visibleByID
    ) {
        $allByID = [];
        foreach (Route::getList('pxemenuoptions') as $Menu) {
            $allByID[(int)$Menu->id] = $Menu;
        }
        foreach ([$visibleByID, $allByID] as $byID) {
            $found = [];
            foreach ($allByID as $row) {
                if (!in_array($row->name, $names, true)
                    || !isset($byID[(int)$row->id])
                    || !self::_parentsVisible($row, $byID)
                ) {
                    continue;
                }
                $chain = [];
                for ($up = $row; self::_menuParent($up) > 0;) {
                    $chain[] = self::_menuParent($up);
                    $up = $byID[self::_menuParent($up)];
                }
                $chain = array_reverse($chain);
                $chain[] = (int)$row->id;
                $path = array_values(
                    array_filter(
                        $chain,
                        function ($itemID) use ($protected) {
                            return null === $protected
                                || in_array($itemID, $protected, true);
                        }
                    )
                );
                if ([] === $path) {
                    return [];
                }
                $found[] = ['id' => (int)$row->id, 'path' => $path];
            }
            if ([] !== $found) {
                return $found;
            }
        }
        return [];
    }
    /**
     * The candidate whose passwords the request posted, else the first.
     *
     * Only one is checked, so only one failure can be counted.
     *
     * @param array $candidates from _gateCandidates()
     *
     * @return array|null the candidate, null when there is none
     */
    private static function _gatePick(array $candidates)
    {
        foreach ($candidates as $candidate) {
            $posted = true;
            foreach ($candidate['path'] as $itemID) {
                $posted = $posted
                    && '' !== (string)IpxeForm::param(
                        'menupass' . $itemID,
                        ''
                    );
            }
            if ($posted) {
                return $candidate;
            }
        }
        return $candidates[0] ?? null;
    }
    /**
     * The password gate of service/ipxe/advanced.php (#2254).
     *
     * advanced.php serves the text of fog.advanced and fog.advancedlogin.
     * The menu stub of a protected one is not the only way in, so the file
     * asks here first. It has no host, so every row counts that has the name
     * the setting FOG_ADVANCED_MENU_LOGIN selects. The answer holds the
     * script to print when the request is refused, and the param lines that
     * post the passwords on to itself when it asks for a login.
     *
     * @return array 'refusal' the script lines, empty when allowed, and
     *               'carry' the `param menupass<id>` lines for the next
     *               request
     */
    public static function advancedPasswordGate()
    {
        // The item the menu shows for this setting, as _visibleRegMenus()
        // picks it: regMenu 5 with the login, regMenu 4 without.
        $name = self::getSetting('FOG_ADVANCED_MENU_LOGIN')
            ? 'fog.advancedlogin' : 'fog.advanced';
        // A network rule that hides the item hides this file too (#2313): a
        // client can chain here without ever drawing the item.
        if (self::_hiddenByNetwork($name)) {
            return [
                'refusal' => [
                    '#!ipxe',
                    self::MENU_REFUSED,
                    'sleep 3',
                    self::MENU_RECHAIN,
                ],
                'carry' => []
            ];
        }
        $ids = PxeMenuPassword::protectedIds();
        if (is_array($ids) && [] === $ids) {
            return ['refusal' => [], 'carry' => []];
        }
        $candidates = self::_gateCandidates([$name], $ids, []);
        $pick = self::_gatePick($candidates);
        if (null === $pick) {
            return ['refusal' => [], 'carry' => []];
        }
        $refusal = self::_passwordVerdict($pick['id'], $pick['path']);
        if (null === $refusal) {
            return [
                'refusal' => [],
                'carry' => self::_passLines($pick['path'])
            ];
        }
        return [
            'refusal' => array_merge(
                ['#!ipxe', 'echo ' . $refusal['screen']],
                self::_clearLines($pick['path']),
                [
                    'sleep ' . (int)$refusal['sleep'],
                    self::MENU_RECHAIN,
                ]
            ),
            'carry' => []
        ];
    }
    /**
     * The items a posted credential request is for, by name (#2254).
     *
     * The same order verifyCreds() takes its branches in: advLog is its own
     * check, then the first of keyreg, key, qihost, sessionJoin, fwTask,
     * menuaccess and debugAccess. key is the key hop of keyreg and counts
     * when posted empty too. menuaccess is the Back entry, not an item. qihost,
     * sessionJoin and fwTask name no item here: verifyCreds() asks for them in
     * their own branch. They stay in the list so the first match is the same.
     *
     * @param bool $advLogin the FOG_ADVANCED_MENU_LOGIN setting
     *
     * @return string[]
     */
    private static function _credentialItems($advLogin)
    {
        $names = [];
        if ($advLogin && self::hasRequestParam('advLog')
            && self::requestParam('advLog')
        ) {
            $names[] = 'fog.advancedlogin';
        }
        foreach (
            [
                'keyreg' => 'fog.keyreg',
                // The key hop of the same item (#2645).
                'key' => 'fog.keyreg',
                // Asked in their own branch, after _refuseUnregistered().
                'qihost' => '',
                'sessionJoin' => '',
                // Asked in its own branch too: the item depends on fwtype.
                'fwTask' => '',
                'menuaccess' => '',
                'debugAccess' => 'fog.debug',
            ] as $param => $name
        ) {
            // A key of '' clears the stored key, so it is asked for too.
            if (self::hasRequestParam($param)
                && ('key' === $param || self::requestParam($param))
            ) {
                if ('' !== $name) {
                    $names[] = $name;
                }
                break;
            }
        }
        return $names;
    }
    /**
     * Whether every submenu above an item is one this host is shown.
     *
     * A hidden submenu hides what is in it. The walk follows each parent up;
     * a parent that is not in the visible list is a no. The depth cap and
     * the seen list end a loop in corrupt data, also a no. menuItem() and
     * _refuseUnregistered() both ask this (#2254).
     *
     * @param object $Item the menu row
     * @param array  $byID the visible rows, by id
     *
     * @return bool
     */
    private static function _parentsVisible($Item, array $byID)
    {
        $seen = [];
        $parent = $Item;
        for ($depth = 0; $depth < PXEMenuOptions::MAX_DEPTH; $depth++) {
            $parentID = self::_menuParent($parent);
            if ($parentID < 1) {
                return true;
            }
            if (isset($seen[$parentID]) || !isset($byID[$parentID])) {
                return false;
            }
            $seen[$parentID] = true;
            $parent = $byID[$parentID];
        }
        return false;
    }
    /**
     * Print the default information for all hosts
     *
     * @return void
     */
    public function printDefault()
    {
        if (self::$Host->isValid()
            && self::getSetting('FOG_NO_MENU')
        ) {
            $this->noMenu();
        }
        if ($this->_hiddenmenu) {
            $this->_chainBoot(true);
            return;
        }

        // Drawing the top menu forgets every menu password typed so far
        // (#2254): the technician starts again from here.
        $Send = $this->_menuFrame('', $this->_protectedIDs());
        // Only the top level: an item that names a submenu as its parent
        // shows in that submenu's own menu (#2254).
        $Menus = array_values(
            array_filter(
                $this->_visibleMenus(),
                function ($Menu) {
                    return self::_menuParent($Menu) < 1;
                }
            )
        );
        $this->_menuEntries($Menus, $Send);
        $Send['bootme'] = $this->_menuBootme();
        $this->_parseMe($Send);
    }
    /**
     * Draws one submenu, when this host may see it (#2254).
     *
     * boot.php is unauthenticated and a client can post any menuitem id, so
     * the id is not trusted. It is refused unless the item is a submenu AND
     * the item and every ancestor above it are in the list of what this host
     * is shown. A visible item under a hidden submenu is refused: otherwise
     * hiding a submenu would hide nothing. A refusal says the same thing for
     * every cause, and returns the client to the top menu.
     *
     * A protected item (#2254) is also served here, a leaf as well as a
     * submenu, because its script is never in a menu. The order of the checks
     * is the point:
     *
     *   1. The item and every ancestor are visible to this host, else it is
     *      refused with nothing counted and no password looked at. An
     *      unprotected leaf is refused too: it is inline in its menu.
     *   2. The protected items on the path are collected: each protected
     *      ancestor, then the item. The path is the server's own, built from
     *      the stored parents, never from what the client posted.
     *   3. Only then are the posted passwords read, one for each item on the
     *      path, and checked by PxeMenuPassword::verifyPath(). A client that
     *      skips a level posts no password for it and is refused.
     *
     * Nobody is signed in here. No username is read and no session is
     * started: the passwords belong to menu items, not to accounts.
     *
     * @return void
     */
    public function menuItem()
    {
        if (self::$Host->isValid()
            && self::getSetting('FOG_NO_MENU')
        ) {
            $this->noMenu();
        }
        if ($this->_hiddenmenu) {
            $this->_chainBoot(true);
            return;
        }
        $Menus = $this->_visibleMenus();
        $byID = self::_byID($Menus);
        $id = (string)self::requestParam('menuitem');
        $Item = preg_match('/^[1-9][0-9]{0,8}$/', $id)
            ? ($byID[(int)$id] ?? null)
            : null;
        if (null === $Item) {
            $this->_menuRefused();
            return;
        }
        if (!self::_parentsVisible($Item, $byID)) {
            $this->_menuRefused();
            return;
        }
        // The walk above passed, so every parent is visible and the chain
        // ends. $ancestors is nearest first.
        $ancestors = [];
        for ($parent = $Item; self::_menuParent($parent) > 0;) {
            $ancestors[] = self::_menuParent($parent);
            $parent = $byID[self::_menuParent($parent)];
        }
        $itemID = (int)$Item->id;
        $isSubmenu = (int)($Item->submenu ?? 0) === 1;
        $selfProtected = $this->_isProtected($itemID);
        // A leaf without a password is inline in its own menu.
        if (!$isSubmenu && !$selfProtected) {
            $this->_menuRefused();
            return;
        }
        // The protected ancestors, top down, then the item when it has a
        // password of its own.
        $above = array_values(
            array_filter(
                array_reverse($ancestors),
                function ($ancestorID) {
                    return $this->_isProtected($ancestorID);
                }
            )
        );
        $path = $selfProtected ? array_merge($above, [$itemID]) : $above;
        $backTo = self::_menuParent($Item);
        if (count($path) > 0
            && !$this->_menuPasswordsOk($itemID, $path)
        ) {
            return;
        }
        if (!$isSubmenu) {
            // The unlocked leaf: the script the menu would have held, then a
            // :MENU that goes back to the submenu it sits in (or the top
            // menu), where its own `goto MENU` lands. _chainParams() adds
            // the :bootme the script jumps to.
            $this->_parseMe(
                [
                    'menuleaf' => $this->_menuOpt(
                        $Item,
                        trim((string)$Item->args),
                        $above,
                        true
                    ),
                    'menuleafmenu' => array_merge(
                        [':MENU'],
                        $this->_chainParams(
                            $this->_submenuParams($backTo, $above)
                        )
                    )
                ]
            );
            return;
        }
        $title = trim((string)$Item->description);
        if ('' === $title) {
            $title = (string)$Item->name;
        }
        // One line: the title is part of a `menu` command.
        $Send = $this->_menuFrame(
            trim((string)preg_replace('/\s+/', ' ', $title))
        );
        $Children = array_values(
            array_filter(
                $Menus,
                function ($Menu) use ($itemID) {
                    return self::_menuParent($Menu) === $itemID;
                }
            )
        );
        $this->_menuEntries($Children, $Send, $backTo, $above, $itemID);
        $Send['bootme'] = $this->_menuBootme();
        $this->_parseMe($Send);
    }
    /**
     * The menu item ids that have a password, read once per request.
     *
     * Empty when the read failed: _isProtected() answers yes for every item
     * then, and there is no list of them to clear.
     *
     * @return int[]
     */
    private function _protectedIDs()
    {
        if (null === $this->_protected) {
            $ids = PxeMenuPassword::protectedIds();
            $this->_protectAll = null === $ids;
            $this->_protected = (array)$ids;
        }
        return $this->_protected;
    }
    /**
     * Does this menu item have a password? Yes for every item when the read
     * of the passwords failed, so a fault refuses and never opens.
     *
     * @param int $id the menu item
     *
     * @return bool
     */
    private function _isProtected($id)
    {
        return in_array((int)$id, $this->_protectedIDs(), true)
            || $this->_protectAll;
    }
    /**
     * The refusal for a menu item that needs HTTPS, or '' on an HTTPS boot.
     *
     * One place for the text and the test, so a stub that does not prompt
     * and the server that refuses a posted password say the same thing.
     *
     * @return string
     */
    private static function _httpsRefusal()
    {
        return 'https' !== self::$httpproto
            ? 'This menu item needs HTTPS boot. Ask your FOG administrator.'
            : '';
    }
    /**
     * Checks the passwords for the protected items on a path (#2254).
     *
     * Over plain HTTP nothing is read: a password posted there has already
     * crossed the wire in the clear, so the request is refused before any
     * password is looked at, and it is not counted against the client. Then
     * one password per item is read exactly as sent (a password keeps its
     * edge spaces) and PxeMenuPassword::verifyPath() answers. Each refusal
     * is audited and starts the client again from the top menu, with every
     * password on the path forgotten. Unlocked is audited once.
     *
     * @param int   $itemID the item asked for
     * @param array $path   the protected item ids to check, top down
     *
     * @return bool true when every password matched
     */
    private function _menuPasswordsOk($itemID, array $path)
    {
        $refusal = self::_passwordVerdict($itemID, $path);
        if (null === $refusal) {
            return true;
        }
        $this->_menuPasswordRefused(
            $refusal['screen'],
            $refusal['sleep'],
            $path
        );
        return false;
    }
    /**
     * The answer to one set of posted passwords, and the audit of it.
     *
     * Shared by the menu, every handler gate and advanced.php, so the order
     * cannot differ between them: HTTPS first (not counted), then the lock,
     * then a blank (not counted), then the hashes (one failure counted).
     *
     * @param int   $itemID the item asked for
     * @param array $path   the protected item ids to check, top down
     *
     * @return array|null null when every password matched, else the screen
     *                    text and the seconds to leave it up
     */
    private static function _passwordVerdict($itemID, array $path)
    {
        $mac = self::_postedMac();
        $needsHttps = self::_httpsRefusal();
        if ('' !== $needsHttps) {
            return self::_passwordRejected(
                $itemID,
                sprintf('not HTTPS, mac=%s', $mac),
                $needsHttps,
                5
            );
        }
        $passwords = [];
        foreach ($path as $pathID) {
            $passwords[$pathID] = (string)IpxeForm::param(
                'menupass' . $pathID,
                ''
            );
        }
        $found = PxeMenuPassword::verifyPath(
            $path,
            $passwords,
            self::$remoteaddr,
            $mac
        );
        if (PxeMenuPassword::OK !== $found['result']) {
            if (PxeMenuPassword::LOCKED === $found['result']) {
                $reason = sprintf('locked out: %s, mac=%s', $found['key'], $mac);
                $screen = 'Too many wrong passwords. '
                    . 'Wait a few minutes and try again.';
                $sleep = 5;
            } elseif (PxeMenuPassword::BLANK === $found['result']) {
                $reason = sprintf('no password, mac=%s', $mac);
                $screen = 'Enter the password.';
                $sleep = 3;
            } else {
                $reason = sprintf('wrong password, mac=%s', $mac);
                $screen = 'That password is not valid.';
                $sleep = 3;
            }
            return self::_passwordRejected($itemID, $reason, $screen, $sleep);
        }
        PxeMenuPassword::audit(
            Audit::IPXEMENU_UNLOCKED,
            $itemID,
            sprintf('opened; protected on path=%s, mac=%s', implode(',', $path), $mac),
            ['authSource' => 'ipxe-menu-password']
        );
        return null;
    }
    /**
     * Audits one refusal and returns what the client is told.
     *
     * @param int    $itemID the item asked for
     * @param string $reason what the audit row says, without any password
     * @param string $screen what the client screen says
     * @param int    $sleep  seconds to leave it on screen
     *
     * @return array the screen text and the sleep
     */
    private static function _passwordRejected($itemID, $reason, $screen, $sleep)
    {
        PxeMenuPassword::audit(
            Audit::IPXEMENU_REJECTED,
            $itemID,
            $reason,
            [
                'outcome' => Audit::DENIED,
                'authSource' => 'ipxe-menu-password'
            ]
        );
        return ['screen' => $screen, 'sleep' => $sleep];
    }
    /**
     * Refuses a protected item and starts again from the top.
     *
     * Every password on the path is forgotten and the client asks for the
     * top menu with no password. One wrong password cannot be traced to a
     * level, and a stale one kept above it would be counted again at each
     * level the client opened on the way up.
     *
     * @param string $screen what the client screen says
     * @param int    $sleep  seconds to leave it on screen
     * @param array  $path   the protected item ids on the path, to forget
     *
     * @return void
     */
    private function _menuPasswordRefused($screen, $sleep, array $path)
    {
        $this->_say(
            'menupassrefused',
            array_merge(
                ["echo $screen"],
                self::_clearLines($path)
            ),
            $sleep,
            false
        );
        // The top menu: no menuitem, and no menupass.
        $this->_parseMe(
            [
                'menupassback' => $this->_chainParams(
                    $this->_submenuParams(0)
                )
            ]
        );
    }
    /**
     * Tells the client that a submenu is not available, then shows the top
     * menu.
     *
     * @return void
     */
    private function _menuRefused()
    {
        $this->_say(
            'submenurefused',
            [self::MENU_REFUSED]
        );
    }
    /**
     * The :bootme label that ends the top menu and every submenu: it chains
     * to boot.php with the params the item scripts built, and falls back to
     * the menu when the chain fails.
     *
     * @return array
     */
    private function _menuBootme()
    {
        $lines = [
            ':bootme',
            "chain -ar $this->_booturl/ipxe/boot.php##params ||",
            'goto MENU',
        ];
        // The label of an item that asks for a login: the chain goes to the
        // main server on a storage node, or when a plugin moved the web
        // server (#2988, _loginToMain()).
        if ($this->_loginToMain()) {
            $lines = array_merge(
                $lines,
                [
                    ':bootlogin',
                    $this->_bootChain(true) . ' ||',
                    'goto MENU',
                ]
            );
        }
        $lines[] = 'autoboot';
        return $lines;
    }
    /**
     * The params a request for a submenu, or for the top menu, carries.
     *
     * menuAccess keeps a hidden menu open for the request. debug is posted
     * again when this request has it, as _chainBoot() does: regMenu 3 is
     * shown only to a request with debug, so without it a debug submenu
     * would be listed and then refused, and Back would drop the debug items.
     * The value is always 1, never the client's own text: only its presence
     * is read, and the text would go into the script.
     *
     * A menu password is posted with each request that needs it (#2254): one
     * `menupass<id>` for each protected item on the path, each from the
     * iPXE variable `mp<id>` that the item's own stub set. The server checks
     * the passwords of the whole path, so a request for a submenu, a leaf,
     * or Back inside a protected menu has to carry the passwords above it.
     *
     * @param int   $menuitem the submenu to ask for, 0 for the top menu
     * @param array $passIDs  the protected item ids whose passwords go along,
     *                        top down
     *
     * @return array
     */
    private function _submenuParams($menuitem, array $passIDs = [])
    {
        $params = ['param menuAccess 1'];
        if (self::hasRequestParam('debug')) {
            $params[] = 'param debug 1';
        }
        if ($menuitem > 0) {
            $params[] = "param menuitem $menuitem";
        }
        return array_merge($params, self::_passLines($passIDs));
    }
    /**
     * The parent submenu id of a menu row, 0 for the top level.
     *
     * A row with no parent property (a stub, or a table that has not had
     * schema step 486 yet) is a top level item.
     *
     * @param object $Menu the menu row
     *
     * @return int
     */
    private static function _menuParent($Menu)
    {
        return (int)($Menu->parent ?? 0);
    }
    /**
     * Every menu row this host is shown, in the admin's display order.
     *
     * Kept by regMenu, ordered (#2200), and cleared of what cannot work on
     * this client. The top menu, a submenu, and the check in menuItem()
     * that a posted id is visible all start from this one list, so what a
     * menu hides is exactly what menuItem() refuses.
     *
     * @return array
     */
    private function _visibleMenus()
    {
        $Menus = Route::getList(
            'pxemenuoptions',
            ['regMenu' => self::_visibleRegMenus()],
            'AND',
            'id'
        );
        // The admin's display order (#2200), not the id order the query
        // returns: order ascending, no order last, ties by id. Sorted before
        // the filter, which keeps the relative order of what it leaves.
        $Menus = PxeMenuOrder::sort($Menus);
        $scopes = new NetworkScopeManager();
        return self::_dropEmptySubmenus(
            self::_dropLimitedMenus(
                self::_dropBoundProfileMenus(
                    $this->_filterMenus($Menus),
                    $scopes->bound()
                ),
                $scopes->menuLimits()
            )
        );
    }
    /**
     * Drops a submenu with nothing visible inside it (#3052).
     *
     * A submenu stays only when at least one row in the list names it as
     * parent and is a leaf, or is a submenu that stays. So a submenu that
     * holds only empty submenus goes too, and so does a loop of submenus
     * that name each other. It runs last in _visibleMenus(), so the drawn
     * menu and the refusal in menuItem() agree. It applies to a submenu an
     * admin made, as to a stock one. The list order is kept.
     *
     * @param array $Menus the rows the earlier filters kept
     *
     * @return array
     */
    private static function _dropEmptySubmenus(array $Menus)
    {
        $kept = [];
        for ($pass = 0; $pass <= PXEMenuOptions::MAX_DEPTH + 1; $pass++) {
            $grew = false;
            foreach ($Menus as $Menu) {
                $parentID = self::_menuParent($Menu);
                $id = (int)$Menu->id;
                if ($parentID < 1 || isset($kept[$parentID])) {
                    continue;
                }
                if ((int)($Menu->submenu ?? 0) === 1 && !isset($kept[$id])) {
                    continue;
                }
                $kept[$parentID] = true;
                $grew = true;
            }
            if (!$grew) {
                break;
            }
        }
        return array_values(
            array_filter(
                $Menus,
                function ($Menu) use ($kept) {
                    return (int)($Menu->submenu ?? 0) !== 1
                        || isset($kept[(int)$Menu->id]);
                }
            )
        );
    }
    /**
     * Drops the menu entries that are limited to networks (#2313) when this
     * client is in none of them.
     *
     * An entry with no pxeMenuScopes row shows on every network. It runs
     * inside _visibleMenus(), so the drawn menu and the refusal in menuItem()
     * agree, for a registered host as for an unregistered one. The address
     * is REMOTE_ADDR, as for a profile's scopes. No work when no entry is
     * limited.
     *
     * Fails closed: when the limits could not be read ($limits is null) the
     * answer is fog.local alone. The rows that limit an entry are unknown,
     * and showing every entry would show a limited one to every network.
     * fog.local stays, so an unattended host still boots its own disk; it
     * grants nothing a client does not already have.
     *
     * @param array      $Menus  the rows the earlier filters kept
     * @param array|null $limits NetworkScopeManager::menuLimits(); null for
     *                           a failed read
     *
     * @return array
     */
    private static function _dropLimitedMenus(array $Menus, $limits)
    {
        if (null === $limits) {
            return array_values(
                array_filter(
                    $Menus,
                    function ($Menu) {
                        return 'fog.local' === $Menu->name;
                    }
                )
            );
        }
        $byMenu = [];
        foreach ($limits as $row) {
            $byMenu[(int)$row['menuID']][] = $row;
        }
        $drop = [];
        foreach ($byMenu as $menuID => $scopes) {
            if (null === NetworkScopes::scopeForAddress(
                (string)self::$remoteaddr,
                $scopes
            )) {
                $drop[$menuID] = true;
            }
        }
        return self::_withoutIDs($Menus, $drop);
    }
    /**
     * The menu rows that are not in a set of ids.
     *
     * @param array $Menus the rows
     * @param array $drop  the ids to drop, as keys
     *
     * @return array
     */
    private static function _withoutIDs(array $Menus, array $drop)
    {
        if ([] === $drop) {
            return $Menus;
        }
        return array_values(
            array_filter(
                $Menus,
                function ($Menu) use ($drop) {
                    return !isset($drop[(int)$Menu->id]);
                }
            )
        );
    }
    /**
     * Drops the menu entry of a registration profile that a network scope
     * names, when this client is in none of the scopes that name it (#2313).
     *
     * It runs inside _visibleMenus(), so the drawn menu and the refusal in
     * menuItem() agree. Hiding is not the control: Registration refuses the
     * profile on its own, because any client can post any slug.
     *
     * @param array $Menus the rows _filterMenus() kept
     * @param array $bound NetworkScopeManager::bound()
     *
     * @return array
     */
    private static function _dropBoundProfileMenus(array $Menus, array $bound)
    {
        if ([] === $bound) {
            return $Menus;
        }
        $named = [];
        foreach ($bound as $scope) {
            $named[(int)$scope['regProfileID']] = (int)$scope['regProfileID'];
        }
        // One query: the entry each named profile owns.
        $owned = self::$DB->query(
            'SELECT `rpID`,`rpMenuID` FROM `regProfiles` '
            . 'WHERE `rpMenuID` IS NOT NULL AND `rpID` IN ('
            . implode(',', $named) . ')'
        )->fetch('', 'fetch_all')->get();
        $drop = [];
        foreach ((array)$owned as $row) {
            if (!NetworkScopes::profileAllowed(
                (int)$row['rpID'],
                (string)self::$remoteaddr,
                $bound
            )) {
                $drop[(int)$row['rpMenuID']] = true;
            }
        }
        return self::_withoutIDs($Menus, $drop);
    }
    /**
     * The script head and the opening of the menu block.
     *
     * The top menu and a submenu share it, so a submenu has the colors and
     * the host line of the top menu. $title is set only for a submenu.
     *
     * @param string $title the menu title, empty for the top menu
     * @param array  $clear the menu password variables to forget as the menu
     *                      is drawn (#2254). Only the top menu passes them.
     *
     * @return array
     */
    private function _menuFrame($title = '', array $clear = [])
    {
        $ipxeGrabs = [
            'FOG_IPXE_HOST_CPAIRS',
            'FOG_IPXE_INVALID_HOST_COLOURS',
            'FOG_IPXE_MAIN_COLOURS',
            'FOG_IPXE_MAIN_CPAIRS',
            'FOG_IPXE_MAIN_FALLBACK_CPAIRS',
            'FOG_IPXE_VALID_HOST_COLOURS',
        ];
        list(
            $hostCpairs,
            $hostInvalid,
            $mainColors,
            $mainCpairs,
            $mainFallback,
            $hostValid
        ) = self::getSetting($ipxeGrabs);
        // The server color replaces the picture and the colors of the
        // graphical menu (#4175). The text console keeps the settings.
        $background = MenuBackground::current();
        $colors = $background->colors();
        // The server line is in the picture, or an item of the menu. Only iPXE
        // knows that it could not show the picture, so fog-server holds the
        // text then. The label is free text: _setSafe() keeps the syntax of
        // iPXE out, and # and ; start a comment and a command.
        $server = self::_setSafe(str_replace(['#', ';'], '', $background->serverText()));
        $drawn = '' !== $server && $background->isDrawn();
        $serverItem = '' === $server ? [] : ["item --gap -- $server"];
        if ($drawn) {
            $serverItem = ['isset -- ${fog-server} && item --gap -- ${fog-server} ||'];
        }
        $registered = self::$Host->isValid();
        $hostColors = array_merge(
            [$registered ? $hostValid : $hostInvalid],
            explode("\n", $hostCpairs)
        );
        $Send['head'] = self::fastmerge(
            self::_archDetect(),
            [
                'goto get_console',
                ':console_set',
            ],
            null === $colors
            ? array_merge(explode("\n", $mainColors), explode("\n", $mainCpairs))
            : $background->colorLines($registered),
            $drawn ? ['clear fog-server ||'] : [],
            [
                'goto MENU',
                ':alt_console'
            ],
            explode("\n", $mainFallback),
            // :MENU has no color lines then, so they are set here.
            null === $colors ? [] : $hostColors,
            $drawn ? ["set fog-server $server"] : [],
            [
                'goto MENU',
                ':get_console',
                "console --picture $this->_booturl/ipxe/{$background->file()} --left 100 "
                . "--right 80 && goto console_set || goto alt_console"
            ]
        );
        $reg_string = 'NOT registered!';
        if ($registered) {
            $reg_string = (
                self::$Host->get('pending') ?
                'pending approval!' :
                'registered as ${hostname}!'
            );
        }
        // Right after :MENU, so every way back to the top menu forgets the
        // passwords, `goto MENU` from an item script included.
        $forget = self::_clearLines($clear);
        $Send['menustart'] = self::fastmerge(
            [':MENU'],
            $forget,
            // The title is the submenu's description; the top menu has none
            // and keeps the bare command.
            $background->titleLines((string)$title),
            null === $colors ? $hostColors : [],
            [
                "item --gap Host is $reg_string",
            ],
            $serverItem,
            [
                'item --gap -- -------------------------------------'
            ]
        );
        return $Send;
    }
    /**
     * The top menu's choose line, with a default the countdown can boot.
     *
     * iPXE selects the first item when --default names no item on the
     * screen, and the countdown then boots it. If that first item is a
     * submenu, the host opens a menu with no countdown and waits there for
     * good. So the default must be a plain item this host is shown: the
     * configured one, else fog.local (#2254). The configured item can be off
     * this screen when it is hidden from this host. When neither is on it,
     * as when fog.local was moved into a submenu, there is no countdown: the
     * host waits on the top menu. Any other item is a guess, and Quick
     * Registration, say, would register and maybe image an unattended host.
     *
     * @param array $Menus the rows the top menu lists for this host
     *
     * @return string
     */
    private function _countdownChoice(array $Menus)
    {
        $choice = (string)$this->_defaultChoice;
        // The choose line comes from _getDefaultMenu(); only its --default
        // word is checked. Plain string work: a label never holds ${, so no
        // regex reads iPXE syntax.
        $at = strpos($choice, '--default ');
        if (false === $at) {
            return $choice;
        }
        $start = $at + strlen('--default ');
        $end = strpos($choice, ' ', $start);
        $named = false === $end
            ? substr($choice, $start)
            : substr($choice, $start, $end - $start);
        $plain = [];
        foreach ($Menus as $Menu) {
            if (!(int)($Menu->submenu ?? 0)) {
                // The label _menuItem() writes, so the names match exactly.
                $plain[] = IpxeScriptCheck::menuLabel($Menu->name);
            }
        }
        if (in_array($named, $plain, true)) {
            return $choice;
        }
        if (!in_array('fog.local', $plain, true)) {
            // Nothing the countdown may boot. No countdown: the host waits
            // on the top menu, where a person can pick.
            return 'choose target && goto ${target}';
        }
        return substr($choice, 0, $start)
            . 'fog.local'
            . (false === $end ? '' : substr($choice, $end));
    }
    /**
     * Adds the item lines, the choose line and the item scripts of a menu.
     *
     * The top menu and a submenu both end here, so an item is emitted the
     * same way at every level.
     *
     * A submenu passes $backTo, the id of the menu one level up (0 for the
     * top menu). It then gets a Back item, a :fog.back label that chains to that
     * menu, and a choose line with no default and no timeout.
     *
     * A protected item in the rows is a stub that asks for its password
     * (#2254). Each stub posts the password of every protected menu on the
     * way to it, so $above names the protected menus above the menu being
     * drawn and $selfID the menu itself.
     *
     * @param array    $Menus  the rows to list
     * @param array    $Send   the script being built
     * @param int|null $backTo null for the top menu, else the id to go back to
     * @param array    $above  the protected menu ids above this menu, top down
     * @param int      $selfID the id of this menu, 0 for the top menu
     *
     * @return void
     */
    private function _menuEntries(
        array $Menus,
        array &$Send,
        $backTo = null,
        array $above = [],
        $selfID = 0
    ) {
        // The protected menus on the way to an item in this menu: those
        // above it, and this menu when it has a password of its own.
        $here = $above;
        if ($selfID > 0 && $this->_isProtected($selfID)) {
            $here[] = $selfID;
        }
        array_map(
            function ($Menu) use (&$Send) {
                $desc = trim($Menu->description);
                if (!$desc) {
                    $desc = $Menu->name;
                }
                $Send['item-' . $Menu->name] = $this->_menuItem(
                    $Menu,
                    $desc
                );
            },
            $Menus
        );
        if (null !== $backTo) {
            // fog.back, with no hotkey, and a $Send key that no item name
            // can build: an item named "back" must not replace it.
            $Send['submenu-back-item'] = ['item fog.back Back'];
        }
        // No timeout in a submenu: nobody is waiting for it to boot.
        $Send['default'] = [
            null === $backTo
            ? $this->_countdownChoice($Menus)
            : 'choose target && goto ${target}'
        ];
        array_map(
            function ($Menu) use (&$Send, $here) {
                $Send['choice-'.$Menu->name] = $this->_menuOpt(
                    $Menu,
                    trim($Menu->args),
                    $here
                );
            },
            $Menus
        );
        if (null !== $backTo) {
            // The menu one level up. The top menu is the request that
            // carries no menuitem.
            $Send['submenu-back'] = array_merge(
                [':fog.back'],
                $this->_chainParams(
                    $this->_submenuParams($backTo, $above),
                    false
                ),
                [$this->_bootTarget($this->_submenuParams($backTo, $above))]
            );
        }
    }
    /**
     * Let what the firmware reported override, or merely second-guess, what
     * the MAC resolved (#198).
     *
     * FOG_HOST_IDENTIFY_SMBIOS decides how far this goes:
     *
     *  - `off`     -- the SMBIOS values are ignored.
     *  - `log`     -- the MAC's answer stands. Whenever the firmware would
     *                 have answered differently (a different host, or a host
     *                 where the MAC found none) one line goes to the error
     *                 log naming both. This is the mode a site runs first:
     *                 it is the only way to learn what its vendors' firmware
     *                 actually reports before any of it is trusted.
     *  - `enforce` -- a unique SMBIOS match wins over the MAC. The override
     *                 is still logged, because a machine being re-identified
     *                 is something an administrator must be able to find.
     *  - `register` -- `enforce`, plus one rule for a MAC that the machine
     *                 does not own. Example: a USB adapter shared between
     *                 laptops (forum 18319). The firmware finds no host. The
     *                 MAC finds a host. A reported serial differs from the
     *                 stored one, or no serial can be compared and the UUID
     *                 shows another machine (#4642). Then the machine is not
     *                 that host. It boots as unregistered and can register.
     *
     * A missing or unknown setting is `off`: an install whose schema has
     * not been updated yet must behave as it did before the row existed.
     * When the firmware is silent, ambiguous, or the two agree, nothing
     * happens in any mode -- the MAC fallback is the whole safety net.
     *
     * MACs that tie between hosts name no host to fall back to. The
     * constructor settles that first, with HostManager::settleMacTie(), and
     * `log` then takes a match on a tied host as the answer (#4506).
     *
     * This runs HERE, on the iPXE boot path, and not in getHostItem(), the
     * chokepoint every caller shares, on purpose. Only iPXE sends these
     * values in the clear: the four fields, and the memory serials as
     * memserial0 .. memserial7, which become the `memserials` fingerprint.
     * FOS's inventory POST uses the same field
     * names for base64-encoded values, and its check-in sends the UUID with
     * a `mac=` that already came from the resolved host; running the lookup
     * there would be a wasted query per request that could never change
     * the answer. Every task FOS runs is handed the STORED primary MAC on
     * its kernel line, so deciding once, here, is enough.
     *
     * @return void
     */
    private static function _applySmbiosIdentity()
    {
        $smbios = self::_requestedIdentity();
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        if ('off' === $mode) {
            return;
        }
        if (!strlen(implode('', $smbios))) {
            return;
        }
        $macHost = self::$Host;
        $macID = $macHost->isValid() ? (int)$macHost->get('id') : 0;
        // The rule is in MachineIdentity::bootHost(), which a boot from USB
        // asks too. Here only the log lines and the host of the menu.
        list($hostID, $smbiosID, $clash) = MachineIdentity::bootHost($macID, $smbios, $mode);
        if (null !== $clash) {
            // The firmware names no host and the hardware contradicts the MAC
            // host: another machine uses that host's MAC. It gets the
            // unregistered menu and never runs the task of that host.
            error_log(
                sprintf(
                    'FOG host identity (register): MAC resolved "%s" '
                    . '(id %d) but its %s contradicts the firmware; '
                    . 'booting as an unregistered machine',
                    $macHost->get('name'),
                    $macID,
                    $clash
                )
            );
            self::$Host = new Host();
            return;
        }
        if ($smbiosID < 1 || $smbiosID === $macID) {
            return;
        }
        $SmbiosHost = new Host($smbiosID);
        $fields = [];
        foreach (SmbiosIdentity::usable($smbios) as $k => $v) {
            $fields[] = "$k=$v";
        }
        if (isset($smbios['memserials']) && $smbios['memserials'] !== '') {
            $fields[] = self::_requestedMemSerials();
        }
        error_log(
            sprintf(
                'FOG host identity (%s): MAC resolved %s; SMBIOS resolved '
                . '"%s" (id %d) on %s; %s',
                $mode,
                $macID
                    ? sprintf('"%s" (id %d)', $macHost->get('name'), $macID)
                    : 'no host',
                $SmbiosHost->get('name'),
                $smbiosID,
                implode(', ', $fields),
                SmbiosIdentity::enforces($mode)
                    ? 'SMBIOS wins'
                    : 'MAC kept (log mode)'
            )
        );
        if ($hostID === $smbiosID) {
            self::$Host = $SmbiosHost;
        }
    }
    /**
     * Store what the firmware reported into the host's inventory (#198).
     *
     * iPXE sends the SmbiosIdentity::FIELDS with every boot (the memory
     * serials as memserial0 .. memserial7, see _requestedIdentity()). A host
     * created in the UI, by CSV or over the API has no inventory row until
     * it has run a full FOS inventory, and until then nothing can find it
     * by firmware -- so the row is CREATED here when missing, carrying only
     * these fields. That is the one write this method makes to a row FOS
     * has not filled, and the reason a CSV-imported host becomes
     * SMBIOS-findable after its first boot rather than its first image.
     *
     * A different UUID replaces a usable stored one (a motherboard swap)
     * only when a serial that both sides know is equal (#4585). Without such
     * a serial the next FOS inventory brings the new UUID. Aisle
     * 019: it is validated on EVERY write, because an unauthenticated
     * boot.php POST used to be able to store arbitrary HTML that the
     * Inventory report rendered raw, and a bare `mac=` POST blanked a good
     * value. A malformed, missing or placeholder UUID leaves the stored one
     * alone.
     *
     * A changed memory fingerprint replaces the stored one by the same rule,
     * because memory is replaced and upgraded (#2329). It must be a SHA-1 in
     * lowercase hex, and an empty one never clears a stored one.
     *
     * The serials and the asset tag only FILL A GAP. They never overwrite:
     * FOS's dmidecode is the authority for those and the next inventory
     * refreshes them. When a stored value differs from what iPXE reports
     * one line goes to the error log -- that disagreement is precisely the
     * byte-fidelity question #198 could not answer from a lab, and every
     * booting machine now answers it.
     *
     * One exception comes first: when a serial both sides know differs
     * (SmbiosIdentity::contradicts(), system serial first), the machine
     * is not this host -- a USB adapter moved between laptops resolves by
     * its MAC to the host it was last on (forum 18319). Nothing is written,
     * neither the UUID nor a gap, and one line goes to the error log. The
     * same holds when the row has a usable UUID or serial and neither the
     * UUID nor a serial agrees (SmbiosIdentity::sameMachine(), #4585).
     *
     * A pending host gets nothing. No login stands behind this request, and
     * an agent that matches the stored identity of a pending host can be
     * approved with no admin (#4509). The first boot after an admin approves
     * the host fills the row.
     *
     * @return void
     */
    private static function _recordBootIdentifiers()
    {
        if (self::$Host->get('pending')) {
            return;
        }
        $reported = array_map(
            [SmbiosIdentity::class, 'canonicalize'],
            self::_requestedIdentity()
        );
        // A request that carries none of them (an older boot script, a
        // bare `mac=` POST) has nothing to say and must not touch the row.
        if (!strlen(implode('', $reported))) {
            return;
        }
        $uuidOk = (bool)preg_match(
            '/^[0-9A-Fa-f]{8}-'
            . '[0-9A-Fa-f]{4}-'
            . '[0-9A-Fa-f]{4}-'
            . '[0-9A-Fa-f]{4}-'
            . '[0-9A-Fa-f]{12}$/',
            $reported['sysuuid']
        );
        // Anything else is free text from firmware. Printable ASCII within
        // the column keeps the Aisle 019 property for the new fields too.
        $textOk = function ($v) {
            return $v !== '' && preg_match('/^[\x20-\x7E]{1,250}$/', $v);
        };
        $Inventory = self::$Host->get('inventory');
        $hostID = (int)self::$Host->get('id');
        $write = [];
        if (!$Inventory->isValid()) {
            // No row yet. Only usable values are worth a row at all.
            $usable = SmbiosIdentity::usable($reported);
            if (empty($usable)) {
                return;
            }
            $New = (new Inventory())->set('hostID', $hostID);
            $values = [];
            foreach ($usable as $field => $value) {
                if ($field === 'sysuuid' ? $uuidOk : $textOk($value)) {
                    $New->set($field, $value);
                    $values[$field] = $value;
                }
            }
            // A storage node writes nothing (#2988, ADR 0062).
            if (!NodeWrites::route(
                ['op' => 'hostIdentity', 'host' => $hostID, 'create' => true, 'values' => $values]
            )) {
                return;
            }
            $New->save();
            return;
        }
        // A serial both sides know (system serial first), and that differs,
        // means another machine booted with this host's MAC -- a shared USB
        // adapter (forum 18319). Its identity is not this host's, so none of
        // it is written. A board swap that kept the service tag still
        // updates the UUID; one that changed the system serial too waits for
        // the next FOS inventory, which is the authority for the serials.
        $known = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $known[$field] = $Inventory->get($field);
        }
        $clash = SmbiosIdentity::contradicts($known, $reported);
        if ($clash !== null) {
            error_log(
                sprintf(
                    'FOG host identity: host "%s" (id %d) %s is "%s" in '
                    . 'inventory but iPXE reports "%s"; another machine, '
                    . 'nothing recorded',
                    self::$Host->get('name'),
                    $hostID,
                    $clash,
                    SmbiosIdentity::canonicalize($Inventory->get($clash)),
                    // From an unauthenticated POST: only printable ASCII
                    // reaches the log, as for every other value here.
                    $textOk($reported[$clash])
                        ? $reported[$clash]
                        : '(not printable)'
                )
            );
            return;
        }
        // Neither the UUID nor a serial agrees: it can be another machine on a
        // shared adapter whose serials are placeholders (#4585).
        $same = SmbiosIdentity::sameMachine($known, $reported);
        if (false === $same) {
            error_log(
                sprintf(
                    'FOG host identity: host "%s" (id %d) sysuuid is "%s" in '
                    . 'inventory and iPXE reports "%s"; no usable UUID or '
                    . 'serial shows the same machine, nothing recorded',
                    self::$Host->get('name'),
                    $hostID,
                    SmbiosIdentity::canonicalize($known['sysuuid']),
                    $reported['sysuuid'] === '' || $textOk($reported['sysuuid'])
                        ? $reported['sysuuid']
                        : '(not printable)'
                )
            );
            return;
        }
        $usable = SmbiosIdentity::storable($reported);
        // The usable stored values that only an equal serial lets us replace.
        $keep = SmbiosIdentity::storable($known);
        if (isset($usable['sysuuid'])
            && strcasecmp(
                SmbiosIdentity::canonicalize($known['sysuuid']),
                $reported['sysuuid']
            ) !== 0
            && (!isset($keep['sysuuid']) || $same)
        ) {
            $write['sysuuid'] = $reported['sysuuid'];
        }
        // The memory fingerprint is a changed set of modules, and memory is
        // replaced and upgraded, so a different fingerprint replaces the
        // stored one, as the UUID does. An empty one never clears it (#2329).
        if (isset($usable['memserials'])
            && (!isset($keep['memserials']) || $same)
            && strcasecmp(
                SmbiosIdentity::canonicalize($Inventory->get('memserials')),
                $reported['memserials']
            ) !== 0
        ) {
            $write['memserials'] = $reported['memserials'];
            // One line, so an administrator sees which serials changed.
            error_log(
                sprintf(
                    'FOG host identity: host "%s" (id %d) memory fingerprint '
                    . 'changed to %s from %s',
                    self::$Host->get('name'),
                    $hostID,
                    $reported['memserials'],
                    self::_requestedMemSerials()
                )
            );
        }
        foreach (['sysserial', 'mbserial', 'caseasset'] as $field) {
            $value = $reported[$field];
            if (!$textOk($value)) {
                continue;
            }
            $stored = SmbiosIdentity::canonicalize($Inventory->get($field));
            if ($stored === '') {
                // No placeholder: the main server refuses the whole report of
                // a storage node that holds one.
                if (isset($usable[$field])) {
                    $write[$field] = $value;
                }
            } elseif (!SmbiosIdentity::same($stored, $value)) {
                error_log(
                    sprintf(
                        'FOG host identity: host "%s" (id %d) %s is "%s" in '
                        . 'inventory but iPXE reports "%s"; inventory kept',
                        self::$Host->get('name'),
                        $hostID,
                        $field,
                        $stored,
                        $value
                    )
                );
            }
        }
        // A storage node writes nothing (#2988, ADR 0062). It sends the UUID and
        // the serials that agree too: the main server checks the same rule
        // (#4585). Here a UUID that $write does not hold is the stored one.
        $proof = $same ? [] : array_intersect_key($usable, ['sysuuid' => true]);
        foreach (SmbiosIdentity::SERIALS as $field) {
            if (isset($usable[$field]) && SmbiosIdentity::same($known[$field], $usable[$field])) {
                $proof[$field] = $usable[$field];
            }
        }
        if (!empty($write) && NodeWrites::route(
            ['op' => 'hostIdentity', 'host' => $hostID, 'create' => false, 'values' => $write + $proof]
        )) {
            $Inventory->getManager()->update(
                ['hostID' => $hostID],
                '',
                $write
            );
        }
    }
    /**
     * The identity fields this request carries, field => raw value.
     *
     * iPXE sends the memory-module serials one by one, as memserial0 ..
     * memserial7. They become the one `memserials` fingerprint here
     * (SmbiosIdentity::memoryFingerprint()), so the rest of the code sees
     * a fifth field like the other four (#2329).
     *
     * @return array
     */
    private static function _requestedIdentity()
    {
        $read = function ($name) {
            return (string)(
                filter_input(INPUT_POST, $name)
                ?: filter_input(INPUT_GET, $name)
                ?: ''
            );
        };
        $ids = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            if ($field === 'memserials') {
                $serials = [];
                for ($i = 0; $i < SmbiosIdentity::MEMORY_INSTANCES; $i++) {
                    $serials[] = $read("memserial$i");
                }
                $ids[$field] = SmbiosIdentity::reported($field, $serials);
                continue;
            }
            $ids[$field] = $read($field);
        }
        return $ids;
    }
    /**
     * The usable memory serials this request carries, as one log fragment.
     *
     * The fingerprint in the log says nothing to an administrator. The
     * serials it was built from say which value to add to
     * FOG_HOST_IDENTIFY_SMBIOS_IGNORE when a shared one makes machines match
     * (#2329). Printable ASCII only, as for every other value logged here.
     *
     * @return string
     */
    private static function _requestedMemSerials()
    {
        $list = [];
        for ($i = 0; $i < SmbiosIdentity::MEMORY_INSTANCES; $i++) {
            $serial = SmbiosIdentity::canonicalize(
                preg_replace(
                    '/[^\x20-\x7E]/',
                    '.',
                    (string)(
                        filter_input(INPUT_POST, "memserial$i")
                        ?: filter_input(INPUT_GET, "memserial$i")
                        ?: ''
                    )
                )
            );
            if (SmbiosIdentity::isUsable($serial)) {
                $list[] = $serial;
            }
        }
        return 'memory serials [' . implode(', ', $list) . ']';
    }
    /**
     * The iPXE param lines that send the firmware platform and the
     * architecture of the iPXE binary.
     *
     * @return string[]
     */
    private static function _platformParams()
    {
        return [
            'param platform ${platform}',
            'param buildarch ${buildarch}',
        ];
    }
    /**
     * The iPXE param lines that send the SMBIOS identity of the computer.
     *
     * @return string[]
     */
    private static function _smbiosParams()
    {
        return array_merge(
            [
                'param sysuuid ${uuid}',
                'param sysserial ${serial}',
                'param mbserial ${board-serial}',
                'param caseasset ${asset}',
                'param sysversion ${smbios/1.6.0}',
                'param mbproductname ${smbios/2.5.0}',
            ],
            self::_memserialParams()
        );
    }
    /**
     * The platform and SMBIOS lines that a menu item script does not have.
     *
     * iPXE sends a repeated param twice and PHP keeps the last one, so a
     * field the script sends itself is left to the script.
     *
     * @param string[] $lines the script lines after a `params` line
     *
     * @return string[]
     */
    private static function _missingParams(array $lines)
    {
        // The next `params` line starts a new, empty list.
        $next = array_search('params', $lines, true);
        if (false !== $next) {
            $lines = array_slice($lines, 0, $next);
        }
        // A line after a jump is not sent by a computer that jumps there. One
        // that goes on sends both lines, and PHP keeps the script's own.
        $jump = array_key_first(preg_grep('/^[^#]*\bgoto\b/', $lines));
        if (null !== $jump) {
            $lines = array_slice($lines, 0, $jump);
        }
        return array_values(
            array_filter(
                array_merge(self::_platformParams(), self::_smbiosParams()),
                function ($param) use ($lines) {
                    $name = explode(' ', $param)[1];
                    return !preg_grep(
                        '/^[^#]*\bparam\s+' . $name . '(\s|$)/',
                        $lines
                    );
                }
            )
        );
    }
    /**
     * The iPXE param lines that send the memory-module serials (#2329).
     *
     * One line for each SMBIOS type 17 instance. An absent instance sends
     * an empty value. The ${smbios/N.17.24.0} setting reads the serial
     * number string (offset 24) of the Nth memory device.
     *
     * @return array
     */
    private static function _memserialParams()
    {
        $lines = [];
        for ($i = 0; $i < SmbiosIdentity::MEMORY_INSTANCES; $i++) {
            $lines[] = 'param memserial' . $i . ' ${smbios/' . $i . '.17.24.0}';
        }
        return $lines;
    }
}
