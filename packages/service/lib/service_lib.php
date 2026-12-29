<?php
/**
 * Service library
 *
 * PHP version 7.4+
 *
 * @category Service_Lib
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\Plugin;
use FOG\Util\ServiceLog;

/**
 * Service library
 *
 * @category Service_Lib
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
// #917: every daemon entry point ran @error_reporting(0), so a fatal in a
// child produced no output anywhere -- the service simply stopped doing work
// while systemd still reported it active. Report real errors instead, but keep
// display_errors off so nothing lands on stdout, where systemd would duplicate
// it into the journal. E_DEPRECATED is masked because this 7.4-era codebase
// emits enough of it to bury anything actionable. This has to run before the
// require below so that loading base.inc.php is covered too; the log
// destination is set further down, once the configured path is known.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// #944: mysqlnd's read timeout defaults to 86400 -- a full day. If MySQL
// stops answering on an established connection (server hang, dropped session,
// a restart that leaves the socket half-open) the daemon blocks in read() for
// up to 24 hours. That happens here, during the require below, which is
// BEFORE Service_persist() forks -- so systemd reports the unit active with
// Tasks: 1, servicemaster.log stays empty because the first 'Start' line is
// written after the bootstrap, and only systemctl restart recovers it.
//
// PDO::ATTR_TIMEOUT is NOT the fix: under mysqlnd it maps to
// MYSQL_OPT_CONNECT_TIMEOUT and bounds only the TCP connect, which in this
// scenario succeeds -- measured still blocked at 40s with it set. This ini is
// the only knob that bounds the read, and it is PHP_INI_ALL so ini_set works.
//
// Set here rather than in PDODB::$_options on purpose. The web tier already
// has backstops (max_execution_time, php-fpm request_terminate_timeout) and a
// hung request surfaces an error to somebody; a hung daemon is invisible. A
// read deadline in the shared DB layer would bind every present and future
// caller to solve a problem only the daemons have. This file is required by
// all eight daemons and by nothing else.
//
// The value is hard-coded because the timeout exists in order to bound
// reading the database -- it cannot itself be read from a globalSetting. 300s
// is far above any real FOG daemon query and far below a day. When it trips,
// PDO raises 'MySQL server has gone away', which the supervisor logs and
// recovers from by re-forking (#917).
ini_set('mysqlnd.net_read_timeout', '300');
/*
 * A machine entry point: a daemon runs with no signed-in user and cannot
 * acquire one. Declared here rather than in each daemon because this file
 * is what every one of them requires -- see Authorization::_hasNoPrincipal()
 * for what it licenses and why the distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);
// A service that runs as root loads code only from a folder that nobody else can
// change (#3929, ADR 0069). It never falls back to the web folder, which belongs
// to the web server user. systemd or OpenRC starts it again, so it runs as soon
// as the installer has built the folder.
$service_code_fault = Service_root_code_fault(WEBROOT);
if ('' !== $service_code_fault) {
    Service_refuse_code($service_code_fault);
}
require WEBROOT.'/commons/base.inc.php';
// The setting names a file, never a path, and a root daemon writes only to a
// real file in a folder of root (#3924, ServiceLog).
$service_logname = FOGCore::getSetting('SERVICEMASTERLOGFILENAME');
$service_logpath = sprintf(
    '/%s/%s',
    trim(FOGCore::getSetting('SERVICE_LOG_PATH'), '/'),
    ServiceLog::fileName('SERVICEMASTERLOGFILENAME', $service_logname)
);
$service_log_refused = is_file($service_logpath) && !ServiceLog::isSafe($service_logpath) ?
    $service_logpath :
    '';
if (!is_file($service_logpath) || '' !== $service_log_refused) {
    $service_logpath = FOG_LOG_DIR . DS . 'servicemaster.log';
}
$service_sleep_time = (int)FOGCore::getSetting('SERVICESLEEPTIME');
if (!$service_sleep_time) {
    $service_sleep_time = 10;
}
$service_child_pid = 0;
// Tag used on error-log lines. The entry point sets $service_name only after
// this file is required, and errors can happen before that, so fall back to
// the script name and let Service_persist() refine it once it knows.
$service_name_tag = basename(isset($argv[0]) ? $argv[0] : 'FOGService');
// Now that the configured path is resolved, send PHP's own error output to
// the same file the service writes to, so there is one place to look. PHP opens
// that path itself and follows a link, so a path that is not safe is not given
// to it: the output then goes to stderr, which is the journal.
ini_set('error_log', ServiceLog::isSafe($service_logpath) ? $service_logpath : '');
// The plugins are loaded once, at the start. A daemon that starts without
// them runs without their hooks until somebody restarts it (#3909). So it
// ends, and systemd or OpenRC starts it again, as when there is no database.
if (FOGCore::$pluginsUnread) {
    error_log($service_name_tag . ': the list of plugins could not be read. Exiting to start again.');
    exit(1);
}
$service_log_shown = ini_get('error_log') ?: 'stderr';
if (!ServiceLog::isFileName($service_logname)) {
    error_log(
        $service_name_tag . ': SERVICEMASTERLOGFILENAME is not a plain file name. The log is '
        . $service_log_shown . '.'
    );
}
if ('' !== $service_log_refused) {
    error_log(
        $service_name_tag . ': ' . $service_log_refused . ' is not used. It is a link, or its folder'
        . ' does not belong to root. The log is ' . $service_log_shown . '.'
    );
}
// A service of root loads an external plugin only from the copy that root
// approved (#3928). Which ones it does not load is said here, once for each
// start, and in the log that was chosen above.
foreach (Plugin::approvalNotices() as $service_notice) {
    error_log($service_name_tag . ': ' . $service_notice);
}
// PHP's own log line carries no pid and no service name, and all eight
// daemons share servicemaster.log -- so a fatal additionally gets an
// attributed line naming the daemon and the process that died. The overlap is
// deliberate: PHP's line has the file and line number, this one has identity.
register_shutdown_function('Service_Fatal_handler');
/**
 * Why a service must not load FOG's code from this folder, or '' (#3929).
 *
 * Only for root, and for a user that cannot be read. The folder, everything in
 * it and every folder above it must belong to root, and be closed for changes by
 * others. No link is followed. Initiator::_rootOnlyFault() has the same rule for
 * a plugin, but it is a part of the code that is checked here.
 *
 * The installer writes the number of files and folders into .fog-root-code, as
 * the last step. The web folder has no such file, so it is refused also when an
 * admin gave all of it to root.
 *
 * What passed can be changed only by root, so once for each start is enough.
 *
 * @param string $dir the folder
 *
 * @return string
 */
