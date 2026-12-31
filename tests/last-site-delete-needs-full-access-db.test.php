<?php
/**
 * Only a user with full access deletes the last ordinary site.
 *
 * With only the catch-all site left, site limits stop for every user
 * (SiteScope::sitesInUse()). Every site delete goes through
 * Site::assertCatchAllDeletable(); this drives the REST delete through the
 * real router, and the mass delete and Site::destroy() in this process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * FOG_TEST_SERIAL: races two requests on a server-wide GET_LOCK and depends on a slowed DELETE overlapping the other request.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/last-site-delete-needs-full-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\Site;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP last site delete: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// Site 1 is the catch-all. The caller, user 1, is in sites 2 and 3.
$reset = static function (array $sites) use ($pdo) {
    foreach (['sites', 'siteUserMembers', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES (1,'all','',1)");
    foreach ($sites as $id) {
        $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`) VALUES ($id,'s$id','')");
    }
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2,1),(3,1)');
};
$left = static function () use ($pdo) {
    return implode(',', $pdo->query('SELECT `siteID` FROM `sites` ORDER BY `siteID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'site.manage' AND `alOutcome` = 'denied'"
    )->fetchColumn();
};

// --- the REST delete ---------------------------------------------------------
$limited = 'site.view,site.edit,site.delete';
$delete = static function ($id, $perms) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/site/' . $id, '', ['SNAP_PERMS' => $perms]);
};
$reset([2]);
$r = $delete(2, $limited);
$t->check(
    'DELETE of the last site is 403, deletes nothing and is audited, got ' . $r['status'],
    403 === $r['status'] && '1,2' === $left() && 1 === $denied()
);
$r = $delete(2, '*');
$t->check('DELETE of the last site with full access works, got ' . $r['status'], 200 === $r['status'] && '1' === $left());
$reset([2, 3]);
$r = $delete(2, $limited);
$t->check('DELETE of a site while one remains works, got ' . $r['status'], 200 === $r['status'] && '1,3' === $left());
// A site the caller is not in counts as one that remains.
$reset([2, 9]);
$r = $delete(2, $limited);
$t->check('a site of other users counts as remaining, got ' . $r['status'], 200 === $r['status'] && '1,9' === $left());

// Two deletes of the last two sites at once: exactly one lands.
$slow = ['SNAP_SLOW_SQL' => '/^DELETE FROM .sites./', 'SNAP_SLOW_MS' => '500', 'SNAP_PERMS' => $limited];
$bad = [];
for ($round = 1; $round <= 3; $round++) {
    $reset([2, 3]);
    $res = wsafeConcurrent(
        __FILE__,
        $db,
        [['DELETE', '/fog/site/2', '', []], ['DELETE', '/fog/site/3', '', []]],
        $slow
    );
    $status = array_column($res, 'status');
    sort($status);
    if ([200, 403] !== $status || !in_array($left(), ['1,2', '1,3'], true)) {
        $bad[] = implode('/', $status) . ' left ' . $left();
    }
}
$t->check('two deletes of the last two sites at once: one lands (' . implode('; ', $bad) . ')', [] === $bad);

// --- the mass delete and the model, in this process --------------------------
FogTestHarness::boot('last-site-delete-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($bound, $db);
// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$code = static function (callable $call) {
    SiteScope::forgetCaches();
    try {
        $call();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$mass = static function (array $ids) use ($code) {
    return $code(static function () use ($ids) {
        Route::deletemass('site', ['id' => $ids]);
    });
};
$as($limited);
$reset([2, 3]);
$got = $mass([2, 3]);
$t->check(
    "a mass delete of every remaining site is refused whole, got $got",
    403 === $got && '1,2,3' === $left() && 1 === $denied()
);
$got = $mass([3]);
$t->check("a mass delete that leaves one works, got $got", 0 === $got && '1,2' === $left());
$got = $code(static function () {
    (new Site(2))->destroy();
});
$t->check("Site::destroy() of the last site is refused, got $got", 403 === $got && '1,2' === $left());
// A count of the sites left that cannot be read refuses. Only that query
// fails, and the transaction of the delete turns it into an error (#3158).
$reset([2, 3]);
$real = FogTestHarness::getStatic('FOGBase', 'DB');
$failing = new class extends \FOG\Db\PDODB {
    public $failed = 0;
    public function query($sql, $data = [], $paramvals = [])
    {
        if (false !== strpos((string)$sql, '`siteID` NOT IN')) {
            $this->failed++;
            $sql = 'SELECT `nosuch` FROM `sites`';
        }
        return parent::query($sql, $data, $paramvals);
    }
};
FogTestHarness::setStatic('FOGBase', 'DB', $failing);
$got = $mass([3]);
FogTestHarness::setStatic('FOGBase', 'DB', $real);
$t->check(
    "a failed count of the sites left refuses, got $got",
    406 === $got && 1 === $failing->failed && '1,2,3' === $left()
);
// A cascade (a plugin's DELETEMASS_API listener can add 'site') holds the
// guard lock too. A second connection asks for it during the count.
$watching = new class extends \FOG\Db\PDODB {
    public $other;
    public $free = [];
    public function query($sql, $data = [], $paramvals = [])
    {
        if (false !== strpos((string)$sql, '`siteID` NOT IN')) {
            $this->free[] = (int)$this->other->query(
                "SELECT IS_FREE_LOCK(CONCAT('fog_admin_guard_', MD5(DATABASE())))"
            )->fetchColumn();
        }
        return parent::query($sql, $data, $paramvals);
    }
};
$watching->other = wsafePdo($db);
// A call, so that phpstan does not take the last assigned value as the answer.
$free = static function () use ($watching): array {
    return $watching->free;
};
foreach ([0, 1] as $depth) {
    $reset([2, 3]);
    $watching->free = [];
    FogTestHarness::setStatic('FOGBase', 'DB', $watching);
    FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', $depth);
    $got = $mass([3]);
    FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', 0);
    FogTestHarness::setStatic('FOGBase', 'DB', $real);
    $after = (int)$pdo->query("SELECT IS_FREE_LOCK(CONCAT('fog_admin_guard_', MD5(DATABASE())))")->fetchColumn();
    $t->check(
        "a site delete at depth $depth counts under the guard lock and frees it, got $got",
        0 === $got && [0] === $free() && 1 === $after && '1,2' === $left()
    );
}
// A cascade of a class that is not archived has no transaction of its own:
// the site delete opens one, so the check and the DELETE see one state.
$inside = new class extends \FOG\Db\PDODB {
    /** @var bool[] */
    public $open = [];
    public function query($sql, $data = [], $paramvals = [])
    {
        if (false !== strpos((string)$sql, '`siteID` NOT IN') || 0 === strpos((string)$sql, 'DELETE FROM `sites`')) {
            $this->open[] = $this->hasActiveTransaction();
        }
        return parent::query($sql, $data, $paramvals);
    }
};
$opened = static function () use ($inside): array {
    return $inside->open;
};
$reset([2, 3]);
FogTestHarness::setStatic('FOGBase', 'DB', $inside);
FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', 1);
$got = $mass([3]);
FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', 0);
FogTestHarness::setStatic('FOGBase', 'DB', $real);
$t->check(
    "a cascade checks and deletes a site in one transaction, got $got " . json_encode($opened()),
    0 === $got && [true, true] === $opened() && '1,2' === $left() && !$real->link()->inTransaction()
);
// A cascade counts in a transaction that is open already. A site that another
// request deleted after its first read does not count as one that remains.
$reset([2, 3]);
$real->link()->beginTransaction();
$real->link()->query('SELECT COUNT(*) FROM `sites`')->fetchColumn();
$pdo->exec('DELETE FROM `sites` WHERE `siteID` = 3');
FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', 1);
$got = $mass([2]);
FogTestHarness::setStatic('RouteEntityDelete', '_deleteDepth', 0);
if ($real->link()->inTransaction()) {
    $real->link()->rollBack();
}
$t->check("a count in an open transaction sees a site that is gone, got $got", 403 === $got && '1,2' === $left());
$as('*');
$reset([2, 3]);
$got = $mass([2, 3]);
$t->check("a mass delete of every site with full access works, got $got", 0 === $got && '1' === $left());

$t->finish();
