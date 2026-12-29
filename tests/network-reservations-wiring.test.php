<?php
/**
 * The DHCP reservations wiring that guards a security property: the permission
 * of the reads and of the writes, CSRF, no upsert, no REST route, the escaping
 * and the trust guard.
 *
 * #2267 phase 4b. tests/network-reservations-validator.test.php runs the
 * validator, and tests/network-reservations-apply.test.php runs the daemon's
 * write. What they cannot see is a gate that was never wired up, so each check
 * here is one of those, and each fails when the line it pins is taken out.
 *
 * Usage: php tests/network-reservations-wiring.test.php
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

FogTestHarness::boot('network-reservations-wiring');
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

// ---- Permissions, through the real resolvers ---------------------------
$t->check(
    'sub netreservations on a POST needs settings.edit',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netreservations', true)
);
$t->check(
    'and on a GET settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netreservations', false)
);
$t->check(
    'the list sub getnetreservations needs settings.view, and checks authorization and CSRF first',
    'settings.view' === Authorization::resolvePagePermission('network', 'getnetreservations', false)
    && 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', methodBody($pageSrc, 'getnetreservations'))
);
$t->check(
    'Authorization.php does not name the sub, so no override was added',
    false === stripos($src('src/Auth/Authorization.php'), 'netreservations')
);

// ---- Not a REST class, and no upsert ---------------------------------------
$t->check(
    'networkreservation is not in Route::$validClasses',
    !in_array('networkreservation', array_map('strtolower', Route::$validClasses), true)
);
$mgrCode = (string)preg_replace(
    ['#/\*.*?\*/#s', '#//[^\n]*#'],
    '',
    $src('src/Managers/NetworkReservationManager.php')
    . $src('src/Managers/NetworkRowManager.php')
);
$t->check(
    'the manager has no upsert: no ON DUPLICATE KEY, REPLACE or INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE/i', $mgrCode)
);

// ---- The save and the page -----------------------------------------------
$post = methodBody($pageSrc, 'netreservationsPost');
$t->check('the write checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the write checks settings.edit itself, before it reads anything',
    // Both are found: a bare strpos() < strpos() passes when the first is
    // missing, because false < int is true.
    false !== strpos($post, "Authorization::refuses('settings.edit')")
    && false !== strpos($post, 'filter_input(')
    && strpos($post, "Authorization::refuses('settings.edit')") < strpos($post, 'filter_input(')
    && false !== strpos($post, 'HTTP_FORBIDDEN')
);
$t->check(
    'the write validates with NetworkReservations::validate() and stores only result[values]',
    false !== strpos($post, 'NetworkReservations::validate(')
    && false !== strpos($post, "\$values = \$result['values']")
    && false !== strpos($post, '$manager->add($values,')
    && false !== strpos($post, '$manager->edit($id, $values,')
);
$view = methodBody($pageSrc, '_reservationsView');
$rowsSrc = methodBody($pageSrc, '_reservationRows');
$tableSrc = methodBody($pageSrc, '_reservationsTable');
// tests/network-tables-js.test.sh proves that the script escapes the text
// columns.
$t->check(
    'the FOG host is HTML: the host name is used once, through $e()',
    false !== strpos($rowsSrc, "\$e(\$r['hostName'])")
    && 1 === substr_count($rowsSrc, "\$r['hostName']")
    && false !== strpos($rowsSrc, "\$e(_('Not in your sites'))")
);
$t->check(
    'and the script puts no other column on the page unescaped',
    1 === preg_match_all("/data: '(\w+)'/", $src('management/js/fog/network/fog.network.netreservations.js'), $m)
    && ['host'] === $m[1]
);
$t->check(
    'getnetreservations() answers with the rows, and the page draws the table with no row of its own',
    false !== strpos(methodBody($pageSrc, 'getnetreservations'), "['data' => \$this->_reservationRows()]")
    && false !== strpos($view, '$this->_reservationsTable($canEdit, $canGroup)')
    && false === strpos($view, '->listing()')
);

// ---- A reservation in a scope's subnet (#2313) -----------------------------
$t->check(
    'the save validates against the ENABLED scopes, so a disabled scope holds no reservation',
    1 === preg_match('/NetworkReservations::validate\(.*?\(new NetworkScopeManager\(\)\)->enabled\(\)\s*\);/s', $post)
);
$t->check(
    'the page shows a Network column, derived from the address by scopeForAddress()',
    false !== strpos($rowsSrc, '_reservationNetwork(')
    && false !== strpos($tableSrc, "_('Network')")
    && false !== strpos(methodBody($pageSrc, '_reservationNetwork'), 'NetworkReservations::networkOf(')
);
$errText = methodBody($pageSrc, '_netReservationError');
$t->check(
    'outside_subnet names the address and the primary subnet; in_pool_isc_scope names the scope and its range; the primary in_pool_isc text is unchanged',
    false !== strpos($errText, "'%1\$s is outside the FOG subnet %2\$s and outside every '")
    && false !== strpos($errText, "'%1\$s is inside the range %2\$s - %3\$s of the scope %4\$s. '")
    && false !== strpos($errText, "'This address is inside the DHCP range, which ISC '")
);
$t->check(
    'the save hands the address messages their detail',
    false !== strpos($post, "\$result['detail']") && false !== strpos($post, "'address' === \$field ? \$detail : []")
);
$daemon = methodBody($src('src/Service/NetworkServiceRunner.php'), '_reconcileReservations');
$t->check(
    'the daemon hands reconcileReservations() the enabled scopes that did not fail',
    false !== strpos($daemon, '(new NetworkScopeManager())->enabled()')
    && false !== strpos($daemon, "'failed' !== ")
    && false !== strpos($daemon, 'self::reconcileReservations($rows, $log, $scopes)')
);

