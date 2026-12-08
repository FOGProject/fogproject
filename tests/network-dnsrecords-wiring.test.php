<?php
/**
 * The DNS Records wiring that guards a security property: the permission of
 * the reads and of the writes, CSRF, no upsert, no REST route, the escaping,
 * the trust guard, and the loader that the installer runs.
 *
 * #2267, DNS Records. tests/network-dnsrecords-validator.test.php runs the
 * validator, and tests/network-dnsrecords-apply.test.php runs the daemon's
 * write. What they cannot see is a gate that was never wired up, so each check
 * here is one of those, and each fails when the line it pins is taken out.
 *
 * Usage: php tests/network-dnsrecords-wiring.test.php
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
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-dnsrecords-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$root = dirname(__DIR__);
$web = $root . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$top = function ($rel) use ($root) {
    return (string)file_get_contents($root . '/' . $rel);
};
$pageSrc = $src('src/Pages/NetworkManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- Permissions, through the real resolvers ---------------------------
$t->check(
    'sub netdnsrecords on a POST needs network.dns',
    'network.dns' === Authorization::resolvePagePermission('network', 'netdnsrecords', true)
);
$t->check(
    'and on a GET settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netdnsrecords', false)
);
$t->check(
    'the rule is the one of DNS Names',
    Authorization::resolvePagePermission('network', 'netdns', true)
    === Authorization::resolvePagePermission('network', 'netdnsrecords', true)
);

// ---- Not a REST class, and no upsert ---------------------------------------
$t->check(
    'networkdnsrecord is not in Route::$validClasses',
    !in_array('networkdnsrecord', array_map('strtolower', Route::$validClasses), true)
);
$mgrCode = (string)preg_replace(
    ['#/\*.*?\*/#s', '#//[^\n]*#'],
    '',
    $src('src/Managers/NetworkDnsRecordManager.php')
    . $src('src/Managers/NetworkRowManager.php')
);
$t->check(
    'the manager has no upsert: no ON DUPLICATE KEY, REPLACE or INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE/i', $mgrCode)
);

