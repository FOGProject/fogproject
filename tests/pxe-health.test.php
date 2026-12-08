<?php
/**
 * The PXE Health checks and their wiring.
 *
 * #2267. PxeHealth::checks() and PxeHealth::summary() are pure, so every
 * status rule runs here with plain arrays: the services, the TFTP root, the
 * four boot files (and the one the installer has not recorded), default.ipxe,
 * the iPXE menu, the FOS files, the certificate days, and the summary
 * precedence. The wiring half reads the page and the menus, runs the page's
 * file probe on a temporary tree, and checks that a Network Settings save
 * keeps the boot file names.
 *
 * Usage: php tests/pxe-health.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Net\NetworkServices;
use FOG\Net\NetworkSettings;
use FOG\Net\PxeHealth as P;
use FOG\Service\NetworkServiceRunner as R;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/PxeHealth.php';

FogTestHarness::boot('pxe-health');
FogTestHarness::fakeDb();

$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web/src/';

/**
 * One row of the result, by its key.
 *
 * @param array  $in  the input
 * @param string $key the key
 *
 * @return array|null the row
 */
$row = function (array $in, $key) {
    foreach (P::checks($in) as $r) {
        if ($key === $r['key']) {
            return $r;
        }
    }
    return null;
};
$st = function (array $in, $key) use ($row) {
    return $row($in, $key)['status'];
};
$code = function (array $in, $key) use ($row) {
    return $row($in, $key)['code'];
};

// ---- the shape ---------------------------------------------------------------------
$empty = P::checks([]);
$keys = array_column($empty, 'key');
$t->check(
    'every row has key, status, code and params, and the keys are unique',
    count($keys) === count(array_unique($keys))
    && [] === array_filter($empty, function ($r) {
        return ['key', 'status', 'code', 'params'] !== array_keys($r);
    })
);
$t->check(
    'an empty input has no failure: the sources and the menu are unknown, the signatures are not checked',
    [] === array_filter($empty, function ($r) {
        return !in_array($r['status'], ['unknown', 'notchecked'], true);
    })
    && 'unknown' === $st([], 'menu') && 'notchecked' === $st([], 'secureboot_signatures')
);

// ---- services ----------------------------------------------------------------------
$svc = function ($key, $listening) {
    return ['key' => $key, 'proto' => 'udp', 'port' => 69, 'listening' => $listening,
        'addresses' => [], 'managed' => []];
};
$up = ['services' => [$svc('tftp', true), $svc('http', true), $svc('https', true), $svc('dhcp4', false)]];
$t->check(
    'tftp, http and https listening pass',
    'pass' === $st($up, 'tftp') && 'pass' === $st($up, 'http') && 'pass' === $st($up, 'https')
    && 'listening' === $code($up, 'tftp')
);
$down = ['services' => [$svc('tftp', false), $svc('http', false), $svc('https', false)]];
$t->check(
    'tftp and http not listening fail, https only warns',
    'fail' === $st($down, 'tftp') && 'fail' === $st($down, 'http') && 'warn' === $st($down, 'https')
    && 'not_listening' === $code($down, 'tftp')
);
$t->check(
    'a missing service row is unknown, and so is a listening state of null',
    'unknown' === $st(['services' => [$svc('http', true)]], 'tftp')
    && 'no_data' === $code(['services' => [$svc('http', true)]], 'tftp')
    && 'unknown' === $st(['services' => [$svc('tftp', null)]], 'tftp')
);

// ---- the TFTP root ----------------------------------------------------------------------
$t->check(
    'the TFTP root passes when it is a readable directory',
    'pass' === $st(['tftpRoot' => ['path' => '/tftpboot', 'isDir' => true, 'readable' => true]], 'tftp_root')
);
$t->check(
    'the TFTP root fails when it is not a directory, and when it is unreadable',
    'fail' === $st(['tftpRoot' => ['path' => '/x', 'isDir' => false, 'readable' => false]], 'tftp_root')
    && 'not_dir' === $code(['tftpRoot' => ['path' => '/x', 'isDir' => false, 'readable' => false]], 'tftp_root')
    && 'fail' === $st(['tftpRoot' => ['path' => '/x', 'isDir' => true, 'readable' => false]], 'tftp_root')
    && 'dir_not_readable' === $code(['tftpRoot' => ['path' => '/x', 'isDir' => true, 'readable' => false]], 'tftp_root')
);

