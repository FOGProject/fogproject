<?php
/**
 * The classes of tests/remote-server-page-db.test.php that extend FOG classes.
 *
 * Included after rpfBoot(), because a class that extends a FOG class cannot be
 * declared before the autoloader exists. Not a test.
 */

use FOG\Pages\ImageManagement;
use FOG\Pages\RemoteServerManagement;

/** What a stubbed terminal response throws. An Error, so the page's own catch of \Exception cannot swallow it. */
class RspSent extends \Error
{
    public $status = 0;
    public $body = [];
}

/**
 * The requests the source server saw: method, url, bearer, pin.
 */
class RspSeen
{
    /** @var array */
    private $_log = [];

    /**
     * @param array $request method, url, bearer, pin
     *
     * @return void
     */
    public function add(array $request): void
    {
        $this->_log[] = $request;
    }
    /**
     * @return void
     */
    public function reset(): void
    {
        $this->_log = [];
    }
    /**
     * @return array the requests, oldest first
     */
    public function all(): array
    {
        return $this->_log;
    }
}

/**
 * The real page, with its outside calls stubbed.
 */
class RspPage extends RemoteServerManagement
{
    /** @var string what the source presents as its key's pin */
    public static $pin = '';

    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new RspSent('sent');
        $sent->status = (int)$code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
    protected static function currentPin(string $url): string
    {
        return self::$pin;
    }
}

/**
 * The real image page, to save an image as the UI does.
 */
class RspImagePage extends ImageManagement
{
    use EfdPageStub;
}
