<?php
/**
 * U-Boot (extlinux) boot menu for the FOG PXE system
 *
 * PHP version 7.4+
 *
 * @category UbootBootMenu
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Net\SiteBootFiles;
use FOG\Router\Route;

/**
 * U-Boot (extlinux) boot menu for the FOG PXE system
 *
 * A Raspberry Pi -- and most ARM boards -- cannot chain iPXE: the firmware
 * hands off to U-Boot, which speaks its own PXELINUX-derived config format
 * rather than iPXE script. U-Boot's `pxe`/`sysboot` commands consume plain
 * text with `label`, `kernel`, `initrd` and `append` directives, which is
 * almost exactly the shape of the decisions BootMenuBase already makes -- so
 * this class is only the syntax, and every decision above it is shared with
 * IpxeBootMenu.
 *
 * Deliberately NOT a boot.scr. That is an mkimage-wrapped binary carrying a
 * legacy uImage header and CRC, which PHP would have to synthesise, and it is
 * imperative -- a menu becomes hand-written script logic. extlinux text needs
 * no wrapping and can be read straight off the wire with curl, which is the
 * only way anyone is going to debug an ARM board they do not own.
 *
 * What this class deliberately does NOT do, because it is board-specific and
 * therefore the administrator's to own (see the U-Boot section of the docs):
 *
 *   - Deliver a DTB. No `fdt`/`fdtdir` directive is emitted, so U-Boot boots
 *     with the device tree already at $fdtcontroladdr -- on a Pi, the one the
 *     VideoCore firmware just built for the actual board revision, which is
 *     more accurate than anything FOG could serve. An admin who needs a
 *     different tree adds `fdt` to their own bootcmd.
 *   - Choose a load address. Those are per-board and belong in the U-Boot
 *     environment.
 *   - Serve U-Boot itself.
 *
 * service/uboot/boot.php answers a live HTTP request the way this class
 * always has: computed from the database at the moment a board asks, nothing
 * stored. A board with no `wget` cannot ask that question at all, so
 * UbootTftpSync separately materializes this same rendered output as a
 * pxelinux.cfg/01-<mac> file for U-Boot's TFTP-native `pxe get` to find --
 * see that class for the write/cleanup lifecycle. renderForHost() below is
 * what makes that possible: the identical decision-and-syntax path this
 * class already runs for the HTTP request, minus the HTTP response.
 *
 * @category UbootBootMenu
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UbootBootMenu extends BootMenuBase
{
    /**
     * The directory, beside pxelinux.cfg/, that holds the kernel and init a
     * TFTP-mode document names. The installer makes the TFTP root root-owned
     * and gives the storage account only pxelinux.cfg/ and this directory,
     * which is where UbootTftpSync can write over SFTP.
     *
     * @var string
     */
    const TFTP_FILE_DIR = 'fog-uboot';
    /**
     * Absolute URL of the kernel to boot
     *
     * @var string
     */
    private $_kernelUrl;
    /**
     * Absolute URL of the init to boot
     *
     * @var string
     */
    private $_initrdUrl;
    /**
     * The kernel and init URLs on this server, set only when the two above
     * name a site node (#2892 phase 2). The document then carries a second
     * label with these, which U-Boot tries after the node label fails.
     *
     * @var string[]|null kernel, init; null when the boot uses this server
     */
    private $_masterUrls = null;
    /**
     * Basenames of the kernel and init this document boots, in that
     * order -- what UbootTftpSync has to stage next to the file when the
     * board can only fetch over TFTP.
     *
     * @var string[]
     */
    private $_kernelFiles = [];
    /**
     * The rendered extlinux document, once built
     *
     * @var string
     */
    private $_output = '';

    /**
     * Render the extlinux document for a specific host, without an HTTP
     * response.
     *
     * The same decisions and syntax service/uboot/boot.php serves live,
     * computed here for UbootTftpSync to write to disk instead of a
     * request. self::$Host is process-global (FOGBase::$Host), so this
     * saves and restores whatever it held before -- a caller looping over
     * many hosts must not have host N+1's render see host N's Host object.
     *
     * @param Host $Host the host to render for
     *
     * @return string
     */
    public static function renderForHost(Host $Host)
    {
        return self::buildForHost($Host)['content'];
    }

    /**
     * Renders for one host and also names the files the document boots.
     *
     * @param Host $Host the host to render for
     * @param bool $tftp render `kernel`/`initrd` as TFTP-relative paths
     *                   (fog-uboot/<name>) rather than HTTP URLs -- see the
     *                   constructor
     * @param bool $renderOnly a file render with no client behind it: the
     *                         task keeps its recorded node and nothing is
     *                         saved or armed (#2991)
     *
     * @return array{content: string, files: string[]}
     */
    public static function buildForHost(Host $Host, $tftp = false, $renderOnly = false)
    {
        $previousHost = self::$Host;
        $previousRenderOnly = self::$renderOnly;
        self::$Host = $Host;
        self::$renderOnly = (bool)$renderOnly;
        try {
            $menu = new self(false, $tftp);

            return [
                'content' => $menu->_output,
                'files' => $menu->_kernelFiles,
            ];
        } finally {
            self::$Host = $previousHost;
            self::$renderOnly = $previousRenderOnly;
        }
    }

    /**
     * Builds and emits the config for whatever this host should do next.
     *
     * @param bool $emitOutput echo the rendered document and exit(), the
     *                         way a live HTTP request needs -- false is
     *                         renderForHost()'s path, which wants the
     *                         string back with the process left running
     * @param bool $tftp       name the kernel and init as fog-uboot/<name>
     *                         instead of HTTP URLs. A board without wget
     *                         fetches this document with `pxe get`, and
     *                         U-Boot's pxe code (boot/pxe_utils.c) fetches
     *                         every `kernel`/`initrd` path through the same
     *                         TFTP getter, prefixed with the DHCP bootfile's
     *                         directory -- it has no notion of a URL, so
     *                         `kernel http://...` becomes a TFTP request for
     *                         a file of that name. The path resolves under
     *                         that same directory, the one pxelinux.cfg/ is
     *                         in, so fog-uboot/<name> is fetched from
     *                         <bootdir>fog-uboot/<name>, which is where
     *                         UbootTftpSync stages the files.
     *
     * @return void
     */
    public function __construct($emitOutput = true, $tftp = false)
    {
        parent::__construct();

        list(
            $webserver,
            $curroot,
            $bzImage,
            $imagefile,
            $kernelLogLevel,
            $kernelRamDisk,
            $kernelArgs,
            $kernelDebug,
            $keymap
        ) = self::getSetting(
            [
                'FOG_WEB_HOST',
                'FOG_WEB_ROOT',
                // Always the ARM pair. U-Boot is how ARM boards boot, and a
                // board reaching this endpoint has already told us which
                // world it is in by being unable to run iPXE. There is no
                // ?arch= to trust here: unlike iPXE, U-Boot does not report
                // one, so guessing from a query string an admin hand-wrote
                // would be worse than committing to the answer.
                'FOG_TFTP_PXE_KERNEL_ARM',
                'FOG_PXE_BOOT_IMAGE_ARM',
                'FOG_KERNEL_LOGLEVEL',
                'FOG_KERNEL_RAMDISK_SIZE',
                'FOG_KERNEL_ARGS',
                'FOG_KERNEL_DEBUG',
                'FOG_KEYMAP',
            ]
        );

        // Same normalization as IpxeBootMenu: the value has been written by
        // the installer, by hand in FOG Settings, and by older versions, so
        // it turns up with and without either slash, and a nested webroot
        // such as '/apps/fog/' has to keep every segment.
        $bootroot = trim((string)$curroot, '/');
        $curroot = '/' . ('' === $bootroot ? '' : $bootroot . '/');
        // An IPv6 literal is bracketed where it is the host part of a URL.
        $web = sprintf(
            '%s://%s%s',
            self::$httpproto,
            self::urlHost($webserver),
            $curroot
        );

        // A host (or its group) can name its own kernel and init. No
        // _fileFitsArch() check as iPXE does: that guard exists because iPXE
        // serves three architectures from one class and an x86 filename on an
        // ARM client cannot boot. Here there is only one architecture, so an
        // override that is wrong is wrong in a way FOG cannot detect from the
        // name.
        if (self::$Host->isValid()) {
            $bzImage = self::$Host->get('kernel') ?: $bzImage;
            $imagefile = self::$Host->get('init') ?: $imagefile;
        }

        $this->_kernelFiles = [basename($bzImage), basename($imagefile)];
        if ($tftp) {
            // _kernelFiles stays bare: UbootTftpSync stages by name. Only the
            // rendered path carries the directory.
            $this->_kernelUrl = self::TFTP_FILE_DIR . '/' . $this->_kernelFiles[0];
            $this->_initrdUrl = self::TFTP_FILE_DIR . '/' . $this->_kernelFiles[1];
        } else {
            $this->_kernelUrl = $web . 'service/ipxe/' . basename($bzImage);
            $this->_initrdUrl = $web . 'service/ipxe/' . basename($imagefile);
            // Boot files from a site node (#2892 phase 2). A live HTTP
            // render only: the offline TFTP render has no client address.
            // Any miss leaves the URLs on this server.
            $siteBoot = $emitOutput ? SiteBootFiles::pick(
                (string)self::$remoteaddr,
                SiteBootFiles::isHttpsBoot() ? 'https' : 'http',
                $this->_kernelFiles,
                [],
                self::$Host
            ) : null;
            if (null !== $siteBoot) {
                $this->_masterUrls = [$this->_kernelUrl, $this->_initrdUrl];
                $this->_kernelUrl = $siteBoot['base'] . $this->_kernelFiles[0];
                $this->_initrdUrl = $siteBoot['base'] . $this->_kernelFiles[1];
                SiteBootFiles::logPick($siteBoot, (string)self::$remoteaddr);
            }
        }

        $StorageNodeID = self::minId(
            Route::getIds('storagenode', ['isEnabled' => 1, 'isMaster' => 1])
        );
        $StorageNode = new StorageNode($StorageNodeID);
        if ($StorageNode->isValid()) {
            /*
             * Cast before trim(). StorageNode::get() is documented as
             * returning object, so the un-cast form is the same finding
             * IpxeBootMenu carries three times in the phpstan baseline --
             * copying it here would just be copying a known wart.
             */
            $nodeIp = trim((string)$StorageNode->get('ip'));
            $this->_storage = sprintf(
                'storage=%s:/%s/ fosscripts=%d storageip=%s',
                // Bracketed in the NFS target only; storageip stays bare.
                self::urlHost($nodeIp),
                trim((string)$StorageNode->get('path'), '/'),
                // The group of this node: FOS fetches its scripts from the
                // FOG server for it (service/fosscripts.php).
                (int)$StorageNode->get('storagegroupID'),
                $nodeIp
            );
        }

        /*
         * The append line every task starts from. Unlike iPXE's, it carries
         * no 'kernel <file>' prefix and no initrd= -- extlinux names both on
         * their own directives -- and no setmacto=${setmacto}, because that
         * is an iPXE variable and U-Boot would pass the four literal
         * characters '${se' onward to the kernel.
         */
        // The kernel line's web= and fogpin= only (#2906): a storage node that
        // renders this menu over http gives FOS https and the main server's
        // stored pin for the web host.
        list($kernelWeb, $kernelPin) = FosTlsPin::kernelWeb($web);
        $this->_kernel = sprintf(
            'loglevel=%s root=/dev/ram0 rw ramdisk_size=%s%sweb=%s%s '
            . 'consoleblank=0%srootfstype=ext4%s%s %s',
            $kernelLogLevel,
            $kernelRamDisk,
            strlen($keymap) ? sprintf(' keymap=%s ', $keymap) : ' ',
            $kernelWeb,
            $kernelPin,
            $kernelDebug ? ' debug ' : ' ',
            $kernelArgs ? sprintf(' %s', self::stripContentArgs($kernelArgs)) : '',
            (
                self::$Host->isValid() && self::$Host->get('kernelArgs') ?
                sprintf(' %s', self::stripContentArgs(self::$Host->get('kernelArgs'))) :
                ''
            ),
            $this->_storage
        );

        try {
            if (self::$Host->isValid() && self::$Host->get('task')->isValid()) {
                $this->getTasking();
            } else {
                $this->printDefault();
            }
        } catch (UbootRenderHalted $e) {
            // _printImageIgnored() already built $this->_output; getTasking()
            // has no return after calling it (see that hook's own comment),
            // so this is what stops it here instead of running on into
            // _printTasking() and overwriting a single-document format with
            // a second, contradictory one.
            unset($e);
        }
        if ($emitOutput) {
            echo $this->_output;
            exit();
        }
    }

    /**
     * Emit a complete extlinux config.
     *
     * One label, always named 'fog', always the default: U-Boot's parser
     * takes `default` by label name, and a board with no console (which is
     * most of them) cannot pick from a menu anyway. `timeout` is in tenths of
     * a second and 1 is the shortest non-zero value -- 0 means "wait
     * forever", which would hang a headless board.
     *
     * @param array  $lines  the directives inside the label
     * @param string $reason a comment line explaining the config, or ''
     * @param array|null $fallback the directives of a second label, 'fogmaster',
     *                             or null for none
     *
     * @return void
     */
    private function _emit(array $lines, $reason = '', $fallback = null)
    {
        $out = ['# Generated by FOG Project. Do not edit -- it is not stored.'];
        if ('' !== $reason) {
            $out[] = '# ' . $reason;
        }
        $out[] = 'default fog';
        $out[] = 'timeout 1';
        $out[] = '';
        $out[] = 'label fog';
        foreach ($lines as $line) {
            $out[] = '    ' . $line;
        }
        // A tasking that boots from a site node passes the same lines with
        // this server's URLs. U-Boot's pxe code boots a label it has not
        // tried when the first one fails.
        if (null !== $fallback) {
            $out[] = '';
            $out[] = 'label fogmaster';
            foreach ($fallback as $line) {
                $out[] = '    ' . $line;
            }
        }

        $this->_output = implode("\n", $out) . "\n";
    }

    /**
     * What a host with no tasking should do: nothing, and quickly.
     *
     * `localboot` is U-Boot's own directive for "I am not booting anything,
     * carry on" -- it returns from the pxe command and lets the board's
     * bootcmd fall through to its next boot method, which is the disk. There
     * is no menu here on purpose: a FOG boot menu is a list of things a
     * technician picks with a keyboard on a screen, and the boards this
     * serves generally have neither.
     *
     * @return void
     */
    public function printDefault()
    {
        $this->_emit(
            [
                'menu label Boot from local disk',
                'localboot 0',
            ],
            'No tasking for this host.'
        );
    }

    /**
     * A MAC this host is registered under is on the image-ignore list.
     *
     * @return void
     */
    protected function _printImageIgnored()
    {
        $this->_emit(
            [
                'menu label Boot from local disk',
                'localboot 0',
            ],
            'This MAC is set to be ignored for imaging.'
        );
        /*
         * Stop here, which IpxeBootMenu's version deliberately does not --
         * it prints a notice and lets getTasking() carry on, because an iPXE
         * script is a sequence and a later chain simply wins. extlinux is a
         * single document: a second `label fog` after this one is not a
         * later instruction, it is a duplicate the parser resolves by taking
         * whichever it saw first. Emitting both would make the ignore flag
         * either meaningless or silently authoritative depending on order.
         */
        throw new UbootRenderHalted();
    }

    /**
     * The image deploy policy refused this host's deploy (#2429).
     *
     * The board boots its local disk and the reason is the config's comment.
     * It stops the render the way _printImageIgnored() does: extlinux is one
     * document, so no `label fog` for the deploy may follow.
     *
     * @param string $reason why the policy refused, flattened to one line
     *
     * @return void
     */
    protected function _printDeployRefused($reason)
    {
        $this->_emit(
            [
                'menu label Boot from local disk',
                'localboot 0',
            ],
            trim((string)preg_replace('/\s+/', ' ', (string)$reason))
        );
        throw new UbootRenderHalted();
    }

    /**
     * Emit the kernel chain for a task.
     *
     * @param array $kernelArgsArray the argument set getTasking() computed
     *
     * @return void
     */
    protected function _printTasking($kernelArgsArray)
    {
        /*
         * Whitespace collapsed, not just trimmed. The base argument
         * string is built with the same conditional-space format
         * IpxeBootMenu uses, which leaves double spaces where an
         * optional argument is absent -- harmless on a kernel command
         * line, but this file is meant to be readable with curl by
         * someone debugging a board they cannot see.
         */
        $append = 'append ' . trim(
            (string)preg_replace(
                '/\s+/',
                ' ',
                $this->_kernel . ' '
                . self::flattenKernelArgs($kernelArgsArray)
            )
        );
        // U-Boot removes one level of backslashes from this line, and reads a
        // quote as its own. So the coded account of kernelWord() gets both
        // once more, and FOS sees what kernelWord() wrote.
        $append = (string)preg_replace_callback(
            "/ winuser=\\$'([^' ]*)'/",
            static function ($match) {
                return " winuser=$'" . str_replace('\\', '\\\\', $match[1]) . "\\'";
            },
            $append
        );
        $this->_emit(
            [
                'menu label FOG Project tasking',
                'kernel ' . $this->_kernelUrl,
                'initrd ' . $this->_initrdUrl,
                $append,
            ],
            '',
            null === $this->_masterUrls ? null : [
                'menu label FOG Project tasking (this server)',
                'kernel ' . $this->_masterUrls[0],
                'initrd ' . $this->_masterUrls[1],
                $append,
            ]
        );
    }

    /**
     * Memtest cannot run here.
     *
     * memdisk is a 16-bit x86 real-mode loader and memtest86+ is an x86
     * image; neither has an aarch64 build, which is why the arm64 arch
     * profile in IpxeBootMenu sets 'memdisk' => false. Say so rather than
     * emitting a config that would fail in U-Boot with nothing to explain
     * it -- a board that silently does not boot is exactly the failure that
     * made forums topic 18229 unreadable.
     *
     * @return void
     */
    protected function _printMemtestTasking()
    {
        $this->_emit(
            [
                'menu label Boot from local disk',
                'localboot 0',
            ],
            'Memtest is an x86 image; FOG ships no ARM build of it. '
            . 'Cancel this task and run memtest from the board vendor.'
        );
    }
}
