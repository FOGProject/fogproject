<?php
/**
 * Recently Deleted for users, user groups, roles, sites and storage nodes
 * (#3158, Phase 3 unit 5b), over the real router, the real page and a real
 * scratch database.
 *
 * THE RISK.
 *  - A user, a role, a user group, a site or a storage node is gone for
 *    good when it is deleted, or comes back without its links.
 *  - A restored user comes back able to sign in: turned on, with its
 *    password, its API token, a remember-me login, a boot PIN, an OAuth
 *    client or a webhook secret (D7, D8).
 *  - A restored user has no identity link, and cannot use the account; or
 *    gets one for another provider, or for an identity that another account
 *    has now.
 *  - A caller without '*' restores an account, a role, a user group or a
 *    site, and with it who may sign in or what they may reach (D3), or a
 *    storage node, which only '*' may create.
 *  - A restored storage node comes back with a changed password or key, or
 *    without its approved node key; or as a second master of its group
 *    (D6). A restored site takes the catch-all flag from the site that
 *    holds it now, or is refused for it.
 *  - A row whose target a restore cannot check is restored anyway (D9).
 *  - The notes miscount: a credential counted twice, a row the copy
 *    brought back reported as left behind.
 *
 * The guard inputs:
 *  - who asks: '*' restores; a caller with <node>.create but not '*' is
 *    refused for the five D3 types, and the list says so;
 *  - edge input: a master node whose group has a master now, a catch-all
 *    site whose flag another site holds now, and both with the flag free.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-unit5b-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('BIN_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('recycle-bin-unit5b');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';
    $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
    if ('restore' === $action) {
        $page->recyclebinrestorePost();
    } elseif ('purge' === $action) {
        $page->recyclebinpurgePost();
    } else {
        $page->recyclebinlistPost();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP recycle bin unit 5b: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The installed keys a server has, for the tables under test. Core
// declarations only; a key the scratch schema cannot take is left out.
$wanted = ['users', 'roles', 'userGroups', 'sites', 'nfsGroupMembers', 'nfsGroups'];
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null)
        || (!in_array($rel['parent'], $wanted, true) && !in_array($rel['child'], $wanted, true))
    ) {
        continue;
    }
    try {
        $pdo->exec(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
            $rel['child'],
            $rel['child'],
            $rel['column'],
            $rel['column'],
            $rel['parent'],
            $rel['pcolumn'],
            $rel['action']
        ));
    } catch (\PDOException $e) {
        // Not every declared key fits the scratch schema.
    }
}
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the keys the checks need are installed',
    [] === array_diff([
        'fk_roleUserAssoc_ruaUserID', 'fk_userGroupMembers_ugmUserID', 'fk_siteUserMembers_sumUserID',
        'fk_apiTokens_atUserID', 'fk_userAuths_uaUserID', 'fk_bootPins_bpCreatedBy',
        'fk_webhookEndpoints_wepOwnerID', 'fk_oauthClients_ocUserID', 'fk_savedFilters_sfUserID',
        'fk_savedFilters_sfCreatorID', 'fk_rolePermissions_rpRoleID', 'fk_siteRoleGrants_srgRoleID',
        'fk_siteHostMembers_shmSiteID', 'fk_nodeIdentities_niNodeID', 'fk_storageNodePaths_snpNodeID',
        'fk_syncStates_ssNodeID', 'fk_nfsGroupMembers_ngmGroupID'
    ], $installedKeys)
);

$api = static function ($class, $id, array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/' . $class . '/' . $id, '', $more);
};
$page = static function ($action, $body = '', array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, [
        'BIN_ACTION' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more, false);
};
$rows = static function ($table, $where) use ($pdo) {
    return $pdo->query('SELECT * FROM `' . $table . '` WHERE ' . $where . ' ORDER BY 1')
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$entry = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doID FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$snapshot = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doSnapshot FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (string)$q->fetchColumn();
};
$audits = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM auditLog WHERE alType = ? AND alSubjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$status = static function ($label, $code, array $response) use ($t) {
    $t->check(
        $label . ' (' . $response['status'] . ' ' . substr($response['body'], 0, 300) . ')',
        $response['status'] === $code
    );
};

// --- The fixtures -----------------------------------------------------------
// Role 1 holds '*', and user 1 (the caller) holds role 1: the admin guards
// pass. Everything below is the unit's own.
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (1,'Administrator'),(702,'u5b-role'),(703,'u5b-other-role')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*'),(702,'host.view'),(702,'host.list'),(703,'image.view')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaID,ruaRoleID,ruaUserID) VALUES (1,1,1)');
$pdo->exec("INSERT INTO users (uId,uName,uPass,uDisplay,uAPIToken,uDisabled)"
    . " VALUES (701,'u5b-user','\$2y\$10\$u5bpasswordhashvalue','U5b User','sha256:u5b-api-token-value',0),"
    . "(704,'u5b-member','x','','',0)");
$pdo->exec("INSERT INTO userGroups (ugID,ugName) VALUES (711,'u5b-group'),(712,'u5b-other-group')");
$pdo->exec("INSERT INTO sites (siteID,siteName,siteCatchAll) VALUES (721,'u5b-site',NULL),(722,'u5b-catchall',1),"
    . "(723,'u5b-later-catchall',NULL),(724,'u5b-d3-site',NULL)");
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (731,'u5b-host')");
// The user's links and its ways in.
$pdo->exec('INSERT INTO roleUserAssoc (ruaID,ruaRoleID,ruaUserID) VALUES (7011,702,701),(7041,702,704)');
$pdo->exec('INSERT INTO userGroupMembers (ugmID,ugmGroupID,ugmUserID) VALUES (7012,711,701),(7042,711,704)');
$pdo->exec('INSERT INTO siteUserMembers (sumID,sumSiteID,sumUserID) VALUES (7013,721,701)');
$pdo->exec("INSERT INTO userPrefs (upID,upUserID,upKey,upValue) VALUES (7014,701,'u5b.pref','on')");
$pdo->exec("INSERT INTO apiTokens (atID,atUserID,atName,atHash,atEnabled) VALUES (7015,701,'u5b-token','"
    . hash('sha256', 'u5b-bearer') . "',1)");
$pdo->exec("INSERT INTO userAuths (uaID,uaUserID,uaSelectorHash,uaPasswordHash) VALUES (7016,701,'u5b-selector','u5b-remember-hash')");
$pdo->exec("INSERT INTO bootPins (bpID,bpHash,bpScope,bpTargetID,bpCreatedBy,bpSecret) VALUES (7017,'"
    . hash('sha256', 'u5b-pin') . "','image',1,701,'u5b-pin-secret')");
$pdo->exec("INSERT INTO webhookEndpoints (wepID,wepOwnerID,wepName,wepURL,wepEvents,wepSecretEnc)"
    . " VALUES (7018,701,'u5b-hook','https://192.0.2.50/hook','host.created','u5b-webhook-secret')");
$pdo->exec("INSERT INTO oauthClients (ocID,ocClientID,ocSecretHash,ocUserID,ocName,ocScopes)"
    . " VALUES (7019,'u5b-client','u5b-client-secret-hash',701,'u5b-client','read')");
// A filter the user owns and created, and one it created for user 1.
$pdo->exec("INSERT INTO savedFilters (sfID,sfUserID,sfCreatorID,sfTable,sfName,sfValue)"
    . " VALUES (7020,701,701,'host','u5b-own','{}'),(7021,1,701,'host','u5b-made','{}')");
// The role's and the group's links.
$pdo->exec('INSERT INTO roleUserGroupAssoc (rugID,rugGroupID,rugRoleID) VALUES (7022,711,702)');
$pdo->exec('INSERT INTO siteRoleGrants (srgID,srgSiteID,srgRoleID) VALUES (7023,721,702)');
$pdo->exec('INSERT INTO siteUserGroupMembers (sugmID,sugmSiteID,sugmUserGroupID) VALUES (7024,721,711)');
$pdo->exec('INSERT INTO siteUserGroupGrants (suggID,suggSiteID,suggGroupID) VALUES (7025,721,711)');
$pdo->exec('INSERT INTO siteHostMembers (shmID,shmSiteID,shmHostID) VALUES (7026,721,731)');
// Storage nodes. 741 is the master of group 751; 742 a normal node of it.
// 743 is the master of group 752, whose other node takes over below.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'default'),(751,'u5b-sg'),(752,'u5b-sg-two')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmUser,"
    . "ngmPass,ngmKey,ngmIsMasterNode,ngmIsEnabled) VALUES"
    . " (741,'u5b-node',751,'/images','/images','192.0.2.41','fogproject','fogsealed:v1:u5b-sealed-pass',"
    . "'fogsealed:v1:u5b-sealed-key','1','1'),"
    . " (742,'u5b-node-b',751,'/images','/images','192.0.2.42','fogproject','','','0','1'),"
    . " (743,'u5b-master-two',752,'/images','/images','192.0.2.43','fogproject','','','1','1'),"
    . " (744,'u5b-heir',752,'/images','/images','192.0.2.44','fogproject','','','0','1')");
$pdo->exec("INSERT INTO nodeIdentities (niID,niNodeID,niPublicKey,niFingerprint,niApprovedAt)"
    . " VALUES (7031,741,'-----BEGIN PUBLIC KEY-----u5b','" . hash('sha256', 'u5b-node-key') . "','2026-12-21 10:00:00')");
$pdo->exec("INSERT INTO storageNodePaths (snpID,snpNodeID,snpPath,snpFtpPath) VALUES (7032,741,'/images2','/images2')");
$pdo->exec("INSERT INTO nodeAddresses (naID,naStorageNodeID,naAddress,naFamily) VALUES (7033,741,'192.0.2.141',4)");
$pdo->exec("INSERT INTO syncStates (ssID,ssKind,ssItemID,ssNodeID,ssState) VALUES (7034,'image',1,741,'ok')");

// --- A user: back turned off, with no way in (D7, D8) ----------------------
$userBefore = $rows('users', 'uId=701')[0];
$status('user 701: REST DELETE', 200, $api('user', 701));
$saved = $snapshot('user', 701);
$t->check(
    'user 701: one entry; the user, its links and its ways in are gone',
    $entry('user', 701) > 0 && 0 === $count('SELECT COUNT(*) FROM users WHERE uId=701')
    && 0 === $count('SELECT COUNT(*) FROM roleUserAssoc WHERE ruaUserID=701')
    && 0 === $count('SELECT COUNT(*) FROM apiTokens WHERE atUserID=701')
    && 0 === $count('SELECT COUNT(*) FROM userAuths WHERE uaUserID=701')
);
$leaked = [];
foreach (['u5bpasswordhashvalue', 'u5b-api-token-value', hash('sha256', 'u5b-bearer'), 'u5b-remember-hash',
    'u5b-pin-secret', 'u5b-webhook-secret', 'u5b-client-secret-hash'] as $secret
) {
    if (false !== strpos($saved, $secret)) {
        $leaked[] = $secret;
    }
}
$t->check('user 701: the copy holds no password, token, remember-me, PIN, OAuth or webhook secret: '
    . implode(', ', $leaked), '' !== $saved && [] === $leaked);
$t->check(
    'user 701: the filter it made for user 1 is cleared by the key',
    1 === $count('SELECT COUNT(*) FROM savedFilters WHERE sfID=7021 AND sfCreatorID IS NULL')
);

// D3: <node>.create is not enough for a user.
$userGrants = ['BIN_GRANTS' => 'user.view,user.create,user.delete,role.view,role.create,usergroup.view,'
    . 'usergroup.create,site.view,site.create,storagenode.view,storagenode.create,storagenode.delete'];
// The caller shares the user's site for these checks: the list hides a user
// of a site the caller is not in.
$pdo->exec('INSERT INTO siteUserMembers (sumID,sumSiteID,sumUserID) VALUES (7099,721,1)');
$list = json_decode($page('list', 'type=user', $userGrants)['body'], true);
$listed = array_values(array_filter((array)($list['data'] ?? []), static function ($row) {
    return 'u5b-user' === ($row['name'] ?? '');
}));
$t->check(
    'D3: the list shows the user to user.view, with Restore off for a caller without * '
        . substr(json_encode($list), 0, 400),
    1 === count($listed) && false === $listed[0]['restore'] && true === $listed[0]['purge']
);
$status('D3: user.create without * cannot restore a user', 403,
    $page('restore', 'remitems[]=' . $entry('user', 701), $userGrants));
$t->check('D3: the refused restore keeps the entry', $entry('user', 701) > 0
    && 0 === $count('SELECT COUNT(*) FROM users WHERE uId=701'));
$pdo->exec('DELETE FROM siteUserMembers WHERE sumID=7099');

$r = $page('restore', 'remitems[]=' . $entry('user', 701));
$status('user 701: * restores it', 200, $r);
$after = $rows('users', 'uId=701')[0] ?? [];
$t->check(
    'user 701: back with its id and name, turned off, with no password and no API token',
    isset($after['uId']) && 'u5b-user' === $after['uName'] && 'U5b User' === $after['uDisplay']
    && '1' === (string)$after['uDisabled'] && '' === (string)$after['uPass'] && '' === (string)$after['uAPIToken']
    && !$entry('user', 701)
);
$t->check(
    'user 701: its role, group, site, preference and own filter are back',
    1 === $count('SELECT COUNT(*) FROM roleUserAssoc WHERE ruaID=7011 AND ruaUserID=701')
    && 1 === $count('SELECT COUNT(*) FROM userGroupMembers WHERE ugmID=7012')
    && 1 === $count('SELECT COUNT(*) FROM siteUserMembers WHERE sumID=7013')
    && 1 === $count('SELECT COUNT(*) FROM userPrefs WHERE upID=7014')
    && 1 === $count('SELECT COUNT(*) FROM savedFilters WHERE sfID=7020 AND sfUserID=701 AND sfCreatorID=701')
);
$t->check(
    'user 701: no API token, remember-me login, boot PIN, webhook endpoint or OAuth client is back',
    0 === $count('SELECT COUNT(*) FROM apiTokens WHERE atUserID=701')
    && 0 === $count('SELECT COUNT(*) FROM userAuths WHERE uaUserID=701')
    && 0 === $count('SELECT COUNT(*) FROM bootPins WHERE bpCreatedBy=701')
    && 0 === $count('SELECT COUNT(*) FROM webhookEndpoints WHERE wepOwnerID=701')
    && 0 === $count('SELECT COUNT(*) FROM oauthClients WHERE ocUserID=701')
);
$t->check(
    'user 701: the filter it made for user 1 names it again (D10)',
    1 === $count('SELECT COUNT(*) FROM savedFilters WHERE sfID=7021 AND sfCreatorID=701')
);
$body = (string)$r['body'];
$t->check(
    'user 701: the notes say it is off, count 4 credentials and 1 webhook endpoint once each, '
    . 'and report the filter pointed back: ' . substr($body, 0, 900),
    false !== strpos($body, 'The user is restored and turned off')
    && false !== strpos($body, '4 sign-in credentials were not kept')
    && false !== strpos($body, '1 webhook endpoint of the user was not kept')
    && false !== strpos($body, '1 row that named the item now names it again')
    && false === strpos($body, 'left as it is') && false === strpos($body, 'left as they are')
    && false === strpos($body, 'runtime row')
);
$t->check(
    'user 701: the delete and the restore are audited once each, the restore under *',
    1 === $audits('user.deleted', 701) && 1 === $audits('user.restored', 701)
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='user.restored' AND alSubjectID=701 AND alPermission='*'")
);
$t->check(
    'user 701: nothing else of the row changed',
    array_diff_key($after, array_flip(['uPass', 'uAPIToken', 'uDisabled']))
        === array_diff_key($userBefore, array_flip(['uPass', 'uAPIToken', 'uDisabled']))
);

// A user that a directory signs in: no local password to set.
$pdo->exec("INSERT INTO users (uId,uName,uPass,uAuthSource) VALUES (705,'u5b-ldap','','ldap')");
$status('user 705: REST DELETE', 200, $api('user', 705));
$r = $page('restore', 'remitems[]=' . $entry('user', 705));
$status('user 705: * restores it', 200, $r);
$t->check(
    'user 705: back turned off, and the note says how they sign in, not to set a password',
    1 === $count("SELECT COUNT(*) FROM users WHERE uId=705 AND uDisabled=1 AND uAuthSource='ldap'")
    && false !== strpos($r['body'], 'They sign in through their OIDC provider or LDAP server, as before.')
    && false === strpos($r['body'], 'Set a new password')
);

/**
 * Delete over REST, restore on the page as '*', and check that every row is
 * back as it was.
 */
