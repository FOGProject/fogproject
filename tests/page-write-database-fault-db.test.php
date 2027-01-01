<?php
/**
 * A page write that the database refuses answers 500 (#4640).
 *
 * Some page writes answered a database fault with 400, as if the user made a
 * mistake. Some lost the text of the page, and a grant whose read failed
 * answered "Role updated!" and stored nothing.
 *
 * Each case posts the real page through FOGPageManager and the real
 * jsonSend() in a php-cgi child, against a real database. A trigger refuses
 * the write. Under the CLI no status is sent, so a child under it is no
 * proof. Each fault must answer 500 with its text, code server.internal and
 * an instance that one log entry has, with the cause. No answer has the
 * driver's text. Refusals and good saves answer as before.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. It makes its own scratch database,
 * fog_editfield_pagewrite_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/page-write-database-fault-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Exception\DuplicateKey;
use FOG\Exception\EditConflict;
use FOG\Items\Group;
use FOG\Items\Site;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Pages\RoleManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP page write database fault: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/web-page-form-cgi.php';
require_once __DIR__ . '/lib/edit-field-db.php';

if (PHP_SAPI === 'cgi-fcgi') {
    $database = (string)getenv('PWF_DB');
    if (!preg_match('/^fog_editfield_pagewrite_[0-9]+$/D', $database)) {
        throw new \RuntimeException('Expected the parent page-write fixture database');
    }
    FogTestHarness::boot('page-write-child');
    efdBind(efdConnect($database), $database);
    foreach (['tab', 'groupid'] as $name) {
        $GLOBALS[$name] = filter_input(INPUT_GET, $name);
    }
    // edit-field-db.php gives filter_input() in FOG\Pages a fixture, so the
    // fixture gets the real request.
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $_POST, INPUT_GET => $_GET];
    $probe = (string)getenv('PWF_PROBE');
    if ('' === $probe) {
        webPageFormDispatch(new User(1), ['*']);
        exit;
    }

    // The two shared handlers with a build closure of their own, as a plugin
    // page calls them. Only the auth gate is stubbed.
    class PwfGroupPage extends GroupManagement
    {
        public static function checkAuthAndCSRF()
        {
        }
        public function probe($probe)
        {
            $build = function (&$serverFault) use ($probe) {
                switch ($probe) {
                    case 'add-insert':
                        $Group = (new Group(1))->addHost([1]);
                        $Group->save();
                        return $Group;
                    case 'node-save':
                        if (!(new StorageNode(1))->set('path', '/images/moved')->save()) {
                            $serverFault = true;
                            throw new \Exception('Storage Node Update Failed');
                        }
                        return null;
                    case 'duplicate':
                        throw new DuplicateKey('t', 'k', [], [], 'That SQLSTATE name is taken.');
                    default:
                        throw new EditConflict('Another user changed this.');
                }
            };
            $titles = ['PWF', 'ok', 'ok', 'fail', $build];
            if (0 === strpos($probe, 'add-')) {
                $this->handleAddPost('Probe', ...$titles);
            }
            $_GET['tab'] = 'probe';
            if ('duplicate-add' === $probe) {
                $titles[4] = function () {
                    throw new DuplicateKey('t', 'k', [], [], 'That SQLSTATE name is taken.');
                };
                $this->handleAddPost('Probe', ...$titles);
            }
            $this->handleEditPost('Probe', ...$titles);
        }
    }
    // A save() that says no without an exception. A real site cannot reach
    // this from the form, which changes no column of the site.
    class PwfRefusingSite extends Site
    {
        public function addGrantRole($add)
        {
            return $this;
        }
        public function save()
        {
            // The real save() answers false after a failed write too.
            return false; // @phpstan-ignore return.type
        }
    }
    class PwfRolePage extends RoleManagement
    {
        public static function checkAuthAndCSRF()
        {
        }
        public function probe()
        {
            $this->assocPostInverse('PwfRefusingSite', 'addGrantRole', 'removeGrantRole');
        }
    }
    $_SESSION[CSRF::SESSION_KEY] = 'page-form-fixture';
    FogTestHarness::markVerdict();
    if ('save-false' === $probe) {
        $GLOBALS['id'] = 1;
        try {
            (new PwfRolePage())->probe();
            echo 'no exception';
        } catch (\Exception $e) {
            echo get_class($e) . '|' . $e->getMessage();
        }
        FogTestHarness::verdict(0);
    }
    (new PwfGroupPage())->probe($probe);
    FogTestHarness::verdict(0);
}

if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('page write database fault');
    echo "SKIP: php-cgi not available\n";
    exit(0);
}

$pdo = efdBoot('pagewrite');
$token = 'fixture-client-token';
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostSecToken`) VALUES (1, 'pwfhost', '$token')"
);
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '02:00:00:00:00:01', '1')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'pwfgroup'), (2, 'pwftaken')");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'pwfrole')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'pwfsite')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'pwfstorage')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`,
        `ngmHostname`, `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`)
    VALUES (1, 1, 'pwfnode', 1, '192.0.2.9', 1, '/images', '/images', 'fixture', 'fixture')"
);
$pdo->exec(
    "INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpDefault`, `snpEnabled`)
    VALUES (1, '/images', '/images', 1, 1)"
);
$pdo->exec(
    "INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`, `spIsEnabled`)
    VALUES (1, 'pwfscripts', 'postdownloadscripts', 1)"
);
$pdo->exec(
    "INSERT INTO `storageScriptRevisions` (`ssrID`, `ssrRoot`, `ssrName`, `ssrStorageGroupID`,
        `ssrAction`, `ssrHash`, `ssrContent`, `ssrCreatedBy`)
    VALUES (1, 'postdownload', 'a.sh', 1, 'save', '', 'one', 'fixture')"
);
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES
        ('FOG_KERNEL_LOGLEVEL', '', '4', 'fixture')"
);
// The service page reads one switch for each client module.
foreach (['AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT', 'PRINTERMANAGER',
    'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER'] as $name
) {
    $pdo->exec(
        "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)
        VALUES ('FOG_CLIENT_{$name}_ENABLED', '', '0', 'fixture')"
    );
}
$pdo->exec(
    "INSERT INTO `modules` (`name`, `short_name`, `description`, `default`)
    VALUES ('Task Reboot', 'taskreboot', '', 0)"
);

$env = [
    'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
    'FOG_TEST_USER' => getenv('FOG_TEST_USER') === false ? 'root' : (string)getenv('FOG_TEST_USER'),
    'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
    'PWF_DB' => (string)$pdo->query('SELECT DATABASE()')->fetchColumn(),
];

$checks = new FogChecks();

$value = static function ($sql) use ($pdo) {
    return (string)$pdo->query($sql)->fetchColumn();
};
$post = static function (array $route, array $fields, $probe = '') use ($env) {
    $reply = webPageFormPost(__FILE__, $route, $fields, $env + ['PWF_PROBE' => $probe]);
    $reply['json'] = (array)json_decode($reply['body'], true);
    return $reply;
};
// Posts while a trigger refuses one kind of statement on one table.
$refused = static function ($event, $table, array $route, array $fields, $probe = '') use ($pdo, $post) {
    $pdo->exec(
        "CREATE TRIGGER `pwf_refuse` BEFORE $event ON `$table` FOR EACH ROW "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'pwf-refused'"
    );
    try {
        return $post($route, $fields, $probe);
    } finally {
        $pdo->exec('DROP TRIGGER `pwf_refuse`');
    }
};
$entries = static function (array $reply) {
    return preg_match_all('/FOG API [0-9a-f]{32}[^\n]*/', $reply['log'], $m) ? $m[0] : [];
};
$fault = static function ($what, array $reply, $text, $cause = 'pwf-refused') use ($checks, $entries) {
    $json = $reply['json'];
    $id = substr((string)($json['instance'] ?? ''), strlen('urn:fog:request:'));
    $lines = $entries($reply);
    $seen = $reply['status'] . ' ' . $reply['body'];
    $checks->check("$what: 500 with the text of the page ($seen)", 500 === $reply['status']
        && $text === ($json['error'] ?? null));
    $checks->check(
        "$what: server.internal and an instance ($seen)",
        'server.internal' === ($json['code'] ?? null) && 32 === strlen($id)
    );
    $matched = array_filter($lines, static function ($line) use ($id, $cause) {
        return 0 === strpos($line, 'FOG API ' . $id . ' ') && false !== strpos($line, $cause);
    });
    $checks->check(
        "$what: the actual cause has that id (" . implode(' || ', $lines) . ')',
        1 === preg_match('/^[a-f0-9]{32}$/D', $id) && [] !== $matched
    );
    $checks->check("$what: no driver text in the answer ($seen)", !preg_match(
        '/SQLSTATE|pwf-refused|INSERT|UPDATE |DELETE FROM|groupMembers|siteRoleGrants|globalSettings|nodeAddresses/',
        $reply['body']
    ));
};
// A refusal: its status, its text, no reference and no log entry.
$refusal = static function ($what, array $reply, $status, $text) use ($checks, $entries) {
    $checks->check(
        "$what: $status with its own text ({$reply['status']} {$reply['body']})",
        $status === $reply['status'] && false !== strpos((string)($reply['json']['error'] ?? ''), $text)
            && !isset($reply['json']['instance']) && [] === $entries($reply)
    );
};
$good = static function ($what, array $reply, $stored = true) use ($checks) {
    $checks->check(
        "$what: stored ({$reply['status']} {$reply['body']}" . ($reply['status'] >= 400 ? $reply['log'] : '') . ')',
        in_array($reply['status'], [201, 202], true) && $stored
    );
};
$generic = 'An internal error occurred. Give the reference to your administrator.';

