<?php
/**
 * Log Viewer.
 *
 * PHP version 7.4+
 *
 * @category LogViewerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Router\Route;
use FOG\Service\SyncReplicator;
use FOG\Util\ServiceLog;

/**
 * Log Viewer.
 *
 * Its own node rather than a tab on the About/FOG Configuration page, so it
 * can sit in the sidebar under Logging beside Activity and the Audit Log --
 * the three read-only views of what this server has been doing. It was the
 * odd one out: the same question as those two, answered from a page about
 * kernels, PXE menus and settings.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `logviewer` onto the `settings` node -- exactly what `about` maps to -- so
 * everyone who could read the logs before still can and nobody new can.
 * Giving it a permission node of its own would have been a widening or a
 * narrowing depending on who holds what, and neither was asked for.
 *
 * @category LogViewerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LogViewerManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'logviewer';
    /**
     * Initializes the log viewer page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        // Honored rather than discarded. Every FOGPage takes a name and this
        // one ignored it, which is why static analysis called the parameter
        // unused -- a hook or a plugin constructing the page with a label
        // would silently get this one instead.
        $this->name = ('' !== trim((string)$name)) ? $name : _('Log Viewer');
        parent::__construct($this->name);
    }
    /**
     * Gets and displays log files.
     *
     * Variadic to match FOGPage::index(...$args) -- PHP rejects the
     * declaration outright otherwise, so the class does not load at all.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $StorageGroups = Route::getList('storagegroup');
        // Declared up front. It is filled per storage node in the loop below
        // and read by node name when the <option> list is built, so a server
        // with no enabled node reached that read with $ip never defined.
        // $files is the same: the closure below made it null.
        $ip = [];
        $files = [];

        // Log selector.
        $logtype = _('error');
        // The node is a PARAMETER, not a by-reference capture.
        //
        // It used to be captured with `use (&$StorageNode)` and assigned only
        // inside the loop below, which meant the closure dereferenced null on
        // any path reaching it first -- a hook, an empty group list, a future
        // edit -- for a bodyless 500 on the page whose whole job is showing
        // you what went wrong. That was a baselined `Cannot access property
        // $name on null`, carried unfixed for as long as the baseline has
        // existed.
        //
        // Guarding the capture does not work: a by-ref use is exactly what
        // static analysis cannot follow, so it narrows the variable to null
        // and then calls the guard itself dead code. Passing it in removes
        // the question -- the closure cannot be called without a node, and
        // the analyzer can see that.
        //
        // Left untyped on purpose. A StorageNode hint reads better but makes
        // the analyzer resolve the class and then reject every field access
        // on it: FOGController serves $databaseFields through __get, so
        // ->name is not a declared property and never will be. Untyped is
        // what the rest of the pages do with ORM objects.
        $logparse = function ($log, $StorageNode) use (
            &$files,
            &$logtype
        ) {
            $str = sprintf(
                _('%s %s log (%s)'),
                (
                    preg_match('#nginx#i', $log) ?
                    'NGINX' :
                    (
                        preg_match('#apache|httpd#', $log) ?
                        'Apache' :
                        (
                            preg_match('#fpm#i', $log) ?
                            'PHP-FPM' :
                            ''
                        )
                    )
                ),
                $logtype,
                basename($log)
            );
            $files[$StorageNode->name][_($str)] = $log;
        };
        foreach ($StorageGroups as &$StorageGroup) {
            if (count($StorageGroup->enablednodes ?: []) < 1) {
                continue;
            }
            $StorageNode = $StorageGroup->masternode;
            // logfiles() ends the request for a hidden node, and the page with it.
            if (!Authorization::objectInScope('storagenode', (int)$StorageNode->id)) {
                continue;
            }
            Route::logfiles($StorageNode->id);
            $fogfiles = json_decode(
                Route::getData(),
                true
            );
            try {
                $apacheerrlog = preg_grep(
                    '#(error[\_|\.]log$)#i',
                    $fogfiles
                );
                $apacheacclog = preg_grep(
                    '#(access[\_|\.]log$)#i',
                    $fogfiles
                );
                $multicastlog = self::_serviceLog($fogfiles, 'MULTICASTLOGFILENAME');
                $schedulerlog = self::_serviceLog($fogfiles, 'SCHEDULERLOGFILENAME');
                $imagesizelog = self::_serviceLog($fogfiles, 'IMAGESIZELOGFILENAME');
                $imageverifylog = self::_serviceLog($fogfiles, 'IMAGEVERIFYLOGFILENAME');
                $syncreplog = self::_serviceLog($fogfiles, 'SYNCREPLICATORLOGFILENAME');
                $snapinhashlog = self::_serviceLog($fogfiles, 'SNAPINHASHLOGFILENAME');
                $pinghostlog = self::_serviceLog($fogfiles, 'PINGHOSTLOGFILENAME');
                $netserviceslog = self::_serviceLog($fogfiles, 'FOGNETSERVICESLOGFILENAME');
                $filedeletequeuelog = self::_serviceLog($fogfiles, 'FILEDELETEQUEUELOGFILENAME');
                $pluginrunnerlog = self::_serviceLog($fogfiles, 'PLUGINRUNNERLOGFILENAME');
                $retentionrunnerlog = self::_serviceLog($fogfiles, 'RETENTIONRUNNERLOGFILENAME');
                $agentreleasesynclog = self::_serviceLog($fogfiles, 'AGENTRELEASESYNCLOGFILENAME');
                $webhooksenderlog = self::_serviceLog($fogfiles, 'WEBHOOKSENDERLOGFILENAME');
                $svcmasterlog = self::_serviceLog($fogfiles, 'SERVICEMASTERLOGFILENAME');
                // The image pass of FOGSyncReplicator names its transfer logs
                // after one shared constant (the transferLog descriptor key).
                $imgtransferlogs = self::_transferLogs(
                    $fogfiles,
                    SyncReplicator::IMAGE_TRANSFER_LOG
                );
                $synctransferlogs = self::_transferLogs(
                    $fogfiles,
                    ServiceLog::fileName(
                        'SYNCREPLICATORLOGFILENAME',
                        self::getSetting('SYNCREPLICATORLOGFILENAME')
                    )
                );
                $files[$StorageNode->name] = [
                    (
                        $svcmasterlog ?
                        _('Service Master') :
                        null
                    )=> (
                        $svcmasterlog ?
                        $svcmasterlog :
                        null
                    ),
                    (
                        $multicastlog ?
                        _('Multicast') :
                        null
                    ) => (
                        $multicastlog ?
                        $multicastlog :
                        null
                    ),
                    (
                        $schedulerlog ?
                        _('Scheduler') :
                        null
                    ) => (
                        $schedulerlog ?
                        $schedulerlog :
                        null
                    ),
                    (
                        $imagesizelog ?
                        _('Image Size') :
                        null
                    ) => (
                        $imagesizelog ?
                        $imagesizelog :
                        null
                    ),
                    (
                        $imageverifylog ?
                        _('Image Verify') :
                        null
                    ) => (
                        $imageverifylog ?
                        $imageverifylog :
                        null
                    ),
                    (
                        $syncreplog ?
                        _('Sync Path Replicator') :
                        null
                    ) => (
                        $syncreplog ?
                        $syncreplog :
                        null
                    ),
                    (
                        $snapinhashlog ?
                        _('Snapin Hash') :
                        null
                    ) => (
                        $snapinhashlog ?
                        $snapinhashlog :
                        null
                    ),
                    (
                        $pinghostlog ?
                        _('Ping Hosts') :
                        null
                    ) => (
                        $pinghostlog ?
                        $pinghostlog :
                        null
                    ),
                    (
                        $netserviceslog ?
                        _('Network Services') :
                        null
                    ) => (
                        $netserviceslog ?
                        $netserviceslog :
                        null
                    ),
                    (
                        $filedeletequeuelog ?
                        _('File Delete Queue') :
                        null
                    ) => (
                        $filedeletequeuelog ?
                        $filedeletequeuelog :
                        null
                    ),
                    (
                        $pluginrunnerlog ?
                        _('Plugin Runner') :
                        null
                    ) => (
                        $pluginrunnerlog ?
                        $pluginrunnerlog :
                        null
                    ),
                    (
                        $retentionrunnerlog ?
                        _('Retention Runner') :
                        null
                    ) => (
                        $retentionrunnerlog ?
                        $retentionrunnerlog :
                        null
                    ),
                    (
                        $agentreleasesynclog ?
                        _('Agent Release Sync') :
                        null
                    ) => (
                        $agentreleasesynclog ?
                        $agentreleasesynclog :
                        null
                    ),
                    (
                        $webhooksenderlog ?
                        _('Webhook Sender') :
                        null
                    ) => (
                        $webhooksenderlog ?
                        $webhooksenderlog :
                        null
                    ),
                ];
                // foreach rather than array_map: the closure is called for
                // its side effect on $files and array_map's return was
                // discarded, so the map was only ever a loop wearing a hat --
                // and it cannot pass the node through.
                foreach ((array)$apacheerrlog as $log) {
                    $logparse($log, $StorageNode);
                }
                $logtype = _('access');
                foreach ((array)$apacheacclog as $log) {
                    $logparse($log, $StorageNode);
                }
                foreach ($imgtransferlogs as $str => $file) {
                    $str = sprintf(_('%s Image Transfer Log'), $str);
                    $files[$StorageNode->name][$str] = $file;
                }
                // The sync replicator runs sync paths and snapins, and its
                // log names start with the kind (#2336).
                foreach ($synctransferlogs as $str => $file) {
                    if (0 === strpos($str, 'snapin.')) {
                        $str = sprintf(
                            _('%s Snapin Transfer Log'),
                            substr($str, 7)
                        );
                    } else {
                        $str = sprintf(
                            _('%s Sync Path Transfer Log'),
                            preg_replace('#^syncpath\.#', '', $str)
                        );
                    }
                    $files[$StorageNode->name][$str] = $file;
                }
                $files[$StorageNode->name] += self::_faultLogs($fogfiles);
                $files[$StorageNode->name] = array_filter(
                    (array)$files[$StorageNode->name]
                );
            } catch (\Exception $e) {
                $files[$StorageNode->name] = [
                    $e->getMessage() => null,
                ];
            }
            $ip[$StorageNode->name] = $StorageNode->ip;
            self::$HookManager->processEvent(
                'LOG_VIEWER_HOOK',
                [
                    'files' => &$files,
                    'StorageNode' => &$StorageNode
                ]
            );
            unset($StorageGroup);
        }
        unset($StorageGroups);

        ob_start();
        echo '<select name="logtype" class="fog-select2" id="logToView">';
        foreach ($files as $nodename => &$filearray) {
            if (!$filearray) {
                continue;
            }
            // A group, so that a search in the list keeps the name of the
            // node above its logs (#4411).
            printf('<optgroup label="%s">', \Initiator::e($nodename));
            foreach ((array)$filearray as $value => &$file) {
                printf(
                    '<option value="%s||%s"%s>%s</option>',
                    \Initiator::e(base64_encode((string)($ip[$nodename] ?? ''))),
                    \Initiator::e($file),
                    (
                        isset($_POST['logtype']) && $value == $_POST['logtype'] ?
                        ' selected' :
                        ''
                    ),
                    \Initiator::e($value)
                );
                unset($file);
            }
            echo '</optgroup>';
            unset($filearray);
        }
        unset($files);
        echo '</select>';
        $logSelector = ob_get_clean();

        // Line Selector
        $vals = [
            10,
            25,
            50,
            100,
            250,
            500,
            1000
        ];
        ob_start();
        echo '<select name="n" class="form-control" id="linesToView">';
        foreach ((array)$vals as $i => &$value) {
            printf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e($value),
                (
                    $value == filter_input(
                        INPUT_POST,
                        'n',
                        FILTER_SANITIZE_NUMBER_INT
                    ) ?
                    ' selected' :
                    ''
                ),
                \Initiator::e($value)
            );
            unset($value);
        }
        unset($vals);
        echo '</select>';
        $lineSelector = ob_get_clean();

        $this->title = _('FOG Log Viewer');

        // One self-relabeling toggle, not a pause/resume pair -- pausing the
        // live tail destroys nothing so Pause never belonged on the left, and
        // only ever one of the two was pressable. Labels are the shared
        // "Pause/Resume Reload" pair so this button reads identically to the
        // task and multicast panes. Sole right-side button, so primary.
        $buttons = self::makeReloadToggle(
            'logreload-toggle',
            'btn btn-primary float-end'
        );

        echo self::makeFormTag(
            '',
            'logviewer-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '<hr/>';
        echo '<div class="col-sm-4">';
        echo self::makeLabel(
            'col-sm-3 col-form-label',
            'logToView',
            _('File')
        );
        echo $logSelector;
        echo '</div>';
        echo '<div class="col-sm-4">';
        echo self::makeLabel(
            'col-sm-3 col-form-label',
            'linesToView',
            _('Lines')
        );
        echo $lineSelector;
        echo '</div>';
        echo '<div class="col-sm-4">';
        echo self::makeLabel(
            'col-sm-3 col-form-label',
            'reverse',
            _('Reverse')
            . ' '
            . self::makeInput(
                '',
                'reverse',
                '',
                'checkbox',
                'reverse'
            )
        );
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body" id="logsGoHere">';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Picks a service's log out of a node's log file list.
     *
     * The name is the one the service uses (ServiceLog::fileName()), so a
     * setting that is not a plain file name still shows the log in use.
     *
     * @param array  $files   The node's log file paths.
     * @param string $setting The service's *LOGFILENAME setting.
     *
     * @return string|null The path, or null when the node has no such log.
     */
    private static function _serviceLog($files, $setting)
    {
        $name = ServiceLog::fileName($setting, self::getSetting($setting));
        $found = preg_grep('#(' . preg_quote($name, '#') . '$)#i', (array)$files);

        return array_shift($found);
    }
    /**
     * Picks the logs of FOGBase::logFault() out of a node's log file list:
     * what went wrong in FOG itself, such as a failed database write (#4377).
     *
     * @param array $files The node's log file paths.
     *
     * @return array label => path
     */
    private static function _faultLogs($files)
    {
        $labels = [
            'faults/faults-web.log' => _('FOG Errors (web pages)'),
            'faults/faults-service.log' => _('FOG Errors (services)'),
            'root-faults/faults-service.log' => _('FOG Errors (services of root)')
        ];
        $logs = [];
        foreach ((array)$files as $file) {
            $name = basename(dirname((string)$file)) . '/' . basename((string)$file);
            if (isset($labels[$name])) {
                $logs[$labels[$name]] = $file;
            }
        }

        return $logs;
    }
    /**
     * Picks a replicator's transfer logs out of a node's log file list.
     *
     * The replicator names each one <log>.<item>.transfer.<node>.log, where
     * <log> is its log file name without ".log", or the whole name when that
     * leaves nothing (FOGService::_transferLogName()). The old
     * "<log>.transfer" pattern kept the ".log", so it never matched one.
     *
     * @param array  $files   The node's log file paths.
     * @param string $logname The replicator's log file name.
     *
     * @return array "<item> (<node>)" => path
     */
    private static function _transferLogs($files, $logname)
    {
        $prefix = rtrim(substr((string)$logname, 0, -4), '.') ?: (string)$logname;
        if ('' === $prefix) {
            return [];
        }
        $pattern = '#(^|/)' . preg_quote($prefix, '#')
            . '\.(.+)\.transfer\.(.+)\.log$#i';
        $logs = [];
        foreach ((array)$files as $file) {
            if (preg_match($pattern, (string)$file, $m)) {
                $logs[$m[2] . ' (' . $m[3] . ')'] = $file;
            }
        }

        return $logs;
    }
}
