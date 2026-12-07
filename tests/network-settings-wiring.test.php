<?php
/**
 * The Network Settings wiring that no behavioral test reaches: the permission
 * of the page and of its save, the menu entries, the schema step and the
 * escaping.
 *
 * #2267 phase 3. tests/network-settings-validator.test.php runs the
 * validator. What it cannot see is a gate that was never wired up, so each
 * check here is one of those, and each fails when the line it pins is taken
 * out.
 *
 *  1. netsettings on a GET needs settings.view and netsettingsPost on a POST
 *     needs settings.edit, through the real resolver. Authorization.php must
 *     not name the sub: an override would be an access-control change.
 *  2. The menu entry is in both menu lists, after DHCP Leases.
 *  3. The schema step: the table, no ENUM, both indexes, the foreign key, and
 *     FOG_SCHEMA at or past the step. The manifest carries the table.
 *  4. The request is not a REST class, so no API call can store one.
 *  5. The save checks CSRF, reads the form as sent, validates, stores the
 *     request and audits it, and the page escapes every value it prints.
 *
 * Usage: php tests/network-settings-wiring.test.php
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

FogTestHarness::boot('network-settings-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$schema = $src('commons/schema.php');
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
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- 1. Permissions, through the real resolvers ----------------------
$t->check(
    'Network sub netsettings on a GET needs settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netsettings', false)
);
$t->check(
    'and on a POST (the save, netsettingsPost) it needs settings.edit',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netsettings', true)
);
$t->check(
    'Authorization.php does not name the sub, so no override was added',
    false === stripos($src('src/Auth/Authorization.php'), 'netsettings')
);
$t->check(
    'the page sub is public netsettings() and the save is public netsettingsPost()',
    '' !== methodBody($pageSrc, 'netsettings')
    && '' !== methodBody($pageSrc, 'netsettingsPost')
    && 1 === preg_match('/public function netsettingsPost\(/', $pageSrc)
    && 1 === preg_match('/public function netsettings\(/', $pageSrc)
);

$t->check(
    'the form prefills from NetworkServices::config() alone: no request history feeds it',
    false !== strpos(methodBody($pageSrc, 'netsettings'), '(new NetworkServices())->config()')
    && false !== strpos(methodBody($pageSrc, 'netsettings'), 'NetworkSettings::currentValues($config)')
    && false === strpos(methodBody($pageSrc, 'netsettings'), 'NetworkSettingsRequestManager')
    && false === strpos($src('src/Managers/NetworkSettingsRequestManager.php'), 'lastApplied')
);

// ---- 2. The menu entries ----------------------------------------------
foreach (['src/Base/FOGPage.php', 'src/Hooks/SubMenuData.php'] as $file) {
    $t->check(
        "$file lists netsettings right after netdns, which follows netscopes and netvlans",
        1 === preg_match(
            "/'netscopes' => _\('DHCP Scopes'\),\s*'nettopology' => _\('Network Topology'\),\s*'netrelay' => _\('Routing and Relay'\),\s*'netpxe' => _\('PXE Health'\),\s*'netvlans' => _\('VLANs'\),\s*'netdns' => _\('DNS Names'\),\s*'netdnsrecords' => _\('DNS Records'\),\s*'netsettings' => _\('Settings'\)/",
            $src($file)
        )
    );
}

// ---- 3. The schema step -----------------------------------------------
$step = null;
$body = '';
if (preg_match(
    '#// (\d+)\n\$this->schema\[\] = \[(?:(?!\n// \d+\n).)*?CREATE TABLE IF NOT EXISTS `networkSettingsRequests`(.*?)\n\];#s',
    $schema,
    $m
)) {
    $step = (int)$m[1];
    $body = $m[2];
}
$t->check('schema.php has a step that creates networkSettingsRequests', null !== $step);
$t->check('the step has no ENUM column', false === stripos($body, 'enum('));
$t->check(
    'nsrState is varchar(16), with the default pending',
    false !== strpos($body, "`nsrState` varchar(16) NOT NULL DEFAULT 'pending'")
);
$t->check(
    'the payload is NOT NULL text and the message is varchar(1024) NOT NULL',
    false !== strpos($body, '`nsrPayload` text NOT NULL')
    && false !== strpos($body, "`nsrMessage` varchar(1024) NOT NULL DEFAULT ''")
);
$t->check(
    'the requester is nullable (the account may be gone) and so is the done time',
    false !== strpos($body, '`nsrRequestedBy` int(11) DEFAULT NULL')
    && false !== strpos($body, '`nsrDoneAt` datetime DEFAULT NULL')
);
$t->check(
    'the table has an index on nsrState and an explicit one on nsrRequestedBy',
    false !== strpos($body, 'KEY `nsrState` (`nsrState`)')
    && false !== strpos($body, 'KEY `nsrRequestedBy` (`nsrRequestedBy`)')
);
$t->check(
    'the step is one table: it runs again without error and adds no settings row',
    1 === substr_count($body, 'ENGINE=InnoDB') && false === strpos($body, 'INSERT')
    && false === strpos($body, 'ALTER') && false === strpos($body, 'DROP')
);
$t->check(
    'FOG_SCHEMA is at or past the step, and the step follows 488',
    null !== $step
    && 1 === preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $src('src/Base/System.php'), $sm)
    && (int)$sm[1] >= $step
    && 489 === $step
);
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest carries networkSettingsRequests with its seven columns',
    isset($manifest['tables']['networkSettingsRequests'])
    && 7 === count($manifest['tables']['networkSettingsRequests']['columns'])
);
$t->check(
    'the foreign key on nsrRequestedBy is declared, SET NULL, as pmpSetBy is',
    1 === preg_match(
        "/'child' => 'networkSettingsRequests', 'column' => 'nsrRequestedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'SET NULL', 'enabled' => true/",
        $src('commons/schema-constraints.php')
    )
);

// ---- 4. Not a REST class ----------------------------------------------
$t->check(
    'networksettingsrequest is not in Route::$validClasses',
    !in_array('networksettingsrequest', array_map('strtolower', Route::$validClasses), true)
);
$t->check(
    'the model docblock says why',
    false !== strpos($src('src/Items/NetworkSettingsRequest.php'), 'DELIBERATELY ABSENT FROM Route::$validClasses')
);

// ---- 5. The save and the page -------------------------------------------
$post = methodBody($pageSrc, 'netsettingsPost');
$t->check('the save checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the save reads the form with filter_input_array(INPUT_POST, FILTER_UNSAFE_RAW): the boot sanitizer would trim a value and strip a NUL',
    false !== strpos($post, 'filter_input_array(INPUT_POST, FILTER_UNSAFE_RAW)')
    && false !== strpos($post, 'FILTER_UNSAFE_RAW) ?: []')
);
$t->check(
    'and reads nothing from $_POST, $_GET or $_REQUEST',
    false === strpos($post, '$_REQUEST')
    && false === strpos($post, '$_GET')
    && false === strpos($post, '$_POST')
    && false === strpos($post, 'array_keys(')
);
$t->check(
    'each message has one home: the page carries each DHCP-unavailable message once',
    1 === substr_count($pageSrc, "'FOG does not manage DHCP on this server.'")
    && 1 === substr_count($pageSrc, "'FOG does not know the DHCP engine of this server.'")
);
$t->check(
    'the save validates with NetworkSettings::validate() and stores only result[values]',
    false !== strpos($post, 'NetworkSettings::validate($input, $config, $ns->interfaces())')
    && false !== strpos($post, '$manager->submit(')
    && false !== strpos($post, "\$result['values']")
    && false === strpos($post, '$manager->submit($input')
);
$t->check(
    'the request is stored only after the errors check, which returns',
    strpos($post, "if ([] !== \$result['errors'])") < strpos($post, '$manager->submit(')
    && 1 === preg_match("/\\\$result\['errors'\]\)\s*\{[^}]*return;/s", $post)
);
$t->check(
    'the save refuses on a server that cannot use the form (not master, DHCP not managed) before it validates',
    strpos($post, '$this->_netSettingsDisabled($config)') < strpos($post, 'NetworkSettings::validate(')
);
$t->check(
    'the save writes an audit entry, permission settings.edit',
    false !== strpos($post, 'Audit::record(')
    && false !== strpos($post, 'NetworkAuditRows::settingsRequested($id, $result[\'values\'])')
    && false !== strpos((string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/NetworkAuditRows.php'), "'type' => 'netsettings.requested'")
    && false !== strpos((string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/NetworkAuditRows.php'), "'permission' => 'settings.edit'")
);
$t->check(
    'the confirmation names the FOGNetworkServices service and reads its interval from FOGNETSERVICESSLEEPTIME',
    false !== strpos($post, 'Saved. The FOGNetworkServices service applies it within %d')
    && false !== strpos($post, "getSetting('FOGNETSERVICESSLEEPTIME')")
    && false !== strpos($post, 'NetworkServiceRunner::$sleepdefault')
);
$mgr = $src('src/Managers/NetworkSettingsRequestManager.php');
$submit = methodBody($mgr, 'submit');
$t->check(
    'submit() is one transaction: begin, commit, rollBack',
    false !== strpos($submit, 'beginTransaction()')
    && false !== strpos($submit, '$db->commit()')
    && false !== strpos($submit, '$db->rollBack()')
);
$t->check(
    'submit() supersedes the pending rows before it inserts, and binds every value',
    strpos($submit, "'superseded'") < strpos($submit, 'INSERT INTO')
    && false !== strpos($submit, "execute(['superseded', \$now, 'pending'])")
    && 0 === preg_match('/execute\([^)]*\$values/', $submit)
);
$view = methodBody($pageSrc, '_netSettingsView') . methodBody($pageSrc, '_netSettingsRow');
$t->check(
    'the form carries the CSRF token as a hidden _csrf field',
    false !== strpos($view, 'name="_csrf"') && false !== strpos($view, 'CSRF::token()')
);
$t->check(
    'every value of the form goes through Initiator::e(): the value, the key, the id, the label, the error and the option',
    false !== strpos($view, '\Initiator::e($value)')
    && false !== strpos($view, '\Initiator::e($key)')
    && false !== strpos($view, '\Initiator::e($id)')
    && false !== strpos($view, '\Initiator::e($this->_netSettingsLabel($key))')
    && false !== strpos($view, '\Initiator::e($error)')
    && false !== strpos($view, '\Initiator::e($optValue)')
    && false !== strpos($view, '\Initiator::e($labels[$optValue] ?? $optValue)')
);
$t->check(
    'every column of the history goes through e(): who, state, message, both times',
    1 === preg_match("/\\\$e\(\s*self::formatTime\(\\\$r\['requestedAt'\]/", $view)
    && false !== strpos($view, "\$e('' !== \$r['by']")
    && false !== strpos($view, "\$e(\$this->_netStateLabel(\$r['state']))")
    && false !== strpos($view, "\$e(\$r['message'])")
    && 1 === preg_match("/\\\$e\(\s*self::formatTime\(\\\$r\['doneAt'\]/", $view)
);
$t->check(
    'the request line, the engine, the interface, the reason and the saved message are escaped',
    false !== strpos($view, '$e($reason)')
    && false !== strpos($view, '$e($saved)')
    && false !== strpos($view, '$e($text)')
    && false !== strpos($view, "\$active['id']")
    && 1 === preg_match('/\$e\(\s*sprintf\(\s*_\(\'Request %d is %s/', $view)
);
$t->check(
    'the engine, enabled and interface are shown read-only, with "Change these with the installer."',
    false !== strpos($view, "'DHCP_engine' => _('DHCP engine')")
    && false !== strpos($view, "'NET_interface' => _('FOG interface')")
    && false !== strpos($view, 'Change these with the installer.')
);
$t->check(
    'the form is disabled, with the reason, when the page is not on the master node or DHCP is not managed',
    false !== strpos($pageSrc, "'FOG does not manage DHCP on this server.'")
    && false !== strpos($pageSrc, 'This is not the master node.')
    && false !== strpos($view, "\$disabled = '' !== \$reason;")
);
// Every editable key has its own label, and every code the validator can
// return has its own message: a missing one shows the key name or the generic
// "This value is not valid." instead.
$labels = methodBody($pageSrc, '_netSettingsLabel');
$missing = [];
foreach (array_keys(\FOG\Net\NetworkSettings::FIELDS) as $key) {
    if (false === strpos($labels, "case '$key':")) {
        $missing[] = $key;
    }
}
$t->check('every editable key has a label' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), [] === $missing);
$messages = methodBody($pageSrc, '_netSettingsError');
$codes = [
    'dhcp_not_managed', 'engine_unknown', 'not_editable', 'unknown_key', 'missing', 'too_long', 'bad_chars',
    'required', 'range_order', 'outside_subnet', 'subnet_unknown', 'v6_range_pair', 'stateless_and_range',
    'ra_needs_pool', 'domain_needs_dns', 'slaac_needs_pool', 'slaac_needs_ra', 'slaac_and_stateless',
    'boot_only_needs_pool', 'boot_only_and_stateless', 'boot_only_needs_slaac',
];
$missing = [];
foreach ($codes as $code) {
    if (false === strpos($messages, "case '$code':")) {
        $missing[] = $code;
    }
}
$t->check('every validator code has a message' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), [] === $missing);
$t->check(
    'the boot-only field has its label and a help line that names the M and A flags and the FOS init date',
    false !== strpos($labels, "_('DHCPv6 addresses for network boot clients only')")
    && false !== strpos(methodBody($pageSrc, '_netSettingsRow'), "'DHCP6_boot_only' === \$key")
    && false !== strpos($pageSrc, 'Only iPXE and ')
    && false !== strpos($pageSrc, 'flags. FOS needs an init from 2026-11-30 or later to ')
);
$t->check(
    'the three boot-only codes each have their own message, not the generic one',
    3 === preg_match_all("/case 'boot_only_(needs_pool|and_stateless|needs_slaac)':\s+return _\('DHCPv6 addresses for network boot clients only/", $messages)
);
$t->check(
    'the history is the last 20 requests',
    20 === (new \ReflectionClass(\FOG\Managers\NetworkSettingsRequestManager::class))->getConstant('HISTORY')
);

$t->finish();
