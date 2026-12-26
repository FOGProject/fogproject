<?php
/**
 * Reports the marked shares of this machine, and turns one on or off (#3818).
 *
 * PHP version 7.4+
 *
 * @category NodeShareWorker
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Service;

use FOG\Net\NodeShares;

/**
 * One pass over the shares that root marked on this machine with
 * bin/fog-share --web (ADR 0068). FOGScheduler starts it as root in a process
 * of its own (packages/service/FOGTaskScheduler/nodeshares.php).
 *
 * It lists the shares, sends the full list to the main server, and gets the
 * wishes of an administrator back. A wish is a name, a rev, and on or off. It
 * is only used to look up a share in the list of this machine: the name and
 * the rev of a command come from that list. After a command it reports again,
 * and the answer to that report is the next work.
 *
 * It runs one file, bin/fog-share in the program folder of FOG, with an
 * argument array and a fixed environment. The setting FOG_git_path is never
 * read: the web user can change it.
 *
 * Any doubt ends the pass with no command: no list, a list with a wrong form,
 * no answer from the main server, a script that others can write, or a
 * fog-share that still runs. An answer with more wishes than shares is ignored.
 *
 * @category NodeShareWorker
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NodeShareWorker
{
    /**
     * Held by the one worker that runs, and its memory between two passes.
     * Only root can open it, so no other user can take the lock.
     *
     * @var string
     */
    const LOCK_FILE = '/run/fog-nodeshares.lock';
    /**
     * The lock that bin/fog-share holds while it changes a share. The worker
     * gives the script no FOG_SHARE_LOCK, so it is always this file.
     *
     * @var string
     */
    const SHARE_LOCK_FILE = '/run/fog-share.lock';
    /**
     * The seconds that "list" can take.
     *
     * @var int
     */
    const LIST_SECONDS = 60;
    /**
     * The seconds that "on" and "off" can take. "on" looks at every file of
     * the folder.
     *
     * @var int
     */
    const SWITCH_SECONDS = 300;
    /**
     * The seconds between the request to stop and the kill. The script ends
     * a change that it has begun first.
     *
     * @var int
     */
    const GRACE_SECONDS = 30;
    /**
     * The most bytes that are kept of each output of the script.
     *
     * @var int
     */
    const MAX_OUTPUT = 4194304;
    /**
     * The seconds between two log lines with the same text about a pass that
     * could not do its work.
     *
     * @var int
     */
    const LOG_EVERY = 3600;
    /**
     * The seconds after which an empty list is sent again, when the main
     * server did not take it.
     *
     * @var int
     */
    const EMPTY_RETRY = 3600;
    /**
     * How often "off" is tried after an "on" that took too long.
     *
     * @var int
     */
    const TAKE_BACK_TRIES = 3;
    /**
     * The most lines of one command that go to the log.
     *
     * @var int
     */
    const LOG_LINES = 200;
    /**
     * The most bytes of each output that are looked at for those lines.
     *
     * @var int
     */
    const LOG_BYTES = 65536;
    /**
     * The most reads of one output between two looks at the clock. That is
     * more than a pipe holds, so nothing is lost at the end of the script.
     *
     * @var int
     */
    const MAX_READS = 128;
    /**
     * The seams, each with its production default (see _io()).
     *
     * @var array
     */
    private $_io;
    /**
     * The open lock file.
     *
     * @var resource|null
     */
    private $_lock = null;
    /**
     * The memory between two passes. empty: the service start for which the
     * empty list was sent. until: when it can be sent again. held: the main
     * server has shares of this machine. done: the commands whose result the
     * main server does not have yet (see _withFailures()). notes: when each
     * line was logged. locked: since when each pass found the lock of
     * fog-share held, 0 when the last one did not.
     *
     * @var array
     */
    private $_memory = ['empty' => '', 'until' => 0, 'held' => false, 'done' => [], 'notes' => [], 'locked' => 0];

    /**
     * Makes the worker of one pass.
     *
     * @param array $io Seams for a test: script, owner, lock, shareLock, now,
     *                  log, client, report, listSeconds, switchSeconds,
     *                  graceSeconds.
     */
    public function __construct(array $io = [])
    {
        $this->_io = $io + $this->_io();
    }

    /**
     * The production seams.
     *
     * @return array
     */
    private function _io(): array
    {
        return [
            'script' => rtrim(FOG_BASE_DIR, '/') . '/bin/fog-share',
            // The user ID that must own the script.
            'owner' => 0,
            'lock' => self::LOCK_FILE,
            'shareLock' => self::SHARE_LOCK_FILE,
            'listSeconds' => self::LIST_SECONDS,
            'switchSeconds' => self::SWITCH_SECONDS,
            'graceSeconds' => self::GRACE_SECONDS,
            'now' => function (): int {
                return time();
            },
            'log' => function (string $line): void {
                FOGService::outall(' * ' . $line);
            },
            // No ids: the main server acts for every record the key of this
            // node is bound to.
            'client' => function (callable $log): NodeReportClient {
                return new NodeReportClient([], ['log' => $log]);
            },
            // Sends the list. The wishes, or null when it was not taken.
            'report' => function (array $list): ?array {
                return $this->_send($list);
            },
        ];
    }

    /**
     * One pass, when no other worker runs.
     *
     * @param string $start Names the service start that this pass belongs to.
     *
     * @return void
     */
    public function run(string $start): void
    {
        if (!$this->_lock()) {
            return;
        }
        try {
            $this->_pass($start);
        } finally {
            fclose($this->_lock);
            $this->_lock = null;
        }
    }

    /**
     * The work of one pass, under the lock: report, do what is asked, and
     * report again, until nothing is asked.
     *
     * The list is sent once after each service start, an empty one too. After
     * that nothing is sent while the list is empty. When the last share of a
     * list goes, the empty list is sent one time more, so that the main
     * server does not keep the old rows. An empty list that was not taken is
     * sent again: on the next pass when the main server has shares of this
     * machine, else after EMPTY_RETRY.
     *
     * @param string $start Names the service start that this pass belongs to.
     *
     * @return void
     */
    private function _pass(string $start): void
    {
        $tried = [];
        do {
            // A worker that was killed can leave its "on" running. "list" says
            // off until that ends, and the main server would take this for the
            // end of an "off" that was asked for since.
            if ($this->_isShareLocked()) {
                return;
            }
            $shares = $this->_list();
            if (null === $shares) {
                return;
            }
            if (count($shares) < 1) {
                $now = (int)$this->_io['now']();
                if ($this->_memory['empty'] === $start && $now < $this->_memory['until']) {
                    return;
                }
                $taken = null !== $this->_report([]);
                $this->_memory['empty'] = $start;
                $this->_memory['held'] = $this->_memory['held'] && !$taken;
                $this->_memory['until'] = $taken
                    ? PHP_INT_MAX
                    : ($this->_memory['held'] ? 0 : $now + self::EMPTY_RETRY);
                $this->_memory['done'] = [];
                $this->_remember();
                return;
            }
            $wishes = $this->_report(self::_withFailures($shares, $this->_memory['done']));
            if (null === $wishes) {
                return;
            }
            $this->_memory['empty'] = '';
            $this->_memory['held'] = true;
            $this->_memory['done'] = [];
            $this->_remember();
            foreach (self::_next($this->_accepted($wishes, $shares), $tried) as $key => $want) {
                $tried["$want $key"] = true;
                $this->_memory['done'][$key] = [$want, $shares[$key]['rev'], $this->_switch($shares[$key], $want)];
                // Now, so that a main server that does not take the next
                // report gets the failure in a later pass.
                $this->_remember();
            }
        } while (count($this->_memory['done']) > 0);
    }

    /**
     * What to do before the next report: every "off", or else one "on".
     *
     * A command can take minutes, and an administrator can ask for "off" in
     * that time. So each "on" needs an answer that is newer than the last
     * command. A wish that was tried in this pass waits for the next pass, so
     * a pass always ends.
     *
     * @param string[] $wishes on or off, by the lower case name.
     * @param bool[]   $tried  What was tried in this pass, by "want name".
     *
     * @return string[]
     */
    private static function _next(array $wishes, array $tried): array
    {
        foreach ($wishes as $key => $want) {
            if (isset($tried["$want $key"])) {
                unset($wishes[$key]);
            }
        }
        $off = array_filter(
            $wishes,
            static function (string $want): bool {
                return 'off' === $want;
            }
        );
        return count($off) > 0 ? $off : array_slice($wishes, 0, 1, true);
    }

    /**
     * Takes the lock, without a wait, and reads the memory. `e` closes the
     * file in the script that this starts, so a process that the script
     * leaves behind does not hold the lock.
     *
     * @return bool false when another worker runs, or without a lock file
     */
    private function _lock(): bool
    {
        $mask = umask(0077);
        $file = @fopen((string)$this->_io['lock'], 'c+e');
        umask($mask);
        if (false === $file) {
            // On every pass, not once an hour: the memory is in this file.
            $this->_io['log'](_('The shares of this machine are not reported: the lock file cannot be opened.'));
            return false;
        }
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);
            return false;
        }
        $this->_lock = $file;
        $memory = json_decode((string)stream_get_contents($file), true);
        if (is_array($memory) && is_string($memory['empty'] ?? null) && is_int($memory['until'] ?? null)
            && is_bool($memory['held'] ?? null) && is_array($memory['done'] ?? null)
            && is_array($memory['notes'] ?? null) && is_int($memory['locked'] ?? null)
        ) {
            $this->_memory = $memory;
        }
        return true;
    }

    /**
     * Does a fog-share change a share now, or can that not be told?
     *
     * It asks without a wait and lets go at once. fog-share tries again each
     * second, so this does not stop one that starts now. The file is opened to
     * read, so none is made: without the file no fog-share holds it. Only a
     * plain file is opened, and never through a link.
     *
     * A change takes minutes at most. A lock that is held for more than
     * LOG_EVERY is logged, because the page then sends the administrator to
     * the log.
     *
     * @return bool true when the pass must not go on
     */
    private function _isShareLocked(): bool
    {
        $path = (string)$this->_io['shareLock'];
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (false === $stat) {
            $this->_lockedSince(0);
            return false;
        }
        // n: no wait for the other end, if a pipe took the place of the file.
        $file = 0100000 === ($stat['mode'] & 0170000) ? @fopen($path, 'ren') : false;
        $opened = false === $file ? false : fstat($file);
        $held = 0;
        $free = false !== $opened
            && [$opened['dev'], $opened['ino']] === [$stat['dev'], $stat['ino']]
            && flock($file, LOCK_SH | LOCK_NB, $held);
        if (false !== $file) {
            fclose($file);
        }
        if ($free) {
            $this->_lockedSince(0);
        } elseif (1 !== $held) {
            $this->_note(_('The shares of this machine are not reported: the lock file of fog-share cannot be checked.'));
        } else {
            $now = (int)$this->_io['now']();
            $since = $this->_memory['locked'];
            // A clock that was set back starts the hour again.
            if ($since < 1 || $since > $now) {
                $this->_lockedSince($now);
            } elseif ($now - $since > self::LOG_EVERY) {
                $this->_note(_('The shares of this machine are not reported: a fog-share has held its lock for more than an hour.'));
            }
        }
        return !$free;
    }

    /**
     * Remembers since when the lock of fog-share is held.
     *
     * @param int $time The time, 0 when it is not held.
     *
     * @return void
     */
    private function _lockedSince(int $time): void
    {
        if ($this->_memory['locked'] !== $time) {
            $this->_memory['locked'] = $time;
            $this->_remember();
        }
    }

    /**
     * Writes the memory into the lock file.
     *
     * @return void
     */
    private function _remember(): void
    {
        if (null === $this->_lock) {
            return;
        }
        rewind($this->_lock);
        ftruncate($this->_lock, 0);
        fwrite($this->_lock, (string)json_encode($this->_memory));
        fflush($this->_lock);
    }

    /**
     * Logs why a pass could not do its work, at most once an hour for each
     * distinct line. A pass runs every minute, in a new process.
     *
     * @param string $line What happened.
     *
     * @return void
     */
    private function _note(string $line): void
    {
        $now = (int)$this->_io['now']();
        $this->_memory['notes'] = array_filter(
            $this->_memory['notes'],
            static function ($time) use ($now): bool {
                return is_int($time) && $time <= $now && $now - $time < self::LOG_EVERY;
            }
        );
        $key = sha1($line);
        if (isset($this->_memory['notes'][$key])) {
            return;
        }
        $this->_memory['notes'][$key] = $now;
        $this->_remember();
        $this->_io['log']($line);
    }

    /**
     * Sends the list to the store of the main server. The main server calls
     * the store itself.
     *
     * @param array[] $list The shares.
     *
     * @return array|null The wishes, or null when the list was not taken
     */
    private function _send(array $list): ?array
    {
        if (!NodeWrites::active()) {
            $own = FOGService::ownNodeIDs();
            if (count($own) < 1 && count($list) > 0) {
                $this->_note(
                    _('The shares of this server are not shown: no enabled storage node has an address of this server.')
                );
            }
            // The shares of a record that was disabled move to an enabled one.
            $homes = NodeShares::homes();
            $others = count($homes) > 0 ? FOGService::ownNodeIDs(['id' => $homes, 'isEnabled' => 0]) : [];
            return NodeShares::store($own, $list, $others, true);
        }
        $client = $this->_io['client'](
            function (string $line): void {
                // The line can hold text of the main server.
                $this->_note(self::_oneLine($line));
            }
        );
        $results = $client->send([['op' => 'shares', 'shares' => $list]]);
        $wishes = !empty($results[0]['ok']) ? ($results[0]['wishes'] ?? null) : null;
        return is_array($wishes) ? $wishes : null;
    }

    /**
     * Sends the list, and turns every failure into "not taken".
     *
     * There is one wish at most for each share. An answer with more is not
     * from a sound main server, and a log line for each wish would fill the
     * log. So all of it is ignored, with one line.
     *
     * @param array[] $shares The shares, by the lower case name.
     *
     * @return array|null The wishes, or null
     */
    private function _report(array $shares): ?array
    {
        try {
            $wishes = $this->_io['report'](array_values($shares));
            if (null !== $wishes && count($wishes) > count($shares)) {
                $this->_note(_('The answer of the main server is ignored: it asks for more than the shares of this machine.'));
                return [];
            }
            return $wishes;
        } catch (\Throwable $error) {
            $this->_note(
                sprintf(_('The shares of this machine could not be stored: %s'), self::_oneLine($error->getMessage()))
            );
            return null;
        }
    }

    /**
     * The marked shares of this machine.
     *
     * @return array[]|null By the lower case name; null when there is no
     *                      list to trust
     */
    private function _list(): ?array
    {
        $got = $this->_call(['list', '--json'], (int)$this->_io['listSeconds']);
        if (null === $got) {
            return null;
        }
        // The exit code is 1 when a definition is damaged. fog-share leaves
        // that share out, and it cannot turn it on or off. The others are
        // still reported, so one damaged file does not stop an "off" for them.
        if ('' !== $got['errors']) {
            $this->_note(self::_oneLine($got['errors']));
        }
        $all = $got['timedOut'] || $got['cut'] ? null : json_decode($got['output'], true);
        $marked = [];
        foreach (is_array($all) ? $all : [null] as $share) {
            if (!is_array($share) || !is_bool($share['marked'] ?? null)) {
                $this->_note(_('The shares of this machine are not reported: fog-share gave no usable list.'));
                return null;
            }
            if ($share['marked']) {
                $marked[] = array_intersect_key($share, array_flip(NodeShares::FIELDS));
            }
        }
        if (count($marked) > NodeShares::MAX_SHARES) {
            $this->_note(
                sprintf(
                    _('The shares of this machine are not reported: more than %d shares are marked for the web page.'),
                    NodeShares::MAX_SHARES
                )
            );
            return null;
        }
        $shares = NodeShares::parse($marked);
        if (null === $shares) {
            $this->_note(_('The shares of this machine are not reported: fog-share gave no usable list.'));
        }
        return $shares;
    }

    /**
     * The wishes that this machine acts on: each names a share of its own
     * list, with the rev that the share has there. Any other is logged and
     * dropped. When the answer has both for one share, "off" counts.
     *
     * @param array   $wishes The answer of the main server.
     * @param array[] $shares The own list, by the lower case name.
     *
     * @return string[] on or off, by the lower case name
     */
    private function _accepted(array $wishes, array $shares): array
    {
        $accepted = [];
        foreach ($wishes as $wish) {
            $name = is_array($wish) ? ($wish['name'] ?? null) : null;
            $share = is_string($name) ? ($shares[strtolower($name)] ?? null) : null;
            if (null === $share
                || $share['name'] !== $name
                || $share['rev'] !== ($wish['rev'] ?? null)
                || !in_array($wish['want'] ?? null, NodeShares::WANTS, true)
            ) {
                $this->_note(
                    sprintf(
                        _('A request of the main server is ignored, because it does not fit a marked share here: %s'),
                        self::_oneLine((string)json_encode($wish))
                    )
                );
                continue;
            }
            $key = strtolower($name);
            if ('off' !== ($accepted[$key] ?? null)) {
                $accepted[$key] = $wish['want'];
            }
        }
        return $accepted;
    }

    /**
     * Turns one share on or off.
     *
     * An "on" that took too long is taken back: nobody waits for it any more,
     * and it must not open a folder later.
     *
     * @param array  $share The share, from the own list.
     * @param string $want  on or off.
     *
     * @return string A short reason for a failure, '' for none. It names no
     *                file, because the page shows it.
     */
    private function _switch(array $share, string $want): string
    {
        $this->_io['log'](
            sprintf(
                'on' === $want
                    ? _('The main server asks to turn the share %s on.')
                    : _('The main server asks to turn the share %s off.'),
                $share['name']
            )
        );
        $got = $this->_change($share, $want);
        if (null === $got) {
            return _('The node cannot use its command fog-share. The log of FOGScheduler on the node says why.');
        }
        if ($got['timedOut']) {
            return 'on' !== $want || $this->_takeBack($share)
                ? _('The command took too long on the node and was stopped.')
                : _('The command took too long on the node, and the share could not be turned off again. Turn it off here.');
        }
        return 0 === $got['code']
            ? ''
            : _('The command failed on the node. The log of FOGScheduler on the node says why.');
    }

    /**
     * Turns a share off after an "on" that took too long. A failure is tried
     * again, because another fog-share can hold the lock of the script. An
     * "off" that takes too long is not: every other "off" would wait for it.
     *
     * @param array $share The share, from the own list.
     *
     * @return bool false when the share can still be on
     */
    private function _takeBack(array $share): bool
    {
        for ($i = 0; $i < self::TAKE_BACK_TRIES; $i++) {
            $this->_io['log'](
                sprintf(_('Turning the share %s on took too long. FOG turns it off again.'), $share['name'])
            );
            $got = $this->_change($share, 'off');
            if (null === $got || $got['timedOut']) {
                break;
            }
            if (0 === $got['code']) {
                return true;
            }
        }
        $this->_io['log'](sprintf(_('The share %s could not be turned off again.'), $share['name']));
        return false;
    }

    /**
     * Runs "on" or "off" for one share, and logs the last LOG_LINES lines that
     * the script says. A script that prints without end must not push the rest
     * of the log out.
     *
     * @param array  $share The share, from the own list.
     * @param string $want  on or off.
     *
     * @return array|null as _call()
     */
    private function _change(array $share, string $want): ?array
    {
        $got = $this->_call([$want, $share['name'], '--if-rev', $share['rev']], (int)$this->_io['switchSeconds']);
        // The end of each output only. Millions of lines in an array would end
        // this process, and then nothing takes an "on" back.
        $lines = null === $got ? [] : array_filter(
            explode("\n", substr($got['output'], -self::LOG_BYTES) . "\n" . substr($got['errors'], -self::LOG_BYTES)),
            static function (string $line): bool {
                return '' !== trim($line);
            }
        );
        if (null !== $got
            && (count($lines) > self::LOG_LINES
            || max(strlen($got['output']), strlen($got['errors'])) > self::LOG_BYTES)
        ) {
            $this->_io['log'](_('fog-share said more than is logged. These are the last lines.'));
        }
        foreach (array_slice($lines, -self::LOG_LINES) as $line) {
            $this->_io['log']('fog-share: ' . self::_oneLine($line));
        }
        return $got;
    }

    /**
     * Adds the failures to the list of the next report. A share that has
     * another rev by now was changed by root: it carries no failure.
     *
     * @param array[] $shares The new list, by the lower case name.
     * @param array[] $done   By the lower case name: what was asked, the rev
     *                        and the reason of a failure.
     *
     * @return array[]
     */
    private static function _withFailures(array $shares, array $done): array
    {
        foreach ($done as $key => list($want, $rev, $reason)) {
            if (!isset($shares[$key]) || $shares[$key]['rev'] !== $rev
                || ('' === $reason && $shares[$key]['state'] === $want)
            ) {
                continue;
            }
            $shares[$key]['failed'] = $want;
            $shares[$key]['message'] = mb_substr(
                '' !== $reason ? $reason : _('The command ended, but the share does not have the state that was asked for.'),
                0,
                NodeShares::MAX_MESSAGE
            );
        }
        return $shares;
    }

    /**
     * Why the script must not run, '' when it can.
     *
     * @return string
     */
    private function _refused(): string
    {
        $stat = @lstat((string)$this->_io['script']);
        if (false === $stat) {
            return _('The shares of this machine are not reported: bin/fog-share is missing in the program folder of FOG.');
        }
        if (0100000 !== ($stat['mode'] & 0170000)
            || $stat['uid'] !== $this->_io['owner']
            || 0 !== ($stat['mode'] & 0022)
            || 0 === ($stat['mode'] & 0100)
        ) {
            return _(
                'The shares of this machine are not reported: bin/fog-share must be a file, not a link, '
                . 'that belongs to root and that only root can write.'
            );
        }
        return '';
    }

    /**
     * Runs the script. An argument array, so no shell reads it, no input, and
     * a fixed environment. It leads a process group of its own. After the
     * time limit the group is asked to stop, and then killed.
     *
     * @param string[] $args    The arguments.
     * @param int      $seconds The time limit.
     *
     * @return array|null code, output, errors, timedOut and cut (there was
     *                    more output than is kept); null when it did not run
     */
    private function _call(array $args, int $seconds): ?array
    {
        $refused = $this->_refused();
        $setsid = array_filter(NetworkServiceRunner::SETSID_PATHS, 'is_executable');
        if ('' === $refused && count($setsid) < 1) {
            $refused = _('The shares of this machine are not reported: the command setsid is missing. Install util-linux.');
        }
        $process = '' !== $refused ? false : @proc_open(
            array_merge([reset($setsid), (string)$this->_io['script']], $args),
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            '/',
            ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C']
        );
        if (!is_resource($process)) {
            $this->_note('' !== $refused ? $refused : _('The command fog-share could not be started.'));
            return null;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $text = [1 => '', 2 => ''];
        $cut = false;
        $read = static function () use ($pipes, &$text, &$cut): void {
            foreach ([1, 2] as $n) {
                for ($i = 0; $i < self::MAX_READS; $i++) {
                    $chunk = fread($pipes[$n], 8192);
                    if (!is_string($chunk) || '' === $chunk) {
                        break;
                    }
                    $room = self::MAX_OUTPUT - strlen($text[$n]);
                    $cut = $cut || strlen($chunk) > $room;
                    $text[$n] .= substr($chunk, 0, $room);
                }
            }
        };
        $deadline = microtime(true) + $seconds;
        // TERM, then KILL.
        $signals = [15, 9];
        while (true) {
            // The state first, then the output: all that the script wrote
            // before its end is read.
            $status = proc_get_status($process);
            $read();
            if (!$status['running']) {
                break;
            }
            if (count($signals) > 0 && microtime(true) >= $deadline) {
                posix_kill(-(int)$status['pid'], array_shift($signals));
                $deadline = microtime(true) + (int)$this->_io['graceSeconds'];
            }
            usleep(50000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return [
            'code' => (int)$status['exitcode'],
            'output' => $text[1],
            'errors' => trim($text[2]),
            'timedOut' => count($signals) < 2,
            'cut' => $cut,
        ];
    }

    /**
     * Text that is safe in one line of the log.
     *
     * @param string $text Any text.
     *
     * @return string At most 1000 characters
     */
    private static function _oneLine(string $text): string
    {
        return substr((string)preg_replace('/[^\x20-\x7e]+/', ' ', $text), 0, 1000);
    }
}
