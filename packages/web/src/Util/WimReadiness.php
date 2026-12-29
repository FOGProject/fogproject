<?php
/**
 * What a WIM capture or deploy still needs, before a computer boots.
 *
 * PHP version 7.4+
 *
 * @category WimReadiness
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Boot\WinpeConfig;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\WinpeMedia;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;

/**
 * What a WIM capture or deploy still needs, before a computer boots (#3670).
 *
 * The boot guard, ImagingEngine::wimTransportRefusal(), names one reason at a
 * time, when the computer boots. This class makes the same tests for the
 * server and for each storage node, and returns every result.
 *
 * It is a pure read. A test that throws gives UNKNOWN, never READY. It calls
 * no storage node: a pin is the stored one, or the key that this machine
 * serves at its own address, as in the boot guard.
 *
 * It does not ask what the user may see. The caller does, with the IDs of
 * nodes(), before it calls node(). The node list is not narrowed to the sites
 * of the user, because the boot is not. taskWarning() asks for its link only:
 * its text names no storage node.
 *
 * @category WimReadiness
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WimReadiness extends FOGBase
{
    const READY = 'ready';
    const MISSING = 'missing';
    const UNKNOWN = 'unknown';
    const INFO = 'info';
    /**
     * The checks that are a switch on the storage node. The button of the box
     * turns on these, and nothing else.
     *
     * @var string[]
     */
    const SWITCHES = ['serveHttps', 'acceptUpload'];
    /**
     * The page that fixes the TLS pin of this server.
     *
     * @var string
     */
    const CERTIFICATES = '?node=about&sub=certificates';

    /**
     * The checks of this server.
     *
     * @return array each key, label, state, text and url
     */
    public static function server(): array
    {
        return [
            self::_check(
                'web',
                _('Web address and TLS pin'),
                self::CERTIFICATES,
                static function (): string {
                    // A failed read gives null here. A web host that is not
                    // set gives '', and the test below refuses it.
                    if (null === self::getSetting('FOG_WEB_HOST')) {
                        throw new \RuntimeException('FOG_WEB_HOST could not be read');
                    }
                    list($web, $arg) = FosTlsPin::kernelWeb(
                        WinpeConfig::requestWeb(),
                        ['nodePins' => [self::class, 'nodePins']]
                    );
                    return ImagingEngine::wimWebRefusal(
                        (string)$web,
                        WinpeConfig::barePin((string)$arg)
                    );
                }
            ),
            self::media(),
            [
                'key' => 'upload',
                'label' => _('PHP upload limit'),
                'state' => self::INFO,
                'text' => UploadLimit::maxFileSize() ?: _('No limit'),
                'url' => ''
            ]
        ];
    }
    /**
     * The check of the WinPE boot media. A method of its own, because the
     * change of an imaging engine warns about it too (#3773).
     *
     * @return array key, label, state, text and url
     */
    public static function media(): array
    {
        return self::_check(
            'media',
            _('WinPE boot media'),
            '?node=winpe',
            [self::class, 'mediaRefusal']
        );
    }
    /**
     * Why no WIM task can boot WinPE, '' when a media can be used.
     *
     * A read that fails throws. media() turns that into UNKNOWN, and
     * ImagingEngine::assertWimMedia() makes no task (#3973).
     *
     * @throws \PDOException when the media cannot be read
     *
     * @return string
     */
    public static function mediaRefusal(): string
    {
        return null === WinpeMedia::forWimTask(false, false)
            ? _('No complete WinPE media is set to "Use for WIM imaging".')
            : '';
    }
    /**
     * The checks of one enabled storage node.
     *
     * @param StorageNode $StorageNode the node
     * @param bool        $capture     whether the node takes captures
     * @param array       $io          seams: isLocal, livePin
     *
     * @return array each key, label, state, text and url
     */
    public static function node(
        StorageNode $StorageNode,
        bool $capture,
        array $io = []
    ): array {
        $labels = [
            'serveHttps' => _('Serve images over HTTPS'),
            'ip' => _('IP address'),
            'acceptUpload' => _('Accept captures over HTTPS'),
            'ftppath' => _('FTP path'),
            'pin' => _('TLS pin')
        ];
        $io += ContentToken::defaultIo();
        $tests = ImagingEngine::wimNodeTests($StorageNode, $capture, $io);
        $url = '?node=storagenode&sub=edit&id=' . (int)$StorageNode->get('id');
        $checks = [];
        foreach ($tests as $key => $test) {
            // The pin belongs to an address. Without one the pin is not
            // wrong, it is not known, and the ip line names the cause.
            $noAddress = 'pin' === $key && self::MISSING === $checks['ip']['state'];
            $checks[$key] = self::_check(
                $key,
                $labels[$key],
                $url,
                static function () use ($StorageNode, $test, $noAddress): string {
                    if ($noAddress) {
                        throw new \RuntimeException('the storage node has no address');
                    }
                    // Not isValid(): that is false for a node with no address
                    // too, and the ip line must name that.
                    if (!$StorageNode->wasFound()) {
                        throw new \RuntimeException('the storage node could not be read');
                    }
                    return $test();
                }
            );
        }
        // The pin of this machine is the key that it serves itself. The page
        // of the node refuses to set it.
        if (self::MISSING === $checks['pin']['state']
            && $io['isLocal'](trim((string)$StorageNode->get('ip')))
        ) {
            $checks['pin']['url'] = self::CERTIFICATES;
        }
        return array_values($checks);
    }
    /**
     * The switches the button may turn on for a node: those that are off, and
     * only when the node has a TLS pin.
     *
     * @param array $checks what node() returned
     *
     * @return string[] of SWITCHES
     */
    public static function switchesToTurnOn(array $checks): array
    {
        $states = array_column($checks, 'state', 'key');
        if (self::READY !== ($states['pin'] ?? '')) {
            return [];
        }
        return array_values(
            array_filter(
                self::SWITCHES,
                static function (string $key) use ($states): bool {
                    return self::MISSING === ($states[$key] ?? '');
                }
            )
        );
    }
    /**
     * The enabled storage nodes of an image, or of this server, by name, and
     * which of them a WIM task can use.
     *
     * With an image: the enabled nodes of its storage groups. Its primary
     * group gives the node of a deploy (Image::getStorageGroup()) and of a
     * capture (Image::getPrimaryStorageGroup()). Without one: every enabled
     * node, and each group is asked as if it were the primary one.
     *
     * The site of the host comes first at boot, in any group of the image:
     * BootMenuBase::scopeNode() for a deploy and captureSiteMaster() for a
     * capture. The host boots later, so the nodes of every site count.
     *
     * A node whose storage group is gone is in the list, but no image can use
     * it.
     *
     * An edition is deployed from the storage groups of the image that holds
     * its file (WimEdition::forTask()), and FOG captures no edition.
     *
     * @param Image|null $Image the image, or null for every node
     *
     * @throws \Throwable when a read fails
     *
     * @return array node ID => ['name' => string, 'deploy' => bool,
     *               'capture' => bool]
     */
    public static function nodes(?Image $Image = null): array
    {
        $groups = [];
        foreach (self::_nodeRows() as $row) {
            $groups[(int)$row['ngmGroupID']][(int)$row['ngmID']] = $row;
        }
        $taskGroups = array_keys($groups);
        $isEdition = null !== $Image && WimEdition::isEdition($Image);
        if (null !== $Image) {
            list($groupIDs, $primaryID) = self::_groupsOf(
                (int)$Image->get($isEdition ? 'wimSourceID' : 'id')
            );
            $groups = array_intersect_key($groups, array_flip($groupIDs));
            $taskGroups = [$primaryID];
        }
        $enabled = [];
        $inGroup = [];
        $deploy = [];
        $capture = [];
        foreach ($groups as $groupID => $rows) {
            $on = array_filter($rows, [self::class, '_isEnabled']);
            $enabled += $on;
            if (null === reset($rows)['ngID']) {
                continue;
            }
            $inGroup += $on;
            if (in_array($groupID, $taskGroups, true)) {
                $deploy = array_merge($deploy, self::_deployIDs($rows));
                $capture = array_merge($capture, self::_masterIDs($rows));
            }
        }
        $masters = array_keys(array_filter($inGroup, [self::class, '_isMaster']));
        $serving = array_keys(self::_withClients($inGroup));
        // Only when a node is left to ask about: a scope can need DNS.
        if ([] !== array_diff($masters, $capture)
            || [] !== array_diff($serving, $deploy)
        ) {
            $site = self::_siteNodeIDs();
            $deploy = array_merge($deploy, array_intersect($serving, $site));
            $capture = array_merge($capture, array_intersect($masters, $site));
        }
        $nodes = [];
        foreach ($enabled as $id => $row) {
            $nodes[$id] = [
                'name' => (string)$row['ngmMemberName'],
                'deploy' => in_array($id, $deploy, true),
                'capture' => !$isEdition && in_array($id, $capture, true)
            ];
        }
        uasort(
            $nodes,
            static function (array $a, array $b): int {
                return strnatcasecmp($a['name'], $b['name']);
            }
        );
        return $nodes;
    }
    /**
     * What the answer of a new task adds when WIM imaging is not ready for
     * it. The task exists by now, so this never throws. It names no storage
     * node.
     *
     * @param int[] $imageIDs the images of the new tasks
     * @param bool  $capture  whether the tasks are captures
     *
     * @return array empty, or warning and, for a user who may open the box,
     *               link (url and text)
     */
    public static function taskWarning(array $imageIDs, bool $capture): array
    {
        try {
            return self::_taskWarning($imageIDs, $capture);
        } catch (\Throwable $e) {
            self::_logFailure('task', $e);
            return ['warning' => self::_uncheckedText()];
        }
    }
    /**
     * The body of taskWarning(), without the failure guard: the first image
     * that is not ready.
     *
     * @param int[] $imageIDs the images of the new tasks
     * @param bool  $capture  whether the tasks are captures
     *
     * @return array as taskWarning()
     */
    private static function _taskWarning(array $imageIDs, bool $capture): array
    {
        $server = null;
        $tested = [];
        foreach (array_unique(array_map('intval', $imageIDs)) as $imageID) {
            $Image = new Image($imageID);
            if (!$Image->isValid()
                || ImagingEngine::WIM !== $Image->get('engine')
            ) {
                continue;
            }
            $server = $server ?? array_column(self::server(), 'state');
            $states = $server;
            $use = $capture ? 'capture' : 'deploy';
            $nodeIDs = array_keys(
                array_filter(
                    self::nodes($Image),
                    static function (array $node) use ($use): bool {
                        return $node[$use];
                    }
                )
            );
            if ([] === $nodeIDs) {
                $states[] = self::MISSING;
            }
            foreach ($nodeIDs as $id) {
                $tested[$id] = $tested[$id] ?? array_column(
                    self::node(new StorageNode($id), $capture),
                    'state'
                );
                $states = array_merge($states, $tested[$id]);
            }
            if (in_array(self::MISSING, $states, true)) {
                $text = _('WIM imaging is not ready for this task. The computer can refuse it when it boots.');
            } elseif (in_array(self::UNKNOWN, $states, true)) {
                $text = self::_uncheckedText();
            } else {
                continue;
            }
            $warning = ['warning' => $text];
            if (Authorization::can('image.view')
                && Authorization::objectInScope('image', $imageID)
                && WimEdition::mayGive($imageID)
            ) {
                $warning['link'] = [
                    'url' => '?node=image&sub=edit&id=' . $imageID . '#image-wimreadiness',
                    'text' => _('WIM imaging readiness')
                ];
            }
            return $warning;
        }
        return [];
    }
    /**
     * The warning when the checks could not run.
     *
     * @return string
     */
    private static function _uncheckedText(): string
    {
        return _('FOG could not check if WIM imaging is ready for this task.');
    }
    /**
     * The stored pins of the enabled nodes at an address, for
     * FosTlsPin::kernelWeb().
     *
     * Its own default reads the node list as the user sees it. A boot has no
     * user, so a user with a site would get another answer here than the boot.
     *
     * @param string $ip an IP address
     *
     * @return string[]
     *
     * @internal
     */
    public static function nodePins(string $ip): array
    {
        $pins = [];
        foreach (self::_nodeRows() as $row) {
            if (self::_isEnabled($row)
                && @inet_pton(trim((string)$row['ngmHostname'], '[]')) === inet_pton($ip)
            ) {
                $pins[] = (string)$row['ngmTlsPin'];
            }
        }
        return $pins;
    }
    /**
     * Runs one test.
     *
     * @param string   $key   the check
     * @param string   $label what the page calls it
     * @param string   $url   the page that fixes it
     * @param callable $test  returns the refusal, '' when it passes
     *
     * @return array key, label, state, text and url
     */
    private static function _check(
        string $key,
        string $label,
        string $url,
        callable $test
    ): array {
        try {
            $text = $test();
            $state = '' === $text ? self::READY : self::MISSING;
        } catch (\Throwable $e) {
            self::_logFailure($key, $e);
            $text = _('Could not check');
            $state = self::UNKNOWN;
        }
        return [
            'key' => $key,
            'label' => $label,
            'state' => $state,
            'text' => $text,
            'url' => $url
        ];
    }
    /**
     * Leaves the cause of a failed check where an admin can find it.
     *
     * @param string     $check the check
     * @param \Throwable $e     the cause
     *
     * @return void
     */
    private static function _logFailure(string $check, \Throwable $e): void
    {
        self::logFault(
            'WIM readiness ' . $check . ': '
            . self::shortName($e) . ': ' . $e->getMessage()
        );
    }
    /**
     * The site nodes of every network scope.
     *
     * The manager answers a failed read with no rows, which would read as "no
     * site", so a failed query throws here.
     *
     * @throws \PDOException when a read fails
     *
     * @return int[]
     */
    private static function _siteNodeIDs(): array
    {
        $throwing = PDODB::$throwOnQueryError;
        PDODB::$throwOnQueryError = true;
        try {
            return NetworkScopes::allSiteNodeIDs();
        } finally {
            PDODB::$throwOnQueryError = $throwing;
        }
    }
    /**
     * The nodes that take clients, as StorageGroup::loadEnablednodes() reads
     * them.
     *
     * @param array $rows node ID => row
     *
     * @return array the same shape
     */
    private static function _withClients(array $rows): array
    {
        return array_filter($rows, static function (array $row): bool {
            return self::_isEnabled($row) && (int)$row['ngmMaxClients'] >= 1;
        });
    }
    /**
     * The nodes of one storage group that a deploy can use.
     *
     * StorageGroup::getOptimalStorageNode() without its probe: a node that
     * takes clients, or the node with the lowest ID when the group has none.
     * A plugin can choose another one at boot (the OPTIMAL_STORAGE_NODE hook).
     *
     * @param array $rows node ID => row, every node of the group
     *
     * @return int[] node IDs. The fallback can be a disabled node, which
     *               nodes() leaves out.
     */
    private static function _deployIDs(array $rows): array
    {
        return array_keys(self::_withClients($rows)) ?: [min(array_keys($rows))];
    }
    /**
     * The nodes of one storage group that can take a capture.
     *
     * StorageGroup::getMasterStorageNode() without its probe: the enabled
     * masters among the nodes that take clients, or the node with the lowest
     * ID when the group has no master. It takes the first master that is
     * online, so with two masters each one can take a capture. A plugin can
     * choose another one at boot (the MASTER_STORAGE_NODE hook).
     *
     * @param array $rows node ID => row, every node of the group
     *
     * @return int[] node IDs. The fallback can be a disabled node, which
     *               nodes() leaves out.
     */
    private static function _masterIDs(array $rows): array
    {
        $pool = self::_withClients($rows) ?: $rows;
        $masters = array_filter($pool, static function (array $row): bool {
            return self::_isEnabled($row) && self::_isMaster($row);
        });
        return array_keys($masters) ?: [min(array_keys($pool))];
    }
    /**
     * @param array $row a node row
     *
     * @return bool
     */
    private static function _isEnabled(array $row): bool
    {
        return 1 === (int)$row['ngmIsEnabled'];
    }
    /**
     * @param array $row a node row
     *
     * @return bool
     */
    private static function _isMaster(array $row): bool
    {
        return 1 === (int)$row['ngmIsMasterNode'];
    }
    /**
     * The storage groups of an image, and its primary one, by the rule of
     * Image::getPrimaryStorageGroup().
     *
     * @param int $imageID the image
     *
     * @return array [int[] group IDs, int the primary group, 0 for none]
     */
    private static function _groupsOf(int $imageID): array
    {
        $all = [];
        $primary = [];
        foreach (self::_rows(
            'SELECT `igaStorageGroupID`, `igaPrimary` FROM `imageGroupAssoc` '
            . 'WHERE `igaImageID` = ' . $imageID
        ) as $row) {
            $groupID = (int)$row['igaStorageGroupID'];
            $all[] = $groupID;
            if (1 === (int)$row['igaPrimary']) {
                $primary[] = $groupID;
            }
        }
        $from = $primary ?: $all;
        return [$all, [] === $from ? 0 : min($from)];
    }
    /**
     * Every storage node, enabled or not. The ngID of a node is null when its
     * storage group is gone.
     *
     * @return array
     */
    private static function _nodeRows(): array
    {
        return self::_rows(
            'SELECT `ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, '
            . '`ngmIsMasterNode`, `ngmMaxClients`, `ngmHostname`, `ngmTlsPin`, '
            . '`ngID` FROM `nfsGroupMembers` '
            . 'LEFT JOIN `nfsGroups` ON `ngID` = `ngmGroupID`'
        );
    }
    /**
     * The rows of a query. PDODB::query() answers a failed read with no rows,
     * which would read as "no nodes", so this uses the link, which throws.
     *
     * @param string $sql the query
     *
     * @throws \PDOException when the read fails
     *
     * @return array
     */
    private static function _rows(string $sql): array
    {
        $q = self::$DB->link()->prepare($sql);
        $q->execute();
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        return $rows;
    }
}