$roundTrip = static function ($class, $id, array $tables) use ($t, $api, $page, $rows, $entry, $audits, $status) {
    $before = [];
    foreach ($tables as $table => $where) {
        $before[$table] = $rows($table, $where);
    }
    $status("$class $id: REST DELETE", 200, $api($class, $id));
    $doID = $entry($class, $id);
    $gone = true;
    foreach ($tables as $table => $where) {
        if ($rows($table, $where)) {
            $gone = false;
        }
    }
    $t->check("$class $id: one entry, and the object and its rows are gone", $doID > 0 && $gone);
    $restored = $page('restore', 'remitems[]=' . $doID);
    $status("$class $id: restore", 200, $restored);
    $diff = [];
    foreach ($tables as $table => $where) {
        if ($rows($table, $where) !== $before[$table]) {
            $diff[] = $table;
        }
    }
    $t->check("$class $id: every row is back, identical: " . implode(', ', $diff), [] === $diff && !$entry($class, $id));
    $t->check(
        "$class $id: the delete and the restore are audited once each",
        1 === $audits($class . '.deleted', $id) && 1 === $audits($class . '.restored', $id)
    );
    return $restored;
};

// --- A role, a user group and a site (D3) ----------------------------------
$status('role 702: REST DELETE', 200, $api('role', 702));
$status('D3: role.create without * cannot restore a role', 403,
    $page('restore', 'remitems[]=' . $entry('role', 702), $userGrants));
