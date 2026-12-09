<?php
/**
 * The DHCP Leases wiring that no behavioral test reaches: the permission of
 * both subs, the menu entries, the schema step and the escaping.
 *
 * #2267 phase 2. tests/lease-parser.test.php and
 * tests/network-services-daemon.test.php run the parsers and the daemon's
 * choices. What they cannot see is a gate that was never wired up, so each
 * check here is one of those, and each fails when the line it pins is taken
 * out.
 *
 *  1. Both subs resolve to settings.view, through the real resolver, on a
 *     GET. The data sub starts with "get" on purpose: a name that did not
 *     would map to settings.edit on a POST and need an Authorization
 *     override, which is an access-control change. Authorization.php must
 *     not name either sub.
 *  2. The menu entry is in both menu lists, after Network Services.
 *  3. The schema step: the table, no ENUM, both indexes, the three settings,
 *     and FOG_SCHEMA at or past the step. The manifest carries the table.
 *  4. The lease is not a REST class, so no API call can write one.
 *  5. The page escapes: every grid column goes through $.escapedColumn or an
 *     escaping renderer, and the host is matched in one query.
 *
 * Usage: php tests/network-leases-wiring.test.php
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

FogTestHarness::boot('network-leases-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$schema = $src('commons/schema.php');
$pageSrc = $src('src/Pages/NetworkManagement.php');
$js = $src('management/js/fog/network/fog.network.netleases.js');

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
foreach (['netleases', 'getnetleases'] as $sub) {
    $t->check(
        "Network sub $sub on a GET needs settings.view",
        'settings.view' === Authorization::resolvePagePermission('network', $sub, false)
    );
}
$t->check(
    'a name without the get prefix would NOT stay on view for a POST (why the data sub is get*)',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netleaselist', true)
);
$authSrc = $src('src/Auth/Authorization.php');
$t->check(
    'Authorization.php names neither sub, so no override was added',
    false === stripos($authSrc, 'netleases')
);
$t->check(
    'the data sub is public getnetleases() on the page',
    '' !== methodBody($pageSrc, 'getnetleases')
);
$t->check(
    'and the page sub is public netleases()',
    '' !== methodBody($pageSrc, 'netleases')
);

// ---- 2. The menu entries ----------------------------------------------
foreach (['src/Base/FOGPage.php', 'src/Hooks/SubMenuData.php'] as $file) {
    $s = $src($file);
    $t->check(
        "$file lists netleases right after netservices",
        1 === preg_match(
            "/'netservices' => _\('Services'\),\s*'netleases' => _\('DHCP Leases'\),/",
            $s
        )
    );
}

// ---- 3. The schema step -----------------------------------------------
$step = null;
if (preg_match(
    '#// (\d+)\n\$this->schema\[\] = \[(?:(?!\n// \d+\n).)*?CREATE TABLE IF NOT EXISTS `networkLeases`(.*?)\n\];#s',
    $schema,
    $m
)) {
    $step = (int)$m[1];
    $body = $m[2];
} else {
    $body = '';
}
$t->check('schema.php has a step that creates networkLeases', null !== $step);
$t->check('the step has no ENUM column', false === stripos($body, 'enum('));
$t->check(
    'nlFamily is char(2)',
    false !== strpos($body, '`nlFamily` char(2) NOT NULL')
);
$t->check(
    'the table has an index on nlMAC, which the host match reads',
    false !== strpos($body, 'KEY `nlMAC` (`nlMAC`)')
);
$t->check(
    'nlExpires is nullable, for a lease that never expires',
    false !== strpos($body, '`nlExpires` datetime DEFAULT NULL')
);
$t->check(
    'the step uses INSERT IGNORE and names the columns for the settings',
    false !== strpos($body, 'INSERT IGNORE INTO `globalSettings`')
    && false !== strpos($body, '(`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)')
);
foreach ([
    'FOGNETSERVICESSLEEPTIME' => 'FOG Linux Service Sleep Times',
    'FOGNETSERVICESLOGFILENAME' => 'FOG Linux Service Logs',
    'FOGNETSERVICESDEVICEOUTPUT' => 'FOG Linux Service TTY Output',
] as $key => $category) {
    $t->check(
        "the step inserts $key in '$category'",
        false !== strpos($body, "('" . $key . "'")
        && false !== strpos($body, "'" . $category . "')")
    );
}
$t->check(
    'the sleep time defaults to 60',
    false !== strpos($body, "(Default 60)','60'")
);
$systemSrc = $src('src/Base/System.php');
$t->check(
    'FOG_SCHEMA is at or past the step',
    null !== $step
    && 1 === preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $systemSrc, $sm)
    && (int)$sm[1] >= $step
);
$manifest = require $web . '/commons/schema-expected.php';
$t->check(
    'the manifest carries networkLeases with its ten columns',
    isset($manifest['tables']['networkLeases'])
    && 10 === count($manifest['tables']['networkLeases']['columns'])
);

// ---- 4. Not a REST class ----------------------------------------------
$t->check(
    'networklease is not in Route::$validClasses',
    !in_array('networklease', array_map('strtolower', Route::$validClasses), true)
);
$t->check(
    'the model docblock says why',
    false !== strpos($src('src/Items/NetworkLease.php'), 'DELIBERATELY ABSENT FROM Route::$validClasses')
);

// ---- 5. The page escapes, and matches hosts in one query -------------
$escaped = preg_match_all('/\$\.escapedColumn\(\'(\w+)\'\)/', $js, $cols);
$t->check(
    'the grid escapes family, address, client, hostname and expires, and the server column (its own renderer, for the imported badge) escapes too',
    5 === $escaped
    && ['family', 'address', 'client', 'hostname', 'expires'] === $cols[1]
    && false !== strpos($js, "data: 'server'")
    && false !== strpos($js, "var text = \$.escapeHtml(d === null ? '' : String(d));")
);
$t->check(
    'the host column escapes the name and casts the id to a number',
    false !== strpos($js, '$.escapeHtml(d === null')
    && false !== strpos($js, 'parseInt(row.hostID, 10)')
);
$t->check(
    'the grid asks for the data sub by GET',
    false !== strpos($js, "sub=getnetleases'")
    && false !== strpos($js, "type: 'get'")
);
$t->check(
    'the host link goes to the host edit page',
    false !== strpos($js, 'node=host&sub=edit&id=')
);
$mgr = $src('src/Managers/NetworkLeaseManager.php');
$t->check(
    'listing() matches every MAC to a host in one hostsByMAC() call, not per row',
    1 === substr_count(methodBody($mgr, 'listing'), 'hostsByMAC(')
    && false === strpos(methodBody($mgr, 'listing'), 'Route::')
);
$t->check(
    'hostsByMAC() puts the MACs in one IN list per chunk',
    false !== strpos(methodBody($mgr, 'hostsByMAC'), 'IN ('
        . "' . implode(',', array_fill(0, count(\$chunk), '?'))")
    || false !== strpos(methodBody($mgr, 'hostsByMAC'), 'array_fill(0, count($chunk)')
);
$t->check(
    'the replace is one transaction (replaceAll() and replaceImported() both go through _replace())',
    false !== strpos(methodBody($mgr, '_replace'), 'beginTransaction()')
    && false !== strpos(methodBody($mgr, '_replace'), '$db->commit()')
    && false !== strpos(methodBody($mgr, '_replace'), '$db->rollBack()')
    && false !== strpos(methodBody($mgr, 'replaceAll'), '$this->_replace(')
    && false !== strpos(methodBody($mgr, 'replaceImported'), '$this->_replace(')
);
$page = methodBody($pageSrc, 'netleases');
$t->check(
    'the page shows the read interval and the last read time, escaped',
    false !== strpos($page, 'FOGNetworkServices service')
    && false !== strpos($page, "Last read: %s")
    && false !== strpos($page, '\Initiator::e(')
);
$t->check(
    'the page reads the interval from FOGNETSERVICESSLEEPTIME',
    false !== strpos($page, "getSetting('FOGNETSERVICESSLEEPTIME')")
);
$t->check(
    'the fallback interval is the runner\'s $sleepdefault, not a literal 60',
    false !== strpos($page, 'NetworkServiceRunner::$sleepdefault')
    && 1 !== preg_match('/>\s*0\s*\?\s*\$every\s*:\s*\d/', $page)
);
$t->check(
    '"Last read" is the FOGNETSERVICESLASTREAD setting, "never" when empty, and no MAX(nlSeen) query is left',
    false !== strpos($page, "getSetting('FOGNETSERVICESLASTREAD')")
    && false !== strpos($page, "'' === \$seen")
    && false === strpos($mgr, 'MAX(`nlSeen`)')
    && false === strpos($mgr, 'lastSeen')
    && false === strpos($page, 'lastSeen')
);
$t->check(
    'the schema step inserts FOGNETSERVICESLASTREAD with an empty default',
    false !== strpos($body, "('FOGNETSERVICESLASTREAD'")
    && false !== strpos($body, "do not change it.','','FOG Linux Service Logs')")
);

// ---- 6. The cap does not truncate silently ----------------------------
$data = methodBody($pageSrc, 'getnetleases');
$t->check(
    'recordsTotal is the real count, from total(true), the same rows as listing(true)',
    false !== strpos($data, "'recordsTotal' => \$manager->total(true)")
    && false !== strpos(methodBody($mgr, 'total'), 'COUNT(*)')
);
$t->check(
    'the page says "Showing the first N of M leases." when the total is over the cap',
    false !== strpos($page, 'Showing the first %s of %s leases.')
    && false !== strpos($page, '$total > NetworkLeaseManager::MAX_LISTED')
);
$t->check(
    'the list is ordered by nlExpires DESC with NULL first, not by server',
    false !== strpos(methodBody($mgr, 'listing'), '(`nlExpires` IS NULL) DESC,`nlExpires` DESC')
    && false === strpos(methodBody($mgr, 'listing'), 'ORDER BY `nlServer`')
);

// ---- 5. A hidden host is not "Unregistered" ---------------------------
$t->check(
    'the page labels a host out of scope "Not in your sites", else "Unregistered"',
    false !== strpos($data, "_('Not in your sites')")
    && false !== strpos($data, "_('Unregistered')")
    && false !== strpos($data, "\$lease['hostHidden']")
);
$t->check(
    'hostsByMAC() matches unscoped and marks the host not visible, rather than leaving it out',
    false !== strpos(methodBody($mgr, 'hostsByMAC'), "'visible' => \$seen")
    && false === strpos(methodBody($mgr, 'hostsByMAC'), 'continue;')
);
$t->check(
    'the grid shows the server\'s hostNote when there is no link',
    false !== strpos($js, 'row.hostNote')
);
$t->check(
    'the pass of the master replaces its own rows only: DELETE with WHERE nlEngine <> import (the imported rows stay)',
    false !== strpos(methodBody($mgr, 'replaceAll'), "DELETE FROM `networkLeases` WHERE `nlEngine` <> '")
    && false !== strpos(methodBody($mgr, 'replaceAll'), 'self::ENGINE_IMPORT'));

$t->finish();
