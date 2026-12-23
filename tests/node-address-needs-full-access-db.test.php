<?php
/**
 * Only a user with full access adds, changes or removes a storage node's
 * extra address (nodeAddresses), as for the node's primary address.
 *
 * The class has no REST route, so this drives the real Addresses tab of the
 * storage node page, and the model for what the tab does not reach.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/node-address-needs-full-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\NodeAddress;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node address needs full access: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('node_address');
$t = new FogChecks();
// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);

class NafPage extends \FOG\Pages\StorageNodeManagement
{
    use EfdPageStub;
}

$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`,"
    . " `ngmUser`, `ngmPass`) VALUES (1, 'n1', 1, '192.0.2.1', '/images', '/images', 'u', 'p'),"
    . " (2, 'n2', 1, '192.0.2.2', '/images', '/images', 'u', 'p')"
);
$reset = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec(
        'INSERT INTO `nodeAddresses` (`naID`, `naStorageNodeID`, `naAddress`, `naFamily`, `naInterface`)'
        . " VALUES (1, 1, '2001:db8::10', 6, 'eth0')"
    );
};
$rows = static function () use ($pdo) {
    return $pdo->query('SELECT `naStorageNodeID`, `naAddress`, `naInterface` FROM `nodeAddresses` ORDER BY `naID`')
        ->fetchAll(\PDO::FETCH_NUM);
};
$seeded = [[1, '2001:db8::10', 'eth0']];
$same = static function ($want) use ($rows) {
    return array_map('json_encode', array_map(static function ($r) {
        return array_map('strval', $r);
    }, $rows())) === array_map('json_encode', array_map(static function ($r) {
        return array_map('strval', $r);
    }, $want));
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'access.inline' AND `alPermission` = '*'"
    )->fetchColumn();
};
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
};
$limited = ['storagenode.view', 'storagenode.create', 'storagenode.edit', 'storagenode.delete'];
$post = static function (array $fields, array $list = []) {
    $GLOBALS['filter_input_array_fixture'] = $list;
    return efdPost(NafPage::class, 'storagenode', 'storagenode-addresses', $fields + $list);
};
$add = ['addressaction' => 'add', 'address' => '192.0.2.77', 'interface' => ''];
$remove = ['addressaction' => 'remove'];
$removed = ['removeaddresses' => ['1']];

$reset();
$as($limited);
list($status, $error) = $post($add);
$t->check("the tab: an add by a limited user is 403, stores nothing and is audited [$status $error]", 403 === $status && $same($seeded) && 1 === $denied());
list($status, $error) = $post($remove, $removed);
$t->check("the tab: a remove by a limited user is 403 and removes nothing [$status $error]", 403 === $status && $same($seeded) && 2 === $denied());
$as(['*']);
list($status, $error) = $post($add);
$t->check("the tab: an add with full access is stored [$status $error]", 202 === $status && 2 === count($rows()));
$reset();
list($status, $error) = $post($remove, $removed);
$t->check("the tab: a remove with full access works [$status $error]", 202 === $status && [] === $rows());

// The page asks whether the node answers. Nothing is contacted here.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [false];
    }
});
$form = static function () {
    return efdGeneralForm(['class' => NafPage::class, 'node' => 'storagenode', 'tab' => 'storagenode-addresses']);
};
$names = static function ($form) {
    $found = [];
    foreach (['input', 'button'] as $tag) {
        foreach ($form->getElementsByTagName($tag) as $element) {
            $found[] = $element->getAttribute('name') ?: $element->getAttribute('id');
        }
    }
    return $found;
};
$controls = ['address', 'interface', 'removeaddresses[]', 'storagenode-addresses-add', 'storagenode-addresses-remove'];
$note = 'Only a user with full access can change these addresses.';
$reset();
$shown = $form();
$t->check(
    'the tab: full access shows every control and no note',
    [] === array_diff($controls, $names($shown)) && false === strpos($shown->textContent, $note)
);
$as($limited);
$shown = $form();
$t->check(
    'the tab: a limited user sees the addresses and the note, and no control',
    [] === array_intersect($controls, $names($shown))
    && false !== strpos($shown->textContent, $note) && false !== strpos($shown->textContent, '2001:db8::10')
);

$code = static function (callable $call) {
    try {
        $call();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$edit = static function (array $fields) use ($code) {
    return $code(static function () use ($fields) {
        $row = new NodeAddress(1);
        foreach ($fields as $key => $value) {
            $row->set($key, $value);
        }
        $row->save();
    });
};
$reset();
$as($limited);
$got = $edit(['address' => '192.0.2.78']);
$t->check("a new address is refused, got $got", 403 === $got && $same($seeded));
$got = $edit(['storagenodeID' => 2]);
$t->check("a move to another node is refused, got $got", 403 === $got && $same($seeded));
$got = $edit(['interface' => 'eth1', 'address' => '2001:DB8:0::10']);
$t->check("a new interface is stored, with the address spelled another way, got $got", 0 === $got && $same([[1, '2001:db8::10', 'eth1']]));
$got = $code(static function () {
    (new NodeAddress(1))->destroy();
});
$t->check("destroy() is refused, got $got", 403 === $got && 1 === count($rows()));
$got = $code(static function () {
    Route::deletemass('storagenode', ['id' => [2]]);
});
$t->check("a limited user still deletes a node, got $got", 0 === $got && !(new StorageNode(2))->isValid());

FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$got = $edit(['address' => '192.0.2.79']);
$t->check("a run with no user still changes an address, got $got", 0 === $got && $same([[1, '192.0.2.79', 'eth1']]));
$got = $code(static function () {
    Route::deletemass('nodeaddress', ['id' => [1]]);
});
$t->check("a run with no user still removes an address, got $got", 0 === $got && [] === $rows());

$t->finish();