// ---- the boot files ----------------------------------------------------------------------
$file = function (array $over = []) {
    return $over + ['name' => 'undionly.kkpxe', 'exists' => true, 'readable' => true, 'size' => 1234];
};
$boot = function ($f) {
    return ['bootFiles' => ['bios' => $f]];
};
$t->check(
    'a boot name the installer has not recorded is unknown with rerun_installer, for each of the four',
    'unknown' === $st($boot(null), 'boot_bios') && 'rerun_installer' === $code($boot(null), 'boot_bios')
    && 'rerun_installer' === $code(['bootFiles' => ['bios' => null]], 'boot_uefi32')
    && 'rerun_installer' === $code([], 'boot_uefi64') && 'rerun_installer' === $code([], 'boot_arm64')
);
$t->check('a present, readable boot file passes', 'pass' === $st($boot($file()), 'boot_bios') && 'present' === $code($boot($file()), 'boot_bios'));
$t->check(
    'a missing boot file fails',
    'fail' === $st($boot($file(['exists' => false])), 'boot_bios')
    && 'missing' === $code($boot($file(['exists' => false])), 'boot_bios')
);
$t->check(
    'an empty boot file fails',
    'fail' === $st($boot($file(['size' => 0])), 'boot_bios') && 'empty' === $code($boot($file(['size' => 0])), 'boot_bios')
);
$t->check(
    'an unreadable boot file warns: the TFTP daemon runs as another user',
    'warn' === $st($boot($file(['readable' => false])), 'boot_bios')
    && 'not_readable' === $code($boot($file(['readable' => false])), 'boot_bios')
);
$t->check(
    'each architecture has its own row, with its own file',
    'fail' === $st(['bootFiles' => ['bios' => $file(), 'uefi64' => $file(['exists' => false])]], 'boot_uefi64')
    && 'pass' === $st(['bootFiles' => ['bios' => $file(), 'uefi64' => $file(['exists' => false])]], 'boot_bios')
);

// ---- default.ipxe -------------------------------------------------------------------------
$ipxe = function (array $over) {
    return ['defaultIpxe' => $over + ['exists' => true, 'readable' => true, 'chainsBootPhp' => true]];
};
$t->check('default.ipxe that chains boot.php passes', 'pass' === $st($ipxe([]), 'default_ipxe'));
$t->check('a missing default.ipxe fails', 'fail' === $st($ipxe(['exists' => false]), 'default_ipxe'));
$t->check(
    'a default.ipxe that does not mention boot.php warns',
    'warn' === $st($ipxe(['chainsBootPhp' => false]), 'default_ipxe')
    && 'no_boot_php' === $code($ipxe(['chainsBootPhp' => false]), 'default_ipxe')
);
$t->check(
    'an unreadable default.ipxe warns as unreadable, not as missing boot.php',
    'not_readable' === $code($ipxe(['readable' => false, 'chainsBootPhp' => false]), 'default_ipxe')
    && 'warn' === $st($ipxe(['readable' => false, 'chainsBootPhp' => false]), 'default_ipxe')
);

