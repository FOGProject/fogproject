<?php
/**
 * A registration profile manages its own iPXE menu entry (#2201).
 *
 * The profile owns the one pxeMenu row whose id its rpMenuID holds, and no
 * other. What this pins:
 *
 *  - create makes exactly one row, with the profile's name, description and
 *    params, visible to "Not Registered Hosts", placed after fog.reg;
 *  - a rename or a slug change updates that row and never its order, its
 *    default or a visibility an administrator set by hand;
 *  - disable hides the row (7), enable shows it to unregistered hosts (0);
 *  - clearing the box, and deleting the profile, delete the owned row only. A
 *    hand-made row with the same params survives;
 *  - a name held by a row the profile does not own refuses the save;
 *  - a PUT cannot point a profile at another row (rpMenuID is server-owned);
 *  - the PXE edit page refuses a name or params change on a managed row, and
 *    refuses to delete it;
 *  - a profile that has no row yet gets one on its next save;
 *  - the REST delete cascade removes the owned row.
 *
 * DB-free: the harness's fake connection models the two tables.
 *
 * Usage: php tests/regprofile-managed-menu.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-managed-menu');
$db = FogTestHarness::fakeDb();
// The menu list prints a label for pxeRegOnly, so a fake row holds a real one.
$db->pdo->rowFactory = function ($columns, $n) {
    $row = FogFakePdo::defaultRow($columns, $n);
    if (isset($row['pxeRegOnly'])) {
        $row['pxeRegOnly'] = 0;
    }
    return $row;
};

$t = new FogChecks();
// A warning means the page read a column its row does not have (#3293).
$warnings = [];
set_error_handler(static function ($level, $message, $file, $line) use (&$warnings) {
    $warnings[] = $message . ' in ' . basename($file) . ':' . $line;
    // Report it normally too.
    return false;
}, E_WARNING);

// The two tables. An object, so static analysis does not freeze the values.
$world = new class {
    /** @var array pxeID => row */
    public $menu = [];
    /** @var array rpID => row */
    public $profiles = [];
    /** @var int the next pxeID */
    public $nextMenuID = 20;
    /** @var int the next rpID */
    public $nextProfileID = 1;
    /** @var string[] every write to pxeMenu, as "INSERT|UPDATE|DELETE id" */
    public $menuWrites = [];
    /** @var array the columns each pxeMenu UPDATE set, in order */
    public $menuUpdates = [];
    /** @var bool whether a deleted entry nulls the profile's rpMenuID (the FK) */
    public $fk = true;
};

// The world as it is now. A check reads through this, not through $world: the
// test body assigns to $world's properties, and static analysis would take
// each assignment as the value every later check sees.
$now = function () use ($world) {
    return $world;
};

$menuRow = function ($id, $name, $params, $regOnly, $order) {
    return [
        'pxeID' => $id, 'pxeName' => $name, 'pxeDesc' => '',
        'pxeParams' => $params, 'pxeRegOnly' => $regOnly, 'pxeArgs' => null,
        'pxeDefault' => 0, 'pxeHotKeyEnable' => 0, 'pxeKeySequence' => '',
        'pxeOrder' => $order, 'pxeParentID' => null, 'pxeSubmenu' => 0,
        'pxeWinpeID' => null
    ];
};