// --- Settings. ---
$route = ['node' => 'about', 'sub' => 'settings'];
$level = "SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_KERNEL_LOGLEVEL'";
$fault('settings', $refused('INSERT', 'globalSettings', $route, ['FOG_KERNEL_LOGLEVEL' => '5']), 'Settings update failed!');
$refusal('a setting value out of range', $post($route, ['FOG_KERNEL_LOGLEVEL' => '99']), 400, 'not in the required range');
$r = $post($route, ['FOG_KERNEL_LOGLEVEL' => '5']);
$good('settings', $r, '5' === $value($level));

// --- A module tab of the service configuration. ---
$route = ['node' => 'service', 'sub' => 'edit', 'tab' => 'service-taskreboot'];
$form = ['update' => '1', 'isEnabled' => '1', 'isDefault' => '1'];
$setting = "SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_CLIENT_TASKREBOOT_ENABLED'";
$module = "SELECT `default` FROM `modules` WHERE `short_name` = 'taskreboot'";
$fault('service setting', $refused('UPDATE', 'globalSettings', $route, $form), 'Unable to update global setting');
$fault('service module', $refused('UPDATE', 'modules', $route, $form), 'Unable to update module default setting');
$r = $post($route, $form);
$good('service module tab', $r, '1' === $value($setting) && '1' === $value($module));

