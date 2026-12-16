<?php
/**
 * The site scope pin of a host, through the real router against a real
 * scratch database (#2959).
 *
 * THE RISK. hosts.hostSiteScopeID is written over the REST API, which sets
 * fields directly and never sees a page's checks. Without the checks in
 * Host::save() and the manifest row:
 *  - a scope id that names nothing reaches the foreign key and answers 500,
 *    or is stored when the key is absent;
 *  - a host save that never sets the field writes 0 for the NOT-nullable-
 *    looking column, and the foreign key refuses every host save (1452);
 *  - an empty value is stored as 0 and not cleared;
 *  - a caller without host.edit, or a site-restricted caller on a host
 *    outside their sites, pins a host;
 *  - a deleted scope leaves its hosts pinned to nothing.
 *
 * Every request builds the REAL router in a php-cgi child, with the legacy
 * token pair of user 1 (tests/lib/api-write-safety-db.php). The scratch
 * database gets the foreign key this feature declares (hosts.hostSiteScopeID
 * SET NULL), because the manifest creates tables without them.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-site-scope-api-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Called by apiRouteChild() before the request runs.
 *
 * SNAP_HIDE_HOSTS=<ids>: the caller is site-restricted and cannot see those
 * hosts (a site plugin's boundary).
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $hidden = array_filter(array_map('intval', explode(',', (string)getenv('SNAP_HIDE_HOSTS'))));
    if (!$hidden) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($hidden) extends \FOG\Base\HookManager {
            private $_hidden;

            public function __construct(array $hidden)
            {
                parent::__construct();
                $this->_hidden = $hidden;
            }

            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_WHERE' === $event && 'host' === $arguments['classname']) {
                    $arguments['where'] = $arguments['idExpr'] . ' NOT IN (' . implode(',', $this->_hidden) . ')';
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host site scope api db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The foreign key a scope delete leans on, read from the reconciler's own
// declaration (schema-constraints.php).
$declared = 0;
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('hosts' !== $fk['child'] || 'hostSiteScopeID' !== $fk['column']) {
        continue;
    }
    ++$declared;
    $pdo->exec(
        'ALTER TABLE `' . $fk['child'] . '` ADD CONSTRAINT `fk_' . $fk['child'] . '_' . $fk['column'] . '` '
        . 'FOREIGN KEY (`' . $fk['column'] . '`) REFERENCES `' . $fk['parent'] . '` (`' . $fk['pcolumn'] . '`) '
        . 'ON DELETE ' . $fk['action']
    );
}
$t->check('the constraint map declares hosts.hostSiteScopeID', 1 === $declared);

/**
 * One scope row. Only the NOT NULL columns without a default.
 */
$scope = static function ($id, $name, $kind, $enabled) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, '
        . '`nsRangeStart`, `nsRangeEnd`, `nsEnabled`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$id, $name, $kind, '10.' . (10 + $id) . '.0.0', 24, '', '', $enabled]);
};
$scope(1, 'site-only', 'site', 0);
$scope(2, 'full-dhcp', 'dhcp', 1);
$scope(3, 'v6', 'dhcp', 1);
$pdo->exec("UPDATE `networkScopes` SET `nsNetwork` = 'fd00:1::', `nsPrefix` = 64 WHERE `nsID` = 3");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'lab-1'), (2, 'lab-2')");

