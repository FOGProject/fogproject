<?php
/**
 * Who reads a refusal that names another image, for the database tests of
 * Image::_mayName(): an administrator, a user without image.view, and a
 * site-limited user. The caller booted FogTestHarness and bound a database.
 *
 * Core sites do not bound images, so the limit is a listener of
 * OBJECT_SCOPE_CHECK, as a plugin would add it.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

use FOG\Base\FOGBase;
use FOG\Items\User;

/** What the site-limited user may see. */
class RefusalScope
{
    /** @var int[] the images of its site */
    public static $images = [];
    /** @var bool true to make the check itself fail */
    public static $broken = false;
}

/** The users: 1 administrator, 2 no image.view, 3 site-limited. */
function refusalReaders()
{
    // The installer makes this directory; logFault() never does.
    @mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        1 => ['*'],
        2 => ['image.edit'],
        3 => ['image.view', 'image.edit']
    ]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if (3 !== $arguments['userID'] || 'image' !== $arguments['node']) {
                return;
            }
            if (RefusalScope::$broken) {
                throw new \Exception('the scope cannot be read');
            }
            if (!in_array($arguments['id'], RefusalScope::$images, true)) {
                $arguments['allowed'] = false;
            }
        }
    );
}

/** Signs in one of them. */
function refusalSignIn($id)
{
    FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', $id)->set('name', "reader$id"));
}

/** The fault log since the last call. */
function refusalLog()
{
    $text = '';
    foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
        $text .= (string)file_get_contents($file);
        unlink($file);
    }
    return $text;
}
