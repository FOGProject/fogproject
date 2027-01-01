<?php
/**
 * The classes of tests/lib/wim-readiness-world.php that extend FOG classes.
 *
 * Included after efdBoot(), because a class that extends a FOG class cannot be
 * declared before the autoloader exists. Not a test.
 */

use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Pages\WinpeManagement;

/** The real page, with the auth gate counted and the answer captured. */
class WrwWinpePage extends WinpeManagement
{
    use EfdPageStub;

    /** @var int how many times a request asked the auth and CSRF gate */
    private static $_gates = 0;

    public static function checkAuthAndCSRF()
    {
        self::$_gates++;
    }
    public static function gates(): int
    {
        return self::$_gates;
    }
}
/** @see WrwWinpePage */
class WrwImagePage extends ImageManagement
{
    use EfdPageStub;
}
/** @see WrwWinpePage */
class WrwHostPage extends HostManagement
{
    use EfdPageStub;
}
/** @see WrwWinpePage */
class WrwGroupPage extends GroupManagement
{
    use EfdPageStub;
}
/** Every storage node answers the online probe. */
class WrwOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