$status('role 702: * restores it', 200, $page('restore', 'remitems[]=' . $entry('role', 702)));
$t->check(
    'role 702: its permissions, its users, its user group and its site grant are back',
    2 === $count('SELECT COUNT(*) FROM rolePermissions WHERE rpRoleID=702')
    && 2 === $count('SELECT COUNT(*) FROM roleUserAssoc WHERE ruaRoleID=702')
    && 1 === $count('SELECT COUNT(*) FROM roleUserGroupAssoc WHERE rugID=7022')
    && 1 === $count('SELECT COUNT(*) FROM siteRoleGrants WHERE srgID=7023')
);
$roundTrip('role', 703, ['roles' => 'rID=703', 'rolePermissions' => 'rpRoleID=703']);

$status('usergroup 712: REST DELETE', 200, $api('usergroup', 712));
$status('D3: usergroup.create without * cannot restore a user group', 403,
    $page('restore', 'remitems[]=' . $entry('usergroup', 712), $userGrants));
$status('usergroup 712: * restores it', 200, $page('restore', 'remitems[]=' . $entry('usergroup', 712)));
$roundTrip('usergroup', 711, [
    'userGroups' => 'ugID=711',
    'userGroupMembers' => 'ugmGroupID=711',
    'roleUserGroupAssoc' => 'rugGroupID=711',
    'siteUserGroupMembers' => 'sugmUserGroupID=711',
    'siteUserGroupGrants' => 'suggGroupID=711'
]);

