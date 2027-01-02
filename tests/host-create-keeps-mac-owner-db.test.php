<?php
/**
 * A host that an admin creates never takes a MAC from another host (#4508):
 * the Create Host page and the import.
 *
 * THE BUG THIS GUARDS. Both check the MACs before the save, but the save wrote
 * them with an upsert, which moves a stored MAC. So a MAC that another request
 * stored in between moved to the new host. The page also showed the name of a
 * database key for a MAC that waits for approval on another host.
 *
 * A new host writes each MAC with a plain INSERT now (Host::keepMacOwners()).
 * A taken MAC refuses the host with the text of the check, and no host stays.
 * The API create is in tests/api-host-mac-owned-409-db.test.php.
 *
 * This runs the real addPost() and importText() in process against a real
 * scratch database with the real foreign keys. A PDO subclass
 * (tests/lib/agent-enroll-db.php) runs the write of another request, on its
 * own connection, just before one statement.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-create-keeps-mac-owner-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host create keeps the MAC owner: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/agent-enroll-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollBoot($db);
enrollForeignKeys($pdo);
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'snapshot');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$_SESSION = [];
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north')");

/** The real host page, stubbed as EfdPageStub says. */
class HostCreateMacPage extends \FOG\Pages\HostManagement
{
    use EfdPageStub;
}

