<?php
/**
 * Every tag on a group edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the split box checked and unchecked:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column;
 * - the delete box andHosts opts out and writes nothing on an edit save. It is
 *   posted to sub=delete, and an Update with it ticked leaves the member
 *   hosts, their membership and the group alone;
 * - the Power tab forms opt out: the cron form writes one groupPowerManagement
 *   row, the instant form one powerManagement row per member host, and
 *   neither writes a column of the group;
 * - a stale baseline on the General tab is refused with a 409 that writes
 *   nothing.
 *
 * The Power tab dirties no Group column, so a stale column cannot refuse it:
 * it is NOT testable by a stale baseline. The write happens before save()
 * (GroupManagement::groupPowermanagementPost), and a refused save would leave
 * it. This test names that, and asserts the property that holds either way:
 * the other admin's change to the group row survives the post.
 *
 * Wake On LAN is not posted here: it sends packets and writes no row.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_group_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-group-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field group DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('group');
$t = new FogChecks();

/**
 * The real group page, stubbed as EfdPageStub says.
 */
class EfgPage extends \FOG\Pages\GroupManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'group',
    'class' => EfgPage::class,
    'node' => 'group',
    'tab' => 'group-general',
    'model' => 'Group',
    'optClass' => 'Group',
    'table' => 'groups',
    'idCol' => 'groupID',
    'names' => ['group', 'description', 'order', 'expectedHosts', 'autoSpeedSplit', 'andHosts'],
    // The two number boxes take a number, not a letter.
    'known' => [
        'order' => function ($current) {
            return (string)((int)$current + 1);
        },
        'expectedHosts' => function ($current) {
            return (string)((int)$current + 1);
        }
    ],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    // true: the split box is ticked; false: it is not.
    'seed' => function (\PDO $pdo, $checked) {
        efdClear($pdo, ['groups', 'groupMembers', 'hosts', 'powerManagement', 'groupPowerManagement']);
        $pdo->exec(
            "INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`, `groupOrder`,"
            . " `groupExpectedHosts`, `groupAutoSpeedSplit`) VALUES (1, 'efgroup', 'original description', 3, 5, "
            . ($checked ? '1' : '0') . ')'
        );
    }
];

/**
 * Seed group 1 with two member hosts.
 *
 * @param \PDO  $pdo the connection
 * @param array $cfg the page's config, whose seed makes the group
 *
 * @return void
 */
function efgSeedMembers(\PDO $pdo, array $cfg)
{
    ($cfg['seed'])($pdo, true);
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'efhost1'), (2, 'efhost2')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1)');
}

efdGeneralChecks($t, $pdo, $cfg);

// ---------------------------------------------------------------------------
// The delete box on an Update: the member hosts are untouched.
// ---------------------------------------------------------------------------
efgSeedMembers($pdo, $cfg);
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$t->check(
    'andHosts: the box is drawn unticked, so a plain Update does not post it',
    !array_key_exists('andHosts', $rendered)
);
$hostsBefore = [
    'hosts' => $pdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn(),
    'members' => $pdo->query('SELECT COUNT(*) FROM `groupMembers`')->fetchColumn()
];
$sums = efdSiblings($pdo, 'groups');
list($status, $error) = efdPost(
    EfgPage::class,
    'group',
    'group-general',
    efdBrowserPost(['andHosts' => 'on', 'description' => 'edited with andHosts ticked'] + $rendered)
);
$t->check("andHosts: an Update with the box ticked saves (202) [$status $error]", 202 === $status);
$t->check(
    'andHosts: the member hosts and the memberships are all still there',
    $hostsBefore === [
        'hosts' => $pdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn(),
        'members' => $pdo->query('SELECT COUNT(*) FROM `groupMembers`')->fetchColumn()
    ]
);
$t->check(
    'andHosts: the group row still exists and holds the new description',
    'edited with andHosts ticked' === $pdo->query('SELECT `groupDesc` FROM `groups` WHERE `groupID` = 1')->fetchColumn()
);
$t->check(
    'andHosts: no table is written but the group, its membership sync and the audit row ['
    . implode(',', efdSiblingDiff($sums, efdSiblings($pdo, 'groups'))) . ']',
    [] === array_diff(efdSiblingDiff($sums, efdSiblings($pdo, 'groups')), ['history'])
);

// ---------------------------------------------------------------------------
// The Power tab: the forms opt out and write other tables, never the group.
// ---------------------------------------------------------------------------
efgSeedMembers($pdo, $cfg);
$powerForms = [];
foreach (efdForms(efdParse(efdRender(EfgPage::class, 'group')), 'group') as list($tab, $form)) {
    if ('group-powermanagement' === $tab) {
        $powerForms[] = $form;
    }
}
$t->check('power: the tab draws two forms (cron and instant) [' . count($powerForms) . ']', 2 === count($powerForms));
$map = efdKeys('Group');
$posted = [];
foreach ($powerForms as $form) {
    foreach (efdElements($form) as $r) {
        $name = $r['name'];
        $posted[$name] = true;
        $t->check(
            "power: $name carries data-fog-no-field and no data-fog-field",
            $r['el']->hasAttribute('data-fog-no-field') && !$r['el']->hasAttribute('data-fog-field')
        );
        $t->check("power: $name is on the allowlist with a writes value", null !== efdOptOut('Group', $name, $map));
    }
}
$names = array_keys($posted);
sort($names);
$want = ['action', 'pmadd', 'pmaddod', 'scheduleCronDOM', 'scheduleCronDOW', 'scheduleCronHour', 'scheduleCronMin', 'scheduleCronMonth'];
$t->check('power: the two forms post exactly [' . implode(',', $want) . '] [' . implode(',', $names) . ']', $want === $names);