$status('site 724: REST DELETE', 200, $api('site', 724));
$status('D3: site.create without * cannot restore a site', 403,
    $page('restore', 'remitems[]=' . $entry('site', 724), $userGrants));
$status('site 724: * restores it', 200, $page('restore', 'remitems[]=' . $entry('site', 724)));
$roundTrip('site', 721, [
    'sites' => 'siteID=721',
    'siteUserMembers' => 'sumSiteID=721',
    'siteHostMembers' => 'shmSiteID=721',
    'siteRoleGrants' => 'srgSiteID=721',
    'siteUserGroupMembers' => 'sugmSiteID=721',
    'siteUserGroupGrants' => 'suggSiteID=721'
]);

// The catch-all: free, it comes back with the flag; held by another site
// since, it comes back without it, and the other site keeps it.
$roundTrip('site', 722, ['sites' => 'siteID=722']);
$t->check('site 722: it is the catch-all again', 1 === $count('SELECT COUNT(*) FROM sites WHERE siteID=722 AND siteCatchAll=1'));
$status('site 722: REST DELETE again', 200, $api('site', 722));
$pdo->exec('UPDATE sites SET siteCatchAll=1 WHERE siteID=723');
$r = $page('restore', 'remitems[]=' . $entry('site', 722));
$status('site 722: restore while site 723 is the catch-all', 200, $r);
$t->check(
    'site 722: back without the flag; site 723 keeps it; the notes say so',
    1 === $count('SELECT COUNT(*) FROM sites WHERE siteID=722 AND siteCatchAll IS NULL')
    && 1 === $count('SELECT COUNT(*) FROM sites WHERE siteID=723 AND siteCatchAll=1')
    && false !== strpos($r['body'], 'without the catch-all flag')
);

// --- A storage node: back as it was (D4 pattern, D6) ------------------------
$nodeBefore = $rows('nfsGroupMembers', 'ngmID=741');
$identityBefore = $rows('nodeIdentities', 'niNodeID=741');
$status('storagenode 741: REST DELETE', 200, $api('storagenode', 741));
$t->check(
    'storagenode 741: one entry; the node, its key and its paths are gone',
    $entry('storagenode', 741) > 0 && 0 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=741')
    && 0 === $count('SELECT COUNT(*) FROM nodeIdentities WHERE niNodeID=741')
);
$nodeGrants = ['BIN_GRANTS' => 'storagenode.view,storagenode.create,storagenode.delete'];
$status('D3: storagenode.create without * cannot restore a storage node', 403,
    $page('restore', 'remitems[]=' . $entry('storagenode', 741), $nodeGrants));
$t->check('D3: the refused restore keeps the entry of the node', $entry('storagenode', 741) > 0
    && 0 === $count('SELECT COUNT(*) FROM nodeAddresses WHERE naID=7033'));