$n = 0;
/** A MAC no other case uses. */
$mac = static function () use (&$n) {
    return sprintf('02:45:08:01:00:%02x', ++$n);
};
$macsOf = static function ($hostID) use ($pdo) {
    $q = $pdo->prepare('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
    $q->execute([(int)$hostID]);

    return $q->fetchAll(\PDO::FETCH_COLUMN);
};
$hostID = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostID` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);

    return (int)$q->fetchColumn();
};
$rival = enrollMacHost($pdo, 'rival', 0, [$mac()]);
/** The write of another request, and $also, before write $nth of a MAC. */
$rivalStores = static function ($m, $nth, ?callable $also = null) use ($pdo, $rival) {
    $seen = 0;
    $race = static function () use (&$race, &$seen, $pdo, $rival, $m, $nth, $also) {
        if (++$seen < $nth) {
            EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', $race];
            return;
        }
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '$m')");
        if ($also) {
            $also();
        }
    };
    EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', $race];
};
/**
 * The write of another request before the next save locks its MACs.
 *
 * In a transaction, the read that looks for a reserved MAC (#3146) locks the
 * range of the MAC until the end, so another request waits there. It runs in
 * this process, so it would wait for itself: it has to win before that read.
 *
 * With $checked, first after the next check of the owners. For a row that is
 * not the first one, when each row has a transaction of its own.
 */
$rivalFirst = static function ($m, $checked = false) use ($pdo, $rival) {
    $lock = ['/FROM hostMAC m JOIN hosts h .* FOR UPDATE/s', static function () use ($pdo, $rival, $m) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '$m')");
    }];
    EnrollMacPdo::$before = !$checked ? $lock : ['/SELECT `hmMAC` FROM `hostMAC` WHERE `hmMAC` IN/', static function () use ($lock) {
        EnrollMacPdo::$before = $lock;
    }];
};
// MariaDB 11.6.2 and later end a transaction that locks a row which changed
// after it began (1020), so the race is another one there.
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->link()->exec('SET SESSION innodb_snapshot_isolation = OFF');
} catch (\PDOException $e) {
    // Another server: it has no such setting.
    unset($e);
}

/** Posts the Create Host page and returns [status, error text]. */
$create = static function ($name, $m) {
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'add';
    $_POST = ['host' => $name, 'mac' => $m];
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $_POST;
    ob_start();
    try {
        (new HostCreateMacPage())->addPost();
    } catch (\EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    } finally {
        ob_end_clean();
    }

    return [0, ''];
};
$refused = [400, 'Add host failed! The value of mac is already in use'];

$m = $mac();
$got = $create('ui-free', $m);
$t->check('page, free MAC: creates the host (got ' . json_encode($got) . ')', [201, ''] === $got);
$t->check('page, free MAC: it has the MAC', [$m] === $macsOf($hostID('ui-free')));

$m = $mac();
$rivalFirst($m);
$got = $create('ui-race', $m);
EnrollMacPdo::$before = null;
$t->check('page, race: refused (got ' . json_encode($got) . ')', $refused === $got);
$t->check('page, race: the other host keeps the MAC', in_array($m, $macsOf($rival), true));
$t->check('page, race: no host is left behind', 0 === $hostID('ui-race'));

$m = $mac();
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '$m', 1)");
$got = $create('ui-wait', $m);
$t->check('page, MAC pending elsewhere: refused (got ' . json_encode($got) . ')', $refused === $got);
$t->check('page, MAC pending elsewhere: the other host keeps it', in_array($m, $macsOf($rival), true));
$t->check('page, MAC pending elsewhere: no host is made', 0 === $hostID('ui-wait'));

/** Imports one host and returns [title, text]. */
$import = static function ($name, array $macs, $assoc) {
    $page = Route::importExportPage('host', 'import');
    $cell = implode('|', $macs);
    list(, $body) = $page->importText("primac,name,associations\n$cell,$name,$assoc\n", false);

    return [(string)($body['title'] ?? ''), (string)($body['warning'] ?? ($body['error'] ?? ''))];
};
// With a site, the save runs in a transaction.
foreach (['no site' => '', 'a site' => 'site:north'] as $case => $assoc) {
    $tag = '' === $assoc ? 'n' : 's';
    $macs = [$mac(), $mac()];
    $got = $import("imp-$tag-free", $macs, $assoc);
    $t->check("import, $case, free MACs: imports (got " . json_encode($got) . ')', 'Import Succeeded' === $got[0]);
    $t->check("import, $case, free MACs: it has them", $macs === $macsOf($hostID("imp-$tag-free")));
    $t->check(
        "import, $case, free MACs: its site",
        ('' === $assoc ? 0 : 1) === (int)$pdo->query(
            'SELECT COUNT(*) FROM `siteHostMembers` WHERE `shmHostID` = ' . $hostID("imp-$tag-free")
        )->fetchColumn()
    );

    foreach (['primary' => ['mac', 0], 'extra' => ['macs', 1]] as $which => list($field, $index)) {
        $macs = [$mac(), $mac(), $mac()];
        0 === $index ? $rivalFirst($macs[0]) : $rivalStores($macs[$index], $index + 1);
        \FOG\Audit\Audit::record(['type' => 'host.import', 'subjectType' => 'host', 'subjectLabel' => 'the file']);
        $got = $import("imp-$tag-$which", $macs, $assoc);
        EnrollMacPdo::$before = null;
        $subject = $pdo->query('SELECT `alSubjectID`, `alSubjectLabel` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')
            ->fetch(\PDO::FETCH_NUM);
        $t->check(
            "import, $case, race for the $which MAC: the audit row does not name the removed host (got " . json_encode($subject) . ')',
            0 === (int)$subject[0] && 'the file' === $subject[1]
        );
        $t->check(
            "import, $case, race for the $which MAC: the row fails (got " . json_encode($got) . ')',
            'Import Failed' === $got[0]
                && 0 === strpos($got[1], 'Imported: 0. Already exist: 0. Failed: 1.')
                && false !== strpos($got[1], "Row #2: The value of $field is already in use")
        );
        $t->check("import, $case, race for the $which MAC: the other host keeps it", in_array($macs[$index], $macsOf($rival), true));
        $t->check("import, $case, race for the $which MAC: no host is left behind", 0 === $hostID("imp-$tag-$which"));
        $t->check(
            "import, $case, race for the $which MAC: none of the row's other MACs is stored",
            1 === (int)$pdo->query("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` IN ('" . implode("','", $macs) . "')")->fetchColumn()
        );
    }

    // The write of a MAC fails, the primary one or another one.
    foreach (['primary' => 1, 'extra' => 0] as $which => $primary) {
        $pdo->exec(
            'CREATE TRIGGER `fog_test_refuse_mac` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
            . "BEGIN IF NEW.`hmPrimary` = '$primary' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
        );
        $got = $import("imp-$tag-w$primary", [$mac(), $mac()], $assoc);
        $pdo->exec('DROP TRIGGER `fog_test_refuse_mac`');
        $t->check(
            "import, $case, failed write of the $which MAC: the row fails (got " . json_encode($got) . ')',
            'Import Failed' === $got[0] && 0 === strpos($got[1], 'Imported: 0. Already exist: 0. Failed: 1.')
        );
        $t->check("import, $case, failed write of the $which MAC: no host is left behind", 0 === $hostID("imp-$tag-w$primary"));
    }
}