function Service_root_code_fault($dir)
{
    if (function_exists('posix_geteuid') && 0 !== posix_geteuid()) {
        return '';
    }
    $dir = rtrim((string)$dir, '/');
    if ('/' !== substr($dir, 0, 1)) {
        return 'the folder of the code is not set';
    }
    $fault = static function ($path) {
        $stat = @lstat($path);
        if (false === $stat) {
            return $path . ' is missing';
        }
        $type = $stat['mode'] & 0170000;
        if (0100000 !== $type && 0040000 !== $type) {
            return $path . ' is a link or a special file';
        }
        if (0 !== $stat['uid']) {
            return $path . ' does not belong to root';
        }
        return 0 === ($stat['mode'] & 0022) ? '' : $path . ' can be changed by another user';
    };
    clearstatcache();
    $path = $dir;
    do {
        $found = $fault($path);
        if ('' !== $found) {
            return $found;
        }
        $below = $path;
        $path = dirname($path);
    } while ($path !== $below);
    $marker = $dir . '/.fog-root-code';
    $expected = is_file($marker) ? (int)@file_get_contents($marker) : 0;
    if ($expected < 1) {
        return $dir . ' is not a complete copy of the code';
    }
    $count = 0;
    $todo = [$dir];
    while ($todo) {
        $path = array_pop($todo);
        $found = $fault($path);
        if ('' !== $found) {
            return $found;
        }
        $count += $path === $marker ? 0 : 1;
        if (!is_dir($path)) {
            continue;
        }
        $entries = @scandir($path);
        if (false === $entries) {
            return $path . ' cannot be read';
        }
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $todo[] = $path . '/' . $entry;
        }
    }
    return $count < $expected ? $dir . ' is not complete: a part of the code is gone' : '';
}
/**
 * Ends a service that must not load its code, with one line that says why.
 *
 * FOG's own log needs the code, so the line goes to stderr, which systemd puts
 * in the journal. OpenRC and the init scripts drop stderr, so there it goes to
 * the system log too.
 *
 * @param string $fault the reason, from Service_root_code_fault()
 *
 * @return void
 */