$r = $page('restore', 'remitems[]=' . $entry('storagenode', 741));
$status('storagenode 741: * restores it', 200, $r);
$t->check(
    'storagenode 741: the row is identical, the sealed password and key the same ciphertext, still the master',
    $nodeBefore === $rows('nfsGroupMembers', 'ngmID=741')
    && 'fogsealed:v1:u5b-sealed-pass' === (string)($nodeBefore[0]['ngmPass'] ?? '')
    && '1' === (string)$nodeBefore[0]['ngmIsMasterNode']
);
$t->check(
    'storagenode 741: its approved node key, its path and its address are back; its sync state is not',
    $identityBefore === $rows('nodeIdentities', 'niNodeID=741') && [] !== $identityBefore
    && 1 === $count('SELECT COUNT(*) FROM storageNodePaths WHERE snpID=7032')
    && 1 === $count('SELECT COUNT(*) FROM nodeAddresses WHERE naID=7033')
    && 0 === $count('SELECT COUNT(*) FROM syncStates WHERE ssID=7034')
    && false !== strpos($r['body'], 'no declared key ties')
);
$t->check(
    'storagenode 741: audited, and the restore under *',
    1 === $audits('storagenode.deleted', 741)
    && 1 === $count("SELECT COUNT(*) FROM auditLog WHERE alType='storagenode.restored' AND alSubjectID=741"
        . " AND alPermission='*'")
);
// D6: the group gains a master while its old master is in the bin.
$status('storagenode 743: REST DELETE', 200, $api('storagenode', 743));
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsMasterNode='1' WHERE ngmID=744");
$r = $page('restore', 'remitems[]=' . $entry('storagenode', 743));
$status('storagenode 743: restore while node 744 is the master', 200, $r);
$t->check(
    'D6: storagenode 743 is back as a normal node, node 744 stays the master, and the notes say so',
    1 === $count("SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=743 AND ngmIsMasterNode='0'")
    && 1 === $count("SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=744 AND ngmIsMasterNode='1'")
    && false !== strpos($r['body'], 'restored as a normal node')
);
// The master of another group does not count.
$status('storagenode 742: REST DELETE', 200, $api('storagenode', 742));
$status('storagenode 742: restore', 200, $page('restore', 'remitems[]=' . $entry('storagenode', 742)));
$t->check(
    'storagenode 742: a normal node comes back normal, and node 741 is still the master of its group',
    1 === $count("SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=742 AND ngmIsMasterNode='0'")
    && 1 === $count("SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=741 AND ngmIsMasterNode='1'")
);

// --- Identity links of a user ------------------------------------------------
// The plugin tables, as the plugins make them, with their declared keys.
$pdo->exec('CREATE TABLE OIDCProviders (opID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, opName VARCHAR(255) NOT NULL,'
    . ' opIssuer VARCHAR(255) NOT NULL, opClientID VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8');
$pdo->exec('CREATE TABLE LDAPServers (lsID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, lsName VARCHAR(255) NOT NULL,'
    . ' lsAddress VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8');
$pdo->exec('CREATE TABLE oidcIdentity (oiID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, oiName VARCHAR(255) NOT NULL,'
    . ' oiProviderID INT NOT NULL, oiSubject VARCHAR(255) NOT NULL, oiUserID INT NOT NULL,'
    . ' oiCreatedTime TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8');
$pdo->exec('CREATE TABLE ldapIdentity (liID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, liName VARCHAR(255) NOT NULL,'
    . ' liServerID INT NOT NULL, liExternalID VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL, liUserID INT NOT NULL,'
    . ' liCreatedTime TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY liIdentity (liServerID, liExternalID),'
    . ' UNIQUE KEY liUser (liServerID, liUserID)) ENGINE=InnoDB DEFAULT CHARSET=utf8');
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (in_array($rel['child'], ['oidcIdentity', 'ldapIdentity'], true)) {
        $pdo->exec("ALTER TABLE `{$rel['child']}` ADD CONSTRAINT `fk_{$rel['child']}_{$rel['column']}` FOREIGN KEY"
            . " (`{$rel['column']}`) REFERENCES `{$rel['parent']}` (`{$rel['pcolumn']}`) ON DELETE {$rel['action']}");
    }
}
$pdo->exec("INSERT INTO OIDCProviders VALUES (61,'u5b-idp','https://idp.example.test/','fog')");
$pdo->exec("INSERT INTO LDAPServers VALUES (62,'u5b-dir','192.0.2.62')");
$nextUser = 760;
/**
 * Deletes a user with both links, runs $between, and restores the user.
 * Returns the notes and what is linked to the user now.
 */
$linked = static function ($label, callable $between) use ($pdo, $api, $page, $entry, $status, &$nextUser) {
    $pdo->exec('DELETE FROM oidcIdentity');
    $pdo->exec('DELETE FROM ldapIdentity');
    $id = $nextUser++;
    $pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken,uAuthSource) VALUES ($id,'u5b-linked-$id','','','oidc')");
    $pdo->exec("INSERT INTO oidcIdentity VALUES (7101,'linked',61,'Subject-A',$id,'2026-01-02 03:04:05')");
    $pdo->exec("INSERT INTO ldapIdentity VALUES (7102,'linked',62,'GUID-A',$id,'2026-01-02 03:04:05')");
    $status("$label: REST DELETE", 200, $api('user', $id));
    $between($id, $entry('user', $id));
    $r = $page('restore', 'remitems[]=' . $entry('user', $id));
    $status("$label: the restore works", 200, $r);
    $has = [];
    foreach (['oidcIdentity' => ['oiSubject', 'oiName', 'oiUserID', 'oiCreatedTime'],
        'ldapIdentity' => ['liExternalID', 'liName', 'liUserID', 'liCreatedTime']] as $table => $c) {
        if ($pdo->query("SHOW TABLES LIKE '$table'")->fetchColumn()) {
            foreach ($pdo->query("SELECT CONCAT_WS(' ', {$c[0]}, {$c[1]}, {$c[3]}) FROM $table WHERE {$c[2]}=$id") as $row) {
                $has[] = $row[0];
            }
        }
    }
    return [implode(', ', $has), (string)$r['body'], $id];
};
$oidc = 'Subject-A linked 2026-01-02 03:04:05';
$ldap = 'GUID-A linked 2026-01-02 03:04:05';
$gone = 'its OIDC provider or LDAP server is gone, or is not the same one now.';
$taken = 'it belongs to another account now.';
$nothing = static function () {
};
list($has, $body, $id) = $linked('links', $nothing);
$t->check("links: both are back, unchanged, and no note names one: $has", "$oidc, $ldap" === $has
    && false === strpos($body, 'sign-in ID') && false === strpos($body, 'sign-in credential'));