// The import runs in the transaction of its caller, which commits after a
// failed row (a remote pull). No part of the failed host stays, and its events
// come only after the COMMIT, each once.
$hooks = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
$conn = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB');
if (PHP_VERSION_ID < 80100) {
    $hooks->setAccessible(true);
    $conn->setAccessible(true);
}

/** The events of a host delete, in the order they fired. */
class HostDeleteEvents
{
    /** @var array */
    private $_fired = [];

    /**
     * @param array $event the event
     *
     * @return void
     */
    public function add(array $event)
    {
        $this->_fired[] = $event;
    }

    /**
     * Returns the events so far, and starts again.
     *
     * @return array
     */
    public function take()
    {
        $fired = $this->_fired;
        $this->_fired = [];

        return $fired;
    }
}
$events = new HostDeleteEvents();
$hooks->getValue()->register('DESTROY_HOST', static function ($arguments) use ($events) {
    $events->add(['DESTROY_HOST', (int)$arguments['Host']->get('id'), (string)$arguments['Host']->get('name')]);
});
$hooks->getValue()->register('DELETEMASS_API', static function ($arguments) use ($events) {
    if ('host' === $arguments['classname']) {
        $events->add(['DELETEMASS_API', (int)$arguments['itemIDs'][0], isset($arguments['removeItems']['inventory'])]);
    }
});
foreach (['no site' => '', 'a site' => 'site:north'] as $case => $assoc) {
    foreach (['primary' => 1, 'extra' => 2] as $which => $nth) {
        foreach (['commit' => true, 'rollback' => false] as $end => $commit) {
            $name = 't' . substr($end, 0, 1) . $nth . ('' === $assoc ? 'n' : 's');
            $macs = [$mac(), $mac()];
            $rivalFirst($macs[$nth - 1]);
            $events->take();
            $inside = null;
            $got = [];
            $sites = (int)$pdo->query('SELECT COUNT(*) FROM `siteHostMembers`')->fetchColumn();
            try {
                $conn->getValue()->transaction(
                    static function () use ($import, $name, $macs, $assoc, $commit, &$got, &$inside, $events) {
                        $got = $import($name, $macs, $assoc);
                        $inside = count($events->take());
                        if (!$commit) {
                            throw new \RuntimeException('the caller stops');
                        }
                    }
                );
            } catch (\RuntimeException $e) {
                $t->check("outer transaction, $case, $which MAC, $end: the caller stopped", !$commit && 'the caller stops' === $e->getMessage());
            }
            EnrollMacPdo::$before = null;
            $what = "outer transaction, $case, race for the $which MAC, $end";
            $t->check("$what: the row fails (got " . json_encode($got) . ')', 0 === strpos($got[1] ?? '', 'Imported: 0. Already exist: 0. Failed: 1.'));
            $t->check("$what: no host stays", 0 === $hostID($name));
            $t->check("$what: no site membership stays", $sites === (int)$pdo->query('SELECT COUNT(*) FROM `siteHostMembers`')->fetchColumn());
            $t->check("$what: no event before the end", 0 === $inside);
            $fired = $events->take();
            $id = (int)($fired[0][1] ?? 0);
            // With a site, a failed save goes back to its savepoint, so that
            // host never was, as after a rollback.
            $undone = !$commit || ('' !== $assoc && 'primary' === $which);
            $t->check(
                "$what: the events (got " . json_encode($fired) . ')',
                !$undone
                    ? $id > 0 && [['DESTROY_HOST', $id, $name], ['DELETEMASS_API', $id, true]] === $fired
                    : [] === $fired
            );
        }
    }
}