// ---- the iPXE menu ------------------------------------------------------------------------
$menu = function ($m) {
    return ['menu' => $m];
};
$t->check(
    'a menu that was not fetched is not checked (NOT_CHECKED), and a menu that is unavailable (null) is unknown',
    'notchecked' === $st($menu(P::NOT_CHECKED), 'menu') && 'menu_not_checked' === $code($menu(P::NOT_CHECKED), 'menu')
    && 'unknown' === $st($menu(null), 'menu') && 'no_data' === $code($menu(null), 'menu')
);
$t->check(
    'a refused web host fails with menu_bad_host',
    'fail' === $st($menu(['status' => 0, 'ipxe' => false, 'error' => '', 'badHost' => true]), 'menu')
    && 'menu_bad_host' === $code($menu(['status' => 0, 'ipxe' => false, 'error' => '', 'badHost' => true]), 'menu')
);
$t->check(
    'an empty web host fails with menu_no_host, not menu_bad_host',
    'fail' === $st($menu(['status' => 0, 'ipxe' => false, 'error' => '', 'noHost' => true]), 'menu')
    && 'menu_no_host' === $code($menu(['status' => 0, 'ipxe' => false, 'error' => '', 'noHost' => true]), 'menu')
);
$t->check(
    'no answer and no curl text fails with menu_no_answer',
    'fail' === $st($menu(['status' => 0, 'ipxe' => false, 'error' => '']), 'menu')
    && 'menu_no_answer' === $code($menu(['status' => 0, 'ipxe' => false, 'error' => '']), 'menu')
);
$t->check(
    'HTTP 200 with an iPXE body passes',
    'pass' === $st($menu(['status' => 200, 'ipxe' => true, 'error' => '']), 'menu')
);
$t->check(
    'HTTP 200 with another body fails',
    'fail' === $st($menu(['status' => 200, 'ipxe' => false, 'error' => '']), 'menu')
    && 'menu_not_ipxe' === $code($menu(['status' => 200, 'ipxe' => false, 'error' => '']), 'menu')
);
$t->check(
    'another status fails and carries the status',
    'fail' === $st($menu(['status' => 404, 'ipxe' => false, 'error' => '']), 'menu')
    && [404] === $row($menu(['status' => 404, 'ipxe' => false, 'error' => '']), 'menu')['params']
);
$t->check(
    'no answer fails and carries the error',
    'fail' === $st($menu(['status' => 0, 'ipxe' => false, 'error' => 'SSL certificate problem']), 'menu')
    && 'menu_error' === $code($menu(['status' => 0, 'ipxe' => false, 'error' => 'SSL certificate problem']), 'menu')
    && ['SSL certificate problem'] === $row($menu(['status' => 0, 'ipxe' => false, 'error' => 'SSL certificate problem']), 'menu')['params']
);

// ---- the FOS files ------------------------------------------------------------------------
$fos = function ($label, array $over = []) {
    return ['fos' => [['label' => $label] + $over + ['name' => 'bzImage', 'exists' => true, 'readable' => true, 'size' => 99]]];
};
$t->check(
    'a present FOS file passes, under the key fos_ and its label',
    'pass' === $st($fos('x86_64_kernel'), 'fos_x86_64_kernel')
);
$t->check(
    'a missing 64-bit FOS file fails',
    'fail' === $st($fos('x86_64_kernel', ['exists' => false]), 'fos_x86_64_kernel')
    && 'fail' === $st($fos('x86_64_init', ['exists' => false]), 'fos_x86_64_init')
);
$t->check(
    'a missing 32-bit or ARM FOS file only warns',
    'warn' === $st($fos('32bit_kernel', ['exists' => false]), 'fos_32bit_kernel')
    && 'warn' === $st($fos('arm_init', ['exists' => false]), 'fos_arm_init')
);
$t->check(
    'an empty FOS file follows the missing rule, and an unreadable one warns',
    'fail' === $st($fos('x86_64_init', ['size' => 0]), 'fos_x86_64_init')
    && 'warn' === $st($fos('arm_kernel', ['size' => 0]), 'fos_arm_kernel')
    && 'warn' === $st($fos('x86_64_kernel', ['readable' => false]), 'fos_x86_64_kernel')
);
$t->check(
    'a FOS setting with no usable name follows the missing rule, with not_set',
    'fail' === $st($fos('x86_64_kernel', ['name' => '', 'exists' => false]), 'fos_x86_64_kernel')
    && 'not_set' === $code($fos('x86_64_kernel', ['name' => '', 'exists' => false]), 'fos_x86_64_kernel')
);

// ---- the certificate ----------------------------------------------------------------------
$cert = function ($days) use ($st) {
    return $st(['cert' => $days], 'cert');
};
$t->check(
    'the certificate: 31 days pass, 30 and 1 warn, 0 and an expired one fail',
    'pass' === $cert(31) && 'warn' === $cert(30) && 'warn' === $cert(1)
    && 'fail' === $cert(0) && 'fail' === $cert(-40)
);
$t->check(
    'the certificate is unknown when it could not be read',
    'unknown' === $cert(null) && 'unknown' === $st([], 'cert')
);

// ---- secure boot ------------------------------------------------------------------------
$t->check(
    'the signature row is always not checked, whatever the input',
    'notchecked' === $st($up, 'secureboot_signatures') && 'signatures_not_checked' === $code($up, 'secureboot_signatures')
    && 'notchecked' === $st($down + ['cert' => -1], 'secureboot_signatures')
);