/** Resets both tables to a menu with fog.reg and one hand-made entry. */
$reset = function () use ($world, $menuRow) {
    $world->menu = [
        5 => $menuRow(5, 'fog.reg', 'mode=autoreg', 0, 5),
        8 => $menuRow(8, 'my entry', 'mode=autoreg regprofile=lab-a', 0, 8),
    ];
    $world->profiles = [];
    $world->nextMenuID = 20;
    $world->nextProfileID = 1;
    $world->menuWrites = [];
    $world->menuUpdates = [];
};

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    $db->affected = 1;
    // A profile slug is always free in these tests.
    if (false !== strpos($sql, 'COUNT(`regProfiles`.`rpSlug`)')) {
        return [];
    }
    if (false !== strpos($sql, 'COUNT(`pxeMenu`.`pxeName`)')) {
        $n = 0;
        foreach ($world->menu as $row) {
            if ($row['pxeName'] === $params['name']
                && (int) $row['pxeID'] !== (int) $params['id']
            ) {
                $n++;
            }
        }
        return $n ? [['total' => $n]] : [];
    }
    if (false !== strpos($sql, 'SELECT `rpName`,`rpEnabled`,`rpMenuID`')) {
        $p = $world->profiles[(int) $params[':id']] ?? null;
        return $p ? [[
            'rpName' => $p['rpName'],
            'rpEnabled' => $p['rpEnabled'],
            'rpMenuID' => $p['rpMenuID']
        ]] : [];
    }
    // Route::deletemass() resolves the ids first (#3158): getIds().
    if (0 === strpos($sql, 'SELECT `rpID` FROM `regProfiles` WHERE `rpID` IN')) {
        $rows = [];
        foreach ($world->profiles as $p) {
            if (in_array((int) $p['rpID'], array_map('intval', $params), true)) {
                $rows[] = ['rpID' => $p['rpID']];
            }
        }
        return $rows;
    }
    // The REST cascade: Route::getIds('regprofile', ..., 'menuID').
    if (0 === strpos($sql, 'SELECT `rpMenuID` FROM `regProfiles` WHERE `rpID` IN')) {
        $rows = [];
        foreach ($world->profiles as $p) {
            if (in_array((int) $p['rpID'], array_map('intval', $params), true)) {
                $rows[] = ['rpMenuID' => $p['rpMenuID']];
            }
        }
        return $rows;
    }
    if (false !== strpos($sql, 'SELECT `rpMenuID`,`rpName` FROM `regProfiles`')) {
        $rows = [];
        foreach ($world->profiles as $p) {
            if (in_array((int) $p['rpMenuID'], array_map('intval', $params), true)) {
                $rows[] = ['rpMenuID' => $p['rpMenuID'], 'rpName' => $p['rpName']];
            }
        }
        return $rows;
    }
    // A profile delete goes to Recently Deleted (#3158, unit 3), which locks
    // the whole rows it copies: SELECT * ... FOR UPDATE, by the ids.
    if (preg_match('/^\s*SELECT \* FROM `regProfiles`.*FOR UPDATE/s', $sql)) {
        $rows = [];
        foreach ($world->profiles as $p) {
            if (in_array((int) $p['rpID'], array_map('intval', $params), true)) {
                $rows[] = $p;
            }
        }
        return $rows;
    }
    if (false !== strpos($sql, 'SELECT `regProfiles`.* FROM')) {
        $p = $world->profiles[(int) $params[':id']] ?? null;
        // load() reads ONE row, not a list.
        return $p ?: [];
    }
    if (false !== strpos($sql, 'SELECT `pxeMenu`.* FROM')) {
        $r = $world->menu[(int) $params[':id']] ?? null;
        return $r ?: [];
    }
    if (false !== strpos($sql, 'SELECT `pxeOrder`,`pxeParentID` FROM `pxeMenu`')) {
        $found = [];
        foreach ($world->menu as $row) {
            if ($row['pxeName'] === $params[':name']) {
                $found[] = [
                    'pxeOrder' => $row['pxeOrder'],
                    'pxeParentID' => $row['pxeParentID'] ?? null
                ];
            }
        }
        return $found;
    }
    if (0 === strpos($sql, 'INSERT INTO `regProfiles`')) {
        $id = (int) ($params[':rpID_insert'] ?? 0);
        if ($id < 1) {
            $id = $world->nextProfileID++;
            $world->profiles[$id] = [
                'rpID' => $id, 'rpName' => '', 'rpSlug' => '', 'rpDesc' => '',
                'rpMask' => '', 'rpNextNumber' => 0, 'rpImageID' => null,
                'rpProductKey' => 0, 'rpDeploy' => 0, 'rpShutdown' => 0, 'rpEnabled' => 1,
                'rpManageMenu' => 1, 'rpMenuID' => null,
                'rpCreatedTime' => '2026-01-01 00:00:00', 'rpCreatedBy' => 'x'
            ];
        }
        $db->nextInsertId = $id;
        foreach ($params as $key => $value) {
            $col = preg_replace('/^:|_insert$/', '', $key);
            if ('rpID' !== $col && array_key_exists($col, $world->profiles[$id])) {
                $world->profiles[$id][$col] = $value;
            }
        }
        return [];
    }
    // save() of a stored profile: UPDATE ... SET <changed columns> WHERE <id>.
    if (0 === strpos($sql, 'UPDATE `regProfiles` SET')
        && false !== strpos($sql, ':fog_pk_id')
    ) {
        $id = (int) $params[':fog_pk_id'];
        foreach ($params as $key => $value) {
            if (1 === preg_match('/^:(\w+)_set$/', $key, $m)
                && array_key_exists($m[1], $world->profiles[$id])
            ) {
                $world->profiles[$id][$m[1]] = $value;
            }
        }
        return [];
    }
    if (false !== strpos($sql, 'UPDATE `regProfiles` SET `rpMenuID`=:menu')) {
        $world->profiles[(int) $params[':id']]['rpMenuID'] = $params[':menu'];
        return [];
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenu`')) {
        $id = $world->nextMenuID++;
        $db->nextInsertId = $id;
        $row = ['pxeID' => $id, 'pxeDesc' => '', 'pxeParams' => '',
            'pxeRegOnly' => 0, 'pxeArgs' => null, 'pxeDefault' => 0,
            'pxeHotKeyEnable' => 0, 'pxeKeySequence' => '', 'pxeOrder' => null,
            'pxeSubmenu' => 0, 'pxeWinpeID' => null];
        foreach ($params as $key => $value) {
            $col = preg_replace('/^:|_insert$/', '', $key);
            if ('pxeID' !== $col) {
                $row[$col] = $value;
            }
        }
        $world->menu[$id] = $row;
        $world->menuWrites[] = 'INSERT ' . $id;
        return [];
    }
    if (0 === strpos($sql, 'UPDATE `pxeMenu` SET')) {
        $id = (int) $params['id'];
        $map = ['name' => 'pxeName', 'description' => 'pxeDesc',
            'params' => 'pxeParams', 'args' => 'pxeArgs',
            'regMenu' => 'pxeRegOnly',
            'order' => 'pxeOrder'];
        $cols = [];
        foreach ($params as $key => $value) {
            if (0 === strpos($key, 'update_')) {
                $field = substr($key, 7);
                $world->menu[$id][$map[$field] ?? $field] = $value;
                $cols[] = $field;
            }
        }
        $world->menuUpdates[] = $cols;
        $world->menuWrites[] = 'UPDATE ' . $id;
        return [];
    }
    // A DELETE binds :pxeID or :rpID from destroy(), or an IN list from
    // Route::deletemass(), which a profile's destroy() reaches (#3158).
    if (0 === strpos($sql, 'DELETE FROM `pxeMenu`')) {
        foreach (array_map('intval', array_values($params)) as $id) {
            unset($world->menu[$id]);
            // The foreign key: a deleted entry leaves the profile.
            foreach ($world->profiles as &$p) {
                if ($world->fk && (int) $p['rpMenuID'] === $id) {
                    $p['rpMenuID'] = null;
                }
            }
            unset($p);
            $world->menuWrites[] = 'DELETE ' . $id;
        }
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM `regProfiles`')) {
        foreach (array_map('intval', array_values($params)) as $id) {
            unset($world->profiles[$id]);
        }
        return [];
    }
    if (false !== strpos($sql, 'COUNT(')) {
        return [];
    }
    return null;
};

/**
 * Builds a profile object and sets the fields.
 *
 * @param array $fields friendly key => value
 *
 * @return FOG\Items\RegProfile
 */
$profile = function (array $fields) {
    $p = new FOG\Items\RegProfile();
    foreach ($fields as $key => $value) {
        $p->set($key, $value);
    }
    return $p;
};
/** A stored profile, loaded the way the edit page loads it. */
$loaded = function ($id) {
    return new FOG\Items\RegProfile($id);
};
$base = ['name' => 'Lab A', 'slug' => 'lab-a', 'mask' => 'LAB-A-***'];

// --- create ----------------------------------------------------------------
$reset();
$p = $profile($base);
$p->save();
$id = (int) $p->get('id');
$owned = (int) $world->profiles[$id]['rpMenuID'];
$t->check('create makes exactly one menu row', ['INSERT 20'] === $now()->menuWrites);
$t->check('the profile stores the id of that row', 20 === $owned);
$row = $world->menu[20] ?? [];
$t->check('the row is named fog.reg.<slug>', 'fog.reg.lab-a' === ($row['pxeName'] ?? ''));
$t->check('the row description names the profile', 'Register: Lab A' === ($row['pxeDesc'] ?? ''));
$t->check(
    'the row args are mode=autoreg regprofile=<slug>',
    'mode=autoreg regprofile=lab-a' === ($row['pxeArgs'] ?? '')
);
// pxeParams is emitted as iPXE script lines; a kernel argument there is run
// as a command and the entry does not boot.
$t->check('the row params are empty, so the menu boots the kernel with args', '' === ($row['pxeParams'] ?? 'unset'));
$t->check(
    'an enabled profile shows to Not Registered Hosts (0)',
    0 === (int) ($row['pxeRegOnly'] ?? -1)
);
$t->check(
    'the row sits directly after fog.reg (its order + 1)',
    6 === (int) ($row['pxeOrder'] ?? -1)
);
$t->check('the visibility values are the menu select\'s own',
    'Not Registered Hosts' === FOG\Managers\PXEMenuOptionsManager::regText(
        FOG\Items\RegProfile::MENU_NOT_REGISTERED
    )
    && 'Do not list on menu' === FOG\Managers\PXEMenuOptionsManager::regText(
        FOG\Items\RegProfile::MENU_HIDDEN
    )
);
$t->check('the hand-made row is untouched by a create', 'my entry' === $world->menu[8]['pxeName']);

$t->check(
    'with fog.reg on the top menu, the new row has no parent',
    null === ($row['pxeParentID'] ?? null)
);

// --- a description edited by hand survives, until the profile is renamed ---
$world->menu[20]['pxeDesc'] = 'my words';
// An entry written before the fix holds the arguments in pxeParams.
$world->menu[20]['pxeParams'] = 'mode=autoreg regprofile=lab-a';
$world->menuUpdates = [];
$p = $loaded($id);
$p->set('mask', 'LAB-A-****')->save();
$t->check('a save that changes no name keeps a hand-edited description', 'my words' === $now()->menu[20]['pxeDesc']);
$t->check(
    'that save writes the name, args and params, not the description',
    [['name', 'args', 'params']] === $now()->menuUpdates
);
$t->check('a save empties params an older entry held', '' === $now()->menu[20]['pxeParams']);
$p = $loaded($id);
$p->set('slug', 'lab-s')->save();
$t->check('a slug change keeps a hand-edited description', 'my words' === $now()->menu[20]['pxeDesc']);
$t->check(
    'a slug change still updates the name and args',
    'fog.reg.lab-s' === $now()->menu[20]['pxeName']
    && 'mode=autoreg regprofile=lab-s' === $now()->menu[20]['pxeArgs']
);

// --- a rename or slug change updates that row and never its order ----------
// An administrator reorders the entry and sets its visibility by hand.
$world->menu[20]['pxeOrder'] = 99;
$world->menu[20]['pxeRegOnly'] = 2;
$world->menuWrites = [];
$world->menuUpdates = [];
$p = $loaded($id);
$p->set('name', 'Lab B')->set('slug', 'lab-b');
$p->save();
$row = $world->menu[20];
$t->check('a rename updates the same row, not a new one', ['UPDATE 20'] === $now()->menuWrites);
$t->check('the row takes the new name', 'fog.reg.lab-b' === $row['pxeName']);
$t->check('a profile rename replaces a hand-edited description', 'Register: Lab B' === $row['pxeDesc']);
$t->check('the row takes the new args', 'mode=autoreg regprofile=lab-b' === $row['pxeArgs']);
$t->check('a rename leaves the order alone', 99 === (int) $row['pxeOrder']);
$t->check(
    'the UPDATE names only name, args, params and description',
    [['name', 'args', 'params', 'description']] === $now()->menuUpdates
);
$t->check('a rename leaves a hand-set visibility alone', 2 === (int) $row['pxeRegOnly']);

// --- disable and enable ----------------------------------------------------
$p = $loaded($id);
$p->set('enabled', 0)->save();
$t->check('disable sets the hidden visibility (7)', 7 === (int) $now()->menu[20]['pxeRegOnly']);
$t->check('disable leaves the order alone', 99 === (int) $world->menu[20]['pxeOrder']);
$p = $loaded($id);
$p->set('enabled', 1)->save();
$t->check('enable sets the not-registered visibility (0)', 0 === (int) $now()->menu[20]['pxeRegOnly']);
$world->menu[20]['pxeRegOnly'] = 4;
$p = $loaded($id);
$p->set('description', 'edited')->save();
$t->check('a save that leaves enabled alone keeps the visibility', 4 === (int) $now()->menu[20]['pxeRegOnly']);

// --- a PUT cannot point the profile at another row -------------------------
$p = $loaded($id);
$p->set('menuID', 8)->save();
$t->check('a PUT of menuID is ignored', 20 === (int) $world->profiles[$id]['rpMenuID']);

// --- uncheck the box -------------------------------------------------------
$world->menuWrites = [];
$p = $loaded($id);
$p->set('manageMenu', 0)->save();
$t->check('unchecking deletes the owned row', !isset($world->menu[20]));
$t->check('unchecking deletes that row only', ['DELETE 20'] === $now()->menuWrites);
$t->check('unchecking clears menuID', null === $world->profiles[$id]['rpMenuID']);
$t->check(
    'a hand-made row with the same params survives',
    isset($world->menu[8]) && 'mode=autoreg regprofile=lab-a' === $world->menu[8]['pxeParams']
);
$world->menuWrites = [];
$p = $loaded($id);
$p->set('description', 'again')->save();
$t->check('an unchecked profile makes no row', [] === $now()->menuWrites);
$p = $loaded($id);
$p->set('manageMenu', 1)->save();
$t->check('checking the box again makes a row', 1 === count($now()->menuWrites) && 0 === strpos($now()->menuWrites[0], 'INSERT'));

// The foreign key nulls rpMenuID too, so the clear is checked with the key off:
// the save itself has to clear it, as it does when the entry is already gone.
$world->fk = false;
$p = $loaded($id);
$p->set('manageMenu', 0)->save();
$t->check('unchecking clears menuID without the foreign key', null === $world->profiles[$id]['rpMenuID']);
$p = $loaded($id);
$p->set('manageMenu', 1)->save();
$world->fk = true;

// --- delete the profile ----------------------------------------------------
$owned = (int) $world->profiles[$id]['rpMenuID'];
$world->menuWrites = [];
$loaded($id)->destroy();
$t->check('deleting the profile deletes the owned row', !isset($world->menu[$owned]));
$t->check('deleting the profile deletes that row only', ['DELETE ' . $owned] === $now()->menuWrites);
$t->check('the hand-made row survives a profile delete', isset($world->menu[8]));

// A profile that owns nothing deletes nothing.
$reset();
$p = $profile($base + ['manageMenu' => 0]);
$p->save();
$id2 = (int) $p->get('id');
$world->menuWrites = [];
$loaded($id2)->destroy();
$t->check('deleting an unmanaged profile deletes no menu row', [] === $now()->menuWrites);

// A PUT-set menuID never reaches the delete.
$reset();
$p = $profile($base + ['manageMenu' => 0]);
$p->save();
$id3 = (int) $p->get('id');
$world->profiles[$id3]['rpMenuID'] = null;
$doomed = $loaded($id3);
$doomed->set('menuID', 8);
$doomed->destroy();
$t->check('a menuID set in memory never deletes a row', isset($world->menu[8]));

// --- a name collision with a row the profile does not own ------------------
$reset();
$world->menu[9] = $menuRow(9, 'fog.reg.lab-a', 'echo mine', 0, 9);
$before = count($world->profiles);
$refused = null;
try {
    $profile($base)->save();
} catch (\InvalidArgumentException $e) {
    $refused = $e->getMessage();
}
$t->check('a name another row holds refuses the save', null !== $refused);
$t->check('the refusal names the entry', null !== $refused && false !== strpos($refused, 'fog.reg.lab-a'));
$t->check('a refused save writes no profile', count($world->profiles) === $before);
$t->check(
    'a refused save leaves that row as it was',
    'echo mine' === $world->menu[9]['pxeParams'] && [] === $now()->menuWrites
);

$reset();
$p = $profile($base);
$p->save();
$id4 = (int) $p->get('id');
$world->menu[9] = $menuRow(9, 'fog.reg.lab-c', 'echo mine', 0, 9);
$refused = null;
try {
    $loaded($id4)->set('slug', 'lab-c')->save();
} catch (\InvalidArgumentException $e) {
    $refused = $e->getMessage();
}
$t->check('a slug change into a name another row holds is refused', null !== $refused);
$t->check('that refusal leaves the owned row named as it was', 'fog.reg.lab-a' === $world->menu[20]['pxeName']);
$t->check('that refusal leaves the stored slug alone', 'lab-a' === $world->profiles[$id4]['rpSlug']);
$t->check(
    'a profile may keep the name of the row it owns',
    null === (function () use ($loaded, $id4) {
        try {
            $loaded($id4)->set('description', 'same slug')->save();
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        return null;
    })()
);

// --- an existing profile with no row gets one on its next save ------------
$reset();
$world->profiles[3] = [
    'rpID' => 3, 'rpName' => 'Old', 'rpSlug' => 'old', 'rpDesc' => '',
    'rpMask' => 'OLD-***', 'rpNextNumber' => 4, 'rpImageID' => null,
    'rpProductKey' => 0, 'rpDeploy' => 0, 'rpShutdown' => 0, 'rpEnabled' => 0,
    'rpManageMenu' => 1, 'rpMenuID' => null,
    'rpCreatedTime' => '2026-01-01 00:00:00', 'rpCreatedBy' => 'x'
];
$loaded(3)->set('description', 'touched')->save();
$t->check('an existing profile gets a row on its next save', isset($world->menu[20]));
$t->check('that row is named for the profile', 'fog.reg.old' === ($world->menu[20]['pxeName'] ?? ''));
$t->check('a disabled profile\'s new row is hidden (7)', 7 === (int) ($world->menu[20]['pxeRegOnly'] ?? -1));
$t->check('the profile stores that row id', 20 === (int) $now()->profiles[3]['rpMenuID']);

// --- the PXE edit page -----------------------------------------------------
$reset();
$p = $profile($base);
$p->save();
$ownedID = (int) $world->profiles[(int) $p->get('id')]['rpMenuID'];
$ownedItem = new FOG\Items\PXEMenuOptions($ownedID);
$handItem = new FOG\Items\PXEMenuOptions(8);
$edit = function ($item, $name, $params, $options) {
    try {
        FogTestHarness::callStatic('IpxeManagement', '_refuseManagedEdit', [$item, $name, $params, $options]);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return null;
};
$args = 'mode=autoreg regprofile=lab-a';
$t->check('the edit page refuses a name change on a managed row', null !== $edit($ownedItem, 'other', '', $args));
$t->check('the edit page refuses a params change on a managed row', null !== $edit($ownedItem, 'fog.reg.lab-a', 'echo hi', $args));
$t->check('the edit page refuses a boot options change on a managed row', null !== $edit($ownedItem, 'fog.reg.lab-a', '', 'mode=autoreg regprofile=other'));
$msg = (string) $edit($ownedItem, 'other', '', $args);
$t->check('the refusal says which profile manages it', false !== strpos($msg, 'Managed by registration profile Lab A'));
$t->check(
    'the edit page takes the stored name, params and boot options unchanged',
    null === $edit($ownedItem, 'fog.reg.lab-a', '', $args)
);
$t->check('a hand-made row may change its name, params and boot options', null === $edit($handItem, 'other', 'echo hi', 'debug'));

$del = function (array $ids) {
    try {
        FogTestHarness::callStatic('IpxeManagement', '_refuseManagedDelete', [$ids]);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return null;
};
$t->check('the menu page refuses to delete a managed row', null !== $del([$ownedID]));
$t->check('a selection that holds a managed row is refused whole', null !== $del([8, $ownedID]));
$t->check('a hand-made row may be deleted', null === $del([8]));
$t->check('an empty selection is not refused', null === $del([]));

// --- the rendered edit form ------------------------------------------------
// A profile name is user data, so the note must carry it escaped.
$reset();
$p = $profile(['name' => 'Lab <b>"A"</b>'] + $base);
$p->save();
$formID = (int) $world->profiles[(int) $p->get('id')]['rpMenuID'];
$render = function ($menuID) {
    $page = (new \ReflectionClass('FOG\Pages\IpxeManagement'))
        ->newInstanceWithoutConstructor();
    $objProp = new \ReflectionProperty('FOG\Pages\IpxeManagement', 'obj');
    $objProp->setAccessible(true);
    $objProp->setValue($page, new FOG\Items\PXEMenuOptions($menuID));
    ob_start();
    try {
        $page->ipxeGeneral();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};
/** The opening tag of the input or textarea with this name. */
$tagOf = function ($html, $name) {
    preg_match('/<(?:input|textarea)\b[^>]*\bname="' . $name . '"[^>]*>/', $html, $m);
    return $m[0] ?? '';
};
$html = $render($formID);
$t->check('the managed form rendered', false !== strpos($html, 'name="ipxe"'));
$t->check('the name input is readonly', false !== strpos($tagOf($html, 'ipxe'), 'readonly'));
$t->check('the params input is readonly', false !== strpos($tagOf($html, 'params'), 'readonly'));
$t->check(
    'the description input stays editable',
    '' !== $tagOf($html, 'description') && false === strpos($tagOf($html, 'description'), 'readonly')
);
$t->check(
    'the note names the profile, escaped',
    false !== strpos($html, 'Managed by registration profile Lab &lt;b&gt;&quot;A&quot;&lt;/b&gt;')
);
$t->check('the profile name is never output raw', false === strpos($html, '<b>"A"</b>'));
$html = $render(8);
$t->check('a hand-made row renders the name input editable', '' !== $tagOf($html, 'ipxe') && false === strpos($tagOf($html, 'ipxe'), 'readonly'));
$t->check('a hand-made row renders the params input editable', '' !== $tagOf($html, 'params') && false === strpos($tagOf($html, 'params'), 'readonly'));
$t->check('a hand-made row has no managed note', false === strpos($html, 'Managed by registration profile'));

// --- deletemulti checks the caller before it says which profile owns a row -
// Not driven: the failing check ends the request with exit(), and under the
// CLI filter_input() reads no POST, so a run could not tell the orders apart.
// The order is pinned in the source instead.
$method = new \ReflectionMethod('FOG\Pages\IpxeManagement', 'deletemulti');
$lines = array_slice(
    (array) file($method->getFileName()),
    $method->getStartLine() - 1,
    $method->getEndLine() - $method->getStartLine() + 1
);
$body = implode('', $lines);
// Match real call lines only, so a commented-out copy does not count.
$authAt = preg_match('/^\s*self::checkAuthAndCSRF\(\);/m', $body, $m, PREG_OFFSET_CAPTURE)
    ? $m[0][1] : false;
$refuseAt = preg_match('/^\s*[^\/\s*#].*_refuseManagedDelete\(/m', $body, $m, PREG_OFFSET_CAPTURE)
    ? $m[0][1] : false;
$t->check(
    'deletemulti runs checkAuthAndCSRF() before the managed-row refusal',
    false !== $authAt && false !== $refuseAt && $authAt < $refuseAt
);

// --- the REST delete cascade -----------------------------------------------
$reset();
$world->profiles[3] = [
    'rpID' => 3, 'rpName' => 'Old', 'rpSlug' => 'old', 'rpDesc' => '',
    'rpMask' => 'OLD-***', 'rpNextNumber' => 4, 'rpImageID' => null,
    'rpProductKey' => 0, 'rpDeploy' => 0, 'rpShutdown' => 0, 'rpEnabled' => 1,
    'rpManageMenu' => 1, 'rpMenuID' => 20,
    'rpCreatedTime' => '2026-01-01 00:00:00', 'rpCreatedBy' => 'x'
];
$cascade = FogTestHarness::callStatic('RouteEntityDelete', '_cascadeMapFor', ['regprofile', [3]]);
$t->check(
    'the REST delete cascade removes the owned menu row by id',
    ['pxemenuoptions' => ['id' => [20]]] === $cascade
);
$world->profiles[3]['rpMenuID'] = null;
$cascade = FogTestHarness::callStatic('RouteEntityDelete', '_cascadeMapFor', ['regprofile', [3]]);
$t->check('the cascade names no table when no profile owns a row', [] === $cascade);

// --- a new entry goes in beside Quick Registration (#3052) -----------------
// fog.reg sits in submenu 50, at order 30: the new entry joins that submenu,
// at order 31.
$reset();
$world->menu[50] = $menuRow(50, 'fog.menu.registration', '', 2, 1);
$world->menu[50]['pxeSubmenu'] = 1;
$world->menu[5]['pxeOrder'] = 30;
$world->menu[5]['pxeParentID'] = 50;
$profile($base)->save();
$row = $world->menu[20] ?? [];
$t->check(
    'with fog.reg in a submenu, the new row joins that submenu',
    50 === (int) ($row['pxeParentID'] ?? 0)
);
$t->check(
    'and it sits directly after fog.reg in that submenu (order 31)',
    31 === (int) ($row['pxeOrder'] ?? -1)
);
// Two fog.reg rows: there is no one place to follow, so the entry stays on top.
$reset();
$world->menu[50] = $menuRow(50, 'fog.menu.registration', '', 2, 1);
$world->menu[50]['pxeSubmenu'] = 1;
$world->menu[5]['pxeParentID'] = 50;
$world->menu[6] = $menuRow(6, 'fog.reg', 'mode=autoreg', 0, 6);
$profile($base)->save();
$t->check(
    'with two fog.reg rows, the new row has no parent',
    null === ($world->menu[20]['pxeParentID'] ?? null)
);

$t->check(
    'no page or save raised a warning: ' . implode('; ', array_unique($warnings)),
    [] === $warnings
);

$t->finish();
