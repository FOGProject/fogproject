<?php
/**
 * The network profile wiring that guards a security property (#2313 phase 7):
 * who may export and import, that an import is recomputed from the posted file,
 * that the writes are the pages' own, that nothing deletes, and that the file's
 * text is escaped.
 *
 * tests/network-profiles.test.php runs NetworkProfiles. What it cannot see is a
 * gate that was never wired up, so each check here is one of those, and each
 * fails when the line it pins is taken out. The handlers read the upload and
 * end in exit, which a CLI test cannot drive: the permission checks run through
 * the real resolvers, and what a handler does around them is pinned in its
 * source. The markup and the reasons are driven.
 *
 *   A  the permission of each request, through the real resolvers
 *   B  the import handler: its gates, and that it never trusts a stored preview
 *   C  the export handler
 *   D  the writer: the pages' managers and audit rows, and no delete
 *   E  the markup: escaped, and a sentence for every reason
 *   F  the menu entry and the script
 *
 * Usage: php tests/network-profiles-wiring.test.php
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
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-profiles-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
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

// ---- A: permissions, through the real resolvers --------------------------
$t->check(
    'A a GET of the page is settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netprofiles', false)
);
$t->check(
    'A the import POST is settings.edit',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netprofiles', true)
);
$t->check(
    'A a GET of the export is settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netprofilesexport', false)
);
$t->check(
    'A a POST to the export is settings.edit: no looser than a GET',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netprofilesexport', true)
);

// ---- B: the import handler -----------------------------------------------
$post = methodBody($pageSrc, 'netprofilesPost');
$t->check('B the handler exists', '' !== $post);
$at = function ($needle) use ($post) {
    return strpos($post, $needle);
};
$t->check(
    'B CSRF and the session are checked before anything is read',
    false !== $at('self::checkAuthAndCSRF();') && $at('self::checkAuthAndCSRF();') < $at('filter_input(')
);
$t->check(
    'B settings.edit is checked again, before the upload is read',
    false !== $at("Authorization::assertPermission('settings.edit')")
    && $at("Authorization::assertPermission('settings.edit')") < $at('openImportUpload(')
);
$t->check(
    'B the upload is read by the importers\' own helper, with their type check',
    false !== $at('$this->openImportUpload($serverFault)') && false !== $at('self::importFailure(')
);
$t->check(
    'B the VLAN section needs network.vlan and the menu limits need ipxe.edit',
    false !== strpos($post, "'vlans' => Authorization::can('network.vlan')")
    && false !== strpos($post, "'menuLimits' => Authorization::can('ipxe.edit')")
);
$t->check(
    'B the VLAN decision is the VLANs page\'s own vlanRequest()',
    false !== strpos($post, "self::vlanRequest('add', \$input, \$rows, \$env)")
);
$t->check(
    'B the preview is computed from the posted file in the apply request too',
    false !== $at('NetworkProfiles::parse($text)')
    && $at('NetworkProfiles::parse($text)') < $at('NetworkProfiles::preview(')
    && $at('NetworkProfiles::preview(') < $at('NetworkProfiles::apply(')
);
$t->check(
    'B apply writes the plan of this request',
    1 === preg_match('/NetworkProfiles::apply\(\s*\$plan,/', $post)
);
$t->check(
    'B no preview is read from the session, the request or a file',
    false === strpos($post, '$_SESSION') && false === strpos($post, 'file_get_contents')
    && false === strpos($post, "'plan'") && false === strpos($post, 'unserialize')
);
$t->check(
    'B the digest of the previewed file is compared in constant time',
    false !== $at("hash('sha256', \$text)") && false !== $at('hash_equals($digest, $given)')
);
$t->check(
    'B the writer is the database writer, with the acting user',
    false !== $at('new NetworkProfileDbWriter((int)self::$FOGUser->get(\'id\'))')
);
$t->check(
    'B one audit row records the import, with counts per section',
    false !== $at("'type' => 'netprofile.imported'") && false !== $at("'permission' => 'settings.edit'")
    && false !== $at("'affectedCount'")
);
$t->check('B a GET cannot carry an upload or a digest: both are read from the POST', false === $at('INPUT_GET') && false === $at('$_GET') && false === $at('$_REQUEST'));
$t->check('B the handler deletes nothing', 1 !== preg_match('/->remove\(|->delete|DELETE|destroy\(/i', $post));

// ---- C: the export handler -------------------------------------------------
$exp = methodBody($pageSrc, 'netprofilesexport');
$t->check('C the handler exists', '' !== $exp);
$t->check(
    'C the session is checked and settings.view is checked again',
    false !== strpos($exp, 'self::is_authorized();') && false !== strpos($exp, "Authorization::assertPermission('settings.view')")
);
$t->check(
    'C the VLAN section is exported only with network.vlan',
    false !== strpos($exp, "'vlans' => Authorization::can('network.vlan')")
);
$t->check(
    'C the file is built by NetworkProfiles::export(), not from the raw settings',
    false !== strpos($exp, 'NetworkProfiles::export(') && false === strpos($exp, '->config()')
);
$t->check(
    'C the file is sent as a download with the buffer dropped',
    false !== strpos($exp, 'Content-Disposition: attachment') && false !== strpos($exp, 'ob_end_clean()')
);

// ---- D: the writer -----------------------------------------------------------
// The code of the two classes, without comments: a comment may say "deletes".
$code = function ($text) {
    return preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $text);
};
$wr = $src('src/Net/NetworkProfileDbWriter.php');
$core = $src('src/Net/NetworkProfiles.php');
$wrCode = $code($wr);
$coreCode = $code($core);
$t->check(
    'D settings go through the request manager and the page\'s audit type',
    false !== strpos($wr, '(new NetworkSettingsRequestManager())->submit(') && false !== strpos($wr, 'NetworkAuditRows::settingsRequested($id, $values)')
);
$t->check(
    'D a VLAN goes through the VLAN manager as a request, and audits as the VLANs page does',
    false !== strpos($wr, '(new NetworkVlanManager())->add($values, $this->_userId)')
    && false !== strpos($wr, 'NetworkAuditRows::vlan(') && false !== strpos($wr, 'Audit::VLAN_REQUESTED')
);
$t->check(
    'D scopes and reservations go through their managers and the pages\' audit types',
    false !== strpos($wr, "\$manager->add(\$values + ['enabled' => \$enabled], \$this->_userId)")
    && false !== strpos($wr, '$manager->edit($id, $values)')
    && false !== strpos($wr, "'netscope.added'") && false !== strpos($wr, "'netscope.changed'")
    && false !== strpos($wr, "'netreservation.added'") && false !== strpos($wr, "'netreservation.changed'")
    && false !== strpos($wr, "'netscope.enabled' : 'netscope.disabled'")
    && false !== strpos($wr, "'netreservation.enabled' : 'netreservation.disabled'")
);
$t->check(
    'D a menu limit adds to the scopes of the entry, and audits as the iPXE form does',
    false !== strpos($wr, '$ids[] = $scopeID;') && false !== strpos($wr, '$manager->setMenuScopes($menuID, $ids)')
    && false !== strpos($wr, 'Audit::IPXEMENU_NETWORKS_SET') && false !== strpos($wr, "'permission' => 'ipxe.edit'")
);
$t->check(
    'D nothing in the writer or the profile class deletes',
    1 !== preg_match('/->remove\(|->delete|DELETE|destroy\(|unlink|->requestRemove|truncate/i', $wrCode . $coreCode)
);
$t->check(
    'D nothing in the writer or the profile class runs a command or writes a file',
    1 !== preg_match('/exec\(|shell_exec|proc_open|popen|system\(|passthru|file_put_contents|fopen|chmod|rename\(/', $wrCode . $coreCode)
);
$t->check(
    'D the profile class reads no database, file or clock',
    1 !== preg_match('/\$DB|PDO|file_get_contents|\bdate\(|\btime\(|new \\\\?DateTime|Manager\(/', $coreCode)
);

// ---- E: the markup ---------------------------------------------------------------
$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$call = function ($name, array $args) use ($page) {
    $m = new \ReflectionMethod(NetworkManagement::class, $name);
    $m->setAccessible(true);
    return $m->invokeArgs($page, $args);
};
$evil = '<script>alert(1)</script>';
$plan = ['counts' => [], 'sections' => [
    'settings' => [],
    'vlans' => [],
    'scopes' => [
        ['status' => 'change', 'label' => $evil, 'changes' => [['field' => $evil, 'old' => $evil, 'new' => '"x"']], 'errors' => [], 'op' => []],
        ['status' => 'refused', 'label' => 'b', 'changes' => [], 'errors' => [['field' => $evil, 'code' => 'invalid', 'text' => $evil]], 'op' => []],
        ['status' => 'refused', 'label' => 'c', 'changes' => [], 'errors' => [['field' => '', 'code' => 'disabled', 'text' => $evil]], 'op' => []],
    ],
    'reservations' => [],
    'menuLimits' => [],
]];
$html = $call('_netProfileHtml', [$plan, ['failed' => [['section' => 'scopes', 'label' => $evil, 'error' => 'X']], 'sections' => []]]);
$t->check('E every value of the file is escaped in the preview', false === strpos($html, '<script>') && false !== strpos($html, '&lt;script&gt;'));
$noted = $call('_netProfileHtml', [['counts' => [], 'sections' => ['menuLimits' => [
    ['status' => 'add', 'label' => 'a', 'changes' => [], 'errors' => [], 'notes' => ['limits_hide_others'], 'op' => []],
]]], null]);
$t->check(
    'E the preview says that a first limit hides the entry on other networks',
    false !== strpos($noted, 'This entry will stop showing on networks other than its limited ones.')
);
$t->check('E the preview says that the import never deletes', false !== strpos($html, 'never deletes'));
$t->check('E the preview shows the old and the new value of a change', false !== strpos($html, '<del>') && false !== strpos($html, '<ins>'));
$own = [
    ['scopes', ['field' => '', 'code' => 'permission', 'text' => '']],
    ['scopes', ['field' => '', 'code' => 'duplicate_in_document', 'text' => '']],
    ['scopes', ['field' => 'regProfile', 'code' => 'missing_reference', 'text' => '']],
    ['menuLimits', ['field' => 'menu', 'code' => 'missing_reference', 'text' => '']],
    ['menuLimits', ['field' => 'scope', 'code' => 'missing_reference', 'text' => '']],
    ['scopes', ['field' => 'regProfile', 'code' => 'ambiguous', 'text' => '']],
    ['menuLimits', ['field' => 'menu', 'code' => 'managed', 'text' => '']],
    ['vlans', ['field' => 'vid', 'code' => 'vlan_exists', 'text' => '']],
    ['scopes', ['field' => '*', 'code' => 'unknown_key', 'text' => '']],
];
$seen = [];
foreach ($own as list($section, $error)) {
    $text = $call('_netProfileReason', [$section, ['op' => []], $error]);
    $key = $error['field'] . ':' . $error['code'];
    $t->check(
        "E there is a sentence for $key",
        is_string($text) && '' !== $text && 'This value is not valid.' !== $text && !isset($seen[$text])
    );
    $seen[$text] = true;
}
$t->check(
    'E a reason a page validator gives is the page\'s own sentence',
    $call('_netProfileReason', ['scopes', ['op' => []], ['field' => 'network', 'code' => 'overlaps', 'text' => '']])
    === $call('_netScopeError', ['overlaps'])
);
$t->check(
    'E a reservation reason carries the address of the file',
    $call('_netProfileReason', ['reservations', ['op' => ['detail' => ['address' => '9.9.9.9', 'subnet' => '1.1.1.0/24']]], ['field' => 'address', 'code' => 'outside_subnet', 'text' => '']])
    === $call('_netReservationError', ['outside_subnet', ['address' => '9.9.9.9', 'subnet' => '1.1.1.0/24']])
);
foreach (['too_large', 'not_json', 'not_profile', 'bad_version', 'bad_section', 'too_many'] as $code) {
    $t->check("E there is a sentence for the file error $code", '' !== $call('_netProfileFileError', [$code, 'scopes']));
}

foreach (['bad_section', 'too_many'] as $code) {
    $sentence = $call('_netProfileFileError', [$code, 'menuLimits']);
    $t->check(
        "E the $code sentence names the section as the page shows it, not as the file keys it",
        false !== strpos($sentence, 'Menu limits') && false === strpos($sentence, 'menuLimits')
    );
}
$t->check('E the Profiles page prints no attribute that nothing reads', false === strpos(methodBody($pageSrc, 'netprofiles'), 'data-can-edit'));

// ---- F: the menu entry and the script ----------------------------------------------
$t->check(
    'F the Network menu lists Profiles after Settings, in both copies',
    1 === preg_match("/'netsettings' => _\('Settings'\),\s*'netprofiles' => _\('Profiles'\)/", $src('src/Base/FOGPage.php'))
    && 1 === preg_match("/'netsettings' => _\('Settings'\),\s*'netprofiles' => _\('Profiles'\)/", $src('src/Hooks/SubMenuData.php'))
);
$js = $src('management/js/fog/network/fog.network.netprofiles.js');
$t->check(
    'F the script posts the FormData through apiCall with processData false',
    '' !== $js && false !== strpos($js, 'new FormData()')
    && 1 === preg_match('/\$\.apiCall\(\s*\'post\',\s*url,\s*data,\s*function\(err, res\) \{.*?\n    \}, false\);/s', $js)
);
$t->check('F the script posts the digest only with apply', 1 === preg_match("/if \(action === 'apply'\) \{\s*data\.append\('digest', digest\);/", $js));
$t->check('F the script never builds markup from the file: it sets the server\'s html', false !== strpos($js, 'result.html(res.html') && false === strpos($js, 'innerHTML'));

$t->finish();