// ---- the summary --------------------------------------------------------------------------
$r = function ($status) {
    return ['key' => 'k', 'status' => $status, 'code' => 'c', 'params' => []];
};
$sum = P::summary([$r('pass'), $r('pass'), $r('warn'), $r('fail'), $r('unknown'), $r('notchecked')]);
$t->check(
    'the summary counts every status',
    2 === $sum['pass'] && 1 === $sum['warn'] && 1 === $sum['fail'] && 1 === $sum['unknown'] && 1 === $sum['notchecked']
);
$t->check('the worst status is fail over warn', 'fail' === $sum['worst']);
$t->check('warn beats unknown and pass', 'warn' === P::summary([$r('pass'), $r('unknown'), $r('warn')])['worst']);
$t->check('unknown beats pass', 'unknown' === P::summary([$r('pass'), $r('unknown')])['worst']);
$t->check('only passes is pass', 'pass' === P::summary([$r('pass'), $r('pass')])['worst']);
$t->check(
    'a row that was not checked never decides the worst status',
    'pass' === P::summary([$r('pass'), $r('notchecked')])['worst']
    && 'unknown' === P::summary([$r('notchecked'), $r('notchecked')])['worst']
    && 'unknown' === P::summary([])['worst']
);
$full = P::summary(P::checks($up + ['tftpRoot' => ['path' => '/t', 'isDir' => true, 'readable' => true]]));
$t->check(
    'the summary of real checks adds up to the rows',
    count(P::checks($up)) === $full['pass'] + $full['warn'] + $full['fail'] + $full['unknown'] + $full['notchecked']
);