$t->check('links: the account is still off, with no password', 1 === $count(
    "SELECT COUNT(*) FROM users WHERE uId=$id AND uDisabled=1 AND uPass='' AND uAPIToken=''"
));
list($has, $body) = $linked('links, a boot PIN', static function () use ($pdo) {
    $pdo->exec("UPDATE deletedObjects SET doSnapshot=REPLACE(doSnapshot, '\"omitted\":[]', '\"omitted\":{\"bootPins\":1}')");
});
$t->check('links: a boot PIN is counted as a credential', "$oidc, $ldap" === $has
    && false !== strpos($body, '1 sign-in credential was not kept'));
foreach (
    [
        // label, the statements between the delete and the restore, the links that come back, the note
        ['another issuer', ["UPDATE OIDCProviders SET opIssuer='https://other.example.test/'"], $ldap, $gone,
            "UPDATE OIDCProviders SET opIssuer='https://idp.example.test/'"],
        ['another client', ["UPDATE OIDCProviders SET opClientID='other'"], $ldap, $gone,
            "UPDATE OIDCProviders SET opClientID='fog'"],
        ['another LDAP server', ["UPDATE LDAPServers SET lsAddress='192.0.2.63'"], $oidc, $gone,
            "UPDATE LDAPServers SET lsAddress='192.0.2.62'"],
        ['the provider is gone', ['DELETE FROM OIDCProviders'], $ldap, $gone,
            "INSERT INTO OIDCProviders VALUES (61,'u5b-idp','https://idp.example.test/','fog')"],
        ['the OIDC identity is taken', ["INSERT INTO oidcIdentity VALUES (7103,'x',61,'Subject-A',704,NOW())"], $ldap, $taken, ''],
        ['the LDAP identity is taken', ["INSERT INTO ldapIdentity VALUES (7104,'x',62,'GUID-A',704,NOW())"], $oidc, $taken, ''],
        // The column is compared by bytes, but a space at the end does not count.
        ['a unique key refuses the LDAP link', ["INSERT INTO ldapIdentity VALUES (7104,'x',62,'GUID-A ',704,NOW())"], $oidc, $taken, ''],
        ['another LDAP ID in another case', ["INSERT INTO ldapIdentity VALUES (7104,'x',62,'guid-a',704,NOW())"], "$oidc, $ldap", '', ''],
        ['another subject in another case', ["INSERT INTO oidcIdentity VALUES (7103,'x',61,'subject-a',704,NOW())"], "$oidc, $ldap", '', ''],
        ['another link has the old id', ["INSERT INTO oidcIdentity VALUES (7101,'x',61,'Subject-B',704,NOW())"], "$oidc, $ldap", '', '']
    ] as list($label, $between, $want, $note, $undo)
) {
    list($has, $body) = $linked("links, $label", static function () use ($pdo, $between) {
        array_map([$pdo, 'exec'], $between);
    });
    $t->check(
        "links, $label: '$has' " . substr($body, 0, 600),
        $want === $has && ('' === $note
            ? false === strpos($body, 'sign-in ID')
            : false !== strpos($body, '1 sign-in ID was left out: ' . $note))
        && ('' === $note) === (false !== strpos($body, 'They sign in through their OIDC provider or LDAP server'))
    );
    if ('' !== $undo) {
        $pdo->exec($undo);
    }
}
// The key of a user and a server: a link that no foreign key removed.
list($has, $body) = $linked('links, the user has one on that server', static function ($id) use ($pdo) {
    $pdo->exec('ALTER TABLE ldapIdentity DROP FOREIGN KEY fk_ldapIdentity_liUserID');
    $pdo->exec("INSERT INTO ldapIdentity VALUES (7105,'stale',62,'GUID-B',$id,'2026-01-02 03:04:05')");
});
$t->check("links, the user has one on that server: $has", "$oidc, GUID-B stale 2026-01-02 03:04:05" === $has
    && false !== strpos($body, "1 sign-in ID was left out: its account already has one for that OIDC provider or LDAP server.")
    && false === strpos($body, 'another account')
    && false !== strpos($body, 'They sign in through'));
// The same for a provider, whose table has no key of a user and a provider.
list($has, $body) = $linked('links, the user has one on that provider', static function ($id) use ($pdo) {
    $pdo->exec('ALTER TABLE oidcIdentity DROP FOREIGN KEY fk_oidcIdentity_oiUserID');
    $pdo->exec("INSERT INTO oidcIdentity VALUES (7105,'stale',61,'Subject-B',$id,'2026-01-02 03:04:05')");
});
$t->check("links, the user has one on that provider: $has", "Subject-B stale 2026-01-02 03:04:05, $ldap" === $has
    && false !== strpos($body, '1 sign-in ID was left out: its account already has one')
    && false === strpos($body, 'another account'));
$pdo->exec('ALTER TABLE oidcIdentity ADD CONSTRAINT fk_oidcIdentity_oiUserID FOREIGN KEY (oiUserID)'
    . ' REFERENCES users (uId) ON DELETE CASCADE');
$pdo->exec('ALTER TABLE ldapIdentity ADD CONSTRAINT fk_ldapIdentity_liUserID FOREIGN KEY (liUserID)'
    . ' REFERENCES users (uId) ON DELETE CASCADE');
