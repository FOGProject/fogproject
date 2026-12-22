<?php
/**
 * Hands a file under the image store to the web server, which sends it.
 *
 * PHP version 7.4+
 *
 * @category ContentSender
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

/**
 * The send path of ADR 0046, step 1: PHP decides, the web server sends.
 *
 * PHP checks the path, then emits one header that tells the web server to
 * send the file itself. No byte of the file passes through PHP, so a long
 * download holds no php-fpm worker. The installer writes both halves:
 *
 *   nginx   fastcgi_param FOG_SEND_HEADER X-Accel-Redirect, FOG_SEND_ROOT
 *           <store>, and `location ^~ /fog-internal-images/ { internal;
 *           alias <store>/; }`. `internal` means no client can request
 *           that URL; only an X-Accel-Redirect reaches it.
 *   Apache  inside <IfModule xsendfile_module>: XSendFile On,
 *           XSendFilePath <store>, and SetEnv for the same two values.
 *
 * With no send path (Apache without mod_xsendfile, Arch, Alpine, an old
 * vhost) PHP sees no FOG_SEND_HEADER, available() is false, and send()
 * refuses. The caller then keeps its old transport. This class never
 * streams the file as a fallback: a stream holds one of the php-fpm
 * workers for a whole deploy.
 *
 * Not a FOGBase: it touches no globals and no database, so
 * tests/content-sender.test.php drives it with a temp store and a header
 * sink.
 *
 * @category ContentSender
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ContentSender
{
    /**
     * The nginx header. Its value is a URI under NGINX_LOCATION.
     */
    const NGINX_HEADER = 'X-Accel-Redirect';
    /**
     * The mod_xsendfile header. Its value is an absolute path.
     */
    const APACHE_HEADER = 'X-Sendfile';
    /**
     * The `internal` nginx location the installer aliases to the store.
     */
    const NGINX_LOCATION = '/fog-internal-images/';
    /**
     * Where headers go. Null means header().
     *
     * @var callable|null
     */
    private static $_sink = null;
    /**
     * True when the web server gave PHP a send path: a known header name
     * and a store root.
     *
     * @return bool
     */
    public static function available(): bool
    {
        return in_array(
            self::_serverVar('FOG_SEND_HEADER'),
            [self::NGINX_HEADER, self::APACHE_HEADER],
            true
        ) && self::root() !== '';
    }
    /**
     * The image store the web server may send from, or ''.
     *
     * @return string
     */
    public static function root(): string
    {
        return self::_serverVar('FOG_SEND_ROOT');
    }

    /** Whether the vhost can serve this selected image root. */
    public static function availableForRoot(string $root): bool
    {
        $root = rtrim($root, '/');
        return '' !== $root && self::available()
            && ($root === rtrim(self::root(), '/') || '' !== self::_poolLocation($root));
    }
    /**
     * Replace header() for a test. Null restores header().
     *
     * @param callable|null $sink called with one complete header line
     *
     * @return void
     */
    public static function setHeaderSink(?callable $sink): void
    {
        self::$_sink = $sink;
    }
    /**
     * Have the web server send one file under the store.
     *
     * Refuses, with no header emitted, when there is no send path, when the
     * real path of the file is not inside the real path of the store (so
     * `..` and a symlink out of the store are refused), or when the target
     * is not a regular readable file. The file is never read here.
     *
     * @param string $absPath the file to send
     * @param string|null $poolRoot selected pool root, or null for the legacy root
     *
     * @return bool true when the headers were emitted
     */
    public static function send(string $absPath, ?string $poolRoot = null): bool
    {
        if (!self::available()) {
            return false;
        }
        $configured = self::root();
        $location = self::NGINX_LOCATION;
        $extra = null !== $poolRoot && rtrim($poolRoot, '/') !== rtrim($configured, '/');
        if ($extra) {
            $configured = rtrim($poolRoot, '/');
            $location = self::_poolLocation($configured);
            if ('' === $location) {
                return false;
            }
        }
        $root = realpath($configured);
        $real = realpath($absPath);
        // A store at "/" would put every file on the box inside it.
        if ($root === false || $root === '/' || !is_dir($root) || ($extra && $root !== $configured)) {
            return false;
        }
        if ($real === false
            || strpos($real, $root . '/') !== 0
            || !is_file($real)
            || !is_readable($real)
        ) {
            return false;
        }
        $rel = substr($real, strlen($root) + 1);
        // A control character cannot travel in a header line. header()
        // would drop the line and leave an empty body behind it.
        if (preg_match('/[\x00-\x1f\x7f]/', $rel)) {
            return false;
        }
        // Too late to emit a header; header() would only warn.
        if (self::$_sink === null && headers_sent()) {
            return false;
        }
        $size = filesize($real);
        if ($size === false) {
            return false;
        }
        if (self::_serverVar('FOG_SEND_HEADER') === self::NGINX_HEADER) {
            $line = self::NGINX_HEADER . ': ' . $location
                . implode('/', array_map('rawurlencode', explode('/', $rel)));
        } else {
            // The configured root, not $root: XSendFilePath names the
            // configured path and mod_xsendfile compares it as text, so a
            // store that is a symlink to another disk still matches. Both
            // name the same file.
            $line = self::APACHE_HEADER . ': '
                . rtrim($configured, '/') . '/' . $rel;
        }
        // Initiator::sanitizeOutput would otherwise run over the body the
        // web server substitutes, and any buffered output would precede it.
        while (ob_get_level()) {
            ob_end_clean();
        }
        self::_emit('Content-Type: application/octet-stream');
        self::_emit('Content-Length: ' . $size);
        self::_emit($line);
        return true;
    }

    /** Match a resolved root only against entries installed in the vhost. */
    private static function _poolLocation(string $root): string
    {
        foreach (explode(',', self::_serverVar('FOG_SEND_POOLS')) as $entry) {
            if (preg_match('/^([1-9][0-9]*):([A-Za-z0-9+\/=]+)$/D', $entry, $matches)
                && base64_decode($matches[2], true) === $root
            ) {
                return '/fog-internal-images-' . $matches[1] . '/';
            }
        }
        return '';
    }
    /**
     * One header line, to the sink or to header().
     *
     * @param string $line the header line
     *
     * @return void
     */
    private static function _emit(string $line): void
    {
        if (self::$_sink !== null) {
            call_user_func(self::$_sink, $line);
            return;
        }
        header($line);
    }
    /**
     * A value the web server set for PHP, or ''.
     *
     * nginx sets these with fastcgi_param and Apache with SetEnv; both
     * arrive in $_SERVER. A client cannot set them: a request header
     * arrives as HTTP_<NAME>.
     *
     * @param string $key the variable name
     *
     * @return string
     */
    private static function _serverVar(string $key): string
    {
        $val = $_SERVER[$key] ?? '';
        return is_string($val) ? $val : '';
    }
}