// The site step of one row fails, in the transaction of a caller that commits:
// the item of that row goes, and the other rows are stored with their site.
foreach (
    [
        'siteHostMembers' => '(SELECT `hostName` FROM `hosts` WHERE `hostID` = NEW.`shmHostID`)',
        'siteGroupMembers' => '(SELECT `groupName` FROM `groups` WHERE `groupID` = NEW.`sgmGroupID`)',
    ] as $table => $name
) {
    $pdo->exec(
        "CREATE TRIGGER `fog_test_$table` BEFORE INSERT ON `$table` FOR EACH ROW "
        . "BEGIN IF $name LIKE '%-bad' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
    );
}
$names = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
};
$pull = static function ($tag, array $bad) use ($conn) {
    return $conn->getValue()->transaction(
        static function () use ($tag, $bad) {
            $answers = [];
            foreach (
                [
                    'group' => "name,associations\n$tag-one,site:north\n$tag-bad,site:north\n$tag-two,site:north\n",
                    'host' => "primac,name,associations\n02:45:08:02:$tag:01,$tag-one,site:north\n"
                        . implode('|', $bad) . ",$tag-bad,site:north\n02:45:08:02:$tag:02,$tag-two,site:north\n",
                ] as $class => $text
            ) {
                list(, $body) = Route::importExportPage($class, 'import')->importText($text, false);
                $answers[$class] = (string)($body['warning'] ?? ($body['error'] ?? ''));
            }

            return $answers;
        }
    );
};
$bad = [$mac(), $mac()];
$answers = $pull('10', $bad);
foreach ($answers as $class => $answer) {
    $t->check(
        "failed site step, $class: one row fails (got " . json_encode($answer) . ')',
        0 === strpos($answer, 'Imported: 2. Already exist: 0. Failed: 1.') && false !== strpos($answer, 'Row #3: The row could not be saved')
    );
}
$stored = [
    'host' => $names("SELECT `hostName` FROM `hosts` JOIN `siteHostMembers` ON `shmHostID` = `hostID` WHERE `hostName` LIKE '10-%' ORDER BY `hostID`"),
    'group' => $names("SELECT `groupName` FROM `groups` JOIN `siteGroupMembers` ON `sgmGroupID` = `groupID` WHERE `groupName` LIKE '10-%' ORDER BY `groupID`"),
];
$t->check('failed site step: the other rows are stored with their site (got ' . json_encode($stored) . ')', ['host' => ['10-one', '10-two'], 'group' => ['10-one', '10-two']] === $stored);
$t->check('failed site step: the host is gone', 0 === $hostID('10-bad'));
$t->check('failed site step: the group is gone', [] === $names("SELECT `groupID` FROM `groups` WHERE `groupName` = '10-bad'"));
$t->check('failed site step: no MAC is left', [] === $names("SELECT `hmMAC` FROM `hostMAC` WHERE `hmMAC` IN ('" . implode("','", $bad) . "')"));

// The savepoint is gone when the row has to be undone: the caller's COMMIT is
// refused, and nothing of the import stays.
EnrollMacPdo::$before = ['/INSERT INTO `siteGroupMembers`/', static function () use ($conn) {
    $conn->getValue()->link()->exec('RELEASE SAVEPOINT `fog_inner_1`');
}];
$answer = 'committed';
try {
    $pull('11', [$mac()]);
} catch (\PDOException $e) {
    $answer = $e->getMessage();
}
EnrollMacPdo::$before = null;
$t->check('savepoint lost, control: the first row alone does not need it (got ' . $answer . ')', 'committed' === $answer);
$seen = 0;
$second = static function () use (&$second, &$seen, $conn) {
    if (++$seen < 2) {
        EnrollMacPdo::$before = ['/INSERT INTO `siteGroupMembers`/', $second];
        return;
    }
    $conn->getValue()->link()->exec('RELEASE SAVEPOINT `fog_inner_1`');
};
EnrollMacPdo::$before = ['/INSERT INTO `siteGroupMembers`/', $second];
$answer = 'committed';
try {
    // asValue(): a read of a lost transaction throws, where it ends a request.
    Route::asValue(static function () use ($pull, $mac) {
        $pull('12', [$mac()]);
    });
} catch (\PDOException $e) {
    $answer = $e->getMessage();
}
EnrollMacPdo::$before = null;
$notSaved = 'A part of the work could not be undone, so nothing was saved. The fault log has the details.';
$t->check("savepoint lost: the caller does not commit (got $answer)", $notSaved === $answer);
$t->check(
    'savepoint lost: nothing of the import stays',
    [] === $names("SELECT `hostName` FROM `hosts` WHERE `hostName` LIKE '12-%' UNION SELECT `groupName` FROM `groups` WHERE `groupName` LIKE '12-%'")
);