// ---- the permission, the page, the menus ---------------------------------------------------
$t->check(
    'a GET of netpxe resolves to settings.view, like the other pages',
    'settings.view' === Authorization::resolvePagePermission('network', 'netpxe', false)
);
$page = (string)file_get_contents($web . 'Pages/NetworkManagement.php');
$t->check(
    'the page has netpxe(), and the iPXE menu is fetched only on a GET with menu=1',
    1 === preg_match('/public\s+function\s+netpxe\(\)/', $page)
    && false !== strpos($page, "if ('1' === (string)filter_input(INPUT_GET, 'menu')) {")
    && 1 === substr_count($page, '$this->_pxeMenu()')
);
$t->check(
    'the Overview builds its PXE card from the local checks and never fetches the menu',
    false !== strpos($page, 'PxeHealth::checks($pxe)')
    && false !== strpos($page, '$this->_pxeInputs(false)')
    && 2 === substr_count($page, '$in[\'menu\'] = PxeHealth::NOT_CHECKED;') + substr_count($page, '$pxe[\'menu\'] = PxeHealth::NOT_CHECKED;')
    && false !== strpos($page, '$in = $this->_pxeInputs();')
    && false !== strpos($page, 'foreach (PxeHealth::ARCHS as $arch)')
);
$opts = P::menuOptions(function ($ch, $data) {
    return strlen($data);
});
$t->check(
    'the menu options set no TLS option, follow no redirect, and have a 5 second limit',
    !array_key_exists(CURLOPT_SSL_VERIFYPEER, $opts) && !array_key_exists(CURLOPT_SSL_VERIFYHOST, $opts)
    && false === $opts[CURLOPT_FOLLOWLOCATION] && 5 === $opts[CURLOPT_TIMEOUT]
    && 5 === $opts[CURLOPT_CONNECTTIMEOUT]
);
// The real request builder, as the page uses it: FOGURLRequests::_getOptions
// with this server's host in its own-host list and a live session id. An
// iPXE client sends no session cookie, and boot.php would block on the
// session lock that this request holds.
session_id('pxehealthsession1234567890');
$fr = new \FOG\Net\FOGURLRequests();
$proxy = new \ReflectionProperty($fr, '_proxy');
$proxy->setAccessible(true);
$proxy->setValue($fr, ['hosts' => ['fog.example.test'], 'options' => []]);
$getOptions = new \ReflectionMethod($fr, '_getOptions');
$getOptions->setAccessible(true);
$built = $getOptions->invoke(
    $fr,
    new \FOG\Net\FOGRollingURL('https://fog.example.test/fog/service/ipxe/boot.php', 'GET', [], [], $opts)
);
$sent = implode("\n", (array)($built[CURLOPT_HTTPHEADER] ?? []));
$t->check(
    'the menu request to the own host carries no session cookie',
    '' === (string)($built[CURLOPT_COOKIE] ?? 'unset') && 1 !== preg_match('/^Cookie:/mi', $sent)
    && false === strpos($sent . (string)($built[CURLOPT_COOKIE] ?? ''), 'pxehealthsession')
);
// The control: a request with no options of its own does carry the cookie, so
// the check above would fail if the options stopped suppressing it.
$plain = $getOptions->invoke(
    $fr,
    new \FOG\Net\FOGRollingURL('https://fog.example.test/fog/service/ipxe/boot.php', 'GET', [], [], [])
);
$t->check(
    'control: without the menu options the class does send the session cookie',
    false !== strpos((string)($plain[CURLOPT_COOKIE] ?? ''), 'pxehealthsession')
);
// The URL and the host check, through the helper.
$t->check(
    'menuUrl builds the URL as IpxeBootMenu does, with and without a web root, and brackets IPv6',
    'https://fog.example.test/fog/service/ipxe/boot.php' === P::menuUrl('https', 'fog.example.test', '/fog/')
    && 'http://10.0.0.5/service/ipxe/boot.php' === P::menuUrl('http', '10.0.0.5', '')
    && 'http://10.0.0.5/a/b/service/ipxe/boot.php' === P::menuUrl('http', ' 10.0.0.5 ', 'a/b')
    && 'http://[fd00::5]/fog/service/ipxe/boot.php' === P::menuUrl('http', 'fd00::5', '/fog/')
    && 'http://[fd00::5]/fog/service/ipxe/boot.php' === P::menuUrl('http', '[fd00::5]', '/fog/')
);
// A port is allowed: IpxeBootMenu puts the same host:port into the URL iPXE uses.
$t->check(
    'menuUrl keeps a port, for a name, an IPv4 address and a bracketed IPv6 address',
    'http://fog.example.test:8080/fog/service/ipxe/boot.php' === P::menuUrl('http', 'fog.example.test:8080', '/fog/')
    && 'http://10.0.0.5:8080/fog/service/ipxe/boot.php' === P::menuUrl('http', '10.0.0.5:8080', '/fog/')
    && 'http://[fd00::5]:8080/fog/service/ipxe/boot.php' === P::menuUrl('http', '[fd00::5]:8080', '/fog/')
);
$t->check(
    'menuUrl accepts uppercase IPv6 and names, a mapped IPv4 address, an underscore, a punycode '
    . 'name, a fully qualified name with its dot and a single-label name',
    null !== P::menuUrl('http', '[FD00::ABCD]:8080', '')
    && null !== P::menuUrl('http', '[::ffff:10.0.0.5]', '')
    && null !== P::menuUrl('http', 'FOG.LAN:8080', '')
    && null !== P::menuUrl('http', 'fog_server.lan', '')
    && null !== P::menuUrl('http', 'xn--fg-fka.example', '')
    && null !== P::menuUrl('http', 'fog.lan.', '')
    && null !== P::menuUrl('http', 'fogserver', '')
);
$bad = [
    'fog@other.example', 'other.example/x', 'a?b', 'a#b', 'a\\b', 'a b', "a\tb", '',
    'user:pw@evil.example', 'evil.example:80@fog', '10.0.0.5:80x', '10.0.0.5:8080:9', '[::1]:80:90', '[::1]x:80',
    // Brackets around something that is not IPv6, and characters curl
    // rejects as a bad host name.
    '[zz::1]:80', '[1.2.3.4]', '[fog]', '[a]b', 'a;b', 'a,b', 'a"b', 'a|b', 'a%2fb', 'a[b]',
    // Short IPv4 forms: curl reads an address, iPXE a name.
    '127.1', '2130706433', '1.2.3', '0x7f.0.0.1',
    // Not ASCII: iPXE does no IDN conversion.
    'fög.example', "fog\u{2488}lan", "\u{FF46}\u{FF4F}\u{FF47}.invalid",
    // Port 0, a leading zero, an empty label.
    'fog:0', 'fog:080', 'a..b',
];
$t->check(
    'menuUrl refuses a host that is not a name or address with an optional port, and an empty one',
    [] === array_filter($bad, function ($h) {
        return null !== P::menuUrl('http', $h, '/fog/');
    })
);
$t->check(
    'a certificate that was not read is not checked, and never decides the summary',
    'notchecked' === $st(['cert' => P::NOT_CHECKED], 'cert')
    && 'cert_not_checked' === $code(['cert' => P::NOT_CHECKED], 'cert')
    && 'pass' === P::summary([
        ['key' => 'a', 'status' => 'pass', 'code' => 'c', 'params' => []],
        $row(['cert' => P::NOT_CHECKED], 'cert'),
    ])['worst']
);
foreach (['Base/FOGPage.php', 'Hooks/SubMenuData.php'] as $f) {
    $t->check(
        "$f lists PXE Health after Routing and Relay",
        1 === preg_match(
            "/'netrelay' => _\('Routing and Relay'\),\s*'netpxe' => _\('PXE Health'\),\s*'netvlans'/",
            (string)file_get_contents($web . $f)
        )
    );
}

