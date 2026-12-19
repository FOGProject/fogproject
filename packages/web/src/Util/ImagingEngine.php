<?php
/**
 * The server's imaging-engine admission rules.
 *
 * PHP version 7.4+
 *
 * @category ImagingEngine
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

/**
 * Image engine and task compatibility.
 */
final class ImagingEngine
{
    const PARTCLONE = 'partclone';
    const WIM = 'wim';

    /**
     * Validate an explicitly supplied engine before applying defaults.
     *
     * @param mixed $engine The supplied value
     *
     * @return void
     */
    public static function assertValue($engine): void
    {
        if (!in_array($engine, [self::PARTCLONE, self::WIM], true)) {
            throw new \InvalidArgumentException(
                _('Imaging engine must be partclone or wim.'),
                400
            );
        }
    }

    /**
     * The common admission decision for imaging paths.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     *
     * @return string An empty string when the engine can run
     */
    public static function refusal($image, bool $multicast = false): string
    {
        if (!is_object($image)) {
            return _('Image is not valid');
        }
        $engine = $image->get('imageEngine');
        // Partial legacy image objects have no engine field. A full row has
        // the non-null schema default, and explicit writes are validated.
        if (in_array($engine, [self::PARTCLONE, '', null], true)) {
            return '';
        }
        if (self::WIM !== $engine) {
            return _('Unknown imaging engine.');
        }
        return $multicast
            ? _('WIM images do not support multicast.')
            : _('WIM imaging through WinPE is not available yet.');
    }

    /**
     * Refuse a task before creating or executing it.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     *
     * @return void
     */
    public static function assertAllowed($image, bool $multicast = false): void
    {
        $reason = self::refusal($image, $multicast);
        if ('' !== $reason) {
            throw new \InvalidArgumentException($reason, 400);
        }
    }
}