// Row 3 loses a MAC, and the server refuses to delete its host. The caller's
// transaction ends, so no host without its MACs is committed. An import with
// no transaction around it goes on with the next row.
$pdo->exec(
    'CREATE TRIGGER `fog_test_refuse_delete` BEFORE DELETE ON `hosts` FOR EACH ROW '
    . "BEGIN IF OLD.`hostName` LIKE '%-stuck' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'delete refused'; END IF; END"
);
foreach (['no site' => '', 'a site' => 'site:north'] as $case => $assoc) {
    foreach (['primary' => 2, 'extra' => 3] as $which => $nth) {
        foreach (['pull', 'import'] as $how) {
            $tag = "d$nth" . ('' === $assoc ? 'n' : 's') . $how;
            $macs = [$mac(), $mac(), $mac(), $mac()];
            $text = "primac,name,associations\n{$macs[0]},$tag-one,$assoc\n{$macs[1]}|{$macs[2]},$tag-stuck,$assoc\n{$macs[3]},$tag-two,$assoc\n";
            // The first row has one MAC, so nothing checks the owners for it.
            $rivalFirst($macs[$nth - 1], 'import' === $how);
            $answer = '';
            $run = static function () use ($text, &$answer) {
                list(, $body) = Route::importExportPage('host', 'import')->importText($text, false);
                $answer = (string)($body['warning'] ?? ($body['error'] ?? ''));
            };
            $log = implode("\n", FogTestHarness::errorLogOf(static function () use ($run, $how, $conn, &$answer) {
                try {
                    // asValue(): see above.
                    Route::asValue(static function () use ($run, $how, $conn) {
                        'pull' === $how ? $conn->getValue()->transaction($run) : $run();
                    });
                } catch (\PDOException $e) {
                    $answer = 'thrown: ' . $e->getMessage();
                }
            }));
            EnrollMacPdo::$before = null;
            $what = "failed removal, $how, $case, $which MAC";
            $stored = $names("SELECT `hostName` FROM `hosts` WHERE `hostName` LIKE '$tag-%' ORDER BY `hostID`");
            if ('pull' === $how) {
                $t->check("$what: the caller's transaction ends (got " . json_encode($answer) . ')', "thrown: $notSaved" === $answer);
                $t->check("$what: nothing is stored (got " . json_encode($stored) . ')', [] === $stored);
            } else {
                $t->check(
                    "$what: the import goes on (got " . json_encode($answer) . ')',
                    0 === strpos($answer, 'Imported: ') && false === strpos($answer, 'SQLSTATE')
                );
                $t->check(
                    "$what: the other rows are stored (got " . json_encode($stored) . ')',
                    ["$tag-one", "$tag-two"] === array_values(array_diff($stored, ["$tag-stuck"]))
                );
            }
            $t->check("$what: the fault log has the cause (got " . json_encode($log) . ')', false !== strpos($log, 'delete refused'));
        }
    }
}
$pdo->exec('DROP TRIGGER `fog_test_refuse_delete`');