// ---- the code sets: what the class emits, what the page can say ----------------------------
$classSrc = (string)file_get_contents($web . 'Net/PxeHealth.php');
preg_match_all("/self::_row\(\s*[^,]+,\s*[^,]+,\s*'(\w+)'/", $classSrc, $rowCalls);
$emitted = array_unique($rowCalls[1]);
$caseOf = function ($method) use ($page) {
    $from = strpos($page, 'function ' . $method . '(');
    $to = false === $from ? false : strpos($page, "\n    /**", $from);
    if (false === $from || false === $to) {
        return [];
    }
    preg_match_all("/case '(\w+)':/", substr($page, $from, $to - $from), $m);
    return $m[1];
};
$t->check(
    'the regex reads every _row() call, and finds codes (a broken regex would pass the checks below)',
    count($rowCalls[0]) === substr_count($classSrc, 'self::_row(')
    && count($emitted) >= 20 && [] !== $caseOf('_pxeDetail') && [] !== $caseOf('_pxeLabel')
);
$noDetail = array_diff($emitted, $caseOf('_pxeDetail'));
$t->check(
    'every detail code the class emits has a case in _pxeDetail() missing: [' . implode(',', $noDetail) . ']',
    [] === $noDetail
);
// The keys a full input produces, with every FOS label the page builds.
preg_match_all("/\['(\w+_(?:kernel|init))', 'FOG_\w+'\]/", $page, $fosLabels);
$fullIn = $up + ['fos' => array_map(function ($l) {
    return ['label' => $l, 'name' => 'x', 'exists' => true, 'readable' => true, 'size' => 1];
}, $fosLabels[1])];
$allKeys = array_column(P::checks($fullIn), 'key');
$noLabel = array_diff($allKeys, $caseOf('_pxeLabel'));
$t->check(
    'the page builds six FOS labels, and every key of a full input has a case in _pxeLabel() '
    . 'missing: [' . implode(',', $noLabel) . ']',
    6 === count($fosLabels[1]) && [] === $noLabel
);
$codesSeen = array_unique(array_column(P::checks($fullIn), 'code'));
$t->check(
    'every code a full input returns has a case in _pxeDetail()',
    [] === array_diff($codesSeen, $caseOf('_pxeDetail'))
);