// ---- Reservations is its own page; Reserve still works on the leases page ---
$resPage = methodBody($pageSrc, 'netreservations');
$t->check(
    'netreservations() renders the card and does not redirect',
    false !== strpos($resPage, '$this->_reservationsView()')
    && false === strpos($resPage, 'redirect(')
    && false !== strpos($resPage, "\$this->title = _('Reservations');")
);
$t->check(
    'the card holds the table and both modals',
    false !== strpos($tableSrc, "'reservationsTable',")
    && false !== strpos($view, "\$modals['form'] . \$modals['delete']")
);
$leasePage = methodBody($pageSrc, 'netleases');
$t->check(
    'netleases() emits #reservations with the form modal only, not the table or the card',
    false !== strpos($leasePage, "\$this->_reservationsWrap(\$canEdit, \$modals['form'])")
    && false === strpos($leasePage, '_reservationsView')
    && false === strpos($leasePage, 'reservationsTable')
    && false === strpos($leasePage, "\$modals['delete']")
);
$t->check(
    'netleases() links to the Reservations page',
    false !== strpos($leasePage, '?node=network&sub=netreservations')
);
$pageClass = $src('src/Base/Page.php');
$t->check(
    'Page.php loads fog.network.netreservations.js for network/netleases, after the sub\'s own file',
    1 === preg_match(
        "/'network' === \\\$node && 'netleases' === \\\$sub\) \{\s*\\\$files\[\] = 'js\/fog\/network\/fog\.network\.netreservations\.js';/",
        $pageClass
    )
    && strpos($pageClass, '$files[] = $filepaths;')
        < strpos($pageClass, 'fog.network.netreservations.js')
);
$resJs = $src('management/js/fog/network/fog.network.netreservations.js');
$leaseJs = $src('management/js/fog/network/fog.network.netleases.js');
$t->check(
    'the reservation JS holds the Reserve selected click, reading the selected row from the lease grid',
    false !== strpos($resJs, "'#leaseReserve'")
    && false !== strpos($resJs, "\$('#dataTable').DataTable().row({selected: true})")
    && false !== strpos($resJs, '#reservationSave')
);
$t->check(
    'the leases JS keeps the grid only: no save, no form, no click handler',
    false === strpos($leaseJs, '#reservationSave')
    && false === strpos($leaseJs, 'openForm')
    && false === strpos($leaseJs, "'.lease-reserve'")
    && false === strpos($leaseJs, 'lease-reserve')
    && false !== strpos($leaseJs, "\$('#leaseReserve')")
);
$t->check(
    'the lease rows hold no button: Reserve selected and Create host from selected sit below the grid',
    false !== strpos($leasePage, "'leaseReserve'")
    && false !== strpos($leasePage, "'leaseCreateHost'")
    && 1 === preg_match("/'dataTable',\s*\\\$buttons,/", $leasePage)
    && false === strpos($leaseJs, '<button')
    && false === strpos($leaseJs, 'lease-create-host')
);
$t->check(
    'the menu lists Reservations after DHCP Leases and before DHCP Scopes in both copies',
    1 === preg_match("/'netleases' => _\('DHCP Leases'\),\s*'netreservations' => _\('Reservations'\),\s*'netscopes'/", $src('src/Base/FOGPage.php'))
    && 1 === preg_match("/'netleases' => _\('DHCP Leases'\),\s*'netreservations' => _\('Reservations'\),\s*'netscopes'/", $src('src/Hooks/SubMenuData.php'))
);

// ---- The trust guard -------------------------------------------------------
$runner = $src('src/Service/NetworkServiceRunner.php');
$t->check(
    'the trust guard lists .fogreservations when it exists',
    false !== strpos(methodBody($runner, 'trustEntries'), "'/.fogreservations'")
    && false !== strpos(methodBody($runner, 'trustEntries'), '@lstat($real')
);
$t->check(
    'the shared write path runs the script only after the trust decision',
    strpos(methodBody($runner, 'guardedWrite'), 'self::trustDecision(')
    < strpos(methodBody($runner, 'guardedWrite'), 'self::runScript(')
);

$t->finish();