// ---- The save and the page -----------------------------------------------
// $a is found, $b is found, and $a comes first. A bare strpos() < strpos()
// passes when $a is missing, because false < int is true.
$before = function (string $hay, string $a, string $b): bool {
    $x = strpos($hay, $a);
    $y = strpos($hay, $b);
    return false !== $x && false !== $y && $x < $y;
};
$post = methodBody($pageSrc, 'netdnsrecordsPost');
$t->check('the write checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the write checks network.dns itself, before it reads anything',
    $before($post, "Authorization::assertPermission('network.dns')", 'filter_input(')
    && false !== strpos($post, 'HTTP_FORBIDDEN')
);
$t->check(
    'the write validates with NetworkDnsRecords::validate() and stores only result[values]',
    false !== strpos($post, 'NetworkDnsRecords::validate(')
    && false !== strpos($post, "\$values = \$result['values']")
    && false !== strpos($post, '$manager->add($values,')
    && false !== strpos($post, '$manager->edit($id, $values)')
);
$t->check(
    'the write refuses a server that serves no DNS before it stores anything',
    $before($post, '_dnsRecordsDisabled(', '$manager->add(')
    && false !== strpos($post, 'HTTP_UNPROCESSABLE_ENTITY')
);
$t->check(
    'the write audits all four events with the network.dns row',
    false !== strpos($post, 'NetworkAuditRows::dnsRecord(')
    && false !== strpos($post, "'netdnsrecord.added'") && false !== strpos($post, "'netdnsrecord.edited'")
    && false !== strpos($post, "'netdnsrecord.deleted'") && false !== strpos($post, "'netdnsrecord.toggled'")
    && 'network.dns' === \FOG\Net\NetworkAuditRows::dnsRecord('t', 1, 'x')['permission']
);
$view = methodBody($pageSrc, '_dnsRecordsView');
// The escaping checks read the view with its whitespace collapsed, so a
// reformat (the PSR-2 fixer, an editor) does not fail them.
$flat = (string)preg_replace('/\s+/', ' ', $view);
$t->check(
    'every value of a row goes through $e(): type, name, address, state, message',
    false !== strpos($flat, "\$e(\$r['type'])")
    && false !== strpos($flat, "\$e(\$this->_netDnsRecordType(\$r['type']))")
    && false !== strpos($flat, "\$e(\$r['name'])")
    && false !== strpos($flat, "\$e(\$r['value'])")
    && false !== strpos($flat, "\$e(\$r['value6'])")
    && false !== strpos($flat, "\$e(\$r['message'])")
    && false !== strpos($flat, "\$e(\$this->_netStateLabel(\$r['state']))")
);
$t->check(
    'and no name, message or type is used outside $e(), and the address cell is one $e() over the whole text',
    0 === preg_match_all("/(?<!\\\$e\()(?<!_netDnsRecordType\()\\\$r\['(name|message|type)'\]/", $flat)
    // _netDnsRecordType() returns an unknown type as it is, so each call
    // must itself sit inside $e().
    && substr_count($flat, "_netDnsRecordType(\$r['type'])")
        === substr_count($flat, "\$e(\$this->_netDnsRecordType(\$r['type']))")
    // \s* so the check holds with or without a line break after $e(.
    && 1 === preg_match("/'<td>' \\. \\\$e\\(\\s*'' === \\\$r\\['value6'\\]/", $view)
);
$t->check(
    'the buttons exist only for network.dns on a server that serves DNS',
    false !== strpos(methodBody($pageSrc, '_dnsRecordsAccess'), "Authorization::can('network.dns') && '' === \$reason")
);
$t->check(
    'the page links to the Network Settings for the upstream DNS servers',
    false !== strpos($view, '?node=network&sub=netsettings')
);
$page = methodBody($pageSrc, 'netdnsrecords');
$t->check(
    'netdnsrecords() renders the card and does not redirect',
    false !== strpos($page, '$this->_dnsRecordsView()') && false === strpos($page, 'redirect(')
    && false !== strpos($page, "\$this->title = _('DNS Records');")
);
$t->check(
    'the card holds the table and both modals',
    false !== strpos($view, 'id="dnsRecordsTable"')
    && false !== strpos($view, "\$modals['form'] . \$modals['delete']")
);

// ---- The daemon -------------------------------------------------------------
$runner = $src('src/Service/NetworkServiceRunner.php');
$daemon = methodBody($runner, '_reconcileDnsRecords');
$t->check(
    'the daemon reconciles the enabled records through reconcileDnsRecords()',
    false !== strpos($daemon, 'new NetworkDnsRecordManager()')
    && false !== strpos($daemon, 'self::reconcileDnsRecords($rows, $log)')
);
$run = methodBody($runner, 'serviceRun');
$t->check(
    'each pass reconciles the DNS records after the settings request and the reservations',
    $before($run, '$this->_applyPending();', '$this->_reconcileDnsRecords();')
    && $before($run, '$this->_reconcileReservations();', '$this->_reconcileDnsRecords();')
);
$t->check(
    'the trust guard lists .fogdnsrecords when it exists',
    false !== strpos(methodBody($runner, 'trustEntries'), "'/.fogdnsrecords'")
    && false !== strpos(methodBody($runner, 'trustEntries'), '@lstat($real')
);
$t->check(
    'the shared write path runs the script only after the trust decision',
    $before(methodBody($runner, 'guardedWrite'), 'self::_trustRefusal(', 'self::runScript(')
);