// ---- the page's file probe, on a temporary tree ----------------------------------------------
$tmp = sys_get_temp_dir() . '/pxe-health-' . getmypid();
$tftp = $tmp . '/tftp';
mkdir($tftp . '/10secdelay', 0755, true);
mkdir($tmp . '/outside', 0755, true);
file_put_contents($tftp . '/undionly.kkpxe', 'abc');
file_put_contents($tftp . '/10secdelay/undionly.kkpxe', 'abcd');
file_put_contents($tftp . '/zero.efi', '');
file_put_contents($tmp . '/outside/secret', 'top');
symlink($tmp . '/outside/secret', $tftp . '/link.efi');
symlink($tmp . '/outside', $tftp . '/linkdir');
register_shutdown_function(function () use ($tmp) {
    shell_exec('rm -rf ' . escapeshellarg($tmp));
});
// In the namespace of the class the method uses, so NetworkServices resolves.
eval(
    'namespace FOG\Net; class PxeProbeStub { '
    . FogTestHarness::liftMethod($web . 'Pages/NetworkManagement.php', '_pxeStat')
    . ' }'
);
$probe = new \FOG\Net\PxeProbeStub();
$stat = function ($name, $confine = true) use ($probe, $tftp) {
    return $probe->_pxeStat($tftp, $name, $confine);
};
$t->check(
    'the probe finds a file in the TFTP root, and one in a subdirectory, with the size',
    ['exists' => true, 'size' => 3] === array_intersect_key($stat('undionly.kkpxe'), ['exists' => 1, 'size' => 1])
    && ['exists' => true, 'size' => 4] === array_intersect_key($stat('10secdelay/undionly.kkpxe'), ['exists' => 1, 'size' => 1])
);
$t->check('the probe reports a missing file and an empty file', false === $stat('nope.efi')['exists'] && 0 === $stat('zero.efi')['size'] && true === $stat('zero.efi')['exists']);
$t->check(
    'the probe refuses a name outside the bootpath rule, and never reads it',
    false === $stat('../outside/secret')['exists'] && false === $stat('/etc/passwd')['exists']
    && false === $stat('a/../undionly.kkpxe')['exists'] && false === $stat('un dionly')['exists']
);
$t->check(
    'the probe refuses a symlink whose real path leaves the TFTP root, file or directory',
    false === $stat('link.efi')['exists'] && false === $stat('linkdir/secret')['exists']
);
$t->check(
    'an unconfined probe (a FOS basename) reads the file in the directory',
    true === $stat('undionly.kkpxe', false)['exists'] && false === $probe->_pxeStat('', 'x', false)['exists']
);

// ---- the installer's names reach the page, and a settings save keeps them --------------------
$cfgFile = $tmp . '/fognetwork';
file_put_contents(
    $cfgFile,
    "NET_boot_bios='10secdelay/undionly.kkpxe'\nNET_boot_uefi32='i386-efi/snponly.efi'\n"
    . "NET_boot_uefi64='secureboot/snponly-shimx64.efi'\nNET_boot_arm64='../etc/passwd'\n"
);
$cfg = (new NetworkServices('/nonexistent', '/nonexistent', $cfgFile))->config();
$t->check(
    'config() returns the boot names, and drops a name with a ".." segment',
    '10secdelay/undionly.kkpxe' === ($cfg['NET_boot_bios'] ?? null)
    && 'secureboot/snponly-shimx64.efi' === ($cfg['NET_boot_uefi64'] ?? null)
    && !isset($cfg['NET_boot_arm64'])
);
$keep = [
    'NET_boot_bios' => 'undionly.kkpxe', 'NET_boot_uefi32' => 'i386-efi/snponly.efi',
    'NET_boot_uefi64' => 'snponly.efi', 'NET_boot_arm64' => 'arm64-efi/snponly.efi',
];
$text = R::networkFileText($keep, R::mergeSettings($keep, []), '2026-12-04 00:00:00 UTC', 1);
$saved = $tmp . '/saved';
file_put_contents($saved, $text);
$back = (new NetworkServices('/nonexistent', '/nonexistent', $saved))->config();
$t->check(
    'a Network Settings save keeps the four boot names',
    $keep === array_intersect_key($back, $keep)
);
$sets = NetworkSettings::validate(
    ['NET_boot_bios' => 'evil.kkpxe'],
    ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq'],
    []
);
$t->check(
    'the Settings page refuses a submitted boot name, and returns no value for it',
    isset($sets['errors']['NET_boot_bios']) && !isset($sets['values']['NET_boot_bios'])
    && !in_array('NET_boot_bios', NetworkSettings::editableKeys(['DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq']), true)
    && !in_array('NET_boot_bios', NetworkSettings::editableKeys(['DHCP_enabled' => 'yes', 'DHCP_engine' => 'isc']), true)
    && !in_array('NET_boot_bios', NetworkSettings::editableKeys(['DHCP_enabled' => 'yes', 'DHCP_engine' => 'kea']), true)
);