function Service_refuse_code($fault)
{
    $line = sprintf(
        '%s: not started. %s. This service runs as root, and loads FOG code only from a folder'
        . ' that nobody else can change. To build it again, run the FOG installer: bin/installfog.sh',
        basename($_SERVER['argv'][0] ?? 'FOGService'),
        // A name of a file goes into the log, and one line stays one line.
        preg_replace('#[^\x20-\x7e]#', '?', $fault)
    );
    fwrite(STDERR, $line . PHP_EOL);
    if (!is_dir('/run/systemd/system')) {
        syslog(LOG_ERR, $line);
    }
    exit(1);
}
/**
 * Sends the service log messages
 *
 * @param string $logpath the path to log
 * @param string $name    the name of the service
 * @param string $msg     the message to log
 *
 * @return void
 */
function Service_Log_message($logpath, $name, $msg)
{
    // The supervisor closes its connection before every fork (#1930), but
    // formatting the time below can still read a setting -- the log gate
    // behind it, once the cache entry is past its TTL. On a closed link that
    // read failed and spilled warnings into this log (GH-1994). Reopen it;
    // a no-op when connected, and Service_persist() closes it again before
    // the next fork, so no child inherits it.
    DatabaseManager::getLink();
    // The storage time zone, as FOGService::getDateTime() writes it: the Log
    // Viewer reads every service log in that zone. formatTime() gives the
    // display zone (#4319).
    $msg = sprintf(
        "[%s] %s %s\n",
        FOGCore::niceDate()->format('m-d-y g:i:s a'),
        $name,
        $msg
    );
    // An unwritable log path used to be fatal: fopen() returns false and on
    // PHP 8 fwrite(false, ...) throws an uncaught TypeError, killing the
    // daemon from inside the very routine meant to explain what went wrong --
    // and under the old @error_reporting(0) it died without a word (#917).
    // Fall back to error_log() so a bad path degrades to journald instead.
    if (!ServiceLog::append($logpath, $msg)) {
        // The error_log path can be the same file, and PHP follows a link
        // that came there after the start.
        if (!ServiceLog::isSafe(ini_get('error_log'))) {
            ini_set('error_log', '');
        }
        error_log(rtrim($msg));
    }
}
/**
 * Records a fatal error against the daemon and process it killed.
 *
 * Runs on every shutdown; only a fatal produces output, so a clean exit
 * stays silent. See the register_shutdown_function() call above for why
 * this exists alongside PHP's own error_log line (#917).
 *
 * @return void
 */
function Service_Fatal_handler()
{
    global $service_logpath;
    global $service_name_tag;
    $error = error_get_last();
    if (!$error) {
        return;
    }
    $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
    if (!($error['type'] & $fatal)) {
        return;
    }
    Service_Log_message(
        $service_logpath,
        $service_name_tag,
        '('.posix_getpid().') died on a fatal error: '
        . $error['message']
        . ' in ' . $error['file'] . ' on line ' . $error['line'] . '.'
    );
}
declare (ticks = 1);
/**
 * Signal handler
 *
 * @param mixed $signo the signal number
 *
 * @return void
 */
function Service_Signal_handler($signo)
{
    global $service_child_pid;
    global $service_logpath;
    Service_Log_message(
        $service_logpath,
        'Service_Signal_handler',
        '('.posix_getpid().") received signal $signo."
    );
    if ($service_child_pid > 0) {
        Service_Log_message(
            $service_logpath,
            'Service_Signal_handler',
            '('.posix_getpid().") killing child ($service_child_pid)."
        );
        posix_kill($service_child_pid, SIGTERM);
        $service_child_pid = 0;
    }
    Service_Log_message(
        $service_logpath,
        'Service_Signal_handler',
        '('.posix_getpid().') exiting.'
    );
    exit(0);
}
/**
 * Registers signal handler
 *
 * @return void
 */
function Service_Register_Signal_handler()
{
    // SIGCHLD is deliberately left at its default disposition. Setting it
    // to SIG_IGN makes the kernel auto-reap children, which is mutually
    // exclusive with the pcntl_waitpid() call in Service_persist(): the
    // child is collected before we can wait on it, so waitpid() only ever
    // returns -1/ECHILD and the re-fork path below it is dead code (#917).
    // Zombies are prevented here by that waitpid(), not by ignoring SIGCHLD.
    pcntl_signal(SIGHUP, 'Service_Signal_handler');
    pcntl_signal(SIGINT, 'Service_Signal_handler');
    pcntl_signal(SIGQUIT, 'Service_Signal_handler');
    pcntl_signal(SIGTERM, 'Service_Signal_handler');
}
/**
 * Unregisters signal handler
 *
 * @return void
 */
