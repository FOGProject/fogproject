<?php
/**
 * The Hosts With No Model grid pages on the server (#3203), through the real
 * page against a real scratch database.
 *
 * WHAT THIS PINS, for sub=getUnassignedList as DataTables asks it:
 *  - one request returns one page, and the draw, the total and the filtered
 *    count are the SQL counts (the old list answered every row, no counts);
 *  - the order of a host column is applied before the page is cut, and the
 *    Why no model column is not orderable (an order on it falls back to the
 *    host name);
 *  - a search finds a host by any of its host columns, also by a string that
 *    the inventory endpoint stored HTML-escaped, and counts only the found
 *    rows as filtered; a LIKE wildcard in the search is plain text;
 *  - the Filter button (SearchBuilder) and the column boxes are applied in
 *    SQL with the page and the filtered count (#3324), on the text as the
 *    page shows it; a rule on a column the grid does not allow (Why no
 *    model, a table column, a name built to break out of the identifier) is
 *    dropped; the payload types the five host columns for the picker;
 *  - the matcher still names the reason of each row of the page;
 *  - a user bounded to a site sees only the hosts of that site in the total,
 *    the filtered count and the page, whatever the page or the search.
 *
 * The world: hosts 1 to 6 have an inventory and no model. Host 7 has a model,
 * host 8 was set to None by a person: neither is listed.
 * Site 10 holds hosts 1, 2, 3, 6, 7 and 8. Site 11 holds hosts 4 and 5.
 * User 2 reaches site 10 and holds hardwaremodel.view and host.view.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-unassigned-paging-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Pages\HardwareModelManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model unassigned paging db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('hwmpaging');
$t = new FogChecks();

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmpPage extends HardwareModelManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'scoped', 'x')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES (?, ?, ?, ?)'
);
$inv = $pdo->prepare(
    'INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iSysversion`, `iMbproductname`) VALUES (?, ?, ?, ?, ?)'
);
foreach ([
    1 => ['pg-alpha', null, 0, ['Dell Inc.', 'OptiPlex', '7090', 'Z1']],
    2 => ['pg-bravo', null, 0, ['HP', 'EliteDesk', '800', 'B1']],
    // Stored HTML-escaped, as the inventory endpoint stores it.
    3 => ['pg-charlie', null, 0, ['Acme&amp;Co', 'Widget', '1', 'C1']],
    4 => ['pg-delta', null, 0, ['Dell Inc.', 'Latitude', '5520', 'D1']],
    5 => ['pg-echo', null, 0, ['Lenovo', '20L9', 'T580', 'E1']],
    6 => ['pg-foxtrot', null, 0, ['Lenovo', '20L9', 'T590', 'F1']],
    7 => ['pg-golf', 1, 0, ['Lenovo', '20L9', 'T580', 'G1']],
    8 => ['pg-hotel', null, 1, ['Dell Inc.', 'OptiPlex', '7090', 'H1']],
] as $id => $h) {
    $host->execute([$id, $h[0], $h[1], $h[2]]);
    $inv->execute([$id, $h[3][0], $h[3][1], $h[3][2], $h[3][3]]);
}
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'hmp-a'), (11, 'hmp-b')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2)');
$pdo->exec(
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES '
    . '(10, 1), (10, 2), (10, 3), (10, 6), (10, 7), (10, 8), (11, 4), (11, 5)'
);
foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
    FogTestHarness::setStatic('SiteScope', $prop, $value);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [
    1 => ['*'],
    2 => ['hardwaremodel.view', 'host.view'],
]);

/**
 * Asks the list as DataTables does and returns [status, body].
 */
