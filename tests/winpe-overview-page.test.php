<?php
/**
 * WinPE Boot Media -> Overview: the readiness card, the list and the pane
 * (#3842).
 *
 * The REAL page. Its queries run on an SQLite database in memory, so a search,
 * a limit and the media that a WIM task boots are real answers. The rules
 * pinned:
 *
 *   - Overview is first in the menu, and its four subs need winpe.view.
 *   - The readiness card and its dialog are on the page once, and not in the
 *     pane: each selection replaces the pane. The requests of the card name no
 *     media, also when the page opens with one selected: that media can be
 *     deleted while the page is open.
 *   - The button "Turn on for WIM imaging" needs winpe.edit and
 *     storagenode.edit.
 *   - The badge is the number of missing files, and a Ready media has 0.
 *   - The search is a literal name match: % and _ are not wildcards. The list
 *     is capped, and 'more' says so.
 *   - The media that a WIM task boots is the answer of
 *     WinpeMedia::forWimTask(): the lowest ID that is flagged and complete.
 *   - An iPXE entry is a link only for a user with ipxe.view.
 *   - A name, a description and an entry name are text, never HTML.
 *   - A request for a summary that names no media is 404.
 *
 * tests/winpe-permission-gate.test.php holds the 403 and the unknown ID,
 * tests/winpe-overview-js.test.sh the script, and
 * tests/wim-readiness-box-db.test.php the answer of the card.
 *
 * Needs pdo_sqlite. With it missing the test FAILS if CI is set, and skips
 * otherwise.
 *
 * Usage: php tests/winpe-overview-page.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Pages\WinpeManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('winpe-overview-page');

$t = new FogChecks();
if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    if (getenv('CI')) {
        $t->check('pdo_sqlite is installed', false);
        $t->finish();
    }
    $t->skip('pdo_sqlite is not installed');
}
$web = dirname(__DIR__) . '/packages/web';

$lite = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$lite->exec(
    "CREATE TABLE winpeMedia (wpmID INTEGER PRIMARY KEY, wpmName TEXT, wpmDescription TEXT DEFAULT '',"
    . " wpmBcdSHA256 TEXT DEFAULT '', wpmBcdSize INTEGER DEFAULT 0, wpmSdiSHA256 TEXT DEFAULT '', wpmSdiSize INTEGER DEFAULT 0,"
    . " wpmWimSHA256 TEXT DEFAULT '', wpmWimSize INTEGER DEFAULT 0, wpmCreatedTime TEXT DEFAULT '', wpmCreatedBy TEXT DEFAULT '',"
    . ' wpmWimImaging INTEGER DEFAULT 0)'
);
$lite->exec('CREATE TABLE pxeMenu (pxeID INTEGER PRIMARY KEY, pxeName TEXT, pxeWinpeID INTEGER)');

$db = FogTestHarness::fakeDb();
// The model reads through the connection, the page through the FOG wrapper.
$db->rawConnection = $lite;
$db->responder = static function ($sql, $binds) use ($lite) {
    if (!preg_match('/FROM `(winpeMedia|pxeMenu)`/', $sql)) {
        return null;
    }
    $q = $lite->prepare($sql);
    $q->execute($binds);
    $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
    // As PDODB: no rows is false, and the load of one object gets its row.
    if (!$rows) {
        return false;
    }
    return preg_match('/LIMIT \d+$|FROM `pxeMenu`/', $sql) ? $rows : $rows[0];
};

const WOP_ADMIN = 1;
const WOP_VIEW = 2;
const WOP_IPXE = 3;
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [
    WOP_ADMIN => ['*'],
    WOP_VIEW => ['winpe.view'],
    WOP_IPXE => ['winpe.view', 'ipxe.view'],
    4 => ['winpe.view', 'winpe.edit'],
    5 => ['winpe.view', 'storagenode.view', 'storagenode.edit']
]);

/** Puts user N on the request. */
$as = static function (int $userID): void {
    $user = (new User())->set('id', $userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
};
/**
 * One request to the page. jsonSend() exits, so a subclass captures its
 * answer.
 *
 * @return array [status, output or body]
 */
$ask = static function (string $method, ?int $id = null, array $get = []): array {
    $GLOBALS['node'] = 'winpe';
    $GLOBALS['sub'] = strtolower($method);
    $GLOBALS['id'] = $id;
    if (null === $id) {
        unset($GLOBALS['id']);
    }
    $_GET = $get;
    $page = new class extends WinpeManagement {
        protected static function jsonSend($code, $body)
        {
            throw new \RuntimeException((string)$body, (int)$code);
        }
    };
    ob_start();
    try {
        $page->{$method}();
    } catch (\RuntimeException $sent) {
        if ($sent instanceof \PDOException || $sent->getCode() < 200) {
            throw $sent;
        }
        return [$sent->getCode(), json_decode($sent->getMessage(), true)];
    } finally {
        $out = (string)ob_get_clean();
    }
    return [200, $out];
};
/** Adds one media. $files is the number of files that it has. */
$add = static function (int $id, string $name, int $files, int $wim = 0, string $description = '') use ($lite): void {
    $values = [];
    foreach ([1024, 2048, 5 * 1048576] as $i => $size) {
        array_push($values, $i < $files ? str_repeat((string)($i + 1), 64) : '', $i < $files ? $size : 0);
    }
    $lite->prepare(
        'INSERT INTO winpeMedia (wpmID, wpmName, wpmDescription, wpmWimImaging, wpmBcdSHA256, wpmBcdSize,'
        . ' wpmSdiSHA256, wpmSdiSize, wpmWimSHA256, wpmWimSize) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute(array_merge([$id, $name, $description, $wim], $values));
};
$bad = '<img src=x onerror=alert(1)>';
$safe = '&lt;img src=x onerror=alert(1)&gt;';

// ------------------------------------------------------------------ 1. the menu

$menu = FogTestHarness::callStatic('FOG\Base\FOGPage', '_nodeMenuStrings', ['winpe']);
$t->check('Overview is first in the menu, then the list and Create', ['overview', 'list', 'add'] === array_keys($menu));
$map = (new \ReflectionClassConstant(Authorization::class, 'SUB_OVERRIDES'))->getValue()['winpe'];
foreach (['overview', 'overviewPane', 'getOverview', 'getOverviewMedia'] as $sub) {
    $t->check(
        "$sub is in the sub map, and needs winpe.view",
        'winpe.view' === ($map[strtolower($sub)] ?? '')
        && 'winpe.view' === Authorization::resolvePagePermission('winpe', $sub, false)
    );
}

// ------------------------------------------------------------------ 2. the list

$as(WOP_VIEW);
list($status, $list) = $ask('getOverviewMedia');
$t->check('no media at all: an empty list', 200 === $status && ['media' => [], 'more' => false] === $list);
$add(1, 'none', 0);
$add(2, 'one of three', 1, 1);
$add(3, 'ready 50% x', 3, 1);
$add(4, 'ready 500 x', 3, 1);
$add(5, $bad, 3);
list(, $list) = $ask('getOverviewMedia');
$t->check(
    'the badge is the number of missing files: ' . json_encode($list),
    ['none' => 3, 'one of three' => 2, 'ready 50% x' => 0, 'ready 500 x' => 0, $bad => 0]
        == array_column($list['media'], 'missing', 'name')
);
$t->check(
    'each item asks for a warning badge, so 0 draws none',
    ['text-bg-warning'] === array_values(array_unique(array_column($list['media'], 'badgeClass')))
);
$names = static function (string $search) use ($ask): array {
    return array_column($ask('getOverviewMedia', null, ['search' => $search])[1]['media'], 'name');
};
$t->check('the search finds a part of a name', ['ready 50% x', 'ready 500 x'] === $names('ready'));
$t->check('% in the search is not a wildcard', ['ready 50% x'] === $names('50%') && ['ready 50% x'] === $names('%'));
$t->check('_ and ! in the search are not special', [] === $names('n_ne') && [] === $names('!'));
$scoped = WinpeManagement::overviewMedia('', '`winpeMedia`.`wpmID` IN (2) OR 1=0');
$t->check('a scope from a plugin bounds the list', [2] === array_column($scoped['media'], 'id'));
$scoped = WinpeManagement::overviewMedia('ready', '`winpeMedia`.`wpmID` IN (2) OR 1=0');
$t->check('and a search does not widen it', [] === $scoped['media']);
$lite->exec("UPDATE winpeMedia SET wpmBcdSHA256 = 'short', wpmSdiSize = 0 WHERE wpmID = 5");
$t->check(
    'a file with no valid hash, or with no size, is missing',
    2 === array_column($ask('getOverviewMedia')[1]['media'], 'missing', 'id')[5]
);
$lite->exec('DELETE FROM winpeMedia WHERE wpmID = 5');
$add(5, $bad, 3);

$lite->beginTransaction();
for ($i = 6; $i <= 200; $i++) {
    $add($i, "m$i", 3);
}
$full = $ask('getOverviewMedia')[1];
$t->check('200 media: all of them, and no more', 200 === count($full['media']) && false === $full['more']);
$add(201, 'm201', 3);
$full = $ask('getOverviewMedia')[1];
$t->check('201 media: 200 of them, and more', 200 === count($full['media']) && true === $full['more']);
$lite->rollBack();

// ------------------------------------------------------------------ 3. the pane

$lite->exec(
    "INSERT INTO pxeMenu VALUES (31, 'fog.winpe.3', 3), (32, 'tools', 3), (33, 'tools', 3), (34, '$bad', 3), (41, 'fog.winpe.4', 4)"
);
/** The pane of a media, as the page loads it, and as the refresh gets it. */
$pane = static function (int $id) use ($ask, $t): string {
    list(, $html) = $ask('overviewPane', $id);
    list($status, $body) = $ask('getOverview', $id);
    $t->check("media $id: the refresh holds the HTML of the pane", 200 === $status && ['content' => $html] === $body);
    return (string)$html;
};
$text = static function (string $html): string {
    return html_entity_decode(strip_tags(str_replace('><', '> <', $html)), ENT_QUOTES);
};
$boots = 'A WIM deploy or capture task boots this media now.';
$bootsNot = 'A WIM deploy or capture task does not boot this media now.';
$clients = 'An ARM client and a 32-bit UEFI client cannot run a WIM task.';

$as(WOP_IPXE);
$html = $pane(3);
$t->check(
    'the pane names its media, with a link to its edit page',
    false !== strpos($html, 'data-media-id="3"')
    && false !== strpos($html, '<a href="?node=winpe&sub=edit&id=3">ready 50% x</a>')
);
$t->check('no description: no empty line for it', false === strpos($html, '<p></p>'));
$t->check(
    'the tiles: the status, the switch and the size of the three files',
    1 === preg_match('/Ready\s+Status\s+On\s+WIM imaging\s+5\.00 MiB\s+Total size/', $text($html))
);
$t->check(
    'the files, each with its size and its SHA-256',
    1 === preg_match(
        '/BCD store \(bcd\)\s+1\.00 KiB\s+1{64}\s+boot\.sdi\s+2\.00 KiB\s+2{64}\s+boot\.wim\s+5\.00 MiB\s+3{64}/',
        $text($html)
    ) && false === strpos($html, 'Not uploaded yet')
);
$t->check(
    'with ipxe.view each entry is a link, and two entries with one name are two links',
    false !== strpos($html, '<a href="?node=ipxe&sub=edit&id=31">fog.winpe.3</a>')
    && false !== strpos($html, '<a href="?node=ipxe&sub=edit&id=32">tools</a>')
    && false !== strpos($html, '<a href="?node=ipxe&sub=edit&id=33">tools</a>')
    && false === strpos($html, 'fog.winpe.4')
);
$t->check(
    'only the entry of the media itself is marked as automatic',
    1 === substr_count($html, 'Automatic') && 1 === preg_match('#fog\.winpe\.3</a><span[^>]*>Automatic</span>#', $html)
);
$t->check('an entry name is text', false !== strpos($html, $safe) && false === strpos($html, '<img'));
$t->check(
    'the media with the lowest ID that is flagged and complete boots a WIM task, and the line names the other clients',
    false !== strpos($html, $boots . ' ' . $clients) && false === strpos($html, $bootsNot)
);
$html = $pane(4);
$t->check('a later one does not', false !== strpos($html, $bootsNot . ' ' . $clients) && false === strpos($html, $boots));

$as(WOP_VIEW);
$html = $pane(3);
$t->check(
    'without ipxe.view the entries are named, with no link',
    false === strpos($html, 'node=ipxe') && false !== strpos($html, 'fog.winpe.3') && 2 === substr_count($html, 'tools')
);
$html = $pane(2);
$t->check(
    'one of three files: Incomplete, and the two others are not uploaded yet',
    1 === preg_match('/Incomplete\s+Status\s+On\s+WIM imaging\s+1\.00 KiB\s+Total size/', $text($html))
    && 2 === substr_count($html, 'Not uploaded yet') && false !== strpos($html, str_repeat('1', 64))
);
$t->check(
    'a flagged media that is not complete boots no WIM task, and no entry is said',
    false !== strpos($html, $bootsNot) && false !== strpos($html, 'No iPXE menu entry boots this media.')
);
$html = $pane(1);
$t->check(
    'no file: a size of 0, and the switch is off',
    1 === preg_match('/Off\s+WIM imaging\s+0\s+Total size/', $text($html)) && 3 === substr_count($html, 'Not uploaded yet')
);
$lite->prepare('UPDATE winpeMedia SET wpmDescription = ? WHERE wpmID = 5')->execute([$bad . "\nline two"]);
$html = $pane(5);
$t->check(
    'HTML in a name and in a description is text, and a line break stays',
    2 === substr_count($html, $safe) && false === strpos($html, '<img') && 1 === preg_match('#&gt;<br />\s*line two#', $html)
);
foreach (['overviewPane', 'getOverview'] as $method) {
    $t->check("$method with no ID is 404", 404 === $ask($method)[0]);
}

// ------------------------------------------------------------------ 4. the page

/** Whether the parts are in the markup once each, in this order. */
$inOrder = static function (string $html, array $parts): bool {
    $at = 0;
    foreach ($parts as $part) {
        $found = strpos($html, $part);
        if (1 !== substr_count($html, $part) || $found < $at) {
            return false;
        }
        $at = (int)$found;
    }
    return true;
};
$as(WOP_ADMIN);
foreach (['no media selected' => null, 'a media selected' => 3] as $what => $id) {
    list(, $html) = $ask('overview', $id);
    $t->check(
        "$what: the card, the shell and the dialog, once each and in this order",
        $inOrder($html, ['id="wim-readiness"', 'id="winpe-media-overview"', 'id="winpe-media-overview-pane"', 'id="wim-readiness-modal"'])
        && false !== strpos($html, 'data-selected="' . (int)$id . '"')
    );
    $t->check(
        "$what: the requests of the card name no media",
        false !== strpos($html, 'data-url="?node=winpe&amp;sub=getWimReadiness"')
        && false !== strpos($html, 'data-send="?node=winpe&amp;sub=wimturnon"')
    );
}
foreach (['data-node="winpe"', 'data-list-sub="getOverviewMedia"', 'data-items-key="media"', 'data-badge-key="missing"'] as $attribute) {
    $t->check("the shell has $attribute", false !== strpos($html, $attribute));
}
$t->check('the pane has no card and no dialog', false === strpos($pane(3), 'wim-readiness'));
foreach ([WOP_VIEW => 'winpe.view only', 4 => 'no storagenode.edit', 5 => 'no winpe.edit'] as $userID => $who) {
    $as($userID);
    list(, $html) = $ask('overview');
    $t->check(
        "$who: the card, and no button and no dialog",
        false !== strpos($html, 'id="wim-readiness"') && false === strpos($html, 'wim-readiness-open')
        && false === strpos($html, 'wim-readiness-modal')
    );
}

// ---------------------------------------------------------------- 5. the script

$js = (string)file_get_contents($web . '/management/js/fog/winpe/fog.winpe.overview.js');
$t->check(
    'the script uses the shared list, and refreshes on setInterval and not on a setTimeout chain',
    false !== strpos($js, '$.fogOverview({') && false === strpos($js, 'function renderList')
    && 1 === preg_match('/setInterval\(loadWinpeOverview,/', $js) && false === strpos($js, 'setTimeout(')
);
$t->check(
    'the poll guards on its own element before the request (ADR 0012)',
    1 === preg_match('/function loadWinpeOverview\(\) \{.*?querySelector\(CARD\).*?return;.*?\$\.ajax/s', $js)
);

$t->finish();
