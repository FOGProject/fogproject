<?php
/**
 * The wiring of "Reserve a group" on Network -> Reservations.
 *
 * #2267 slice 4. tests/network-reservations-groupplan.test.php runs the pure
 * plan. What it cannot see is a gate that was never wired up, so each check
 * here pins one line the feature stands on, and each fails when that line
 * is taken out:
 *
 *   A  both permissions (settings.edit and group.view) precede every read of
 *      a group, a host, a MAC or a lease, in the preview and the commit
 *   B  CSRF, the dispatch, and that the preview writes nothing
 *   C  the commit: validate() for each row, add only, one audit row each
 *   D  the button and the modal exist only for a user who holds both
 *   E  the page script builds the preview table with text, never HTML
 *
 * Usage: php tests/network-reservations-groupwiring.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-reservations-groupwiring');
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
        '/function ' . preg_quote($name, '/') . '\((?:[^()]|\([^()]*\))*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}
/**
 * Whether needle $a is found, needle $b is found, and $a comes first. A bare
 * strpos() "<" passes when either is false, so this requires both.
 *
 * @param string $hay the text
 * @param string $a   the needle that must come first
 * @param string $b   the needle that must come after
 *
 * @return bool
 */
$before = function ($hay, $a, $b) {
    $pa = strpos($hay, $a);
    $pb = strpos($hay, $b);
    return false !== $pa && false !== $pb && $pa < $pb;
};

$post = methodBody($pageSrc, 'netreservationsPost');
// The dispatcher, the gated loader of the plan, and the commit loop.
$dispatch = methodBody($pageSrc, '_reservationGroup');
$group = methodBody($pageSrc, '_reservationGroupLoad');
$commit = methodBody($pageSrc, '_reservationGroupCommit');
$view = methodBody($pageSrc, '_reservationsView');
$table = methodBody($pageSrc, '_reservationsTable');
$modals = methodBody($pageSrc, '_reservationModals');
$t->check(
    'the three group methods and the page methods were found',
    '' !== $dispatch && '' !== $group && '' !== $commit && '' !== $post && '' !== $view && '' !== $modals
);

// ---- A: the permissions come first ---------------------------------------
$t->check(
    'the sub still needs settings.edit on a POST, with no Authorization override',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netreservations', true)
    && false === stripos($src('src/Auth/Authorization.php'), 'reserveagroup')
    && false === stripos($src('src/Auth/Authorization.php'), 'grouppreview')
);
$t->check(
    'the loader checks settings.edit and group.view, and refuses with 403',
    false !== strpos($group, "Authorization::refuses('settings.edit')")
    && false !== strpos($group, "Authorization::refuses('group.view')")
    && false !== strpos($group, 'HTTP_FORBIDDEN')
);
$t->check(
    'the dispatcher does nothing before the loader: its first statement is the load call',
    1 === preg_match('/^\s*\$loaded = \$this->_reservationGroupLoad\(/', $dispatch)
);
$t->check(
    'the dispatcher reads nothing itself before the load: its reads (requestParam, the commit) come after it',
    $before($dispatch, '$this->_reservationGroupLoad(', 'self::requestParam(')
    && $before($dispatch, '$this->_reservationGroupLoad(', '$this->_reservationGroupCommit(')
    && $before($dispatch, '$this->_reservationGroupLoad(', '->_netReservationError(')
);
$t->check(
    'the commit helper and the dispatcher check no permission of their own and read no group, host, MAC or lease',
    false === strpos($commit, 'Route::getIds(')
    && false === strpos($commit, 'currentByMAC(')
    && false === strpos($dispatch, 'Route::getIds(')
    && false === strpos($dispatch, 'currentByMAC(')
    && false === strpos($dispatch, '->all()')
);
$t->check(
    'the commit helper is called from the dispatcher only',
    1 === substr_count($pageSrc, '$this->_reservationGroupCommit(')
    && false !== strpos($dispatch, '$this->_reservationGroupCommit(')
);
$t->check(
    'the loader is called from the dispatcher only',
    1 === substr_count($pageSrc, '$this->_reservationGroupLoad(')
    && false !== strpos($dispatch, '$this->_reservationGroupLoad(')
);
$reads = [
    'self::requestParam(',
    'Route::getIds(',
    'GroupManagement::overviewVisibleIds(',
    'Authorization::scopedObjectWhere(',
    '->currentByMAC(',
    '->all()',
    'NetworkReservations::groupPlan(',
];
foreach ($reads as $read) {
    $t->check(
        "settings.edit precedes the read $read, in both actions",
        $before($group, "Authorization::refuses('settings.edit')", $read)
    );
    $t->check(
        "group.view precedes the read $read, in both actions",
        $before($group, "Authorization::refuses('group.view')", $read)
    );
}
$t->check(
    'the 403 is sent before the first read',
    $before($group, 'HTTP_FORBIDDEN', 'Route::getIds(')
);
$t->check(
    'one method serves both actions, so the checks cannot be skipped by one of them',
    1 === preg_match("/in_array\(\\\$action, \['grouppreview', 'groupadd'\], true\)/", $post)
    && false !== strpos($post, '$this->_reservationGroup(')
);
$t->check(
    'the group is looked up through the Site scope: Route::getIds on group, and the host scope on the members',
    false !== strpos($group, "Route::getIds('group'")
    && false !== strpos($group, "Authorization::scopedObjectWhere('host'")
);
$t->check(
    'a group that is not found ends in 404 before any host is read',
    $before($group, 'HTTP_NOT_FOUND', "'groupassociation'")
);