// ---- The menu, the script, the class map, the schema ----------------------------
$menu = "/'netdns' => _\('DNS Names'\),\s*'netdnsrecords' => _\('DNS Records'\),\s*'netsettings'/";
$t->check(
    'the menu lists DNS Records after DNS Names and before Settings in both copies',
    1 === preg_match($menu, $src('src/Base/FOGPage.php')) && 1 === preg_match($menu, $src('src/Hooks/SubMenuData.php'))
);
$js = 'management/js/fog/network/fog.network.netdnsrecords.js';
$pageClass = $src('src/Base/Page.php');
$t->check(
    'the sub script follows the js/fog/<node>/fog.<node>.<sub>.js convention that Page.php loads',
    is_file($web . '/' . $js)
    && false !== strpos($pageClass, '"js/fog/{$node}/fog.{$node}.{$subset}.js"')
);
$jsText = $src($js);
$t->check(
    'the script posts to sub=netdnsrecords and holds the save, delete and toggle handlers',
    false !== strpos($jsText, 'node=network&sub=netdnsrecords')
    && false !== strpos($jsText, '#dnsRecordSave') && false !== strpos($jsText, '#dnsRecordDeleteConfirm')
    && false !== strpos($jsText, '.dnsrecord-toggle')
);
$t->check(
    'bin/psr4-scan.php places NetworkDnsRecords in Net',
    1 === preg_match("/'NetworkDnsRecords' => 'Net'/", $top('bin/psr4-scan.php'))
);
$t->check(
    'the schema step 517 exists, FOG_SCHEMA is at least 517, and the manifest and the foreign key list the table',
    false !== strpos($src('commons/schema.php'), "\n// 517\n")
    && 1 === preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $src('src/Base/System.php'), $m) && (int)$m[1] >= 517
    && isset((require $web . '/commons/schema-expected.php')['tables']['networkDnsRecords'])
    && false !== strpos($src('commons/schema-constraints.php'), "'child' => 'networkDnsRecords', 'column' => 'ndrCreatedBy'")
);

// ---- The installer ---------------------------------------------------------------
$t->check(
    'apply-network.sh loads .fogdnsrecords beside the reservations',
    $before(
        $top('lib/common/apply-network.sh'),
        'loadReservations "$fogprogramdir/.fogreservations"',
        'loadDnsRecords "$fogprogramdir/.fogdnsrecords"'
    )
);
$installer = $top('bin/installfog.sh');
$t->check(
    'installfog.sh loads .fogdnsrecords wherever it loads the reservations, so an upgrade keeps the records',
    substr_count($installer, 'loadDnsRecords "$fogprogramdir/.fogdnsrecords"')
    === substr_count($installer, 'loadReservations "$fogprogramdir/.fogreservations"')
    && substr_count($installer, 'loadDnsRecords "$fogprogramdir/.fogdnsrecords"') >= 2
);
$uninstall = $top('lib/common/uninstall.sh');
$t->check(
    'the uninstaller removes .fogdnsrecords and its backup',
    false !== strpos($uninstall, '_ifPresent "$fogprogramdir/.fogdnsrecords"')
    && false !== strpos($uninstall, '_ifPresent "$fogprogramdir/.fogdnsrecords.bak"')
    // The removal list itself, not the _ifPresent report above it.
    && false !== strpos($uninstall, '"$fogprogramdir/.fogdnsrecords" "$fogprogramdir/.fogdnsrecords.bak"')
);
$funcs = $top('lib/common/functions.sh');
$on = strpos($funcs, 'echo "# DNS is on (--dnsmasq-dns), on ${NET_interface} only."');
$off = strpos($funcs, 'echo "# DNS is off: this dnsmasq serves DHCP only."');
// strpos() returns false for a missing line, and false < $off is true, so
// each emit line must be found before its place is compared.
$emits = [
    strpos($funcs, 'echo "host-record=${dname},${dlist}"'),
    strpos($funcs, 'echo "cname=${dname},${dtarget}"'),
    strpos($funcs, 'echo "server=/${dname}/${dserver}"'),
];
$inDnsBranch = false !== $on && false !== $off;
foreach ($emits as $at) {
    $inDnsBranch = $inDnsBranch && false !== $at && $on < $at && $at < $off;
}
$t->check(
    'the dnsmasq generator filters the records only while it serves DNS, and writes them inside the DNS branch only',
    false !== strpos($funcs, '[[ $dns -eq 1 ]] && _filterDnsRecords "$ownaddrs"')
    && $inDnsBranch
);

$t->finish();
