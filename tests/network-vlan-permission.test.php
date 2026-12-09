<?php
/**
 * Making a VLAN interface takes its own permission, network.vlan.
 *
 * #2313. The VLANs page adds and removes an interface that the root daemon
 * applies. "May change a setting" is not "may change this server's network",
 * and SIX page nodes already map onto settings.edit, so the page and its
 * writes resolve to network.vlan and not to settings.*. It arrives the way
 * system.pki did: a new action, seeded by no schema step, held by nobody but
 * '*' until an administrator grants it.
 *
 * The permission half is EXECUTED: resolvePagePermission() is the call the
 * router makes, so a map entry edited back, or a registry node dropped, fails
 * here. A grep for the string would pass on a page rewired around it.
 *
 * Boots through FogTestHarness with a fake DB, as
 * tests/certificate-management-permission.test.php does.
 *
 * Usage: php tests/network-vlan-permission.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-vlan-permission');
FogTestHarness::fakeDb();

$t = new FogChecks();

$get = Authorization::resolvePagePermission('network', 'netvlans', false);
$post = Authorization::resolvePagePermission('network', 'netvlans', true);
$t->check('the page (GET ?node=network&sub=netvlans) resolves to network.vlan', 'network.vlan' === $get);
$t->check('a write to it (POST) resolves to network.vlan', 'network.vlan' === $post);
$t->check('neither verb is a settings grant', 0 !== strpos((string)$get, 'settings.') && 0 !== strpos((string)$post, 'settings.'));
$t->check(
    'the sibling pages stay on settings: scopes read settings.view and write settings.edit',
    'settings.view' === Authorization::resolvePagePermission('network', 'netscopes', false)
    && 'settings.edit' === Authorization::resolvePagePermission('network', 'netscopes', true)
);
$t->check(
    'the neighboring override is untouched: the certificates POST is still system.pki',
    'system.pki' === Authorization::resolvePagePermission('about', 'certificates', true)
);

$registry = Authorization::coreRegistry();
$t->check("the registry declares a 'network' node with the vlan, dns and leaseimport actions", ['vlan', 'dns', 'leaseimport'] === ($registry['network'] ?? null));
$t->check('the node is core-owned', Authorization::isCoreOwnedNode('network'));

// Deny by default: no schema step may seed it into a role.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
$t->check('no schema step seeds network.vlan into a role', false === strpos($schema, 'network.vlan'));

$t->finish();