$ask = static function ($start = 0, $length = 25, $text = '', $col = 0, $dir = 'asc', $names = null, $builder = null, $boxes = []) {
    // The columns of the grid, by data name. A test can reorder them, as a
    // user does with a dragged column. $boxes holds the text of a column
    // box by data name; $builder is a SearchBuilder payload (#3324).
    $names = $names ?? ['name', 'sysman', 'sysproduct', 'sysversion', 'mbproductname', 'reason'];
    $post = [
        'draw' => 7,
        'start' => $start,
        'length' => $length,
        'search' => ['value' => $text],
        'columns' => array_map(static function ($n) use ($boxes) {
            return [
                'data' => $n,
                'searchable' => 'reason' === $n ? 'false' : 'true',
                'search' => ['value' => $boxes[$n] ?? ''],
            ];
        }, $names),
        'order' => [['column' => $col, 'dir' => $dir]],
    ];
    if (null !== $builder) {
        $post['searchBuilder'] = $builder;
    }
    efdRequest('hardwaremodel', '', $post);
    $GLOBALS['sub'] = 'list';
    $page = new HmpPage();
    try {
        ob_start();
        $page->getUnassignedList();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body];
    }

    return [0, []];
};
$ids = static function (array $body) {
    return array_map('intval', array_column((array)($body['data'] ?? []), 'id'));
};
$counts = static function (array $body) {
    return [(int)($body['recordsTotal'] ?? -1), (int)($body['recordsFiltered'] ?? -1)];
};

// ---- A user who reaches every host.
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

list($status, $body) = $ask();
$t->check(
    'all: draw is echoed, total and filtered are 6, got ' . json_encode([$body['draw'] ?? null, $counts($body)]),
    200 === $status && 7 === ($body['draw'] ?? null) && [6, 6] === $counts($body)
);
$t->check('all: hosts 1 to 6 by name, got ' . json_encode($ids($body)), [1, 2, 3, 4, 5, 6] === $ids($body));
$reasons = array_column((array)($body['data'] ?? []), 'reason');
$t->check(
    'all: every row names a reason, got ' . json_encode($reasons),
    6 === count($reasons) && 6 === count(array_filter($reasons))
);
$t->check(
    'all: the stored escape is decoded once for the page, got ' . json_encode($body['data'][2]['sysman'] ?? null),
    'Acme&Co' === ($body['data'][2]['sysman'] ?? null)
);

list($status, $body) = $ask(0, 2);
$t->check('page 1 of 2 rows: hosts 1, 2, got ' . json_encode($ids($body)), [1, 2] === $ids($body));
$t->check('page 1: the counts stay 6 and 6, got ' . json_encode($counts($body)), [6, 6] === $counts($body));
list($status, $body) = $ask(2, 2);
$t->check('page 2: hosts 3, 4, got ' . json_encode($ids($body)), [3, 4] === $ids($body));
list($status, $body) = $ask(4, 2);
$t->check('page 3: hosts 5, 6, got ' . json_encode($ids($body)), [5, 6] === $ids($body));
list($status, $body) = $ask(6, 2);
$t->check('past the end: no rows, total kept, got ' . json_encode([$ids($body), $counts($body)]), [] === $ids($body) && [6, 6] === $counts($body));
list($status, $body) = $ask(0, -1);
$t->check('length -1: every row, got ' . json_encode($ids($body)), [1, 2, 3, 4, 5, 6] === $ids($body));

// ---- The order, applied before the page is cut.
list($status, $body) = $ask(0, 2, '', 0, 'desc');
$t->check('order name desc, page 1: hosts 6, 5, got ' . json_encode($ids($body)), [6, 5] === $ids($body));
list($status, $body) = $ask(0, 3, '', 1, 'desc');
$t->check('order manufacturer desc, page 1: hosts 5, 6, 2, got ' . json_encode($ids($body)), [5, 6, 2] === $ids($body));
list($status, $body) = $ask(0, 2, '', 2, 'asc');
$t->check('order system product asc, page 1: hosts 5, 6 (20L9), got ' . json_encode($ids($body)), [5, 6] === $ids($body));
list($status, $body) = $ask(2, 2, '', 2, 'asc');
$t->check('order system product asc, page 2: hosts 2, 4, got ' . json_encode($ids($body)), [2, 4] === $ids($body));
list($status, $body) = $ask(0, 3, '', 5, 'asc');
$t->check('order on Why no model falls back to the name, got ' . json_encode($ids($body)), [1, 2, 3] === $ids($body));