// ---- fetchMenu(), through a real web server --------------------------------------------------
// The page's caller is fetchMenu(). A stub would share its assumptions, so a
// real `php -S` answers: boot.php with an iPXE script and 10 KB of filler, an
// HTML page, and a 404.
mkdir($tmp . '/www/service/ipxe', 0755, true);
mkdir($tmp . '/www/other/service/ipxe', 0755, true);
file_put_contents($tmp . '/www/service/ipxe/boot.php', "<?php\necho \"#!ipxe\\n\" . str_repeat('x', 10240);\n");
file_put_contents($tmp . '/www/other/service/ipxe/boot.php', "<?php\necho '<html>';\n");
$probeSock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($probeSock, false), ':'), 1);
fclose($probeSock);
$serverProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tmp . '/www'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
register_shutdown_function(function () use ($serverProc) {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
});
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($c) {
        fclose($c);
        $up = true;
    } else {
        usleep(100000);
    }
}
$t->check('the test web server started', $up);
$base = 'http://127.0.0.1:' . $port;
$ok = P::fetchMenu($base . '/service/ipxe/boot.php');
$t->check(
    'fetchMenu reads HTTP 200 and the #!ipxe start, and keeps 4096 bytes of a 10 KB body',
    200 === $ok['status'] && true === $ok['ipxe'] && 4096 === $ok['bytes'] && '' === $ok['error']
);
$html = P::fetchMenu($base . '/other/service/ipxe/boot.php');
$t->check(
    'fetchMenu reads a 200 with an HTML body as not iPXE',
    200 === $html['status'] && false === $html['ipxe'] && 6 === $html['bytes']
);
$gone = P::fetchMenu($base . '/nothing/boot.php');
$t->check('fetchMenu reads a 404 as status 404', 404 === $gone['status'] && false === $gone['ipxe']);
$none = P::fetchMenu('http://127.0.0.1:1/service/ipxe/boot.php');
$t->check('fetchMenu reports no answer with an error text', 0 === $none['status'] && '' !== $none['error']);
// What the page then shows for each.
$t->check(
    'the rows for those answers: pass, fail not iPXE, fail status, fail error',
    'pass' === $st(['menu' => $ok], 'menu') && 'menu_not_ipxe' === $code(['menu' => $html], 'menu')
    && 'menu_status' === $code(['menu' => $gone], 'menu') && 'menu_error' === $code(['menu' => $none], 'menu')
);

// ---- servedAddress(): where the page asks for the certificate --------------------------------
$addr = function ($text) use ($tmp) {
    $f = $tmp . '/addr-' . md5($text);
    file_put_contents($f, $text);
    return (new NetworkServices('/nonexistent', '/nonexistent', $f))->servedAddress();
};
$t->check(
    'servedAddress is the configured server address, and 127.0.0.1 for none, an empty or an invalid one',
    '192.0.2.10' === $addr("NET_fog_server_ip='192.0.2.10'\n")
    && '127.0.0.1' === $addr("NET_interface='eth0'\n")
    && '127.0.0.1' === $addr("NET_fog_server_ip=''\n")
    && '127.0.0.1' === $addr("NET_fog_server_ip='999.1.1.1'\n")
    && '127.0.0.1' === $addr("NET_fog_server_ip='not an ip'\n")
    && '127.0.0.1' === (new NetworkServices('/nonexistent', '/nonexistent', $tmp . '/missing'))->servedAddress()
);
$runnerSrc = (string)file_get_contents($web . 'Service/NetworkServiceRunner.php');
$calls = 0;
$bare = 0;
$certSrc = (string)file_get_contents($web . 'Net/CertExpiry.php');
foreach ([$page, $runnerSrc, $certSrc] as $src) {
    $calls += preg_match_all('/NetworkServices::servedCertificates?\(/', $src);
    $bare += preg_match_all('/NetworkServices::servedCertificates?\(\s*\$[\w\[\]\'>-]+\s*\)/', $src);
}
$t->check(
    'each of the four callers passes the served address, and none passes the host name alone '
    . '(calls: ' . $calls . ')',
    4 === $calls && 0 === $bare
    && 2 === substr_count($page, '->servedAddress()') && 1 === substr_count($runnerSrc, '->servedAddress()')
    && 1 === substr_count($certSrc, '->servedAddress()')
);
$t->check(
    'the page reads dhcpManaged once, in its inputs, and shows the external DHCP line only for false',
    false !== strpos($page, "false === (\$in['dhcpManaged'] ?? null)")
    && 1 === substr_count($page, "'dhcpManaged'] =")
);

$t->finish();
