<?php
/**
 * Network: this server's interfaces, DHCP leases, reservations and settings.
 *
 * PHP version 7.4+
 *
 * @category NetworkManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\CSRF;
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Items\HostNetworkNeighbor;
use FOG\Items\StorageNode;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Managers\NetworkDnsRecordManager;
use FOG\Managers\NetworkLeaseManager;
use FOG\Managers\NetworkNameRequestManager;
use FOG\Managers\NetworkReservationManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\NetworkSettingsRequestManager;
use FOG\Managers\NetworkVlanManager;
use FOG\Managers\TaskManager;
use FOG\Net\CertExpiry;
use FOG\Net\DhcpBootOptions;
use FOG\Net\NetworkAuditRows;
use FOG\Net\NetworkCounts;
use FOG\Net\NetworkDnsRecords;
use FOG\Net\NetworkNames;
use FOG\Net\NetworkOverview;
use FOG\Net\NetworkProfileDbWriter;
use FOG\Net\NetworkProfiles;
use FOG\Net\NetworkReservations;
use FOG\Net\NetworkScopes;
use FOG\Net\NetworkServices;
use FOG\Net\NetworkSettings;
use FOG\Net\NetworkVlans;
use FOG\Net\PxeHealth;
use FOG\Net\RelayDiagnostics;
use FOG\Net\SiteBootFiles;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\NetworkServiceRunner;

/**
 * Network: this server's interfaces, DHCP leases, reservations and settings.
 *
 * Its own node rather than three tabs on the FOG Configuration page, so the
 * network pages sit together in the sidebar under Network. They are the same
 * pages, moved: the sub names are unchanged.
 *
 * MOVING THEM DOES NOT MOVE THEIR GATE. Authorization::NODE_ALIASES maps
 * `network` onto the `settings` node -- exactly what `about` maps to -- so
 * everyone who could open these pages before still can and nobody new can.
 * The sub names (netservices, netleases, netreservations, netscopes,
 * getnetleases, netsettings) are kept so resolvePagePermission() returns the
 * identical permission for each: a GET is settings.view and a POST is
 * settings.edit. netscopes (DHCP Scopes, #2313) is new, and takes the same.
 * getnetscopes, getnetreservations and getnetdnsrecords (#4204) feed the
 * tables of three of these pages, and take settings.view.
 * netvlans (VLANs, #2313) is the exception: its GET and its POST both need
 * network.vlan (Authorization::SUB_OVERRIDES).
 * netdns (DNS Names) keeps its GET on settings.view, and its POST, which adds
 * or removes a server name (#2313), takes network.dns.
 * netdnsrecords (DNS Records, #2267) is the same: a GET is settings.view, and
 * its POST, which stores a record that root writes into the dnsmasq
 * configuration, takes network.dns.
 * netprofiles (Profiles, #2313) takes the default: a GET, and the export
 * download netprofilesexport, are settings.view, and the import POST is
 * settings.edit. Inside the import, the VLAN section needs network.vlan and
 * the menu limits need ipxe.edit.
 * netoverview (Overview, #2267) takes the default too: a GET is settings.view.
 * It shows the VLANs card only to a holder of network.vlan.
 * netpxe (PXE Health, #2267) takes the default as well: a GET is
 * settings.view. It changes nothing.
 * nettopology (Network Topology, #2477) takes the default: the page, its
 * grid feed getnettopology and the download nettopologyexport are
 * settings.view. Every row, count and filter option is also inside the
 * host site boundary. It changes nothing.
 *
 * @category NetworkManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'network';
    /**
     * The requests the VLANs page takes.
     *
     * @var array
     */
    const VLAN_ACTIONS = ['add', 'remove', 'confirm'];
    /**
     * The request fields of the Network Topology filters, and the filter
     * key topology() takes for each.
     *
     * @var array
     */
    const TOPOLOGY_FILTERS = [
        'topoSwitch' => 'switch',
        'topoVlan' => 'vlan',
        'topoSpeed' => 'speed',
        'topoGroup' => 'group',
        'topoScope' => 'scope',
        'topoStale' => 'stale',
        'topoChanged' => 'changed'
    ];
    /**
     * Initializes the network page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Network');
        parent::__construct($this->name);
    }
    /**
     * Redirects to the Overview, the first Network page, when entering the
     * node.
     *
     * Variadic to match FOGPage::index(...$args).
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        self::redirect('?node=network&sub=netoverview');
    }
    /**
     * The Network Overview page: one card for each Network page, with its key
     * count and a flag when something needs attention. Read-only.
     *
     * No permission override: sub=netoverview resolves to network ->
     * settings, and a GET to settings.view (Authorization::_subToAction()).
     * The VLANs card shows only for network.vlan, as the VLANs page needs it.
     * A source that cannot be read gives a card with no number and no flag,
     * so one failure does not take the page down.
     *
     * @return void
     */
    public function netoverview()
    {
        $this->title = _('Network Overview');
        $in = [];
        $problem = ['code' => '', 'interface' => '', 'ip' => ''];
        // Each source is read alone. A throw leaves its key out of $in.
        try {
            $ns = new NetworkServices();
            $in['interfaces'] = count($ns->interfaces());
            $services = $ns->services();
            $in['listening'] = count(
                array_filter(
                    $services,
                    function ($svc) {
                        return true === $svc['listening'];
                    }
                )
            );
            $problem = $ns->dhcpInterfaceProblem();
            $in['dhcpProblem'] = $problem['code'];
        } catch (\Throwable $ex) {
            // The Services card says "Not available".
        }
        // Its own block, so a services read failure does not blank the card.
        try {
            $names = (new NetworkServices())->serverNames();
            if ($names['present']) {
                $in['names'] = ('' === $names['hostname'] ? 0 : 1)
                    + count($names['aliases']) + count($names['extra']);
            }
        } catch (\Throwable $ex) {
            // The DNS Names card says "Not available".
        }
        try {
            $leases = new NetworkLeaseManager();
            $total = $leases->total();
            $pool = NetworkServices::poolUsage(
                // A separate instance on purpose: a throw in the first
                // block must not take out the Leases card.
                (new NetworkServices())->config(),
                $leases->activeAddresses('v4')
            );
            // Set together, so a throw above leaves neither.
            $in['leases'] = $total;
            $in['pool'] = $pool;
        } catch (\Throwable $ex) {
            // The Leases card says "Not available".
        }
        try {
            $in['reservations'] = (new NetworkReservationManager())->all();
        } catch (\Throwable $ex) {
            // The Reservations card says "Not available".
        }
        try {
            $in['dnsRecords'] = (new NetworkDnsRecordManager())->all();
        } catch (\Throwable $ex) {
            // The DNS Records card says "Not available".
        }
        try {
            $in['scopes'] = (new NetworkScopeManager())->listing();
        } catch (\Throwable $ex) {
            // The Scopes and Relay cards say "Not available".
        }
        // The local PXE checks only: the Overview never fetches the menu.
        try {
            $pxe = $this->_pxeInputs(false);
            $pxe['menu'] = PxeHealth::NOT_CHECKED;
            $in['pxe'] = PxeHealth::summary(PxeHealth::checks($pxe));
        } catch (\Throwable $ex) {
            // The PXE Health card says "Not available".
        }
        $in['vlans'] = null;
        if (Authorization::can('network.vlan')) {
            try {
                $in['vlans'] = (new NetworkVlanManager())->listing();
            } catch (\Throwable $ex) {
                // The card stays, and says "Not available".
                $in['vlansUnreadable'] = true;
            }
        }
        try {
            $latest = (new NetworkNameRequestManager())->history(1);
            $in['namesLatest'] = [] === $latest ? '' : $latest[0]['state'];
        } catch (\Throwable $ex) {
            // The names card shows no request state.
        }
        try {
            $latest = (new NetworkSettingsRequestManager())->history(1);
            $in['settingsLatest'] = [] === $latest ? '' : $latest[0]['state'];
        } catch (\Throwable $ex) {
            // The Settings card says "Not available".
        }

        $cards = '';
        foreach (NetworkOverview::cards($in) as $card) {
            $cards .= $this->_overviewCard($card, $problem);
        }
        echo '<div class="row g-3" id="networkOverview">' . $cards . '</div>';
    }
    /**
     * The markup of one Overview card. The whole card is one link.
     *
     * @param array $card    one card of NetworkOverview::cards()
     * @param array $problem NetworkServices::dhcpInterfaceProblem()
     *
     * @return string the markup, escaped
     */
    private function _overviewCard(array $card, array $problem)
    {
        $e = ['Initiator', 'e'];
        $labels = [
            'netservices' => [_('Services'), 'fa-network-wired'],
            'netleases' => [_('DHCP Leases'), 'fa-list'],
            'netreservations' => [_('Reservations'), 'fa-bookmark'],
            'netscopes' => [_('DHCP Scopes'), 'fa-sitemap'],
            'netrelay' => [_('Routing and Relay'), 'fa-route'],
            'netpxe' => [_('PXE Health'), 'fa-stethoscope'],
            'netvlans' => [_('VLANs'), 'fa-layer-group'],
            'netdns' => [_('DNS Names'), 'fa-globe'],
            'netdnsrecords' => [_('DNS Records'), 'fa-address-book'],
            'netsettings' => [_('Settings'), 'fa-gear'],
            'netprofiles' => [_('Profiles'), 'fa-file-export'],
        ];
        $colors = [
            'ok' => 'primary',
            'info' => 'info',
            'warn' => 'warning',
            'danger' => 'danger',
        ];
        list($title, $icon) = $labels[$card['sub']];
        $badge = '';
        if ('ok' !== $card['level']) {
            $badge = ' <span class="badge text-bg-' . $colors[$card['level']]
                . '">' . $e($this->_overviewReason($card['reason'], $problem))
                . '</span>';
        }
        $count = null === $card['count']
            ? '&mdash;'
            : $e(number_format($card['count']));
        return '<div class="col-sm-6 col-lg-4">'
            . '<a class="text-decoration-none" href="'
            . $e('?node=network&sub=' . $card['sub']) . '">'
            . '<div class="card card-outline card-' . $colors[$card['level']]
            . ' h-100"><div class="card-body">'
            // AdminLTE floats .card-title, so the count would sit against the
            // title. A flex row puts the title left and the count right.
            . '<div class="d-flex justify-content-between align-items-center mb-2">'
            . '<h5 class="card-title mb-0"><i class="fas ' . $icon . '"></i> '
            . $e($title) . '</h5>'
            . '<span class="fs-3 fw-semibold">' . $count . '</span></div>'
            . '<p class="mb-1 text-muted">'
            . $e($this->_overviewDetail($card['detail'])) . '</p>'
            . '<div>' . $badge . '</div>'
            . '</div></div></a></div>';
    }
    /**
     * The translated detail line of an Overview card.
     *
     * @param array $detail code and params, from NetworkOverview::cards()
     *
     * @return string the text
     */
    private function _overviewDetail(array $detail)
    {
        $p = $detail['params'];
        switch ($detail['code']) {
            case 'interfaces_listening':
                return sprintf(
                    _('Interfaces: %1$d. Services listening: %2$d.'),
                    $p[0],
                    $p[1]
                );
            case 'leases':
                return _('Leases the server has read.');
            case 'pool':
                return sprintf(
                    _('IPv4 pool: %1$d%% used (%2$s of %3$s addresses).'),
                    $p[0],
                    number_format($p[1]),
                    number_format($p[2])
                );
            case 'enabled':
                return sprintf(_('Enabled: %d.'), $p[0]);
            case 'kinds':
                return sprintf(
                    _('Relay: %1$d. Direct: %2$d. Site only: %3$d.'),
                    $p[0],
                    $p[1],
                    $p[2]
                );
            case 'relay':
                return _('Relay scopes and the route to each relay.');
            case 'pxe':
                return sprintf(
                    _('Passed: %1$d. Warnings: %2$d. Failed: %3$d.'),
                    $p[0],
                    $p[1],
                    $p[2]
                );
            case 'vlans':
                return _('VLAN interfaces that FOG made.');
            case 'names':
                return _('Names for this server.');
            case 'dnsrecords':
                return sprintf(
                    _('Hosts: %1$d. Aliases: %2$d. Forwarders: %3$d.'),
                    $p[0],
                    $p[1],
                    $p[2]
                );
            case 'settings':
                return _('Change the network settings of this server.');
            case 'profiles':
                return _('Export and import the network configuration.');
        }
        return _('Not available');
    }
    /**
     * The translated attention text of an Overview card.
     *
     * @param array $reason code and count, from NetworkOverview::cards()
     * @param array $problem NetworkServices::dhcpInterfaceProblem()
     *
     * @return string the text
     */
    private function _overviewReason(array $reason, array $problem)
    {
        $n = (int)$reason['count'];
        switch ($reason['code']) {
            case 'dhcp_interface':
                return $this->_netInterfaceProblemText($problem);
            case 'pool_full':
                return sprintf(_('The IPv4 pool is %d%% full.'), $n);
            case 'failed':
                return sprintf(_('Failed: %d'), $n);
            case 'in_progress':
                return sprintf(_('In progress: %d'), $n);
            case 'warnings':
                return sprintf(_('Warnings: %d'), $n);
            case 'awaiting':
                return sprintf(_('Waiting for confirmation: %d'), $n);
        }
        return '';
    }
    /**
     * The PXE Health page: whether this server is ready to network-boot
     * clients. Read-only; it changes nothing.
     *
     * No permission override: sub=netpxe resolves to network -> settings, and
     * a GET to settings.view (Authorization::_subToAction()). The iPXE menu is
     * fetched only on a GET with menu=1, from the "Check the iPXE menu" link,
     * and never on a plain page load.
     *
     * @return void
     */
    public function netpxe()
    {
        $this->title = _('PXE Health');
        $in = $this->_pxeInputs();
        $in['menu'] = PxeHealth::NOT_CHECKED;
        // GET only: a POST of menu=1 does not start a request from this server.
        if ('1' === (string)filter_input(INPUT_GET, 'menu')) {
            $in['menu'] = $this->_pxeMenu();
        }
        $rows = PxeHealth::checks($in);
        $e = ['Initiator', 'e'];
        $colors = [
            'pass' => 'success',
            'warn' => 'warning',
            'fail' => 'danger',
            'unknown' => 'secondary',
            'notchecked' => 'secondary',
        ];
        $labels = [
            'pass' => _('Pass'),
            'warn' => _('Warning'),
            'fail' => _('Fail'),
            'unknown' => _('Unknown'),
            'notchecked' => _('Not checked'),
        ];
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr><td>' . $e($this->_pxeLabel($row['key'])) . '</td>'
                . '<td><span class="badge text-bg-' . $colors[$row['status']]
                . '">' . $e($labels[$row['status']]) . '</span></td>'
                . '<td>' . $e($this->_pxeDetail($row)) . '</td></tr>';
        }
        $intro = '<p class="form-text">' . $e(
            _(
                'This page is read-only. It checks this server only. A pass '
                . 'does not prove that a client boots: the client firmware, '
                . 'the client network and the Secure Boot trust are on the '
                . 'client.'
            )
        ) . '</p>';
        // An external DHCP server is told the names the installer recorded.
        // An unreadable .fognetwork (null) is not "DHCP is external".
        if (false === ($in['dhcpManaged'] ?? null)) {
            $intro .= '<div class="alert alert-info">' . $e(
                _(
                    'FOG does not run DHCP here. Set DHCP option 67 on your '
                    . 'DHCP server to the boot file names below.'
                )
            ) . '</div>';
        }
        $button = '<p><a class="btn btn-primary" href="'
            . $e('?node=network&sub=netpxe&menu=1') . '">'
            . $e(_('Check the iPXE menu')) . '</a></p>';
        echo $this->_box(
            _('PXE Health'),
            $intro . $button . self::listTable(
                'netpxeTable',
                [_('Check'), _('Status'), _('Detail')],
                $body
            )
        );
    }
    /**
     * The inputs of PxeHealth::checks() that this server reads locally: every
     * one except the iPXE menu. Each source is read alone, so a throw leaves
     * its key out and its check says "Unknown".
     *
     * The boot file names come from .fognetwork (NET_boot_*), which the
     * installer writes: the web cannot read .fogsettings. A name that fails
     * the bootpath rule is refused here again and is never read, and a file is
     * read only when its real path is under the TFTP root.
     *
     * @param bool $withCert true to connect to port 443 and read the
     *                       certificate; false (the Overview) leaves the
     *                       certificate "not checked"
     *
     * @return array the input of PxeHealth::checks(), without menu
     */
    private function _pxeInputs(bool $withCert = true): array
    {
        $in = [];
        $config = [];
        $ns = null;
        try {
            $ns = new NetworkServices();
            $config = $ns->config();
            // null when .fognetwork is unreadable: not "DHCP is external".
            $in['dhcpManaged'] = [] === $config
                ? null
                : 'yes' === (string)($config['DHCP_enabled'] ?? '');
            $in['services'] = $ns->services();
        } catch (\Throwable $ex) {
            // The service checks say "Unknown".
        }
        try {
            $root = rtrim(trim((string)self::getSetting('FOG_TFTP_ROOT_DIR')), '/');
            $isDir = '' !== $root && is_dir($root);
            $in['tftpRoot'] = [
                'path' => $root,
                'isDir' => $isDir,
                'readable' => $isDir && is_readable($root),
            ];
            $in['bootFiles'] = [];
            foreach (PxeHealth::ARCHS as $arch) {
                $name = (string)($config['NET_boot_' . $arch] ?? '');
                // '' is a name the installer has not recorded.
                $in['bootFiles'][$arch] = '' === $name
                    ? null
                    : $this->_pxeStat($root, $name, true);
            }
            $ipxe = $this->_pxeStat($root, PxeHealth::DEFAULT_IPXE, true);
            $ipxe['chainsBootPhp'] = false;
            if ($ipxe['exists'] && $ipxe['readable']) {
                // 64 KB at most: the file is a few lines.
                $text = @file_get_contents(
                    $root . '/' . PxeHealth::DEFAULT_IPXE,
                    false,
                    null,
                    0,
                    65536
                );
                $ipxe['chainsBootPhp'] = is_string($text)
                    && false !== strpos($text, 'boot.php');
            }
            $in['defaultIpxe'] = $ipxe;
        } catch (\Throwable $ex) {
            // The file checks say "Unknown".
        }
        try {
            $dir = rtrim(trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR')), '/');
            $in['fos'] = [];
            $files = [
                ['x86_64_kernel', 'FOG_TFTP_PXE_KERNEL'],
                ['x86_64_init', 'FOG_PXE_BOOT_IMAGE'],
                ['32bit_kernel', 'FOG_TFTP_PXE_KERNEL_32'],
                ['32bit_init', 'FOG_PXE_BOOT_IMAGE_32'],
                ['arm_kernel', 'FOG_TFTP_PXE_KERNEL_ARM'],
                ['arm_init', 'FOG_PXE_BOOT_IMAGE_ARM'],
            ];
            foreach ($files as $def) {
                $name = trim((string)self::getSetting($def[1]));
                // A name only: a value with a "/" never leaves the directory.
                $in['fos'][] = ['label' => $def[0]] + (
                    1 === preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $name)
                    ? $this->_pxeStat($dir, $name, false)
                    : ['name' => '', 'exists' => false, 'readable' => false, 'size' => 0]
                );
            }
        } catch (\Throwable $ex) {
            // The FOS checks are left out.
        }
        try {
            if (!$withCert) {
                $in['cert'] = PxeHealth::NOT_CHECKED;
            } elseif (null !== $ns && is_array($in['services'] ?? null)) {
                // The served leaf, as a client sees it (also read by the
                // certificate notice).
                $validTo = CertExpiry::servedExpiry($ns, $in['services']);
                if (null !== $validTo) {
                    $in['cert'] = CertExpiry::daysLeft($validTo, time());
                }
            }
        } catch (\Throwable $ex) {
            // The certificate check says "Unknown".
        }
        return $in;
    }
    /**
     * Whether a file exists under a directory, and how big it is.
     *
     * @param string $base    the directory
     * @param string $name    the file, relative to it
     * @param bool   $confine true to read the file only when its real path is
     *                        under the directory (a name of the TFTP root: it
     *                        must pass the bootpath rule too)
     *
     * @return array name, exists, readable, size
     */
    private function _pxeStat(string $base, string $name, bool $confine): array
    {
        $out = ['name' => $name, 'exists' => false, 'readable' => false, 'size' => 0];
        if ('' === $base || '' === $name) {
            return $out;
        }
        if ($confine) {
            if (!NetworkServices::bootPathValid($name)) {
                return $out;
            }
            $real = realpath($base);
            $path = false === $real ? false : realpath($real . '/' . $name);
            if (false === $path || 0 !== strpos($path, $real . '/')) {
                return $out;
            }
        } else {
            $path = $base . '/' . $name;
        }
        if (!is_file($path)) {
            return $out;
        }
        $out['exists'] = true;
        $out['readable'] = is_readable($path);
        $size = @filesize($path);
        $out['size'] = false === $size ? 0 : (int)$size;
        return $out;
    }
    /**
     * Fetches this server's iPXE menu once, as iPXE asks for it.
     *
     * The URL is built as IpxeBootMenu builds it: the protocol of this
     * request, FOG_WEB_HOST and FOG_WEB_ROOT. It goes to this server only.
     * The TLS rule for this server's own host is FOGURLRequests::isFogHost's,
     * unchanged. The request itself is PxeHealth::fetchMenu().
     *
     * @return array status (0 when no answer), ipxe (true when the body starts
     *               with #!ipxe), error (text, '' for none), bytes, noHost
     *               (true when the web host setting is empty) and badHost
     *               (true when it was refused); no request is sent for
     *               either of the last two
     */
    private function _pxeMenu(): array
    {
        list($host, $root) = self::getSetting(['FOG_WEB_HOST', 'FOG_WEB_ROOT']);
        if ('' === trim((string)$host)) {
            return ['status' => 0, 'ipxe' => false, 'error' => '', 'noHost' => true];
        }
        // The URL as IpxeBootMenu builds it. A host that could send the
        // request elsewhere is refused, and nothing is fetched.
        $url = PxeHealth::menuUrl(
            (string)self::$httpproto,
            (string)$host,
            (string)$root
        );
        if (null === $url) {
            return ['status' => 0, 'ipxe' => false, 'error' => '', 'badHost' => true];
        }
        return PxeHealth::fetchMenu($url);
    }
    /**
     * The translated name of a PXE Health check.
     *
     * @param string $key the key of a row of PxeHealth::checks()
     *
     * @return string the text
     */
    private function _pxeLabel(string $key): string
    {
        switch ($key) {
            case 'tftp':
                return _('TFTP service (UDP 69)');
            case 'http':
                return _('HTTP service (TCP 80)');
            case 'https':
                return _('HTTPS service (TCP 443)');
            case 'tftp_root':
                return _('TFTP root directory');
            case 'boot_bios':
                return _('BIOS boot file');
            case 'boot_uefi32':
                return _('32-bit UEFI boot file');
            case 'boot_uefi64':
                return _('64-bit UEFI boot file');
            case 'boot_arm64':
                return _('ARM64 UEFI boot file');
            case 'default_ipxe':
                return _('Default iPXE script');
            case 'menu':
                return _('iPXE boot menu');
            case 'fos_x86_64_kernel':
                return _('FOS kernel (x86_64)');
            case 'fos_x86_64_init':
                return _('FOS init (x86_64)');
            case 'fos_32bit_kernel':
                return _('FOS kernel (32-bit)');
            case 'fos_32bit_init':
                return _('FOS init (32-bit)');
            case 'fos_arm_kernel':
                return _('FOS kernel (ARM)');
            case 'fos_arm_init':
                return _('FOS init (ARM)');
            case 'cert':
                return _('HTTPS certificate');
            case 'secureboot_signatures':
                return _('Secure Boot signatures');
        }
        return $key;
    }
    /**
     * The translated detail line of a PXE Health check.
     *
     * @param array $row a row of PxeHealth::checks()
     *
     * @return string the text
     */
    private function _pxeDetail(array $row): string
    {
        $p = $row['params'];
        switch ($row['code']) {
            case 'listening':
                return _('The service is listening.');
            case 'not_listening':
                return _('Nothing is listening on the port.');
            case 'no_data':
                return _('This server could not read this information.');
            case 'dir_ok':
                return sprintf(_('The directory "%s" exists and the web server can read it.'), $p[0]);
            case 'not_dir':
                return sprintf(_('The directory "%s" does not exist.'), $p[0]);
            case 'dir_not_readable':
                return sprintf(_('The web server cannot read the directory "%s".'), $p[0]);
            case 'rerun_installer':
                return _('The installer has not recorded this name. Run the installer again.');
            case 'not_set':
                return _('The setting for this file is empty.');
            case 'missing':
                return sprintf(_('The file "%s" does not exist.'), $p[0]);
            case 'empty':
                return sprintf(_('The file "%s" is empty.'), $p[0]);
            case 'not_readable':
                return sprintf(
                    _('The web server cannot read "%s". TFTP may still serve it, because the TFTP daemon runs as another user.'),
                    $p[0]
                );
            case 'present':
                return sprintf(_('"%1$s" exists (%2$s bytes).'), $p[0], number_format($p[1]));
            case 'chains_boot_php':
                return _('The script sends the client to boot.php.');
            case 'no_boot_php':
                return _('The script does not mention boot.php, so a client may not reach the menu.');
            case 'menu_not_checked':
                return _('Not fetched. Select "Check the iPXE menu".');
            case 'menu_ok':
                return sprintf(_('boot.php answered with HTTP %d and an iPXE script.'), $p[0]);
            case 'menu_not_ipxe':
                return sprintf(_('boot.php answered with HTTP %d, but the body is not an iPXE script.'), $p[0]);
            case 'menu_status':
                return sprintf(_('boot.php answered with HTTP %d.'), $p[0]);
            case 'menu_no_host':
                return _('The web host setting is empty, so no request was sent.');
            case 'menu_bad_host':
                return _('The web host setting is not a host name or address with an optional port, so no request was sent.');
            case 'menu_error':
                return sprintf(_('The request failed: %s'), $p[0]);
            case 'menu_no_answer':
                return _('boot.php did not answer.');
            case 'cert_days':
            case 'cert_expires_soon':
                return sprintf(_('The certificate expires in %d days.'), $p[0]);
            case 'cert_expired':
                return _('The certificate has expired.');
            case 'cert_not_checked':
                return _('Not checked on this page.');
            case 'signatures_not_checked':
                return _('This page does not verify signatures. That needs tools that run as root.');
        }
        return _('Not available');
    }
    /**
     * The Network Services page: this server's interfaces, and the state of
     * the network services FOG cares about. Read-only; it changes nothing.
     *
     * No permission override: sub=netservices resolves to network -> settings,
     * and a GET to settings.view (Authorization::_subToAction()).
     *
     * @return void
     */
    public function netservices()
    {
        $this->title = _('Network Services');
        $ns = new NetworkServices();

        $intro = '<p class="form-text">' . _(
            'This page is read-only. The status comes from the sockets this '
            . 'server has open right now. "Managed by" comes from the '
            . 'settings the installer last wrote.'
        ) . '</p>';

        $rows = '';
        foreach ($ns->interfaces() as $if) {
            $badge = $if['fog']
                ? ' <span class="badge text-bg-primary">'
                    . \Initiator::e(_('FOG interface')) . '</span>'
                : '';
            $state = $if['up']
                ? '<span class="badge text-bg-success">' . \Initiator::e(_('Up'))
                    . '</span>'
                : '<span class="badge text-bg-secondary">'
                    . \Initiator::e(_('Down')) . '</span>';
            $rows .= '<tr><td>' . \Initiator::e($if['name']) . $badge . '</td>'
                . '<td><code>' . \Initiator::e($if['mac']) . '</code></td>'
                . '<td>' . $state . '</td>'
                . '<td>' . \Initiator::e($this->_netLinkText($if['operstate'])) . '</td>'
                . self::_orderedCell(
                    \Initiator::e($this->_netSpeedText($if['speed'])),
                    $if['speed'] ?? -1
                )
                . '<td>' . \Initiator::e($this->_netDuplexText($if['duplex'])) . '</td>'
                . $this->_addressesCell($if['ipv4'])
                . $this->_addressesCell($if['ipv6']) . '</tr>';
        }
        // A DHCP interface that cannot serve FOG clients, said once.
        $problem = $ns->dhcpInterfaceProblem();
        $warning = '' === $problem['code']
            ? ''
            : '<div class="alert alert-warning">' . \Initiator::e(
                $this->_netInterfaceProblemText($problem)
            ) . '</div>';
        $body = $intro . $warning . self::listTable(
            'netInterfacesTable',
            [
                _('Interface'),
                _('MAC'),
                _('State'),
                _('Link'),
                _('Speed'),
                _('Duplex'),
                _('IPv4'),
                _('IPv6')
            ],
            $rows
        );
        echo $this->_box(_('Network Interfaces'), $body);

        $rows = '';
        foreach ($ns->services() as $svc) {
            if (null === $svc['listening']) {
                $status = '&mdash;';
            } elseif ($svc['listening']) {
                $status = '<span class="badge text-bg-success">'
                    . \Initiator::e(_('Listening')) . '</span>';
            } else {
                $status = '<span class="badge text-bg-secondary">'
                    . \Initiator::e(_('Not listening')) . '</span>';
            }
            $proto = null === $svc['proto']
                ? '&mdash;'
                : \Initiator::e(strtoupper($svc['proto']) . '/' . $svc['port']);
            $rows .= '<tr><td>'
                . \Initiator::e($this->_netServiceLabel($svc['key']))
                . '</td>'
                . self::_orderedCell($proto, $svc['port'] ?? -1)
                . '<td>' . $status . '</td>'
                . $this->_addressesCell($svc['addresses'])
                . '<td>'
                . \Initiator::e($this->_netManagedText($svc['managed']))
                . '</td></tr>';
        }
        $body = self::listTable(
            'netServicesTable',
            [
                _('Service'),
                _('Protocol/Port'),
                _('Status'),
                _('Listening on'),
                _('Managed by')
            ],
            $rows
        );
        echo $this->_box(_('Services'), $body);
    }
    /**
     * The translated link state of an interface (its operstate).
     *
     * @param string $operstate the kernel's text, '' when unknown
     *
     * @return string the label
     */
    private function _netLinkText($operstate)
    {
        switch ($operstate) {
            case 'up':
                return _('Up');
            case 'down':
                return _('Down');
            case 'lowerlayerdown':
                return _('Lower layer down');
            case 'dormant':
                return _('Dormant');
            case 'notpresent':
                return _('Not present');
        }
        return _('Unknown');
    }
    /**
     * The translated link speed of an interface.
     *
     * @param int|null $speed Mb/s, null when unknown
     *
     * @return string the text
     */
    private function _netSpeedText($speed)
    {
        return null === $speed
            ? _('Unknown')
            : sprintf(_('%d Mb/s'), $speed);
    }
    /**
     * The translated duplex of an interface.
     *
     * @param string $duplex full, half or ''
     *
     * @return string the label
     */
    private function _netDuplexText($duplex)
    {
        switch ($duplex) {
            case 'full':
                return _('Full');
            case 'half':
                return _('Half');
        }
        return _('Unknown');
    }
    /**
     * The translated text for a NetworkServices::dhcpInterfaceProblem() answer.
     *
     * @param array $p code, interface, ip
     *
     * @return string the text, '' when there is no problem
     */
    private function _netInterfaceProblemText(array $p)
    {
        switch ($p['code']) {
            case NetworkServices::IF_MISSING:
                return sprintf(
                    _('DHCP is set to listen on %s, but this server has no '
                        . 'interface with that name. Run the installer again '
                        . 'to choose the interface.'),
                    $p['interface']
                );
            case NetworkServices::IF_DOWN:
                return sprintf(
                    _('DHCP is set to listen on %s, but that interface is '
                        . 'down.'),
                    $p['interface']
                );
            case NetworkServices::IF_NO_FOG_IP:
                return sprintf(
                    _('DHCP is set to listen on %1$s, but %1$s does not have '
                        . 'the FOG server address %2$s. Clients that boot '
                        . 'from this DHCP server are sent to an address that '
                        . 'this interface does not have.'),
                    $p['interface'],
                    $p['ip']
                );
        }
        return '';
    }
    /**
     * The translated label for a NetworkServices service key.
     *
     * @param string $key the key services() returns
     *
     * @return string the label
     */
    private function _netServiceLabel($key)
    {
        switch ($key) {
            case 'dhcp4':
                return _('DHCPv4');
            case 'pxeproxy':
                return _('PXE proxy (boot server)');
            case 'dhcp6':
                return _('DHCPv6');
            case 'dns':
                return _('DNS');
            case 'tftp':
                return _('TFTP');
            case 'http':
                return _('HTTP');
            case 'https':
                return _('HTTPS');
            case 'ra':
                return _('IPv6 Router Advertisement');
        }
        return (string)$key;
    }
    /**
     * The translated "managed by" text for a NetworkServices answer.
     *
     * @param array $m code, engine, detail
     *
     * @return string the text
     */
    private function _netManagedText(array $m)
    {
        if ('unknown' === $m['code']) {
            return _('Unknown — re-run the installer');
        }
        if ('fog' !== $m['code']) {
            return _('Not managed by FOG');
        }
        if ('' === $m['engine']) {
            return _('FOG');
        }
        if ('proxy' === $m['detail']) {
            return sprintf(_('FOG (%s, proxy)'), $m['engine']);
        }
        if ('' !== $m['detail']) {
            return sprintf(_('FOG (%s, %s mode)'), $m['engine'], $m['detail']);
        }
        return sprintf(_('FOG (%s)'), $m['engine']);
    }
    /**
     * One escaped value per line, for a table cell.
     *
     * @param array $values the values
     *
     * @return string the cell content, a dash when there are none
     */
    private function _netLines(array $values)
    {
        if (!count($values)) {
            return '&mdash;';
        }
        return implode('<br>', array_map(['Initiator', 'e'], $values));
    }
    /**
     * A cell of a listTable() column whose text does not sort by itself.
     *
     * DataTables looks at the first row only, so every cell of such a column
     * is made here, also an empty one.
     *
     * @param string     $html  the escaped content
     * @param string|int $order the value that sorts it
     *
     * @return string
     */
    private static function _orderedCell($html, $order)
    {
        // The search takes the text, not the tags. It is escaped already.
        return '<td data-order="' . \Initiator::e($order) . '" data-search="'
            . strip_tags(str_replace('<br>', ' ', $html)) . '">'
            . $html . '</td>';
    }
    /**
     * The cell of some addresses, one on each line, sorted by the first one.
     *
     * @param array $addresses the addresses, each with or without a prefix
     *
     * @return string
     */
    private function _addressesCell(array $addresses)
    {
        return self::_orderedCell(
            $this->_netLines($addresses),
            self::_addressSortKey(explode('/', $addresses[0] ?? '', 2)[0])
        );
    }
    /**
     * The DNS Names page: the server name, aliases and addresses the
     * installer configured, the names added on this page, and the names the
     * served certificate carries.
     *
     * A name or address the certificate does not carry is marked, because a
     * client that uses it gets a TLS name error. The page only reads. A name
     * is added or removed by a request that netdnsPost() stores and the root
     * daemon applies (#2313).
     *
     * No permission override on the read: sub=netdns resolves to
     * network -> settings, and a GET to settings.view
     * (Authorization::SUB_OVERRIDES). The POST takes network.dns.
     *
     * @return void
     */
    public function netdns()
    {
        echo $this->_dnsView();
    }
    /**
     * Requests that a server name is added or removed. Nothing here changes
     * the server. The request is stored, and the root daemon applies it.
     *
     * sub=netdns on a POST resolves to network.dns (Authorization), and the
     * permission is checked again here. The checks are in NetworkNames. The
     * page checks the name against the Web CA's nameConstraints, which it
     * reads from the CA certificate the server sends, so that a refusal can
     * say why. The daemon checks again, and apply-names.sh makes the last
     * check with `openssl verify` of the new leaf.
     *
     * The values are read as they were sent. The name is made lowercase: a DNS
     * name has no case, and the validator accepts only the lowercase form.
     *
     * It answers JSON: 403 without the permission, 422 for a refusal with a
     * reason for each field, 200 for a request that was stored.
     *
     * @return void
     */
    public function netdnsPost()
    {
        self::checkAuthAndCSRF();
        $title = _('DNS Names');
        if (!Authorization::can('network.dns')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change the server names.'),
                    'title' => $title
                ]
            );
        }
        $read = function ($name) {
            $value = filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW);
            return is_string($value) ? $value : '';
        };
        $action = $read('action');
        $name = strtolower($read('name'));
        $ns = new NetworkServices();
        $names = $ns->serverNames();
        $manager = new NetworkNameRequestManager();
        $audit = function ($type, $text, $outcome, $id = 0) use ($name) {
            Audit::record(
                [
                    'type' => $type,
                    'subjectType' => 'networkNameRequest',
                    'subjectID' => (int)$id,
                    'subjectLabel' => $name,
                    'permission' => 'network.dns',
                    'outcome' => $outcome,
                    'affectedCount' => 1,
                    'text' => Audit::fit($text, Audit::MAX_DETAIL),
                    'renderable' => 1
                ]
            );
        };
        // The Web CA's constraints come from the certificates the server
        // sends: the web user cannot read the CA directory. A server that
        // sends the leaf alone gives none, and apply-names.sh makes the check.
        $context = NetworkNames::context(
            $names,
            NetworkServices::servedCertificates(
                $names['hostname'],
                (new NetworkServices())->servedAddress()
            ),
            null !== $manager->active()
        );
        $errors = NetworkNames::validate($action, $name, $context);
        $id = 0;
        if ([] === $errors) {
            $id = $manager->submit($action, $name, (int)self::$FOGUser->get('id'));
            // Another administrator's request was stored first.
            if (0 === $id) {
                $errors['busy'] = 'busy';
            }
        }
        if ([] !== $errors) {
            // A refusal names the codes and the action, never anything else
            // the administrator typed. The name is the subject label.
            $audit(
                Audit::DNS_REFUSED,
                (in_array($action, NetworkNames::ACTIONS, true) ? $action : 'invalid')
                . ' refused: ' . implode(
                    ', ',
                    array_map(
                        function ($field, $code) {
                            return $field . '=' . $code;
                        },
                        array_keys($errors),
                        $errors
                    )
                ),
                Audit::DENIED
            );
            $list = [];
            foreach ($errors as $field => $code) {
                $list[$field] = $this->_netDnsError(
                    $code,
                    $name,
                    NetworkNames::permittedBases((array)($context['constraints'] ?? []))
                );
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'error' => implode(' ', $list),
                    'errors' => $list,
                    'title' => $title
                ]
            );
        }
        $audit(Audit::DNS_REQUESTED, $action . ' ' . $name, Audit::ALLOWED, $id);
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('Requested. The FOGNetworkServices service applies it '
                        . 'within %d seconds.'),
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                ),
                'title' => $title
            ]
        );
    }
    /**
     * The names added on this page and the recent requests, as JSON.
     *
     * The sub name starts with "get", so the dispatcher asks for
     * settings.view only. The card of the names takes network.dns, so that is
     * checked here. It changes nothing.
     *
     * @return void
     */
    public function getnetdnsnames()
    {
        self::checkAuthAndCSRF();
        if (Authorization::refuses('network.dns')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change the server names.'),
                    'title' => _('DNS Names')
                ]
            );
        }
        $rows = [];
        foreach ((new NetworkServices())->serverNames()['extra'] as $name) {
            // The prefix keeps the ID of a row apart from every other ID of
            // the page.
            $rows[] = ['id' => 'netdns-' . $name, 'name' => $name];
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            ['data' => $rows, 'requests' => $this->_dnsRequestsView()]
        );
    }
    /**
     * The translated text of a NetworkNames error code.
     *
     * @param string $code the code
     * @param string $name  the name that was asked for, for the CA message
     * @param array  $bases the DNS bases the Web CA permits, for the CA message
     *
     * @return string the text
     */
    private function _netDnsError($code, $name, array $bases = [])
    {
        switch ($code) {
            case 'unknown_action':
                return _('This action is not known.');
            case 'missing':
                return _('Enter a server name.');
            case 'too_long':
                return _('This name is longer than 253 characters.');
            case 'wildcard':
                return _('A wildcard name is not allowed. Add each name.');
            case 'ip_literal':
                return _('This is an address. The addresses come from the '
                    . 'interfaces of this server, so FOG does not add one here.');
            case 'bad_name':
                return _('This is not a valid server name. Use lowercase '
                    . 'letters, digits and hyphens, with a dot between the '
                    . 'parts. Each part has up to 63 characters.');
            case 'exists':
                return _('This name is already a name of this server.');
            case 'not_removable':
                return _('FOG removes only a name that was added on this page.');
            case 'external':
                return _('The web certificate is managed outside FOG, so FOG '
                    . 'does not issue it. Add the name to that certificate.');
            case 'busy':
                return _('Another change is not finished. Wait for it, then '
                    . 'try again.');
            case 'ca_forbids':
                // The name, why, what the CA permits, and that only the
                // installer can make a CA for another domain. No flag is
                // named: the flags do not fix a name outside the CA.
                // NetworkNames::caForbidsText() holds the same sentence in
                // English for the daemon's stored message. This copy exists
                // because gettext needs a literal msgid in _(), which that
                // helper cannot give. tests/network-names-page.test.php (section
                // C) pins that the two carry the same words.
                return sprintf(
                    _('The FOG Web CA does not permit %s, so the certificate '
                        . 'would not verify.'),
                    $name
                )
                . ([] === $bases
                    ? ''
                    : ' ' . sprintf(
                        _('The CA permits names under: %s. Use a name under one of them.'),
                        implode(', ', $bases)
                    ))
                . ' ' . _('A different domain needs a new Web CA, which only '
                    . 'the installer can create.');
        }
        return _('This value is not valid.');
    }
    /**
     * The DNS Names page, as a string.
     *
     * @return string the page body
     */
    private function _dnsView()
    {
        $this->title = _('DNS Names');
        $e = ['Initiator', 'e'];
        $ns = new NetworkServices();
        $names = $ns->serverNames();
        // What a client is served, not a file: see servedCertificate().
        $pem = NetworkServices::servedCertificate(
            $names['hostname'],
            $ns->servedAddress()
        );
        $cert = null === $pem ? null : NetworkServices::certificateNames($pem);

        $body = '<p class="form-text">' . $e(
            _(
                'The names come from the settings the installer last wrote '
                . 'and the names added on this page. The certificate names '
                . 'come from the certificate this server serves over HTTPS.'
            )
        ) . '</p>';
        if (!$names['present']) {
            $body .= '<div class="alert alert-info">' . \Initiator::e(
                _('Run the FOG installer once to show these names.')
            ) . '</div>';
        } else {
            $rows = '';
            if ('' !== $names['hostname']) {
                $rows .= $this->_dnsRow(
                    _('Server name'),
                    [$names['hostname']],
                    $cert
                );
            }
            // The installer's aliases, then the names this page added.
            $rows .= $this->_dnsRow(
                _('Aliases'),
                array_merge($names['aliases'], $names['extra']),
                $cert
            );
            $rows .= $this->_dnsRow(_('IPv4 addresses'), $names['ipv4'], $cert);
            if (count($names['ipv6'])) {
                $rows .= $this->_dnsRow(
                    _('IPv6 addresses'),
                    $names['ipv6'],
                    $cert
                );
            }
            $body .= '<div class="table-responsive">'
                . '<table class="table table-sm table-striped align-middle">'
                . '<tbody>' . $rows . '</tbody></table></div>';
        }
        $out = $this->_box(_('DNS Names'), $body);
        if ($names['present']) {
            $out .= $this->_dnsEditCards(
                $names,
                Authorization::can('network.dns')
            );
        }

        if (null === $cert) {
            $inner = '<p class="mb-0">' . \Initiator::e(
                _('The certificate names are not available: nothing answered HTTPS on this server.')
            ) . '</p>';
        } else {
            // No certificate is passed: these ARE the certificate's names, so
            // no row gets a badge.
            $rows = $this->_dnsRow(
                _('Common name'),
                '' === $cert['cn'] ? [] : [$cert['cn']],
                null
            )
                . $this->_dnsRow(_('DNS names'), $cert['dns'], null)
                . $this->_dnsRow(_('IPv4 addresses'), $cert['ipv4'], null);
            if (count($cert['ipv6'])) {
                $rows .= $this->_dnsRow(
                    _('IPv6 addresses'),
                    $cert['ipv6'],
                    null
                );
            }
            $inner = '<div class="table-responsive">'
                . '<table class="table table-sm table-striped align-middle">'
                . '<tbody>' . $rows . '</tbody></table></div>';
        }
        $out .= $this->_box(_('Certificate Names'), $inner);
        // The script replaces what is in here after each load of the table.
        return $out . '<div id="netdns-requests">' . $this->_dnsRequestsView()
            . '</div>';
    }
    /**
     * The open name request and the card "Recent name requests".
     *
     * Who asked for what, newest first. Shown to a viewer too: the names are
     * not secret, and "the certificate changes in a minute" is worth knowing
     * before a name is used.
     *
     * @return string the markup
     */
    private function _dnsRequestsView()
    {
        $e = ['Initiator', 'e'];
        $manager = new NetworkNameRequestManager();
        $out = '';
        $active = $manager->active();
        if (null !== $active) {
            $out .= '<div class="alert alert-info">' . $e(
                sprintf(
                    _('Request %d (%s %s) is %s. It was made %s.'),
                    $active['id'],
                    $this->_netDnsActionLabel($active['action']),
                    $active['name'],
                    $this->_netStateLabel($active['state']),
                    self::formatTime($active['requestedAt'], self::displayFormat('datetime'))
                )
            ) . '</div>';
        }
        $rows = '';
        foreach ($manager->history() as $r) {
            $rows .= '<tr>'
                . self::_orderedCell(
                    $e(self::formatTime($r['requestedAt'], self::displayFormat('datetime'))),
                    $r['requestedAt']
                )
                . '<td>' . $e('' !== $r['by'] ? $r['by'] : _('Unknown'))
                . '</td>'
                . '<td>' . $e($this->_netDnsActionLabel($r['action'])) . '</td>'
                . '<td><code>' . $e($r['name']) . '</code></td>'
                . '<td>' . $e($this->_netStateLabel($r['state'])) . '</td>'
                . '<td>' . $e($r['message']) . '</td>'
                . self::_orderedCell(
                    null === $r['doneAt']
                        ? '&mdash;'
                        : $e(self::formatTime($r['doneAt'], self::displayFormat('datetime'))),
                    (string)$r['doneAt']
                )
                . '</tr>';
        }
        $out .= $this->_box(
            _('Recent name requests'),
            self::listTable(
                'netdnsRequestsTable',
                [
                    _('Requested'),
                    _('By'),
                    _('Action'),
                    _('Name'),
                    _('State'),
                    _('Message'),
                    _('Done')
                ],
                $rows
            )
        );
        return $out;
    }
    /**
     * The translated name of a name request action.
     *
     * @param string $action the action
     *
     * @return string the name; an unknown action is returned as it is
     */
    private function _netDnsActionLabel($action)
    {
        switch ($action) {
            case 'add':
                return _('Add');
            case 'remove':
                return _('Remove');
        }
        return (string)$action;
    }
    /**
     * The card "Names Added Here": the table of the names this page added,
     * its buttons and the two dialogs. Nothing for a viewer without
     * network.dns, and a notice instead when FOG does not issue the leaf.
     *
     * fog.network.netdns.js draws the rows from getnetdnsnames().
     *
     * @param array $names   NetworkServices::serverNames()
     * @param bool  $canEdit whether the user holds network.dns
     *
     * @return string the markup
     */
    private function _dnsEditCards(array $names, $canEdit)
    {
        $e = ['Initiator', 'e'];
        if (!$canEdit) {
            return '';
        }
        if ($names['external']) {
            return $this->_box(
                _('Names Added Here'),
                '<div class="alert alert-warning mb-0">' . $e(
                    $this->_netDnsError('external', '')
                ) . '</div>'
            );
        }
        $this->headerData = [_('Server name')];
        $this->attributes = [[]];
        return $this->_box(
            _('Names Added Here'),
            '<p>' . $e(
                _('FOG removes only the names that were added on this '
                    . 'page. It never removes the server name, fogserver, '
                    . 'fog-server, a name the installer added, or an '
                    . 'address.')
            ) . '</p>'
            . $this->process(
                12,
                'netdnsNamesTable',
                self::makeButton(
                    'netdnsRemove',
                    _('Remove selected'),
                    'btn btn-danger float-start',
                    'type="button" disabled="disabled" data-hint="'
                    . $e(_('Select one name')) . '"'
                )
                . self::makeButton(
                    'netdnsAdd',
                    _('Add server name'),
                    'btn btn-primary float-end',
                    'type="button"'
                ),
                'display table table-bordered table-striped',
                false
            ),
            ['footer' => $this->_dnsNameModals()]
        );
    }
    /**
     * The two dialogs of the card "Names Added Here": add and remove. Each
     * has a box for a reason that belongs to no field.
     *
     * @return string the markup
     */
    private function _dnsNameModals()
    {
        $e = ['Initiator', 'e'];
        $cancel = function ($id) {
            return self::makeButton(
                $id,
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            );
        };
        return self::makeModal(
            'netdnsAddModal',
            _('Add server name'),
            '<form id="netdns-add-form" autocomplete="off">'
            . '<div class="alert alert-danger d-none" id="netdns-add-error">'
            . '</div><input type="hidden" name="action" value="add"/>'
            . '<label class="form-label" for="netdns-name">'
            . $e(_('Server name')) . '</label>'
            . '<input type="text" class="form-control" name="name"'
            . ' id="netdns-name" maxlength="' . NetworkNames::MAX_LENGTH
            . '" autocomplete="off" spellcheck="false"/>'
            . '<div class="invalid-feedback" data-field="name"></div>'
            . '<div class="form-text">' . $e(
                _('A name for this server, such as fog.example.com. Your DNS '
                    . 'maps it to the addresses of this server. FOG adds it '
                    . 'to the web certificate and the web server. It changes '
                    . 'no address.')
            ) . '</div></form>',
            // The submit button of the form, so Enter in the field adds too.
            $cancel('netdnsAddCancel') . self::makeButton(
                'netdnsAddSend',
                _('Add'),
                'btn btn-primary float-end',
                'type="submit" form="netdns-add-form"'
            ),
            '',
            'default'
        ) . self::makeModal(
            'netdnsRemoveModal',
            _('Remove server name'),
            '<div class="alert alert-danger d-none" id="netdns-remove-error">'
            . '</div><p><code class="text-break" id="netdns-remove-name">'
            . '</code></p><p class="mb-0">' . $e(
                _('FOG issues the web certificate again without this name.')
            ) . '</p>',
            $cancel('netdnsRemoveCancel') . self::makeButton(
                'netdnsRemoveConfirm',
                _('Remove'),
                'btn btn-danger float-end',
                'type="button"'
            ),
            '',
            'danger'
        );
    }
    /**
     * One row of the DNS Names table: a label, and each value with a badge
     * when the certificate does not carry it.
     *
     * @param string     $label the row label
     * @param array      $items the names or addresses
     * @param array|null $cert  certificateNames() output, null when unknown
     *
     * @return string the row, with an escaped value
     */
    private function _dnsRow($label, array $items, $cert)
    {
        $lines = [];
        foreach ($items as $item) {
            $line = '<code>' . \Initiator::e($item) . '</code>';
            // Mark only when the certificate is known: with no answer over
            // HTTPS, nothing is known about any name.
            if (null !== $cert) {
                if (!NetworkServices::certificateCovers($cert, $item)) {
                    $line .= ' <span class="badge text-bg-warning">'
                        . \Initiator::e(_('not in the certificate'))
                        . '</span>';
                }
            }
            $lines[] = $line;
        }
        return '<tr><th scope="row">' . \Initiator::e($label) . '</th><td>'
            . (count($lines) ? implode('<br>', $lines) : '&mdash;')
            . '</td></tr>';
    }
    /**
     * The DHCP Leases page: the leases FOGNetworkServices read from this
     * FOG server's DHCP service, each matched to a FOG host by MAC.
     *
     * The web user often cannot read the lease files (Kea keeps its
     * directory at 0750, and SELinux blocks httpd_t from the dhcpd and
     * dnsmasq state files), so this page reads the networkLeases table that
     * the root daemon fills. The grid is fed by getnetleases().
     *
     * No permission override: sub=netleases resolves to network -> settings,
     * and a GET to settings.view (Authorization::_subToAction()). So does
     * sub=getnetleases, by its 'get' prefix. Read-only: it changes nothing.
     *
     * The page carries only the reservation form modal, for the Reserve
     * button on each lease row. The Reservations card is its own page,
     * netreservations().
     *
     * @return void
     */
    public function netleases()
    {
        $this->title = _('DHCP Leases');
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        // Written by the daemon on every successful pass, so it is set even
        // when a pass read no leases. Empty until the first pass.
        $seen = trim((string)self::getSetting('FOGNETSERVICESLASTREAD'));
        // The grid below shows the imported leases, so the count does too.
        $total = (new NetworkLeaseManager())->total(true);
        $capped = $total > NetworkLeaseManager::MAX_LISTED
            ? '<p>' . \Initiator::e(
                sprintf(
                    _('Showing the first %s of %s leases.'),
                    number_format(NetworkLeaseManager::MAX_LISTED),
                    number_format($total)
                )
            ) . '</p>'
            : '';
        // How full the IPv4 DHCP range is, when FOG hands out a range.
        $pool = '';
        $usage = NetworkServices::poolUsage(
            (new NetworkServices())->config(),
            (new NetworkLeaseManager())->activeAddresses('v4')
        );
        if ([] !== $usage) {
            $pct = (int)$usage['percent'];
            $bar = $pct >= 90 ? 'danger' : ($pct >= 75 ? 'warning' : 'success');
            $pool = '<div id="poolUsage"><p>' . \Initiator::e(
                sprintf(
                    _('IPv4 pool %1$s to %2$s: %3$s of %4$s addresses leased '
                        . '(%5$d%%).'),
                    $usage['start'],
                    $usage['end'],
                    number_format($usage['used']),
                    number_format($usage['size']),
                    $pct
                )
            ) . '</p>'
                . '<div class="progress mb-3" role="progressbar" aria-label="'
                . \Initiator::e(_('IPv4 pool usage')) . '" aria-valuenow="'
                . $pct . '" aria-valuemin="0" aria-valuemax="100">'
                . '<div class="progress-bar bg-' . $bar . '" style="width: '
                . $pct . '%"></div></div></div>';
        }

        $this->headerData = [
            _('Server'),
            _('Family'),
            _('Address'),
            _('MAC or DUID'),
            _('Client hostname'),
            _('Expires'),
            _('FOG host')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];
        // The actions on one selected lease, below the rows (rule R2): the
        // reservation form and the host create page each take one lease, so
        // the grid selects one row. Reserve selected is the primary and sits
        // rightmost. Each button is there only for a user who may do it, and
        // the script keeps it off until a lease it applies to is selected.
        list($canEdit) = $this->_reservationsAccess();
        $buttons = '';
        if ($canEdit) {
            $buttons .= self::makeButton(
                'leaseReserve',
                _('Reserve selected'),
                'btn btn-primary float-end',
                ' type="button" disabled="disabled"'
            );
        }
        if (Authorization::can('host.create')) {
            $buttons .= self::makeButton(
                'leaseCreateHost',
                _('Create host from selected'),
                'btn btn-secondary float-end',
                ' type="button" disabled="disabled"'
            );
        }
        // The toggle and the labels the script prints.
        $tools = '<div id="leaseTools" data-imported-label="' . \Initiator::e(_('imported'))
            . '" class="form-check mb-3">'
            . '<input type="checkbox" class="form-check-input" '
            . 'id="leaseNoHost"> <label class="form-check-label" '
            . 'for="leaseNoHost">'
            . \Initiator::e(_('Only leases with no FOG host'))
            . '</label></div>';

        echo $this->_box(
            _('DHCP Leases'),
            '<p>'
            . \Initiator::e(
                sprintf(
                    _('Leases are read every %d seconds by the '
                        . 'FOGNetworkServices service.'),
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                )
            )
            . ' ' . \Initiator::e(
                sprintf(
                    _('Last read: %s'),
                    '' === $seen
                        ? _('never')
                        : self::formatTime($seen, self::displayFormat('datetime'))
                )
            )
            . '</p>'
            . $pool
            . $capped
            . $tools
            . $this->process(
                12,
                'dataTable',
                $buttons,
                'display table table-bordered table-striped'
            )
            . '<p><a href="' . \Initiator::e(
                '?node=network&sub=netreservations'
            ) . '">' . \Initiator::e(
                _('Manage the reservations on the Reservations page.')
            ) . '</a></p>'
        );
        // Not the Reservations card: only the form modal, so the Reserve
        // button below the leases can open it here. The reservation script
        // (fog.network.netreservations.js) is loaded on this page for it.
        $modals = $this->_reservationModals($canEdit);
        echo $this->_reservationsWrap($canEdit, $modals['form']);
    }
    /**
     * Why a reservation cannot be saved on this server.
     *
     * @param array $config the installer's network settings
     *
     * @return string the translated reason, '' when it can be
     */
    private function _reservationsDisabled(array $config)
    {
        $reason = $this->_netSettingsDisabled($config);
        if ('' !== $reason) {
            return $reason;
        }
        foreach (NetworkReservations::unavailable($config) as $code) {
            return $this->_netReservationError($code);
        }
        return '';
    }
    /**
     * The translated text of a NetworkReservations error code.
     *
     * @param string $code   the code
     * @param array  $detail what the message names: address; subnet
     *                       (outside_subnet); scope, start, end
     *                       (in_pool_isc_scope)
     *
     * @return string the text
     */
    private function _netReservationError($code, array $detail = [])
    {
        switch ($code) {
            case 'proxy_mode':
                return _('FOG DHCP runs as a proxy here and hands out no '
                    . 'addresses, so nothing can be reserved.');
            case 'v6_engine':
                return _('The DHCP engine of this server has no IPv6 '
                    . 'reservations.');
            case 'v6_no_pool':
                return _('IPv6 reservations need a DHCPv6 range in the '
                    . 'Network Settings.');
            case 'outside_subnet':
                // The values go through sprintf and stay plain text: the
                // form shows the message with jQuery text(), which escapes.
                return sprintf(
                    _('%1$s is outside the FOG subnet %2$s and outside every '
                        . 'enabled DHCP scope. Use an address in one of them.'),
                    (string)($detail['address'] ?? ''),
                    (string)($detail['subnet'] ?? '')
                );
            case 'in_pool_isc_scope':
                return sprintf(
                    _('%1$s is inside the range %2$s - %3$s of the scope %4$s. '
                        . 'ISC DHCP needs a reserved address outside the '
                        . 'range.'),
                    (string)($detail['address'] ?? ''),
                    (string)($detail['start'] ?? ''),
                    (string)($detail['end'] ?? ''),
                    (string)($detail['scope'] ?? '')
                );
            case 'network_address':
                return _('This is the network address of the subnet.');
            case 'broadcast_address':
                return _('This is the broadcast address of the subnet.');
            case 'server_address':
                return _('This is the address of the FOG server.');
            case 'router_address':
                return _('This is the address of the router.');
            case 'in_pool_isc':
                return _('This address is inside the DHCP range, which ISC '
                    . 'DHCP does not allow for a reservation.');
            case 'dup_client':
                return _('This client already has a reservation.');
            case 'dup_address':
                return _('This address is already reserved.');
        }
        return $this->_netSettingsError($code);
    }
    /**
     * The label of a reservation field.
     *
     * @param string $key the field
     *
     * @return string the label
     */
    private function _netReservationLabel($key)
    {
        switch ($key) {
            case 'family':
                return _('Family');
            case 'client':
                return _('MAC or DUID');
            case 'address':
                return _('Address');
            case 'hostname':
                return _('Hostname');
        }
        return (string)$key;
    }
    /**
     * Whether the reservation buttons exist, and why a reservation cannot be
     * saved when they do not.
     *
     * @return array [bool $canEdit, string $reason]
     */
    private function _reservationsAccess()
    {
        $reason = $this->_reservationsDisabled(
            (new NetworkServices())->config()
        );
        return [Authorization::can('settings.edit') && '' === $reason, $reason];
    }
    /**
     * The Network cell of a reservation row: Primary, or the name of the
     * scope whose subnet holds the address (#2313). IPv6 has no scope.
     *
     * @param array $r       the reservation row
     * @param array $scopes  the scopes, enabled or not
     * @param array $subnets the primary subnets, NetworkSettings::subnets()
     *
     * @return string the plain cell text: Primary for an address in the
     *                primary subnet, the scope's name for one in a scope
     *                (a disabled one too), None for one in neither (a scope
     *                that was deleted), '' for an IPv6 address
     */
    private function _reservationNetwork(array $r, array $scopes, array $subnets)
    {
        $of = NetworkReservations::networkOf(
            (string)$r['family'],
            (string)$r['address'],
            $scopes,
            $subnets
        );
        switch ($of['kind']) {
            case 'scope':
                return (string)$of['name'];
            case 'primary':
                return _('Primary');
            case 'none':
                return _('None');
        }
        return '';
    }
    /**
     * The value that sorts a cell with an address: by number for an IP
     * address, by text for a name.
     *
     * @param string $text an address, a host name, or '' for a dash
     *
     * @return string 4 or 6 and the address in hex, else the lowercase text
     */
    private static function _addressSortKey($text)
    {
        $text = (string)$text;
        if (false === filter_var($text, FILTER_VALIDATE_IP)) {
            return strtolower($text);
        }
        return (false === strpos($text, ':') ? '4' : '6')
            . bin2hex((string)inet_pton($text));
    }
    /**
     * The buttons on the left below one of the three tables: they act on the
     * ticked rows. The script of the page turns each one on and off.
     *
     * @param string $prefix  the start of each button ID: scope, reservation
     *                        or dnsRecord
     * @param bool   $toggles whether a row can be enabled and disabled here
     *
     * @return string
     */
    private static function _selectedRowButtons($prefix, $toggles = true)
    {
        // Off until a row that the action applies to is ticked.
        $off = function ($hint) {
            return 'disabled="disabled" data-hint="' . \Initiator::e($hint) . '"';
        };
        $buttons = self::makeButton(
            $prefix . 'Delete',
            _('Delete selected'),
            'btn btn-danger float-start',
            'type="button" disabled="disabled"'
        ) . self::makeButton(
            $prefix . 'Edit',
            _('Edit selected'),
            'btn btn-secondary float-start',
            'type="button" ' . $off(_('Select one row'))
        );
        if (!$toggles) {
            return $buttons;
        }
        return $buttons . self::makeActionGroup(
            [
                [
                    'id' => $prefix . 'Enable',
                    'text' => _('Enable selected'),
                    'props' => $off(_('Select one or more disabled rows'))
                ],
                [
                    'id' => $prefix . 'Disable',
                    'text' => _('Disable selected'),
                    'props' => $off(_('Select one or more enabled rows'))
                ]
            ],
            'left'
        );
    }
    /**
     * The list in a Delete dialog: the script writes the names of the ticked
     * rows in it, and the reason beside a row that was refused.
     *
     * @param string $prefix the start of the list's ID, as in
     *                       _selectedRowButtons()
     *
     * @return string
     */
    private static function _deleteList($prefix)
    {
        return '<ul class="text-break mb-0" id="' . $prefix
            . 'DeleteList" aria-live="polite"></ul>';
    }
    /**
     * The rows of the Reservations table.
     *
     * The text columns are plain: fog.network.netreservations.js escapes
     * them. host is escaped HTML. A row says nothing about a hidden host but
     * that there is one.
     *
     * @return array
     */
    private function _reservationRows()
    {
        $e = ['Initiator', 'e'];
        $families = ['v4' => _('IPv4'), 'v6' => _('IPv6')];

        $rows = [];
        // The scope of a row is the one whose subnet holds its address.
        $scopes = (new NetworkScopeManager())->all();
        $ns = new NetworkServices();
        $subnets = NetworkSettings::subnets($ns->config(), $ns->interfaces());
        foreach ((new NetworkReservationManager())->listing() as $r) {
            $host = '&mdash;';
            if ($r['hostID'] > 0) {
                $host = '<a href="' . $e(
                    '../management/index.php?node=host&sub=edit&id='
                    . (int)$r['hostID']
                ) . '">' . $e($r['hostName']) . '</a>';
            } elseif ($r['hostHidden']) {
                $host = $e(_('Not in your sites'));
            }
            $rows[] = [
                'id' => (int)$r['id'],
                'enabled' => (bool)$r['enabled'],
                // The dialogs name the row by its address.
                'name' => (string)$r['address'],
                'family' => $families[$r['family']] ?? $r['family'],
                'client' => (string)$r['client'],
                'address' => (string)$r['address'],
                'addressSort' => self::_addressSortKey($r['address']),
                'network' => $this->_reservationNetwork($r, $scopes, $subnets),
                'hostname' => (string)$r['hostname'],
                'host' => $host,
                'enabledText' => $r['enabled'] ? _('Yes') : _('No'),
                // A disabled row is not written, so it has no state to show.
                'state' => $r['enabled']
                    ? $this->_netStateLabel($r['state'])
                    : '',
                'message' => (string)$r['message'],
                // What openForm() of the script fills the form with.
                'edit' => [
                    'id' => (string)(int)$r['id'],
                    'family' => (string)$r['family'],
                    'client' => (string)$r['client'],
                    'address' => (string)$r['address'],
                    'hostname' => (string)$r['hostname']
                ]
            ];
        }
        return $rows;
    }
    /**
     * The rows of the Reservations table, as DataTables JSON.
     *
     * The sub name starts with "get", so its permission is settings.view, as
     * the page's. It changes nothing.
     *
     * @return void
     */
    public function getnetreservations()
    {
        self::checkAuthAndCSRF();
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            ['data' => $this->_reservationRows()]
        );
    }
    /**
     * The Reservations table and the buttons below it. The script loads the
     * rows from getnetreservations().
     *
     * @param bool $canEdit  whether the reservation buttons exist
     * @param bool $canGroup whether Reserve a group exists: settings.edit
     *                       and group.view
     *
     * @return string
     */
    private function _reservationsTable($canEdit, $canGroup)
    {
        $this->headerData = [
            _('Family'),
            _('MAC or DUID'),
            _('Address'),
            _('Network'),
            _('Hostname'),
            _('FOG host'),
            _('Enabled'),
            _('State'),
            _('Message')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $buttons = '';
        if ($canEdit) {
            $buttons = self::_selectedRowButtons('reservation')
                . self::makeButton(
                    'reservationAdd',
                    _('Add reservation'),
                    'btn btn-primary float-end',
                    'type="button"'
                );
            // Needs group.view as well: the preview reads a group's hosts.
            // The float-end siblings land right to left in the order
            // emitted: this one is left of Add.
            if ($canGroup) {
                $buttons .= self::makeButton(
                    'reservationGroup',
                    _('Reserve a group'),
                    'btn btn-secondary float-end',
                    'type="button"'
                );
            }
        }
        return $this->process(
            12,
            'reservationsTable',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
    }
    /**
     * The Reservations card of the Reservations page, with its form.
     *
     * fog.network.netreservations.js draws the rows. Reading follows the
     * page (settings.view). The buttons exist only for a user who holds
     * settings.edit on a server where a reservation can be saved, and
     * netreservationsPost() checks both again.
     *
     * @return string
     */
    private function _reservationsView()
    {
        $e = ['Initiator', 'e'];
        list($canEdit, $reason) = $this->_reservationsAccess();
        $canGroup = $canEdit && Authorization::can('group.view');
        $body = '';
        if ('' !== $reason) {
            $body .= '<div class="alert alert-warning">' . $e($reason)
                . '</div>';
        }
        $body .= '<p>' . $e(
            _('A reservation keeps one address for one client. '
                . 'FOGNetworkServices checks each one again, writes the '
                . 'DHCP configuration, and shows the state here.')
        ) . '</p>'
            . $this->_reservationsTable($canEdit, $canGroup);

        $modals = $this->_reservationModals($canEdit, $canGroup);
        return $this->_reservationsWrap(
            $canEdit,
            $this->_box(
                _('Reservations'),
                $body,
                [
                    'footer' => $modals['form'] . $modals['delete']
                        . $modals['group']
                ]
            )
        );
    }
    /**
     * The three reservation modals: the add and edit form, the delete
     * confirmation, and Reserve a group. The first two are empty strings when
     * the user cannot edit; the group modal is empty unless $canGroup.
     *
     * @param bool $canEdit  whether the reservation buttons exist
     * @param bool $canGroup whether Reserve a group exists: settings.edit
     *                       and group.view
     *
     * @return array with the keys 'form', 'delete' and 'group', each markup
     */
    private function _reservationModals($canEdit, $canGroup = false)
    {
        $e = ['Initiator', 'e'];
        $modals = ['form' => '', 'delete' => '', 'group' => ''];
        if ($canGroup) {
            // The groups the user's Site scope reaches, read only here,
            // after both permissions are known.
            $options = '<option value="">' . $e(_('Choose a group')) . '</option>';
            foreach (
                (array)Route::getIds('group', [], ['id', 'name']) as $group
            ) {
                $options .= '<option value="' . (int)$group['id'] . '">'
                    . $e($group['name']) . '</option>';
            }
            $modals['group'] = self::makeModal(
                'reservationGroupModal',
                _('Reserve a group'),
                '<p>' . $e(
                    _('Reserve the current lease address of every host in a '
                        . 'group. A row that is already reserved or that '
                        . 'cannot be reserved is not added.')
                ) . '</p>'
                . '<div class="mb-3"><label class="form-label"'
                . ' for="reservation-group">' . $e(_('Group')) . '</label>'
                . '<select class="form-select" id="reservation-group">'
                . $options . '</select></div>'
                . '<div class="table-responsive">'
                . '<table class="table table-sm table-striped align-middle'
                . ' d-none" id="reservationGroupTable"><thead><tr>'
                . '<th>' . $e(_('FOG host')) . '</th>'
                . '<th>' . $e(_('MAC or DUID')) . '</th>'
                . '<th>' . $e(_('Lease address')) . '</th>'
                . '<th>' . $e(_('Proposed address')) . '</th>'
                . '<th>' . $e(_('Hostname')) . '</th>'
                . '<th>' . $e(_('Result')) . '</th>'
                . '<th>' . $e(_('Message')) . '</th>'
                . '</tr></thead><tbody></tbody></table></div>'
                . '<p class="d-none" id="reservationGroupEmpty">' . $e(
                    _('This group has no hosts you can see.')
                ) . '</p>',
                self::makeButton(
                    'reservationGroupCancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'reservationGroupAdd',
                    _('Reserve'),
                    'btn btn-primary float-end',
                    'type="button" disabled="disabled"'
                ),
                '',
                'default'
            );
            // The labels of the verdicts, for fog.network.netreservations.js.
            $modals['group'] .= '<div id="reservationGroupLabels" class="d-none"'
                . ' data-add="' . $e(_('Will add')) . '"'
                . ' data-reserved="' . $e(_('Already reserved')) . '"'
                . ' data-conflict="' . $e(_('Conflict')) . '"'
                . ' data-nolease="' . $e(_('No lease')) . '"'
                . ' data-reserve="' . $e(_('Reserve')) . '"'
                // One msgid for the button with a count; JS puts the number
                // where %d is.
                . ' data-reserve-n="' . $e(_('Reserve %d')) . '"></div>';
        }
        if ($canEdit) {
            $field = function ($name, $control, $help = '') use ($e) {
                return '<div class="mb-3"><label class="form-label" for="'
                    . $e('reservation-' . $name) . '">'
                    . $e($this->_netReservationLabel($name)) . '</label>'
                    . $control
                    . '<div class="invalid-feedback" data-field="'
                    . $e($name) . '"></div>'
                    . ('' !== $help
                        ? '<div class="form-text">' . $e($help) . '</div>'
                        : '')
                    . '</div>';
            };
            $form = '<form id="reservation-form" autocomplete="off">'
                . '<input type="hidden" name="action" id="reservation-action"'
                . ' value="add"/>'
                . '<input type="hidden" name="id" id="reservation-id"'
                . ' value="0"/>'
                . $field(
                    'family',
                    '<select class="form-select" name="family"'
                    . ' id="reservation-family">'
                    . '<option value="v4">' . $e(_('IPv4')) . '</option>'
                    . '<option value="v6">' . $e(_('IPv6')) . '</option>'
                    . '</select>'
                )
                . $field(
                    'client',
                    '<input type="text" class="form-control" name="client"'
                    . ' id="reservation-client" maxlength="400"'
                    . ' spellcheck="false"/>',
                    _('A MAC address for IPv4, a DUID for IPv6, as hex '
                        . 'bytes joined by ":" or "-".')
                )
                . $field(
                    'address',
                    '<input type="text" class="form-control" name="address"'
                    . ' id="reservation-address" maxlength="45"'
                    . ' spellcheck="false"/>'
                    // Shown by fog.network.netreservations.js when Reserve
                    // prefills an address other than the lease's own.
                    . '<div class="form-text d-none"'
                    . ' id="reservation-address-note">' . $e(
                        _('The lease address is inside the DHCP range, which '
                            . 'ISC DHCP does not allow for a reservation. This is '
                            . 'the free address nearest the range. FOG cannot see '
                            . 'machines with a static address, so check that '
                            . 'nothing uses it. The client moves to it when it '
                            . 'renews its lease.')
                    ) . '</div>'
                )
                . $field(
                    'hostname',
                    '<input type="text" class="form-control" name="hostname"'
                    . ' id="reservation-hostname" maxlength="63"'
                    . ' spellcheck="false"/>',
                    _('Optional. Lowercase letters, digits and "-", starting with a letter.')
                )
                . '</form>';
            $modals['form'] = self::makeModal(
                'reservationModal',
                _('Reservation'),
                $form,
                self::makeButton(
                    'reservationCancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'reservationSave',
                    _('Save'),
                    'btn btn-primary float-end',
                    'type="button"'
                ),
                '',
                'default'
            );
            $modals['delete'] = self::makeModal(
                'reservationDeleteModal',
                _('Delete reservation'),
                '<p>' . $e(
                    _('The address is no longer kept for this client.')
                ) . '</p>' . self::_deleteList('reservation'),
                self::makeButton(
                    'reservationDeleteCancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'reservationDeleteConfirm',
                    _('Delete'),
                    'btn btn-danger float-end',
                    'type="button"'
                ),
                '',
                'danger'
            );
        }
        return $modals;
    }
    /**
     * The #reservations wrapper that fog.network.netleases.js and
     * fog.network.netreservations.js read their data attributes from.
     *
     * @param bool   $canEdit whether the reservation buttons exist
     * @param string $inner   the markup inside the wrapper
     *
     * @return string
     */
    private function _reservationsWrap($canEdit, $inner)
    {
        return '<div id="reservations" data-can-edit="' . ($canEdit ? 1 : 0)
            . '" data-no-answer="'
            . \Initiator::e(_('The server gave no answer.')) . '">'
            . $inner . '</div>';
    }
    /**
     * The Reservations page: the card with its table, the Add button and
     * both modals. A POST goes to netreservationsPost().
     *
     * @return void
     */
    public function netreservations()
    {
        $this->title = _('Reservations');
        echo $this->_reservationsView();
    }
    /**
     * Adds, changes, enables, disables or deletes one reservation.
     *
     * sub=netreservations on a POST resolves to settings.edit by the default
     * rule (Authorization::resolvePagePermission()); Authorization is
     * unchanged, and the permission is checked again here. The form is read as
     * it was sent: the validator refuses an edge space instead of repairing
     * it. The row is validated against the settings of now and the other rows,
     * and stored; FOGNetworkServices checks it again and writes the file.
     *
     * @return void
     */
    public function netreservationsPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('DHCP Reservation');

        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change '
                        . 'reservations.'),
                    'title' => $title
                ]
            );
        }
        $ns = new NetworkServices();
        $config = $ns->config();
        $reason = $this->_reservationsDisabled($config);
        if ('' !== $reason) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                ['error' => $reason, 'title' => $title]
            );
        }
        $read = function ($name) {
            $value = filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW);
            return is_string($value) ? $value : '';
        };
        $action = $read('action');
        $id = (int)$read('id');
        $manager = new NetworkReservationManager();
        $userId = (int)self::$FOGUser->get('id');
        $audit = function ($type, $subject, $text) {
            Audit::record(
                NetworkAuditRows::setting($type, $subject, 'dhcp reservation', $text)
            );
        };

        // Reserve a group (#2267 slice 4): the two actions that read groups.
        if (in_array($action, ['grouppreview', 'groupadd'], true)) {
            $this->_reservationGroup(
                $action,
                $ns,
                $config,
                $manager,
                $userId,
                $audit,
                $title
            );
        }
        // The stored host is judged before any write (#3414). A reservation of
        // a host of another site answers as one that does not exist.
        $row = null;
        if (in_array($action, ['delete', 'toggle', 'edit'], true)) {
            $row = $manager->find($id);
            $hidden = false;
            if (null !== $row && $row['hostID'] > 0) {
                $hidden = !Authorization::objectInScope('host', $row['hostID']);
            } elseif (null !== $row) {
                // The row can hold no host id while a host has its MAC.
                $hosts = (new NetworkLeaseManager())->hostsByMAC([$row['client']]);
                $hidden = !($hosts[$row['client']]['visible'] ?? true);
            }
            if (null === $row || $hidden) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    [
                        'error' => _('This reservation does not exist.'),
                        'title' => $title
                    ]
                );
            }
        }
        if (in_array($action, ['delete', 'toggle'], true)) {
            $what = $row['family'] . ' ' . $row['client'] . ' '
                . $row['address'];
            if ('delete' === $action) {
                $manager->remove($id);
                $audit('netreservation.deleted', $id, $what);
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_SUCCESS,
                    ['msg' => _('The reservation was deleted.'), 'title' => $title]
                );
            }
            $enable = '1' === $read('enabled');
            $manager->setEnabled($id, $enable);
            $audit(
                $enable ? 'netreservation.enabled' : 'netreservation.disabled',
                $id,
                $what
            );
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'msg' => $enable
                        ? _('The reservation was enabled.')
                        : _('The reservation was disabled.'),
                    'title' => $title
                ]
            );
        }
        if (!in_array($action, ['add', 'edit'], true)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['error' => _('This action is not known.'), 'title' => $title]
            );
        }

        // The row being changed is not "another row" to itself.
        $others = [];
        foreach ($manager->all() as $other) {
            if ('edit' !== $action || $other['id'] !== $id) {
                $others[] = $other;
            }
        }
        $result = NetworkReservations::validate(
            [
                'family' => $read('family'),
                'client' => $read('client'),
                'address' => $read('address'),
                'hostname' => $read('hostname')
            ],
            $config,
            $others,
            $ns->interfaces(),
            (new NetworkScopeManager())->enabled()
        );
        $errors = $result['errors'];
        $values = $result['values'];
        if ([] === $errors) {
            // The FOG host the MAC belongs to, when the user may see it.
            $hostID = 0;
            if ('v4' === $values['family']) {
                $hosts = (new NetworkLeaseManager())->hostsByMAC(
                    [$values['client']]
                );
                $host = $hosts[$values['client']] ?? null;
                if (null !== $host && !$host['visible']) {
                    // The MAC of a host of another site. Nothing is written.
                    $this->_jsonExit(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        [
                            'error' => _('You cannot reserve an address for this MAC.'),
                            'title' => $title
                        ]
                    );
                }
                $hostID = (int)($host['id'] ?? 0);
            }
            try {
                if ('add' === $action) {
                    $id = $manager->add($values, $hostID, $userId);
                } else {
                    $manager->edit($id, $values, $hostID);
                }
            } catch (\Throwable $ex) {
                // Two saves at once: the unique key refuses the second, and
                // nothing is overwritten.
                $field = NetworkReservationManager::duplicateField($ex);
                if ('' === $field) {
                    throw $ex;
                }
                $errors[$field] = 'client' === $field
                    ? 'dup_client'
                    : 'dup_address';
            }
        }
        if ([] !== $errors) {
            // One message for the toast, and one whole sentence for each
            // field, which the form shows under the field.
            $list = [];
            // The address and what the address messages name (#2313).
            $detail = ($result['detail'] ?? []) + ['address' => $read('address')];
            foreach ($errors as $field => $code) {
                $list[$field] = $this->_netReservationError(
                    $code,
                    'address' === $field ? $detail : []
                );
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'error' => _('Nothing was saved. Fix the values marked below.'),
                    'errors' => $list,
                    'title' => $title
                ]
            );
        }
        $audit(
            'add' === $action
                ? 'netreservation.added'
                : 'netreservation.changed',
            $id,
            $values['family'] . ' ' . $values['client'] . ' '
            . $values['address']
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('Saved. The FOGNetworkServices service applies it within '
                        . '%d seconds.'),
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                ),
                'title' => $title
            ]
        );
    }
    /**
     * Reserve a group: the preview and the commit of netreservationsPost().
     *
     * The first thing it does is load the plan, and the loader checks both
     * permissions before it reads anything. The preview writes nothing. The
     * commit adds only the MACs the user saw as "will add". Ends the request.
     *
     * @param string                    $action  grouppreview or groupadd
     * @param NetworkServices           $ns      the network services
     * @param array                     $config  the installer's settings
     * @param NetworkReservationManager $manager the reservation manager
     * @param int                       $userId  the acting user
     * @param callable                  $audit   writes one audit row
     * @param string                    $title   the toast title
     *
     * @return void
     */
    private function _reservationGroup(
        $action,
        NetworkServices $ns,
        array $config,
        NetworkReservationManager $manager,
        $userId,
        callable $audit,
        $title
    ) {
        $loaded = $this->_reservationGroupLoad($ns, $config, $manager, $title);
        $plan = $loaded['plan'];

        if ('grouppreview' === $action) {
            $rows = [];
            foreach ($plan as $row) {
                $messages = [];
                $detail = $row['detail'] + ['address' => $row['address']];
                foreach ($row['errors'] as $field => $code) {
                    $messages[] = $this->_netReservationError(
                        $code,
                        'address' === $field ? $detail : []
                    );
                }
                $rows[] = [
                    'host' => $row['hostName'],
                    'mac' => $row['mac'],
                    'lease' => $row['lease'],
                    'address' => $row['address'],
                    'hostname' => $row['hostname'],
                    'verdict' => $row['verdict'],
                    'message' => implode(' ', $messages)
                ];
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'rows' => $rows,
                    'title' => $title
                ]
            );
        }

        // The rows the user saw as "will add", and only those: MAC => the
        // address the preview showed for it.
        $posted = self::requestParam('picks', []);
        $want = [];
        foreach (is_array($posted) ? $posted : [] as $mac => $address) {
            if (is_string($address)) {
                $want[NetworkReservations::canonicalMac((string)$mac)
                    ?? strtolower((string)$mac)] = strtolower($address);
            }
        }
        list($added, $skipped) = $this->_reservationGroupCommit(
            $plan,
            $want,
            $config,
            $loaded['interfaces'],
            $loaded['scopes'],
            $manager,
            $userId,
            $audit
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('Added %1$d, skipped %2$d. The FOGNetworkServices '
                        . 'service applies them within %3$d seconds.'),
                    $added,
                    $skipped,
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                ),
                'added' => $added,
                'skipped' => $skipped,
                'title' => $title
            ]
        );
    }
    /**
     * The plan of Reserve a group, for the preview and the commit.
     *
     * Both need settings.edit and group.view. The two checks come first, so
     * no group, host, MAC or lease is read for a user who lacks one. The
     * group is looked up through the user's Site scope, as the Groups list
     * does, and so are its hosts. A pending MAC is not a host's MAC yet and
     * is left out. The rows come from NetworkReservations::groupPlan().
     *
     * @param NetworkServices           $ns      the network services
     * @param array                     $config  the installer's settings
     * @param NetworkReservationManager $manager the reservation manager
     * @param string                    $title   the toast title
     *
     * @return array plan (the groupPlan() rows), interfaces, scopes; a
     *               refused or unknown request ends here
     */
    private function _reservationGroupLoad(
        NetworkServices $ns,
        array $config,
        NetworkReservationManager $manager,
        $title
    ) {
        if (Authorization::refuses('settings.edit')
            || Authorization::refuses('group.view')
        ) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You need permission to change reservations '
                        . 'and to view groups.'),
                    'title' => $title
                ]
            );
        }
        $raw = self::requestParam('group', '');
        $groupID = is_string($raw) && ctype_digit($raw) ? (int)$raw : 0;
        $found = $groupID > 0
            ? (array)Route::getIds('group', ['id' => $groupID], ['id', 'name'])
            : [];
        if ([] === $found) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                [
                    'error' => _('This group does not exist.'),
                    'title' => $title
                ]
            );
        }
        // The members the user's sites reach, with every MAC of each.
        $hostIDs = GroupManagement::overviewVisibleIds(
            array_map(
                'intval',
                (array)Route::getIds(
                    'groupassociation',
                    ['groupID' => $groupID],
                    'hostID'
                )
            ),
            Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
        );
        $hosts = [];
        $macs = [];
        if ([] !== $hostIDs) {
            foreach (
                Route::getIds(
                    'host',
                    ['id' => $hostIDs],
                    ['id', 'name']
                ) as $host
            ) {
                $hosts[(int)$host['id']] = [
                    'id' => (int)$host['id'],
                    'name' => (string)$host['name'],
                    'macs' => []
                ];
            }
            foreach (
                Route::getIds(
                    'macaddressassociation',
                    ['hostID' => $hostIDs],
                    ['hostID', 'mac', 'pending']
                ) as $row
            ) {
                $id = (int)$row['hostID'];
                // A pending MAC has not been approved as the host's.
                if (!isset($hosts[$id]) || (int)$row['pending'] > 0) {
                    continue;
                }
                $hosts[$id]['macs'][] = (string)$row['mac'];
                // The lease lookup takes the same canonical text groupPlan()
                // matches on; a text that is no MAC has no lease.
                $key = NetworkReservations::canonicalMac((string)$row['mac']);
                if (null !== $key) {
                    $macs[] = $key;
                }
            }
        }
        $scopes = (new NetworkScopeManager())->enabled();
        $interfaces = $ns->interfaces();
        $plan = NetworkReservations::groupPlan(
            array_values($hosts),
            (new NetworkLeaseManager())->currentByMAC($macs),
            $manager->all(),
            $config,
            $interfaces,
            $scopes
        );
        return [
            'plan' => $plan,
            'interfaces' => $interfaces,
            'scopes' => $scopes
        ];
    }
    /**
     * The commit of Reserve a group: adds the rows the user saw as "will add".
     *
     * Adds only: it never edits or replaces a reservation and never touches a
     * lease. A row is written only when it is an "add" row of the plan, its
     * MAC was posted, and validate() passes again against the rows as they
     * are now, including the ones this commit has added. It stores the
     * address the row proposes, and only when that is the address posted
     * for it, the one the preview showed. Every posted MAC that is not added
     * is counted as skipped: its row is no longer "add" or shows another
     * address, validate() or the unique key now refuses it, or it is no row
     * of the plan any more (the host left the group or the user's Site, or
     * the MAC was removed or is pending). So the result adds up to what the
     * user asked for. A forged MAC adds nothing; it only counts as skipped.
     *
     * @param array                     $plan       the groupPlan() rows
     * @param array                     $want       MAC => the address the
     *                                              preview showed
     * @param array                     $config     the installer's settings
     * @param array                     $interfaces NetworkServices::interfaces()
     * @param array                     $scopes     the enabled DHCP scopes
     * @param NetworkReservationManager $manager    the reservation manager
     * @param int                       $userId     the acting user
     * @param callable                  $audit      writes one audit row
     *
     * @return array [int $added, int $skipped]: skipped is every posted MAC
     *               that was not added.
     */
    private function _reservationGroupCommit(
        array $plan,
        array $want,
        array $config,
        array $interfaces,
        array $scopes,
        NetworkReservationManager $manager,
        $userId,
        callable $audit
    ) {
        $added = 0;
        $skipped = 0;
        // The first "add" row of each MAC. A conflict row that shares the
        // MAC must not stand in for the "add" row below it.
        $addOf = [];
        foreach ($plan as $row) {
            if ('add' === $row['verdict'] && !isset($addOf[$row['mac']])) {
                $addOf[$row['mac']] = $row;
            }
        }
        $done = [];
        foreach ($plan as $planRow) {
            $mac = $planRow['mac'];
            // A MAC that was not posted is not written. A posted MAC that is
            // no row of the plan is counted after the loop.
            if (!isset($want[$mac]) || isset($done[$mac])) {
                continue;
            }
            $done[$mac] = true;
            // Shown as "will add", but no longer one, or it would now store
            // an address the user did not see: skipped, and counted.
            $row = $addOf[$mac] ?? null;
            if (null === $row
                || strtolower((string)$row['address']) !== $want[$mac]
            ) {
                ++$skipped;
                continue;
            }
            // Validated again, against the rows as they are now, including
            // the ones this commit has already added.
            $result = NetworkReservations::validate(
                [
                    'family' => 'v4',
                    'client' => $row['mac'],
                    'address' => $row['address'],
                    'hostname' => $row['hostname']
                ],
                $config,
                $manager->all(),
                $interfaces,
                $scopes
            );
            if ([] !== $result['errors']) {
                ++$skipped;
                continue;
            }
            $values = $result['values'];
            try {
                $id = $manager->add($values, $row['hostID'], $userId);
            } catch (\Throwable $ex) {
                // Two saves at once: the unique key refuses the second.
                if ('' === NetworkReservationManager::duplicateField($ex)) {
                    throw $ex;
                }
                ++$skipped;
                continue;
            }
            $audit(
                'netreservation.added',
                $id,
                $values['family'] . ' ' . $values['client'] . ' '
                . $values['address']
            );
            ++$added;
        }
        // Posted, but no row of the plan any more: skipped too.
        $skipped += count(array_diff_key($want, $done));
        return [$added, $skipped];
    }
    /**
     * Why a DNS record cannot be saved on this server.
     *
     * @param array $config the installer's network settings
     *
     * @return string the translated reason, '' when it can be
     */
    private function _dnsRecordsDisabled(array $config)
    {
        $reason = $this->_netSettingsDisabled($config);
        if ('' !== $reason) {
            return $reason;
        }
        foreach (NetworkDnsRecords::unavailable($config) as $code) {
            return $this->_netDnsRecordError($code);
        }
        return '';
    }
    /**
     * The translated text of a NetworkDnsRecords error code.
     *
     * @param string $code the code
     *
     * @return string the text
     */
    private function _netDnsRecordError($code)
    {
        switch ($code) {
            case 'dns_engine':
                return _('FOG DNS runs on the dnsmasq engine only, and this '
                    . 'server uses another DHCP engine.');
            case 'dns_off':
                return _('FOG does not serve DNS on this server. Turn on '
                    . '"FOG DNS (dnsmasq)" in the Network Settings, and DNS '
                    . 'records work.');
            case 'address_needed':
                return _('Give an IPv4 address, an IPv6 address, or both.');
            case 'server_name':
                return _('FOG already answers for this name: it is the name '
                    . 'of the FOG server.');
            case 'host_is_alias':
                return _('An alias has this name already.');
            case 'alias_is_host':
                return _('A host record has this name already.');
            case 'alias_is_target':
                return _('An alias cannot point at itself.');
            case 'target_unknown':
                return _('The target must be a host record on this page, or '
                    . 'the name of the FOG server. dnsmasq answers an alias '
                    . 'only for a name it holds itself.');
            case 'local_domain':
                return _('This domain is the local domain of FOG DNS, which '
                    . 'FOG answers itself and never forwards.');
            case 'own_address':
                return _('This is an address of the FOG server. A forwarder '
                    . 'on it would ask FOG again.');
            case 'dup_name':
                return _('A record of this type has this name already.');
            case 'invalid':
                return _('This value is not valid.');
        }
        return $this->_netSettingsError($code);
    }
    /**
     * The label of a DNS record field.
     *
     * @param string $key the field
     *
     * @return string the label
     */
    private function _netDnsRecordLabel($key)
    {
        switch ($key) {
            case 'type':
                return _('Type');
            case 'name':
                return _('Name');
            case 'value':
                return _('IPv4 address');
            case 'value6':
                return _('IPv6 address');
        }
        return (string)$key;
    }
    /**
     * The name of a record type, for the table.
     *
     * @param string $type host, cname or forward
     *
     * @return string the translated name
     */
    private function _netDnsRecordType($type)
    {
        switch ($type) {
            case 'host':
                return _('Host');
            case 'cname':
                return _('Alias');
            case 'forward':
                return _('Forwarder');
        }
        return (string)$type;
    }
    /**
     * Whether the record buttons exist, and why a record cannot be saved when
     * they do not.
     *
     * @return array [bool $canEdit, string $reason]
     */
    private function _dnsRecordsAccess()
    {
        $reason = $this->_dnsRecordsDisabled((new NetworkServices())->config());
        return [Authorization::can('network.dns') && '' === $reason, $reason];
    }
    /**
     * The rows of the DNS Records table. Every column is plain text:
     * fog.network.netdnsrecords.js escapes it.
     *
     * @return array
     */
    private function _dnsRecordRows()
    {
        $rows = [];
        foreach ((new NetworkDnsRecordManager())->listing() as $r) {
            $rows[] = [
                'id' => (int)$r['id'],
                'enabled' => (bool)$r['enabled'],
                'name' => (string)$r['name'],
                'type' => $this->_netDnsRecordType($r['type']),
                'target' => implode(
                    ', ',
                    array_diff([$r['value'], $r['value6']], [''])
                ),
                'targetSort' => self::_addressSortKey(
                    '' === $r['value'] ? $r['value6'] : $r['value']
                ),
                'enabledText' => $r['enabled'] ? _('Yes') : _('No'),
                // A disabled row is not written, so it has no state to show.
                'state' => $r['enabled']
                    ? $this->_netStateLabel($r['state'])
                    : '',
                'message' => (string)$r['message'],
                // What openForm() of the script fills the form with.
                'edit' => [
                    'id' => (string)(int)$r['id'],
                    'type' => (string)$r['type'],
                    'name' => (string)$r['name'],
                    'value' => (string)$r['value'],
                    'value6' => (string)$r['value6']
                ]
            ];
        }
        return $rows;
    }
    /**
     * The rows of the DNS Records table, as DataTables JSON.
     *
     * The sub name starts with "get", so its permission is settings.view, as
     * the page's. It changes nothing.
     *
     * @return void
     */
    public function getnetdnsrecords()
    {
        self::checkAuthAndCSRF();
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            ['data' => $this->_dnsRecordRows()]
        );
    }
    /**
     * The DNS Records table and the buttons below it. The script loads the
     * rows from getnetdnsrecords().
     *
     * @param bool $canEdit whether the record buttons exist
     *
     * @return string
     */
    private function _dnsRecordsTable($canEdit)
    {
        $this->headerData = [
            _('Type'),
            _('Name'),
            _('Address or target'),
            _('Enabled'),
            _('State'),
            _('Message')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $buttons = '';
        if ($canEdit) {
            $buttons = self::_selectedRowButtons('dnsRecord')
                . self::makeButton(
                    'dnsRecordAdd',
                    _('Add DNS record'),
                    'btn btn-primary float-end',
                    'type="button"'
                );
        }
        return $this->process(
            12,
            'dnsRecordsTable',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
    }
    /**
     * The DNS Records card, with its form.
     *
     * fog.network.netdnsrecords.js draws the rows. Reading follows the page
     * (settings.view). The buttons exist only for a user who holds
     * network.dns on a server where FOG serves DNS, and netdnsrecordsPost()
     * checks both again.
     *
     * @return string
     */
    private function _dnsRecordsView()
    {
        $e = ['Initiator', 'e'];
        list($canEdit, $reason) = $this->_dnsRecordsAccess();
        $body = '';
        if ('' !== $reason) {
            $body .= '<div class="alert alert-warning">' . $e($reason)
                . '</div>';
        }
        $body .= '<p>' . $e(
            _('FOG DNS answers these names for the clients of this network. '
                . 'FOGNetworkServices checks each one again, writes the DNS '
                . 'configuration, and shows the state here. Names that '
                . 'FOG does not know go to the DNS servers of the Network '
                . 'Settings.')
        ) . ' <a href="' . $e('?node=network&sub=netsettings') . '">'
            . $e(_('Set the upstream DNS servers in the Network Settings.'))
            . '</a></p>'
            . $this->_dnsRecordsTable($canEdit);

        $modals = $this->_dnsRecordModals($canEdit);
        return '<div id="dnsrecords" data-can-edit="' . ($canEdit ? 1 : 0)
            . '" data-no-answer="' . $e(_('The server gave no answer.'))
            . '" data-label-name-host="' . $e(_('Name'))
            . '" data-label-name-cname="' . $e(_('Alias'))
            . '" data-label-name-forward="' . $e(_('Domain'))
            . '" data-label-value-host="' . $e(_('IPv4 address'))
            . '" data-label-value-cname="' . $e(_('Target'))
            . '" data-label-value-forward="' . $e(_('DNS server address'))
            . '">'
            . $this->_box(
                _('DNS Records'),
                $body,
                ['footer' => $modals['form'] . $modals['delete']]
            )
            . '</div>';
    }
    /**
     * The two DNS record modals: the add and edit form, and the delete
     * confirmation. Both are empty strings when the user cannot edit.
     *
     * @param bool $canEdit whether the record buttons exist
     *
     * @return array with the keys 'form' and 'delete', each markup
     */
    private function _dnsRecordModals($canEdit)
    {
        $e = ['Initiator', 'e'];
        $modals = ['form' => '', 'delete' => ''];
        if ($canEdit) {
            $field = function ($name, $control, $help = '', $row = '') use ($e) {
                return '<div class="mb-3" id="' . $e('dnsrecord-group-' . $name)
                    . '"' . $row . '><label class="form-label" id="'
                    . $e('dnsrecord-label-' . $name) . '" for="'
                    . $e('dnsrecord-' . $name) . '">'
                    . $e($this->_netDnsRecordLabel($name)) . '</label>'
                    . $control
                    . '<div class="invalid-feedback" data-field="'
                    . $e($name) . '"></div>'
                    . ('' !== $help
                        ? '<div class="form-text">' . $e($help) . '</div>'
                        : '')
                    . '</div>';
            };
            $form = '<form id="dnsrecord-form" autocomplete="off">'
                . '<input type="hidden" name="action" id="dnsrecord-action"'
                . ' value="add"/>'
                . '<input type="hidden" name="id" id="dnsrecord-id"'
                . ' value="0"/>'
                . $field(
                    'type',
                    '<select class="form-select" name="type"'
                    . ' id="dnsrecord-type">'
                    . '<option value="host">'
                    . $e($this->_netDnsRecordType('host')) . '</option>'
                    . '<option value="cname">'
                    . $e($this->_netDnsRecordType('cname')) . '</option>'
                    . '<option value="forward">'
                    . $e($this->_netDnsRecordType('forward')) . '</option>'
                    . '</select>',
                    _('A host gives a name an address. An alias gives a host '
                        . 'another name. A forwarder sends one domain to one '
                        . 'DNS server.')
                )
                . $field(
                    'name',
                    '<input type="text" class="form-control" name="name"'
                    . ' id="dnsrecord-name" maxlength="253"'
                    . ' spellcheck="false"/>',
                    _('Lowercase letters, digits and "-", joined by ".".')
                )
                . $field(
                    'value',
                    '<input type="text" class="form-control" name="value"'
                    . ' id="dnsrecord-value" maxlength="253"'
                    . ' spellcheck="false"'
                    // A host needs one address of the two; the others need
                    // their value.
                    . self::fieldWhen(
                        [],
                        [
                            ['dnsrecord-type' => ['cname', 'forward']],
                            ['dnsrecord-type' => 'host', 'dnsrecord-value6' => '']
                        ]
                    ) . '/>',
                    _('An alias points at a host record of this page, or at '
                        . 'the name of the FOG server.')
                )
                . $field(
                    'value6',
                    '<input type="text" class="form-control" name="value6"'
                    . ' id="dnsrecord-value6" maxlength="45"'
                    . ' spellcheck="false"'
                    . self::fieldWhen(
                        [],
                        ['dnsrecord-type' => 'host', 'dnsrecord-value' => '']
                    ) . '/>',
                    _('A host needs an IPv4 address, an IPv6 address, or both.'),
                    // Only a host has an IPv6 address. The server refuses one
                    // on the other types, so it does not post there.
                    self::fieldWhen(
                        ['dnsrecord-type' => 'host'],
                        [],
                        ['dnsrecord-type' => 'host']
                    )
                )
                . '</form>';
            $modals['form'] = self::makeModal(
                'dnsRecordModal',
                _('DNS record'),
                $form,
                self::makeButton(
                    'dnsRecordCancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'dnsRecordSave',
                    _('Save'),
                    'btn btn-primary float-end',
                    'type="button"'
                ),
                '',
                'default'
            );
            $modals['delete'] = self::makeModal(
                'dnsRecordDeleteModal',
                _('Delete DNS record'),
                '<p>' . $e(
                    _('FOG DNS no longer answers for this record.')
                ) . '</p>' . self::_deleteList('dnsRecord'),
                self::makeButton(
                    'dnsRecordDeleteCancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'dnsRecordDeleteConfirm',
                    _('Delete'),
                    'btn btn-danger float-end',
                    'type="button"'
                ),
                '',
                'danger'
            );
        }
        return $modals;
    }
    /**
     * The DNS Records page: the card with its table, the Add button and both
     * modals. A POST goes to netdnsrecordsPost().
     *
     * @return void
     */
    public function netdnsrecords()
    {
        $this->title = _('DNS Records');
        echo $this->_dnsRecordsView();
    }
    /**
     * Adds, changes, enables, disables or deletes one DNS record.
     *
     * sub=netdnsrecords on a POST resolves to network.dns
     * (Authorization::SUB_OVERRIDES), and the permission is checked again
     * here. The form is read as it was sent: the validator refuses an edge
     * space instead of repairing it. The row is validated against the settings
     * of now and the other rows, and stored; FOGNetworkServices checks it
     * again and writes the file.
     *
     * @return void
     */
    public function netdnsrecordsPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('DNS Record');

        if (Authorization::refuses('network.dns')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change DNS '
                        . 'records.'),
                    'title' => $title
                ]
            );
        }
        $ns = new NetworkServices();
        $config = $ns->config();
        $reason = $this->_dnsRecordsDisabled($config);
        if ('' !== $reason) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                ['error' => $reason, 'title' => $title]
            );
        }
        $read = function ($name) {
            $value = filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW);
            return is_string($value) ? $value : '';
        };
        $action = $read('action');
        $id = (int)$read('id');
        $manager = new NetworkDnsRecordManager();
        $userId = (int)self::$FOGUser->get('id');
        $audit = function ($type, $subject, $text) {
            Audit::record(NetworkAuditRows::dnsRecord($type, $subject, $text));
        };

        if (in_array($action, ['delete', 'toggle'], true)) {
            $row = $manager->find($id);
            if (null === $row) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    [
                        'error' => _('This DNS record does not exist.'),
                        'title' => $title
                    ]
                );
            }
            $what = $row['type'] . ' ' . $row['name'];
            if ('delete' === $action) {
                $manager->remove($id);
                $audit('netdnsrecord.deleted', $id, $what);
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_SUCCESS,
                    ['msg' => _('The DNS record was deleted.'), 'title' => $title]
                );
            }
            $enable = '1' === $read('enabled');
            $manager->setEnabled($id, $enable);
            $audit(
                'netdnsrecord.toggled',
                $id,
                $what . ($enable ? ' enabled' : ' disabled')
            );
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'msg' => $enable
                        ? _('The DNS record was enabled.')
                        : _('The DNS record was disabled.'),
                    'title' => $title
                ]
            );
        }
        if (!in_array($action, ['add', 'edit'], true)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['error' => _('This action is not known.'), 'title' => $title]
            );
        }
        if ('edit' === $action && null === $manager->find($id)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                [
                    'error' => _('This DNS record does not exist.'),
                    'title' => $title
                ]
            );
        }

        // The row being changed is not "another row" to itself.
        $others = [];
        foreach ($manager->all() as $other) {
            if ('edit' !== $action || $other['id'] !== $id) {
                $others[] = $other;
            }
        }
        $result = NetworkDnsRecords::validate(
            [
                'type' => $read('type'),
                'name' => $read('name'),
                'value' => $read('value'),
                'value6' => $read('value6')
            ],
            $config,
            $others,
            $ns->interfaces()
        );
        $errors = $result['errors'];
        $values = $result['values'];
        if ([] === $errors) {
            try {
                if ('add' === $action) {
                    $id = $manager->add($values, $userId);
                } else {
                    $manager->edit($id, $values);
                }
            } catch (\Throwable $ex) {
                // Two saves at once: the unique key refuses the second, and
                // nothing is overwritten.
                if ('' === NetworkDnsRecordManager::duplicateField($ex)) {
                    throw $ex;
                }
                $errors['name'] = 'dup_name';
            }
        }
        if ([] !== $errors) {
            // One message for the toast, and one whole sentence for each
            // field, which the form shows under the field.
            $list = [];
            foreach ($errors as $field => $code) {
                $list[$field] = $this->_netDnsRecordError($code);
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'error' => _('Nothing was saved. Fix the values marked below.'),
                    'errors' => $list,
                    'title' => $title
                ]
            );
        }
        $audit(
            'add' === $action ? 'netdnsrecord.added' : 'netdnsrecord.edited',
            $id,
            $values['type'] . ' ' . $values['name']
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('Saved. The FOGNetworkServices service applies it within '
                        . '%d seconds.'),
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                ),
                'title' => $title
            ]
        );
    }
    /**
     * Why no scope can be saved on this server at all (the hard block): there
     * are no network settings, or this is not the master node. The page is
     * then read-only. A server that does not manage DHCP is NOT blocked: it
     * saves site-only scopes (see _scopesSiteReason()).
     *
     * @param array $config the installer's network settings
     *
     * @return string the translated reason, '' when a scope can be saved
     */
    private function _scopesDisabled(array $config)
    {
        if ([] === $config) {
            return _('FOG has no network settings for this server. Re-run the '
                . 'installer.');
        }
        if (!$this->_netIsMasterNode()) {
            return _('This is not the master node. Change the network '
                . 'settings on the master node.');
        }
        return '';
    }
    /**
     * Why this server saves site-only scopes only: it hands out no addresses
     * (DHCP is not managed, the engine is unknown, or it is a proxy). Such a
     * scope names a site (its subnet, site storage nodes and registration
     * profile) and carries no DHCP data.
     *
     * @param array $config the installer's network settings
     *
     * @return string the translated reason, '' when scopes are full scopes
     */
    private function _scopesSiteReason(array $config)
    {
        foreach (NetworkScopes::unavailable($config) as $code) {
            return $this->_netScopeError($code);
        }
        return '';
    }
    /**
     * The translated text of a NetworkScopes error code.
     *
     * @param string $code the code
     *
     * @param string $family v4 or v6, for the codes that read differently
     *
     * @return string the text
     */
    private function _netScopeError($code, $family = 'v4')
    {
        switch ($code) {
            case 'prefix64':
                return _('An IPv6 scope must be a /64.');
            case 'v6_engine':
                return _('The DHCP engine of this server does not serve IPv6 '
                    . 'scopes. Use dnsmasq or Kea.');
            case 'v6_no_pool':
                return _('An IPv6 scope needs a DHCPv6 range in the Network '
                    . 'Settings. The scopes use the same DHCPv6 service.');
            case 'v6_relay_engine':
                return _('dnsmasq does not serve a relayed IPv6 scope. Use the '
                    . 'Direct kind, or switch the DHCP engine to Kea.');
            case 'proxy_mode':
                return _('FOG DHCP runs as a proxy here and hands out no '
                    . 'addresses, so a scope cannot serve any.');
            case 'missing':
                return _('This value is required.');
            case 'invalid':
                return _('This value is not valid.');
            case 'too_long':
                return _('This value is too long.');
            case 'duplicate':
                return _('A scope with this name already exists.');
            case 'notnetwork':
                return _('This is not the network address for this prefix.');
            case 'has_range':
                return _('This scope has an address range. Its network cannot '
                    . 'change while FOG does not hand out addresses.');
            case 'notglobal':
                return _('An IPv6 scope needs a global address (2000::/3) or a '
                    . 'unique local address (fc00::/7). The unspecified, '
                    . 'link-local, and multicast networks are not allowed.');
            case 'subnet_unknown':
                return _('The subnet of the FOG server is not known.');
            case 'overlapsprimary':
                return _('This network overlaps the primary network of the '
                    . 'FOG server.');
            case 'overlaps':
                return _('This network overlaps another scope.');
            case 'islocal':
                return _('A local interface of this server is in this '
                    . 'network. Use the Direct kind.');
            case 'outside_subnet':
                return _('This address is outside the network of the scope.');
            case 'network_address':
                return _('This is the network address of the scope.');
            case 'broadcast_address':
                return _('This is the broadcast address of the scope.');
            case 'range_order':
                return _('The end of the range is before the start.');
            case 'in_range':
                return _('The router address is inside the DHCP range.');
            case 'nointerface':
                return _('This server has no interface with this name.');
            case 'noaddress':
                return 'v6' === $family
                    ? _('This interface has no IPv6 address in this network.')
                    : _('This interface has no IPv4 address in this network.');
            case 'primaryinterface':
                return _('This is the interface of the primary network.');
            case 'interface_in_range':
                return _('An address of this interface is inside the DHCP '
                    . 'range.');
            case 'vlan_unconfirmed':
                return _('This VLAN is not confirmed yet. Confirm it on the '
                    . 'VLANs page first.');
            case 'too_many':
                return _('The most scopes are already defined.');
            case 'site_source_both':
                return _('Choose site storage nodes or a storage group, not '
                    . 'both.');
            case 'site_needs_nodes':
                return _('A site with no network needs site storage nodes or '
                    . 'a storage group.');
            case 'profile_no_network':
                return _('A site with no network cannot have a registration '
                    . 'profile.');
            case 'profile_bound':
                return _('This scope has a registration profile. Save it with '
                    . 'no registration profile first, then clear the '
                    . 'network.');
            case 'menu_limit':
                return _('Menu entries are limited to this network. Remove it '
                    . 'from those entries first, then clear it here.');
            case 'range_no_network':
                return _('This scope has an address range, so it cannot lose '
                    . 'its network. To make it a site with no network, delete '
                    . 'it and add it again.');
        }
        return $this->_netSettingsError($code);
    }
    /**
     * The registration profiles a scope can name (#2313).
     *
     * @return array id => ['name' => text, 'enabled' => bool], by name
     */
    private function _regProfiles()
    {
        return (new NetworkScopeManager())->regProfiles();
    }
    /**
     * The storage nodes a scope can name as site nodes.
     *
     * @return array id => ['name' => node name, 'group' => group name,
     *               'address' => ngmHostname, 'extra' => its other addresses,
     *               'serveHttps' => bool, 'tlsPin' => its stored pin or ''],
     *               by group name, then node name
     */
    private function _storageNodes()
    {
        return (new NetworkScopeManager())->storageNodes();
    }
    /**
     * The counts of the DHCP Scopes table (#2313).
     *
     * Four reads, whatever the number of hosts or leases: the registered
     * address and the pin of each host the user may see, the active leases of
     * both families, and the host of each active task. NetworkCounts does the
     * counting. No Host object is built.
     *
     * @param array $config  the installer's network settings
     * @param array $subnets NetworkSettings::subnets(), the Primary network
     * @param array $scopes  NetworkScopeManager::listing()
     *
     * @return array primary4, primary6 and scope<id> => the NetworkCounts row
     */
    private function _scopeCounts(array $config, array $subnets, array $scopes)
    {
        $leases = new NetworkLeaseManager();
        return NetworkCounts::count(
            $leases->hostAddresses(),
            (new TaskManager())->activeTaskHostIDs(),
            $leases->activeAddresses('v4'),
            $leases->activeAddresses('v6'),
            NetworkCounts::networks($config, $subnets, $scopes),
            $leases->hostPins()
        );
    }
    /**
     * The four count texts of a DHCP Scopes row.
     *
     * @param array|null $c the NetworkCounts row, null when there is none
     *
     * @return array hosts, leases, pool and tasks => the plain text, '' for
     *               a dash
     */
    private function _scopeCountCells($c)
    {
        if (null === $c) {
            return ['hosts' => '', 'leases' => '', 'pool' => '', 'tasks' => ''];
        }
        $pool = '';
        if (null !== $c['percent']) {
            $pool = sprintf(
                _('%1$s of %2$s (%3$d%%)'),
                number_format($c['pool']),
                number_format($c['size']),
                $c['percent']
            );
        } elseif (null !== $c['pool']) {
            $pool = number_format($c['pool']);
        }
        return [
            'hosts' => number_format($c['hosts']),
            'leases' => number_format($c['leases']),
            'pool' => $pool,
            'tasks' => number_format($c['tasks'])
        ];
    }
    /**
     * The count columns of a DHCP Scopes row: each text, and beside it the
     * number that sorts the column.
     *
     * @param array|null $c the NetworkCounts row, null when there is none
     *
     * @return array hosts, hostsSort, leases, leasesSort and so on
     */
    private function _scopeCountColumns($c)
    {
        $columns = [];
        foreach ($this->_scopeCountCells($c) as $key => $text) {
            $columns[$key] = $text;
            // null sorts a dash below 0.
            $columns[$key . 'Sort'] = $c[$key] ?? null;
        }
        return $columns;
    }
    /**
     * The row of the primary network. The installer and the Network Settings
     * page set it, so it cannot be ticked and it has nothing to edit.
     *
     * @param string     $id        the ID of the row
     * @param string     $family    the IP version
     * @param string     $interface the FOG interface, '' for none
     * @param string     $subnet    "network/prefix", '' for none
     * @param array      $range     the first and the last address, [] for none
     * @param string     $router    the router, '' for none
     * @param array|null $c         the NetworkCounts row, null when there is
     *                              none
     *
     * @return array
     */
    private function _primaryScopeRow(
        $id,
        $family,
        $interface,
        $subnet,
        array $range,
        $router,
        $c
    ) {
        $e = ['Initiator', 'e'];
        return [
            'id' => $id,
            'primary' => true,
            'enabled' => false,
            'name' => _('Primary'),
            'vlan' => null,
            'kind' => '',
            'family' => $family,
            'interface' => $interface,
            'subnet' => $subnet,
            'subnetSort' => self::_addressSortKey(explode('/', $subnet, 2)[0]),
            'range' => implode(' - ', $range),
            'rangeSort' => self::_addressSortKey($range[0] ?? ''),
            'router' => $router,
            'routerSort' => self::_addressSortKey($router),
            'regProfile' => '',
            'siteNodes' => '&mdash;',
            'bootFiles' => '&mdash;',
            'menuEntries' => null
        ] + $this->_scopeCountColumns($c) + [
            'state' => '<a href="' . $e('?node=network&sub=netsettings') . '">'
                . $e(_('Network → Settings')) . '</a>',
            'enabledText' => ''
        ];
    }
    /**
     * The local interfaces a Direct scope can use: those that hold an IPv4 or
     * a global IPv6 address, other than the FOG interface. Read-only
     * discovery.
     *
     * @param array $config the installer's network settings
     *
     * @return array name => ['label' => "name (addr/prefix, ...)", 'v4' =>
     *               bool, 'v6' => bool]; v4 and v6 say which families an
     *               address of the interface can serve
     */
    private function _scopeInterfaces(array $config)
    {
        $fogIf = (string)($config['NET_interface'] ?? '');
        $out = [];
        foreach ((new NetworkServices())->interfaces() as $if) {
            // A link-local address (fe80::/10) serves no scope.
            $v6 = array_values(
                array_filter(
                    (array)($if['ipv6'] ?? []),
                    function ($cidr) {
                        $addr = NetworkSettings::ipv6(explode('/', (string)$cidr, 2)[0]);
                        return null !== $addr
                            && !NetworkSettings::isLinkLocal6((string)inet_pton($addr));
                    }
                )
            );
            if ($if['name'] === $fogIf || ([] === $if['ipv4'] && [] === $v6)) {
                continue;
            }
            $out[$if['name']] = [
                'label' => $if['name'] . ' ('
                    . implode(', ', array_merge($if['ipv4'], $v6)) . ')',
                'v4' => [] !== $if['ipv4'],
                'v6' => [] !== $v6,
            ];
        }
        return $out;
    }
    /**
     * The rows of the DHCP Scopes table: the primary network, then each
     * scope.
     *
     * The text columns are plain: fog.network.netscopes.js escapes them.
     * siteNodes, bootFiles and state are escaped HTML.
     *
     * @return array
     */
    private function _scopeRows()
    {
        $e = ['Initiator', 'e'];
        $ns = new NetworkServices();
        $config = $ns->config();
        $kinds = ['relay' => _('Relay'), 'direct' => _('Direct')];
        // The Primary network is the one the rest of the module uses: the
        // server address and a valid mask, else the FOG interface.
        $subnets = NetworkSettings::subnets($config, $ns->interfaces());
        $primarySubnet = NetworkCounts::primarySubnet4($subnets);
        $profiles = $this->_regProfiles();
        $nodes = $this->_storageNodes();
        $scopeManager = new NetworkScopeManager();
        $scopeRows = $scopeManager->listing();
        // The storage groups a scope can take its nodes from, read once.
        $groups = $scopeManager->storageGroups();
        $primarySubnet6 = NetworkCounts::primarySubnet6($config);
        // Hosts, leases, pool and tasks of each network, in one pass over
        // three reads (the visible hosts, the leases, the active tasks).
        $counts = $this->_scopeCounts($config, $subnets, $scopeRows);

        $interface = (string)($config['NET_interface'] ?? '');
        $rangeStart = (string)($config['DHCP_range_start'] ?? '');
        $rows = [
            $this->_primaryScopeRow(
                'scopePrimary',
                _('IPv4'),
                $interface,
                $primarySubnet,
                '' === $rangeStart
                    ? []
                    : [$rangeStart, (string)($config['DHCP_range_end'] ?? '')],
                (string)($config['DHCP_router'] ?? ''),
                $counts['primary4'] ?? null
            )
        ];
        // The DHCPv6 range of the primary network has its own row.
        if ('' !== $primarySubnet6) {
            $rows[] = $this->_primaryScopeRow(
                'scopePrimary6',
                _('IPv6'),
                $interface,
                $primarySubnet6,
                [
                    (string)($config['DHCP6_range_start'] ?? ''),
                    (string)($config['DHCP6_range_end'] ?? '')
                ],
                '',
                $counts['primary6'] ?? null
            );
        }
        // One query for every row: the iPXE menu entries limited to a scope.
        $menuCounts = $scopeManager->menuCounts();
        // The addresses of each storage node, for the Automatic site nodes of
        // the scopes with no explicit list. Resolved once for the page, and
        // not at all when every scope names its nodes or its storage group.
        $nodeAddresses = [];
        foreach ($scopeRows as $r) {
            if (NetworkScopes::needsAddresses($r)) {
                $nodeAddresses = NetworkScopes::addressesByNode($nodes);
                break;
            }
        }
        // The nodes a boot of the default kernel and init would use, for the
        // Boot files column. SiteBootFiles::readyNodeIDs() applies the rule
        // pick() applies at boot (checksum, pin, window, scheme), so the
        // count is the selector's. Read once, and only when a scope has the
        // switch on. null: a read failed or the table is missing, so the
        // column shows no count.
        $bootReady = null;
        foreach ($scopeRows as $r) {
            if ($r['bootFiles']) {
                $kernel = basename(
                    trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL'))
                );
                $init = basename(
                    trim((string)self::getSetting('FOG_PXE_BOOT_IMAGE'))
                );
                $bootReady = SiteBootFiles::readyNodeIDs(
                    array_keys($nodes),
                    [
                        '' === $kernel ? 'bzImage' : $kernel,
                        '' === $init ? 'init.xz' : $init,
                    ]
                );
                break;
            }
        }
        foreach ($scopeRows as $r) {
            $state = '&mdash;';
            $noRange = NetworkScopes::isSiteOnly($r);
            $hasNetwork = NetworkScopes::hasNetwork($r);
            // A disabled row is not written, so it has no state to show. A
            // row with no range is a site: it hands out nothing.
            if ($noRange) {
                $state = $e(_('Site only'));
            } elseif ($r['enabled']) {
                $state = $e($this->_netStateLabel($r['state']));
                if ('' !== $r['message']) {
                    $state .= '<br><small>' . $e($r['message']) . '</small>';
                }
            }
            $rows[] = [
                'id' => (int)$r['id'],
                'enabled' => (bool)$r['enabled'],
                'name' => (string)$r['name'],
                'vlan' => null === $r['vlan'] ? null : (int)$r['vlan'],
                'kind' => $kinds[$r['kind']] ?? $r['kind'],
                'family' => 'v6' === $r['family'] ? _('IPv6') : _('IPv4'),
                'interface' => (string)$r['interface'],
                'subnet' => $hasNetwork
                    ? $r['network'] . '/' . $r['prefix']
                    : _('No network'),
                'subnetSort' => self::_addressSortKey($r['network']),
                'range' => $noRange
                    ? ''
                    : $r['rangeStart'] . ' - ' . $r['rangeEnd'],
                'rangeSort' => self::_addressSortKey($r['rangeStart']),
                'router' => (string)$r['router'],
                'routerSort' => self::_addressSortKey($r['router']),
                'regProfile' => (string)(
                    $profiles[(int)$r['regProfileID']]['name'] ?? ''
                ),
                'siteNodes' => $this->_siteNodesCell(
                    $r,
                    $nodes,
                    $nodeAddresses,
                    $groups
                ),
                'bootFiles' => $this->_bootFilesCell(
                    $r,
                    $nodes,
                    $nodeAddresses,
                    $bootReady
                ),
                'menuEntries' => (int)($menuCounts[(int)$r['id']] ?? 0)
            ] + $this->_scopeCountColumns(
                $counts['scope' . (int)$r['id']] ?? null
            ) + [
                'state' => $state,
                'enabledText' => $r['enabled'] ? _('Yes') : _('No'),
                // What openForm() of the script fills the form with, as text.
                'edit' => [
                    'id' => (string)(int)$r['id'],
                    'name' => (string)$r['name'],
                    'description' => (string)$r['description'],
                    'vlan' => (string)$r['vlan'],
                    'kind' => (string)$r['kind'],
                    'family' => (string)$r['family'],
                    'interface' => (string)$r['interface'],
                    'network' => (string)$r['network'],
                    'prefix' => $hasNetwork ? (string)(int)$r['prefix'] : '',
                    'rangeStart' => (string)$r['rangeStart'],
                    'rangeEnd' => (string)$r['rangeEnd'],
                    'router' => (string)$r['router'],
                    'dns' => (string)$r['dns'],
                    'leaseTime' => (string)$r['leaseTime'],
                    'regProfileID' => (string)$r['regProfileID'],
                    'storageNodeIDs' => implode(
                        ',',
                        array_map('intval', $r['storageNodeIDs'])
                    ),
                    'bootFiles' => $r['bootFiles'] ? '1' : '0',
                    'storageGroupID' => (string)$r['storageGroupID']
                ]
            ];
        }
        return $rows;
    }
    /**
     * The rows of the DHCP Scopes table, as DataTables JSON.
     *
     * The sub name starts with "get", so its permission is settings.view, as
     * the page's. It changes nothing.
     *
     * @return void
     */
    public function getnetscopes()
    {
        self::checkAuthAndCSRF();
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            ['data' => $this->_scopeRows()]
        );
    }
    /**
     * The DHCP Scopes table and the buttons below it. The script loads the
     * rows from getnetscopes().
     *
     * @param bool $canEdit  whether the scope buttons exist
     * @param bool $siteOnly this server hands out no addresses, so it has
     *                       nothing to enable: netscopesPost() refuses it
     *
     * @return string
     */
    private function _scopesTable($canEdit, $siteOnly)
    {
        $this->headerData = [
            _('Name'),
            _('VLAN'),
            _('Kind'),
            _('IP version'),
            _('Interface'),
            _('Subnet'),
            _('Range'),
            _('Router'),
            _('Registration profile'),
            _('Site storage nodes'),
            _('Boot files'),
            _('Limited menu entries'),
            _('Hosts'),
            _('Leases'),
            _('Pool'),
            _('Tasks'),
            _('State'),
            _('DHCP enabled')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $buttons = '';
        if ($canEdit) {
            $buttons = self::_selectedRowButtons('scope', !$siteOnly)
                . self::makeButton(
                    'scopeAdd',
                    _('Add scope'),
                    'btn btn-primary float-end',
                    'type="button"'
                );
        }
        return $this->process(
            12,
            'scopesTable',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
    }
    /**
     * Why the Primary row of DHCP Scopes cannot be selected.
     *
     * @param array $config the installer's network settings
     * @param bool  $link   whether "Settings page" is a link
     *
     * @return string the escaped sentence
     */
    private function _primaryRowHint(array $config, $link)
    {
        $e = ['Initiator', 'e'];
        // With no key to edit, the Settings page has no form.
        if ([] === NetworkSettings::editableKeys($config)) {
            return $e(
                _('The Primary row is the network of this server. The '
                    . 'installer sets it, so you cannot select it here.')
            );
        }
        return sprintf(
            $e(
                _('The Primary row is the network of this server. You change '
                    . 'it on the %1$sSettings page%2$s, so you cannot select '
                    . 'it here.')
            ),
            $link
                ? '<a href="' . $e('?node=network&sub=netsettings') . '">'
                : '',
            $link ? '</a>' : ''
        );
    }
    /**
     * The DHCP Scopes page: the primary network and each scope, the buttons
     * below them and both modals. A POST goes to netscopesPost().
     *
     * Reading follows the page (settings.view). The buttons exist only for a
     * user who holds settings.edit on a server where a scope can be saved,
     * and netscopesPost() checks both again. fog.network.netscopes.js draws
     * the rows.
     *
     * @return void
     */
    public function netscopes()
    {
        $this->title = _('DHCP Scopes');
        $e = ['Initiator', 'e'];
        $config = (new NetworkServices())->config();
        // The buttons exist only for settings.edit on a server that can
        // save a scope. $reason says why a scope cannot be saved.
        $reason = $this->_scopesDisabled($config);
        $canEdit = Authorization::can('settings.edit') && '' === $reason;
        // Site-only mode: the server can save scopes but hands out no
        // addresses, so a scope here is a site with no DHCP data.
        $siteOnly = '' === $reason
            && '' !== $this->_scopesSiteReason($config);
        $body = '';
        if ('' !== $reason) {
            $body .= '<div class="alert alert-warning">' . $e($reason)
                . '</div>';
        }
        // A server that hands out no addresses has no DHCP kinds to explain:
        // one sentence says what a scope is here.
        $intro = '<p>' . $e(
            _('FOG does not hand out addresses on this server. A scope here '
                . 'names a site: its subnet, its storage nodes and its '
                . 'registration profile.')
        ) . '</p>';
        $body .= $siteOnly ? $intro : '<p>' . $e(
            _('A relay scope is a routed network. A DHCP relay forwards the '
                . 'requests of its clients to this server. A direct scope is '
                . 'a network on a local interface of this server.')
        ) . '</p><p>' . $e(
            _('FOG does not create interfaces. A direct scope needs an '
                . 'interface that already has an IPv4 address in the network.')
        ) . '</p><p>' . $e(
            _('The clients of a scope must be able to reach the FOG server '
                . 'address. A change applies within one service pass.')
        ) . '</p><p>' . $e(
            _('An IPv6 scope is a /64 network. A direct IPv6 scope needs an '
                . 'interface that already has an IPv6 address in the network.')
        ) . '</p><p>' . $e(
            _('With dnsmasq and router advertisements on, FOG advertises on '
                . 'the interface of a direct IPv6 scope with a router '
                . 'lifetime of 0, so this server is never the default router '
                . 'there. With Kea, FOG sends no router advertisements for a '
                . 'scope. In both cases the router of the network must send '
                . 'its own router advertisements.')
        ) . '</p>'
            . ('dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
                ? '<p>' . $e(
                    _('dnsmasq serves direct IPv6 scopes only. Use Kea to '
                        . 'serve a relayed IPv6 scope.')
                ) . '</p>'
                : '');
        // Without the buttons no row can be selected.
        $body .= $canEdit
            ? '<p>' . $this->_primaryRowHint($config, true) . '</p>'
            : '';
        $body .= $this->_scopesTable($canEdit, $siteOnly);
        $modals = $canEdit
            ? $this->_scopeModals(
                $config,
                $this->_regProfiles(),
                $this->_storageNodes(),
                $siteOnly,
                (new NetworkScopeManager())->storageGroups()
            )
            : '';
        echo '<div id="scopes" data-can-edit="' . ($canEdit ? 1 : 0)
            . '" data-primary-hint="' . $this->_primaryRowHint($config, false)
            . '" data-no-answer="' . $e(_('The server gave no answer.')) . '">'
            . $this->_box(_('DHCP Scopes'), $body, ['footer' => $modals])
            . '</div>';
    }
    /**
     * The Routing and Relay page (#2313): whether relayed DHCP can work for
     * each relay scope, the settings a router needs, and the options another
     * DHCP server needs. Read-only. It reads only what the web user can read:
     * /proc/net/route, the socket tables, and the lease and scope rows. A GET
     * resolves to settings.view (Authorization::_subToAction()), like
     * netscopes.
     *
     * @return void
     */
    public function netrelay()
    {
        $this->title = _('Routing and Relay');
        $ns = new NetworkServices();
        $listening = false;
        foreach ($ns->listeners() as $l) {
            if ('udp' === $l['proto'] && 67 === $l['port']) {
                $listening = true;
                break;
            }
        }
        $ifaceUp = [];
        foreach ($ns->interfaces() as $if) {
            $ifaceUp[$if['name']] = $if['up'];
        }
        $routes = @file_get_contents('/proc/net/route');
        $in = [
            'scopes' => (new NetworkScopeManager())->listing(),
            'leases' => (new NetworkLeaseManager())->listing(),
            'routes' => false === $routes ? null : $routes,
            'listening' => $listening,
            'ifaceUp' => $ifaceUp,
            'config' => $ns->config(),
        ];
        // A throw leaves bootFiles unset, and the card says so.
        try {
            $files = $this->_relayBootFiles($ns->config());
        } catch (\Throwable $ex) {
            $files = null;
        }
        if (null !== $files) {
            $in['bootFiles'] = $files;
        }
        echo $this->_relayView($in);
    }
    /**
     * The boot file names for the "Another DHCP server" card (#2900), from
     * .fognetwork (NET_boot_*), as _pxeInputs() reads them.
     *
     * @param array $config NetworkServices::config()
     *
     * @return array|null arch => name or null, or null for an unreadable
     *                    file (an empty config)
     */
    private function _relayBootFiles(array $config)
    {
        if ([] === $config) {
            return null;
        }
        $files = [];
        foreach (PxeHealth::ARCHS as $arch) {
            $name = (string)($config['NET_boot_' . $arch] ?? '');
            $files[$arch] = '' === $name ? null : $name;
        }
        return $files;
    }
    /**
     * The markup of the Routing and Relay page.
     *
     * @param array $in scopes (NetworkScopeManager::listing()), leases
     *                  (NetworkLeaseManager::listing()), routes (the text of
     *                  /proc/net/route, null when it cannot be read),
     *                  listening (bool), ifaceUp (name => bool), config,
     *                  bootFiles (arch => name or null, unset when the
     *                  names could not be read)
     *
     * @return string the cards
     */
    private function _relayView(array $in)
    {
        $e = ['Initiator', 'e'];
        $config = (array)$in['config'];
        $dhcpOn = 'yes' === (string)($config['DHCP_enabled'] ?? '');
        $fogIp = (string)($config['NET_fog_server_ip'] ?? '');
        $fogIpText = '' === $fogIp ? _('the IPv4 address of this server') : $fogIp;

        $rows = '';
        $v6relay = 0;
        foreach ((array)$in['scopes'] as $r) {
            // A site-only scope (no range) hands out nothing, so there is
            // nothing to relay and no check to run. It is not listed.
            if ('relay' !== $r['kind'] || NetworkScopes::isSiteOnly($r)) {
                continue;
            }
            // The checks below read IPv4 routes and leases. An IPv6 relay
            // scope is not checked (#2313).
            if ('v6' === (string)($r['family'] ?? 'v4')) {
                $v6relay++;
                continue;
            }
            // The router is optional. Without one, the address of the relay
            // (giaddr) is in the scope's own network, so look that one up.
            $route = null === $in['routes']
                ? null
                : RelayDiagnostics::routeFor(
                    $in['routes'],
                    '' === $r['router'] ? $r['network'] : $r['router']
                );
            $stats = RelayDiagnostics::leaseStats(
                (array)$in['leases'],
                $r['network'],
                $r['prefix']
            );
            $problems = RelayDiagnostics::problems(
                $r,
                $route,
                $dhcpOn,
                (bool)$in['listening'],
                (array)$in['ifaceUp'],
                null !== $in['routes']
            );
            // A disabled row is not written, so it has no daemon state.
            $state = $e(_('Disabled'));
            if ($r['enabled']) {
                $state = $e($this->_netStateLabel($r['state']));
                if ('' !== $r['message']) {
                    $state .= '<br><small>' . $e($r['message']) . '</small>';
                }
            }
            if (null === $in['routes']) {
                $via = $e(_('Cannot read routes'));
            } elseif (null === $route) {
                $via = '<span class="badge text-bg-danger">'
                    . $e(_('No route')) . '</span>';
            } else {
                $via = $e(
                    '' === $route['gateway']
                        ? sprintf(_('%1$s (connected)'), $route['iface'])
                        : sprintf(
                            _('%1$s via %2$s'),
                            $route['iface'],
                            $route['gateway']
                        )
                );
            }
            $leaseCell = (string)(int)$stats['count'];
            if ((int)$stats['count'] > 0) {
                $leaseCell .= '<br><small>' . $e(
                    sprintf(
                        _('Newest: %s'),
                        self::formatTime($stats['newest'], self::displayFormat('datetime'))
                    )
                ) . '</small>';
            }
            if ([] === $problems) {
                $result = '<span class="badge text-bg-success">'
                    . $e(_('No problem found')) . '</span>';
            } else {
                $result = '<span class="badge text-bg-danger">'
                    . $e(_('Problem')) . '</span><ul class="mb-0">';
                foreach ($problems as $p) {
                    $result .= '<li>' . $e($p) . '</li>';
                }
                $result .= '</ul>';
            }
            $hint = RelayDiagnostics::leaseHint($stats);
            if ('' !== $hint) {
                $result .= '<br><small>' . $e($hint) . '</small>';
            }
            $rows .= '<tr data-id="' . (int)$r['id'] . '">'
                . '<td>' . $e($r['name']) . '<br><small>'
                . $e($r['network'] . '/' . $r['prefix']) . '</small></td>'
                . '<td>' . $state . '</td>'
                . self::_orderedCell(
                    ('' === $r['router'] ? '&mdash;' : $e($r['router']))
                        . '<br>' . $via,
                    self::_addressSortKey($r['router'])
                )
                . self::_orderedCell($leaseCell, (int)$stats['count'])
                . '<td>' . $result . '</td></tr>';
        }
        if ('' === $rows) {
            $body = '<p>' . $e(_('There is no relay scope yet.')) . ' <a href="'
                . $e('?node=network&sub=netscopes') . '">'
                . $e(_('Add one on the DHCP Scopes page.')) . '</a></p>';
        } else {
            $body = self::listTable(
                'relayTable',
                [
                    _('Scope'),
                    _('Service state'),
                    _('Return route'),
                    _('Leases'),
                    _('Result')
                ],
                $rows
            )
                // The checks above cannot prove that relayed DHCP works:
                // the router and the firewall are out of this page's sight.
                . '<p class="mb-0 text-body-secondary">' . $e(
                    _('This page cannot see the router or the firewall. If '
                        . 'clients still get no address, check the helper '
                        . 'address on the router and that the firewall of '
                        . 'this server allows UDP port 67.')
                ) . '</p>';
        }
        if ($v6relay > 0) {
            $body .= '<p class="mb-0 text-body-secondary" id="relayV6Note">'
                . $e(
                    _('This page does not check an IPv6 relay scope. It lists '
                        . 'IPv4 relay scopes only.')
                ) . '</p>';
        }
        $out = '<div id="relay">' . $this->_box(_('Relay scopes'), $body);

        $helper = '<p>' . $e(
            sprintf(
                _('Set the relay (helper) address on each router interface '
                    . 'that faces a client network to %s.'),
                $fogIpText
            )
        ) . '</p>'
            . '<p>' . $e(_('Cisco IOS, on the interface of the client network:'))
            . '</p>' . self::codeBlock(
                'interface Vlan10' . "\n"
                . ' ip helper-address ' . $fogIpText
            )
            . '<p>' . $e(_('Juniper:')) . '</p>' . self::codeBlock(
                'set forwarding-options dhcp-relay server-group FOG '
                . $fogIpText . "\n"
                . 'set forwarding-options dhcp-relay group CLIENTS '
                . 'active-server-group FOG' . "\n"
                . 'set forwarding-options dhcp-relay group CLIENTS '
                . 'interface <client-interface>'
            )
            . '<p>' . $e(_('Linux, with isc-dhcp-relay:')) . '</p>'
            . self::codeBlock(
                'dhcrelay -i <client-interface> ' . $fogIpText
            )
            . '<p>' . $e(
                _('The firewall of this server must allow UDP port 67 from '
                    . 'the relay. The installer opens it when FOG serves DHCP.')
            ) . '</p>';
        $out .= $this->_box(_('Router settings'), $helper);

        $tftp = '<p>' . $e(
            $dhcpOn
                ? _('FOG serves DHCP here. Use this card only if another '
                    . 'DHCP server answers the clients of a routed network.')
                : _('FOG does not serve DHCP here. The DHCP server of each '
                    . 'routed network needs these options.')
        ) . '</p>'
            . '<dl class="row mb-0">'
            . '<dt class="col-sm-4">' . $e(_('Option 66, TFTP server')) . '</dt>'
            . '<dd class="col-sm-8"><code>' . $e($fogIpText) . '</code></dd>'
            . '<dt class="col-sm-4">' . $e(_('Option 67, boot file')) . '</dt>'
            . '<dd class="col-sm-8">' . $e(
                _('The boot file depends on the client type. See the table.')
            ) . '</dd></dl>';
        if (isset($in['bootFiles']) && is_array($in['bootFiles'])) {
            // #2900: this server's own boot file for each client type.
            $files = $in['bootFiles'];
            $tftp .= '<div class="table-responsive mt-2">'
                . '<table class="table table-sm table-striped align-middle"'
                . ' id="bootFileTable"><thead><tr>'
                . '<th>' . $e(_('Client type')) . '</th>'
                . '<th>' . $e(_('Vendor class match')) . '</th>'
                . '<th>' . $e(_('Option 67 boot file')) . '</th>'
                . '</tr></thead><tbody>';
            foreach (DhcpBootOptions::rows($files) as $row) {
                $tftp .= '<tr><td>' . $e($row['type']) . '</td><td><code>'
                    . $e($row['match']) . '</code></td><td>'
                    . (null === $row['file']
                        ? $e(_('Not recorded by the installer'))
                        : '<code>' . $e($row['file']) . '</code>')
                    . '</td></tr>';
            }
            $tftp .= '</tbody></table></div><p>' . $e(
                _('Every site uses these values. Clients load the boot file '
                    . 'from this server. A site storage node serves only the '
                    . 'FOS kernel and init, set on DHCP Scopes.')
            ) . '</p>';
            if ('' === $fogIp) {
                // An example with a placeholder address is not usable.
                $tftp .= '<p>' . $e(
                    _('The examples need the address of this server, which '
                        . 'the installer did not record.')
                ) . '</p>';
            } elseif ([] === array_filter(
                $files,
                static function ($n) {
                    return is_string($n) && '' !== $n;
                }
            )) {
                $tftp .= '<p>' . $e(
                    _('The installer recorded no boot file names on this '
                        . 'server, so there are no examples.')
                ) . '</p>';
            } else {
                $tftp .= '<details class="mb-2"><summary>'
                    . $e(_('ISC dhcpd example')) . '</summary>'
                    . self::codeBlock(DhcpBootOptions::iscExample($fogIp, $files))
                    . '</details><details class="mb-2"><summary>'
                    . $e(_('dnsmasq ProxyDHCP example')) . '</summary>'
                    . self::codeBlock(DhcpBootOptions::dnsmasqExample($fogIp, $files))
                    . '</details>';
            }
        } else {
            $tftp .= '<p class="mt-2">' . $e(
                _('The boot file names could not be read on this server.')
            ) . '</p>';
        }
        $tftp .= '<p class="mb-0"><a href="' . $e(
            'https://docs.fogproject.org/1.6/installation/network-setup/'
            . 'dhcp-server-settings'
        ) . '">' . $e(_('Set the options on Windows DHCP and others.'))
            . '</a> <a href="' . $e(
                'https://docs.fogproject.org/1.6/installation/network-setup/'
                . 'proxy-dhcp'
            ) . '">' . $e(_('Set up ProxyDHCP with dnsmasq.'))
            . '</a></p>';
        $out .= $this->_box(
            _('Another DHCP server'),
            $tftp,
            ['color' => $dhcpOn ? 'solid' : 'warning']
        ) . '</div>';
        return $out;
    }
    /**
     * The "Site storage nodes" cell of a scope row: the names of the explicit
     * list, else "Storage group NAME:" and the names of its enabled nodes
     * (or "no enabled nodes"), else "Automatic: " and the names of the nodes
     * whose address is inside the network, else an em dash. A node that only
     * an extra address puts in the network has "(images only)" after its name,
     * and one that can serve HTTPS (StorageNode::canServeHttps(), #4193) is
     * not named: no deploy or capture chooses it (#4182). A site with no
     * network that names neither has the warning "No storage nodes".
     *
     * @param array $scope     a NetworkScopeManager row
     * @param array $nodes     _storageNodes(): id => name, group, address,
     *                         extra, serveHttps, tlsPin
     * @param array $addresses node id => string[], the resolved addresses
     *                         of each node (NetworkScopes::addressesByNode()),
     *                         [] when every scope names its nodes or its group
     * @param array $groups    storageGroups(): id => name
     *
     * @return string the escaped cell content
     */
    private function _siteNodesCell(
        array $scope,
        array $nodes,
        array $addresses,
        array $groups = []
    ) {
        $e = ['Initiator', 'e'];
        $names = function (array $ids, array $imagesOnly = []) use ($nodes, $e) {
            $out = [];
            foreach ($ids as $id) {
                if (isset($nodes[(int)$id])) {
                    $name = $nodes[(int)$id]['name'];
                    $out[] = $e(
                        in_array($id, $imagesOnly, true)
                            ? sprintf(_('%s (images only)'), $name)
                            : $name
                    );
                }
            }
            return implode(', ', $out);
        };
        if ([] !== $scope['storageNodeIDs']) {
            return $names($scope['storageNodeIDs']);
        }
        $groupID = (int)($scope['storageGroupID'] ?? 0);
        if ($groupID > 0) {
            $groupNodes = $names(
                NetworkScopes::siteNodeIDs($scope, [])
            );
            return $e(
                sprintf(
                    _('Storage group %s:'),
                    $groups[$groupID] ?? '#' . $groupID
                )
            ) . ' ' . ('' === $groupNodes
                ? $e(_('no enabled nodes'))
                : $groupNodes);
        }
        // Its last node or its group was deleted, and no node can be inside a
        // network it does not have (#3688). Its hosts use FOG's normal choice.
        if (!NetworkScopes::hasNetwork($scope)) {
            return '<span class="badge text-bg-warning">'
                . $e(_('No storage nodes')) . '</span>';
        }
        $ids = NetworkScopes::siteNodeIDs($scope, $addresses);
        $extra = [];
        foreach ($nodes as $id => $node) {
            if (!empty($node['extra'])
                && !StorageNode::canServeHttps($node['serveHttps'], $node['tlsPin'], $addresses[$id])
            ) {
                $extra[$id] = $node['extra'];
            }
        }
        $imagesOnly = array_diff(NetworkScopes::siteNodeIDs($scope, $extra), $ids);
        $ids = array_merge($ids, $imagesOnly);
        sort($ids);
        $auto = $names($ids, $imagesOnly);
        return '' === $auto
            ? '&mdash;'
            : $e(_('Automatic:')) . ' ' . $auto;
    }
    /**
     * The "Boot files" cell of a scope row: "No" with the switch off, else
     * "Yes (N of M nodes ready)", or "Yes" alone when the count is unknown.
     *
     * M is the site nodes of the scope. N is how many of them hold the
     * default kernel with the master's checksum, checked within the window
     * (NetworkScopeManager::bootReadyNodeIDs()).
     *
     * @param array      $scope     a NetworkScopeManager row
     * @param array      $nodes     _storageNodes(): id => name, group, address
     * @param array      $addresses node id => string[], as _siteNodesCell()
     * @param array|null $ready     the ready node ids, null when the read
     *                              failed or the table is missing
     *
     * @return string the escaped cell content
     */
    private function _bootFilesCell(
        array $scope,
        array $nodes,
        array $addresses,
        $ready
    ) {
        $e = ['Initiator', 'e'];
        if (empty($scope['bootFiles'])) {
            return $e(_('No'));
        }
        if (!is_array($ready)) {
            return $e(_('Yes'));
        }
        $site = array_filter(
            NetworkScopes::siteNodeIDs($scope, $addresses),
            function ($id) use ($nodes) {
                return isset($nodes[(int)$id]);
            }
        );
        return $e(
            sprintf(
                _('Yes (%1$d of %2$d nodes ready)'),
                count(array_intersect($site, array_map('intval', $ready))),
                count($site)
            )
        );
    }
    /**
     * The two scope modals: the add and edit form, and the delete
     * confirmation.
     *
     * @param array $config   the installer's network settings
     * @param array $profiles _regProfiles()
     * @param array $nodes    _storageNodes()
     * @param bool  $siteOnly this server hands out no addresses: the form
     *                        has no kind, interface, range, router, DNS or
     *                        lease time field, so the browser cannot send
     *                        DHCP data for a scope here
     * @param array $groups   storageGroups(): id => name
     *
     * @return string the markup
     */
    private function _scopeModals(
        array $config,
        array $profiles,
        array $nodes,
        bool $siteOnly,
        array $groups = []
    ) {
        $e = ['Initiator', 'e'];
        $labels = [
            'name' => _('Name'),
            'description' => _('Description'),
            'family' => _('IP version'),
            'vlan' => _('VLAN (a label only, 1 to 4094)'),
            'kind' => _('Kind'),
            'interface' => _('Interface'),
            'network' => _('Network'),
            'prefix' => _('Prefix length (8 to 30)'),
            'rangeStart' => _('Range start'),
            'rangeEnd' => _('Range end'),
            'router' => _('Router'),
            'dns' => _('DNS servers (up to 4, separated by commas)'),
            'leaseTime' => _('Lease time (seconds, 300 to 2592000)'),
            'regProfileID' => _('Registration profile'),
            'storageNodeIDs' => _('Site storage nodes'),
            'storageGroupID' => _('Site nodes from storage group'),
            'bootFiles' => _('Serve boot files from site nodes')
        ];
        $field = function ($name, $control, $help = '', $row = '') use (
            $e,
            $labels
        ) {
            return '<div class="mb-3"' . $row . '><label class="form-label"'
                . ' for="' . $e('scope-' . $name) . '">' . $e($labels[$name])
                . '</label>' . $control
                . '<div class="invalid-feedback" data-field="' . $e($name)
                . '"></div>'
                . ('' !== $help
                    ? '<div class="form-text">' . $e($help) . '</div>'
                    : '')
                . '</div>';
        };
        $text = function ($name, $max) {
            return '<input type="text" class="form-control" name="' . $name
                . '" id="scope-' . $name . '" maxlength="' . (int)$max
                . '" autocomplete="off" spellcheck="false"/>';
        };
        $options = '<option value="">' . $e(_('Choose an interface'))
            . '</option>';
        // data-v4 and data-v6: the script shows only the interfaces that can
        // serve the family the form is on.
        foreach ($this->_scopeInterfaces($config) as $name => $info) {
            $options .= '<option value="' . $e($name) . '"'
                . ' data-v4="' . ($info['v4'] ? 1 : 0) . '"'
                . ' data-v6="' . ($info['v6'] ? 1 : 0) . '">'
                . $e($info['label']) . '</option>';
        }
        $profileOptions = '<option value="">' . $e(_('(none)')) . '</option>';
        foreach ($profiles as $id => $profile) {
            $profileOptions .= '<option value="' . (int)$id . '">'
                . $e(
                    $profile['enabled']
                        ? $profile['name']
                        : sprintf(_('%s (disabled)'), $profile['name'])
                ) . '</option>';
        }
        // Sorted by group, then node. An empty selection means automatic.
        uasort(
            $nodes,
            function ($a, $b) {
                return strcasecmp($a['group'], $b['group'])
                    ?: strcasecmp($a['name'], $b['name']);
            }
        );
        $nodeOptions = '';
        foreach ($nodes as $id => $node) {
            $nodeOptions .= '<option value="' . (int)$id . '">'
                . $e($node['group'] . ' / ' . $node['name']) . '</option>';
        }
        // The groups by name; the empty option names none.
        asort($groups, SORT_FLAG_CASE | SORT_STRING);
        $groupOptions = '<option value="">' . $e(_('(none)')) . '</option>';
        foreach ($groups as $id => $name) {
            $groupOptions .= '<option value="' . (int)$id . '">'
                . $e($name) . '</option>';
        }
        $form = '<form id="scope-form" autocomplete="off">'
            . '<div class="alert alert-danger d-none" id="scope-error"></div>'
            . '<input type="hidden" name="action" id="scope-action"'
            . ' value="add"/>'
            . '<input type="hidden" name="id" id="scope-id" value="0"/>'
            . $field('name', $text('name', NetworkScopes::NAME_MAX))
            . $field(
                'description',
                $text('description', NetworkScopes::DESCRIPTION_MAX)
            )
            . $field(
                'family',
                '<select class="form-select" name="family" id="scope-family">'
                . '<option value="v4">' . $e(_('IPv4')) . '</option>'
                . '<option value="v6">' . $e(_('IPv6')) . '</option>'
                . '</select>',
                _('An IPv6 scope is a /64 network. Enter the network as its '
                    . 'prefix, such as 2001:db8:50::.'),
                ' id="scope-family-row"'
            )
            . $field('vlan', $text('vlan', 4))
            // In site-only mode the DHCP fields are not in the form at all.
            . ($siteOnly ? '' : $field(
                'kind',
                '<select class="form-select" name="kind" id="scope-kind">'
                . '<option value="relay">' . $e(_('Relay')) . '</option>'
                . '<option value="direct">' . $e(_('Direct')) . '</option>'
                . '</select>'
            ) . $field(
                'interface',
                '<select class="form-select" name="interface"'
                . ' id="scope-interface">' . $options . '</select>',
                '',
                ' id="scope-interface-row"'
                . self::fieldWhen(['scope-kind' => 'direct'])
            ))
            . $field(
                'network',
                $text('network', 45),
                // Only a scope with no DHCP data may have no network (#3688).
                $siteOnly
                    ? _('Leave empty for a site that hosts are pinned to by hand.')
                    : _('For a site that hosts are pinned to by hand, leave the '
                        . 'network, prefix, range, router, DNS servers and '
                        . 'lease time empty.')
            )
            . $field('prefix', $text('prefix', 2))
            . ($siteOnly ? '' : $field('rangeStart', $text('rangeStart', 45))
                . $field('rangeEnd', $text('rangeEnd', 45))
                . $field(
                    'router',
                    $text('router', 15),
                    '',
                    ' id="scope-router-row"'
                    . self::fieldWhen(['scope-family' => 'v4'])
                )
                . $field('dns', $text('dns', 255))
                . $field('leaseTime', $text('leaseTime', 7)))
            . $field(
                'regProfileID',
                '<select class="form-select" name="regProfileID"'
                . ' id="scope-regProfileID">' . $profileOptions . '</select>',
                _('An unregistered client on this network registers with this '
                    . 'profile. A client on any other network cannot use it.')
            )
            . $field(
                'storageNodeIDs',
                '<select multiple class="form-select" name="storageNodeIDs[]"'
                . ' id="scope-storageNodeIDs">' . $nodeOptions . '</select>',
                _('Clients that PXE boot from this network deploy from the '
                    . 'least-loaded of these nodes. Leave empty to use the '
                    . 'storage group below, or else every storage node whose '
                    . 'address is inside this network. A node is used only '
                    . 'when the image is assigned to its storage group and '
                    . 'the node is online.')
            )
            // Present in site-only mode too: it is not DHCP data (#2960).
            . $field(
                'storageGroupID',
                '<select class="form-select" name="storageGroupID"'
                . ' id="scope-storageGroupID">' . $groupOptions . '</select>',
                _('Clients on this network use the enabled nodes of this '
                    . 'group, read at each boot. A node you add to the group '
                    . 'later serves this network with no change here. Leave '
                    . 'Site storage nodes empty to use a group.')
            )
            // Not DHCP data, so it is in the form in site-only mode too. An
            // unchecked box is not posted, which the server reads as off.
            . '<div class="mb-3"><div class="form-check">'
            . '<input type="checkbox" class="form-check-input"'
            . ' name="bootFiles" id="scope-bootFiles" value="1"/>'
            . '<label class="form-check-label" for="scope-bootFiles">'
            . $e($labels['bootFiles']) . '</label></div>'
            . '<div class="invalid-feedback" data-field="bootFiles"></div>'
            . '<div class="form-text">' . $e(
                _('Clients on this network load the FOS kernel and init from '
                    . 'a site node that holds the same files as this server. '
                    . 'HTTPS boots use a node only when it serves HTTPS with '
                    . 'a certificate from this FOG server. Otherwise, and if '
                    . 'the node does not answer, clients use this server.')
            ) . '</div></div>'
            . '</form>';
        return self::makeModal(
            'scopeModal',
            _('DHCP Scope'),
            $form,
            self::makeButton(
                'scopeCancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'scopeSave',
                _('Save'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            '',
            'default'
        ) . self::makeModal(
            'scopeDeleteModal',
            _('Delete scope'),
            '<p>' . $e(
                _('The hosts that are pinned to this scope lose the pin. If '
                    . 'FOG serves the network of the scope, it stops after '
                    . 'the next service pass.')
            ) . '</p>' . self::_deleteList('scope'),
            self::makeButton(
                'scopeDeleteCancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'scopeDeleteConfirm',
                _('Delete'),
                'btn btn-danger float-end',
                'type="button"'
            ),
            '',
            'danger'
        );
    }
    /**
     * Adds, changes, enables, disables or deletes one scope.
     *
     * sub=netscopes on a POST resolves to settings.edit by the default rule
     * (Authorization::resolvePagePermission()); Authorization is unchanged,
     * and the permission is checked again here. The form is read as it was
     * sent: the validator refuses an edge space instead of repairing it. The
     * row is validated against the settings of now and the other rows, and
     * stored; FOGNetworkServices checks it again and writes the file.
     *
     * @return void
     */
    public function netscopesPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('DHCP Scope');

        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change '
                        . 'scopes.'),
                    'title' => $title
                ]
            );
        }
        $ns = new NetworkServices();
        $config = $ns->config();
        $reason = $this->_scopesDisabled($config);
        if ('' !== $reason) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                ['error' => $reason, 'title' => $title]
            );
        }
        $read = function ($name) {
            $value = filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW);
            return is_string($value) ? $value : '';
        };
        $action = $read('action');
        $id = (int)$read('id');
        // Site-only mode: this server hands out no addresses, so a scope
        // here is saved with no DHCP data and is never enabled.
        $siteReason = $this->_scopesSiteReason($config);
        $siteOnly = '' !== $siteReason;
        if ($siteOnly && 'toggle' === $action) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                ['error' => $siteReason, 'title' => $title]
            );
        }
        $manager = new NetworkScopeManager();
        $userId = (int)self::$FOGUser->get('id');
        $audit = function ($type, $subject, $text) {
            Audit::record(
                NetworkAuditRows::setting($type, $subject, 'dhcp scope', $text)
            );
        };

        if (in_array($action, ['delete', 'toggle'], true)) {
            $row = $manager->find($id);
            if (null === $row) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    [
                        'error' => _('This scope does not exist.'),
                        'title' => $title
                    ]
                );
            }
            $what = NetworkScopes::label($row);
            if ('delete' === $action) {
                $manager->remove($id);
                $audit('netscope.deleted', $id, $what);
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_SUCCESS,
                    ['msg' => _('The scope was deleted.'), 'title' => $title]
                );
            }
            $enable = '1' === $read('enabled');
            // A scope with no range hands out nothing, and the daemon would
            // refuse it. Say so here, where the administrator can act.
            if ($enable && NetworkScopes::isSiteOnly($row)) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                    [
                        'error' => _('Add an address range before you enable '
                            . 'this scope.'),
                        'title' => $title
                    ]
                );
            }
            $manager->setEnabled($id, $enable);
            $audit(
                $enable ? 'netscope.enabled' : 'netscope.disabled',
                $id,
                $what
            );
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'msg' => $enable
                        ? _('The scope was enabled.')
                        : _('The scope was disabled.'),
                    'title' => $title
                ]
            );
        }
        if (!in_array($action, ['add', 'edit'], true)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['error' => _('This action is not known.'), 'title' => $title]
            );
        }
        $stored = 'edit' === $action ? $manager->find($id) : null;
        if ('edit' === $action && null === $stored) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                [
                    'error' => _('This scope does not exist.'),
                    'title' => $title
                ]
            );
        }

        // The row being changed is not "another row" to itself.
        $others = [];
        foreach ($manager->all() as $other) {
            if ('edit' !== $action || $other['id'] !== $id) {
                $others[] = $other;
            }
        }
        $input = [];
        // Site-only mode reads the site fields and no others: a DHCP value
        // that a client sends anyway is never read.
        $fields = $siteOnly
            ? NetworkScopes::SITE_FIELDS
            : NetworkScopes::FIELDS;
        foreach ($fields as $field) {
            $input[$field] = $read($field);
        }
        // A server that manages DHCP saves a form with no address data the
        // same way: a site with no network (#3688).
        $asSite = $siteOnly || NetworkScopes::asksNoNetwork($input);
        if ($asSite) {
            // A new scope is a site with no DHCP data. An edit keeps the
            // DHCP data and the enabled flag of the stored row.
            $result = NetworkScopes::siteSave($input, $others, $stored);
        } else {
            $result = NetworkScopes::validate(
                $input,
                $config,
                $others,
                $ns->interfaces(),
                // Only a full scope checks its VLAN against the list.
                (new NetworkVlanManager())->listing()
            );
        }
        // The registration profile is not DHCP data, so the daemon never
        // sees it and validate() does not check it (#2313).
        $reg = NetworkScopes::regProfile(
            $read('regProfileID'),
            array_keys($this->_regProfiles())
        );
        // The site storage nodes are not DHCP data either. The form posts
        // storageNodeIDs[], so the value is read as an array. Absent reads
        // as null (no list).
        $postedNodes = filter_input(
            INPUT_POST,
            'storageNodeIDs',
            FILTER_UNSAFE_RAW,
            FILTER_REQUIRE_ARRAY
        );
        // The storage group is the other site node source (#2960). Absent
        // reads as null (no group); false: posted, but not as one value.
        $postedGroup = filter_input(
            INPUT_POST,
            'storageGroupID',
            FILTER_UNSAFE_RAW
        );
        // A node list and a group together is refused on the group field.
        // false for the nodes: the field is posted, but not as an array.
        $source = NetworkScopes::siteSource(
            $postedNodes,
            $postedGroup,
            array_keys($this->_storageNodes()),
            array_keys($manager->storageGroups())
        );
        $errors = $result['errors'];
        if ('' !== $reg['error']) {
            $errors['regProfileID'] = $reg['error'];
        }
        $errors += $source['errors'];
        $values = $result['values'] + [
            'regProfileID' => $reg['id'],
            'storageNodeIDs' => $source['storageNodeIDs'],
            'storageGroupID' => $source['storageGroupID'],
            // Not DHCP data, so both modes read it. Only the value "1" turns
            // it on: absent, "on", "0" and an array all store 0.
            'bootFiles' => '1' === $read('bootFiles')
        ];
        // The rules of a site with no network (#3688). A refused row has no
        // network either, so they run only on a row that passed. edit() refuses
        // to clear the network of a menu limit.
        if ([] === $errors) {
            $errors = NetworkScopes::noNetworkErrors($values, $stored);
        }
        // A site-only scope is always stored disabled: it hands out nothing.
        // An edit has no enabled value, so the stored flag stays.
        if ($asSite && 'add' === $action) {
            $values['enabled'] = false;
        }
        if ([] === $errors) {
            try {
                if ('add' === $action) {
                    $id = $manager->add($values, $userId);
                } else {
                    $manager->edit($id, $values);
                }
            } catch (\Throwable $ex) {
                if (NetworkScopeManager::missingGroup($ex)) {
                    // The group was deleted after the form was read: the
                    // foreign key refused it, and nothing was written.
                    $errors['storageGroupID'] = 'invalid';
                } elseif ($ex instanceof \InvalidArgumentException
                    && isset(NetworkScopes::CLEAR_REFUSALS[$ex->getMessage()])
                ) {
                    // The network is in use, as edit() saw on the locked
                    // rows (#3688).
                    $errors[NetworkScopes::CLEAR_REFUSALS[$ex->getMessage()]]
                        = $ex->getMessage();
                } else {
                    // Two saves at once: the unique key refuses the second,
                    // and nothing is overwritten.
                    $field = NetworkScopeManager::duplicateField($ex);
                    if ('' === $field) {
                        throw $ex;
                    }
                    $errors[$field] = 'name' === $field
                        ? 'duplicate'
                        : 'overlaps';
                }
            }
        }
        if ([] !== $errors) {
            // One message for the toast, and one whole sentence for each
            // field, which the form shows under the field.
            $list = [];
            foreach ($errors as $field => $code) {
                $list[$field] = $this->_netScopeError($code, (string)$input['family']);
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'error' => _('Nothing was saved. Fix the values marked below.'),
                    'errors' => $list,
                    'title' => $title
                ]
            );
        }
        $audit(
            'add' === $action ? 'netscope.added' : 'netscope.changed',
            $id,
            NetworkScopes::label($values) . ' boot files '
            . ($values['bootFiles'] ? 'on' : 'off') . ' site group '
            . (null === $values['storageGroupID']
                ? 'none'
                : (int)$values['storageGroupID'])
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('Saved. The FOGNetworkServices service applies it within '
                        . '%d seconds.'),
                    $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
                ),
                'title' => $title
            ]
        );
    }
    /**
     * Whether this server can make a VLAN: it has netplan or NetworkManager.
     *
     * The root script's test (lib/common/apply-vlan.sh), as far as the web
     * user can make it without running anything: netplan needs its binary,
     * systemd-run, systemctl and /etc/netplan; NetworkManager needs nmcli
     * and a running NetworkManager (/run/NetworkManager exists only while it
     * runs). A server with an /etc/netplan directory but no netplan, or with
     * nmcli installed but NetworkManager stopped, is not supported. Without
     * either, the page shows a message and no Add button, and an add is
     * refused.
     *
     * @return bool
     */
    public static function vlanSupported()
    {
        $any = function (array $paths) {
            foreach ($paths as $p) {
                if (is_executable($p)) {
                    return true;
                }
            }
            return false;
        };
        $netplan = is_dir('/etc/netplan')
            && $any(['/usr/sbin/netplan', '/usr/bin/netplan', '/sbin/netplan'])
            && $any(['/usr/bin/systemd-run', '/bin/systemd-run'])
            && $any(['/usr/bin/systemctl', '/bin/systemctl']);
        $nm = $any(['/usr/bin/nmcli', '/bin/nmcli'])
            && is_dir('/run/NetworkManager');
        return $netplan || $nm;
    }
    /**
     * The interfaces that can carry a new VLAN: the physical ones.
     *
     * A VLAN device, or a name NetworkVlans would refuse as a parent, is left
     * out so the select offers only a value that can pass.
     *
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $devices    NetworkVlans::vlanDevices()
     *
     * @return array each: name, ipv4
     */
    public static function vlanParents(array $interfaces, array $devices)
    {
        $out = [];
        foreach ($interfaces as $if) {
            $name = (string)($if['name'] ?? '');
            if (in_array($name, $devices, true)
                || 1 !== preg_match(NetworkVlans::PARENT, $name)
            ) {
                continue;
            }
            $out[] = ['name' => $name, 'ipv4' => (array)($if['ipv4'] ?? [])];
        }
        return $out;
    }
    /**
     * Decides one VLAN request. It reads nothing and writes nothing, so a test
     * can drive every refusal.
     *
     * add: NetworkVlans::validate(). remove: the row must be confirmed, the
     * administrator must have typed the interface name exactly, the address of
     * this request must not be on the interface, and validate() runs the
     * default route and ownership rules. confirm: the row must be awaiting.
     *
     * @param string $action 'add', 'remove' or 'confirm'
     * @param array  $input  id, parent, vid, address, typed; all text
     * @param array  $rows   NetworkVlanManager::listing()
     * @param array  $env    supported (bool), interfaces, scopes, routes (the
     *                       text of /proc/net/route, null when unreadable),
     *                       vlanConfig (text), serverAddress
     *
     * @return array status (HTTP code, 200 to go ahead), errors (field =>
     *               code), values (an add), row (the row of a remove or a
     *               confirm)
     */
    public static function vlanRequest($action, array $input, array $rows, array $env)
    {
        $out = ['status' => HTTPResponseCodes::HTTP_SUCCESS, 'errors' => [], 'values' => [], 'row' => null];
        // A refusal carries the row it was about, once it is found, so the
        // audit row names the interface.
        $row = null;
        $fail = function ($errors, $status = null) use ($out, &$row) {
            $out['row'] = $row;
            $out['errors'] = $errors;
            $out['status'] = $status ?? HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY;
            return $out;
        };
        if (!in_array($action, self::VLAN_ACTIONS, true)) {
            return $fail(['action' => 'invalid'], HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $devices = NetworkVlans::vlanDevices((string)($env['vlanConfig'] ?? ''));
        $text = function ($key) use ($input) {
            return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '';
        };
        if ('add' === $action) {
            if (empty($env['supported'])) {
                return $fail(['vlans' => 'unsupported']);
            }
            $result = NetworkVlans::validate(
                'add',
                ['parent' => $text('parent'), 'vid' => $text('vid'), 'address' => $text('address')],
                (array)$env['interfaces'],
                (array)$env['scopes'],
                $rows,
                [],
                '',
                $devices
            );
            if ([] !== $result['errors']) {
                return $fail($result['errors']);
            }
            $out['values'] = $result['values'];
            return $out;
        }
        foreach ($rows as $one) {
            if ((int)$one['id'] === (int)$text('id')) {
                $row = $one;
                break;
            }
        }
        if (null === $row) {
            return $fail(['id' => 'notfound'], HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        $out['row'] = $row;
        if ('confirm' === $action) {
            if ('awaiting' !== $row['state']) {
                return $fail(['id' => 'not_awaiting']);
            }
            return $out;
        }
        // A removal is allowed on a row that is confirmed and has no removal
        // asked for. Anything else is a change that is not finished.
        if ('confirmed' !== $row['state'] || 'add' !== $row['action']) {
            return $fail(['id' => 'not_confirmed']);
        }
        $name = NetworkVlans::interfaceName($row['parent'], (int)$row['vid']);
        if ($text('typed') !== $name) {
            return $fail(['typed' => 'name_mismatch']);
        }
        // Without these two, the refusals below cannot be checked: refuse.
        if (null === $env['routes']) {
            return $fail(['vid' => 'route_unknown']);
        }
        if ('' === (string)$env['serverAddress']) {
            return $fail(['vid' => 'request_unknown']);
        }
        $result = NetworkVlans::validate(
            'remove',
            ['id' => $row['id'], 'parent' => $row['parent'], 'vid' => $row['vid']],
            (array)$env['interfaces'],
            (array)$env['scopes'],
            $rows,
            NetworkVlans::defaultRouteInterfaces((string)$env['routes']),
            (string)$env['serverAddress'],
            $devices
        );
        if ([] !== $result['errors']) {
            return $fail($result['errors']);
        }
        return $out;
    }
    /**
     * What the VLAN request checks read from this server and this request.
     *
     * @return array vlanRequest()'s $env
     */
    private function _vlanEnv()
    {
        $config = @file_get_contents(
            NetworkServiceRunner::VLAN_CONFIG_FILE,
            false,
            null,
            0,
            65536
        );
        return [
            'supported' => self::vlanSupported(),
            'interfaces' => (new NetworkServices())->interfaces(),
            'scopes' => (new NetworkScopeManager())->all(),
            'routes' => NetworkServiceRunner::defaultRoutes(),
            'vlanConfig' => false === $config ? '' : $config,
            'serverAddress' => self::vlanRequestIpv4(
                filter_input(INPUT_SERVER, 'SERVER_ADDR')
            )
        ];
    }
    /**
     * An address of this request, as the IPv4 address the interface list
     * uses. It serves both the address the request arrived on (SERVER_ADDR)
     * and the address it came from (REMOTE_ADDR).
     *
     * The interface check compares IPv4 only, so an IPv6 address gives ''
     * and a removal from an IPv6 session is refused (request_unknown).
     *
     * @param mixed $raw SERVER_ADDR or REMOTE_ADDR; null or false when the
     *                   server gives none
     *
     * @return string the IPv4 address, '' when there is none or it is not IPv4
     */
    public static function vlanRequestIpv4($raw)
    {
        $address = is_string($raw) ? $raw : '';
        // A dual-stack socket reports an IPv4 address as ::ffff:a.b.c.d.
        if (1 === preg_match('/^::ffff:([0-9]{1,3}(?:\.[0-9]{1,3}){3})$/Di', $address, $m)) {
            $address = $m[1];
        }
        return false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? ''
            : $address;
    }
    /**
     * The translated text of a VLAN request error code.
     *
     * @param string $code the code
     *
     * @return string the text
     */
    private function _netVlanError($code)
    {
        switch ($code) {
            case 'missing':
                return _('This value is required.');
            case 'invalid':
                return _('This value is not valid.');
            case 'exists':
                return _('This interface already exists.');
            case 'nointerface':
                return _('This server has no interface with this name.');
            case 'parent_too_long':
                return _('This interface name is too long to carry a VLAN.');
            case 'parent_is_vlan':
                return _('This interface is a VLAN. A VLAN cannot carry '
                    . 'another VLAN.');
            case 'network_address':
                return _('This is the network address of the subnet. Use a '
                    . 'host address.');
            case 'broadcast_address':
                return _('This is the broadcast address of the subnet. Use a '
                    . 'host address.');
            case 'overlaps_local':
                return _('This subnet overlaps a network on a local interface '
                    . 'of this server.');
            case 'overlaps_scope':
                return _('This subnet overlaps a DHCP scope.');
            case 'overlaps_vlan':
                return _('This subnet overlaps another VLAN of FOG.');
            case 'in_flight':
                return _('Another VLAN change is not finished. Wait until it '
                    . 'is confirmed or undone.');
            case 'too_many':
                return _('The most VLANs are already defined.');
            case 'not_owned':
                return _('FOG removes only a confirmed VLAN that FOG made.');
            case 'default_route':
                return _('This interface carries the default route of this '
                    . 'server.');
            case 'request_interface':
                return _('Your request arrived on this interface. Removing it '
                    . 'cuts you off from FOG.');
            case 'notfound':
                return _('This VLAN does not exist.');
            case 'name_mismatch':
                return _('The name does not match the interface. Type the '
                    . 'name exactly.');
            case 'not_confirmed':
                return _('Only a confirmed VLAN can be removed.');
            case 'not_awaiting':
                return _('This VLAN is not waiting for a confirmation.');
            case 'expired':
                return _('The time to confirm is over. The server undoes the '
                    . 'change.');
            case 'route_unknown':
                return _('The default route of this server cannot be read, so '
                    . 'the removal is refused.');
            case 'request_unknown':
                return _('The IPv4 address of this request is not known, so '
                    . 'the removal is refused. Connect over IPv4 to remove a '
                    . 'VLAN.');
            case 'unsupported':
                return _('VLANs are not supported on this system: FOG manages '
                    . 'VLANs with netplan or NetworkManager.');
        }
        return _('This value is not valid.');
    }
    /**
     * The translated state of a VLAN row.
     *
     * @param array $row state, action
     *
     * @return string
     */
    private function _vlanStateLabel(array $row)
    {
        switch ($row['state']) {
            case 'pending':
                return _('Pending');
            case 'applying':
                return _('Applying');
            case 'awaiting':
                return _('Waiting for confirmation');
            case 'confirmed':
                return 'remove' === $row['action']
                    ? _('Removal requested')
                    : _('Confirmed');
            case 'removing':
                return _('Removing');
            case 'rolledback':
                return _('Rolled back');
            case 'failed':
                return _('Failed');
            case 'removed':
                return _('Removed');
        }
        return (string)$row['state'];
    }
    /**
     * The rows of the VLANs table.
     *
     * Every value is plain: fog.network.netvlans.js escapes it.
     *
     * @param array $vlans NetworkVlanManager::listing()
     *
     * @return array
     */
    private function _vlanRows(array $vlans)
    {
        $rows = [];
        foreach ($vlans as $r) {
            $awaiting = 'awaiting' === $r['state'];
            $left = $awaiting ? 0 : null;
            if ($awaiting && null !== $r['deadline']) {
                try {
                    $left = max(
                        0,
                        (new \DateTime($r['deadline'], self::storageTimeZone()))
                            ->getTimestamp() - time()
                    );
                } catch (\Exception $ex) {
                    // Only the countdown is lost. The state and the buttons
                    // of the row do not read the deadline.
                    $left = 0;
                }
            }
            $address = (string)$r['address'];
            $rows[] = [
                'id' => (int)$r['id'],
                'name' => NetworkVlans::interfaceName($r['parent'], (int)$r['vid']),
                'parent' => (string)$r['parent'],
                'vid' => (int)$r['vid'],
                'address' => $address,
                'addressSort' => self::_addressSortKey(
                    explode('/', $address, 2)[0]
                ),
                'state' => $this->_vlanStateLabel($r),
                'action' => (string)$r['action'],
                'message' => (string)$r['message'],
                'left' => $left,
                // A stored confirmation needs no second click: the server
                // would answer that the time is over.
                'mayConfirm' => $awaiting && !$r['confirm'],
                'mayRemove' => 'confirmed' === $r['state']
                    && 'add' === $r['action']
            ];
        }
        return $rows;
    }
    /**
     * The VLANs page: the table, its buttons and the two modals. With the
     * query ?list=1 it answers the rows as JSON, for the table and its poll.
     * The list is no sub of its own, so it has the permission of the page: by
     * default a sub that starts with "get" takes settings.view only.
     *
     * Both need network.vlan, and the permission is checked again here. The
     * page only reads. A change is a request that netvlansPost() stores and
     * the root daemon applies.
     *
     * @return void
     */
    public function netvlans()
    {
        $this->title = _('VLANs');
        $e = ['Initiator', 'e'];
        $list = '1' === filter_input(INPUT_GET, 'list');
        if ($list) {
            self::checkAuthAndCSRF();
            header('Content-type: application/json');
        }
        if (Authorization::refuses('network.vlan')) {
            $text = _('You do not have permission to manage VLANs.');
            if ($list) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_FORBIDDEN,
                    ['error' => $text, 'title' => _('VLANs')]
                );
            }
            echo $this->_box(
                _('VLANs'),
                '<div class="alert alert-warning">' . $e($text) . '</div>'
            );
            return;
        }
        if ($list) {
            $vlans = (new NetworkVlanManager())->listing();
            $pending = false;
            foreach ($vlans as $r) {
                $pending = $pending || NetworkVlans::inFlight($r);
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                ['data' => $this->_vlanRows($vlans), 'pending' => $pending]
            );
        }
        $supported = self::vlanSupported();
        $body = '';
        if (!$supported) {
            $body .= '<div class="alert alert-warning">'
                . $e($this->_netVlanError('unsupported')) . '</div>';
        }
        $body .= '<p>' . $e(
            _('FOG makes a VLAN interface with its own address. FOG never '
                . 'changes the parent interface.')
        ) . '</p><p>' . $e(
            _('After the change applies, click Confirm. If you do not, the '
                . 'server undoes the change by itself.')
        ) . '</p>' . $this->_vlansTable($supported);
        $modals = $this->_vlanRemoveModal();
        if ($supported) {
            $modals .= $this->_vlanAddModal();
        }
        echo '<div id="vlans">'
            . $this->_box(_('VLANs'), $body, ['footer' => $modals])
            . '</div>';
    }
    /**
     * The line for the change that waits for Confirm, the VLANs table and
     * the buttons below it. The script loads the rows from netvlans() with
     * ?list=1.
     *
     * The line is hidden until an answer has a row to confirm. Its texts for
     * the script are data attributes, each a whole sentence.
     *
     * @param bool $supported whether FOG can add a VLAN on this system
     *
     * @return string
     */
    private function _vlansTable($supported)
    {
        $e = ['Initiator', 'e'];
        $this->headerData = [
            _('Interface'),
            _('Parent'),
            _('VLAN ID'),
            _('Address'),
            _('State'),
            _('Message'),
            _('Seconds left to confirm')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $buttons = self::makeButton(
            'vlanRemove',
            _('Remove selected'),
            'btn btn-danger float-start',
            'type="button" disabled="disabled" data-hint="'
            . $e(_('Select one confirmed VLAN')) . '"'
        );
        if ($supported) {
            $buttons .= self::makeButton(
                'vlanAdd',
                _('Add VLAN'),
                'btn btn-primary float-end',
                'type="button"'
            );
        }
        return '<div class="alert alert-warning d-none" id="vlansWaiting"'
            . ' data-add="' . $e(
                _('The new VLAN %s waits for confirmation.')
            ) . '"'
            . ' data-remove="' . $e(
                _('The removal of %s waits for confirmation.')
            ) . '"'
            . ' data-left="' . $e(_('Seconds left to confirm: %d')) . '"'
            . ' data-poll-error="' . $e(
                _('The list could not be refreshed. FOG tries again.')
            ) . '">'
            . '<div class="d-flex flex-wrap align-items-center gap-2">'
            // The seconds are outside the status, so that a screen reader
            // does not read them out each second.
            . '<span id="vlansWaitingText" role="status"></span>'
            . '<span id="vlansWaitingLeft"></span>'
            . self::makeButton(
                'vlanConfirm',
                _('Confirm'),
                'btn btn-primary',
                'type="button"'
            )
            . '</div></div>'
            . $this->process(
                12,
                'vlansTable',
                $buttons,
                'display table table-bordered table-striped',
                false
            )
            . '<div class="form-text d-none" id="vlansPollNote"></div>';
    }
    /**
     * The add modal: the form, and the red flags the checks cannot see.
     *
     * @return string the markup
     */
    private function _vlanAddModal()
    {
        $e = ['Initiator', 'e'];
        $env = $this->_vlanEnv();
        $devices = NetworkVlans::vlanDevices((string)$env['vlanConfig']);
        $options = '<option value="">' . $e(_('Choose an interface'))
            . '</option>';
        foreach (self::vlanParents($env['interfaces'], $devices) as $if) {
            $options .= '<option value="' . $e($if['name']) . '">'
                . $e(
                    $if['name'] . ([] === $if['ipv4']
                        ? ''
                        : ' (' . implode(', ', $if['ipv4']) . ')')
                ) . '</option>';
        }
        $field = function ($name, $label, $control, $help = '') use ($e) {
            return '<div class="mb-3"><label class="form-label" for="'
                . $e('vlan-' . $name) . '">' . $e($label) . '</label>'
                . $control
                . '<div class="invalid-feedback" data-field="' . $e($name)
                . '"></div>'
                . ('' !== $help
                    ? '<div class="form-text">' . $e($help) . '</div>'
                    : '')
                . '</div>';
        };
        $form = '<form id="vlan-form" autocomplete="off">'
            . '<div class="alert alert-danger">'
            . '<p><strong>' . $e(_('Check before you apply:'))
            . '</strong></p><ul>'
            . '<li>' . $e(
                _('The switch port must be a trunk that carries this VLAN.')
            ) . '</li>'
            . '<li>' . $e(
                _('An untrusted port can expose FOG to that network.')
            ) . '</li>'
            . '<li>' . $this->_vlanClientWarning(
                self::vlanRequestIpv4(filter_input(INPUT_SERVER, 'REMOTE_ADDR'))
            ) . '</li>'
            . '<li>' . $e(
                _('The native or untagged VLAN of the switch port must stay '
                    . 'the same, or the untagged traffic of this server '
                    . 'stops.')
            ) . '</li>'
            . '<li>' . $e(
                _('A DHCP scope on this interface starts serving as soon as '
                    . 'the VLAN is confirmed.')
            ) . '</li></ul><p class="mb-0">' . $e(
                _('If FOG cannot be reached on its own address after the '
                    . 'change, do nothing: the server undoes the change by '
                    . 'itself.')
            ) . '</p></div>'
            . '<div class="alert alert-danger d-none" id="vlan-error"></div>'
            . '<input type="hidden" name="action" value="add"/>'
            . $field(
                'parent',
                _('Parent interface'),
                '<select class="form-select" name="parent" id="vlan-parent">'
                . $options . '</select>'
            )
            . $field(
                'vid',
                _('VLAN ID (1 to 4094)'),
                '<input type="text" class="form-control" name="vid"'
                . ' id="vlan-vid" maxlength="4" autocomplete="off"'
                . ' spellcheck="false"/>'
            )
            . $field(
                'address',
                _('Address of FOG on the VLAN, with the prefix length'),
                '<input type="text" class="form-control" name="address"'
                . ' id="vlan-address" maxlength="18" autocomplete="off"'
                . ' spellcheck="false"/>',
                _('Example: 192.168.20.2/24')
            )
            . '</form>';
        return self::makeModal(
            'vlanModal',
            _('Add VLAN'),
            $form,
            self::makeButton(
                'vlanCancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'vlanSave',
                _('Apply'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            '',
            'default'
        );
    }
    /**
     * The red flag about the administrator's own address, escaped.
     *
     * A new subnet that holds this address sends the replies to the
     * administrator out of the new VLAN, so the confirmation cannot arrive.
     * That is a warning, not a refusal: the administrator may reach FOG
     * through a router, and the rollback covers the bad case.
     *
     * @param string $client vlanRequestIpv4() of REMOTE_ADDR, '' when unknown
     *                       or IPv6
     *
     * @return string the escaped text
     */
    private function _vlanClientWarning($client)
    {
        $e = ['Initiator', 'e'];
        if ('' === $client) {
            return $e(
                _('If the new subnet contains the address you connect from, '
                    . 'the server replies to you can leave through the new '
                    . 'VLAN and your session can drop. The change then rolls '
                    . 'back, because you cannot confirm it. Confirm from a '
                    . 'computer on another subnet.')
            );
        }
        return $e(
            sprintf(
                _('You are connected from %s. If the new subnet contains '
                    . 'this address, the server replies to you can leave '
                    . 'through the new VLAN and your session can drop. The '
                    . 'change then rolls back, because you cannot confirm '
                    . 'it. Confirm from a computer on another subnet.'),
                $client
            )
        );
    }
    /**
     * The remove modal. The administrator types the interface name.
     *
     * @return string the markup
     */
    private function _vlanRemoveModal()
    {
        $e = ['Initiator', 'e'];
        $body = '<div class="alert alert-danger d-none" id="vlan-remove-error">'
            . '</div><p>' . $e(
                _('FOG removes this interface and its address. A DHCP scope '
                    . 'on it stops serving.')
            ) . '</p><p>' . $e(_('Type the name of the interface to confirm:'))
            . ' <code id="vlan-remove-name"></code></p>'
            . '<input type="text" class="form-control" id="vlan-typed"'
            . ' maxlength="15" autocomplete="off" spellcheck="false"/>';
        return self::makeModal(
            'vlanRemoveModal',
            _('Remove VLAN'),
            $body,
            self::makeButton(
                'vlanRemoveCancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'vlanRemoveConfirm',
                _('Remove'),
                'btn btn-danger float-end',
                'type="button" disabled'
            ),
            '',
            'danger'
        );
    }
    /**
     * Requests a VLAN change: add, remove or confirm. Nothing here changes
     * the server. The row is stored, and the root daemon applies it.
     *
     * sub=netvlans on a POST resolves to network.vlan (Authorization), and
     * the permission is checked again here. The checks are in vlanRequest().
     *
     * @return void
     */
    public function netvlansPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('VLANs');

        if (Authorization::refuses('network.vlan')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to manage '
                        . 'VLANs.'),
                    'title' => $title
                ]
            );
        }
        $read = function ($name) {
            $value = filter_input(INPUT_POST, $name, FILTER_UNSAFE_RAW);
            return is_string($value) ? $value : '';
        };
        $input = [];
        foreach (['id', 'parent', 'vid', 'address', 'typed'] as $field) {
            $input[$field] = $read($field);
        }
        $action = $read('action');
        $manager = new NetworkVlanManager();
        $userId = (int)self::$FOGUser->get('id');
        $audit = function ($type, $row, $text, $outcome) {
            Audit::record(
                NetworkAuditRows::vlan($type, (array)$row, $text, $outcome)
            );
        };
        $result = self::vlanRequest(
            $action,
            $input,
            $manager->listing(),
            $this->_vlanEnv()
        );
        $errors = $result['errors'];
        $row = $result['row'];
        if ([] === $errors) {
            try {
                if ('add' === $action) {
                    $values = $result['values'];
                    $id = $manager->add($values, $userId);
                    $row = ['id' => $id, 'parent' => $values['parent'], 'vid' => $values['vid']];
                } elseif ('remove' === $action) {
                    // The row moved since it was read: say so.
                    if (!$manager->requestRemove($row['id'])) {
                        $errors['id'] = 'not_confirmed';
                    }
                } elseif (!$manager->requestConfirm($row['id'])) {
                    $errors['id'] = 'expired';
                }
            } catch (\Throwable $ex) {
                // Two adds at once: the unique key refuses the second, and
                // nothing is overwritten.
                $field = NetworkVlanManager::duplicateField($ex);
                if ('' === $field) {
                    throw $ex;
                }
                $errors[$field] = 'exists';
            }
        }
        if ([] === $errors) {
            // One row for every request: the verb, the interface, and for an
            // add its address.
            $audit(
                Audit::VLAN_REQUESTED,
                $row,
                $action . ' ' . NetworkVlans::interfaceName($row['parent'], (int)$row['vid'])
                    . ('add' === $action ? ' ' . $result['values']['address'] : ''),
                Audit::ALLOWED
            );
        }
        if ([] !== $errors) {
            $list = [];
            foreach ($errors as $field => $code) {
                $list[$field] = 'action' === $field
                    ? _('This action is not known.')
                    : $this->_netVlanError($code);
            }
            // The text of a refusal holds codes and the interface of a row
            // that exists, never a value the administrator typed.
            $audit(
                Audit::VLAN_REFUSED,
                null === $row ? [] : $row,
                (in_array($action, self::VLAN_ACTIONS, true) ? $action : 'invalid')
                . ' refused: ' . implode(
                    ', ',
                    array_map(
                        function ($field, $code) {
                            return $field . '=' . $code;
                        },
                        array_keys($errors),
                        $errors
                    )
                ),
                Audit::DENIED
            );
            // A refusal keeps the status of the decision. A row that moved
            // after it was read is a plain 422.
            $this->_jsonExit(
                [] !== $result['errors']
                    ? $result['status']
                    : HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                [
                    'error' => 'add' === $action
                        ? _('Nothing was requested. Fix the values marked below.')
                        : reset($list),
                    'errors' => $list,
                    'title' => $title
                ]
            );
        }
        $seconds = NetworkVlans::confirmSeconds(
            self::getSetting('FOG_VLAN_CONFIRM_SECONDS')
        );
        if ('confirm' === $action) {
            $msg = _('The confirmation was sent. The server keeps the change.');
        } else {
            $msg = sprintf(
                _('Requested. The FOGNetworkServices service applies it. '
                    . 'Then you have %d seconds to click Confirm.'),
                $seconds
            );
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            ['msg' => $msg, 'title' => $title]
        );
    }
    /**
     * The client the Reserve button prefills for a lease: the MAC for IPv4,
     * the DUID for IPv6, else '' so the admin types it.
     *
     * An IPv6 lease is reserved by its DUID. Kea also records a MAC for it
     * (from hwaddr), which a v6 reservation must never use: a 6-byte MAC
     * passes the DUID rule and would save a reservation that never matches.
     *
     * @param string $family 'v4' or 'v6'
     * @param string $mac    the lease's MAC, '' for none
     * @param string $duid   the lease's DUID, '' for none
     *
     * @return string
     */
    public static function leaseClient($family, $mac, $duid)
    {
        return 'v6' === $family ? $duid : $mac;
    }
    /**
     * The DHCP Leases grid's rows, as DataTables JSON.
     *
     * The sub name starts with "get", so Authorization::_subToAction() maps
     * it to view, and on a GET to settings.view. A name that did not would
     * need an Authorization override.
     *
     * @return void
     */
    public function getnetleases()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        $families = [
            'v4' => _('IPv4'),
            'v6' => _('IPv6')
        ];
        $rows = [];
        $manager = new NetworkLeaseManager();
        // The one reader that shows the leases an external DHCP server
        // pushed (engine 'import').
        $leases = $manager->listing(true);
        // What the Reserve button prefills for an IPv4 lease. On ISC DHCP a
        // lease address is inside the pool, which ISC refuses for a
        // reservation, so suggestV4() offers a free address outside it.
        $ns = new NetworkServices();
        $config = $ns->config();
        $interfaces = $ns->interfaces();
        $taken = array_column($leases, 'address');
        foreach ((new NetworkReservationManager())->all() as $r) {
            $taken[] = $r['address'];
        }
        $memo = [];
        foreach ($leases as $lease) {
            $reserveAddress = 'v4' === $lease['family']
                ? NetworkReservations::suggestV4(
                    $lease['address'],
                    $config,
                    $interfaces,
                    $taken,
                    $memo
                )
                : $lease['address'];
            $rows[] = [
                'id' => $lease['id'],
                // The grid escapes every column (fog.network.netleases.js):
                // a hostname is chosen by the DHCP client.
                'server' => $lease['server'],
                'family' => $families[$lease['family']] ?? $lease['family'],
                // v4 or v6, for the Reserve button's form.
                'familyCode' => $lease['family'],
                'address' => $lease['address'],
                'reserveAddress' => $reserveAddress,
                'client' => '' !== $lease['mac']
                    ? $lease['mac']
                    : $lease['duid'],
                // What the Reserve button prefills (leaseClient()).
                'reserveClient' => self::leaseClient(
                    $lease['family'],
                    $lease['mac'],
                    $lease['duid']
                ),
                'hostname' => $lease['hostname'],
                // Storage zone in the table; shown in the viewer's zone, as
                // the Boot PINs list does.
                'expires' => null === $lease['expires']
                    ? _('Never')
                    : self::formatTime($lease['expires'], 'Y-m-d H:i:s'),
                // The viewer's date and time format (#3154); empty for
                // "Never", which has nothing to format.
                'expires__display' => null === $lease['expires']
                    ? ''
                    : self::formatTime(
                        $lease['expires'],
                        self::displayFormat('datetime')
                    ),
                'hostID' => $lease['hostID'],
                'hostName' => $lease['hostName'],
                // 'import' for a lease an external DHCP server pushed: the
                // grid adds the "imported" badge and no Reserve button.
                'engine' => $lease['engine'],
                // A host has the MAC and this user may not see it: not a
                // lease "with no FOG host" for the toggle or Create host.
                'hostHidden' => $lease['hostHidden'],
                // What the host column shows when it has no link. A host
                // the user may not see is not "Unregistered": one has the
                // MAC, in a site this user is not in.
                'hostNote' => $lease['hostHidden']
                    ? _('Not in your sites')
                    : _('Unregistered')
            ];
        }

        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'draw' => (int)filter_input(INPUT_GET, 'draw') ?: 0,
                    // The grid lists the imported rows, so its total
                    // counts them too.
                    'recordsTotal' => $manager->total(true),
                    'recordsFiltered' => count($rows),
                    'data' => $rows
                ]
            )
        );
    }
    /**
     * The Network Topology page (#2477): which switch and port each host
     * is cabled to, with filters and an export.
     *
     * No permission override: sub=nettopology resolves to network ->
     * settings, and a GET to settings.view (Authorization::_subToAction()).
     * So do sub=getnettopology, by its 'get' prefix, and the GET download
     * sub=nettopologyexport. Every row, count and filter option is inside
     * the host site boundary (Authorization::scopedObjectWhere()).
     * Read-only: it changes nothing.
     *
     * @return void
     */
    public function nettopology()
    {
        $this->title = _('Network Topology');
        $e = ['Initiator', 'e'];
        $options = HostNetworkNeighborManager::topologyOptions(
            self::_topologyScope()
        );
        $select = function ($name, $label, array $items) use ($e) {
            $html = '<div class="col-md-3 mb-2">'
                . '<label class="form-label" for="' . $e($name) . '">'
                . $e($label) . '</label>'
                . '<select class="form-select topology-filter" id="'
                . $e($name) . '" name="' . $e($name) . '">'
                . '<option value="">' . $e(_('Any')) . '</option>';
            foreach ($items as $item) {
                $html .= '<option value="' . $e($item['value']) . '">'
                    . $e($item['label']) . '</option>';
            }
            return $html . '</select></div>';
        };
        $days = function (array $list, $text) {
            $out = [];
            foreach ($list as $n) {
                $out[] = ['value' => (string)$n, 'label' => sprintf($text, $n)];
            }
            return $out;
        };
        $filters = '<div class="row" id="topologyFilters">'
            . $select('topoSwitch', _('Switch'), $options['switches'])
            . $select('topoVlan', _('VLAN'), $options['vlans'])
            . $select('topoSpeed', _('Link speed'), $options['speeds'])
            . $select('topoGroup', _('Group'), $options['groups'])
            . $select('topoScope', _('DHCP scope'), $options['scopes'])
            . $select(
                'topoStale',
                _('Last seen'),
                $days(
                    HostNetworkNeighborManager::STALE_DAYS,
                    _('Older than %d days')
                )
            )
            . $select(
                'topoChanged',
                _('Changed'),
                $days(
                    HostNetworkNeighborManager::CHANGED_DAYS,
                    _('Changed in the last %d days')
                )
            )
            . '</div>';

        $this->headerData = self::_topologyHeaders();
        $this->attributes = array_fill(0, count($this->headerData), []);

        echo $this->_box(_('Filters'), $filters);
        echo $this->_box(
            _('Network Topology'),
            $this->process(
                12,
                'nettopology-table',
                '',
                'display table table-bordered table-striped'
            )
        );
    }
    /**
     * The Network Topology grid's rows, as DataTables JSON.
     *
     * The sub name starts with "get", so Authorization::_subToAction() maps
     * it to view, and to settings.view. The rows, both counts and every
     * filter are inside the host site boundary.
     *
     * @return void
     */
    public function getnettopology()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        $columns = (array)self::requestParam('columns', []);
        $order = [];
        foreach ((array)self::requestParam('order', []) as $pair) {
            if (!is_array($pair)) {
                continue;
            }
            $index = (int)($pair['column'] ?? -1);
            $column = $columns[$index]['data'] ?? '';
            // topology() keeps only the grid columns it knows.
            $order[] = [
                is_string($column) ? $column : '',
                (string)($pair['dir'] ?? 'asc')
            ];
        }
        $length = (int)self::requestParam('length', 10);
        if ($length < 1 || $length > FOGManagerController::MAX_ROWS) {
            $length = FOGManagerController::MAX_ROWS;
        }
        $result = HostNetworkNeighborManager::topology(
            self::_topologyFilters($_POST),
            self::_topologyScope(),
            self::_topologySearch($_POST),
            $order,
            max(0, (int)self::requestParam('start', 0)),
            $length
        );
        $rows = [];
        foreach ($result['rows'] as $r) {
            $rows[] = self::_topologyRow($r);
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'draw' => (int)self::requestParam('draw', 0),
                    'recordsTotal' => $result['total'],
                    'recordsFiltered' => $result['filtered'],
                    'data' => self::_topologyDisplay($rows),
                    '_groupable' => array_fill_keys(
                        array_keys(HostNetworkNeighborManager::topologySorts()),
                        true
                    ),
                    // The tooltip for a flagged date, as complex() sends it.
                    '_unadjustednote' => FOGManagerController::unadjustedNote()
                ],
                JSON_UNESCAPED_UNICODE
            )
        );
    }
    /**
     * Sends every Network Topology row that matches the filters and the
     * search as a CSV download.
     *
     * A GET: sub=nettopologyexport resolves to settings.view. The permission
     * is checked again here, as netprofilesexport() does. The rows are
     * inside the host site boundary and have no row cap. The switch sends
     * the LLDP text, so every cell goes through FOGPage::csvFormulaSafe().
     *
     * @return void
     */
    public function nettopologyexport()
    {
        self::is_authorized();
        if (Authorization::refuses('settings.view')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to export the '
                        . 'network topology.'),
                    'title' => _('Network Topology')
                ]
            );
        }
        $result = HostNetworkNeighborManager::topology(
            self::_topologyFilters($_GET),
            self::_topologyScope(),
            self::_topologySearch($_GET),
            [],
            0,
            -1
        );
        $keys = [
            'switch', 'port', 'hostName', 'interface', 'mac', 'portDescr',
            'vlan', 'speed', 'duplex', 'date'
        ];
        // The output buffer collapses whitespace: drop it so the file is
        // written as it is.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header(
            'Content-Disposition: attachment; filename="fog-network-topology-'
            . gmdate('Ymd-His') . '.csv"'
        );
        header('Cache-Control: private');
        $fh = fopen('php://output', 'w');
        // UTF-8 BOM so spreadsheet apps read accented characters correctly,
        // as the other CSV exports write.
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map([self::class, 'csvFormulaSafe'], self::_topologyHeaders()));
        // The date as the grid shows it. The unadjusted flag is not a
        // column: the CSV carries the value only, as the grid CSV does.
        $rows = [];
        foreach ($result['rows'] as $r) {
            $rows[] = self::_topologyRow($r);
        }
        foreach (self::_topologyDisplay($rows) as $row) {
            $line = [];
            foreach ($keys as $key) {
                $line[] = self::csvFormulaSafe((string)($row[$key] ?? ''));
            }
            fputcsv($fh, $line);
        }
        fclose($fh);
        exit;
    }
    /**
     * The Network Topology column titles, in grid order. The export writes
     * them as its header row.
     *
     * @return array
     */
    private static function _topologyHeaders()
    {
        return [
            _('Switch'),
            _('Port'),
            _('Host'),
            _('Interface'),
            _('MAC'),
            _('Port description'),
            _('VLAN'),
            _('Link speed'),
            _('Duplex'),
            _('Last seen')
        ];
    }
    /**
     * The host site boundary of the Network Topology rows.
     *
     * @return string|null null for no boundary, '1=0' for no rows
     */
    private static function _topologyScope()
    {
        return Authorization::scopedObjectWhere(
            'host',
            '`hostNetworkNeighbor`.`hnnHostID`'
        );
    }
    /**
     * The Network Topology filters from one request array, keyed as
     * topology() takes them. Empty is any.
     *
     * The grid passes the boot-sanitized $_POST and the export link the
     * boot-sanitized $_GET, never requestParam(): FOGPageManager replays
     * the last POST into $_POST on the next GET (setRequest() and
     * resetRequest()), and the grid's POST exits before that is cleared.
     * Through requestParam(), which reads POST first, the export got the
     * grid's first filters instead of the ones in its own link.
     *
     * @param array $input $_POST for the grid, $_GET for the export
     *
     * @return array
     */
    private static function _topologyFilters(array $input)
    {
        $filters = [];
        foreach (self::TOPOLOGY_FILTERS as $field => $key) {
            $value = $input[$field] ?? '';
            $filters[$key] = is_string($value) ? $value : '';
        }
        return $filters;
    }
    /**
     * The Network Topology search text. The grid posts DataTables'
     * search[value]; the export link sends search as plain text.
     *
     * @param array $input $_POST for the grid, $_GET for the export
     *
     * @return string
     */
    private static function _topologySearch(array $input)
    {
        $search = $input['search'] ?? '';
        if (is_array($search)) {
            $search = $search['value'] ?? '';
        }
        return is_string($search) ? trim($search) : '';
    }
    /**
     * One Network Topology row, as the grid and the export show it.
     *
     * Switch is HostNetworkNeighbor::switchLabel() of the row. The grid escapes
     * every column; the Host link escapes the name and casts the id.
     *
     * @param array $r one row of HostNetworkNeighborManager::topology()
     *
     * @return array
     */
    private static function _topologyRow(array $r)
    {
        // Common names, so the row can go to hasNeighbor() as it is.
        $neighbor = [
            'protocol' => $r['hnnProtocol'] ?? null,
            'chassisID' => $r['hnnChassisID'] ?? null,
            'sysName' => $r['hnnSysName'] ?? null,
            'mgmtIP' => $r['hnnMgmtIP'] ?? null,
            'portID' => $r['hnnPortID'] ?? null,
            'portDescr' => $r['hnnPortDescr'] ?? null,
            'pvid' => $r['hnnPVID'] ?? null,
            'vlans' => $r['hnnVLANs'] ?? null,
            'autoneg' => $r['hnnAutoneg'] ?? null
        ];
        return [
            'id' => (int)($r['hnnID'] ?? 0),
            'switch' => HostNetworkNeighbor::switchLabel($neighbor),
            'port' => (string)($r['hnnPortID'] ?? ''),
            'hostID' => (int)($r['hnnHostID'] ?? 0),
            'hostName' => (string)($r['hostName'] ?? ''),
            'interface' => (string)($r['hnnInterface'] ?? ''),
            'mac' => (string)($r['hnnMAC'] ?? ''),
            'portDescr' => (string)($r['hnnPortDescr'] ?? ''),
            'vlan' => HostNetworkNeighbor::vlanLabel(
                $neighbor['pvid'],
                $neighbor['vlans']
            ),
            'speed' => HostNetworkNeighbor::speedLabel($r['hnnSpeed'] ?? null),
            'duplex' => (string)($r['hnnDuplex'] ?? ''),
            'date' => (string)($r['hnnDate'] ?? '')
        ];
    }
    /**
     * The Network Topology rows with the date in the viewer's zone (#2557).
     *
     * hnnDate is stored in the storage zone, UTC past the boundary. The
     * host Network Discovery tab gets displayDates() through complex(), so
     * these rows go through the same helper: the same conversion, and the
     * same `date__unadjusted` flag on a pre-boundary value.
     *
     * @param array $rows rows of _topologyRow()
     *
     * @return array
     */
    private static function _topologyDisplay(array $rows)
    {
        return FOGManagerController::displayDates(
            $rows,
            'hostNetworkNeighbor',
            [['db' => 'hnnDate', 'dt' => 'date']]
        );
    }
    /**
     * The Network Settings page: the typed DHCP, DNS and router advertisement
     * values of this server, in a form (#2267 phase 3).
     *
     * The page does not change the server. A save validates the values and
     * stores a REQUEST (netsettingsPost()); FOGNetworkServices, the root
     * daemon, validates it again and applies it.
     *
     * No permission override: sub=netsettings resolves to network -> settings,
     * and a GET to settings.view (Authorization::_subToAction()).
     *
     * @return void
     */
    public function netsettings()
    {
        $this->title = _('Network Settings');
        $config = (new NetworkServices())->config();
        // .fognetwork carries every key the form edits, so the form shows
        // what the installer last wrote.
        $shown = NetworkSettings::currentValues($config);
        echo $this->_netSettingsView($config, $shown, [], '');
    }
    /**
     * Stores a network settings request, after validating every value.
     *
     * sub=netsettings on a POST resolves to settings.edit by the default rule
     * (Authorization::resolvePagePermission()); Authorization is unchanged.
     * The values are read as they were sent, with filter_input_array(): the
     * boot sanitizer trims every value in $_POST and strips NUL bytes, and
     * this validator refuses an edge space or a NUL instead of repairing it.
     *
     * @return void
     */
    public function netsettingsPost()
    {
        self::checkAuthAndCSRF();
        $this->title = _('Network Settings');
        $ns = new NetworkServices();
        $config = $ns->config();

        // null: no POST data. false: the filter failed. Both mean no input.
        $post = filter_input_array(INPUT_POST, FILTER_UNSAFE_RAW) ?: [];
        $input = [];
        foreach ($post as $name => $value) {
            if ('_csrf' === $name) {
                continue;
            }
            // false is an array value; the validator refuses a non-string.
            $input[$name] = is_string($value) ? $value : [];
        }
        $shown = [];
        foreach ($input as $name => $value) {
            if (is_string($value)) {
                $shown[$name] = $value;
            }
        }

        $reason = $this->_netSettingsDisabled($config);
        if ('' !== $reason) {
            echo $this->_netSettingsView($config, $shown, [], $reason);
            return;
        }
        $result = NetworkSettings::validate($input, $config, $ns->interfaces());
        if ([] !== $result['errors']) {
            echo $this->_netSettingsView($config, $shown, $result['errors'], '');
            return;
        }

        $manager = new NetworkSettingsRequestManager();
        $id = $manager->submit(
            $result['values'],
            (int)self::$FOGUser->get('id')
        );
        Audit::record(
            NetworkAuditRows::settingsRequested($id, $result['values'])
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        echo $this->_netSettingsView(
            $config,
            $result['values'],
            [],
            '',
            sprintf(
                _('Saved. The FOGNetworkServices service applies it within %d '
                    . 'seconds.'),
                $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
            )
        );
    }
    /**
     * The Network Profiles page: export the network configuration of this
     * server as one file, and import such a file with a preview (#2313).
     *
     * Its place is the Network menu, after Settings: a profile holds every
     * Network page's data, so the page sits beside them and not in one of
     * them. A GET resolves to settings.view (Authorization::_subToAction()).
     * The Import card exists only for settings.edit.
     *
     * @return void
     */
    public function netprofiles()
    {
        $this->title = _('Network Profiles');
        $e = ['Initiator', 'e'];
        $canEdit = Authorization::can('settings.edit');

        $export = '<p>' . $e(
            _('A network profile is one JSON file. It holds the Network '
                . 'Settings, the DHCP scopes, the reservations, the VLANs and '
                . 'the menu limits of this server.')
        ) . '</p><p>' . $e(
            _('The file names each object. It holds no database id, no '
                . 'password and no key. It holds no lease and no request '
                . 'queue.')
        ) . '</p><p>' . $e(
            _('The DNS Names list is not part of a profile. The VLANs are '
                . 'in the file only if you may manage VLANs.')
        ) . '</p>'
            . '<a id="profileExport" class="btn btn-primary float-end" '
            . 'href="' . $e('?node=network&sub=netprofilesexport') . '">'
            . $e(_('Download profile')) . '</a><div class="clearfix"></div>';

        $import = '';
        if ($canEdit) {
            $import = '<p>' . $e(
                _('To restore a profile, import the file you exported '
                    . 'earlier. Choose the file and click Preview. Nothing '
                    . 'is written until you click Apply.')
            ) . '</p><p>' . $e(
                _('The import never deletes. A scope, reservation, VLAN or '
                    . 'menu limit that the file does not hold stays on this '
                    . 'server.')
            ) . '</p><p>' . $e(
                _('The import checks each object like the page of that '
                    . 'object does. You need network.vlan for the VLANs and '
                    . 'ipxe.edit for the menu limits.')
            ) . '</p><p>' . $e(
                _('A VLAN in the file is requested, not made. The service '
                    . 'applies it, and you confirm it on the VLANs page.')
            ) . '</p>'
                . '<form id="profile-form" enctype="multipart/form-data">'
                . '<div class="input-group mb-3">'
                . '<label class="btn btn-info" for="profile-file">'
                . $e(_('Browse'))
                . '<input type="file" class="d-none" id="profile-file" '
                . 'name="file" accept=".json,application/json"></label>'
                . '<input type="text" class="form-control filedisp" '
                . 'readonly="readonly" placeholder="'
                . $e(_('Choose a profile file')) . '"></div></form>'
                . '<div id="profile-result"></div>'
                . self::makeButton(
                    'profileApply',
                    _('Apply'),
                    'btn btn-primary float-end d-none',
                    'type="button"'
                )
                . self::makeButton(
                    'profilePreview',
                    _('Preview'),
                    'btn btn-primary float-end',
                    'type="button"'
                ) . '<div class="clearfix"></div>';
        }
        echo '<div id="profiles">'
            . $this->_box(_('Export'), $export)
            . ('' === $import ? '' : $this->_box(_('Import'), $import))
            . '</div>';
    }
    /**
     * Sends the profile of this server as a JSON download.
     *
     * A GET: sub=netprofilesexport resolves to settings.view. The permission
     * is checked again here. The VLAN section is in the file only for
     * network.vlan, and the file says so when it is left out.
     *
     * @return void
     */
    public function netprofilesexport()
    {
        self::is_authorized();
        if (Authorization::refuses('settings.view')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to export the '
                        . 'network profile.'),
                    'title' => _('Network Profiles')
                ]
            );
        }
        $doc = NetworkProfiles::export(
            $this->_profileState(false),
            [
                'settings' => true,
                'vlans' => Authorization::can('network.vlan')
            ],
            gmdate('Y-m-d\TH:i:s\Z'),
            (string)FOG_VERSION
        );
        $text = NetworkProfiles::encode($doc);
        // The output buffer collapses whitespace: drop it so the file is
        // written as it is.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        header(
            'Content-Disposition: attachment; filename="fog-network-profile-'
            . gmdate('Ymd-His') . '.json"'
        );
        header('Cache-Control: private');
        header('Content-Length: ' . strlen($text));
        echo $text;
        exit;
    }
    /**
     * Previews or applies an uploaded network profile.
     *
     * sub=netprofiles on a POST resolves to settings.edit by the default rule
     * (Authorization::resolvePagePermission()), and the permission is checked
     * again here. Each section needs its own permission too: network.vlan for
     * the VLANs and ipxe.edit for the menu limits, as the pages of those
     * objects need. A section the user may not import is refused, never
     * written.
     *
     * The page posts the same file for both actions. Apply computes the
     * preview again from the posted file and writes that: the preview of an
     * earlier request is never trusted. The digest says which file the
     * administrator previewed, so a different file is not applied by mistake.
     *
     * @return void
     */
    public function netprofilesPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Network Profile');

        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to import a '
                        . 'network profile.'),
                    'title' => $title
                ]
            );
        }
        $action = filter_input(INPUT_POST, 'action', FILTER_UNSAFE_RAW);
        if (!in_array($action, ['preview', 'apply'], true)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['error' => _('This action is not known.'), 'title' => $title]
            );
        }
        // The upload is read like every other import: the same type check and
        // the same upload errors.
        $serverFault = false;
        try {
            if (!isset($_FILES['file']['name'])
                || !is_string($_FILES['file']['name'])
            ) {
                throw new \Exception(_('Choose a profile file.'));
            }
            list($fh) = $this->openImportUpload($serverFault);
            $text = (string)stream_get_contents(
                $fh,
                NetworkProfiles::MAX_BYTES + 1
            );
            fclose($fh);
        } catch (\Exception $e) {
            list($code, $body) = self::importFailure($e, $serverFault);
            $body['title'] = $title;
            $this->_jsonExit($code, $body);
        }
        $parsed = NetworkProfiles::parse($text);
        if ('' !== $parsed['error']) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => $this->_netProfileFileError(
                        $parsed['error'],
                        $parsed['section']
                    ),
                    'title' => $title
                ]
            );
        }
        $digest = hash('sha256', $text);
        if ('apply' === $action) {
            $given = filter_input(INPUT_POST, 'digest', FILTER_UNSAFE_RAW);
            if (!is_string($given) || !hash_equals($digest, $given)) {
                $this->_jsonExit(
                    HTTPResponseCodes::HTTP_CONFLICT,
                    [
                        'error' => _('This is not the file you previewed. '
                            . 'Preview it again.'),
                        'title' => $title
                    ]
                );
            }
        }
        $state = $this->_profileState(true);
        $env = $this->_vlanEnv();
        $plan = NetworkProfiles::preview(
            $parsed['doc'],
            $state,
            [
                'settings' => true,
                'scopes' => true,
                'reservations' => true,
                'vlans' => Authorization::can('network.vlan'),
                'menuLimits' => Authorization::can('ipxe.edit')
            ],
            function (array $input, array $rows) use ($env) {
                return self::vlanRequest('add', $input, $rows, $env);
            }
        );
        $counts = $plan['counts'];
        if ('preview' === $action) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'msg' => sprintf(
                        _('Preview: %d to add, %d to change, %d the same, '
                            . '%d refused. Nothing is written yet.'),
                        $counts['add'],
                        $counts['change'],
                        $counts['same'],
                        $counts['refused']
                    ),
                    'title' => $title,
                    'digest' => $digest,
                    'writes' => $counts['add'] + $counts['change'],
                    'html' => $this->_netProfileHtml($plan, null)
                ]
            );
        }

        $result = NetworkProfiles::apply(
            $plan,
            new NetworkProfileDbWriter((int)self::$FOGUser->get('id'))
        );
        $total = ['add' => 0, 'change' => 0, 'same' => 0, 'refused' => 0, 'failed' => 0];
        $parts = [];
        foreach ($result['sections'] as $name => $count) {
            foreach ($count as $key => $n) {
                $total[$key] += $n;
            }
            $parts[] = $name . ' ' . $count['add'] . '/' . $count['change']
                . '/' . $count['same'] . '/' . $count['refused'] . '/'
                . $count['failed'];
        }
        // One row for the import: the counts of each section, as
        // added/changed/same/refused/failed. Each object has its own row too,
        // written by the writer the way its page writes it.
        Audit::record(
            [
                'type' => 'netprofile.imported',
                'subjectType' => 'setting',
                'subjectID' => 0,
                'subjectLabel' => 'network profile',
                'permission' => 'settings.edit',
                'affectedCount' => $total['add'] + $total['change'],
                'text' => mb_substr(implode('; ', $parts), 0, Audit::MAX_DETAIL),
                'renderable' => 1
            ]
        );
        $every = (int)self::getSetting('FOGNETSERVICESSLEEPTIME');
        $msg = sprintf(
            _('Imported: %d added, %d changed, %d the same, %d refused, %d '
                . 'failed. The FOGNetworkServices service applies it within '
                . '%d seconds.'),
            $total['add'],
            $total['change'],
            $total['same'],
            $total['refused'],
            $total['failed'],
            $every > 0 ? $every : NetworkServiceRunner::$sleepdefault
        );
        if ($result['sections']['vlans']['add'] > 0) {
            $msg .= ' ' . _('Confirm each new VLAN on the VLANs page after '
                . 'the service applies it.');
        }
        $body = [
            'title' => $title,
            'html' => $this->_netProfileHtml($plan, $result)
        ];
        $body[$total['failed'] > 0 ? 'warning' : 'msg'] = $msg;
        $this->_jsonExit(HTTPResponseCodes::HTTP_SUCCESS, $body);
    }
    /**
     * What the profile reads from this server.
     *
     * @param bool $forImport true to add the reasons the pages cannot save
     *                        (the checks of the import)
     *
     * @return array NetworkProfiles::export() and preview() $state
     */
    private function _profileState($forImport)
    {
        $ns = new NetworkServices();
        $config = $ns->config();
        $scopes = new NetworkScopeManager();
        // id => name, for the profile document.
        // array_map keeps the ids as keys; array_column would renumber them.
        $names = function ($row) {
            return $row['name'];
        };
        $profiles = array_map($names, $this->_regProfiles());
        $storageNodes = array_map($names, $this->_storageNodes());
        $menus = $scopes->menuNames();
        $managed = $scopes->managedMenus();
        $state = [
            'config' => $config,
            'interfaces' => $ns->interfaces(),
            'scopes' => $scopes->all(),
            'reservations' => (new NetworkReservationManager())->all(),
            'vlans' => (new NetworkVlanManager())->listing(),
            'regProfiles' => $profiles,
            'storageNodes' => $storageNodes,
            'storageGroups' => $scopes->storageGroups(),
            'menus' => $menus,
            'managedMenus' => $managed,
            'menuPairs' => $scopes->menuPairs(),
            'disabled' => []
        ];
        if ($forImport) {
            $state['disabled'] = [
                'settings' => $this->_netSettingsDisabled($config),
                'scopes' => $this->_scopesDisabled($config),
                'reservations' => $this->_reservationsDisabled($config)
            ];
            // A server that hands out no addresses takes the scopes of a
            // profile as site-only scopes (NetworkProfiles::_scopes()).
            $state['siteOnly'] = '' !== $this->_scopesSiteReason($config);
        }
        return $state;
    }
    /**
     * The translated name of each section of a profile.
     *
     * @return array section => name
     */
    private function _netProfileSectionNames()
    {
        return [
            'settings' => _('Network Settings'),
            'vlans' => _('VLANs'),
            'scopes' => _('DHCP Scopes'),
            'reservations' => _('Reservations'),
            'menuLimits' => _('Menu limits')
        ];
    }
    /**
     * The sentence for a file the import cannot read.
     *
     * @param string $code    NetworkProfiles::parse() error
     * @param string $section the section it names
     *
     * @return string
     */
    private function _netProfileFileError($code, $section)
    {
        // The name the page shows for the section, not its key in the file.
        $section = $this->_netProfileSectionNames()[$section] ?? $section;
        switch ($code) {
            case 'too_large':
                return sprintf(
                    _('The file is too large. The most is %d bytes.'),
                    NetworkProfiles::MAX_BYTES
                );
            case 'not_profile':
                return _('This file is not a FOG network profile.');
            case 'bad_version':
                return sprintf(
                    _('This profile has a version that this server does not '
                        . 'read. It reads version %d.'),
                    NetworkProfiles::VERSION
                );
            case 'bad_section':
                return sprintf(
                    _('The %s section of the file has the wrong shape.'),
                    $section
                );
            case 'too_many':
                return sprintf(
                    _('The %s section of the file holds too many objects.'),
                    $section
                );
        }
        return _('This file is not valid JSON.');
    }
    /**
     * The sentence for a reason an object is refused.
     *
     * @param string $section the section
     * @param array  $item    the preview item
     * @param array  $error   field, code, text
     *
     * @return string
     */
    private function _netProfileReason($section, array $item, array $error)
    {
        $code = $error['code'];
        $field = $error['field'];
        switch ($code) {
            case 'permission':
                return _('You do not have permission to import this section.');
            case 'disabled':
                return (string)$error['text'];
            case 'duplicate_in_document':
                return _('This object is in the file twice.');
            case 'missing_reference':
                if ('regProfile' === $field) {
                    return _('No registration profile on this server has '
                        . 'this name.');
                }
                if ('storageNodes' === $field) {
                    return _('No storage node on this server has this name.');
                }
                if ('storageGroup' === $field) {
                    return _('No storage group on this server has this name.');
                }
                return 'menu' === $field
                    ? _('No menu entry on this server has this name.')
                    : _('No scope has this name.');
            case 'ambiguous':
                return _('More than one object on this server has this name.');
            case 'managed':
                return _('A registration profile manages the networks of '
                    . 'this menu entry.');
            case 'vlan_exists':
                return _('This VLAN exists or is in flight. The import never '
                    . 'changes a VLAN.');
            case 'no_network':
                return _('This scope has no network, so it cannot limit a '
                    . 'menu entry.');
        }
        if ('*' === $field && 'unknown_key' === $code) {
            return _('The file has a field that this version does not know.');
        }
        switch ($section) {
            case 'scopes':
                return $this->_netScopeError($code);
            case 'reservations':
                return $this->_netReservationError(
                    $code,
                    'address' === $field ? (array)($item['op']['detail'] ?? []) : []
                );
            case 'vlans':
                return $this->_netVlanError($code);
        }
        return $this->_netSettingsError($code);
    }
    /**
     * The preview, and the result of an apply, as markup.
     *
     * Every value of the file goes through Initiator::e(): it is text from an
     * upload.
     *
     * @param array      $plan   NetworkProfiles::preview()
     * @param array|null $result NetworkProfiles::apply(), null for a preview
     *
     * @return string
     */
    private function _netProfileHtml(array $plan, $result)
    {
        $e = ['Initiator', 'e'];
        $names = $this->_netProfileSectionNames();
        $badges = [
            'add' => ['bg-success', _('Add')],
            'change' => ['bg-warning text-dark', _('Change')],
            'same' => ['bg-secondary', _('Same')],
            'refused' => ['bg-danger', _('Refused')]
        ];
        $out = '<p>' . $e(
            _('The import never deletes. An object that the file does not '
                . 'hold stays on this server.')
        ) . '</p>';
        foreach ($plan['sections'] as $section => $items) {
            if ([] === $items) {
                continue;
            }
            $rows = '';
            foreach ($items as $item) {
                $detail = '';
                foreach ($item['changes'] as $change) {
                    $detail .= '<div>' . $e($change['field']) . ': <del>'
                        . $e('' === $change['old'] ? '-' : $change['old'])
                        . '</del> &rarr; <ins>'
                        . $e('' === $change['new'] ? '-' : $change['new'])
                        . '</ins></div>';
                }
                foreach ($item['errors'] as $error) {
                    $detail .= '<div class="text-danger">'
                        . ('' === $error['field'] || '*' === $error['field']
                            ? ''
                            : $e($error['field']) . ': ')
                        . $e($this->_netProfileReason($section, $item, $error))
                        . '</div>';
                }
                foreach ((array)($item['notes'] ?? []) as $note) {
                    $detail .= '<div class="text-warning">'
                        . $e(
                            'limits_hide_others' === $note
                                ? _('This entry will stop showing on networks '
                                    . 'other than its limited ones.')
                                : ''
                        ) . '</div>';
                }
                $rows .= '<tr><td><span class="badge '
                    . $badges[$item['status']][0] . '">'
                    . $e($badges[$item['status']][1]) . '</span></td><td>'
                    . $e($item['label']) . '</td><td>' . $detail
                    . '</td></tr>';
            }
            $out .= '<h5>' . $e($names[$section]) . '</h5>'
                . '<div class="table-responsive">'
                . '<table class="table table-sm table-striped align-middle">'
                . '<thead><tr><th>' . $e(_('Result')) . '</th><th>'
                . $e(_('Object')) . '</th><th>' . $e(_('Detail'))
                . '</th></tr></thead><tbody>' . $rows
                . '</tbody></table></div>';
        }
        if (null !== $result && [] !== $result['failed']) {
            $out .= '<div class="alert alert-danger"><p>' . $e(
                _('These objects were not written. Preview the file again '
                    . 'to see why.')
            ) . '</p><ul class="mb-0">';
            foreach ($result['failed'] as $one) {
                $out .= '<li>' . $e($names[$one['section']] . ': '
                    . $one['label']) . '</li>';
            }
            $out .= '</ul></div>';
        }
        return $out;
    }
    /**
     * Why the Network Settings form cannot be used on this server.
     *
     * @param array $config the installer's network settings
     *
     * @return string the translated reason, '' when the form can be used
     */
    private function _netSettingsDisabled(array $config)
    {
        // The "no settings" and "not master" reasons are the scope page's
        // hard block; read them from there so the two pages cannot drift.
        if ([] === $config) {
            return $this->_scopesDisabled($config);
        }
        $code = NetworkSettings::unavailable($config);
        if ('' !== $code) {
            return $this->_netSettingsError($code);
        }
        return $this->_scopesDisabled($config);
    }
    /**
     * Whether this machine is an enabled master storage node. The test
     * FOGService::checkIfNodeMaster() makes for the daemons, with the
     * machine's addresses read from the interface table.
     *
     * @return bool
     */
    private function _netIsMasterNode()
    {
        // This machine's own addresses, from the kernel's interface table.
        // getIPAddress() would run /sbin/ip from the web user.
        $own = [];
        foreach ((new NetworkServices())->interfaces() as $if) {
            foreach (array_merge($if['ipv4'], $if['ipv6']) as $cidr) {
                $own[] = self::canonicalIP(explode('/', $cidr, 2)[0]);
            }
        }
        $ids = Route::getIds(
            'storagenode',
            [
                'isMaster' => 1,
                'isEnabled' => 1
            ]
        );
        foreach ($ids as $id) {
            $ip = Route::getIds('storagenode', ['id' => $id], 'ip');
            $ip = self::canonicalIP(
                self::resolveHostname((string)array_shift($ip))
            );
            if (in_array($ip, $own, true)) {
                return true;
            }
        }
        return false;
    }
    /**
     * The translated text of a NetworkSettings error code.
     *
     * @param string $code the code
     *
     * @return string the text
     */
    private function _netSettingsError($code)
    {
        switch ($code) {
            case 'dhcp_not_managed':
                return _('FOG does not manage DHCP on this server.');
            case 'engine_unknown':
                return _('FOG does not know the DHCP engine of this server.');
            case 'not_editable':
                return _('This setting cannot be changed for this DHCP engine.');
            case 'unknown_key':
                return _('This setting does not exist.');
            case 'missing':
                return _('This value is missing.');
            case 'too_long':
                return _('This value is too long.');
            case 'bad_chars':
                return _('This value has a character that is not allowed.');
            case 'required':
                return _('This value is required.');
            case 'range_order':
                return _('The end of the range is before the start.');
            case 'outside_subnet':
                return _('This address is outside the subnet of the FOG '
                    . 'interface.');
            case 'subnet_unknown':
                return _('The subnet of the FOG interface is not known.');
            case 'v6_range_pair':
                return _('Give both ends of the IPv6 range, or neither.');
            case 'stateless_and_range':
                return _('Stateless DHCPv6 and an IPv6 range cannot be used '
                    . 'together.');
            case 'ra_needs_pool':
                return _('Router advertisements need an IPv6 range or '
                    . 'stateless DHCPv6.');
            case 'domain_needs_dns':
                return _('The local domain needs FOG DNS to be on.');
            case 'slaac_needs_pool':
                return _('SLAAC needs an IPv6 range.');
            case 'slaac_needs_ra':
                return _('SLAAC needs router advertisements to be on.');
            case 'slaac_and_stateless':
                return _('SLAAC cannot be used with stateless DHCPv6.');
            case 'boot_only_needs_pool':
                return _('DHCPv6 addresses for network boot clients only '
                    . 'need an IPv6 range.');
            case 'boot_only_and_stateless':
                return _('DHCPv6 addresses for network boot clients only '
                    . 'cannot be used with stateless DHCPv6.');
            case 'boot_only_needs_slaac':
                return _('DHCPv6 addresses for network boot clients only '
                    . 'need SLAAC when router advertisements are on.');
        }
        return _('This value is not valid.');
    }
    /**
     * The label of a Network Settings field.
     *
     * @param string $key the key
     *
     * @return string the label
     */
    private function _netSettingsLabel($key)
    {
        switch ($key) {
            case 'DHCP_range_start':
                return _('DHCP range start (IPv4)');
            case 'DHCP_range_end':
                return _('DHCP range end (IPv4)');
            case 'DHCP_router':
                return _('Router (IPv4)');
            case 'DHCP_dns_server_ip':
                return _('DNS servers for DHCP clients (IPv4, separated by commas, up to 4)');
            case 'DHCP_lease_time':
                return _('Lease time (seconds, 300 to 2592000, empty for the default)');
            case 'DHCP_ntp_servers':
                return _('NTP servers for DHCP clients (IPv4, separated by commas, up to 4)');
            case 'DHCP_domain_search':
                return _('Domain search list for DHCP clients (separated by commas, up to 6)');
            case 'DHCP6_slaac':
                return _('SLAAC (the A flag in router advertisements)');
            case 'DHCP6_boot_only':
                return _('DHCPv6 addresses for network boot clients only');
            case 'DHCP6_range_start':
                return _('DHCPv6 range start (IPv6)');
            case 'DHCP6_range_end':
                return _('DHCPv6 range end (IPv6)');
            case 'DHCP6_dns':
                return _('DHCPv6 DNS servers (IPv6, separated by commas)');
            case 'DHCP6_stateless':
                return _('Stateless DHCPv6');
            case 'DHCP6_ra':
                return _('IPv6 router advertisements');
            case 'DHCP_dnsmasq_dns':
                return _('FOG DNS (dnsmasq)');
            case 'DHCP_dnsmasq_domain':
                return _('Local domain');
        }
        return (string)$key;
    }
    /**
     * When a Network Settings field applies, and when it must be filled.
     *
     * The rules follow NetworkSettings::validate(). Every field still posts,
     * because the server wants each editable key. A field that holds a value
     * the server may refuse stays on the screen, so its error can be seen and
     * the value cleared.
     *
     * @param string $key  the field
     * @param array  $keys the keys this engine lets the form edit
     *
     * @return string attribute text, '' for a field with no rule
     */
    private function _netSettingsWhen($key, array $keys)
    {
        $set = ['not' => ['']];
        $show = [];
        $require = [];
        switch ($key) {
            case 'DHCP6_range_start':
            case 'DHCP6_range_end':
                $other = 'DHCP6_range_start' === $key
                    ? 'DHCP6_range_end'
                    : 'DHCP6_range_start';
                $require = [
                    [$other => $set],
                    ['DHCP6_slaac' => ['yes']],
                    ['DHCP6_boot_only' => ['yes']]
                ];
                break;
            case 'DHCP6_ra':
                $show = [
                    ['DHCP6_range_start' => $set, 'DHCP6_range_end' => $set],
                    ['DHCP6_stateless' => ['yes']],
                    ['DHCP6_ra' => $set]
                ];
                $require = [['DHCP6_slaac' => ['yes']]];
                break;
            case 'DHCP6_slaac':
                $show = [
                    [
                        'DHCP6_stateless' => [''],
                        'DHCP6_range_start' => $set,
                        'DHCP6_ra' => $set
                    ],
                    ['DHCP6_slaac' => ['yes']]
                ];
                break;
            case 'DHCP6_boot_only':
                $show = [
                    ['DHCP6_stateless' => [''], 'DHCP6_range_start' => $set],
                    ['DHCP6_boot_only' => ['yes']]
                ];
                break;
            case 'DHCP6_stateless':
                $show = [
                    ['DHCP6_range_start' => [''], 'DHCP6_range_end' => ['']],
                    ['DHCP6_stateless' => ['yes']]
                ];
                break;
            case 'DHCP_dnsmasq_domain':
                $show = [
                    ['DHCP_dnsmasq_dns' => ['yes']],
                    ['DHCP_dnsmasq_domain' => $set]
                ];
                break;
        }
        // A rule with a controller that is not on the page does nothing. A
        // field this engine does not have counts as empty.
        $onPage = function (array $sets) use ($keys) {
            $out = [];
            foreach ($sets as $all) {
                $rule = [];
                foreach ($all as $name => $accept) {
                    if (in_array($name, $keys, true)) {
                        $rule['ns-' . $name] = $accept;
                    } elseif ([''] !== $accept) {
                        continue 2;
                    }
                }
                if ($rule) {
                    $out[] = $rule;
                }
            }
            return $out;
        };
        return self::fieldWhen($onPage($show), $onPage($require));
    }
    /**
     * One form row of the Network Settings page.
     *
     * @param string $key      the key
     * @param string $value    what the field shows
     * @param string $error    the translated error, '' for none
     * @param bool   $disabled whether the field is disabled
     * @param string $rules    the attribute text from _netSettingsWhen()
     *
     * @return string the row
     */
    private function _netSettingsRow($key, $value, $error, $disabled, $rules = '')
    {
        $type = NetworkSettings::FIELDS[$key];
        $id = 'ns-' . $key;
        $attrs = ' class="form-control' . ('' !== $error ? ' is-invalid' : '')
            . '" name="' . \Initiator::e($key) . '" id="' . \Initiator::e($id)
            . '"' . ($disabled ? ' disabled' : '') . $rules;
        if (isset(NetworkSettings::ENUMS[$type])) {
            // The values come from the validator's list; this only names
            // them. A value with no label here shows as itself.
            $labels = [
                'yesno' => ['yes' => _('Yes'), '' => _('No')],
                'ra' => [
                    '' => _('Off'),
                    'prefix' => _('Prefix only'),
                    'router' => _('Prefix and router')
                ]
            ][$type];
            $field = '<select' . str_replace('form-control', 'form-select', $attrs)
                . '>';
            foreach (NetworkSettings::ENUMS[$type] as $optValue) {
                $optValue = (string)$optValue;
                $field .= '<option value="' . \Initiator::e($optValue) . '"'
                    . ($optValue === $value ? ' selected' : '') . '>'
                    . \Initiator::e($labels[$optValue] ?? $optValue)
                    . '</option>';
            }
            $field .= '</select>';
        } else {
            $field = '<input type="text"' . $attrs . ' value="'
                . \Initiator::e($value) . '" maxlength="'
                . NetworkSettings::MAX_LENGTH . '" autocomplete="off"'
                . ' spellcheck="false"/>';
        }
        return '<div class="row mb-3"><label class="col-sm-4 col-form-label" '
            . 'for="' . \Initiator::e($id) . '">'
            . \Initiator::e($this->_netSettingsLabel($key)) . '</label>'
            . '<div class="col-sm-8">' . $field
            . ('' !== $error
                ? '<div class="invalid-feedback d-block">'
                    . \Initiator::e($error) . '</div>'
                : '')
            . ('DHCP6_boot_only' === $key
                ? '<div class="form-text">' . \Initiator::e(_('Only iPXE and '
                    . 'UEFI PXE clients get a DHCPv6 address. Other clients '
                    . 'use SLAAC, so the router must send both the M and A '
                    . 'flags. FOS needs an init from 2026-11-30 or later to '
                    . 'fall back to SLAAC.')) . '</div>'
                : '')
            . '</div></div>';
    }
    /**
     * The Network Settings page, as a string.
     *
     * @param array  $config the installer's network settings
     * @param array  $shown  key => the text each field shows
     * @param array  $errors NetworkSettings::validate() errors
     * @param string $reason why the form is disabled, '' when it is not
     * @param string $saved  the message after a save, '' for none
     *
     * @return string the page body
     */
    private function _netSettingsView(
        array $config,
        array $shown,
        array $errors,
        $reason,
        $saved = ''
    ) {
        $e = ['Initiator', 'e'];
        $out = '';
        if ('' !== $saved) {
            $out .= '<div class="alert alert-success">' . $e($saved) . '</div>';
        }
        // The form is "disabled" when it is shown and cannot be sent.
        if ('' === $reason) {
            $reason = $this->_netSettingsDisabled($config);
        }
        $keys = NetworkSettings::editableKeys($config);

        // An error with no field to sit under: a key nobody may edit.
        $loose = '';
        foreach ($errors as $key => $code) {
            if (!in_array($key, $keys, true)) {
                $loose .= '<li>' . $e($this->_netSettingsError($code)) . '</li>';
            }
        }
        if ('' !== $loose) {
            $out .= '<div class="alert alert-danger"><ul class="mb-0">'
                . $loose . '</ul></div>';
        }
        if ([] !== $errors) {
            $out .= '<div class="alert alert-danger">'
                . $e(_('Nothing was saved. Fix the values marked below.'))
                . '</div>';
        }
        if ('' !== $reason) {
            $out .= '<div class="alert alert-warning">' . $e($reason)
                . '</div>';
        }

        // What the installer owns. Read-only.
        $read = '<dl class="row mb-0">';
        foreach ([
            'DHCP_engine' => _('DHCP engine'),
            'DHCP_enabled' => _('FOG manages DHCP'),
            'NET_interface' => _('FOG interface')
        ] as $key => $label) {
            $text = (string)($config[$key] ?? '');
            if ('DHCP_enabled' === $key) {
                $text = 'yes' === $text ? _('Yes') : _('No');
            }
            $read .= '<dt class="col-sm-4">' . $e($label) . '</dt>'
                . '<dd class="col-sm-8"><code>' . $e($text) . '</code></dd>';
        }
        $read .= '</dl><p class="form-text mt-2 mb-0">'
            . $e(_('Change these with the installer.')) . '</p>';
        $out .= $this->_box(_('Set by the installer'), $read);

        if ([] !== $keys) {
            $maySave = self::mayPost('network', 'netsettings');
            $disabled = '' !== $reason;
            $rows = '';
            foreach ($keys as $key) {
                $rows .= $this->_netSettingsRow(
                    $key,
                    (string)($shown[$key] ?? ''),
                    isset($errors[$key])
                        ? $this->_netSettingsError($errors[$key])
                        : '',
                    $disabled || !$maySave,
                    $this->_netSettingsWhen($key, $keys)
                );
            }
            // The id is what js/fog/network/fog.network.netsettings.js submits.
            $form = '<form id="netsettings-form" method="post" action="'
                . $e('?node=network&sub=netsettings') . '">'
                . '<input type="hidden" name="_csrf" value="'
                . $e(CSRF::token()) . '"/>'
                . $rows
                . '<p class="form-text">' . $e(
                    _('Saving stores a request. The FOGNetworkServices service '
                        . 'checks it again and applies it.')
                ) . '</p>'
                . ($maySave
                    ? '<button type="submit" class="btn btn-primary float-end"'
                    . ($disabled ? ' disabled' : '') . '>' . $e(_('Save'))
                    . '</button>'
                    : '')
                . '<div class="clearfix"></div></form>';
            $out .= $this->_box(_('Network Settings'), $form);
        }

        $manager = new NetworkSettingsRequestManager();
        $active = $manager->active();
        if (null !== $active) {
            $out .= '<div class="alert alert-info">' . $e(
                sprintf(
                    _('Request %d is %s. It was made %s.'),
                    $active['id'],
                    $this->_netStateLabel($active['state']),
                    self::formatTime($active['requestedAt'], self::displayFormat('datetime'))
                )
            ) . '</div>';
        }
        $rows = '';
        foreach ($manager->history() as $r) {
            $rows .= '<tr>'
                . self::_orderedCell(
                    $e(self::formatTime($r['requestedAt'], self::displayFormat('datetime'))),
                    $r['requestedAt']
                )
                . '<td>' . $e('' !== $r['by'] ? $r['by'] : _('Unknown'))
                . '</td>'
                . '<td>' . $e($this->_netStateLabel($r['state'])) . '</td>'
                . '<td>' . $e($r['message']) . '</td>'
                . self::_orderedCell(
                    null === $r['doneAt']
                        ? '&mdash;'
                        : $e(self::formatTime($r['doneAt'], self::displayFormat('datetime'))),
                    (string)$r['doneAt']
                )
                . '</tr>';
        }
        $out .= $this->_box(
            _('Recent requests'),
            self::listTable(
                'netsettingsRequestsTable',
                [
                    _('Requested'),
                    _('By'),
                    _('State'),
                    _('Message'),
                    _('Done')
                ],
                $rows
            )
        );
        return $out;
    }
    /**
     * The translated name of a request state.
     *
     * @param string $state the state
     *
     * @return string the name; an unknown state is returned as it is
     */
    private function _netStateLabel($state)
    {
        switch ($state) {
            case 'pending':
                return _('Pending');
            case 'applying':
                return _('Applying');
            case 'applied':
                return _('Applied');
            case 'failed':
                return _('Failed');
            case 'superseded':
                return _('Superseded');
        }
        return (string)$state;
    }
}
