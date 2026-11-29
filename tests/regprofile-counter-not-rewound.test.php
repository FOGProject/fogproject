<?php
/**
 * Saving a registration profile never sets its counter back (#2201).
 *
 * Registrations claim numbers with their own atomic UPDATE of
 * regProfiles.rpNextNumber. FOGController::save() writes every field the
 * object holds, so a save made from a copy loaded earlier -- any tab of the
 * edit page -- would write the old number back and let two machines get one
 * hostname. So:
 *
 *  - save() of a STORED profile leaves rpNextNumber out of its write;
 *  - save() of a NEW profile writes it;
 *  - changeNextNumber() moves the counter only while it still holds the value
 *    the page showed (a conditional UPDATE), and otherwise refuses and names
 *    the current value.
 *
 * DB-free: the harness's fake connection models the stored counter.
 *
 * Usage: php tests/regprofile-counter-not-rewound.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-counter-not-rewound');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$world = new class {
    /** @var int the counter the database holds */
    public $stored = 9;
    /** @var string[] every INSERT into regProfiles */
    public $inserts = [];
    /** @var string[] every conditional counter UPDATE */
    public $updates = [];
};

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    if (false !== strpos($sql, 'INSERT INTO `regProfiles`')) {
        $world->inserts[] = $sql;
        return null;
    }
    if (false !== strpos($sql, 'UPDATE `regProfiles` SET `rpNextNumber`=:new')) {
        $world->updates[] = $sql;
        if ((int) $params[':shown'] === $world->stored) {
            $world->stored = (int) $params[':new'];
            $db->affected = 1;
        } else {
            $db->affected = 0;
        }
        return [];
    }
    if (false !== strpos($sql, 'SELECT `rpNextNumber` AS `current`')) {
        return [['current' => $world->stored]];
    }
    if (false !== strpos($sql, 'COUNT(')) {
        return [];
    }
    return null;
};

/**
 * A profile as the edit page holds it, saved.
 *
 * @param bool $stored whether the profile already has an id
 *
 * @return string the INSERT save() issued
 */
$saved = function ($stored) use ($world) {
    $before = count($world->inserts);
    $p = new FOG\Items\RegProfile();
    if ($stored) {
        $p->set('id', 7);
    }
    $p->set('name', 'Lab A')->set('slug', 'lab-a')->set('mask', 'LAB-***')
        ->set('nextNumber', 5);
    $p->save();
    // No INSERT recorded by this save: answer '' rather than a stale one
    // from an earlier call, which would let a check pass on the wrong write.
    return count($world->inserts) > $before ? (string) end($world->inserts) : '';
};

$t->check(
    'saving a stored profile leaves rpNextNumber out of the write',
    false === strpos($saved(true), 'rpNextNumber')
);
$t->check(
    'the stored profile write still carries the other fields',
    false !== strpos($saved(true), 'rpSlug')
);
$t->check(
    'saving a new profile writes rpNextNumber',
    false !== strpos($saved(false), 'rpNextNumber')
);
$t->check('a save never moves the stored counter', 9 === $world->stored);

$p = new FOG\Items\RegProfile();
$p->set('id', 7);

$p->changeNextNumber(20, 9);
$t->check('a changed number runs the conditional UPDATE', 1 === count($world->updates));
$t->check(
    'the UPDATE matches the id and the shown value',
    false !== strpos($world->updates[0], 'WHERE `rpID`=:id AND `rpNextNumber`=:shown')
);
$t->check('the counter now holds the new number', 20 === $world->stored);

$refused = null;
try {
    $p->changeNextNumber(3, 9);
} catch (\InvalidArgumentException $e) {
    $refused = $e->getMessage();
}
$t->check('a stale shown value is refused', null !== $refused);
$t->check(
    'the refusal names the current value',
    null !== $refused && false !== strpos($refused, '20')
);
$t->check('a refused change does not overwrite the counter', 20 === $world->stored);

$bad = null;
try {
    $p->changeNextNumber('x', 20);
} catch (\InvalidArgumentException $e) {
    $bad = $e->getMessage();
}
$t->check('a non-number is refused before any UPDATE', null !== $bad && 2 === count($world->updates));

// The page: the counter moves AFTER the save, so a refused save never moves
// it, and the refusal says the other fields were stored. regprofileGeneralPost()
// reads POST through filter_input(), which is null under the CLI, so the
// post-save step is driven through reflection and the order and the integer
// comparison are pinned in the source.
$pageSrc = (string) file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/RegProfileManagement.php'
);
$page = (new \ReflectionClass('FOG\Pages\RegProfileManagement'))
    ->newInstanceWithoutConstructor();
$prop = new \ReflectionProperty($page, 'pendingNextNumber');
$prop->setAccessible(true);
$apply = new \ReflectionMethod($page, 'applyPendingNextNumber');
$apply->setAccessible(true);
$objProp = new \ReflectionProperty($page, 'obj');
$objProp->setAccessible(true);
$objProp->setValue($page, $p);

$prop->setValue($page, [30, 9]);
$after = null;
try {
    $apply->invoke($page);
} catch (\InvalidArgumentException $e) {
    $after = $e->getMessage();
}
$t->check(
    'a refusal after the save says the other fields were saved',
    null !== $after && false !== stripos($after, 'other fields were saved')
);
$t->check(
    'and names the current value',
    null !== $after && false !== strpos($after, '20')
);
$prop->setValue($page, null);
$updatesBefore = count($world->updates);
$apply->invoke($page);
$t->check('no pending change runs no UPDATE', $updatesBefore === count($world->updates));

$savePos = strpos($pageSrc, '$this->obj->save()');
$applyPos = strpos($pageSrc, '$this->applyPendingNextNumber();');
$t->check(
    'editPost saves first and moves the counter after',
    false !== $savePos && false !== $applyPos && $savePos < $applyPos
);
$t->check(
    'regprofileGeneralPost no longer calls changeNextNumber',
    1 === substr_count($pageSrc, '->changeNextNumber(')
    && false === strpos(
        substr($pageSrc, 0, (int) strpos($pageSrc, 'function applyPendingNextNumber')),
        '->changeNextNumber('
    )
);
$t->check(
    'the posted and shown numbers are compared as integers',
    false !== strpos($pageSrc, '$newInt !== $shownInt')
);
$t->check(
    'the field name comes from the field map',
    false === strpos($pageSrc, "INPUT_POST, 'nextnumber'")
    && false !== strpos($pageSrc, "self::TEXT_FIELDS['nextNumber']")
);

// The OpenAPI schema tells a REST client the counter is ignored on update.
$api = (string) file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Router/OpenAPI.php'
);
$t->check(
    'the OpenAPI schema says a PUT of nextNumber is ignored',
    (bool) preg_match("/'regprofile' => \[\s*'nextnumber' => \[.*?ignored/s", $api)
);

$t->finish();
