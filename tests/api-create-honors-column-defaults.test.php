<?php
/**
 * A new row's never-set fields take the column DEFAULT (GH-1946).
 *
 * POST /image without isEnabled made a disabled image: save() filled every
 * unset field with emptyValueFor() -- 0 for `imageEnabled tinyint(1) NOT
 * NULL DEFAULT 1` -- so the column DEFAULT never applied, and the next
 * capture failed with "Image is not enabled".
 *
 * save() now leaves a never-set field out of a new row's INSERT, and the
 * server applies the DEFAULT. These checks read the INSERT save() builds:
 *   - a never-set field is left out;
 *   - a field set to anything, even 0, is written;
 *   - a column the server cannot default (NOT NULL, no DEFAULT) is still
 *     written, or the INSERT is error 1364;
 *   - createdBy is still filled in;
 *   - an API-created user still gets api 0, not uAllowAPI's DEFAULT 1.
 *
 * Usage: php tests/api-create-honors-column-defaults.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-create-defaults');
$db = FogTestHarness::fakeDb();

use FOG\Items\Image;
use FOG\Items\User;
use FOG\Router\Route;

// The fake catalog says imageSize is NOT NULL with no DEFAULT.
$db->responder = function ($sql) {
    if (false !== strpos($sql, 'information_schema')
        && false !== strpos($sql, 'COLUMN_DEFAULT')
    ) {
        return [['c' => 'imageSize', 'ty' => 'varchar(255)']];
    }
    return null;
};

/**
 * The column list of the INSERT that save() sent.
 *
 * @param FogFakeDb $db the fake database
 *
 * @return string
 */
function insertColumns($db)
{
    foreach (array_reverse($db->log) as $sql) {
        if (preg_match('/^\s*INSERT INTO\s+`?\w+`?\s*\(([^)]*)\)/i', $sql, $m)) {
            return $m[1];
        }
    }
    return '';
}

$t = new FogChecks();

$image = new Image();
$image->set('name', 'x')->set('path', 'x')->set('imageTypeID', 1)->set('imagePartitionTypeID', 1)->set('osID', 1);
$image->save();
$cols = insertColumns($db);
$t->check('imageEnabled never set: left out, so DEFAULT 1 applies', false === strpos($cols, '`imageEnabled`'));
$t->check('imageReplicate never set: left out, so DEFAULT 1 applies', false === strpos($cols, '`imageReplicate`'));
$t->check('imaging engine is left out when omitted, so the schema default applies', false === strpos($cols, '`imageEngine`'));
$t->check('imageSize has no DEFAULT: still written', false !== strpos($cols, '`imageSize`'));
$t->check('imageCreateBy is still filled in', false !== strpos($cols, '`imageCreateBy`'));

$image = new Image();
$image->set('name', 'x')->set('path', 'x')->set('imageTypeID', 1)->set('imagePartitionTypeID', 1)->set('osID', 1)
    ->set('isEnabled', 0);
$image->save();
$t->check('imageEnabled set to 0: written', false !== strpos(insertColumns($db), '`imageEnabled`'));

// The API path: a user created without "api" keeps the old 0.
$apply = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_applyCreateFields');
$apply->setAccessible(true);
$classVars = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_classVars');
$classVars->setAccessible(true);
$user = new User();
$apply->invoke(null, $user, 'user', $classVars->invoke(null, 'User'), (object)['name' => 'x']);
$t->check('API user without api: set to 0, not DEFAULT 1', '0' === (string)$user->get('api'));

$imageVars = $classVars->invoke(null, 'Image');
$edit = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_applyEditFields');
$edit->setAccessible(true);
foreach ([$apply, $edit] as $entry) {
    foreach (['', null, 0, ['wim'], 'WIM', 'unknown'] as $invalid) {
        $refused = false;
        try {
            $entry->invoke(null, new Image(), 'image', $imageVars, (object)['engine' => $invalid]);
        } catch (\InvalidArgumentException $e) {
            $refused = $e->getCode() === 400;
        }
        $t->check($entry->getName() . ' rejects invalid engine ' . json_encode($invalid), $refused);
    }
}
foreach ([$apply, $edit] as $entry) {
    foreach (['', null, 0, ['fast'], 'FAST', 'lzms'] as $invalid) {
        $refused = false;
        try {
            $entry->invoke(null, new Image(), 'image', $imageVars, (object)['wimCompress' => $invalid]);
        } catch (\InvalidArgumentException $e) {
            $refused = $e->getCode() === 400;
        }
        $t->check($entry->getName() . ' rejects invalid wimCompress ' . json_encode($invalid), $refused);
    }
}
foreach ([
    'wimRecovery' => 'The recovery partition option must be 0 or 1.',
    'wimFastStartupOff' => 'The Fast Startup option must be 0 or 1.',
] as $field => $text) {
    foreach ([$apply, $edit] as $entry) {
        foreach ([2, -1, 'yes', '', null, [1], 1.0, '01'] as $invalid) {
            $refused = false;
            try {
                $entry->invoke(null, new Image(), 'image', $imageVars, (object)[$field => $invalid]);
            } catch (\InvalidArgumentException $e) {
                $refused = $e->getCode() === 400 && $text === $e->getMessage();
            }
            $t->check($entry->getName() . " rejects invalid $field " . json_encode($invalid), $refused);
        }
        foreach ([0, 1, '0', '1', true, false] as $valid) {
            $image = new Image();
            $entry->invoke(null, $image, 'image', $imageVars, (object)[$field => $valid]);
            $t->check(
                $entry->getName() . " accepts $field " . json_encode($valid),
                (int)$valid === (int)$image->get($field)
            );
        }
    }
}
$image = new Image();
$apply->invoke(null, $image, 'image', $imageVars, (object)['engine' => 'wim']);
$t->check('API creation accepts the WIM engine', 'wim' === $image->get('engine'));
$refused = false;
try {
    (new Image())->set('engine', '')->save();
} catch (\InvalidArgumentException $e) {
    $refused = $e->getCode() === 400;
}
$t->check('image form persistence rejects an invalid explicit engine', $refused);

$t->finish();
