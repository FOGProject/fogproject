<?php
/**
 * The automatic update status and the update log, read-only.
 *
 * PHP version 7.4+
 *
 * @category UpdateStatus
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * The automatic update status and the update log, read-only.
 *
 * Root writes these files and this class reads them (#3122, #3667). Nothing
 * here starts or changes an update, and there is no path the other way. Every
 * value is checked, because a file can be damaged or from another version: a
 * value or a file that does not pass shows "No information". An update.conf
 * that does not exist is not such a file: nothing runs without it, so the
 * updates are off (#3692). The paths are
 * fixed. The status file also names the raw installer log, which can hold
 * secrets, so that key is not read.
 *
 * @category UpdateStatus
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UpdateStatus
{
    const CONF_FILE = '/etc/fog/update.conf';
    const STATUS_FILE = '/var/lib/fog/update-status.json';
    const LOG_FILE = '/var/lib/fog/update-log.txt';
    /**
     * The largest update.conf and status file that is read, in bytes.
     */
    private const SMALL_LIMIT = 16384;
    /**
     * The largest log that is read. The updater writes at most this.
     */
    private const LOG_LIMIT = 262144;

    /**
     * The three files, and the uid that must own them.
     *
     * @var string
     */
    private $_confFile;
    /**
     * @var string
     */
    private $_statusFile;
    /**
     * @var string
     */
    private $_logFile;
    /**
     * @var int
     */
    private $_owner;

    /**
     * The defaults are the only files FOG reads. A test passes its own.
     *
     * @param string $confFile   update.conf
     * @param string $statusFile the status file
     * @param string $logFile    the update log
     * @param int    $owner      the uid that must own them
     */
    public function __construct(
        string $confFile = self::CONF_FILE,
        string $statusFile = self::STATUS_FILE,
        string $logFile = self::LOG_FILE,
        int $owner = 0
    ) {
        $this->_confFile = $confFile;
        $this->_statusFile = $statusFile;
        $this->_logFile = $logFile;
        $this->_owner = $owner;
    }

    /**
     * What the timer is set to, from update.conf.
     *
     * It takes the lines loadUpdateConf() in bin/updatefog.sh takes. One line
     * that is not such a line makes the whole file damaged, as it does there.
     *
     * @return array{enabled: string, channel: string, fos_channel: string} '' for an unknown value,
     *                                                                     and enabled '0' with no file
     */
    public function conf(): array
    {
        $allowed = [
            'enabled' => ['0', '1'],
            'channel' => ['stable', 'patches', 'beta', 'rc'],
            'fos_channel' => ['release', 'latest'],
        ];
        $none = ['enabled' => '', 'channel' => '', 'fos_channel' => ''];
        $conf = $none;
        // With no file nothing runs, so this answer is known (#3692).
        if (self::_absent($this->_confFile)) {
            return ['enabled' => '0'] + $none;
        }
        $raw = (string)OwnedFile::read($this->_confFile, $this->_owner, self::SMALL_LIMIT);
        foreach (explode("\n", $raw) as $line) {
            if ('' === $line || '#' === $line[0]) {
                continue;
            }
            if (!preg_match('/\A(enabled|channel|fos_channel)=([A-Za-z0-9]*)\z/', $line, $m)) {
                return $none;
            }
            $conf[$m[1]] = in_array($m[2], $allowed[$m[1]], true) ? $m[2] : '';
        }
        return $conf;
    }

    /**
     * What the last run did, from the status file.
     *
     * @return array<string, string> '' for an unknown value
     */
    public function status(): array
    {
        $data = json_decode(
            (string)OwnedFile::read($this->_statusFile, $this->_owner, self::SMALL_LIMIT),
            true
        );
        $data = is_array($data) ? $data : [];
        $status = [];
        foreach (['started', 'ended', 'last_success_ended'] as $key) {
            $status[$key] = self::_date($data[$key] ?? null);
        }
        foreach (['version_before', 'version_after', 'last_success_version'] as $key) {
            $status[$key] = self::_match('/\A[A-Za-z0-9._+-]{1,64}\z/', $data[$key] ?? null);
        }
        $status['result'] = self::_match('/\A(?:success|failure|skipped)\z/', $data['result'] ?? null);
        $status['detail'] = self::_match('/\A[\x20-\x7E]{1,200}\z/', $data['detail'] ?? null);
        // A status file from before the last_success keys still names a success.
        if ('success' === $status['result']) {
            $status['last_success_ended'] = $status['ended'];
            $status['last_success_version'] = $status['version_after'];
        }
        return $status;
    }

    /**
     * The update log.
     *
     * The updater writes printable ASCII and line breaks. Anything else is
     * not its file.
     *
     * @return string '' when there is no log to show
     */
    public function log(): string
    {
        $log = (string)OwnedFile::read($this->_logFile, $this->_owner, self::LOG_LIMIT);
        return preg_match('/[^\n\x20-\x7E]/', $log) ? '' : $log;
    }

    /**
     * When the next timer window starts.
     *
     * fog-update.timer starts one run a day, at 03:00 plus up to an hour. A run
     * that started in today's window makes the next one tomorrow's.
     *
     * @param \DateTimeImmutable $now     the current time
     * @param \DateTimeZone      $zone    the zone of the operating system
     * @param string             $started when the last run started, or ''
     *
     * @return \DateTimeImmutable
     */
    public static function nextWindow(
        \DateTimeImmutable $now,
        \DateTimeZone $zone,
        string $started
    ): \DateTimeImmutable {
        $start = $now->setTimezone($zone)->setTime(3, 0);
        $ran = '' !== $started && new \DateTimeImmutable($started) >= $start;
        return $ran || $now >= $start->modify('+1 hour') ? $start->modify('+1 day') : $start;
    }

    /**
     * The body of the "Automatic updates" box, with the closed log section.
     *
     * @return string
     */
    public function panel(): string
    {
        $conf = $this->conf();
        $status = $this->status();
        $channels = [
            'stable' => _('Stable'),
            'patches' => _('Patches'),
            'beta' => _('Beta'),
            'rc' => _('Release Candidate'),
        ];
        $fosChannels = ['release' => _('FOS Release'), 'latest' => _('Latest')];
        $states = ['0' => _('Off'), '1' => _('On')];
        // The timer is persistent, so a missed run is not lost. The schedule
        // says nothing about a timer that is off or unknown (#3692).
        $schedules = [
            '0' => _('None'),
            '1' => _('Daily, between 03:00 and 04:00 server time. A missed run starts after the next boot.'),
        ];
        $results = [
            'success' => _('Success'),
            'failure' => _('Failed'),
            'skipped' => _('Skipped'),
        ];

        $result = self::_label($results, $status['result']);
        if ('' !== $status['result'] && '' !== $status['detail']) {
            $result .= ': ' . \Initiator::e($status['detail']);
        }
        $rows = [
            [_('Automatic updates'), self::_label($states, $conf['enabled'])],
            [_('FOG channel'), self::_label($channels, $conf['channel'])],
            [_('FOS channel'), self::_label($fosChannels, $conf['fos_channel'])],
            [_('Schedule'), self::_label($schedules, $conf['enabled'])],
            [_('Next window'), self::_window($conf['enabled'], $status['started'])],
            [_('Last run'), self::_time($status['ended'])],
            [_('Result'), $result],
            [_('Version before the last run'), self::_version($status['version_before'])],
            [_('Version after the last run'), self::_version($status['version_after'])],
            [_('Last successful update'), self::_time($status['last_success_ended'])],
            [_('Version of the last successful update'), self::_version($status['last_success_version'])],
        ];
        $html = '<div class="table-responsive"><table class="table table-striped"><tbody>';
        foreach ($rows as [$label, $value]) {
            $html .= '<tr><th scope="row">' . $label . '</th><td class="text-break">' . $value . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        if ('1' !== $conf['enabled']) {
            $html .= '<p>' . sprintf(
                _('To turn on automatic updates, run %s as root on the FOG server. The channel is stable, patches, beta or rc.'),
                '<code>installfog.sh --auto-update=&lt;channel&gt;</code>'
            ) . '</p>';
        }
        return $html . '<details><summary>' . _('Update log') . '</summary>' . $this->_logSection() . '</details>';
    }

    /**
     * Send the update log as a file, and end the request.
     *
     * @return void
     */
    public function download(): void
    {
        $log = $this->log();
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="fog-update-log.txt"');
        header('X-Content-Type-Options: nosniff');
        // The page buffer collapses whitespace (Initiator::sanitizeOutput).
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        echo '' === $log ? _('No information') . "\n" : $log;
        exit;
    }

    /**
     * The log text with its Copy and Download buttons.
     *
     * @return string
     */
    private function _logSection(): string
    {
        $log = $this->log();
        if ('' === $log) {
            return '<p class="mb-0">' . self::_none() . '</p>';
        }
        return '<textarea class="form-control font-monospace my-2" id="fog-update-log" rows="15" readonly'
            . ' aria-label="' . \Initiator::e(_('Update log')) . '">'
            . \Initiator::e($log) . '</textarea>'
            . '<div class="clearfix">'
            . '<a class="btn btn-primary float-end" href="?node=about&amp;sub=updatelog">' . _('Download') . '</a>'
            . '<button type="button" class="btn btn-secondary float-end" id="fog-update-log-copy"'
            . ' data-copied="' . \Initiator::e(_('Copied.')) . '"'
            . ' data-copy-failed="' . \Initiator::e(_('Could not copy. Select and copy the value manually.')) . '">'
            . _('Copy') . '</button>'
            . '<span class="form-text" id="fog-update-log-copy-status" role="status"></span>'
            . '</div>';
    }

    /**
     * The next timer window, in the time zone and format of the viewer.
     *
     * systemd reads the timer in the zone of the operating system, which PHP
     * does not have to use, and in UTC when the system names no zone.
     *
     * @param string $enabled '1', '0' or '' from update.conf
     * @param string $started when the last run started, or ''
     *
     * @return string
     */
    private static function _window(string $enabled, string $started): string
    {
        if ('0' === $enabled) {
            return _('None');
        }
        $target = file_exists('/etc/localtime')
            ? explode('/zoneinfo/', (string)@readlink('/etc/localtime'), 2)
            : ['', 'UTC'];
        if ('1' !== $enabled || !isset($target[1])) {
            return self::_none();
        }
        try {
            $zone = new \DateTimeZone($target[1]);
        } catch (\Exception $e) {
            return self::_none();
        }
        $start = self::nextWindow(new \DateTimeImmutable('now'), $zone, $started);
        return sprintf(
            _('%s to %s'),
            self::_time($start->format('c'), 'datetime-short'),
            self::_time($start->modify('+1 hour')->format('c'), 'datetime-short')
        );
    }

    /**
     * Whether nothing has the name of the file.
     *
     * A failed lstat() alone does not say that: it also fails in a folder that
     * cannot be searched. So the nearest folder that exists must list its
     * names, without this one. A link is a name, with or without a target.
     *
     * @param string $file the path
     *
     * @return bool false when it exists, and when that cannot be known
     */
    private static function _absent(string $file): bool
    {
        clearstatcache(true, $file);
        if (false !== @lstat($file)) {
            return false;
        }
        $dir = dirname($file);
        if ($dir === $file) {
            return false;
        }
        if (!is_dir($dir)) {
            return self::_absent($dir);
        }
        $names = @scandir($dir);
        return false !== $names && !in_array(basename($file), $names, true);
    }

    /**
     * A version as the page shows it.
     *
     * @param string $version the version, or ''
     *
     * @return string
     */
    private static function _version(string $version): string
    {
        return '' === $version ? self::_none() : \Initiator::e($version);
    }

    /**
     * A time in the time zone and format of the viewer.
     *
     * @param string $time   an ISO 8601 time with its offset, or ''
     * @param string $format a FOGBase::displayFormat() part
     *
     * @return string
     */
    private static function _time(string $time, string $format = 'datetime'): string
    {
        return '' === $time
            ? self::_none()
            : \Initiator::e(FOGBase::formatTime($time, FOGBase::displayFormat($format)));
    }

    /**
     * The label of a known value.
     *
     * @param array<int|string, string> $labels the labels by value
     * @param string                    $value  the value, or ''
     *
     * @return string
     */
    private static function _label(array $labels, string $value): string
    {
        return $labels[$value] ?? self::_none();
    }

    /**
     * What the page shows for a value it does not have.
     *
     * @return string
     */
    private static function _none(): string
    {
        return '<span class="text-body-secondary">' . _('No information') . '</span>';
    }

    /**
     * A value that is a string of the given form.
     *
     * @param string $pattern the form
     * @param mixed  $value   the value from the file
     *
     * @return string '' for any other value
     */
    private static function _match(string $pattern, $value): string
    {
        return is_string($value) && preg_match($pattern, $value) ? $value : '';
    }

    /**
     * A value that is a real date in the form the updater writes.
     *
     * @param mixed $value the value from the file
     *
     * @return string '' for any other value
     */
    private static function _date($value): string
    {
        $date = self::_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $date, new \DateTimeZone('UTC'));
        // createFromFormat() turns February 30 into March 2.
        return false !== $parsed && $parsed->format('Y-m-d\TH:i:s\Z') === $date ? $date : '';
    }
}