// ---- B: CSRF, the dispatch, the preview writes nothing ---------------------
$t->check('the POST checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the dispatch comes after the settings.edit gate of the POST',
    $before($post, "Authorization::refuses('settings.edit')",'$this->_reservationGroup(')
);
$t->check(
    'the dispatch comes before the single-row actions',
    $before($post, '$this->_reservationGroup(', "in_array(\$action, ['delete', 'toggle'], true)")
);
$t->check(
    'the preview answers with rows and ends before the commit helper is called',
    $before($dispatch, "'rows' => \$rows", '$this->_reservationGroupCommit(')
    && $before($dispatch, "'grouppreview' === \$action", "'rows' => \$rows")
);
$t->check(
    'neither the dispatcher nor the loader writes: no add, edit, remove, setEnabled or lease write',
    false === strpos($dispatch . $group, '->add(')
    && false === strpos($dispatch . $group, '->edit(')
    && false === strpos($dispatch . $group, '->remove(')
    && false === strpos($dispatch . $group, '->setEnabled(')
    && false === strpos($dispatch . $group, '->replaceAll(')
);
$t->check(
    'the preview shows the proposed address as well as the lease',
    false !== strpos($dispatch, "'address' => \$row['address']")
    && false !== strpos($dispatch, "'lease' => \$row['lease']")
);

// ---- C: the commit ---------------------------------------------------------
$t->check('the commit helper body was found', strlen($commit) > 400);
$t->check(
    'the commit validates each row with NetworkReservations::validate() before it adds',
    $before($commit, 'foreach ($plan as $planRow)', 'NetworkReservations::validate(')
    && $before($commit, 'NetworkReservations::validate(', '$manager->add(')
);
$t->check(
    'the commit validates against $manager->all() as it is now, inside the loop',
    $before($commit, 'foreach ($plan as $planRow)', '$manager->all(),')
    && $before($commit, '$manager->all(),', '$manager->add(')
);
$t->check(
    'a row that fails validate() is skipped: the add sits after a `continue` on errors',
    1 === preg_match("/if \(\[\] !== \\\$result\['errors'\]\) \{\s*\+\+\\\$skipped;\s*continue;\s*\}/", $commit)
);
$t->check(
    'only a row the plan marked add is written: the row committed for a MAC is its first add row',
    false !== strpos($commit, "if ('add' === \$row['verdict'] && !isset(\$addOf[\$row['mac']]))")
    && $before($commit, "\$row = \$addOf[\$mac] ?? null;", '$manager->add(')
);
$t->check(
    'the commit stores the proposed address of the row and never reads the lease',
    false !== strpos($commit, "'address' => \$row['address']")
    && false === strpos($commit, "\$row['lease']")
);
$t->check(
    'a duplicate-key refusal is counted as skipped',
    1 === preg_match('/duplicateField\(\$ex\)\) \{\s*throw \$ex;\s*\}\s*\+\+\$skipped;/', $commit)
);
$t->check(
    'groupPlan() never picks another address: a host is reserved where it is or not at all',
    (function () {
        $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/NetworkReservations.php');
        $from = strpos($src, 'public static function groupPlan(');
        $to = false === $from ? false : strpos($src, "\n    }\n", $from);
        $body = false !== $from && false !== $to ? substr($src, $from, $to - $from) : '';
        return '' !== $body && false === strpos($body, 'suggestV4(')
            && false !== strpos($body, '$address = $leaseOf[$client];');
    })()
);
$t->check(
    'the loader leaves a pending MAC out, and normalizes no MAC itself',
    false !== strpos($group, "['hostID', 'mac', 'pending']")
    && false !== strpos($group, "(int)\$row['pending'] > 0")
    && false === strpos($group, 'str_replace(')
    && false === strpos($group, 'strtolower(')
    && false !== strpos($group, 'NetworkReservations::canonicalMac(')
);
$t->check(
    'only a MAC the user saw as "will add" is written, and only at the address the preview showed',
    $before($commit, '!isset($want[$mac])', '$manager->add(')
    && $before($commit, '!== $want[$mac]', '$manager->add(')
);
$t->check(
    'the stored row is the validated values, not the posted text',
    false !== strpos($commit, '$manager->add($values,')
);
$t->check(
    'the commit audits each added row, after the add, inside the loop, as a single add does',
    $before($commit, '$manager->add(', "\$audit(\n                'netreservation.added'")
    && $before($commit, "'netreservation.added'", '++$added')
    && 1 === substr_count($commit, "'netreservation.added'")
);
$t->check(
    'a duplicate-key refusal skips the row; any other error is thrown',
    false !== strpos($commit, 'NetworkReservationManager::duplicateField($ex)')
    && false !== strpos($commit, 'throw $ex;')
);
$t->check(
    'the commit only adds: no edit, remove, setEnabled or lease write in the group method',
    false === strpos($commit, '->edit(')
    && false === strpos($commit, '->remove(')
    && false === strpos($commit, '->setEnabled(')
    && false === strpos($commit, '->replaceAll(')
    && false === strpos($commit, 'INSERT')
    && false === strpos($commit, 'UPDATE')
);
$t->check(
    'the answer counts the rows added and skipped',
    false !== strpos($dispatch, "'added' => \$added")
    && false !== strpos($dispatch, "'skipped' => \$skipped")
);
$t->check('no $foglang in the group methods or the modal', false === strpos($dispatch . $group . $commit . $modals, '$foglang'));