// --- An address of a storage node. ---
$route = ['node' => 'storagenode', 'sub' => 'edit', 'id' => '1', 'tab' => 'storagenode-addresses'];
$form = ['addressaction' => 'add', 'address' => '192.0.2.50'];
$addresses = 'SELECT COUNT(*) FROM `nodeAddresses`';
$fault('node address', $refused('INSERT', 'nodeAddresses', $route, $form), 'Failed to add the address');
$refusal(
    'an address that is not an IP',
    $post($route, ['address' => 'node.example.test'] + $form),
    400,
    'The address must be an IPv4 or IPv6 address, not a hostname'
);
// NodeAddress::save() catches its own database error too: here the read of
// the pools in its transaction fails.
$pdo->exec('ALTER TABLE `storageNodePaths` CHANGE `snpPath` `snpPathAway` varchar(255) NOT NULL');
try {
    $r = $post($route, $form);
} finally {
    $pdo->exec('ALTER TABLE `storageNodePaths` CHANGE `snpPathAway` `snpPath` varchar(255) NOT NULL');
}
$fault('node address, a failed read in the save', $r, 'Failed to add the address', 'snpPath');
$checks->check('node address, a failed read in the save: nothing is stored', '0' === $value($addresses));
$r = $post($route, $form);
$good('node address', $r, '1' === $value($addresses));

// --- A storage node save that catches its own database error. ---
$r = $refused('UPDATE', 'storageNodePaths', ['node' => 'group', 'sub' => 'edit', 'id' => '1'], [], 'node-save');
$fault('storage node save', $r, 'Storage Node Update Failed');

// --- The history of a script. ---
$route = ['node' => 'postdownload', 'sub' => 'purgehistory'];
$form = ['id' => '1', 'group' => '1'];
$revisions = 'SELECT COUNT(*) FROM `storageScriptRevisions`';
$fault('history purge', $refused('DELETE', 'storageScriptRevisions', $route, $form), 'The history could not be deleted.');
$r = $post($route, $form);
$good('history purge', $r, '0' === $value($revisions));