function Service_Unregister_Signal_handler()
{
    pcntl_signal(SIGCHLD, SIG_DFL);
    pcntl_signal(SIGHUP, SIG_DFL);
    pcntl_signal(SIGINT, SIG_DFL);
    pcntl_signal(SIGQUIT, SIG_DFL);
    pcntl_signal(SIGTERM, SIG_DFL);
}
/**
 * Persists the service
 *
 * @param string $service_name the service to persist
 *
 * @return void
 */
function Service_persist($service_name)
{
    global $service_logpath;
    global $service_child_pid;
    global $service_sleep_time;
    global $service_name_tag;
    $service_child_pid = 0;
    $service_name_tag = $service_name;
    Service_Log_message($service_logpath, $service_name, 'Start');
    Service_Register_Signal_handler();
    for (;;) {
        // #1930: a forked child inherits the supervisor's MySQL socket, and
        // so does every replacement forked after it. A child that dies in the
        // middle of a result leaves unread packets on that socket; the next
        // child then reads them as replies to its own queries ("Packets out
        // of order", prepare() returns false). A child that exits cleanly
        // sends COM_QUIT on it instead, and the next one starts on a closed
        // connection. So close it here. The supervisor makes no more queries,
        // and each child opens its own connection below.
        PDODB::disconnect();
        $service_child_pid = pcntl_fork();
        if ($service_child_pid < 0) {
            Service_Log_message(
                $service_logpath,
                $service_name,
                'Unable to fork child process.'
            );
            exit(1);
        } elseif ($service_child_pid > 0) {
            Service_Log_message(
                $service_logpath,
                $service_name,
                "forked child process ($service_child_pid)."
            );
            // That log line reopened the link (GH-1994). Close it again:
            // the supervisor waits here for the child's whole life, and
            // an idle connection per supervisor helped fill the main
            // server's max_connections from every storage node (forum
            // 18345). The next log line reopens it when it needs one.
            PDODB::disconnect();
            while (true) {
                $status = 0;
                $reaped_pid = pcntl_waitpid(
                    $service_child_pid,
                    $status,
                    WNOHANG
                );
                if ($reaped_pid == 0) {
                    sleep($service_sleep_time);
                } elseif ($reaped_pid > 0) {
                    break;
                } else {
                    // The child is unwaitable -- in practice ECHILD, meaning
                    // it is already gone and its status was collected by
                    // somebody else. That is a reason to fork a replacement,
                    // not to kill the supervisor; exiting here is what left a
                    // dying child with no log line and no restart (#917).
                    Service_Log_message(
                        $service_logpath,
                        $service_name,
                        "cannot wait on child process ($service_child_pid): "
                        . pcntl_strerror(pcntl_get_last_error())
                        . '. Assuming it is gone and re-forking.'
                    );
                    break;
                }
            }
            // $status only carries a real wait status when we actually
            // reaped; on the ECHILD break above it is still 0 and would
            // otherwise be misreported as a clean "exited with code 0".
            if ($reaped_pid > 0) {
                if (pcntl_wifexited($status)) {
                    $code = pcntl_wexitstatus($status);
                    Service_Log_message(
                        $service_logpath,
                        $service_name,
                        "child process ($service_child_pid) "
                        . "exited with code $code."
                    );
                } elseif (pcntl_wifsignaled($status)) {
                    $sigcode = pcntl_wtermsig($status);
                    Service_Log_message(
                        $service_logpath,
                        $service_name,
                        "child process ($service_child_pid) exited "
                        . "due to signal $sigcode."
                    );
                } else {
                    Service_Log_message(
                        $service_logpath,
                        $service_name,
                        "child process ($service_child_pid) "
                        . "stopped for unknown reason."
                    );
                }
            }
            $service_child_pid = 0;
        } elseif ($service_child_pid == 0) {
            Service_Unregister_Signal_handler();
            DatabaseManager::getLink();
            Service_Log_message(
                $service_logpath,
                $service_name,
                'child process ('.posix_getpid().') is running.'
            );
            return;
        }
        sleep($service_sleep_time);
    }
    Service_Log_message(
        $service_logpath,
        $service_name,
        'Parent process ('.posix_getpid().') reached end of loop.'
    );
    exit(0);
}