// A host that is not deleted keeps its rows, whoever calls hostRemoved().
$macs = [$mac()];
$import('alive', $macs, 'site:north');
$Alive = new \FOG\Items\Host($hostID('alive'));
$events->take();
$log = implode("\n", FogTestHarness::errorLogOf(static function () use ($Alive) {
    Route::hostRemoved($Alive);
}));
$t->check('hostRemoved, live host: it keeps its MAC', $macs === $macsOf($hostID('alive')));
$t->check(
    'hostRemoved, live host: it keeps its site',
    1 === count($names('SELECT `shmID` FROM `siteHostMembers` WHERE `shmHostID` = ' . $hostID('alive')))
);
$t->check('hostRemoved, live host: no event', [] === $events->take());
$t->check('hostRemoved, live host: a fault is logged (got ' . json_encode($log) . ')', false !== strpos($log, 'is not deleted, so its rows stay'));

// A removal outside a transaction, on a server without the foreign keys: each
// row of the host goes, and so do its events, once and after the delete.
foreach (['hostMAC' => 'hmHostID', 'inventory' => 'iHostID'] as $table => $column) {
    $pdo->exec("ALTER TABLE `$table` DROP FOREIGN KEY `fk_{$table}_$column`");
}
$Half = (new \FOG\Items\Host())
    ->set('name', 'half')
    ->addPriMAC($mac())
    ->addGroup([7])
    ->keepMacOwners()
    ->plainInsert();
$Half->save();
$id = (int)$Half->get('id');
$pdo->exec("INSERT INTO `inventory` (`iHostID`) VALUES ($id)");
$Half->noteOwnRow('inventory', $pdo->lastInsertId());
$pdo->exec("INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES ($id, 5)");
$pdo->exec("INSERT INTO `moduleStatusByHost` (`msHostID`, `msModuleID`) VALUES ($id, 5)");
$pdo->exec("INSERT INTO `siteHostMembers` (`shmHostID`, `shmSiteID`) VALUES ($id, 10)");
$tables = [
    'hosts' => 'hostID',
    'hostMAC' => 'hmHostID',
    'groupMembers' => 'gmHostID',
    'inventory' => 'iHostID',
    'snapinAssoc' => 'saHostID',
    'moduleStatusByHost' => 'msHostID',
    'siteHostMembers' => 'shmHostID',
];
$left = static function () use ($pdo, $tables, $id) {
    $found = [];
    foreach ($tables as $table => $column) {
        if ((int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = $id")->fetchColumn() > 0) {
            $found[] = $table;
        }
    }

    return $found;
};
$t->check('no foreign keys: the host has its rows first (got ' . implode(',', $left()) . ')', array_keys($tables) === $left());
$events->take();
// The owner of a webhook endpoint who sees the hosts of this site only.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (50, 'north-owner', '')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumUserID`, `sumSiteID`) VALUES (50, 10)');
$pdo->exec("INSERT INTO `webhookEndpoints` (`wepOwnerID`, `wepURL`, `wepEvents`, `wepSecretEnc`) VALUES (50, 'https://127.0.0.1/', '[]', '')");
$gone = $Half->removeHalfMade();
$fired = $events->take();
$t->check('no foreign keys: the host is removed', $gone && 0 === (int)$Half->get('id'));
$t->check('no foreign keys: no row stays (got ' . implode(',', $left()) . ')', [] === $left());
$t->check(
    'removal: DESTROY_HOST and DELETEMASS_API, once (got ' . json_encode($fired) . ')',
    [['DESTROY_HOST', $id, 'half'], ['DELETEMASS_API', $id, true]] === $fired
);
$binned = static function ($id) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `deletedObjects` WHERE `doType` = 'host' AND `doObjectID` = $id")->fetchColumn();
};
/** The webhook events of a host, each with its audience, in their order. */
$hooked = static function ($id) use ($pdo) {
    return $pdo->query("SELECT `wevWireName`, `wevAudience` FROM `webhookEvents` WHERE `wevPayload` LIKE '%\"hostID\":$id}%' ORDER BY `wevID`")
        ->fetchAll(\PDO::FETCH_NUM);
};
$t->check('removal: Recently Deleted has no entry', 0 === $binned($id));
$t->check(
    'removal: one host.created and one host.deleted webhook, for the owner who could see it (got ' . json_encode($hooked($id)) . ')',
    [['host.created', null], ['host.deleted', '[50]']] === $hooked($id)
);