// --- Hosts into a group, from the host list. ---
$route = ['node' => 'host', 'sub' => 'saveGroup'];
$form = ['hosts' => ['1'], 'groups' => ['1']];
$members = 'SELECT COUNT(*) FROM `groupMembers` WHERE `gmGroupID` = 1 AND `gmHostID` = 1';
$fault('host list group', $refused('INSERT', 'groupMembers', $route, $form), 'Could not update the group "pwfgroup"');
$refusal('the host list with no host', $post($route, ['groups' => ['1']]), 400, 'No hosts are selected');
$r = $post($route, $form);
$good('host list group', $r, '1' === $value($members));

// --- The Hosts tab of a group: the shared edit handler. ---
$route = ['node' => 'group', 'sub' => 'edit', 'id' => '1', 'tab' => 'group-host'];
$add = ['confirmadd' => '1', 'additems' => ['1']];
$remove = ['confirmdel' => '1', 'remitems' => ['1']];
// A refused removal is answered by the router, as before.
$r = $refused('DELETE', 'groupMembers', $route, $remove);
$checks->check(
    "a refused removal is not a success ({$r['status']} {$r['body']})",
    $r['status'] >= 400 && '1' === $value($members)
);
$pdo->exec('DELETE FROM `groupMembers`');
$fault('group hosts tab', $refused('INSERT', 'groupMembers', $route, $add), $generic);
$r = $post($route, $add);
$good('group hosts tab', $r, '1' === $value($members));

// --- The shared create handler. ---
$pdo->exec('DELETE FROM `groupMembers`');
$route = ['node' => 'group', 'sub' => 'add'];
$fault('create handler', $refused('INSERT', 'groupMembers', $route, [], 'add-insert'), $generic);
$refusal('a name that is taken', $post(
    ['node' => 'group', 'sub' => 'edit', 'id' => '1', 'tab' => 'group-general'],
    ['group' => 'pwftaken']
), 400, 'Please use another group name');
$edit = ['node' => 'group', 'sub' => 'edit', 'id' => '1'];
$refusal('a duplicate key on an edit', $post($edit, [], 'duplicate'), 409, 'name is taken');
$refusal('a duplicate key on a create', $post($route, [], 'duplicate-add'), 400, 'Duplicate key');
$refusal('an edit conflict', $post($edit, [], 'conflict'), 409, 'Another user changed');

// --- The sites a role grants: written from the other end. ---
$route = ['node' => 'role', 'sub' => 'edit', 'id' => '1', 'tab' => 'role-site'];
$form = ['confirmadd' => '1', 'additems' => ['1']];
$grants = 'SELECT COUNT(*) FROM `siteRoleGrants`';
$failed = 'The change was not saved for every selected item.';
$pdo->exec('RENAME TABLE `sites` TO `sites_away`');
try {
    $r = $post($route, $form);
} finally {
    $pdo->exec('RENAME TABLE `sites_away` TO `sites`');
}
$fault('grant read', $r, $failed, 'sites');
$checks->check('grant read: nothing is stored', '0' === $value($grants));
$fault('grant write', $refused('INSERT', 'siteRoleGrants', $route, $form), $failed);
$checks->check('grant write: nothing is stored', '0' === $value($grants));
$r = $post($route, ['additems' => ['99']] + $form);
$good('a site that does not exist is skipped', $r, '0' === $value($grants));
$r = $post($route, $form);
$good('grant', $r, '1' === $value($grants));
$r = $post($route, $form, 'save-false');
$checks->check(
    "a save() of false is a server fault with the text ({$r['body']})",
    'FOG\\Exception\\ServerFault|' . $failed === $r['body']
);

// --- Approve the FOG Client key. ---
$route = ['node' => 'host', 'sub' => 'edit', 'id' => '1', 'tab' => 'host-active-directory'];
$form = ['approve_client' => '1', 'client_key' => hash('sha256', $token)];
$vouched = 'SELECT `hostSecVouched` FROM `hosts` WHERE `hostID` = 1';
$fault('client approval', $refused('UPDATE', 'hosts', $route, $form), 'The approval could not be saved.');
$checks->check('client approval: not stored', '0' === $value($vouched));
$r = $post($route, $form);
$good('client approval', $r, '1' === $value($vouched));

$checks->finish();
