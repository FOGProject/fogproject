<?php
/**
 * Adding or removing a server name takes its own permission, network.dns.
 *
 * #2313. The DNS Names page adds and removes a name that the root daemon puts
 * in the web certificate and the vhost. "May change a setting" is not "may
 * issue this server's web certificate again", so the POST resolves to
 * network.dns and not to settings.edit. The read of the page does not change:
 * it stays on settings.view, as the page was before the write existed. The
 * permission arrives the way network.vlan did: a new action, seeded by no
 * schema step, held by nobody but '*' until an administrator grants it.
 *
 * The permission half is EXECUTED: resolvePagePermission() is the call the
 * router makes, so a map entry edited back, or a registry node dropped, fails
 * here. A grep for the string would pass on a page rewired around it.
 *
 * Boots through FogTestHarness with a fake DB, as
 * tests/network-vlan-permission.test.php does.
 *
 * Usage: php tests/network-dns-permission.test.php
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

FogTestHarness::boot('network-dns-permission');
FogTestHarness::fakeDb();

$t = new FogChecks();

$get = Authorization::resolvePagePermission('network', 'netdns', false);
$post = Authorization::resolvePagePermission('network', 'netdns', true);
$t->check('the page read (GET ?node=network&sub=netdns) stays on settings.view', 'settings.view' === $get);
$t->check('a write to it (POST) resolves to network.dns', 'network.dns' === $post);
$t->check('the write is not a settings grant', 0 !== strpos((string)$post, 'settings.'));
$t->check(
    'the sibling pages are untouched: netservices reads settings.view and netsettings writes settings.edit',
    'settings.view' === Authorization::resolvePagePermission('network', 'netservices', false)
    && 'settings.edit' === Authorization::resolvePagePermission('network', 'netsettings', true)
);
$t->check(
    'the neighboring override is untouched: the VLANs page still takes network.vlan on both verbs',
    'network.vlan' === Authorization::resolvePagePermission('network', 'netvlans', false)
    && 'network.vlan' === Authorization::resolvePagePermission('network', 'netvlans', true)
);

$registry = Authorization::coreRegistry();
$t->check(
    "the registry declares a 'network' node with the dns action, beside vlan",
    in_array('dns', (array)($registry['network'] ?? []), true)
    && in_array('vlan', (array)($registry['network'] ?? []), true)
);

// Deny by default: no schema step may seed it into a role.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
$t->check('no schema step seeds network.dns into a role', false === strpos($schema, 'network.dns'));

$t->finish();