// A dragged column: the manufacturer is first, so index 0 is sysman. The
// order follows the column by its name, not by its index.
list($status, $body) = $ask(0, 3, '', 0, 'desc', ['sysman', 'name', 'sysproduct', 'sysversion', 'mbproductname', 'reason']);
$t->check('order after a column drag: manufacturer desc, hosts 5, 6, 2, got ' . json_encode($ids($body)), [5, 6, 2] === $ids($body));

// ---- The search.
list($status, $body) = $ask(0, 25, 'dell');
$t->check('search dell: hosts 1, 4 and filtered 2 of 6, got ' . json_encode([$ids($body), $counts($body)]), [1, 4] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(0, 25, 'PG-ECHO');
$t->check('search is not case sensitive and finds a host name, got ' . json_encode($ids($body)), [5] === $ids($body));
list($status, $body) = $ask(0, 25, 'T590');
$t->check('search finds a system version, got ' . json_encode($ids($body)), [6] === $ids($body));
list($status, $body) = $ask(0, 25, 'B1');
$t->check('search finds a board product name, got ' . json_encode($ids($body)), [2] === $ids($body));
list($status, $body) = $ask(0, 25, 'Acme&Co');
$t->check('search for a string with & finds the stored escape, got ' . json_encode($ids($body)), [3] === $ids($body));
// Old rows stored through FILTER_SANITIZE_STRING hold &#39; and &#34;. The
// rows are removed after the checks, so the counts of the other checks hold.
foreach ([
    9 => ['pg-india', ['O&#39;Brien', 'P9', '1', 'I1']],
    10 => ['pg-juliet', ['A&#34;B', 'P10', '1', 'J1']],
    11 => ['pg-kilo', ['Q&amp;#39;R', 'P11', '1', 'K1']],
] as $id => $h) {
    $host->execute([$id, $h[0], null, 0]);
    $inv->execute([$id, $h[1][0], $h[1][1], $h[1][2], $h[1][3]]);
}
list($status, $body) = $ask(0, 25, "O'Brien");
$t->check("search O'Brien finds the stored &#39;, got " . json_encode($ids($body)), [9] === $ids($body));
list($status, $body) = $ask(0, 25, 'A"B');
$t->check('search A"B finds the stored &#34;, got ' . json_encode($ids($body)), [10] === $ids($body));
list($status, $body) = $ask(0, 25, '#39');
$t->check('search #39 finds only the literal text of the stored &amp;#39;, got ' . json_encode($ids($body)), [11] === $ids($body));
list($status, $body) = $ask(0, 25, '#34');
$t->check('search #34: the stored entity text is not searched, got ' . json_encode($ids($body)), [] === $ids($body));
list($status, $body) = $ask(0, 25, '&#39;');
$t->check('search &#39; finds the stored &amp;#39; only, got ' . json_encode($ids($body)), [11] === $ids($body));
list($status, $body) = $ask(0, 25, 'Q' . "'" . 'R');
$t->check("search Q'R does not find the stored &amp;#39;, got " . json_encode($ids($body)), [] === $ids($body));
$pdo->exec('DELETE FROM `inventory` WHERE `iHostID` IN (9, 10, 11)');
$pdo->exec('DELETE FROM `hosts` WHERE `hostID` IN (9, 10, 11)');
list($status, $body) = $ask(0, 25, 'amp');
$t->check('search amp: the stored escape text is not searched, got ' . json_encode($ids($body)), [] === $ids($body));
list($status, $body) = $ask(0, 25, '%');
$t->check('search % is plain text, got ' . json_encode([$ids($body), $counts($body)]), [] === $ids($body) && [6, 0] === $counts($body));
list($status, $body) = $ask(0, 25, 'pg_alpha');
$t->check('search _ is plain text, got ' . json_encode($ids($body)), [] === $ids($body));
list($status, $body) = $ask(0, 25, 'nothing-has-this');
$t->check('search with no hit: no rows, filtered 0, got ' . json_encode($counts($body)), [] === $ids($body) && [6, 0] === $counts($body));
list($status, $body) = $ask(1, 1, 'lenovo');
$t->check('search plus page: the second of two, filtered 2, got ' . json_encode([$ids($body), $counts($body)]), [6] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(0, 25, 'lenovo', 3, 'desc');
$t->check('search plus order: hosts 5 (T580) after 6 (T590) when desc, got ' . json_encode($ids($body)), [6, 5] === $ids($body));

// ---- The Filter button (SearchBuilder) and the column boxes (#3324).
$rule = static function ($data, $condition, $value) {
    return ['origData' => $data, 'condition' => $condition, 'value' => [$value], 'type' => 'string'];
};
$sb = static function (array $criteria, $logic = 'AND') {
    return ['logic' => $logic, 'criteria' => $criteria];
};
list($status, $body) = $ask();
$t->check(
    'the payload types the five host columns as strings for the Filter button, and not Why no model, got ' . json_encode($body['_searchtypes'] ?? null),
    ['name' => 'string', 'sysman' => 'string', 'sysproduct' => 'string', 'sysversion' => 'string', 'mbproductname' => 'string']
        === ($body['_searchtypes'] ?? null)
);
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('sysman', '=', 'Dell Inc.')]));
$t->check('filter manufacturer = Dell Inc.: hosts 1, 4, filtered 2 of 6, got ' . json_encode([$ids($body), $counts($body)]), [1, 4] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('name', 'starts', 'pg-e')]));
$t->check('filter host starts pg-e: host 5, got ' . json_encode($ids($body)), [5] === $ids($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('sysman', '=', 'Acme&Co')]));
$t->check('filter matches the shown text of a stored escape (Acme&Co), got ' . json_encode($ids($body)), [3] === $ids($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('sysman', '=', 'HP'), $rule('sysproduct', 'starts', 'Lat')], 'OR'));
$t->check('filter OR group: hosts 2, 4, filtered 2, got ' . json_encode([$ids($body), $counts($body)]), [2, 4] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(1, 1, '', 0, 'asc', null, $sb([$rule('sysman', '=', 'Lenovo')]));
$t->check('filter plus page: the second of two, filtered 2, got ' . json_encode([$ids($body), $counts($body)]), [6] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(0, 25, 'dell', 0, 'asc', null, $sb([$rule('sysproduct', '=', 'Latitude')]));
$t->check('filter AND the search: host 4, filtered 1, got ' . json_encode([$ids($body), $counts($body)]), [4] === $ids($body) && [6, 1] === $counts($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('sysman', 'contains', '%')]));
$t->check('filter value % is plain text, got ' . json_encode([$ids($body), $counts($body)]), [] === $ids($body) && [6, 0] === $counts($body));
// A rule on a column the grid does not allow is dropped: Why no model (the
// matcher computes it), a table column the grid does not show, and a name
// built to break out of the identifier. The valid rule beside them still
// applies.
foreach (['reason', 'hostID', 'iSysman', 'name` OR 1=1 OR `x'] as $bad) {
    list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule($bad, '=', 'x')]));
    $t->check(
        'filter on unknown column ' . json_encode($bad) . ' is ignored: 200, all 6, got ' . json_encode([$status, $ids($body), $counts($body)]),
        200 === $status && [1, 2, 3, 4, 5, 6] === $ids($body) && [6, 6] === $counts($body)
    );
}
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('hostID', '=', '1'), $rule('sysman', '=', 'HP')]));
$t->check('an unknown column beside a valid rule: only the valid rule applies, host 2, got ' . json_encode($ids($body)), [2] === $ids($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, null, ['sysman' => 'lenovo']);
$t->check('column box manufacturer lenovo: hosts 5, 6, filtered 2, got ' . json_encode([$ids($body), $counts($body)]), [5, 6] === $ids($body) && [6, 2] === $counts($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, null, ['reason' => 'x']);
$t->check('column box on Why no model is ignored, got ' . json_encode($counts($body)), [6, 6] === $counts($body));

// ---- A user bounded to site 10: hosts 1, 2, 3 and 6 only.
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));