// ---- D: the button and the modal -------------------------------------------
$t->check(
    'the button exists only for a user who holds settings.edit (the reservation buttons) and group.view',
    1 === preg_match("/\\\$canGroup = \\\$canEdit && Authorization::can\('group.view'\);/", $view)
    && false !== strpos($view, '$this->_reservationsTable($canEdit, $canGroup)')
    && $before($table, 'if ($canEdit) {', 'if ($canGroup) {')
    && $before($table, 'if ($canGroup) {', "'reservationGroup'")
);
$t->check(
    'Reserve a group is btn-secondary, emitted after the primary Add, so it lands left of it',
    $before($table, "'reservationAdd'", "'reservationGroup'")
    && 1 === preg_match("/'reservationGroup',\s*_\('Reserve a group'\),\s*'btn btn-secondary float-end/", $table)
    && 1 === preg_match("/'reservationAdd',\s*_\('Add reservation'\),\s*'btn btn-primary float-end'/", $table)
);
$t->check(
    'the group list is read only inside the modal block that needs $canGroup',
    $before($modals, 'if ($canGroup) {', "Route::getIds('group'")
    && 1 === substr_count($modals, "Route::getIds('group'")
);
$t->check(
    'the group name is escaped with $e() in the option',
    false !== strpos($modals, "\$e(\$group['name'])")
);
$t->check(
    'the modal dismiss is float-start outline-secondary and the commit is primary',
    1 === preg_match("/'reservationGroupCancel',\s*_\('Cancel'\),\s*'btn btn-outline-secondary float-start'/", $modals)
    && 1 === preg_match("/'reservationGroupAdd',\s*_\('Reserve'\),\s*'btn btn-primary float-end'/", $modals)
);

// ---- E: the script builds cells with text ----------------------------------
$js = $src('management/js/fog/network/fog.network.netreservations.js');
// Both markers must be found: a missing start marker must not fall back to
// the top of the file.
$from = strpos($js, 'Reserve a group (#2267 slice 4)');
$to = strpos($js, "\$('#reservationSave').on(");
$part = false !== $from && false !== $to ? substr($js, $from, $to - $from) : '';
$t->check('the group part of the script was found', false !== $from && $to > $from && strlen($part) > 500);
$t->check(
    'the group part builds every cell with .text()',
    substr_count($part, '.text(String(row.') >= 6
    && false !== strpos($part, '.text(String(row.address))')
);
$t->check(
    'no translated fragment is joined in the script: the count is one msgid "Reserve %d", the verdict and the message are separate cells',
    false !== strpos($part, "groupLabels.data('reserveN')")
    && false !== strpos($part, ".replace('%d'")
    && false === strpos($part, "' ' +")
    && false === strpos($part, "': ' +")
    && false === strpos($part, "data('reserve') +")
    && false !== strpos($modals, "_('Reserve %d')")
    && false !== strpos($modals, "_('Proposed address')")
);
$t->check(
    'and uses no .html(, innerHTML, insertAdjacentHTML or HTML string for server data',
    false === strpos($part, '.html(')
    && false === stripos($part, 'innerHTML')
    && false === stripos($part, 'insertAdjacentHTML')
    && false === strpos($part, "'<td>")
    && false === strpos($part, "+ row.")
);
$t->check(
    'the commit sends the group and each "add" row\'s MAC with the address the preview showed to groupadd',
    false !== strpos($part, "action: 'groupadd'")
    && false !== strpos($part, 'picks: groupPicks')
    && false !== strpos($part, 'groupPicks[String(row.mac)] = String(row.address);')
    && false !== strpos($part, "action: 'grouppreview'")
);

$t->finish();
