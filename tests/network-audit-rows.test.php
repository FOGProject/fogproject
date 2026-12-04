<?php
/**
 * NetworkAuditRows: the audit rows of the Network pages (#2313).
 *
 * The expected arrays below are the rows the pages wrote before the builders
 * were extracted (the closures of netreservationsPost(), netscopesPost() and
 * netvlansPost(), and the record in netsettingsPost()), copied from that code.
 * The pages and the network profile writer now call the builders, so a row
 * cannot differ between a page save and an import.
 *
 * Usage: php tests/network-audit-rows.test.php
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

use FOG\Audit\Audit;
use FOG\Net\NetworkAuditRows as R;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-audit-rows');
FogTestHarness::fakeDb();
$t = new FogChecks();

$t->check(
    'a scope row is the row netscopesPost() wrote',
    [
        'type' => 'netscope.added', 'subjectType' => 'setting', 'subjectID' => 5,
        'subjectLabel' => 'dhcp scope', 'permission' => 'settings.edit',
        'text' => 'Branch 10.20.0.0/24', 'renderable' => 1,
    ] === R::setting('netscope.added', 5, 'dhcp scope', 'Branch 10.20.0.0/24')
);
$t->check(
    'a reservation row is the row netreservationsPost() wrote',
    [
        'type' => 'netreservation.changed', 'subjectType' => 'setting', 'subjectID' => 9,
        'subjectLabel' => 'dhcp reservation', 'permission' => 'settings.edit',
        'text' => 'v4 aa:bb:cc:dd:ee:01 192.0.2.50', 'renderable' => 1,
    ] === R::setting('netreservation.changed', 9, 'dhcp reservation', 'v4 aa:bb:cc:dd:ee:01 192.0.2.50')
);
$t->check(
    'a DNS record row is the row netdnsrecordsPost() wrote, and it carries network.dns, not settings.edit',
    [
        'type' => 'netdnsrecord.added', 'subjectType' => 'setting', 'subjectID' => 4,
        'subjectLabel' => 'dns record', 'permission' => 'network.dns',
        'text' => 'host pc1.lab.test', 'renderable' => 1,
    ] === R::dnsRecord('netdnsrecord.added', 4, 'host pc1.lab.test')
);
$t->check('the DNS record detail is cut at Audit::MAX_DETAIL', Audit::MAX_DETAIL === strlen(R::dnsRecord('t', 1, str_repeat('x', Audit::MAX_DETAIL + 50))['text']));
$long = str_repeat('x', Audit::MAX_DETAIL + 50);
$t->check('the detail is cut at Audit::MAX_DETAIL', Audit::MAX_DETAIL === strlen(R::setting('t', 1, 'l', $long)['text']));
$t->check(
    'a settings request row is the row netsettingsPost() wrote',
    [
        'type' => 'netsettings.requested', 'subjectType' => 'setting', 'subjectID' => 3,
        'subjectLabel' => 'network settings', 'permission' => 'settings.edit',
        'text' => '{"DHCP_lease_time":"7200"}', 'renderable' => 1,
    ] === R::settingsRequested(3, ['DHCP_lease_time' => '7200'])
);
$t->check(
    'a VLAN row is the row netvlansPost() wrote',
    [
        'type' => Audit::VLAN_REQUESTED, 'subjectType' => 'networkVlan', 'subjectID' => 4,
        'subjectLabel' => 'eth2.30', 'permission' => 'network.vlan',
        'outcome' => Audit::ALLOWED, 'affectedCount' => 1,
        'text' => 'add eth2.30 10.30.0.1/24', 'renderable' => 1,
    ] === R::vlan(Audit::VLAN_REQUESTED, ['id' => 4, 'parent' => 'eth2', 'vid' => 30], 'add eth2.30 10.30.0.1/24', Audit::ALLOWED)
);
$t->check(
    'a VLAN refusal with no row has no id and no label',
    [
        'type' => Audit::VLAN_REFUSED, 'subjectType' => 'networkVlan', 'subjectID' => 0,
        'subjectLabel' => '', 'permission' => 'network.vlan',
        'outcome' => Audit::DENIED, 'affectedCount' => 1,
        'text' => 'add refused: vid=invalid', 'renderable' => 1,
    ] === R::vlan(Audit::VLAN_REFUSED, [], 'add refused: vid=invalid', Audit::DENIED)
);

// The pages and the writer call the builders, and build no row of their own.
$web = dirname(__DIR__) . '/packages/web/src';
$page = (string)file_get_contents($web . '/Pages/NetworkManagement.php');
$writer = (string)file_get_contents($web . '/Net/NetworkProfileDbWriter.php');
foreach (['dhcp scope', 'dhcp reservation', 'network settings'] as $label) {
    $t->check("the page builds no '$label' row by hand", false === strpos($page, "'subjectLabel' => '$label'"));
    $t->check("the writer builds no '$label' row by hand", false === strpos($writer, "'subjectLabel' => '$label'"));
}
$t->check('the page builds no VLAN row by hand', false === strpos($page, "'subjectType' => 'networkVlan'"));
$t->check('the writer builds no VLAN row by hand', false === strpos($writer, "'subjectType' => 'networkVlan'"));
$t->check(
    'the page calls each builder',
    substr_count($page, 'NetworkAuditRows::setting(') >= 2
    && false !== strpos($page, 'NetworkAuditRows::settingsRequested(')
    && false !== strpos($page, 'NetworkAuditRows::vlan(')
);
$t->check(
    'the writer calls each builder',
    false !== strpos($writer, 'NetworkAuditRows::setting(')
    && false !== strpos($writer, 'NetworkAuditRows::settingsRequested(')
    && false !== strpos($writer, 'NetworkAuditRows::vlan(')
);

$t->finish();
