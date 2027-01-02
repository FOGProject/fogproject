<?php
/**
 * The rows the v2 tests need besides the contract fixture: the image
 * generations, restores and verifications, which no v1 walk seeds.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Seeds the three image tables and the state of the webhook deliveries.
 *
 * Image 1 has generations 1 to 4 on node 1, the enabled master of its group,
 * so a restore can start. Verification 1 passed on an earlier generation of
 * its image, and verification 4 lists a failed file.
 *
 * @param \PDO $pdo The scratch connection.
 *
 * @return void
 */
function v2fSeed(\PDO $pdo)
{
    $node = (int)$pdo->query('SELECT MIN(`ngmID`) FROM `nfsGroupMembers`')->fetchColumn();
    $group = (int)$pdo->query('SELECT MIN(`ngID`) FROM `nfsGroups`')->fetchColumn();
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmGroupID` = $group, `ngmIsMasterNode` = '1', `ngmIsEnabled` = '1' WHERE `ngmID` = $node");
    $pdo->exec("INSERT IGNORE INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, $group, 1)");
    $pdo->exec('UPDATE `images` SET `imageGeneration` = 5, `imageOSID` = 1 WHERE `imageID` = 1');
    foreach ([1, 2, 3, 4] as $k) {
        $time = sprintf('2026-10-0%d 12:00:00', $k);
        $pdo->exec("INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPendingPath`, `iaBytes`, `iaCreated`, `iaLabel`, `iaCaptureSettings`)"
            . " VALUES (1, $k, $node, 'archived', 'v2-hidden-path', 4096, '$time', 'gen $k', 'v2-hidden-settings')");
        $pdo->exec("INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`, `irChecked`, `irCreated`)"
            . " VALUES (1, 1, 2, 'done', 'ingest', '$time')");
    }
    $nodes = $pdo->query('SELECT `ngmID` FROM `nfsGroupMembers` ORDER BY `ngmID` LIMIT 4')->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($nodes as $k => $id) {
        $failures = 3 === $k
            ? "'" . json_encode(['count' => 1, 'items' => [['path' => 'd1p1.img', 'problem' => 'checksum']]]) . "'"
            : 'NULL';
        $pdo->exec('INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivLastAttempt`, `ivReadAt`, `ivFailures`)'
            . " VALUES (1, $id, " . (0 === $k ? 4 : 5) . ", '" . (3 === $k ? 'failed' : 'verified') . "', '2026-12-01 12:00:00', '2026-12-01 12:00:00', $failures)");
    }
    $pdo->exec("UPDATE `webhookDeliveries` SET `wdlState` = 'dead', `wdlAttempts` = 6 WHERE `wdlID` = 1");
    // The contract fixture makes up the text of each column. The v2 document
    // names the values of these, so give each one a value FOG writes.
    foreach (
        [
            'taskLog' => "`logType` = 'state'",
            'scheduledTasks' => "`stType` = 'S'",
            'hosts' => "`hostPrinterLevel` = '1', `hostPingMethod` = 'tcp', `hostSbState` = 'setup',"
                . " `hostSbEnrollVia` = 'db', `hostExitBios` = 'exit', `hostExitEfi` = 'exit',"
                . " `hostAgentUpdateState` = 'ok', `hostAuthFailCode` = 'ist', `hostSoftwareLevel` = 'exclusive'",
            'hostDirectory' => "`hdKind` = 'ad'",
            'hostSpooler' => "`hspSubsystem` = 'cups'",
            'hostUserSession' => "`husEndReason` = 'logout'",
            'agentWake' => "`awStatus` = 'sent'",
            'certificateStatus' => "`cstStatus` = 'installed'",
            'snapins' => "`sOS` = 'linux'",
            'snapinTasks' => "`stStatus` = 'success'",
            'software' => "`swDetectType` = ''",
            'softwareStatus' => "`sstStatus` = 'installed'",
            'userTracking' => "`utAction` = '1'",
            'history' => "`hType` = 'update'",
            'webhookEvents' => "`wevWireName` = 'task.completed'",
            // Plugin::getPlugins() stores the icon as HTML.
            'plugins' => "`pIcon` = '<i class=\"fas fa-flask fa-fw fa-2x\" width=\"66\" height=\"66\"></i>'",
        ] as $table => $set
    ) {
        $pdo->exec("UPDATE `$table` SET $set");
    }
}

/**
 * Gives a child request a plugin that hides one object and answers
 * OBJECT_SCOPE_CHECK only (#4165). apiRouteRigHook() calls it for
 * SNAP_HIDE_OBJECT=<class>:<id>.
 *
 * @param string $node   The lowercased class.
 * @param int    $hidden The object of it the caller may not see.
 *
 * @return void
 */
function v2fHideObject($node, $hidden)
{
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use ($node, $hidden) {
            if ($node === $arguments['node'] && (int)$hidden === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

/**
 * Gives a child request a hook manager that answers as a plugin with a
 * boundary does, in the form the plugin guide prefers: SQL, and no ids. The
 * core sites bound hosts, groups and users only. apiRouteRigHook() calls it
 * for SNAP_HIDE=<class>:<id>.
 *
 * @param string $node   The lowercased class.
 * @param int    $hidden The object of it the caller may not see.
 *
 * @return void
 */
function v2fHide($node, $hidden)
{
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($node, (int)$hidden) extends \FOG\Base\HookManager {
            private $_node;
            private $_hidden;

            public function __construct($node, $hidden)
            {
                parent::__construct();
                $this->_node = $node;
                $this->_hidden = $hidden;
            }

            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_WHERE' === $event && $this->_node === $arguments['classname']) {
                    $arguments['where'] = $arguments['idExpr'] . ' <> ' . $this->_hidden;
                    return;
                }
                if ('OBJECT_SCOPE_CHECK' === $event && $this->_node === $arguments['node']) {
                    $arguments['allowed'] = (int)$arguments['id'] !== $this->_hidden;
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}
