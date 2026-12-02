<?php
/**
 * Who may read and change the post-download scripts (#2322).
 *
 * A script runs as root in FOS on every host that deploys, so
 * postdownload.edit equals admin. No schema step seeds the permission, so
 * only a holder of '*' has it until an administrator grants it. Executed, not
 * read as source: resolvePagePermission() is the call the router makes for a
 * page, and can() is the one every button asks.
 *
 * Usage: php tests/postdownload-permission-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('postdownload-permission-gate');
FogTestHarness::fakeDb();

$t = new FogChecks();

$page = function ($sub, $post) {
    return FOG\Auth\Authorization::resolvePagePermission('postdownload', $sub, $post);
};

$registry = FOG\Auth\Authorization::coreRegistry();
$t->check(
    'the node is registered with view and edit, and nothing else',
    isset($registry['postdownload'])
        && ['view', 'edit'] === $registry['postdownload']
);
$t->check(
    'a role may be granted postdownload.* as a core node',
    FOG\Auth\Authorization::isCoreOwnedNode('postdownload')
);

$t->check(
    'the page and a file read need postdownload.view',
    'postdownload.view' === $page('', false)
    && 'postdownload.view' === $page('getfile', false)
);
// The check POST would resolve to edit by default, which would take it away
// from a viewer. The override keeps it on view.
$t->check(
    'the script check is a POST that needs only postdownload.view',
    'postdownload.view' === $page('checkscript', true)
);
$t->check(
    'save, create and delete each need postdownload.edit',
    'postdownload.edit' === $page('save', true)
    && 'postdownload.edit' === $page('newscript', true)
    && 'postdownload.edit' === $page('removescript', true)
);

// can(): a user with the permissions of an operator cannot edit.
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [
        1 => ['*'],
        2 => ['host.view', 'host.edit', 'image.view', 'task.view', 'task.task'],
        3 => ['postdownload.view'],
    ]
);
$t->check(
    'an operator without a grant cannot edit scripts',
    !FOG\Auth\Authorization::can('postdownload.edit', 2)
    && !FOG\Auth\Authorization::can('postdownload.view', 2)
);
$t->check(
    'a viewer reads the scripts and cannot edit them',
    FOG\Auth\Authorization::can('postdownload.view', 3)
    && !FOG\Auth\Authorization::can('postdownload.edit', 3)
);
$t->check(
    'a holder of * can edit scripts',
    FOG\Auth\Authorization::can('postdownload.edit', 1)
);

// FOG_SCRIPTS_STORAGE_GROUP names the group whose copy of the root-run
// scripts replication pushes everywhere, so settings.edit alone must not change
// it. ScriptsGroupSetting::check() is the one decision; the FOG Settings page,
// the iPXE menu save and Setting::save() (the REST routes) each call it.
$settingsEditOnly = [
    4 => ['settings.view', 'settings.edit'],
    5 => ['settings.view', 'settings.edit', 'postdownload.edit'],
];
FogTestHarness::setStatic('Authorization', '_permCache', $settingsEditOnly + [1 => ['*']]);
// The reason a check refused, or '' when it passed. The group lookup is a
// closure, so this needs no storage group table.
$refused = function ($stored, $set, $user, $groups = [1, 2]) {
    try {
        FOG\Util\ScriptsGroupSetting::check(
            $stored,
            $set,
            $user,
            function ($id) use ($groups) {
                return in_array($id, $groups, true);
            }
        );
        return '';
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
$t->check(
    'settings.edit without postdownload.edit cannot change the scripts group',
    false !== strpos($refused('1', '2', 4), 'post-download scripts')
);
$t->check(
    'a user without postdownload.edit gets the same refusal for a group that does not exist',
    false !== strpos($refused('1', '9', 4), 'post-download scripts')
);
$t->check(
    'settings.edit with postdownload.edit can change the scripts group',
    '' === $refused('1', '2', 5)
);
$t->check(
    'a holder of * can change the scripts group',
    '' === $refused('1', '2', 1)
);
$t->check(
    'a group that does not exist is refused',
    false !== strpos($refused('1', '9', 5), 'existing storage group')
        && false !== strpos($refused('1', 'abc', 5), 'existing storage group')
);
$t->check(
    'an unchanged scripts group saves for a user with settings.edit only',
    '' === $refused('1', '1', 4) && '' === $refused(' 1', '1 ', 4)
);
// Setting::save() is the path the REST create and edit routes take. Run it
// for real as a user with settings.edit only: it must refuse before it
// writes. A new Setting has no stored value, so any value is a change.
// Signs in user $id for can() calls that name no user.
$asUser = function ($id) {
    FogTestHarness::setStatic(
        'Authorization',
        'FOGUser',
        new class($id) {
            private $_id;
            public function __construct($id)
            {
                $this->_id = $id;
            }
            public function isValid()
            {
                return true;
            }
            public function get($field)
            {
                return $this->_id;
            }
        }
    );
};
$asUser(4);
$apiRefusal = '';
try {
    (new FOG\Items\Setting())
        ->set('name', 'FOG_SCRIPTS_STORAGE_GROUP')
        ->set('value', '2')
        ->save();
} catch (\InvalidArgumentException $e) {
    $apiRefusal = $e->getMessage();
} catch (\Throwable $e) {
    // Anything else means save() went on toward the write.
    $apiRefusal = 'reached the write: ' . get_class($e);
}
$t->check(
    'Setting::save() refuses a scripts group change without postdownload.edit',
    false !== strpos($apiRefusal, 'post-download scripts')
);
// The REST edit route can rename a row. Renaming the row away, changing its
// value, and renaming it back must not pass as "unchanged". Row 7 answers
// with whatever name and value $row7 holds. $saveAs() runs the real save()
// and says how it ended: 'refused' (the scripts group refusal, no write),
// 'wrote' (an INSERT or UPDATE of globalSettings), or 'other'.
$row7 = [];
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql) use (&$row7) {
    // The by-id load fetches one row, which PDODB hands back bare.
    if (preg_match('/FROM `globalSettings`\s+WHERE `settingID`/', $sql)) {
        return $row7;
    }
    return null;
};
$saveAs = function ($user, $storedName, $storedValue, $newName, $newValue) use (&$row7, $db, $asUser) {
    $asUser($user);
    $row7 = [
        'settingID' => 7,
        'settingKey' => $storedName,
        'settingDesc' => '',
        'settingValue' => $storedValue,
        'settingCategory' => '',
    ];
    $db->log = [];
    $refusal = null;
    try {
        (new FOG\Items\Setting(7))
            ->set('name', $newName)
            ->set('value', $newValue)
            ->save();
    } catch (\InvalidArgumentException $e) {
        $refusal = $e->getMessage();
    } catch (\Throwable $e) {
        return 'other';
    }
    $wrote = (bool)preg_grep('/^\s*(INSERT|UPDATE|REPLACE)\b.*globalSettings/is', $db->log);
    if (null !== $refusal) {
        return !$wrote && false !== strpos($refusal, 'post-download scripts') ? 'refused' : 'other';
    }
    return $wrote ? 'wrote' : 'other';
};
$t->check(
    'renaming another row onto the scripts group is refused (compared with no value)',
    'refused' === $saveAs(4, 'FOG_X', '2', 'FOG_SCRIPTS_STORAGE_GROUP', '2')
);
$t->check(
    'renaming the scripts group row away is refused',
    'refused' === $saveAs(4, 'FOG_SCRIPTS_STORAGE_GROUP', '1', 'FOG_X', '1')
);
// Controls: the same saves that should go through do reach the write.
// The unchanged save passes only if save() read the stored value.
$t->check(
    'saving the scripts group unchanged reaches the write (the stored row was read)',
    'wrote' === $saveAs(4, 'FOG_SCRIPTS_STORAGE_GROUP', '2', 'FOG_SCRIPTS_STORAGE_GROUP', '2')
);
$t->check(
    'renaming an unrelated row reaches the write for settings.edit only',
    'wrote' === $saveAs(4, 'FOG_X', '1', 'FOG_Y', '1')
);
$t->check(
    'renaming the scripts group row away reaches the write with postdownload.edit',
    'wrote' === $saveAs(5, 'FOG_SCRIPTS_STORAGE_GROUP', '1', 'FOG_X', '1')
);
// The select renders disabled for a user without postdownload.edit.
$render = new \ReflectionMethod('FOG\Pages\FOGConfigurationPage', '_renderSettingInput');
$render->setAccessible(true);
$row = [
    'settingID' => 7,
    'settingKey' => 'FOG_SCRIPTS_STORAGE_GROUP',
    'settingValue' => '1',
];
$html = function ($user) use ($render, $row, $asUser) {
    $asUser($user);
    return (string)$render->invoke(null, $row, [], []);
};
FogTestHarness::setStatic('Authorization', '_permCache', $settingsEditOnly);
$t->check(
    'the scripts group select is disabled without postdownload.edit',
    1 === preg_match('/^<select disabled /', $html(4))
);
$t->check(
    'the scripts group select is enabled with postdownload.edit',
    1 === preg_match('/^<select class=/', $html(5))
);

$t->finish();
