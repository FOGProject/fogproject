<?php
/**
 * The DHCP Scopes form on a server that manages DHCP, and a site with no
 * network (#3688).
 *
 * THE RISK. The site-only form exists only on a server that does not manage
 * DHCP. A site with no network must be added and edited on every server, but
 * no other form may lose its checks on the way, and a scope that serves
 * addresses must not lose its network because the form was blank.
 *
 * Each case is a real POST to NetworkManagement::netscopesPost() in a php-cgi
 * child, on a scratch database (tests/lib/api-write-safety-db.php), with its
 * own .fognetwork file. The master node is this machine, so the page accepts
 * the write.
 *
 * Needs FOG_TEST_DSN, php-cgi and one IPv4 address that is not loopback. A run
 * without them prints SKIP.
 *
 * Usage: php tests/site-without-network-post-db.test.php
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

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Pages\NetworkManagement;

if (false !== getenv('SITE_BASE_DIR')) {
    define('FOG_BASE_DIR', (string)getenv('SITE_BASE_DIR'));
}
require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    FogTestHarness::boot('site-without-network-post');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    $user = new User(1);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $_SESSION['_csrf_token'] = 'test-token';
    (new \ReflectionClass(NetworkManagement::class))
        ->newInstanceWithoutConstructor()
        ->netscopesPost();
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP site without network post: FOG_TEST_DSN not set\n";
    exit(0);
}
$own = '';
$iface = '';
foreach ((array)net_get_interfaces() as $name => $info) {
    foreach ((array)($info['unicast'] ?? []) as $entry) {
        $address = (string)($entry['address'] ?? '');
        if ('lo' !== $name && '' === $own && false !== filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            list($own, $iface) = [$address, (string)$name];
        }
    }
}
if ('' === $own) {
    echo "SKIP site without network post: this machine has no IPv4 address\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$dir = trim((string)shell_exec('mktemp -d'));
if (!is_dir($dir)) {
    $t->check('mktemp made a directory', false);
    $t->finish();
}
register_shutdown_function(function () use ($dir) {
    @unlink($dir . '/.fognetwork');
    @rmdir($dir);
});
file_put_contents(
    $dir . '/.fognetwork',
    "NET_interface='$iface'\nNET_fog_server_ip='$own'\nNET_subnet_mask='255.255.255.0'\n"
    . "DHCP_enabled='yes'\nDHCP_engine='dnsmasq'\n"
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`,`ngName`) VALUES (2,'siteb')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`,`ngmMemberName`,`ngmGroupID`,`ngmIsMasterNode`,`ngmIsEnabled`,'
    . "`ngmRootPath`,`ngmFTPPath`,`ngmHostname`,`ngmUser`,`ngmPass`) VALUES (4,'master',2,1,1,'/images','/images','$own','fog','x')"
);
$pdo->exec("INSERT INTO `regProfiles` (`rpID`,`rpName`,`rpSlug`,`rpMask`) VALUES (7,'Lab','lab','LAB-##')");

$post = function (array $fields) use ($db, $dir) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/management/index.php',
        http_build_query($fields),
        [
            'SITE_BASE_DIR' => $dir,
            'HTTP_X_CSRF_TOKEN' => 'test-token',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
        ],
        false
    );
    $json = (array)json_decode($r['body'], true);
    return [$r['status'], (array)($json['errors'] ?? []), substr($r['body'], 0, 300) . $r['log']];
};
// The whole DHCP form, as the browser posts it.
$form = function (array $over = []) {
    return $over + [
        'action' => 'add', 'id' => '0', 'name' => 'Annex', 'description' => '', 'family' => 'v4', 'vlan' => '',
        'kind' => 'relay', 'interface' => '', 'network' => '', 'prefix' => '', 'rangeStart' => '', 'rangeEnd' => '',
        'router' => '', 'dns' => '', 'leaseTime' => '', 'regProfileID' => '', 'storageNodeIDs' => ['4'], 'storageGroupID' => ''
    ];
};
$full = ['network' => '198.18.5.0', 'prefix' => '24', 'rangeStart' => '198.18.5.10', 'rangeEnd' => '198.18.5.20', 'router' => '198.18.5.1'];
$row = function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `networkScopes` WHERE `nsName` = ?');
    $q->execute([$name]);
    return $q->fetch(\PDO::FETCH_ASSOC) ?: null;
};

list($status, $errors, $seen) = $post($form());
$annex = $row('Annex');
if (!$t->check(
    "a blank form is saved as a site with no network, disabled ($status $seen)",
    200 === $status && null !== $annex && null === $annex['nsNetwork'] && null === $annex['nsPrefix'] && 0 === (int)$annex['nsEnabled']
)) {
    $t->finish();
}
$id = (string)$annex['nsID'];
list($status) = $post($form(['name' => 'Annex 6', 'family' => 'v6']));
$t->check('the same with IPv6 chosen', 200 === $status && null !== $row('Annex 6') && null === $row('Annex 6')['nsNetwork']);

// Any other form keeps the full checks.
foreach ([
    'a network with no range' => ['network' => '198.18.5.0', 'prefix' => '24'],
    'a prefix alone' => ['prefix' => '24'],
    'a network alone' => ['network' => '198.18.5.0'],
    'a range with no network' => ['rangeStart' => '198.18.5.10', 'rangeEnd' => '198.18.5.20'],
    'a router alone' => ['router' => '198.18.5.1'],
    'a space in the network' => ['network' => ' '],
] as $label => $over) {
    list($status, $errors) = $post($form($over + ['name' => 'Refused']));
    $t->check("$label is refused", 422 === $status && [] !== $errors && null === $row('Refused'));
}
// A typed DNS server or lease time is not dropped: the admin sees that the
// network is missing.
foreach (['DNS servers' => ['dns' => '198.18.5.2'], 'lease time' => ['leaseTime' => '3600']] as $label => $over) {
    list($status, $errors) = $post($form($over + ['name' => 'Refused']));
    $t->check("only $label typed is refused on the network", 422 === $status && isset($errors['network']) && null === $row('Refused'));
}
list($status, $errors) = $post($form(['name' => 'Refused', 'storageNodeIDs' => []]));
$t->check('a blank form with no nodes is refused on the nodes', 422 === $status && ['storageNodeIDs'] === array_keys($errors));
list($status, $errors) = $post($form(['name' => 'Refused', 'regProfileID' => '7']));
$t->check('a blank form with a registration profile is refused on it', 422 === $status && ['regProfileID'] === array_keys($errors));

// A stored site with no network is edited, then made a DHCP scope.
list($status) = $post($form(['action' => 'edit', 'id' => $id, 'name' => 'Annex B', 'description' => 'moved',
    'storageNodeIDs' => [], 'storageGroupID' => '2', 'bootFiles' => '1']));
$now = $row('Annex B');
$t->check(
    'the name, description, nodes and boot files of the site are edited',
    200 === $status && null !== $now && $id === (string)$now['nsID'] && 'moved' === $now['nsDescription'] && null === $now['nsNetwork']
    && 2 === (int)$now['nsStorageGroupID'] && 1 === (int)$now['nsBootFiles'] && 0 === (int)$now['nsEnabled']
);
list($status, , $seen) = $post($form(['action' => 'edit', 'id' => $id, 'name' => 'Annex B'] + $full));
$now = $row('Annex B');
$t->check(
    "the site gets a full DHCP configuration ($status $seen)",
    200 === $status && '198.18.5.0' === $now['nsNetwork'] && 24 === (int)$now['nsPrefix'] && '198.18.5.10' === $now['nsRangeStart']
);

// The scope has a range now: a blank form does not take its network.
list($status, $errors) = $post($form(['action' => 'edit', 'id' => $id, 'name' => 'Annex B']));
$t->check(
    'a blank form on a scope with a range is refused, with the reason',
    422 === $status && 0 === strpos((string)($errors['network'] ?? ''), 'This scope has an address range, so it cannot lose its network.')
    && $now === $row('Annex B')
);

// A menu limit keeps the network of a site too. Only edit() checks it.
$pdo->exec("UPDATE `networkScopes` SET `nsName` = 'Limit', `nsFamily` = 'v4', `nsNetwork` = '198.18.6.0', `nsPrefix` = 24 WHERE `nsName` = 'Annex 6'");
$limit = $row('Limit');
$pdo->exec('INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) VALUES (1,' . (int)$limit['nsID'] . ')');
list($status, $errors, $seen) = $post($form(['action' => 'edit', 'id' => (string)$limit['nsID'], 'name' => 'Limit']));
$t->check(
    "a blank form on a menu limit is refused on the network, with the reason ($status $seen)",
    422 === $status && 0 === strpos((string)($errors['network'] ?? ''), 'Menu entries are limited to this network.')
    && $limit === $row('Limit')
);

$t->finish();
