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
     * The client that runs a task: FOS for Partclone, the FOG WinPE script
     * for WIM (#3029 phase 2).
     */
    const RUNNER_FOS = 'fos';
    const RUNNER_WINPE = 'winpe';
    /**
     * The WinPE script protocol versions this server speaks (`winpever`).
     */
    const WINPE_PROTOCOLS = ['1'];

    /**
     * The runner a machine request declares.
     *
     * WinPE only for a POST `engine` that is exactly "wim". Anything else,
     * the query string included, is FOS, which is what FOS sends: no engine.
     * A declared WinPE must also name a protocol this server speaks, or the
     * request is refused, so the script can report why.
     *
     * @param array|null $post The POST body; null reads the boot-sanitized
     *                         $_POST
     *
     * @throws \InvalidArgumentException A WinPE protocol this server lacks
     * @return string RUNNER_FOS or RUNNER_WINPE
     */
    public static function runnerFromRequest(?array $post = null): string
    {
        $post = $post ?? $_POST;
        if (self::WIM !== ($post['engine'] ?? null)) {
            return self::RUNNER_FOS;
        }
        $version = $post['winpever'] ?? null;
        if (!is_string($version) || !in_array($version, self::WINPE_PROTOCOLS, true)) {
            throw new \InvalidArgumentException(
                _('This server does not support the WinPE script protocol version sent.'),
                400
            );
        }
        return self::RUNNER_WINPE;
    }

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
     * Task creation and the boot menu pass no runner, so they keep the FOS
     * rule, which refuses every WIM task. Only the machine endpoints the
     * WinPE script calls pass the runner its request declared.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     * @param string $runner    RUNNER_FOS or RUNNER_WINPE
     *
     * @return string An empty string when the engine can run
     */
    public static function refusal(
        $image,
        bool $multicast = false,
        string $runner = self::RUNNER_FOS
    ): string {
        if (!in_array($runner, [self::RUNNER_FOS, self::RUNNER_WINPE], true)) {
            return _('Unknown imaging runner.');
        }
        if (!is_object($image)) {
            return _('Image is not valid');
        }
        $engine = $image->get('engine');
        // Partial legacy image objects have no engine field. A full row has
        // the non-null schema default, and explicit writes are validated.
        if (in_array($engine, [self::PARTCLONE, '', null], true)) {
            return self::RUNNER_WINPE === $runner
                ? _('This task is a Partclone image; it boots FOS, not WinPE.')
                : '';
        }
        if (self::WIM !== $engine) {
            return _('Unknown imaging engine.');
        }
        if ($multicast) {
            return _('WIM images do not support multicast.');
        }
        return self::RUNNER_WINPE === $runner
            ? ''
            : _('WIM imaging through WinPE is not available yet.');
    }

    /**
     * Refuse a task before creating or executing it.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     * @param string $runner    RUNNER_FOS or RUNNER_WINPE
     *
     * @return void
     */
    public static function assertAllowed(
        $image,
        bool $multicast = false,
        string $runner = self::RUNNER_FOS
    ): void {
        $reason = self::refusal($image, $multicast, $runner);
        if ('' !== $reason) {
            throw new \InvalidArgumentException($reason, 400);
        }
    }
}