$call = static function ($method, $path, $body = null, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        $env
    );
    $r['json'] = json_decode($r['body'], true);

    return $r;
};
$ok = static function ($r) {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$pin = static function ($id = 1) use ($pdo) {
    $v = $pdo->query('SELECT `hostSiteScopeID` FROM `hosts` WHERE `hostID` = ' . (int)$id)->fetchColumn();

    return null === $v ? null : (int)$v;
};

// --- a save that never names the field (the manifest trap) --------------------
$r = $call('PUT', 'host/1', ['description' => 'edited']);
$t->check('a PUT that never names the pin: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check('and the pin stays NULL, not 0', null === $pin());
$r = $call('PUT', 'host/1', ['siteScopeID' => 2]);
$r = $call('PUT', 'host/1', ['description' => 'edited again']);
$t->check('an edit that does not name the pin keeps a stored pin, got ' . $r['status'], $ok($r) && 2 === $pin());
$r = $call('PUT', 'host/1', ['siteScopeID' => '']);
$t->check('reset to no pin', $ok($r) && null === $pin());

// --- accepted values ----------------------------------------------------------
foreach ([1 => 'a site-only (disabled) scope', 2 => 'a full DHCP scope', 3 => 'an IPv6 scope'] as $id => $label) {
    $r = $call('PUT', 'host/1', ['siteScopeID' => $id]);
    $t->check("PUT $label: 2xx and stored, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && $id === $pin());
}
$r = $call('GET', 'host/1');
$t->check('GET returns siteScopeID, got ' . substr($r['body'], 0, 120), $ok($r) && 3 === (int)($r['json']['siteScopeID'] ?? 0));
$r = $call('PUT', 'host/1', ['siteScopeID' => '2']);
$t->check('a numeric string names a scope', $ok($r) && 2 === $pin());

// --- refused values change nothing --------------------------------------------
foreach ([999, 'abc', '-1', '1.5', -1, 1.5, '1 OR 1=1', true, false] as $bad) {
    $r = $call('PUT', 'host/1', ['siteScopeID' => $bad]);
    $t->check(
        'PUT ' . json_encode($bad) . ' is 400 and changes nothing, got ' . $r['status'],
        400 === $r['status'] && 2 === $pin()
    );
}

// --- clearing -----------------------------------------------------------------
foreach (['', 0, '0'] as $empty) {
    $call('PUT', 'host/1', ['siteScopeID' => 1]);
    $r = $call('PUT', 'host/1', ['siteScopeID' => $empty]);
    $t->check('PUT ' . json_encode($empty) . ' clears the pin to NULL, got ' . $r['status'], $ok($r) && null === $pin());
}
$call('PUT', 'host/1', ['siteScopeID' => 1]);
$r = $call('PUT', 'host/1', ['siteScopeID' => null, 'description' => 'null is skipped']);
$t->check('a JSON null is ignored, as for every field of a PUT', $ok($r) && 1 === $pin());

// --- create -------------------------------------------------------------------
$r = $call('POST', 'host', ['name' => 'new-1', 'macs' => ['02:00:00:00:09:01'], 'siteScopeID' => 2]);
$t->check('POST /host with a scope: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the new host holds the scope',
    2 === (int)$pdo->query("SELECT `hostSiteScopeID` FROM `hosts` WHERE `hostName` = 'new-1'")->fetchColumn()
);
$r = $call('POST', 'host', ['name' => 'new-2', 'macs' => ['02:00:00:00:09:02'], 'siteScopeID' => 999]);
$t->check('POST /host with a missing scope is 400, got ' . $r['status'], 400 === $r['status']);
$t->check(
    'and no host row was stored',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'new-2'")->fetchColumn()
);
$r = $call('POST', 'host', ['name' => 'new-3', 'macs' => ['02:00:00:00:09:03']]);
$t->check('POST /host with no scope: 2xx, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check(
    'the new host has no pin',
    null === $pdo->query("SELECT `hostSiteScopeID` FROM `hosts` WHERE `hostName` = 'new-3'")->fetchColumn()
);

// --- who can pin --------------------------------------------------------------
$r = $call('PUT', 'host/2', ['siteScopeID' => 2], ['SNAP_PERMS' => 'host.view']);
$t->check('a caller without host.edit is 403, got ' . $r['status'], 403 === $r['status'] && null === $pin(2));
$r = $call('PUT', 'host/2', ['siteScopeID' => 2], ['SNAP_PERMS' => 'host.edit']);
$t->check('a caller with host.edit (and no new permission) pins, got ' . $r['status'], $ok($r) && 2 === $pin(2));
$call('PUT', 'host/2', ['siteScopeID' => '']);
$r = $call('PUT', 'host/2', ['siteScopeID' => 2], ['SNAP_PERMS' => 'host.edit', 'SNAP_HIDE_HOSTS' => '2']);
$t->check(
    'a site-restricted caller cannot pin a host outside their sites, got ' . $r['status'],
    $r['status'] >= 400 && $r['status'] < 500 && null === $pin(2)
);

// --- the scope delete ---------------------------------------------------------
$call('PUT', 'host/2', ['siteScopeID' => 3]);
$t->check('setup: host 2 is pinned to scope 3', 3 === $pin(2));
$pdo->exec('DELETE FROM `networkScopes` WHERE `nsID` = 3');
$t->check('deleting the scope clears the pin and keeps the host', null === $pin(2) && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 2')->fetchColumn());
$r = $call('PUT', 'host/2', ['description' => 'after the delete']);
$t->check('and the host still saves, got ' . $r['status'], $ok($r));

$t->finish();