// A copy from before links were kept: it counts them, and holds none.
list($has, $body) = $linked('links, an old copy', static function ($id, $doID) use ($pdo) {
    $pdo->exec('DELETE FROM ldapIdentity');
    $copy = json_decode($pdo->query("SELECT doSnapshot FROM deletedObjects WHERE doID=$doID")->fetchColumn(), true);
    unset($copy['providers'], $copy['tables']['oidcIdentity'], $copy['tables']['ldapIdentity'], $copy['edges']['oidcIdentity'], $copy['edges']['ldapIdentity']);
    $copy['omitted']['oidcIdentity'] = 1;
    $pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')->execute([json_encode($copy), $doID]);
});
$t->check("links, an old copy: none is back, and the note says so: $has", '' === $has
    && false !== strpos($body, '1 sign-in ID was not in the saved copy, so its account cannot sign in')
    && false === strpos($body, 'runtime row') && false === strpos($body, 'sign-in credential'));
// A copy with a link of another user, or with no proof of the provider.
list($has, $body) = $linked('links, no proof', static function ($id, $doID) use ($pdo) {
    $pdo->exec("UPDATE deletedObjects SET doSnapshot=REPLACE(doSnapshot, '\"providers\"', '\"other\"') WHERE doID=$doID");
});
$t->check("links, no proof of the provider: $has", '' === $has
    && false !== strpos($body, '2 sign-in IDs were left out: their OIDC provider or LDAP server is gone'));
$pdo->exec('DELETE FROM oidcIdentity');
$pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken) VALUES (799,'u5b-forged','','')");
$pdo->exec("INSERT INTO oidcIdentity VALUES (7106,'x',61,'Subject-C',799,NOW())");
$status('links, a copy with a link of another user: REST DELETE', 200, $api('user', 799));
$pdo->exec("UPDATE deletedObjects SET doSnapshot=REPLACE(REPLACE(doSnapshot, '\"oiUserID\":799', '\"oiUserID\":704'),"
    . " '\"oiUserID\":\"799\"', '\"oiUserID\":\"704\"') WHERE doObjectID=799");
$status('links, a copy with a link of another user is refused', 409, $page('restore', 'remitems[]=' . $entry('user', 799)));
$t->check('links: and nothing is written', 0 === $count('SELECT COUNT(*) FROM oidcIdentity')
    && 0 === $count('SELECT COUNT(*) FROM users WHERE uId=799'));
// Only a user or a provider has links. A link in the copy of anything else is
// left out, also when an account has the same number.
$pdo->exec("INSERT INTO users (uId,uName,uPass,uAPIToken,uCreateDate) VALUES (797,'u5b-same-number','','','2026-01-02 03:04:05')");
$pdo->exec("INSERT IGNORE INTO snapins (sID,sName) VALUES (797,'u5b-same-number')");
$pdo->exec("INSERT INTO userGroups (ugID,ugName) VALUES (797,'u5b-same-number')");
foreach (['snapin', 'usergroup'] as $type) {
    $status("links in the copy of a $type: REST DELETE", 200, $api($type, 797));
    $q = $pdo->prepare('SELECT doSnapshot FROM deletedObjects WHERE doID=?');
    $q->execute([$entry($type, 797)]);
    $copy = json_decode($q->fetchColumn(), true);
    $copy['tables']['oidcIdentity'] = [['oiID' => 7107, 'oiName' => 'x', 'oiProviderID' => 61,
        'oiSubject' => 'Subject-D', 'oiUserID' => 797, 'oiCreatedTime' => '2026-01-02 03:04:05']];
    $copy['providers']['OIDCProviders'][61] = '{"opClientID":"fog","opIssuer":"https://idp.example.test/"}';
    $copy['accounts'][797] = '{"uAuthSource":"","uCreateDate":"2026-01-02 03:04:05","uName":"u5b-same-number"}';
    $pdo->prepare('UPDATE deletedObjects SET doSnapshot=? WHERE doID=?')->execute([json_encode($copy), $entry($type, 797)]);
    $r = $page('restore', 'remitems[]=' . $entry($type, 797));
    $status("links in the copy of a $type: the restore works", 200, $r);
    $t->check("links in the copy of a $type: the link is left out, and the note says so",
        0 === $count('SELECT COUNT(*) FROM oidcIdentity') && false !== strpos((string)$r['body'], '1 sign-in ID was not in the saved copy'));
}
// Bytes that are not text must not block the delete.
foreach (['oidcIdentity' => ['oiSubject', 'VARCHAR(255)', $ldap], 'ldapIdentity' => ['liExternalID', 'VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_bin', $oidc]] as $table => list($column, $type, $want)) {
    $pdo->exec("ALTER TABLE $table MODIFY $column VARBINARY(64) NOT NULL");
    $pdo->exec("CREATE TRIGGER notText BEFORE INSERT ON $table FOR EACH ROW SET NEW.$column = 0xFF");
    list($has, $body) = $linked("links, $table is not text", static function () use ($pdo) {
        $pdo->exec('DROP TRIGGER notText');
    });
    $pdo->exec("ALTER TABLE $table MODIFY $column $type NOT NULL");
    $t->check("links, $table is not text: only that link is left out: $has",
        $want === $has && false !== strpos($body, '1 sign-in ID was not in the saved copy, so its account'));
}
// The plugin, or its table, is gone.
foreach (['oidcIdentity' => $ldap, 'ldapIdentity' => $oidc] as $table => $want) {
    list($has, $body) = $linked("links, no $table table", static function () use ($pdo, $table) {
        $pdo->exec("RENAME TABLE $table TO away");
    });
    $pdo->exec("RENAME TABLE away TO $table");
    $t->check(
        "links, no $table table: '$has'",
        $want === $has && false !== strpos($body, "1 sign-in ID was left out: $gone")
    );
}