// An admin deletes the new host before FOG removes it. That delete made the
// entry and sent the events, so the removal adds nothing. A MAC that this
// request stored after the delete goes.
$Half = (new \FOG\Items\Host())
    ->set('name', 'half-2')
    ->addPriMAC($mac())
    ->keepMacOwners()
    ->plainInsert();
$Half->save();
$id = (int)$Half->get('id');
$events->take();
Route::asValue(static function () use ($id) {
    Route::deletemass('host', ['id' => $id]);
});
$t->check('an admin deletes it first, control: Recently Deleted has it', 1 === $binned($id));
$t->check('an admin deletes it first, control: the events (got ' . json_encode($seen = $events->take()) . ')', 2 === count($seen));
$late = $mac();
$Half->addMAC([$late]);
$t->check('an admin deletes it first, control: a late MAC is stored', [$late] === $macsOf($id));
$gone = $Half->removeHalfMade();
$t->check('an admin deletes it first: the host is gone', $gone && 0 === (int)$Half->get('id') && !$Half->isKeptHalfMade());
$t->check('an admin deletes it first: the late MAC goes', [] === $macsOf($id));
$t->check('an admin deletes it first: no second event', [] === $events->take());
$t->check('an admin deletes it first: one host.deleted webhook', ['host.created', 'host.deleted'] === array_column($hooked($id), 0));
$t->check('an admin deletes it first: its entry stays, alone', 1 === $binned($id));

// A temporary maintenance host reserved one of the MACs (#3146), a regular
// host has another one, and one is free.
$pdo->exec("INSERT INTO `hosts` (`hostName`, `hostMaintenanceOnly`) VALUES ('fw-reserved', 1)");
$held = (int)$pdo->lastInsertId();
list($free, $reserved, $taken) = [$mac(), $mac(), $mac()];
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($held, '$reserved', 1), ($rival, '$taken', 0)");
$New = (new \FOG\Items\Host())->set('name', 'mixed')->addPriMAC($mac())->keepMacOwners()->plainInsert();
$New->save();
$added = $New->addUnreservedMacs([$free, $reserved, $taken]);
$t->check('reserved, taken and free: only the free one is added (got ' . json_encode($added) . ')', [$free] === $added);
$t->check('reserved, taken and free: only the taken one counts as kept', [$taken] === $New->keptMacs());
$t->check('reserved, taken and free: the others keep theirs', [$reserved] === $macsOf($held) && in_array($taken, $macsOf($rival), true));
$t->check('reserved only: an import leaves it out', true === $New->addUnreservedMacsOrRefuse([$mac(), $reserved]));
$t->check('free only: an import leaves nothing out', false === $New->addUnreservedMacsOrRefuse([$mac(), $free]));
$field = '';
try {
    $New->addUnreservedMacsOrRefuse([$reserved, $taken]);
} catch (\FOG\Exception\DuplicateKey $e) {
    $field = implode(',', $e->fields());
}
$t->check('reserved and taken: an import refuses the taken one (got ' . $field . ')', 'macs' === $field);

// The import loses a MAC to another host, and a request that found the new
// host by its name uses it: the host stays, and the result counts it.
foreach (['primary' => 1, 'extra' => 2] as $which => $nth) {
    $macs = [$mac(), $mac()];
    $other = $mac();
    $rivalStores($macs[$nth - 1], $nth, static function () use ($pdo, $hostID, $which, $other) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$hostID("used-$which")}, '$other', 1)");
    });
    $got = $import("used-$which", $macs, '');
    EnrollMacPdo::$before = null;
    $t->check(
        "import, $which MAC taken, host in use: counted as imported, with the reason (got " . json_encode($got) . ')',
        false !== strpos($got[1], 'Imported: 1.') && false !== strpos($got[1], 'Failed: 0.')
            && false !== strpos($got[1], 'is already in use')
            && false !== strpos($got[1], 'The new host stays, because FOG could not remove it safely.')
    );
    $t->check("import, $which MAC taken, host in use: it stays", in_array($other, $macsOf($hostID("used-$which")), true));
}

$t->finish();