list($status, $body) = $ask();
$t->check('scoped: total and filtered are 4, got ' . json_encode($counts($body)) . " (status $status)", 200 === $status && [4, 4] === $counts($body));
$t->check('scoped: hosts 1, 2, 3, 6, got ' . json_encode($ids($body)), [1, 2, 3, 6] === $ids($body));
list($status, $body) = $ask(2, 2);
$t->check('scoped page 2: hosts 3, 6 and the total stays 4, got ' . json_encode([$ids($body), $counts($body)]), [3, 6] === $ids($body) && [4, 4] === $counts($body));
list($status, $body) = $ask(0, 25, 'dell');
$t->check('scoped search dell: host 1 only (host 4 is site 11), got ' . json_encode([$ids($body), $counts($body)]), [1] === $ids($body) && [4, 1] === $counts($body));
list($status, $body) = $ask(0, 25, 'pg-echo');
$t->check('scoped search for an out-of-scope host: nothing, got ' . json_encode([$ids($body), $counts($body)]), [] === $ids($body) && [4, 0] === $counts($body));
list($status, $body) = $ask(0, 25, '', 1, 'desc');
$t->check('scoped order manufacturer desc: hosts 6, 2, 1, 3, got ' . json_encode($ids($body)), [6, 2, 1, 3] === $ids($body));
list($status, $body) = $ask(0, -1);
$t->check('scoped length -1: only the four hosts of the site, got ' . json_encode($ids($body)), [1, 2, 3, 6] === $ids($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('sysman', '=', 'Dell Inc.')]));
$t->check('scoped filter Dell Inc.: host 1 only (host 4 is site 11), got ' . json_encode([$ids($body), $counts($body)]), [1] === $ids($body) && [4, 1] === $counts($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, $sb([$rule('name', '=', 'pg-echo'), $rule('sysman', '=', 'HP')], 'OR'));
$t->check('scoped filter OR with an out-of-scope host: host 2 only, got ' . json_encode([$ids($body), $counts($body)]), [2] === $ids($body) && [4, 1] === $counts($body));
list($status, $body) = $ask(0, 25, '', 0, 'asc', null, null, ['sysproduct' => 'latitude']);
$t->check('scoped column box for an out-of-scope host: nothing, got ' . json_encode([$ids($body), $counts($body)]), [] === $ids($body) && [4, 0] === $counts($body));

// The row carries the serial number and the asset tag, so the reason and the
// pattern of the Create rule dialog can use them (#3584).
$pdo->exec("UPDATE `inventory` SET `iSysserial` = 'S&amp;1', `iCaseasset` = 'TAG-1' WHERE `iHostID` = 2");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "SELECT MIN(`hwmID`), NULL, 'sysserial', 'exact', 'S&1' FROM `hardwareModels`"
);
list($status, $body) = $ask();
$row = array_column((array)($body['data'] ?? []), null, 'id')[2] ?? [];
$t->check(
    'the row holds both strings, and a rule of any on the serial number matches, got ' . json_encode($row),
    'S&1' === ($row['sysserial'] ?? null) && 'TAG-1' === ($row['caseasset'] ?? null)
        && 'a rule matches' === ($row['reason'] ?? null)
);

$t->finish();