// --- #4504: a copy that cannot be read --------------------------------------
// The install has no site now, and this copy was saved with one. A caller
// with no site may not purge it. The same must hold when nobody can read
// which sites it had.
$pdo->exec('DELETE FROM sites');
$insert = $pdo->prepare('INSERT INTO deletedObjects (doType,doObjectID,doName,doSnapshot,doDeletedBy,doDeletedAt) VALUES (?,?,?,?,1,NOW())');
$copyOf = static function (int $id, array $sites) {
    return json_encode(['version' => 1, 'root' => ['table' => 'userGroups', 'row' => ['ugID' => $id]],
        'tables' => ['siteUserGroupMembers' => $sites]]);
};
$insert->execute(['usergroup', 7901, 'u5b-readable', $copyOf(7901, [['sugmSiteID' => 5]])]);
$insert->execute(['usergroup', 7902, 'u5b-no-copy', '{bad']);
$insert->execute(['image', 7903, 'u5b-image', '{bad']);
$groupGrants = ['BIN_GRANTS' => 'usergroup.view,usergroup.delete'];
foreach ([7901 => 'a copy with a site', 7902 => 'a copy that cannot be read'] as $id => $what) {
    $status("$what: usergroup.delete alone cannot purge it", 403, $page('purge', 'remitems[]=' . $entry('usergroup', $id), $groupGrants));
    $t->check("$what: the entry stays", $entry('usergroup', $id) > 0);
}
// The list hides what the purge refuses, for each type that has sites.
$insert->execute(['user', 7904, 'u5b-bad-user', '{bad']);
$insert->execute(['group', 7905, 'u5b-bad-group', '{bad']);
$insert->execute(['host', 7906, 'u5b-bad-host', '{bad']);
$insert->execute(['usergroup', 7907, 'u5b-not-a-copy', '"text"']);
$insert->execute(['usergroup', 7908, 'u5b-no-site', $copyOf(7908, [])]);
$names = static function (string $type, string $grants) use ($page) {
    $r = json_decode($page('list', 'type=' . $type, ['BIN_GRANTS' => $grants])['body'], true);
    return array_values(array_intersect(array_column((array)($r['data'] ?? []), 'name'), [
        'u5b-readable', 'u5b-no-copy', 'u5b-image', 'u5b-bad-user', 'u5b-bad-group', 'u5b-bad-host', 'u5b-not-a-copy', 'u5b-no-site'
    ]));
};
foreach ([
    'user' => [[], ['u5b-bad-user']],
    'group' => [[], ['u5b-bad-group']],
    'host' => [[], ['u5b-bad-host']],
    'usergroup' => [['u5b-no-site'], ['u5b-no-copy', 'u5b-no-site', 'u5b-not-a-copy', 'u5b-readable']],
    'image' => [['u5b-image'], ['u5b-image']]
] as $type => list($limited, $all)) {
    $got = $names($type, "$type.view,$type.delete");
    sort($got);
    $t->check("list of $type: a caller with a site limit sees no copy with unknown sites: " . json_encode($got), $limited === $got);
    $got = $names($type, '*');
    sort($got);
    $t->check("list of $type: a full administrator sees them all: " . json_encode($got), $all === $got);
}
$status('a copy that cannot be read: a full administrator purges it', 200, $page('purge', 'remitems[]=' . $entry('usergroup', 7902)));
// The host purge has its own code path (#4511).
$status('a host copy that cannot be read: host.delete alone cannot purge it', 403,
    $page('purge', 'remitems[]=' . $entry('host', 7906), ['BIN_GRANTS' => 'host.view,host.delete']));
$r = $page('restore', 'remitems[]=' . $entry('host', 7906));
$status('a host copy that cannot be read: a restore is refused', 409, $r);
$t->check('and says why, and the entry stays', false !== strpos($r['body'], 'The saved copy cannot be read.') && $entry('host', 7906) > 0);
$status('a host copy that cannot be read: a full administrator purges it', 200, $page('purge', 'remitems[]=' . $entry('host', 7906)));
$t->check('and the entry is gone, with an audit row', 0 === $entry('host', 7906) && 1 === $audits('host.purged', 7906));
// A copy that is JSON but has no row of its object cannot be read either.
$bare = 7910;
foreach (['[]', '{}', '{"version":1,"root":{"table":"x"},"tables":{}}', '{"root":{"row":[]}}'] as $json) {
    foreach (['host', 'usergroup'] as $type) {
        $insert->execute([$type, ++$bare, 'u5b-bare', $json]);
        $limited = ['BIN_GRANTS' => "$type.view,$type.delete"];
        $list = json_decode($page('list', 'type=' . $type, $limited)['body'], true);
        $t->check("$type copy $json: the list hides it from a caller with a site limit", isset($list['data'])
            && !in_array('u5b-bare', array_column($list['data'], 'name'), true));
        $status("$type copy $json: a caller with a site limit cannot purge it", 403,
            $page('purge', 'remitems[]=' . $entry($type, $bare), $limited));
        $r = $page('restore', 'remitems[]=' . $entry($type, $bare));
        $status("$type copy $json: a restore says that it cannot be read", 409, $r);
        $t->check('in that text', false !== strpos($r['body'], 'The saved copy cannot be read.'));
        $status("$type copy $json: a full administrator purges it", 200, $page('purge', 'remitems[]=' . $entry($type, $bare)));
        $t->check('and the entry is gone', 0 === $entry($type, $bare));
    }
}
// A printer has no site, and its purge does not read the copy.
$insert->execute(['printer', 7909, 'u5b-bad-printer', '{bad']);
$status('a printer copy that cannot be read: printer.delete purges it', 200,
    $page('purge', 'remitems[]=' . $entry('printer', 7909), ['BIN_GRANTS' => 'printer.view,printer.delete']));
$status('an image has no site: image.delete purges it, as it deletes a live one', 200,
    $page('purge', 'remitems[]=' . $entry('image', 7903), ['BIN_GRANTS' => 'image.view,image.delete']));

$t->finish();
