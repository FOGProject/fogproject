<?php
/**
 * The named schema step gh3688-retire-ou writes the OU of the retired ou
 * plugin into each linked host (#3688).
 *
 * THE RISK. A host that loses its OU joins the domain in the wrong place, and
 * so with the wrong policies. A host that Directory Groups manages must keep
 * the OU that Directory Groups wrote. The rows must stay, because Directory
 * Groups imports them when it is installed.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3688-retire-ou-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema gh3688 retire ou: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/plugin-retire-db.php';

/**
 * The step, with the tables of the plugin.
 */
class OuRetireRig extends PluginRetireRig
{
    const STEP = 'gh3688-retire-ou';
    const AUDITS = "`auditLog` WHERE `alType` = 'schema.ou.convert'";
    const PLUGIN = 'ou';

    /**
     * What an installed plugin leaves.
     *
     * @param array $ous    id => [name, DN]
     * @param array $links  each [OU, host], in the order of oaID
     * @param int[] $hosts  the hosts
     * @param bool  $old    the 1.5 tables: MyISAM, no foreign key
     * @param array $plugin pInstalled and pState
     */
    public function install(array $ous, array $links, array $hosts, bool $old = false, array $plugin = ['1', '1']): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS `ouAssoc`');
        $this->pdo->exec('DROP TABLE IF EXISTS `ou`');
        $this->start($hosts, $plugin);
        $this->sql(
            'CREATE TABLE `ou` (`ouID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `ouName` VARCHAR(255) NOT NULL,'
            . ' `ouDN` VARCHAR(255) NOT NULL) ENGINE=' . ($old ? 'MyISAM' : 'InnoDB') . ' DEFAULT CHARSET=utf8'
        );
        $this->sql(
            'CREATE TABLE `ouAssoc` (`oaID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `oaOUID` INT NOT NULL,'
            . ' `oaHostID` INT NOT NULL'
            . ($old ? ') ENGINE=MyISAM' : ', UNIQUE KEY (`oaHostID`), CONSTRAINT `fk_ouAssoc_oaOUID` FOREIGN KEY'
                . ' (`oaOUID`) REFERENCES `ou` (`ouID`) ON DELETE CASCADE, CONSTRAINT `a_hand_named_ou_key`'
                . ' FOREIGN KEY (`oaHostID`) REFERENCES `hosts` (`hostID`) ON DELETE CASCADE) ENGINE=InnoDB')
        );
        foreach ($ous as $id => $ou) {
            $this->sql('INSERT INTO `ou` (`ouID`, `ouName`, `ouDN`) VALUES (?, ?, ?)', array_merge([$id], $ou));
        }
        foreach ($links as $link) {
            $this->sql('INSERT INTO `ouAssoc` (`oaOUID`, `oaHostID`) VALUES (?, ?)', $link);
        }
        foreach ($hosts as $id) {
            $this->sql('UPDATE `hosts` SET `hostADOU` = ? WHERE `hostID` = ?', ["OU=own$id", $id]);
        }
    }

    /**
     * Every host as id => its OU.
     */
    public function ous(): array
    {
        return $this->pdo->query('SELECT `hostID`, `hostADOU` FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}

$rig = new OuRetireRig('schema-named-gh3688-retire-ou-db');
$pdo = $rig->pdo;
$t = $rig->t;

$err = $rig->runStep();
$t->check('the step runs on a server that never had the plugin: ' . (string)$err, null === $err);
$t->check('and it reports nothing there', 0 === $rig->count(OuRetireRig::AUDITS));

$long = 'OU=' . str_repeat("\u{e9}", 252);
$rig->install(
    [1 => ['Lab', 'OU=Lab,DC=example,DC=com'], 2 => ['Long', $long], 3 => ['No DN', ' ']],
    [[1, 1], [2, 2], [3, 3]],
    [1, 2, 3, 4]
);
$rig->sql("UPDATE `hosts` SET `hostUseAD` = '1', `hostADDomain` = 'example.com', `hostADUser` = 'joiner' WHERE `hostID` = 1");
$roleID = (int)$pdo->query('SELECT MIN(`rID`) FROM `roles`')->fetchColumn();
foreach (['ou.view', 'ou.*', 'ouother.view'] as $grant) {
    $rig->sql('INSERT IGNORE INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (?, ?)', [$roleID, $grant]);
}
$hostsBefore = $rig->hostsWithout('hostADOU');
$t->check('setup: the plugin has two foreign keys', 2 === $rig->foreignKeys('ou', 'ouAssoc'));
$err = $rig->runStep();
$t->check('the step runs: ' . (string)$err, null === $err);
$t->check(
    'the OU replaces the own one, an empty DN changes nothing, and so does no link',
    [1 => 'OU=Lab,DC=example,DC=com', 2 => $long, 3 => 'OU=own3', 4 => 'OU=own4'] === $rig->ous()
);
$t->check('no other field of any host changed', $hostsBefore === $rig->hostsWithout('hostADOU'));
$t->check(
    'the report has the count, the replaced value and the link that did not convert',
    $rig->says(
        '2 host(s)',
        '"h1": Its own OU was "OU=own1"',
        'now "OU=Lab,DC=example,DC=com"',
        'Not converted: "h3": It does not get the OU "No DN"'
    )
    && 'partial' === $rig->report()[1] && 2 === (int)$rig->report()[2]
);
$t->check('the plugins row is gone', 0 === $rig->count("`plugins` WHERE `pName` = 'ou'"));
$t->check('no foreign key is left', 0 === $rig->foreignKeys('ou', 'ouAssoc'));
$t->check(
    'the role grants are gone, and a node that only starts alike keeps its own',
    ['ouother.view'] === $rig->column("SELECT DISTINCT `rpName` FROM `rolePermissions` WHERE `rpName` LIKE 'ou%'")
);
$t->check('the rows stay for Directory Groups', 3 === $rig->count('`ou`') && 3 === $rig->count('`ouAssoc`'));

$rig->sql("UPDATE `hosts` SET `hostADOU` = 'OU=changed' WHERE `hostID` = 1");
$rig->boot();
$err = $rig->runStep();
$t->check(
    'a second run after a boot keeps an OU that was changed since: ' . (string)$err,
    null === $err && 'OU=changed' === $rig->ous()[1] && 1 === $rig->count(OuRetireRig::AUDITS)
);

// The 1.5 tables: several links for one host. The last valid one won.
$rig->install(
    [1 => ['A', 'OU=A'], 2 => ['B', 'OU=B'], 3 => ['No DN', ''], 4 => ['', 'OU=noname']],
    // Host 1: the last link, which has the lower OU ID. Host 2: the last OU
    // has no DN. Host 3: no name. Host 4: no such OU. Host 88: no such host.
    [[2, 1], [1, 1], [2, 2], [3, 2], [1, 3], [4, 3], [77, 4], [1, 88]],
    [1, 2, 3, 4],
    true
);
$err = $rig->runStep();
$t->check(
    'the last valid link wins: ' . (string)$err . json_encode($rig->ous()),
    [1 => 'OU=A', 2 => 'OU=B', 3 => 'OU=A', 4 => 'OU=own4'] === $rig->ous()
);
$t->check(
    'the report names the link to an OU with no DN and the one with no name',
    $rig->says('"h2": It does not get the OU "No DN" (DN "")', '"h3": It does not get the OU "" (DN "OU=noname")')
    && 'partial' === $rig->report()[1]
);
$rig->install([1 => ['A', 'OU=A']], [[1, 1]], [1], true);
$err = $rig->runStep();
$t->check(
    'with nothing left out, the report is not partial: ' . (string)$err,
    null === $err && 'allowed' === $rig->report()[1]
);

// ---------------------------------------------------------------------------
// Directory Groups.
// ---------------------------------------------------------------------------
$rig->sql("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (900, 'managed'), (901, 'plain')");
$managed = static function (array $plugin, string $own = 'OU=own1') use ($rig): ?string {
    $rig->install([1 => ['A', 'OU=A']], [[1, 1], [1, 2], [1, 3]], [1, 2, 3], true);
    $rig->sql('UPDATE `hosts` SET `hostADOU` = ? WHERE `hostID` = 1', [$own]);
    $rig->sql('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 900), (2, 901)');
    $rig->sql("DELETE FROM `plugins` WHERE `pName` = 'directorygroups'");
    $rig->sql("INSERT INTO `plugins` (`pName`, `pInstalled`, `pState`) VALUES ('directorygroups', ?, ?)", $plugin);
    return $rig->runStep();
};
$err = $managed(['1', '1']);
$t->check(
    'Directory Groups active with no tables manages nothing: ' . (string)$err,
    null === $err && [1 => 'OU=A', 2 => 'OU=A', 3 => 'OU=A'] === $rig->ous()
);
$rig->sql('CREATE TABLE `directoryOUs` (`doID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `doDN` VARCHAR(255) NOT NULL)');
$err = $managed(['1', '1']);
$t->check(
    'and so does one from before its core groups: ' . (string)$err,
    null === $err && [1 => 'OU=A', 2 => 'OU=A', 3 => 'OU=A'] === $rig->ous()
);
$rig->sql('ALTER TABLE `directoryOUs` ADD COLUMN `doGroupID` INT NULL DEFAULT NULL');
$rig->sql("INSERT INTO `directoryOUs` (`doDN`, `doGroupID`) VALUES ('OU=D', 900), ('OU=E', NULL)");
$err = $managed(['1', '1']);
$t->check(
    'a member of a managed group keeps its OU, and a member of another group does not: ' . (string)$err,
    null === $err && [1 => 'OU=own1', 2 => 'OU=A', 3 => 'OU=A'] === $rig->ous()
);
$t->check(
    'the report names the host that kept its OU',
    $rig->says('2 host(s)', '"h1": Directory Groups manages this host') && 'partial' === $rig->report()[1]
);
$err = $managed(['1', '1'], ' ');
$t->check(
    'a member of a managed group with no OU gets the one of the plugin: ' . (string)$err,
    null === $err && [1 => 'OU=A', 2 => 'OU=A', 3 => 'OU=A'] === $rig->ous()
);
$err = $managed(['1', '0']);
$t->check(
    'Directory Groups that is off manages nothing: ' . (string)$err,
    null === $err && [1 => 'OU=A', 2 => 'OU=A', 3 => 'OU=A'] === $rig->ous()
);

// ---------------------------------------------------------------------------
// The rules that every retirement has.
// ---------------------------------------------------------------------------
$rig->commonCases(
    static function (array $plugin) use ($rig) {
        $rig->install([1 => ['A', 'OU=A']], [[1, 1]], [1], true, $plugin);
    },
    [$rig, 'ous'],
    'ou',
    'ouAssoc'
);

$t->finish();