/**
 * One power post, and what it wrote.
 *
 * @param \PDO  $pdo  the connection
 * @param array $cfg  the page's config
 * @param array $post the POST fields
 *
 * @return array [status, error, changed columns of the group row, other tables]
 */
function efgPowerPost(\PDO $pdo, array $cfg, array $post)
{
    efgSeedMembers($pdo, $cfg);
    $before = efdRow($pdo, 'groups', 'groupID');
    $sums = efdSiblings($pdo, 'groups');
    list($status, $error) = efdPost(EfgPage::class, 'group', 'group-powermanagement', $post);
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'groups', 'groupID')),
        array_values(array_diff(efdSiblingDiff($sums, efdSiblings($pdo, 'groups')), ['history']))
    ];
}

// The instant form (one powerManagement row per member host) and the cron
// form (one groupPowerManagement row about the group), one routine each.
$actionTables = efdOptOut('Group', 'action', $map)['tables'];
$cron = ['action' => 'reboot', 'pmadd' => '1', 'scheduleCronMin' => '0', 'scheduleCronHour' => '3',
    'scheduleCronDOM' => '*', 'scheduleCronMonth' => '*', 'scheduleCronDOW' => '*'];
foreach ([
    'instant' => [['action' => 'reboot', 'pmaddod' => '1'], 'pmaddod', 2, 0],
    'cron' => [$cron, 'pmadd', 0, 1]
] as $form => list($post, $flag, $perHost, $groupRows)) {
    list($status, $error, $changed, $tables) = efgPowerPost($pdo, $cfg, $post);
    $want = efdOptOut('Group', $flag, $map);
    $t->check("power $form: the post saves (202) [$status $error]", 202 === $status);
    $t->check("power $form: no column of the group row is written [" . implode(',', $changed) . ']', [] === $changed);
    $t->check(
        "power $form: it writes exactly the $flag allowlist tables ["
        . implode(',', $want['tables']) . '] [' . implode(',', $tables) . ']',
        $want['tables'] === $tables
    );
    $t->check(
        "power $form: $perHost powerManagement row(s) and $groupRows groupPowerManagement row(s)",
        $perHost === (int)$pdo->query('SELECT COUNT(*) FROM `powerManagement`')->fetchColumn()
        && $groupRows === (int)$pdo->query('SELECT COUNT(*) FROM `groupPowerManagement`')->fetchColumn()
    );
    $t->check(
        "power $form: the action allowlist names every table the post wrote [" . implode(',', $actionTables) . ']',
        [] === array_diff($tables, $actionTables)
    );
}
foreach (['scheduleCronMin', 'scheduleCronHour', 'scheduleCronDOM', 'scheduleCronMonth', 'scheduleCronDOW'] as $name) {
    $t->check(
        "power cron: $name allowlist is exactly the cron table",
        ['groupPowerManagement'] === efdOptOut('Group', $name, $map)['tables']
    );
}

// ---------------------------------------------------------------------------
// The Power tab cannot be refused by a stale column: it sets no Group column.
// Another admin changes the group, this user posts the power tab from an old
// page. Whatever the answer, the other admin's change must survive.
// ---------------------------------------------------------------------------
efgSeedMembers($pdo, $cfg);
$stale = efdBaseline(EfgPage::class, 'group');
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'changed by another admin' WHERE `groupID` = 1");
$before = efdRow($pdo, 'groups', 'groupID');
efdPost(
    EfgPage::class,
    'group',
    'group-powermanagement',
    ['action' => 'reboot', 'pmaddod' => '1', 'fog_base' => json_encode($stale)]
);
$t->check(
    'power stale: a post of the Power tab from an old page leaves the other admin\'s group change alone '
    . '(the tab dirties no Group column, so it is not testable by a stale column)',
    [] === efdChangedColumns($before, efdRow($pdo, 'groups', 'groupID'))
);
// CHARACTERIZATION of scorecard row 58, not a wish: today the instant fan-out
// runs before save() and the page cannot refuse it, so the rows are written
// from a stale page. A fix that moves the fan-out behind a refusal flips this
// check ON PURPOSE; change it in that pull request.
$t->check(
    'power stale (characterization of scorecard row 58): the powerManagement rows ARE written despite the stale page [rows '
    . $pdo->query('SELECT COUNT(*) FROM `powerManagement`')->fetchColumn() . ']',
    2 === (int)$pdo->query('SELECT COUNT(*) FROM `powerManagement`')->fetchColumn()
);

// ---------------------------------------------------------------------------
// A stale baseline on the General tab: another admin changes the description,
// this user changes it too. The save is refused and nothing is written. The
// group form holds no secret.
// ---------------------------------------------------------------------------
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));
// With the delete box ticked on the stale post, the members are still safe.
$cfgMembers = [
    'label' => 'group (andHosts ticked)',
    'seed' => function (\PDO $pdo, $checked) use ($cfg) {
        efgSeedMembers($pdo, $cfg);
    }
] + $cfg;
$result = efdStaleConflict($pdo, $cfgMembers, ['andHosts' => 'on']);
efdConflictChecks($t, $cfgMembers, $result);
$t->check(
    'conflict: with andHosts ticked, both hosts and both memberships remain',
    2 === (int)$pdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn()
    && 2 === (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers`')->fetchColumn()
);

$t->finish();
