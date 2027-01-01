<?php
/**
 * Displays the storage node information.
 *
 * PHP version 7.4+
 *
 * @category StorageNodeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Boot\FosTlsPin;
use FOG\Exception\DuplicateKey;
use FOG\Exception\EditConflict;
use FOG\Exception\ServerFault;
use FOG\Items\MulticastSession;
use FOG\Items\NodeAddress;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\StorageGroupManager;
use FOG\Managers\StorageNodeManager;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeShares;
use FOG\Net\SshKnownKeys;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\RemotePull;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\StoreStates;
use FOG\Util\VersionLabel;

/**
 * Displays the storage node information.
 *
 * @category StorageNodeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageNodeManagement extends FOGPage
{
    /**
     * The units of the minimum free space of a storage pool, in bytes. The
     * steps are of 1024, as in formatByteSize().
     *
     * @var array<string, int>
     */
    const POOL_UNITS = ['GB' => 1024 ** 3, 'TB' => 1024 ** 4];
    /**
     * The node this works off of.
     *
     * @var string
     */
    public $node = 'storagenode';
    /**
     * What the General post did to the node key: set, cleared, regenerated,
     * or '' for nothing.
     *
     * @var string
     */
    private $keyAuditAction = '';
    /**
     * The key Regenerate made in this post, until it is revealed.
     *
     * @var string
     */
    private $regeneratedKey = '';
    /**
     * Initializes the storage node class.
     *
     * @param string $name The name to load this as.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Storage Node Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Storage Node'),
            _('Storage Group'),
            _('Enabled'),
            _('Master Node'),
            _('Max Clients')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            []
        ];
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $storagenode = filter_input(INPUT_POST, 'storagenode');
        $description = filter_input(INPUT_POST, 'description');
        $ip = filter_input(INPUT_POST, 'ip');
        $webroot = filter_input(INPUT_POST, 'webroot') ?:
            '/fog';
        $maxClients = (int)filter_input(INPUT_POST, 'maxClients') ?:
            10;
        $sshPort = filter_input(INPUT_POST, 'sshport');
        $ftpPort = filter_input(INPUT_POST, 'ftpport');
        $isMaster = isset($_POST['isMaster']) ? ' checked' : '';
        $bandwidth = filter_input(INPUT_POST, 'bandwidth');
        $imagingBudget = filter_input(INPUT_POST, 'imagingBudget') ?: '0';
        $storagegroupID = (int)filter_input(INPUT_POST, 'storagegroupID');
        if (!$storagegroupID) {
            $storagegroupID = self::minId(Route::getIds('storagegroup', false));
        }
        $path = filter_input(INPUT_POST, 'path') ?:
            '/images/';
        $ftppath = filter_input(INPUT_POST, 'ftppath') ?:
            '/images/';
        $snapinpath = filter_input(INPUT_POST, 'snapinpath') ?:
            '/opt/fog/snapins/';
        $sslpath = filter_input(INPUT_POST, 'sslpath') ?:
            '/opt/fog/pki/client/';
        $bitrate = filter_input(INPUT_POST, 'bitrate');
        $helloInterval = (int)filter_input(INPUT_POST, 'helloInterval');
        $interface = filter_input(INPUT_POST, 'interface');
        $user = filter_input(INPUT_POST, 'user');
        $pass = filter_input(INPUT_POST, 'pass');
        $graphcolor = filter_input(INPUT_POST, 'graphcolor');

        $labelClass = 'col-sm-3 col-form-label';

        return [
            // Basic information
            self::makeLabel(
                $labelClass,
                'storagenode',
                _('Storage Node Name')
            ) => self::makeInput(
                'form-control storagenodename-input',
                'storagenode',
                _('Storage Node Name'),
                'text',
                'storagenode',
                $storagenode,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Storage Node Description')
            ) => self::makeTextarea(
                'form-control storeagenodedescription-input',
                'description',
                _('Storage Node Description'),
                'description',
                $description,
                false
            ),
            // Node information
            self::makeLabel(
                $labelClass,
                'storagegroupID',
                _('Storage Group')
            ) => (new StorageGroupManager())
            ->buildSelectBox(
                $storagegroupID,
                'storagegroupID'
            ),
            self::makeLabel(
                $labelClass,
                'ip',
                _('Storage Node IP')
            ) => self::makeInput(
                'form-control storagenodeip-input',
                'ip',
                '127.0.0.1',
                'text',
                'ip',
                $ip,
                true
            ),
            self::makeLabel(
                $labelClass,
                'webroot',
                _('Storage Node Web Root')
            ) => self::makeInput(
                'form-control storagenodewebroot-input',
                'webroot',
                '/fog',
                'text',
                'webroot',
                $webroot,
                true
            ),
            self::makeLabel(
                $labelClass,
                'maxClients',
                _('Storage Node Max Clients')
            ) => self::makeInput(
                'form-control storagenodemaxclients-input',
                'maxClients',
                '',
                'number',
                'maxClients',
                $maxClients
            ),
            // Per-node ports (forum 18303). Blank or 0 keeps the global
            // setting, so the help text names which one.
            self::makeLabel(
                $labelClass,
                'sshport',
                _('SSH Port')
                . '<br/>('
                . _('Blank uses the global FOG_SSH_PORT')
                . ')'
            ) => self::makeInput(
                'form-control storagenodesshport-input',
                'sshport',
                '',
                'number',
                'sshport',
                $sshPort,
                false,
                false,
                -1,
                -1,
                'min="0" max="65535"'
            ),
            self::makeLabel(
                $labelClass,
                'ftpport',
                _('FTP Port')
                . '<br/>('
                . _('Blank uses the global FOG_FTP_PORT')
                . ')'
            ) => self::makeInput(
                'form-control storagenodeftpport-input',
                'ftpport',
                '',
                'number',
                'ftpport',
                $ftpPort,
                false,
                false,
                -1,
                -1,
                'min="0" max="65535"'
            ),
            // Node Checkboxes
            self::makeLabel(
                $labelClass,
                'isMaster',
                _('Storage Node Master')
            ) => self::makeInput(
                'storagenodeismaster-input',
                'isMaster',
                '',
                'checkbox',
                'isMaster',
                '',
                false,
                false,
                -1,
                -1,
                $isMaster
            ),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Storage Node Enabled')
            ) => self::makeInput(
                'storagenodeisenabled-input',
                'isEnabled',
                '',
                'checkbox',
                'isEnabled',
                '',
                false,
                false,
                -1,
                -1,
                'checked'
            ),
            self::makeLabel(
                $labelClass,
                'isGraphEnabled',
                _('Graph Enabled')
                . '<br/>('
                . _('On Dashboard')
                . ')'
            ) => self::makeInput(
                'storagenodeisgraphenabled-input',
                'isGraphEnabled',
                '',
                'checkbox',
                'isGraphEnabled',
                '',
                false,
                false,
                -1,
                -1,
                'checked'
            ),
            // A NAS or other storage that runs no FOG software. The FOG
            // server measures image sizes and lists files on it over SFTP.
            self::makeLabel(
                $labelClass,
                'isExternal',
                _('External storage')
            ) => self::makeInput(
                'storagenodeisexternal-input',
                'isExternal',
                '',
                'checkbox',
                'isExternal',
                '',
                false,
                false,
                -1,
                -1,
                ''
            ),
            self::makeLabel(
                $labelClass,
                'graphcolor',
                _('Graph Color')
                . '<br/>('
                . _('On Dashboard')
                . ')'
            ) => self::makeInput(
                'fog-jscolor form-control storagenodecolor-input',
                'graphcolor',
                'FFFFFF',
                'text',
                'graphcolor',
                $graphcolor
            ),
            // Bandwidth/Network Limiting
            // Names both roles on purpose. This field drives the dashboard
            // bandwidth graph (status/bandwidth.php?dev=), and #908 made it
            // the multicast interface fallback when the routing table
            // cannot answer. Until then nothing read it, so it drifted --
            // the reference server had a NIC recorded that no longer
            // existed. A field whose purpose is stated is a field someone
            // maintains.
            self::makeLabel(
                $labelClass,
                'interface',
                _('Network Interface')
                . '<br/>('
                . _(
                    'bandwidth graph, and multicast when the interface '
                    . 'cannot be derived from the routing table'
                )
                . ')'
            ) => self::makeInput(
                'form-control storagenodeinterface-input',
                'interface',
                'eth0',
                'text',
                'interface',
                $interface
            ),
            self::makeLabel(
                $labelClass,
                'bandwidth',
                _('Replication Bandwidth')
                . '<br/>('
                . _('Kbps')
                . ')'
            ) => self::makeInput(
                'form-control storagenodebandwidth-input',
                'bandwidth',
                '0',
                'number',
                'bandwidth',
                $bandwidth
            ),
            // The multicast manager holds a new session until this budget
            // has room (#2471). 0 uses the link speed the node reports.
            self::makeLabel(
                $labelClass,
                'imagingBudget',
                _('Imaging Bandwidth Budget (Mbit/s)')
                . '<br/>('
                . _(
                    '0 uses the link speed the node reports. Set a lower '
                    . 'value to leave room for other traffic.'
                )
                . ')'
            ) => self::makeInput(
                'form-control storagenodeimagingbudget-input',
                'imagingBudget',
                '0',
                'number',
                'imagingBudget',
                $imagingBudget,
                false,
                false,
                -1,
                -1,
                'min="0"'
            ),
            self::makeLabel(
                $labelClass,
                'bitrate',
                _('Multicast Bitrate')
            ) => self::makeInput(
                'form-control storagenodebitrate-input',
                'bitrate',
                '100m',
                'text',
                'bitrate',
                $bitrate
            ),
            self::makeLabel(
                $labelClass,
                'helloInterval',
                _('Re-Transmit Hello Interval')
            ) => self::makeInput(
                'form-control storagenodehellointerval-input',
                'helloInterval',
                '300',
                'number',
                'helloInterval',
                $helloInterval
            ),
            // Node Path Locations
            self::makeLabel(
                $labelClass,
                'path',
                _('Storage Node Image Path')
            ) => self::makeInput(
                'form-control storagenodeimagepath-input',
                'path',
                '/images/',
                'text',
                'path',
                $path,
                true
            ),
            self::makeLabel(
                $labelClass,
                'ftppath',
                _('Storage Node FTP Path')
            ) => self::makeInput(
                'form-control storagenodeftppath-input',
                'ftppath',
                '/images/',
                'text',
                'ftppath',
                $ftppath,
                true
            ),
            self::makeLabel(
                $labelClass,
                'snapinpath',
                _('Storage Node Snapin Path')
            ) => self::makeInput(
                'form-control storagenodeftppath-input',
                'snapinpath',
                '/opt/fog/snapins/',
                'text',
                'snapinpath',
                $snapinpath,
                true
            ),
            self::makeLabel(
                $labelClass,
                'sslpath',
                _('Storage Node SSL Path')
            ) => self::makeInput(
                'form-control storagenodesslpath-input',
                'sslpath',
                '/opt/fog/pki/client/',
                'text',
                'sslpath',
                $sslpath,
                true
            ),
            // The system account FOG signs in as ON the node. Named
            // "FTP User"/"FTP Password" until now, which described only half
            // of what it does: the replicators use it for FTP transfers, and
            // this page's own save-time reachability check uses it for an SSH
            // login. It is a service account on the node, not a FOG web user,
            // so it is named for what it is rather than for one protocol.
            self::makeLabel(
                $labelClass,
                'user',
                _('Node Service Account')
            ) => self::makeInput(
                'form-control storagenodeuser-input',
                'user',
                'fog',
                'text',
                'user',
                $user,
                true
            ),
            self::makeLabel(
                $labelClass,
                'pass',
                _('Node Service Account Password')
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control storagenodepass-input',
                'pass',
                _('Password'),
                'password',
                'pass',
                $pass,
                true
            )
            . '</div>',
        ];
    }
    /**
     * Page to enable creating a new storage node.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'storagenode',
            _('Create New Storage Node'),
            'STORAGENODE_ADD_FIELDS',
            'StorageNode'
        );
    }
    /**
     * Page to enable creating a new storage node.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'storagenode',
            'STORAGENODE_ADD_FIELDS',
            'StorageNode'
        );
    }
    /**
     * Reads a per-node port from the POST data.
     *
     * Blank or 0 returns 0, which stores "use the global setting". Anything
     * else must be an integer from 1 to 65535.
     *
     * @param string $key   The POST field.
     * @param string $label The field name shown in the error.
     *
     * @throws \Exception When the value is not a valid port.
     *
     * @return int
     */
    private static function _postPort($key, $label)
    {
        $port = trim((string)filter_input(INPUT_POST, $key));
        if ('' === $port || '0' === $port) {
            return 0;
        }
        $port = filter_var(
            $port,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]
        );
        if (false === $port) {
            throw new \Exception(
                sprintf('%s: %s', $label, _('Port must be a whole number from 1 to 65535'))
            );
        }
        return $port;
    }
    /**
     * The posted Imaging Bandwidth Budget, in Mbit/s (#2471).
     *
     * @throws \Exception When it is not a whole number of 0 or more.
     *
     * @return int Blank is 0: use the link speed the node reports.
     */
    private static function _postImagingBudget()
    {
        $budget = trim((string)filter_input(INPUT_POST, 'imagingBudget'));
        if ('' === $budget) {
            return 0;
        }
        // The column is a signed int(11).
        $budget = filter_var(
            $budget,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
        );
        if (false === $budget) {
            throw new \Exception(
                _('Imaging bandwidth budget must be 0 or more')
            );
        }
        return $budget;
    }
    /**
     * Check the endpoint, then verify the password and optionally the FOG key.
     *
     * @param string $ip      Node address.
     * @param string $user    Node account.
     * @param string $pass    Password to check.
     * @param int    $sshPort Node SSH port, or zero for the configured default.
     *
     * @return string A translated warning or an empty string on success.
     */
    private static function _connectionWarning($ip, $user, $pass, $sshPort)
    {
        $available = self::$FOGURLRequests->isAvailable($ip, 30, $sshPort);
        if (!array_shift($available)) {
            return sprintf('%s: %s', _('The node did not answer on the network'), $ip);
        }

        // The global client may already have a session and other credentials.
        $ssh = clone self::$FOGSSH;
        $ssh->host = $ip;
        $ssh->username = $user;
        $ssh->password = $pass;
        try {
            // A successful key login does not verify the password used by FTP.
            $ssh->usekey = false;
            if (!$ssh->connect('', $sshPort)) {
                if ($ssh->lastFailure() === 'hostkey') {
                    return $ssh->hostKeyRefusal();
                }
                if ($ssh->lastFailure() === 'login') {
                    return sprintf('%s: %s@%s', _('The node refused the SSH login for'), $user, $ip);
                }
                return sprintf(
                    '%s: %s. %s',
                    _('Could not open an SSH connection to'),
                    $ip,
                    _(
                        'This is a transport failure -- no credentials '
                        . 'were sent -- so check sshd on the node.'
                    )
                );
            }
            if ($ssh::hasKey()) {
                $ssh->disconnect();
                $ssh->usekey = true;
                // FOG falls back to the verified password when the key is refused.
                $ok = $ssh->connect('', $sshPort);
                if ($ssh->lastFailure() === 'hostkey') {
                    return $ssh->hostKeyRefusal();
                }
                if ($ok && $ssh->authMethod() !== 'key') {
                    return sprintf(
                        '%s: %s. %s',
                        _('The node accepted the password but not the FOG SSH key'),
                        $ip,
                        _(
                            'Re-run the installer on that node to install the '
                            . 'key. After that, you can disable password logins.'
                        )
                    );
                }
            }
        } finally {
            $ssh->disconnect();
        }
        return '';
    }
    /**
     * Actually save the new node.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('STORAGENODE_ADD_POST');
        // Setup and filter our vars.
        $storagenode = trim(
            (string)filter_input(INPUT_POST, 'storagenode')
        );
        $ip = trim(
            (string)filter_input(INPUT_POST, 'ip')
        );
        $maxClients = (int)trim(
            (string)filter_input(INPUT_POST, 'maxClients')
        );
        $interface = trim(
            (string)filter_input(INPUT_POST, 'interface')
        );
        $user = trim(
            (string)filter_input(INPUT_POST, 'user')
        );
        $pass = trim(
            (string)filter_input(INPUT_POST, 'pass')
        );
        $bandwidth = trim(
            (string)filter_input(INPUT_POST, 'bandwidth')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $webroot = trim(
            (string)filter_input(INPUT_POST, 'webroot')
        );
        $isen = (int)isset($_POST['isEnabled']);
        $isgren = (int)isset($_POST['isGraphEnabled']);
        $isExternal = (int)(null !== filter_input(INPUT_POST, 'isExternal'));
        $isMaster = (int)isset($_POST['isMaster']);
        $storagegroupID = (int)trim(
            (string)filter_input(INPUT_POST, 'storagegroupID')
        );
        if (!$storagegroupID) {
            $storagegroupID = self::minId(Route::getIds('storagegroup', false));
        }
        $graphcolor = trim(
            (string)filter_input(INPUT_POST, 'graphcolor')
        );
        $path = trim(
            (string)filter_input(INPUT_POST, 'path')
        );
        $ftppath = trim(
            (string)filter_input(INPUT_POST, 'ftppath')
        );
        $snapinpath = trim(
            (string)filter_input(INPUT_POST, 'snapinpath')
        );
        $sslpath = trim(
            (string)filter_input(INPUT_POST, 'sslpath')
        );
        $bitrate = trim(
            (string)filter_input(INPUT_POST, 'bitrate')
        );
        $helloInterval = (int)trim(
            (string)filter_input(INPUT_POST, 'helloInterval')
        );

        $serverFault = false;
        try {
            $sshPort = self::_postPort('sshport', _('SSH Port'));
            $ftpPort = self::_postPort('ftpport', _('FTP Port'));
            $imagingBudget = self::_postImagingBudget();
            // Before the connection check: a refused user opens none.
            (new StorageNode())->assertAssignable();
            $warning = self::_connectionWarning($ip, $user, $pass, $sshPort);
            $exists = (new StorageNodeManager())
                ->exists($storagenode);
            if ($exists) {
                throw new \Exception(
                    _('A storage node already exists with this name!')
                );
            }
            $addressRefusal = StorageNode::addressRefusal($ip);
            if (null !== $addressRefusal) {
                throw new \Exception($addressRefusal);
            }
            if (is_numeric($bandwidth)) {
                if ($bandwidth < 0) {
                    throw new \Exception(
                        _('Bandwidth should be numeric and greater than 0')
                    );
                }
            } else {
                $bandwidth = '';
            }
            $StorageNode = (new StorageNode())
                ->set('name', $storagenode)
                ->set('description', $description)
                ->set('ip', $ip)
                ->set('webroot', $webroot)
                ->set('maxClients', $maxClients)
                ->set('isMaster', $isMaster)
                ->set('storagegroupID', $storagegroupID)
                ->set('path', $path)
                ->set('ftppath', $ftppath)
                ->set('snapinpath', $snapinpath)
                ->set('sslpath', $sslpath)
                ->set('bitrate', $bitrate)
                ->set('helloInterval', $helloInterval)
                ->set('interface', $interface)
                ->set('isGraphEnabled', $isgren)
                ->set('isExternal', $isExternal)
                ->set('isEnabled', $isen)
                ->set('user', $user)
                ->set('pass', $pass)
                ->set('bandwidth', $bandwidth)
                ->set('imagingBudget', $imagingBudget)
                ->set('sshport', $sshPort)
                ->set('ftpport', $ftpPort)
                ->set('graphcolor', $graphcolor);
            // An enabled master takes the flag from the others of the group.
            $StorageNode->replaceMaster();
            if (!self::savePlainInsert($StorageNode, _('Add storage node failed!'))) {
                $serverFault = true;
                throw new \Exception(_('Add storage node failed!'));
            }
            $warning = implode("\n\n", array_filter([
                (string)$warning,
                StorageNode::replacedMastersText($StorageNode->getReplacedMasters())
            ]));
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'STORAGENODE_ADD_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Storage Node added!'),
                    'title' => _('Storage Node Create Success')
                ]
            );
            if ($warning) {
                $warn = $warning;
                // The toast shows text, not HTML (textContent with
                // white-space: pre-line), so a line break is "\n". A "<br/>"
                // here showed up literally (#2870).
                $warn .= "\n\n";
                $warn .= _('Storage Node created successfully');
                $title = _('Storage Node Create Warning');
                $msg = json_encode(
                    [
                        'warning' => $warn,
                        'title' => $title
                    ]
                );
            }
        } catch (\Exception $e) {
            $code = self::failureCode($e, $serverFault);
            $hook = 'STORAGENODE_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Storage Node Create Fail')
                ]
            );
        }
        //header(
        //    'Location: ../management/index.php?node=storagenode&sub=edit&sub='
        //    . $StorageNode->get('id')
        //);
        $this->jsonHookResponse(
            [
                'StorageNode' => &$StorageNode,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Storage Node General
     *
     * @return void
     */
    public function storagenodeGeneral()
    {
        // Post Fields
        self::checkAuthAndCSRF();
        $storagenode = (
            filter_input(INPUT_POST, 'storagenode') ?:
            $this->obj->get('name')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            $this->obj->get('description')
        );
        $ip = (
            filter_input(INPUT_POST, 'ip') ?:
            $this->obj->get('ip')
        );
        $webroot = (
            filter_input(INPUT_POST, 'webroot') ?:
            $this->obj->get('webroot')
        );
        $maxClients = (
            (int)filter_input(INPUT_POST, 'maxClients') ?:
            $this->obj->get('maxClients')
        );
        // 0 is stored for "use the global setting"; show it as blank.
        $sshPort = (
            filter_input(INPUT_POST, 'sshport') ?:
            $this->obj->get('sshport')
        ) ?: '';
        $ftpPort = (
            filter_input(INPUT_POST, 'ftpport') ?:
            $this->obj->get('ftpport')
        ) ?: '';
        $bandwidth = (
            filter_input(INPUT_POST, 'bandwidth') ?:
            $this->obj->get('bandwidth')
        );
        $imagingBudget = (
            filter_input(INPUT_POST, 'imagingBudget') ?:
            $this->obj->get('imagingBudget')
        );
        $storagegroupID = (
            (int)filter_input(INPUT_POST, 'storagegroupID') ?:
            $this->obj->get('storagegroupID')
        );
        $path = (
            filter_input(INPUT_POST, 'path') ?:
            $this->obj->get('path')
        );
        $ftppath = (
            filter_input(INPUT_POST, 'ftppath') ?:
            $this->obj->get('ftppath')
        );
        $snapinpath = (
            filter_input(INPUT_POST, 'snapinpath') ?:
            $this->obj->get('snapinpath')
        );
        $sslpath = (
            filter_input(INPUT_POST, 'sslpath') ?:
            $this->obj->get('sslpath')
        );
        // A node can have no web root, snapin path or SSL path: the model does
        // not require them (#4237). Each input below is required only when a
        // value is stored, so nobody empties one by accident.
        $bitrate = (
            filter_input(INPUT_POST, 'bitrate') ?:
            $this->obj->get('bitrate')
        );
        $helloInterval = (int)(
            filter_input(INPUT_POST, 'helloInterval') ?:
            $this->obj->get('helloInterval')
        );
        $interface = (
            filter_input(INPUT_POST, 'interface') ?:
            $this->obj->get('interface')
        );
        $user = (
            filter_input(INPUT_POST, 'user') ?:
            $this->obj->get('user')
        );
        // pass and the node key are write-only (#2765): the inputs render
        // empty and an empty post keeps the stored value, so a stored
        // secret never reaches the page source. The placeholder says so
        // only when a value is stored.
        // Each text is in a variable once: the placeholder and the data-*
        // attribute that fog.storagenode.edit.js swaps in read the same one.
        $unchangedText = _('Unchanged - type to replace');
        $passEmptyText = _('Password');
        $keyEmptyText = _('Leave empty unless this node is its own FOG server');
        $passPlaceholder = '' !== (string)$this->obj->get('pass')
            ? $unchangedText
            : $passEmptyText;
        $hasKey = '' !== (string)$this->obj->get('key');
        $apikeyPlaceholder = $hasKey
            ? $unchangedText
            : $keyEmptyText;
        $isgren = isset($_POST['isGraphEnabled']) ?:
            $this->obj->get('isGraphEnabled');
        $isen = isset($_POST['isEnabled']) ?:
            $this->obj->get('isEnabled');
        $isMaster = isset($_POST['isMaster']) ?:
            $this->obj->get('isMaster');
        // POST only, like the checkboxes above: a link must not pre-check it.
        $serveHttps = null !== filter_input(INPUT_POST, 'serveHttps') ?:
            $this->obj->get('serveHttps');
        if ($serveHttps) {
            $serveHttps = ' checked';
        } else {
            $serveHttps = '';
        }
        // POST only, like serveHttps.
        $pullHttps = null !== filter_input(INPUT_POST, 'pullHttps') ?:
            $this->obj->get('pullHttps');
        if ($pullHttps) {
            $pullHttps = ' checked';
        } else {
            $pullHttps = '';
        }
        // POST only, like serveHttps.
        $acceptUpload = null !== filter_input(INPUT_POST, 'acceptUpload') ?:
            $this->obj->get('acceptUpload');
        if ($acceptUpload) {
            $acceptUpload = ' checked';
        } else {
            $acceptUpload = '';
        }
        $replicationIP = (
            filter_input(INPUT_POST, 'replicationIP') ?:
            $this->obj->get('replicationIP')
        );
        // POST only, like serveHttps.
        $replicationFallback = null !== filter_input(INPUT_POST, 'replicationFallback') ?:
            $this->obj->get('replicationFallback');
        if ($replicationFallback) {
            $replicationFallback = ' checked';
        } else {
            $replicationFallback = '';
        }
        if ($isgren) {
            $isgren = ' checked';
        } else {
            $isgren = '';
        }
        $isExternal = null !== filter_input(INPUT_POST, 'isExternal') ?:
            $this->obj->get('isExternal');
        if ($isExternal) {
            $isExternal = ' checked';
        } else {
            $isExternal = '';
        }
        if ($isen) {
            $isen = ' checked';
        } else {
            $isen = '';
        }
        if ($isMaster) {
            $isMaster = ' checked';
        } else {
            $isMaster = '';
        }
        $graphcolor = (
            filter_input(INPUT_POST, 'graphcolor') ?:
            $this->obj->get('graphcolor')
        );

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            // Basic information
            self::makeLabel(
                $labelClass,
                'storagenode',
                _('Storage Node Name')
            ) => self::makeInput(
                'form-control storagenodename-input',
                'storagenode',
                _('Storage Node Name'),
                'text',
                'storagenode',
                $storagenode,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Storage Node Description')
            ) => self::makeTextarea(
                'form-control storeagenodedescription-input',
                'description',
                _('Storage Node Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            // Node information
            self::makeLabel(
                $labelClass,
                'storagegroupID',
                _('Storage Group')
            ) => (new StorageGroupManager())
            ->buildSelectBox(
                $storagegroupID,
                'storagegroupID',
                'name',
                '',
                false,
                'id',
                '',
                self::fogField('storagegroupID')
            ),
            self::makeLabel(
                $labelClass,
                'ip',
                _('Storage Node IP')
            ) => self::makeInput(
                'form-control storagenodeip-input',
                'ip',
                '127.0.0.1',
                'text',
                'ip',
                $ip,
                true,
                false,
                -1,
                -1,
                self::fogField('ip')
            ),
            self::makeLabel(
                $labelClass,
                'webroot',
                _('Storage Node Web Root')
            ) => self::makeInput(
                'form-control storagenodewebroot-input',
                'webroot',
                '/fog',
                'text',
                'webroot',
                $webroot,
                '' !== (string)$this->obj->get('webroot'),
                false,
                -1,
                -1,
                self::fogField('webroot')
            ),
            self::makeLabel(
                $labelClass,
                'maxClients',
                _('Storage Node Max Clients')
            ) => self::makeInput(
                'form-control storagenodemaxclients-input',
                'maxClients',
                '',
                'number',
                'maxClients',
                $maxClients,
                false,
                false,
                -1,
                -1,
                self::fogField('maxClients')
            ),
            // Per-node ports (forum 18303). Blank or 0 keeps the global
            // setting, so the help text names which one.
            self::makeLabel(
                $labelClass,
                'sshport',
                _('SSH Port')
                . '<br/>('
                . _('Blank uses the global FOG_SSH_PORT')
                . ')'
            ) => self::makeInput(
                'form-control storagenodesshport-input',
                'sshport',
                '',
                'number',
                'sshport',
                $sshPort,
                false,
                false,
                -1,
                -1,
                'min="0" max="65535"'
                . self::fogField('sshport')
            ),
            self::makeLabel(
                $labelClass,
                'ftpport',
                _('FTP Port')
                . '<br/>('
                . _('Blank uses the global FOG_FTP_PORT')
                . ')'
            ) => self::makeInput(
                'form-control storagenodeftpport-input',
                'ftpport',
                '',
                'number',
                'ftpport',
                $ftpPort,
                false,
                false,
                -1,
                -1,
                'min="0" max="65535"'
                . self::fogField('ftpport')
            ),
            // Node Checkboxes
            self::makeLabel(
                $labelClass,
                'isMaster',
                _('Storage Node Master')
            ) => self::makeInput(
                'storagenodeismaster-input',
                'isMaster',
                '',
                'checkbox',
                'isMaster',
                '',
                false,
                false,
                -1,
                -1,
                $isMaster . self::fogField('isMaster')
            ),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Storage Node Enabled')
            ) => self::makeInput(
                'storagenodeisenabled-input',
                'isEnabled',
                '',
                'checkbox',
                'isEnabled',
                '',
                false,
                false,
                -1,
                -1,
                $isen . self::fogField('isEnabled')
            ),
            self::makeLabel(
                $labelClass,
                'isGraphEnabled',
                _('Graph Enabled')
                . '<br/>('
                . _('On Dashboard')
                . ')'
            ) => self::makeInput(
                'storagenodeisgraphenabled-input',
                'isGraphEnabled',
                '',
                'checkbox',
                'isGraphEnabled',
                '',
                false,
                false,
                -1,
                -1,
                $isgren . self::fogField('isGraphEnabled')
            ),
            // A NAS or other storage that runs no FOG software. The FOG
            // server measures image sizes and lists files on it over SFTP.
            self::makeLabel(
                $labelClass,
                'isExternal',
                _('External storage')
            ) => self::makeInput(
                'storagenodeisexternal-input',
                'isExternal',
                '',
                'checkbox',
                'isExternal',
                '',
                false,
                false,
                -1,
                -1,
                $isExternal . self::fogField('isExternal')
            ),
            self::makeLabel(
                $labelClass,
                'serveHttps',
                _('Serve images over HTTPS')
            ) => self::makeInput(
                'storagenodeservehttps-input',
                'serveHttps',
                '',
                'checkbox',
                'serveHttps',
                '',
                false,
                false,
                -1,
                -1,
                $serveHttps . self::fogField('serveHttps')
            ),
            // Takes effect only with Serve images over HTTPS and a pin
            // (#3028).
            self::makeLabel(
                $labelClass,
                'acceptUpload',
                _('Accept captures over HTTPS')
            ) => self::makeInput(
                'storagenodeacceptupload-input',
                'acceptUpload',
                '',
                'checkbox',
                'acceptUpload',
                '',
                false,
                false,
                -1,
                -1,
                $acceptUpload . self::fogField('acceptUpload')
                // Also while it is on: "Turn on for WIM imaging" can set it on
                // this server's own node, which can have no stored pin.
                . self::fieldWhen([
                    ['serveHttps' => 'checked', 'tlsPin' => ['not' => ['']]],
                    ['acceptUpload' => 'checked']
                ])
            ),
            self::makeLabel(
                $labelClass,
                'pullHttps',
                _('Pull images over HTTPS')
            ) => self::makeInput(
                'storagenodepullhttps-input',
                'pullHttps',
                '',
                'checkbox',
                'pullHttps',
                '',
                false,
                false,
                -1,
                -1,
                $pullHttps . self::fogField('pullHttps')
                . self::fieldWhen(['isMaster' => 'unchecked'])
            ),
            // Also on the master: the pull uses the network only when both
            // nodes have an address (ADR 0076).
            self::makeLabel(
                $labelClass,
                'replicationIP',
                _('Replication Address')
            ) => self::makeInput(
                'form-control storagenodereplicationip-input',
                'replicationIP',
                '',
                'text',
                'replicationIP',
                $replicationIP,
                false,
                false,
                -1,
                -1,
                self::fogField('replicationIP')
                . self::fieldWhen(['isExternal' => 'unchecked'])
            )
            . '<div class="form-text">'
            . _('The address of this node on a separate network for image copies. Used only when this node and the master of its storage group both have one. Leave it empty to use the normal network.')
            . '</div>',
            self::makeLabel(
                $labelClass,
                'replicationFallback',
                _('Use the normal network when the replication network fails')
            ) => self::makeInput(
                'storagenodereplicationfallback-input',
                'replicationFallback',
                '',
                'checkbox',
                'replicationFallback',
                '',
                false,
                false,
                -1,
                -1,
                $replicationFallback . self::fogField('replicationFallback')
                . self::fieldWhen([
                    'isExternal' => 'unchecked',
                    'isMaster' => 'unchecked',
                    'pullHttps' => 'checked',
                    'replicationIP' => ['not' => ['']]
                ])
            ),
            // Shown so an admin can see whether the node can be offered
            // HTTPS at all. Disabled, so the browser never posts it: only
            // service/nodecert.php and the two pin buttons below write the
            // pin (#2880). It opts out (#2748): the edit post writes no
            // column from it.
            self::makeLabel(
                $labelClass,
                'tlsPin',
                _('TLS Pin')
            ) => self::makeInput(
                'form-control font-monospace storagenodetlspin-input',
                'tlsPin',
                // makeInput() does not escape the placeholder, and a
                // translation may hold a quote.
                \Initiator::e(_('None yet. A storage node install records the pin when it requests its web certificate. For any other node, use Read the current pin.')),
                'text',
                'tlsPin',
                (string)$this->obj->get('tlsPin'),
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                false,
                true
            )
            // Read shows the pin the node serves now and saves nothing.
            // Confirm saves it, and only when it is still the live key
            // (fog.storagenode.edit.js). Both are type="button" and post to
            // their own subs, not the edit form.
            . '<div class="d-flex align-items-center gap-2 mt-1">'
            . self::makeButton(
                'read-node-pin',
                _('Read the current pin'),
                'btn btn-secondary',
                'type="button"'
            )
            . '<code class="text-break d-none" id="read-node-pin-value"></code>'
            . self::makeButton(
                'confirm-node-pin',
                _('Confirm pin'),
                'btn btn-primary d-none',
                'type="button"'
            )
            . '</div>',
            // The key the node signs its archive reports with (#2974). The
            // node enrolls it through service/nodecert.php. The first key is
            // trusted. A different key waits here until an admin approves it.
            // Shown, never posted: only approvekeyPost() writes it.
            self::makeLabel(
                $labelClass,
                'reportKeyState',
                _('Report Key')
            ) => $this->_reportKeyHtml(),
            // Which key FOG expects from the SSH server of the node (ADR 0070).
            self::makeLabel(
                $labelClass,
                'sshHostKeyState',
                _('SSH Host Key')
            ) => $this->_sshHostKeyHtml(),
            self::makeLabel(
                $labelClass,
                'graphcolor',
                _('Graph Color')
                . '<br/>('
                . _('On Dashboard')
                . ')'
            ) => self::makeInput(
                'fog-jscolor form-control storagenodecolor-input',
                'graphcolor',
                'FFFFFF',
                'text',
                'graphcolor',
                $graphcolor,
                false,
                false,
                -1,
                -1,
                self::fogField('graphcolor')
            ),
            // Bandwidth/Network Limiting
            // Names both roles on purpose. This field drives the dashboard
            // bandwidth graph (status/bandwidth.php?dev=), and #908 made it
            // the multicast interface fallback when the routing table
            // cannot answer. Until then nothing read it, so it drifted --
            // the reference server had a NIC recorded that no longer
            // existed. A field whose purpose is stated is a field someone
            // maintains.
            self::makeLabel(
                $labelClass,
                'interface',
                _('Network Interface')
                . '<br/>('
                . _(
                    'bandwidth graph, and multicast when the interface '
                    . 'cannot be derived from the routing table'
                )
                . ')'
            ) => self::makeInput(
                'form-control storagenodeinterface-input',
                'interface',
                'eth0',
                'text',
                'interface',
                $interface,
                false,
                false,
                -1,
                -1,
                self::fogField('interface')
            ),
            self::makeLabel(
                $labelClass,
                'bandwidth',
                _('Replication Bandwidth')
                . '<br/>('
                . _('Kbps')
                . ')'
            ) => self::makeInput(
                'form-control storagenodebandwidth-input',
                'bandwidth',
                '0',
                'number',
                'bandwidth',
                $bandwidth,
                false,
                false,
                -1,
                -1,
                self::fogField('bandwidth')
            ),
            // The multicast manager holds a new session until this budget
            // has room (#2471). 0 uses the link speed the node reports.
            self::makeLabel(
                $labelClass,
                'imagingBudget',
                _('Imaging Bandwidth Budget (Mbit/s)')
                . '<br/>('
                . _(
                    '0 uses the link speed the node reports. Set a lower '
                    . 'value to leave room for other traffic.'
                )
                . ')'
            ) => self::makeInput(
                'form-control storagenodeimagingbudget-input',
                'imagingBudget',
                '0',
                'number',
                'imagingBudget',
                $imagingBudget,
                false,
                false,
                -1,
                -1,
                'min="0"'
                . self::fogField('imagingBudget')
            ),
            self::makeLabel(
                $labelClass,
                'bitrate',
                _('Multicast Bitrate')
            ) => self::makeInput(
                'form-control storagenodebitrate-input',
                'bitrate',
                '100m',
                'text',
                'bitrate',
                $bitrate,
                false,
                false,
                -1,
                -1,
                self::fogField('bitrate')
            ),
            self::makeLabel(
                $labelClass,
                'helloInterval',
                _('Re-Transmit Hello Interval')
            ) => self::makeInput(
                'form-control storagenodehellointerval-input',
                'helloInterval',
                '300',
                'number',
                'helloInterval',
                $helloInterval,
                false,
                false,
                -1,
                -1,
                self::fogField('helloInterval')
            ),
            // Node Path Locations
            self::makeLabel(
                $labelClass,
                'path',
                _('Storage Node Image Path')
            ) => self::makeInput(
                'form-control storagenodeimagepath-input',
                'path',
                '/images/',
                'text',
                'path',
                $path,
                true,
                false,
                -1,
                -1,
                self::fogField('path')
            ),
            self::makeLabel(
                $labelClass,
                'ftppath',
                _('Storage Node FTP Path')
            ) => self::makeInput(
                'form-control storagenodeftppath-input',
                'ftppath',
                '/images/',
                'text',
                'ftppath',
                $ftppath,
                true,
                false,
                -1,
                -1,
                self::fogField('ftppath')
            ),
            self::makeLabel(
                $labelClass,
                'snapinpath',
                _('Storage Node Snapin Path')
            ) => self::makeInput(
                'form-control storagenodeftppath-input',
                'snapinpath',
                '/opt/fog/snapins/',
                'text',
                'snapinpath',
                $snapinpath,
                '' !== (string)$this->obj->get('snapinpath'),
                false,
                -1,
                -1,
                self::fogField('snapinpath')
            ),
            self::makeLabel(
                $labelClass,
                'sslpath',
                _('Storage Node SSL Path')
            ) => self::makeInput(
                'form-control storagenodesslpath-input',
                'sslpath',
                '/opt/fog/pki/client/',
                'text',
                'sslpath',
                $sslpath,
                '' !== (string)$this->obj->get('sslpath'),
                false,
                -1,
                -1,
                self::fogField('sslpath')
            ),
            // The system account FOG signs in as ON the node. Named
            // "FTP User"/"FTP Password" until now, which described only half
            // of what it does: the replicators use it for FTP transfers, and
            // this page's own save-time reachability check uses it for an SSH
            // login. It is a service account on the node, not a FOG web user,
            // so it is named for what it is rather than for one protocol.
            //
            // user, pass and apikey declare their columns. pass and apikey
            // are write-only secrets (#2765): the input is empty, and a 409
            // names the field without a value (_editConflictEntry() strips
            // it). apikey is written to the model key `key`.
            self::makeLabel(
                $labelClass,
                'user',
                _('Node Service Account')
            ) => self::makeInput(
                'form-control storagenodeuser-input',
                'user',
                'fog',
                'text',
                'user',
                $user,
                true,
                false,
                -1,
                -1,
                self::fogField('user')
            ),
            self::makeLabel(
                $labelClass,
                'pass',
                _('Node Service Account Password')
            ) => '<div class="input-group">'
            // new-password stops a browser from filling the saved login in
            // here. makeInput() emits autocomplete="off"; it is swapped.
            . str_replace(
                'autocomplete="off"',
                'autocomplete="new-password"',
                self::makeInput(
                    'form-control storagenodepass-input',
                    'pass',
                    $passPlaceholder,
                    'password',
                    'pass',
                    '',
                    '' === (string)$this->obj->get('pass'),
                    false,
                    -1,
                    -1,
                    self::fogField('pass')
                    . ' data-stored-placeholder="'
                    . \Initiator::e($unchangedText) . '"'
                )
            )
            . '</div>'
            . '<div class="form-text">'
            . _(
                'The account on the node itself that FOG signs in as, over '
                . 'SSH to check the node is reachable and over FTP to move '
                . 'images and snapins. Created by the installer, normally '
                . '"fogproject". This is not a FOG web user.'
            )
            . '</div>',
            // Only needed when the peer is a full FOG server with its own
            // database. A true storage node reads the master's
            // globalSettings, so it already shares FOG_NODE_API_KEY and
            // this stays empty.
            //
            // A text input rather than a password one, deliberately: the
            // administrator types the value here and sets the same value as
            // the peer's own FOG_NODE_API_KEY, and a masked field cannot be
            // checked while typing. The stored value is never rendered
            // (#2765): an empty post keeps it. It is never emitted by the
            // API either -- 'key' is already in Route::$sensitiveAlwaysFields.
            self::makeLabel(
                $labelClass,
                'apikey',
                _('Node API Signing Key')
            ) => str_replace(
                'autocomplete="off"',
                'autocomplete="new-password"',
                self::makeInput(
                    'form-control storagenodeapikey-input',
                    'apikey',
                    $apikeyPlaceholder,
                    'text',
                    'apikey',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogField('key')
                )
            )
            // Remove node key mirrors IpxeManagement's Remove password: a
            // small outline button, type="button" so Enter in a field never
            // presses it, hidden once no key is stored. fog.storagenode.edit.js
            // saves the form with clearapikey set. `key` is in
            // StorageNode::FULL_ACCESS_FIELDS, so both buttons are hidden
            // without full access. Hidden, not left out: the script reads the
            // texts on this one.
            . '<div class="d-flex align-items-center gap-2 mt-1">'
            . self::makeButton(
                'clear-node-key',
                _('Remove node key'),
                'btn btn-sm btn-outline-danger'
                . (Authorization::can('*') ? '' : ' d-none'),
                'type="button"' . ($hasKey ? '' : ' style="display:none"')
                . ' data-stored-placeholder="'
                . \Initiator::e($unchangedText) . '"'
                . ' data-placeholder="'
                . \Initiator::e($keyEmptyText) . '"'
            )
            // Regenerate posts regeneratekey with the normal edit post
            // (fog.storagenode.edit.js), after the confirm modal below.
            . self::makeButton(
                'regenerate-node-key',
                _('Regenerate node key'),
                'btn btn-sm btn-outline-warning'
                . (Authorization::can('*') ? '' : ' d-none'),
                'type="button"'
            )
            . '</div>'
            . $this->_nodeKeyModals()
            . '<div class="form-text">'
            . _(
                'Only for a peer running its own FOG database. On that '
                . 'peer run bin/fog-node-key.php --set with this same '
                . 'value, or it cannot verify requests this server signs.'
            )
            . '</div>',
        ];

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger float-start'
        );

        self::$HookManager->processEvent(
            'STORAGENODE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'StorageNode' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('storagenode', $rendered, $buttons);
    }
    /**
     * Storage node general post update.
     *
     * @return void
     */
    public function storagenodeGeneralPost()
    {
        self::checkAuthAndCSRF();
        // Setup and filter our vars.
        $storagenode = trim(
            (string)filter_input(INPUT_POST, 'storagenode')
        );
        $ip = trim(
            (string)filter_input(INPUT_POST, 'ip')
        );
        $maxClients = (int)trim(
            (string)filter_input(INPUT_POST, 'maxClients')
        );
        $interface = trim(
            (string)filter_input(INPUT_POST, 'interface')
        );
        $user = trim(
            (string)filter_input(INPUT_POST, 'user')
        );
        // Write-only (#2765): an empty field keeps the stored password. The
        // reachability check below signs in with the one that will be saved.
        $pass = trim(
            (string)filter_input(INPUT_POST, 'pass')
        );
        $passKept = '' === $pass;
        if ($passKept) {
            $pass = (string)$this->obj->get('pass');
        }
        // Read before any connection check: they use the posted ssh port.
        $sshPort = self::_postPort('sshport', _('SSH Port'));
        $ftpPort = self::_postPort('ftpport', _('FTP Port'));
        // The stored password never goes to a changed target: with the
        // field blank, a new address, user, SSH port or FTP port is refused
        // before any connection is made. Replication sends the password to
        // ip:ftpport, so a new FTP port is a new target too.
        // The rule lives in StorageNode, so the REST edit applies the same one.
        $refusal = $this->obj->targetChangeRefusal(
            $passKept,
            $ip,
            $user,
            $sshPort,
            $ftpPort
        );
        if (null !== $refusal) {
            throw new \Exception($refusal);
        }
        // Before the connection checks: a refusal needs no network.
        $imagingBudget = self::_postImagingBudget();
        $replicationIP = trim(
            (string)filter_input(INPUT_POST, 'replicationIP')
        );
        $posted = clone $this->obj;
        $posted
            ->set('ip', $ip)
            ->set('user', $user)
            ->set('pass', $pass)
            ->set('replicationIP', $replicationIP)
            ->assertAssignable();
        // For full access only: the message names the other node (#4688).
        // Without it, save() stores no new address: assertAssignable() refuses
        // it, or the posted baseline says that it did not change.
        $addressRefusal = Authorization::can('*')
            ? StorageNode::addressRefusal($ip, $this->obj->get('id'))
            : null;
        if (null !== $addressRefusal) {
            throw new \Exception($addressRefusal);
        }
        $replicationRefusal = $posted->replicationAddressRefusal();
        if (null !== $replicationRefusal) {
            throw new \Exception($replicationRefusal);
        }
        // An old page can post an old address that save() then skips. Without
        // full access, only the stored node is contacted.
        $stored = new StorageNode($this->obj->get('id'));
        $contact = Authorization::can('*')
            || [$ip, $user, $pass, $sshPort] == [
                $stored->get('ip'),
                $stored->get('user'),
                $stored->get('pass'),
                $stored->get('sshport')
            ];
        $warning = $contact
            ? self::_connectionWarning($ip, $user, $pass, $sshPort)
            : '';
        $bandwidth = trim(
            (string)filter_input(INPUT_POST, 'bandwidth')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $webroot = trim(
            (string)filter_input(INPUT_POST, 'webroot')
        );
        $isen = (int)isset($_POST['isEnabled']);
        $isgren = (int)isset($_POST['isGraphEnabled']);
        $isExternal = (int)(null !== filter_input(INPUT_POST, 'isExternal'));
        $isMaster = (int)isset($_POST['isMaster']);
        $serveHttps = (int)(null !== filter_input(INPUT_POST, 'serveHttps'));
        $pullHttps = (int)(null !== filter_input(INPUT_POST, 'pullHttps'));
        $acceptUpload = (int)(null !== filter_input(INPUT_POST, 'acceptUpload'));
        $replicationFallback = (int)(null !== filter_input(INPUT_POST, 'replicationFallback'));
        $graphcolor = trim(
            (string)filter_input(INPUT_POST, 'graphcolor')
        );
        $storagegroupID = (int)trim(
            (string)filter_input(INPUT_POST, 'storagegroupID')
        );
        if (!$storagegroupID) {
            $storagegroupID = self::minId(Route::getIds('storagegroup', false));
        }
        $path = trim(
            (string)filter_input(INPUT_POST, 'path')
        );
        $ftppath = trim(
            (string)filter_input(INPUT_POST, 'ftppath')
        );
        $snapinpath = trim(
            (string)filter_input(INPUT_POST, 'snapinpath')
        );
        $sslpath = trim(
            (string)filter_input(INPUT_POST, 'sslpath')
        );
        $bitrate = trim(
            (string)filter_input(INPUT_POST, 'bitrate')
        );
        $helloInterval = (int)trim(
            (string)filter_input(INPUT_POST, 'helloInterval')
        );
        // Write-only like pass: an empty field keeps the stored node key.
        // Remove node key posts clearapikey, which wins over a typed key
        // (as Ipxe's clearpassword does) and empties it on purpose.
        // Regenerate node key posts regeneratekey, which wins over both: the
        // server makes the key, so a typed one is ignored. The new key is
        // kept in $this->regeneratedKey for editPost() to reveal after the
        // save. It goes through no message and no hook.
        $apikey = trim((string)filter_input(INPUT_POST, 'apikey'));
        $this->keyAuditAction = '';
        $this->regeneratedKey = '';
        if (null !== filter_input(INPUT_POST, 'regeneratekey')) {
            // A new key over a key another admin changed since this page
            // loaded can never match what they set, so Take theirs would
            // loop. A plain 409, with no per-field entry. With no baseline
            // posted (an API client or an old page) there is nothing to
            // compare, so the regenerate goes through by design.
            if ($this->obj->keyMovedSinceBaseline()) {
                throw new EditConflict(
                    _(
                        'The node key changed since this page loaded. '
                        . 'Reload the page, then regenerate again if you '
                        . 'still need to.'
                    )
                );
            }
            $apikey = bin2hex(random_bytes(32));
            $this->regeneratedKey = $apikey;
            $this->keyAuditAction = 'regenerated';
        } elseif (null !== filter_input(INPUT_POST, 'clearapikey')) {
            $apikey = '';
            $this->keyAuditAction = 'cleared';
        } elseif ('' === $apikey) {
            $apikey = (string)$this->obj->get('key');
        } else {
            $this->keyAuditAction = 'set';
        }
        if (!$storagenode) {
            throw new \Exception(_('Storage Node Name is required'));
        }
        $exists = (new StorageNodeManager())
            ->exists($storagenode, $this->obj->get('id'));
        if ($storagenode != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A storage node already exists with this name!')
            );
        }
        if (is_numeric($bandwidth)) {
            if ($bandwidth < 0) {
                throw new \Exception(
                    _('Bandwidth should be numeric and greater than 0')
                );
            }
        } else {
            $bandwidth = '';
        }
        $this->obj
            ->set('name', $storagenode)
            ->set('description', $description)
            ->set('ip', $ip)
            ->set('webroot', $webroot)
            ->set('maxClients', $maxClients)
            ->set('isMaster', $isMaster)
            ->set('storagegroupID', $storagegroupID)
            ->set('path', $path)
            ->set('ftppath', $ftppath)
            ->set('snapinpath', $snapinpath)
            ->set('sslpath', $sslpath)
            ->set('bitrate', $bitrate)
            ->set('helloInterval', $helloInterval)
            ->set('interface', $interface)
            ->set('isGraphEnabled', $isgren)
            ->set('isExternal', $isExternal)
            ->set('serveHttps', $serveHttps)
            ->set('pullHttps', $pullHttps)
            ->set('acceptUpload', $acceptUpload)
            ->set('replicationIP', $replicationIP)
            ->set('replicationFallback', $replicationFallback)
            ->set('isEnabled', $isen)
            ->set('user', $user)
            ->set('pass', $pass)
            ->set('key', $apikey)
            ->set('bandwidth', $bandwidth)
            ->set('imagingBudget', $imagingBudget)
            ->set('sshport', $sshPort)
            ->set('ftpport', $ftpPort)
            ->set('graphcolor', $graphcolor);
        // A node that becomes an enabled master takes the flag from the others.
        $this->obj->replaceMaster();
        return $warning;
    }
    /**
     * Viewing the Storage Node's Version information.
     *
     * @return void
     */
    public function storagenodeVersion()
    {
        echo '<div class="card">';
        echo '<div class="card-body">';
        if (!$this->obj->get('online')) {
            echo \Initiator::e($this->obj->get('name'));
            echo ' ';
            echo _('is not currently online');
        } else {
            $url = self::nodeUrl(
                $this->obj->get('ip'),
                $this->obj->get('webroot'),
                'status/kernelvers.php'
            );
            // The JSON form: the node sends data, and this server draws it. The
            // node keeps the HTML form (ko=1) for a server that is older.
            $res = self::$FOGURLRequests->process($url);
            echo self::_nodeVersionHtml((string)array_shift($res));
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * The version and the boot files that a node reports, as HTML.
     *
     * The same table as fog.about.home.js draws. Each value is from another
     * machine, so each one is escaped.
     *
     * @param string $answer What status/kernelvers.php of the node answered.
     *
     * @return string
     */
    private static function _nodeVersionHtml(string $answer): string
    {
        $data = json_decode($answer, true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            return '<div class="alert alert-warning">'
                . _('Storage Node did not return boot file information')
                . '</div>';
        }
        $text = static function ($value): string {
            return is_scalar($value) ? (string)$value : '';
        };
        // A node on an older release sends node_vers alone.
        $label = $text($data['node_label'] ?? '') ?: $text($data['node_vers'] ?? '');
        $commit = $text($data['node_build']['commit'] ?? '');
        $date = $text($data['node_build']['date'] ?? '');
        $time = '' !== $date ? (string)strtotime($date . ' UTC') : '';
        $html = '<div class="card">'
            . '<div class="card-header">'
            . '<h4 class="card-title">' . _('Node Version') . '</h4>'
            . '</div>'
            . '<div class="card-body">'
            . (
                '' !== $commit ?
                VersionLabel::html($label, '', $commit, $time) :
                \Initiator::e($label)
            )
            . '</div>'
            . '</div>'
            . '<div class="card">'
            . '<div class="card-header">'
            . '<h4 class="card-title">' . _('Boot Files') . '</h4>'
            . '</div>'
            . '<div class="card-body">';
        if (!count($data['rows'])) {
            return $html
                . '<div class="alert alert-warning">'
                . _('No boot files found. Check FOG_TFTP_PXE_KERNEL_DIR.')
                . '</div></div></div>';
        }
        $rows = '';
        foreach ($data['rows'] as $row) {
            // An older node sends no mtime.
            $mtime = is_int($row['mtime'] ?? null) ? $row['mtime'] : null;
            $cell = static function (string $key) use ($row, $text): string {
                return \Initiator::e($text($row[$key] ?? ''));
            };
            $rows .= '<tr>'
                . '<td>' . $cell('name') . '</td>'
                // The name in the user's language: the node does not know it.
                . '<td>' . (
                    \Initiator::e(self::bootRoleLabels()[$text($row['role'] ?? '')] ?? '') ?:
                    ($cell('role_label') ?: $cell('role'))
                ) . '</td>'
                . '<td>' . (
                    $cell('version') ?:
                    '<span class="text-muted">' . _('not readable') . '</span>'
                ) . '</td>'
                . '<td>' . (
                    $cell('release') ?:
                    '<span class="text-muted">' . $cell('note') . '</span>'
                ) . '</td>'
                . '<td data-order="' . ($mtime ?? -1) . '">' . (
                    // In the time zone of the user.
                    null !== $mtime ?
                    \Initiator::e(self::formatTime('@' . $mtime, 'Y-m-d H:i:s')) :
                    $cell('installed')
                ) . '</td>'
                . '</tr>';
        }
        return $html . self::listTable(
            'storagenodeBootFilesTable',
            [_('File'), _('Role'), _('Version'), _('FOS Release'), _('Installed Date')],
            $rows
        ) . '</div></div>';
    }
    /**
     * The node's extra addresses (#2152).
     *
     * The node's own address (General tab) stays its primary address. An
     * address here lets a multicast session be sent in the other IP family,
     * and a client image over NFS from an address in its network (#4182).
     *
     * @return void
     */
    public function storagenodeAddresses()
    {
        // NodeAddress::assertMayChange() refuses the rest.
        $mayChange = Authorization::can('*');
        $this->headerData = [_('Address'), _('Family'), _('Interface')];
        $this->attributes = [[], [], []];
        echo '<div class="card"><div class="card-body">';
        // The script fills the table from getAddressList().
        $this->render(
            12,
            'storagenode-addresses-table',
            !$mayChange ? '' : self::makeButton(
                'storagenode-addresses-remove',
                _('Remove selected'),
                'btn btn-danger float-start',
                'type="button" disabled="disabled"'
            ) . self::makeButton(
                'storagenode-addresses-add',
                _('Add address'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            'display table table-bordered table-striped',
            false
        );
        echo '</div></div>';
        if ($mayChange) {
            echo $this->_addressAddModal() . self::_addressRemoveModal();
        }
    }
    /**
     * The modal of "Add address".
     *
     * @return string
     */
    private function _addressAddModal(): string
    {
        $labelClass = 'col-sm-3 col-form-label';
        // Every input here writes a nodeAddress row, not a column of the
        // node, so each opts out of the edit declaration (#2748).
        $body = self::makeFormTag(
            '',
            'storagenode-addresses-form',
            self::makeTabUpdateURL(
                'storagenode-addresses',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        )
            . '<input type="hidden" name="addressaction" value="add"' . self::fogNoField() . '/>'
            . '<p class="form-text">'
            . _(
                'More IP addresses of this node. The address on the General '
                . 'tab stays the primary address. A multicast task sent in '
                . 'IPv4 or IPv6 uses an address of that family from here when '
                . 'the primary address is of the other family.'
            )
            . ' ' . _(
                'FOG uses the address in the network of the client for image '
                . 'deploys and captures over NFS. Add the network under Network '
                . 'Management.'
            )
            . '</p>'
            . self::formFields(
                [
                    self::makeLabel(
                        $labelClass,
                        'nodeaddress',
                        _('Address')
                    ) => self::makeInput(
                        'form-control',
                        'address',
                        '2001:db8::10',
                        'text',
                        'nodeaddress',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        self::fogNoField()
                    ),
                    self::makeLabel(
                        $labelClass,
                        'nodeaddressinterface',
                        _('Interface')
                    ) => self::makeInput(
                        'form-control',
                        'interface',
                        _('Optional'),
                        'text',
                        'nodeaddressinterface',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        self::fogNoField()
                    ),
                ]
            )
            . '</form>';
        return self::_tabModal(
            'storagenode-address-add-modal',
            _('Add address'),
            $body,
            self::makeButton(
                'storagenode-address-add-send',
                _('Add'),
                'btn btn-primary float-end',
                'type="submit" form="storagenode-addresses-form"'
            )
        );
    }
    /**
     * The modal of "Remove selected" on the Addresses tab.
     *
     * @return string
     */
    private static function _addressRemoveModal(): string
    {
        return self::_tabModal(
            'storagenode-address-remove-modal',
            _('Remove addresses'),
            '<p class="mb-0">' . _('Remove the selected addresses from this node?') . '</p>',
            // $.confirmDelete() puts the number of rows in place of {0}.
            self::makeButton('storagenode-address-remove-confirm', _('Remove {0} selected'), 'btn btn-danger float-end', 'type="button"'),
            'danger'
        );
    }
    /**
     * Serves the node's extra addresses as one JSON list (#4200).
     *
     * The page dispatcher asks for storagenode.view and for the scope of the
     * node before it gets here.
     *
     * @return void
     */
    public function getAddressList()
    {
        $rows = Route::getIds(
            'nodeaddress',
            ['storagenodeID' => (int)$this->obj->get('id')],
            ['id', 'address', 'family', 'interface'],
            'AND',
            'id'
        ) ?: [];
        $data = [];
        foreach ((array)$rows as $row) {
            $row = (array)$row;
            $data[] = [
                'id' => (int)($row['id'] ?? 0),
                'address' => (string)($row['address'] ?? ''),
                'family' => 'IPv' . (int)($row['family'] ?? 0),
                'interface' => (string)($row['interface'] ?? '')
            ];
        }
        header('Content-type: application/json');
        static::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data])
        );
    }
    /**
     * Adds or removes the node's extra addresses (#2152).
     *
     * NodeAddress::save() refuses a hostname and an address the node
     * already has. A remove only reaches rows of this node.
     *
     * @return void
     */
    public function storagenodeAddressesPost()
    {
        $nodeID = (int)$this->obj->get('id');
        $action = filter_input(INPUT_POST, 'addressaction');
        if ('add' !== $action && 'remove' !== $action) {
            throw new \Exception(_('Unknown address action'));
        }
        if ('remove' === $action) {
            $ids = filter_input(
                INPUT_POST,
                'removeaddresses',
                FILTER_VALIDATE_INT,
                FILTER_REQUIRE_ARRAY
            );
            $ids = array_values(array_filter((array)$ids));
            if (count($ids) < 1) {
                throw new \Exception(_('No addresses are selected'));
            }
            Route::deletemass(
                'nodeaddress',
                [
                    'id' => $ids,
                    'storagenodeID' => $nodeID
                ]
            );
            return;
        }
        $address = trim((string)filter_input(INPUT_POST, 'address'));
        if ('' === $address) {
            throw new \Exception(_('An address is required'));
        }
        $NodeAddress = (new NodeAddress())
            ->set('storagenodeID', $nodeID)
            ->set('address', $address)
            ->set('interface', trim((string)filter_input(INPUT_POST, 'interface')))
            ->plainInsert();
        try {
            $addressSaved = $NodeAddress->save();
        } catch (DuplicateKey $e) {
            // The address was added after save()'s own check (#2928):
            // refuse it rather than overwrite that row's interface.
            throw new \Exception(_('This storage node already has that address'));
        }
        // A failed write, not a refusal: handleEditPost() answers 500 (#4640).
        if (!$addressSaved) {
            throw new ServerFault(_('Failed to add the address'));
        }
    }
    /**
     * Edit existing nodes.
     *
     * @return void
     */
    public function edit()
    {
        $this->notes = [
            _('Storage Node') => $this->obj->get('name'),
            _('Storage Group') => $this->obj->getStorageGroup()->get('name'),
            _('Role') => (
                $this->obj->get('isMaster') ?
                _('Master') :
                _('Member')
            ),
            _('Image Path') => $this->obj->get('path'),
            _('Max Clients') => (string)$this->obj->get('maxClients')
        ];
        // Every note here mirrors a General-tab control, so the card can track
        // the form instead of going stale until the next page load. Keys must
        // match $notes exactly.
        $this->noteSources = [
            _('Storage Node') => '#storagenode',
            _('Storage Group') => '#storagegroupID',
            _('Role') => [
                'sel' => '#isMaster',
                'on' => _('Master'),
                'off' => _('Member')
            ],
            _('Image Path') => '#path',
            _('Max Clients') => '#maxClients'
        ];
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'storagenode-general',
            'generator' => function () {
                $this->storagenodeGeneral();
            }
        ];

        // Addresses (#2152)
        $tabData[] = [
            'name' => _('Addresses'),
            'id' => 'storagenode-addresses',
            'generator' => function () {
                $this->storagenodeAddresses();
            }
        ];

        // Storage pools (#3995). StoragePools::listing() refuses the others. It
        // refuses a node that is opened to repair an empty setting too (#4571).
        $id = (int)$this->obj->get('id');
        if ($id > 0 && $this->obj->isValid() && Authorization::can('storagenode.view') && Authorization::objectInScope('storagenode', $id)) {
            $tabData[] = [
                'name' => _('Storage Pools'),
                'id' => 'storagenode-pools',
                'generator' => function () {
                    $this->_poolsTab();
                }
            ];
        }

        // Info
        $tabData[] = [
            'name' => _('Information'),
            'id' => 'storagenode-info',
            'generator' => function () {
                (new ServerInfo())->index();
            }
        ];

        // Versions
        $tabData[] = [
            'name' => _('Versions'),
            'id' => 'storagenode-version',
            'generator' => function () {
                $this->storagenodeVersion();
            }
        ];

        // Shares (#3818), only when the machine of this node reported one.
        // They are stored once for each machine, under its home record. A
        // user who may not see that record gets no tab.
        $home = NodeShares::homeOf((int)$this->obj->get('id'));
        if ($home > 0 && Authorization::objectInScope('storagenode', $home)) {
            $tabData[] = [
                'name' => _('Shares'),
                'id' => 'storagenode-shares',
                'generator' => function () use ($home) {
                    $this->_sharesTab($home);
                }
            ];
        }
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * The shares that root marked for the web page on this node (#3818).
     *
     * The rows come from the node, so every value of them is escaped.
     *
     * @param int $home The record that holds the shares of this machine.
     *
     * @return void
     */
    private function _sharesTab(int $home): void
    {
        echo '<div class="card"><div class="card-body">';
        if ($home !== (int)$this->obj->get('id')) {
            echo '<p>'
                . _('This storage node is on the same machine as another one. The shares of the machine are on the page of that one.')
                . '</p><a href="../management/index.php?node=storagenode&sub=edit&id=' . $home
                . '#storagenode-shares">' . \Initiator::e((new StorageNode($home))->get('name')) . '</a>'
                . '</div></div>';
            return;
        }
        $shares = NodeShares::rows($home);
        if (!Authorization::can('nodeshare.switch')) {
            $refusal = _('You do not have permission to turn these shares on or off.');
        } else {
            $refusal = [
                '' => '',
                NodeShares::OUT_OF_SCOPE => _('You cannot turn these shares on or off, because you do not have access to every storage node of this machine.'),
                NodeShares::CHANGED => _('This node changed since its last report. Wait for the next report.'),
                NodeShares::UNREADABLE => _('The database could not be read, so these shares cannot be turned on or off now. Load the page again.')
            ][NodeShares::refusal($home)[0]];
        }
        $maySwitch = '' === $refusal;
        echo '<p class="form-text">'
            . _('The shares that were marked for this page on the node, with fog-share and --web. The node does what you ask here at its next report, in about a minute.')
            . '</p>';
        if (count($shares) > 0 && max(array_column($shares, 'age')) >= NodeShares::STALE_SECONDS) {
            echo '<div class="alert alert-warning" role="alert">'
                . _('This node has sent no report for 10 minutes or more. This list can be out of date. Look at FOGScheduler and its log on the node.')
                . '</div>';
        }
        $headers = [_('Name'), _('Kind'), _('Access'), _('Folder'), _('Who'), _('State'), _('Last report')];
        $rows = '';
        foreach ($shares as $row) {
            $rows .= '<tr' . ($maySwitch ? self::dataAttributes([
                'share' => $row['name'],
                'rev' => $row['rev'],
                // A wish that waits counts, so the person can take it back.
                'now' => $row['wanted'] ?? $row['state']
            ]) : '') . '>'
                . '<td>' . \Initiator::e($row['name']) . '</td>'
                . '<td>' . \Initiator::e(strtoupper($row['kind'])) . '</td>'
                . '<td>' . ('writable' === $row['access'] ? _('Writable') : _('Read-only')) . '</td>'
                . '<td>' . \Initiator::e($row['path']) . '</td>'
                . '<td>' . self::_shareWho($row['who']) . '</td>'
                . '<td>' . self::_shareState($row) . '</td>'
                . '<td data-order="' . $row['reportedAt'] . '">' . \Initiator::e(
                    self::formatTime('@' . $row['reportedAt'], self::displayFormat('datetime'))
                ) . '</td>'
                . '</tr>';
        }
        echo self::listTable('storagenodeSharesTable', $headers, $rows, $maySwitch);
        echo $maySwitch ? self::_shareButtons() : '<p class="text-muted">' . $refusal . '</p>';
        echo '</div></div>';
    }
    /**
     * Who can open a share, as HTML.
     *
     * @param array $who users, guest and networks, as the node sent them.
     *
     * @return string
     */
    private static function _shareWho(array $who): string
    {
        $lines = [];
        if ($who['guest']) {
            $lines[] = _('Everybody, without a password');
        }
        if (count($who['users']) > 0) {
            $lines[] = sprintf(_('Users: %s'), implode(', ', $who['users']));
        }
        if (count($who['networks']) > 0) {
            $lines[] = sprintf(_('Networks: %s'), implode(', ', $who['networks']));
        }
        return implode('<br>', array_map(['Initiator', 'e'], $lines));
    }
    /**
     * The state of a share, as HTML: a wish that waits, or what the node
     * reported, and the last error.
     *
     * @param array $row A row of NodeShares::rows().
     *
     * @return string
     */
    private static function _shareState(array $row): string
    {
        if (null !== $row['wanted']) {
            return '<span class="badge text-bg-warning">' . _('Waiting for the node') . '</span><br>'
                . '<small>' . \Initiator::e(
                    sprintf(
                        'on' === $row['wanted']
                            ? _('Turn on, asked for by %1$s at %2$s')
                            : _('Turn off, asked for by %1$s at %2$s'),
                        $row['wantedBy'],
                        self::formatTime('@' . $row['wantedAt'], self::displayFormat('datetime'))
                    )
                ) . '</small>';
        }
        $states = [
            'on' => ['success', _('On')],
            'off' => ['secondary', _('Off')],
            'not active' => ['warning', _('Not active')],
            'still shared' => ['danger', _('Still shared')]
        ];
        list($color, $text) = $states[$row['state']] ?? ['secondary', \Initiator::e($row['state'])];
        return '<span class="badge text-bg-' . $color . '">' . $text . '</span>'
            . ('' === $row['message']
                ? ''
                : '<br><small class="text-danger">' . \Initiator::e($row['message']) . '</small>');
    }
    /**
     * The buttons for the selected shares. Turn off is amber, because it stops
     * a share that people use now.
     *
     * @return string
     */
    private static function _shareButtons(): string
    {
        $button = static function (string $want, string $text, string $done, string $color): string {
            return self::makeActionGroup([[
                'id' => 'storagenode-shares-' . $want,
                'text' => $text,
                'props' => 'disabled="disabled"' . self::dataAttributes([
                    'want' => $want,
                    'none' => _('The selected shares are set to that already.')
                ]) . self::runTexts($text, $done)
            ]], 'left', $color);
        };
        return self::actionBox(
            $button('off', _('Turn off'), _('Shares that the node is asked to turn off: %d'), 'warning')
            . $button('on', _('Turn on'), _('Shares that the node is asked to turn on: %d'), 'secondary')
        );
    }
    /**
     * Dispatch anchor for sub=switchshare. A GET never does the work.
     *
     * @return void
     */
    public function switchshare()
    {
        self::methodNotAllowed();
    }
    /**
     * Records that the user wants a marked share on or off (#3818).
     *
     * This server runs nothing. The root service of the node asks for the
     * wish, and acts on it only for a share that root marked there (ADR 0068).
     * The posted rev is the one that the page showed: a share that was changed
     * on the node since then answers 409.
     *
     * The sub takes nodeshare.switch (Authorization::SUB_OVERRIDES). Every
     * node record of the machine must be in the scope of the user, and they must
     * be the records of the last report, see NodeShares::refusal().
     *
     * @return void
     */
    public function switchsharePost()
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Share Change Fail');
        try {
            $id = (int)$this->obj->get('id');
            Authorization::assertPermission('nodeshare.switch');
            Authorization::assertPermission('storagenode.view');
            list($refusal, $machine) = NodeShares::refusal($id);
            if (!Authorization::objectInScope('storagenode', $id) || NodeShares::OUT_OF_SCOPE === $refusal) {
                Authorization::recordInlineDenied('nodeshare.switch', 'storagenode', $id);
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            if (NodeShares::UNREADABLE === $refusal) {
                throw new \Exception(
                    _('The database could not be read, so these shares cannot be turned on or off now. Load the page again.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            if (NodeShares::CHANGED === $refusal) {
                throw new \Exception(
                    _('This node changed since its last report. Wait for the next report.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $want = (string)self::rawRequestParam('want', '');
            if (!in_array($want, NodeShares::WANTS, true)) {
                throw new \Exception(_('A share can be turned on or off.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
            // One transaction: no wish without its audit row.
            self::$DB->transaction(function () use ($id, $want, $machine): void {
                $name = NodeShares::wish(
                    $id,
                    (string)self::rawRequestParam('share', ''),
                    (string)self::rawRequestParam('rev', ''),
                    $want,
                    (string)self::$FOGUser->get('name'),
                    $machine
                );
                if (null === $name) {
                    throw new \Exception(
                        _('This share was changed or removed on the node. Nothing was asked for. Load the page again.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                $audit = Audit::recordAside(
                    [
                        'type' => Audit::NODESHARE_SWITCH,
                        'subjectType' => 'storagenode',
                        'subjectID' => $id,
                        'subjectLabel' => (string)$this->obj->get('name'),
                        'permission' => 'nodeshare.switch',
                        'outcome' => Audit::ALLOWED,
                        'renderable' => 1,
                        'text' => sprintf('share %s: %s', $name, $want)
                    ]
                );
                if (!$audit) {
                    throw new \Exception(_('The audit log could not be written. Nothing was asked for.'));
                }
            });
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => 'on' === $want
                        ? _('The node is asked to turn the share on.')
                        : _('The node is asked to turn the share off.'),
                    'title' => _('Share Change Success')
                ]
            )
        );
    }
    /**
     * The storage pools of this node (#3995).
     *
     * The rows are those of the database, with the state that was read last. The
     * script then asks poolstatePost() for the state of now, for a user who may
     * edit the node. This page has no rule of its own: see StoragePools.
     *
     * @return void
     */
    private function _poolsTab(): void
    {
        if ((int)$this->obj->get('isExternal')) {
            echo '<div class="card"><div class="card-body"><p class="mb-0">'
                . _('A NAS node keeps one image folder.')
                . '</p></div></div>'
                . self::_storesCard();
            return;
        }
        echo self::_poolsCard(
            StoragePools::listing((int)$this->obj->get('id')),
            (string)$this->obj->get('user')
        ) . self::_storesCard();
    }
    /**
     * The "Image stores" card and its modal (#4177). The script asks
     * storestatePost() for the rows when the tab opens: they are only true for
     * the moment that FOG reads the folders.
     *
     * @return string
     */
    private static function _storesCard(): string
    {
        $mayEdit = Authorization::can('storagenode.edit');
        $mayAll = Authorization::can('*');
        $html = '<div class="card" id="storagenode-stores-card" data-no-answer="' . \Initiator::e(_('The server gave no answer.'))
            . '" data-reading="' . \Initiator::e(_('FOG reads the folders now.')) . '">'
            . '<div class="card-header"><h4 class="card-title">' . _('Image stores') . '</h4></div>'
            . '<div class="card-body">';
        if (!$mayEdit) {
            return $html . '<p class="mb-0">'
                . _('Only a user who can edit this storage node sees the state of its image stores.')
                . '</p></div></div>';
        }
        return $html . '<p class="form-text">'
            . _('FOG gives each folder that holds images an ID. By this ID it sees that two storage nodes use one folder, and that a disk is not mounted.')
            . '</p>'
            . '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">'
            . self::makeButton('storagenode-stores-refresh', _('Refresh'), 'btn btn-secondary btn-sm', 'type="button"')
            . '<span class="text-muted" id="storagenode-stores-status" aria-live="polite"></span>'
            . '</div>'
            . self::listTable('storagenode-stores-table', [_('Folder'), _('State')], '', $mayAll)
            . ($mayAll ? self::actionBox(self::makeActionGroup([[
                'id' => 'storagenode-stores-new',
                'text' => _('Use as a new image store'),
                'props' => 'disabled="disabled"' . self::dataAttributes(['none' => _('The selected stores need no new ID.')])
            ]], 'left', 'warning')) : '')
            . '</div></div>'
            . ($mayAll ? self::_tabModal(
                'storagenode-store-modal',
                _('Use as a new image store'),
                '<p>' . _('FOG uses each of these folders as a new image store:') . '</p>'
                . '<ul class="text-break" id="storagenode-store-folders"></ul>'
                . '<div id="storagenode-store-same"><p>'
                . _('These selected folders need no new ID, and FOG does not change them:')
                . '</p><ul class="text-break"></ul></div>'
                . '<p class="mb-0">'
                . _('Do this only when the disk of each folder is new, or when it was replaced. If a share is only not mounted now, FOG would take the empty folder for the image store, and a delete could remove images that another storage node still needs. Is the right disk mounted now for each folder?')
                . '</p>',
                self::makeButton(
                    'storagenode-store-renew',
                    _('Use as a new image store'),
                    'btn btn-warning float-end',
                    'type="button"' . self::runTexts(_('Use as a new image store'), _('New image stores: %d'))
                ),
                'warning'
            ) : '');
    }
    /**
     * The rows of the "Image stores" card: HTML, and each value in it is
     * escaped. For a user with the button, each row carries the state that they
     * see, and storenewPost() refuses when it is another one by then.
     *
     * @param array[] $stores As StoreStates::listing() gives them.
     *
     * @return string
     */
    private static function _storeRows(array $stores): string
    {
        $mayAll = Authorization::can('*');
        $rows = '';
        foreach ($stores as $store) {
            $rows .= '<tr' . ($mayAll ? self::dataAttributes([
                'folder' => $store['folder'],
                'record' => $store['record'],
                'live' => $store['live'],
                'state' => $store['label'],
                'can-renew' => (int)$store['canRenew']
            ]) : '') . '><td class="text-break">' . \Initiator::e($store['folder']) . '</td><td>'
                . '<span class="badge text-bg-' . $store['color'] . '">' . $store['label'] . '</span>';
            foreach ($store['texts'] as $text) {
                $rows .= '<br><small class="text-break">' . \Initiator::e($text) . '</small>';
            }
            $rows .= '</td></tr>';
        }
        return $rows;
    }
    /**
     * The two cards of the Storage Pools tab and its modals.
     *
     * @param array  $pools   The rows of StoragePools::listing().
     * @param string $account The storage account of the node.
     *
     * @return string
     */
    private static function _poolsCard(array $pools, string $account): string
    {
        $mayAll = Authorization::can('*');
        $mayEdit = Authorization::can('storagenode.edit');
        // In a script element and with JSON_HEX_*: Initiator::e() on JSON would
        // keep an &lt; of a cell, and the browser would read it as a tag.
        $view = json_encode(
            self::_poolsView($pools, $account, $mayEdit),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $html = '<div class="card" id="storagenode-pools-card" data-may-edit="' . (int)$mayEdit
            . '" data-may-all="' . (int)$mayAll
            . '" data-no-record-hint="' . \Initiator::e(_('This folder is the image path of the node. Change it on the General tab.'))
            . '" data-no-answer="' . \Initiator::e(_('The server gave no answer.')) . '">'
            . '<div class="card-header"><h4 class="card-title">' . _('Storage pools') . '</h4></div>'
            . '<div class="card-body">'
            . '<p class="form-text">'
            . _('The folders of this node that hold images. A new image goes to the default pool.')
            . '</p>'
            . '<div class="d-flex flex-wrap align-items-center gap-2 mb-2">'
            . ($mayEdit ? self::makeButton(
                'storagenode-pools-refresh',
                _('Refresh'),
                'btn btn-secondary btn-sm',
                'type="button"'
            ) : '')
            . '<span class="text-muted" id="storagenode-pools-at" aria-live="polite"></span>'
            . '</div>'
            . '<table class="table table-bordered table-striped" id="storagenode-pools-table"><thead><tr>'
            . '<th>' . _('Path') . '</th>'
            . '<th>' . _('State') . '</th>'
            . '<th>' . _('Space') . '</th>'
            . '<th>' . _('Images') . '</th>'
            . '<th>' . _('Minimum free space') . '</th>'
            . '<th>' . _('Default') . '</th>'
            . '</tr></thead><tbody></tbody></table>'
            . self::actionBox(($mayAll ? self::makeButton(
                'storagenode-pools-remove',
                _('Remove selected'),
                'btn btn-danger float-start',
                'type="button" disabled="disabled"'
            ) : '') . ($mayEdit ? self::makeButton(
                'storagenode-pools-edit',
                _('Edit selected'),
                'btn btn-secondary float-start',
                'type="button" disabled="disabled" data-hint="' . \Initiator::e(_('Select one row')) . '"'
            ) : '') . ($mayAll ? self::makeButton(
                'storagenode-pools-add',
                _('Add storage pool'),
                'btn btn-primary float-end',
                'type="button"'
            ) : ''))
            . '</div></div>'
            . '<div class="card" id="storagenode-pools-node">'
            . '<div class="card-header"><h4 class="card-title">' . _('Commands to run on the node') . '</h4></div>'
            . '<div class="card-body">'
            . '<p>' . _('Run these commands on the node, as root. FOG never runs them from this page.') . '</p>'
            . '<ol><li><p>'
            . sprintf(
                _('Mount the disk and put it in /etc/fstab first. Then make the folders of the pool, and give them to the storage account %s:'),
                '<strong>' . \Initiator::e($account) . '</strong>'
            )
            . '</p><div id="storagenode-pools-commands"></div></li>'
            . '<li><p>'
            . _('Run the FOG installer again on this node, in the bin folder of the FOG source. It writes the NFS exports, the .mntcheck files and the web server entry:')
            . '</p>' . self::_poolCommandHtml('sudo ./installfog.sh') . '</li></ol>'
            . '<p class="mb-0">'
            . _('When the installer does not manage the NFS exports of this node, add the two export lines by hand: one for the folder, and one for its dev folder.')
            . '</p></div></div>'
            . '<script type="application/json" id="storagenode-pools-view">' . $view . '</script>';
        return $html
            . ($mayEdit ? self::_poolEditModal() : '')
            . ($mayAll ? self::_poolAddModal() . self::_poolRemoveModal() : '');
    }
    /**
     * What the script draws: the first time from the page, then from the answer
     * of poolstatePost(). The cells are HTML, and each value in them is escaped.
     *
     * @param array  $pools   The rows of StoragePools::listing().
     * @param string $account The storage account of the node.
     * @param bool   $mayEdit Can the user change a pool?
     *
     * @return array{rows: array, at: string, commands: string, unknown: string}
     */
    private static function _poolsView(array $pools, string $account, bool $mayEdit): array
    {
        $first = [];
        $others = [];
        $commands = '';
        foreach ($pools as $pool) {
            if ($pool['default']) {
                $first[] = self::_poolRow($pool, $account, $mayEdit);
            } else {
                $others[] = self::_poolRow($pool, $account, $mayEdit);
            }
            if ('disabled' === $pool['state']['key']) {
                continue;
            }
            $command = self::_poolCommand($pool['path'], $account);
            $commands .= null !== $command
                ? self::_poolCommandHtml($command)
                : '<p>' . \Initiator::e(sprintf(
                    _('No command for %s: the installer does not accept the characters of this path or of the storage account.'),
                    $pool['path']
                )) . '</p>';
        }
        return [
            'rows' => array_merge($first, $others),
            'at' => self::_poolReadAt($pools[0]['state']['at'] ?? null),
            'commands' => $commands,
            'unknown' => self::_poolBadge('secondary', _('Unknown'), _('FOG could not read the state of this pool.'))
        ];
    }
    /**
     * One row of the table. `edit` has the plain values for the modals.
     *
     * @param array  $pool    A row of StoragePools::listing().
     * @param string $account The storage account of the node.
     * @param bool   $mayEdit Can the user change a pool?
     *
     * @return array<string, mixed>
     */
    private static function _poolRow(array $pool, string $account, bool $mayEdit): array
    {
        $state = $pool['state'];
        $small = '<br><small class="text-muted">%s</small>';
        $uuid = (string)$pool['filesystemUUID'];
        $generations = (int)$pool['generations'];
        $hasSpace = isset($state['used'], $state['free'], $state['total']);
        $row = [
            // Null for the own folder of the node with no record.
            'id' => $pool['id'],
            'key' => $state['key'],
            'path' => \Initiator::e($pool['path']) . ('' === $uuid ? '' : sprintf($small, \Initiator::e($uuid))),
            'state' => self::_poolState($pool, $account),
            'space' => !$hasSpace ? '' : sprintf(
                _('%1$s used, %2$s free, %3$s total'),
                self::formatByteSize($state['used']),
                self::formatByteSize($state['free']),
                self::formatByteSize($state['total'])
            ),
            'images' => (int)$pool['images'] . ($generations < 1 ? '' : sprintf(
                $small,
                sprintf(ngettext('%d generation', '%d generations', $generations), $generations)
            )),
            'minFree' => $pool['minFree'] < 1 ? _('None') : self::formatByteSize($pool['minFree']),
            'default' => $pool['default'] ? '<span class="badge text-bg-primary">' . _('Default') . '</span>' : '',
            // The script sorts by these: the HTML of a cell is no number.
            'freeBytes' => $hasSpace ? (int)$state['free'] : null,
            'imageCount' => (int)$pool['images'],
            'minFreeBytes' => max(0, (int)$pool['minFree'])
        ];
        if (!$mayEdit) {
            return $row;
        }
        $unit = $pool['minFree'] < self::POOL_UNITS['TB'] ? 'GB' : 'TB';
        return $row + [
            'edit' => [
                'path' => $pool['path'],
                'own' => $pool['own'],
                'enabled' => $pool['enabled'],
                'default' => $pool['default'],
                // The script posts it only when the user changes it, so the
                // rounding changes no minimum.
                'minFree' => $pool['minFree'] < 1 ? '' : (string)round($pool['minFree'] / self::POOL_UNITS[$unit], 3),
                'unit' => $unit
            ]
        ];
    }
    /**
     * The state of a pool, as HTML: a badge and what it means.
     *
     * @param array  $pool    A row of StoragePools::listing().
     * @param string $account The storage account of the node.
     *
     * @return string
     */
    private static function _poolState(array $pool, string $account): string
    {
        $state = $pool['state'];
        switch ($state['key']) {
            case 'ready':
                return self::_poolBadge('success', _('Ready'));
            case 'notmounted':
                return self::_poolBadge(
                    'danger',
                    _('Not mounted'),
                    _('The disk of this pool is not mounted. FOG does not write here. Mount it. If a computer still cannot open it then, restart the NFS server of the node.')
                );
            case 'notready':
                return self::_poolBadge('danger', _('Not ready'), ...self::_poolProblem($pool, $account));
            case 'notexported':
                return self::_poolBadge(
                    'warning',
                    _('Not exported'),
                    _('FOG did not find the NFS export of this pool, or a .mntcheck file in it. A capture to it, or a deploy from it over NFS, can fail. Run the FOG installer again on this node, as root.')
                );
            case 'belowminimum':
                return self::_poolBadge(
                    'warning',
                    _('Below the minimum'),
                    _('Deploys work. FOG refuses new captures and copies until there is more space.')
                );
            case 'disabled':
                return self::_poolBadge(
                    'secondary',
                    _('Disabled'),
                    _('No capture and no deploy uses this pool. The files stay.')
                );
            default:
                return self::_poolBadge(
                    'secondary',
                    _('Unknown'),
                    null === $state['at'] ? _('Not read yet.') : StoragePools::whyText((string)$state['why'])
                );
        }
    }
    /**
     * What is wrong with a pool that is not ready, and the command for it.
     *
     * @param array  $pool    A row of StoragePools::listing().
     * @param string $account The storage account of the node.
     *
     * @return array{0: string, 1: ?string} The command is null when no command
     *   helps, or when the path or the account cannot be in one.
     */
    private static function _poolProblem(array $pool, string $account): array
    {
        $command = self::_poolCommand($pool['path'], $account);
        $path = escapeshellarg(rtrim($pool['path'], '/'));
        switch ($pool['state']['problem']) {
            case 'link':
                return [
                    _('This folder is a symbolic link, or is under one. Remove this pool, and add the real path.'),
                    null === $command ? null : "readlink -f $path"
                ];
            case 'overlap':
                // StoragePaths::overlapsOf() names the two folders.
                return [(string)$pool['state']['detail'], null];
            case 'uuid':
                return [_('FOG has no filesystem UUID for this pool. Remove this pool, and add it again.'), null];
            case 'owner':
                return [sprintf(_('The storage account %s does not own this folder. Correct it as root on the node.'), $account), $command];
            case 'writable':
                return [
                    sprintf(
                        _('The storage account %s cannot write to this folder. Check that its disk is not mounted read-only, and correct it as root on the node.'),
                        $account
                    ),
                    null === $command ? null : "chmod u+rwx $path"
                ];
            default:
                return [
                    sprintf(
                        _('This folder has no dev folder that the storage account %s owns and can write to. Correct it as root on the node.'),
                        $account
                    ),
                    $command
                ];
        }
    }
    /**
     * A badge, a sentence and a command, as HTML.
     *
     * @param string      $color   As in text-bg-<color>.
     * @param string      $label   The text of the badge.
     * @param string      $text    The sentence, '' for none.
     * @param string|null $command The command, null for none.
     *
     * @return string
     */
    private static function _poolBadge(string $color, string $label, string $text = '', ?string $command = null): string
    {
        return '<span class="badge text-bg-' . $color . '">' . $label . '</span>'
            . ('' === $text ? '' : '<br><small>' . \Initiator::e($text) . '</small>')
            . (null === $command ? '' : self::codeBlock($command, true));
    }
    /**
     * The command that makes the folders of a pool, for root on the node.
     *
     * @param string $path    The folder.
     * @param string $account The storage account of the node.
     *
     * @return string|null Null for a path that the installer does not accept,
     *   or an account that is no plain account name.
     */
    private static function _poolCommand(string $path, string $account): ?string
    {
        $path = rtrim($path, '/');
        if (!StoragePaths::isPoolPath($path) || 1 !== preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]*\z/', $account)) {
            return null;
        }
        $dev = escapeshellarg("$path/dev");
        return "mkdir -p $dev && chown $account: " . escapeshellarg($path) . " $dev";
    }
    /**
     * A command to copy, as HTML.
     *
     * @param string $command The command.
     *
     * @return string
     */
    private static function _poolCommandHtml(string $command): string
    {
        // It wraps on the screen, and a copy stays one line.
        return self::codeBlock($command, true);
    }
    /**
     * When the states were read. The day is there too when it is not today.
     *
     * @param int|null $at The time, null when nothing was read.
     *
     * @return string
     */
    private static function _poolReadAt(?int $at): string
    {
        if (null === $at) {
            return '';
        }
        $isToday = self::formatTime("@$at", 'Y-m-d') === self::formatTime('now', 'Y-m-d');
        return sprintf(
            _('Read at %s'),
            self::formatTime("@$at", self::displayFormat($isToday ? 'time-short' : 'datetime-short'))
        );
    }
    /**
     * The number and the unit of a minimum of free space.
     *
     * @param string $prefix The start of the IDs and the names.
     *
     * @return string
     */
    private static function _poolMinFreeInput(string $prefix): string
    {
        $options = '';
        foreach (array_keys(self::POOL_UNITS) as $unit) {
            $options .= '<option value="' . $unit . '">' . $unit . '</option>';
        }
        // Not type="number": a browser gives '' for a text that is no number,
        // and '' is no minimum.
        return '<div class="input-group">'
            . self::makeInput(
                'form-control',
                $prefix . 'minfree',
                '',
                'text',
                $prefix . 'minfree',
                '',
                false,
                false,
                -1,
                -1,
                'inputmode="decimal"' . self::fogNoField()
            )
            . '<select class="form-select" id="' . $prefix . 'unit" name="' . $prefix . 'unit" aria-label="'
            . \Initiator::e(_('Unit')) . '"' . self::fogNoField() . '>' . $options . '</select>'
            . '</div><div class="form-text">'
            . _('With less free space than this, FOG refuses new captures and copies. Empty is no minimum. The units go in steps of 1024, so 50 GB here is 50 GiB in the table.')
            . '</div>';
    }
    /**
     * A checkbox with its label.
     *
     * @param string $id    The ID and the name.
     * @param string $label The label.
     *
     * @return string
     */
    private static function _poolCheckbox(string $id, string $label): string
    {
        return self::makeInput('form-check-input', $id, '', 'checkbox', $id, '1', false, false, -1, -1, self::fogNoField())
            . self::makeLabel('form-check-label', $id, $label);
    }
    /**
     * One modal of the Addresses or Storage Pools tab, with Cancel on the left.
     *
     * @param string $id      The ID of the modal.
     * @param string $title   The title.
     * @param string $body    The body, as HTML.
     * @param string $button  The button on the right, as HTML.
     * @param string $type    The type of makeModal(). It colors that button.
     *
     * @return string
     */
    private static function _tabModal(string $id, string $title, string $body, string $button, string $type = 'primary'): string
    {
        return self::makeModal(
            $id,
            '<h4 class="modal-title">' . $title . '</h4>',
            $body,
            self::makeButton('', _('Cancel'), 'btn btn-outline-secondary float-start', 'type="button" data-bs-dismiss="modal"')
            . $button,
            '',
            $type
        );
    }
    /**
     * The modal of "Add storage pool".
     *
     * @return string
     */
    private static function _poolAddModal(): string
    {
        $labelClass = 'col-sm-3 col-form-label';
        $facts = '';
        foreach (['type' => _('Filesystem'), 'mount' => _('Mount folder'), 'size' => _('Size')] as $key => $label) {
            $facts .= '<dt>' . $label . '</dt><dd class="text-break" data-fact="' . $key . '"></dd>';
        }
        return self::_tabModal(
            'storagenode-pool-add-modal',
            _('Add storage pool'),
            self::formFields([
                self::makeLabel($labelClass, 'poolpath', _('Folder')) => '<div class="input-group">' . self::makeInput(
                    'form-control',
                    'poolpath',
                    '/data/images',
                    'text',
                    'poolpath',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                ) . self::makeButton('storagenode-pool-check', _('Check'), 'btn btn-secondary', 'type="button"')
                    . '</div><div class="form-text">'
                    . _('The full path of a folder on this node. Check it first, then add it.')
                    . '</div>',
                self::makeLabel($labelClass, 'pooladdminfree', _('Minimum free space')) => self::_poolMinFreeInput('pooladd')
            ])
            . '<div aria-live="polite">'
            . '<dl class="mb-0 d-none" id="storagenode-pool-facts">' . $facts . '</dl>'
            . '<p class="d-none" id="storagenode-pool-passed">' . _('FOG can use this folder.') . '</p>'
            . '<ul class="text-danger text-break" id="storagenode-pool-problems"></ul>'
            . '<div class="d-none" id="storagenode-pool-command"><p>'
            . _('Use a new or empty folder: the command changes its owner. Mount the disk first. Then run this command on the node, as root, and check the folder again. FOG never runs it from this page.')
            . '</p>' . self::_poolCommandHtml('') . '</div>'
            . '</div>'
            . '<div class="form-check d-none" id="storagenode-pool-shared">'
            . self::_poolCheckbox('poolshared', _('Use a folder on this disk'))
            . '</div>',
            self::makeButton('storagenode-pool-add', _('Add'), 'btn btn-primary float-end', 'type="button" disabled="disabled"')
        );
    }
    /**
     * The modal of "Edit selected".
     *
     * @return string
     */
    private static function _poolEditModal(): string
    {
        return self::_tabModal(
            'storagenode-pool-edit-modal',
            _('Edit storage pool'),
            '<p class="text-break"><strong id="storagenode-pool-path"></strong></p>'
            . self::formFields([
                self::makeLabel('col-sm-3 col-form-label', 'pooleditminfree', _('Minimum free space')) => self::_poolMinFreeInput('pooledit')
            ])
            . '<div class="form-check">' . self::_poolCheckbox('poolenabled', _('Enabled')) . '</div>'
            // The script hides it for the own folder of the node: that one stays
            // exported in any case.
            . '<div id="storagenode-pool-export-note"><p class="alert alert-warning"'
            . self::fieldWhen(['poolenabled' => ['unchecked']]) . '>'
            . _('The folder stays exported over NFS until you run the FOG installer again on this node. Do that before you unmount the disk.')
            . '</p></div>'
            . '<div class="form-check">' . self::_poolCheckbox('pooldefault', _('Make this the default pool')) . '</div>'
            . '<div class="form-text">' . _('New images go here. Images that exist stay where they are.') . '</div>',
            self::makeButton('storagenode-pool-save', _('Update'), 'btn btn-primary float-end', 'type="button"')
        );
    }
    /**
     * The modal of "Remove selected".
     *
     * @return string
     */
    private static function _poolRemoveModal(): string
    {
        return self::_tabModal(
            'storagenode-pool-remove-modal',
            _('Remove storage pools'),
            '<p>'
            . _('FOG stops using this folder and deletes the uploads of captures that were cut off. The other files on the disk stay. The folder stays exported over NFS until you run the FOG installer again on this node. Do that before you unmount the disk.')
            . '</p><ul class="text-break mb-0" id="storagenode-pool-remove-list" aria-live="polite"></ul>',
            self::makeButton('storagenode-pool-remove', _('Remove'), 'btn btn-danger float-end', 'type="button"'),
            'danger'
        );
    }
    /**
     * Dispatch anchor for sub=poolstate. A GET never does the work.
     *
     * @return void
     */
    public function poolstate()
    {
        self::methodNotAllowed();
    }
    /**
     * Reads the state of the storage pools on the node, at most once a minute,
     * and answers with the rows of the tab (#3995).
     *
     * It takes the ID of the node only. A path in the request is not read.
     *
     * @return void
     */
    public function poolstatePost()
    {
        $this->_poolSub(_('Storage Pool Read Fail'), true, function (int $id): array {
            return self::_poolsView(StoragePools::readStates($id), (string)$this->obj->get('user'), true);
        });
    }
    /**
     * Dispatch anchor for sub=poolcheck. A GET never does the work.
     *
     * @return void
     */
    public function poolcheck()
    {
        self::methodNotAllowed();
    }
    /**
     * Says what is wrong with a folder for a new storage pool. It saves nothing.
     *
     * The values are plain text, and the script writes them as text.
     *
     * @return void
     */
    public function poolcheckPost()
    {
        $this->_poolSub(_('Storage Pool Check Fail'), true, function (int $id): array {
            $path = self::_postedPoolPath();
            $looked = StoragePools::check($id, $path);
            $facts = $looked['facts'] ?? [];
            $uuid = (string)($facts['uuid'] ?? '');
            $isFolder = $looked['needsFolder'] && '' === $looked['inUse'];
            return [
                'problems' => array_merge(
                    array_column($looked['problems'], 'text'),
                    $looked['needsFolder'] && !$isFolder ? [$looked['inUse']] : []
                ),
                'needsShared' => $looked['needsShared'],
                // The shared disk is a problem in the list that the user can
                // confirm.
                'passed' => count($looked['problems']) === (int)$looked['needsShared'],
                // Never for a folder that cannot be a pool, such as /etc: a
                // person runs it as root.
                'command' => $isFolder ? (string)self::_poolCommand($path, (string)$this->obj->get('user')) : '',
                'type' => trim(($facts['type'] ?? '') . ('' === $uuid ? '' : " ($uuid)")),
                'mount' => $facts['target'] ?? '',
                'size' => isset($facts['total']) ? self::formatByteSize($facts['total']) : ''
            ];
        });
    }
    /**
     * Dispatch anchor for sub=pooladd. A GET never does the work.
     *
     * @return void
     */
    public function pooladd()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds a storage pool to the node.
     *
     * @return void
     */
    public function pooladdPost()
    {
        $this->_poolSub(_('Storage Pool Add Fail'), false, static function (int $id): array {
            StoragePools::add(
                $id,
                self::_postedPoolPath(),
                self::_postedMinFree(),
                '1' === self::rawRequestParam('poolshared')
            );
            return ['title' => _('Storage Pool Add Success'), 'msg' => _('Storage pool added.')];
        });
    }
    /**
     * Dispatch anchor for sub=pooledit. A GET never does the work.
     *
     * @return void
     */
    public function pooledit()
    {
        self::methodNotAllowed();
    }
    /**
     * Changes the minimum, the switch or the default of a storage pool. Only a
     * value that was posted is changed.
     *
     * @return void
     */
    public function pooleditPost()
    {
        $this->_poolSub(_('Storage Pool Update Fail'), false, static function (int $id): array {
            $changes = [];
            if (null !== self::rawRequestParam('minfree')) {
                $changes['minFree'] = self::_postedMinFree();
            }
            // Any other text goes on as it is, and edit() refuses it.
            foreach (['enabled', 'default'] as $key) {
                $value = self::rawRequestParam($key);
                if (null !== $value) {
                    $changes[$key] = ['0' => false, '1' => true][$value] ?? $value;
                }
            }
            $row = StoragePools::edit($id, (int)self::rawRequestParam('pool'), $changes);
            return array_filter([
                'title' => _('Storage Pool Update Success'),
                'msg' => _('Storage pool updated.'),
                'warning' => $row['notice']
            ]);
        });
    }
    /**
     * Dispatch anchor for sub=poolremove. A GET never does the work.
     *
     * @return void
     */
    public function poolremove()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes one storage pool. The files on the disk stay, except the uploads
     * of captures that were cut off.
     *
     * @return void
     */
    public function poolremovePost()
    {
        $this->_poolSub(_('Storage Pool Remove Fail'), false, static function (int $id): array {
            return array_filter([
                'title' => _('Storage Pool Remove Success'),
                'msg' => _('Storage pool removed.'),
                'warning' => StoragePools::remove($id, (int)self::rawRequestParam('pool'))
            ]);
        });
    }
    /**
     * Dispatch anchor for sub=storestate. A GET never does the work.
     *
     * @return void
     */
    public function storestate()
    {
        self::methodNotAllowed();
    }
    /**
     * Reads the image stores of the node, and answers with the rows of the
     * "Image stores" card (#4177). It takes the ID of the node only.
     *
     * @return void
     */
    public function storestatePost()
    {
        $this->_poolSub(_('Image Store Read Fail'), true, static function (int $id): array {
            return ['rows' => self::_storeRows(StoreStates::listing($id))];
        });
    }
    /**
     * Dispatch anchor for sub=storenew. A GET never does the work.
     *
     * @return void
     */
    public function storenew()
    {
        self::methodNotAllowed();
    }
    /**
     * Takes a folder of the node as a new image store (#4177).
     *
     * The sub takes storagenode.edit, and StoreStates::renew() takes full
     * access, like a change of the address: it can end the protection of files.
     * It is no API action, like accepthostkey: the safety is a person who knows
     * which disk is mounted.
     *
     * @return void
     */
    public function storenewPost()
    {
        // True: it waits before it reads the folder again.
        $this->_poolSub(_('Image Store Change Fail'), true, static function (int $id): array {
            StoreStates::renew(
                $id,
                (string)self::rawRequestParam('folder', ''),
                (string)self::rawRequestParam('record', ''),
                (string)self::rawRequestParam('live', '')
            );
            return ['title' => _('Image Store Change Success'), 'msg' => _('FOG uses this folder as a new image store now.')];
        });
    }
    /**
     * Runs one of the pool or store subs and answers with JSON.
     *
     * The sub takes storagenode.edit. StoragePools or StoreStates asks for the
     * permission of the call itself, and for the scope of the node.
     *
     * @param string   $failTitle The title of a refusal.
     * @param bool     $isRead    True for a call that waits for the node and
     *                            uses no session.
     * @param callable $work      Gets the ID of the node. Returns the answer.
     *
     * @return void
     */
    private function _poolSub(string $failTitle, bool $isRead, callable $work): void
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        // A node can answer late, and every other page of this user waits for a
        // session that is open.
        if ($isRead && PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        try {
            $body = $work((int)$this->obj->get('id'));
        } catch (\Exception $e) {
            self::sendFail($e, $failTitle);
        }
        static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode($body));
    }
    /**
     * The folder that was posted.
     *
     * @return string
     */
    private static function _postedPoolPath(): string
    {
        return trim((string)self::rawRequestParam('poolpath', ''));
    }
    /**
     * The minimum of free space that was posted, in bytes. Empty is 0.
     *
     * @throws \RuntimeException code 400
     *
     * @return int
     */
    private static function _postedMinFree(): int
    {
        $number = trim((string)self::rawRequestParam('minfree', ''));
        if ('' === $number) {
            return 0;
        }
        $unit = self::POOL_UNITS[(string)self::rawRequestParam('unit', '')] ?? null;
        $bytes = null !== $unit && 1 === preg_match('/\A\d{1,15}(?:\.\d{1,15})?\z/', $number)
            ? round((float)$number * $unit)
            : INF;
        // (float)PHP_INT_MAX is one more than the largest integer.
        if ($bytes >= (float)PHP_INT_MAX) {
            throw new \RuntimeException(
                _('Enter the minimum free space as a number, for example 50 or 1.5. The largest one is 8388607 TB.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return (int)$bytes;
    }
    /**
     * Actually store the edits.
     *
     * @return void
     */
    public function editPost()
    {
        // On handleEditPost() (#2693), so the edit baseline and the 409 for
        // a conflicting edit reach this page too. Hook names and messages
        // are the ones this method always used.
        $this->handleEditPost(
            'StorageNode',
            'STORAGENODE_EDIT',
            _('Storage Node updated!'),
            _('Storage Node Update Success'),
            _('Storage Node Update Fail'),
            function (&$serverFault) {
                global $tab;
                $warning = '';
                switch ($tab) {
                    case 'storagenode-general':
                        // Only the General tab returns a warning.
                        $warning = (string)$this->storagenodeGeneralPost();
                        break;
                    case 'storagenode-addresses':
                        $this->storagenodeAddressesPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Storage Node Update Failed'));
                }
                // Right after the save and before anything that can still
                // fail, so a later failure still leaves the audit row. A
                // non-202 answer never carries the staged key.
                if ('storagenode-general' === $tab) {
                    $this->_recordNodeKeyChange();
                }
                $warnings = array_filter([
                    $warning,
                    StorageNode::replacedMastersText($this->obj->getReplacedMasters())
                ]);
                if ($warnings) {
                    // Text, not HTML: see addPost() (#2870).
                    $warnings[] = _('Storage Node updated successfully');
                    $this->editPostWarning = implode("\n\n", $warnings);
                }
            },
            _('Storage Node Update Warning')
        );
    }

    /**
     * Dispatch anchor for sub=readpin. A GET never does the work.
     *
     * @return void
     */
    public function readpin()
    {
        self::methodNotAllowed();
    }

    /**
     * Reads the key the node serves now and answers with its pin.
     *
     * Saves nothing. The admin sees the pin, then confirms it with
     * confirmpinPost(), as Remote FOG Servers does (#2880).
     *
     * @return void
     */
    public function readpinPost()
    {
        // The dispatcher runs a named sub on a GET too, with no CSRF check.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $pin = $this->_livePin();
        } catch (\Exception $e) {
            self::sendFail($e, _('Pin Read Fail'));
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => _('Compare the pin with the node, then confirm it.'),
                    'title' => _('Pin Read Success'),
                    'pin' => $pin
                ]
            )
        );
    }

    /**
     * Dispatch anchor for sub=confirmpin. A GET never does the work.
     *
     * @return void
     */
    public function confirmpin()
    {
        self::methodNotAllowed();
    }

    /**
     * Saves the node's pin, only when the posted pin is the key it serves now.
     *
     * The key is read again here. A value from the browser is never saved
     * unless it equals that live key. A pin that is not a pin, or that
     * differs by a character (a trailing newline too), saves nothing.
     *
     * @return void
     */
    public function confirmpinPost()
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $live = $this->_livePin();
            $posted = (string)self::rawRequestParam('pin', '');
            if (!FosTlsPin::isPin($posted) || !hash_equals($live, $posted)) {
                throw new \Exception(
                    _('The pin does not match the key the node presents. Nothing was saved.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $this->obj->set('tlsPin', $live)->save();
            Audit::identify(
                'storagenode',
                (int)$this->obj->get('id'),
                (string)$this->obj->get('name')
            );
            Audit::markOutcome(Audit::ALLOWED, 'confirmed the pin');
        } catch (\Exception $e) {
            self::sendFail($e, _('Pin Confirm Fail'));
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => _('Pin confirmed.'),
                    'title' => _('Pin Confirm Success'),
                    'pin' => $live
                ]
            )
        );
    }

    /**
     * The Report Key row of the edit form: the state, the fingerprint of the
     * waiting key, and the Approve button (#2974, ADR 0059).
     *
     * The button shows only for a pending key, and it posts the fingerprint
     * shown, so a key that arrives after the page was drawn is not approved
     * by mistake. When the node has reported SSH host keys, only a user with
     * full access gets it: see approvekeyPost().
     *
     * @return string
     */
    private function _reportKeyHtml(): string
    {
        try {
            $key = NodeIdentity::stateOf((int)$this->obj->get('id'));
        } catch (\Throwable $e) {
            // A key table that cannot be read must not blank the whole tab.
            $key = ['state' => 'none', 'fingerprint' => '', 'pending' => '', 'hasHostKeys' => false];
        }
        $text = [
            'none' => _('Not enrolled'),
            'enrolled' => _('Enrolled'),
            'pending' => _('A different key is waiting for approval')
        ][$key['state']];
        return '<span id="reportKeyState" data-state="'
            . \Initiator::e($key['state']) . '">' . \Initiator::e($text) . '</span>'
            . '<div class="d-flex align-items-center gap-2 mt-1">'
            . '<code class="text-break' . ('pending' === $key['state'] ? '' : ' d-none')
            . '" id="reportKeyPending">' . \Initiator::e($key['pending']) . '</code>'
            . ('pending' === $key['state'] && $key['hasHostKeys'] && !Authorization::can('*')
                ? '<span>' . _('A user with full access can approve this key.') . '</span>'
                : self::makeButton(
                    'approve-report-key',
                    _('Approve pending key'),
                    'btn btn-primary' . ('pending' === $key['state'] ? '' : ' d-none'),
                    'type="button" data-fingerprint="' . \Initiator::e($key['pending'])
                    . '" data-enrolled="' . \Initiator::e(_('Enrolled')) . '"'
                ))
            . '</div>';
    }

    /**
     * Dispatch anchor for sub=approvekey. A GET never does the work.
     *
     * @return void
     */
    public function approvekey()
    {
        self::methodNotAllowed();
    }

    /**
     * Approves the report key that waits for this node, only when the posted
     * fingerprint is the one that waits now.
     *
     * The sub takes storagenode.edit on a POST (Authorization::_subToAction).
     * When the node has reported SSH host keys, the approval takes full access,
     * like accepthostkeyPost(): it empties these keys and deletes the saved ones
     * beside them. So it decides which server gets the storage password next.
     *
     * @return void
     */
    public function approvekeyPost()
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $posted = (string)self::rawRequestParam('fingerprint', '');
            $isApproved = NodeIdentity::isFingerprint($posted)
                && self::$DB->transaction(function () use ($posted): bool {
                    $id = (int)$this->obj->get('id');
                    // The lock keeps a report out until the approval is done.
                    if (SshKnownKeys::lockReports([$id])) {
                        Authorization::assertPermission(
                            '*',
                            _('Only a user with full access can approve this key, because the node reported its SSH host keys.')
                        );
                    }
                    return NodeIdentity::approvePending($id, $posted);
                });
            if (!$isApproved) {
                throw new \Exception(
                    _('No such key is waiting for approval. Nothing was changed.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            Audit::identify(
                'storagenode',
                (int)$this->obj->get('id'),
                (string)$this->obj->get('name')
            );
            Audit::markOutcome(Audit::ALLOWED, 'approved the report key ' . substr($posted, 0, 16));
        } catch (\Exception $e) {
            self::sendFail($e, _('Report Key Approve Fail'));
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => _('The report key is approved.'),
                    'title' => _('Report Key Approve Success')
                ]
            )
        );
    }

    /**
     * The SSH Host Key row of the edit form: where the key that FOG expects
     * comes from, the keys that it saved itself, with a Remove button for each
     * one beside reported keys, and each key that FOG refused or that a report
     * offered, with its Accept button (ADR 0070).
     *
     * @return string
     */
    private function _sshHostKeyHtml(): string
    {
        try {
            $key = SshKnownKeys::ofNode((int)$this->obj->get('id'));
        } catch (\Throwable $e) {
            // Like _reportKeyHtml(): the tab must not go blank.
            $key = ['state' => 'unknown', 'since' => 0, 'key' => '', 'accepted' => [], 'offers' => []];
        }
        $time = static function (int $at): string {
            return (string)self::formatTime('@' . $at, self::displayFormat('datetime'));
        };
        $text = [
            'reported' => _('Reported by the node'),
            'known' => sprintf(_('Remembered since %s'), $time($key['since'])),
            'none' => _('Not seen yet'),
            'unknown' => _('The saved SSH host keys cannot be read.')
        ][$key['state']];
        $html = '<span id="sshHostKeyState" data-state="' . $key['state'] . '">' . \Initiator::e($text) . '</span>'
            . ('' === $key['key'] ? '' : '<br><code class="text-break">' . \Initiator::e($key['key']) . '</code>');
        foreach ($key['accepted'] as $n => $accepted) {
            $html .= '<div class="clearfix mt-2">'
                . \Initiator::e(
                    '' === $accepted['node']
                    ? sprintf(_('Saved key for %s'), $accepted['address'])
                    : sprintf(_('Saved key on %1$s for %2$s'), $accepted['node'], $accepted['address'])
                )
                . '<br><code class="d-block text-break mb-1">' . \Initiator::e($accepted['key']) . '</code>'
                . ($accepted['removable'] && Authorization::can('*') ? self::makeButton(
                    'remove-ssh-host-key-' . $n . '-save',
                    _('Remove saved key'),
                    'btn btn-danger float-start remove-ssh-host-key',
                    'type="button" data-row="' . $accepted['id'] . '" data-key="' . \Initiator::e($accepted['key']) . '"'
                ) : '')
                . '</div>';
        }
        // The name that sshd gives the file of each key type.
        $files = [
            'ssh-ed25519' => 'ed25519',
            'ssh-rsa' => 'rsa',
            'ecdsa-sha2-nistp256' => 'ecdsa',
            'ecdsa-sha2-nistp384' => 'ecdsa',
            'ecdsa-sha2-nistp521' => 'ecdsa',
            'ssh-dss' => 'dsa',
        ];
        foreach ($key['offers'] as $n => $offer) {
            $html .= '<div class="alert alert-warning mt-1 mb-0 clearfix" role="alert"><p>'
                . \Initiator::e(sprintf(
                    _('FOG got a new SSH host key for %s. FOG does not sign in to a server with the new key before a user accepts it.'),
                    $offer['address']
                ))
                . '</p><dl>'
                . ('' === $offer['key'] ? '' : '<dt>' . _('Saved key') . '</dt><dd><code class="text-break">'
                . \Initiator::e($offer['key'] . ' (' . $offer['type'] . ')') . '</code><br>'
                . \Initiator::e($time($offer['since'])) . '</dd>')
                . '<dt>' . _('New key') . '</dt><dd><code class="text-break">'
                . \Initiator::e($offer['newKey'] . ' (' . $offer['newType'] . ')') . '</code><br>'
                . \Initiator::e($time($offer['newSince'])) . '</dd></dl><p>'
                . sprintf(
                    \Initiator::e(_('Run this command on the server itself: %s. Compare its output with the new key above. If they differ, or if nobody replaced or reset this server, do not accept the key: another machine may answer at this address.')),
                    // ssh-keygen shows SHA-256 when nobody asks for another hash.
                    '<code class="text-break">ssh-keygen ' . (0 === strpos($offer['newKey'], 'SHA1:') ? '-E sha1 ' : '')
                    . '-lf /etc/ssh/ssh_host_'
                    . \Initiator::e($files[$offer['newType']] ?? $offer['newType']) . '_key.pub</code>'
                ) . '</p>'
                // The key decides which server gets the storage password, as
                // the address does (StorageNode::FULL_ACCESS_FIELDS).
                . (Authorization::can('*') ? self::makeButton(
                    'accept-ssh-host-key-' . $n . '-save',
                    _('Accept new key'),
                    'btn btn-primary float-end accept-ssh-host-key',
                    'type="button" data-key="' . \Initiator::e($offer['newKey']) . '"'
                ) : '<p class="mb-0">' . _('A user with full access can accept the new key.') . '</p>')
                . '</div>';
        }
        return $html;
    }

    /**
     * Dispatch anchor for sub=accepthostkey. A GET never does the work.
     *
     * @return void
     */
    public function accepthostkey()
    {
        self::methodNotAllowed();
    }

    /**
     * Accepts the SSH host key that the page showed, in place of the
     * remembered one or beside the reported ones (ADR 0070).
     *
     * The sub takes storagenode.edit on a POST (Authorization::_subToAction),
     * and the accept itself takes full access, like a change of the address: it
     * decides which server gets the storage password. It is no API action, like
     * approvekey and confirmpin: the safety is a person who compares the key
     * with the server.
     *
     * @return void
     */
    public function accepthostkeyPost()
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            Authorization::assertPermission(
                '*',
                _('Only a user with full access can accept the SSH host key of a storage node.')
            );
            $posted = (string)self::rawRequestParam('key', '');
            $this->_changeHostKey(
                static function (int $id) use ($posted): ?string {
                    return SshKnownKeys::accept($id, $posted);
                },
                _('The server does not show this key any more, or the key was accepted already. Nothing was changed. Load the page again.')
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('SSH Host Key Accept Fail'));
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => _('FOG signs in to this server with the new key from now on.'),
                    'title' => _('SSH Host Key Accept Success')
                ]
            )
        );
    }

    /**
     * Dispatch anchor for sub=removehostkey. A GET never does the work.
     *
     * @return void
     */
    public function removehostkey()
    {
        self::methodNotAllowed();
    }

    /**
     * Removes a saved SSH host key that counts beside the reported keys
     * (ADR 0070). It has the gates of accepthostkeyPost(), and no API action.
     *
     * @return void
     */
    public function removehostkeyPost()
    {
        // See readpinPost(): a GET must not reach the handler.
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            Authorization::assertPermission(
                '*',
                _('Only a user with full access can remove the SSH host key of a storage node.')
            );
            $row = (int)self::rawRequestParam('row', '0');
            $posted = (string)self::rawRequestParam('key', '');
            $this->_changeHostKey(
                static function (int $id) use ($row, $posted): ?string {
                    return SshKnownKeys::remove($id, $row, $posted);
                },
                _('This key is not saved any more, or the keys that this node reported do not count at this address. Nothing was changed. Load the page again.')
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('SSH Host Key Remove Fail'));
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(
                [
                    'msg' => _('The saved key does not count at this address any more.'),
                    'title' => _('SSH Host Key Remove Success')
                ]
            )
        );
    }

    /**
     * Changes a saved SSH host key and writes the audit row, in one
     * transaction: no change without its audit row.
     *
     * @param callable $change   fn(int $id): ?string, the text for the audit
     *                           log, null when there was nothing to change
     * @param string   $conflict What the user reads then.
     *
     * @throws \Exception when nothing was changed
     *
     * @return void
     */
    private function _changeHostKey(callable $change, string $conflict): void
    {
        self::$DB->transaction(function () use ($change, $conflict): void {
            $id = (int)$this->obj->get('id');
            $text = $change($id);
            if (null === $text) {
                throw new \Exception($conflict, HTTPResponseCodes::HTTP_CONFLICT);
            }
            $audit = Audit::recordAside(
                [
                    'type' => 'storagenode.sshhostkey',
                    'subjectType' => 'storagenode',
                    'subjectID' => $id,
                    'subjectLabel' => (string)$this->obj->get('name'),
                    'permission' => '*',
                    'outcome' => Audit::ALLOWED,
                    'renderable' => 1,
                    'text' => $text
                ]
            );
            if (!$audit) {
                throw new \Exception(_('The audit log could not be written. Nothing was changed.'));
            }
        });
    }

    /**
     * The pin of the key a node serves now, read from the address
     * RemotePull::urlAllowed() resolved. A test replaces it.
     *
     * @param array $checked urlAllowed()'s answer: ip, port and host
     *
     * @return string the pin, or ''
     */
    protected static function currentPin(array $checked): string
    {
        return FosTlsPin::pinAt($checked);
    }

    /**
     * Whether a node address belongs to this server. A test replaces it.
     *
     * @param string $host The node address.
     *
     * @return bool
     */
    protected static function isThisServer(string $host): bool
    {
        return FosTlsPin::isLocalHost($host);
    }

    /**
     * The pin of the key this node serves now, which must be a pin.
     *
     * @throws \Exception 400 for this server, 502 when the key cannot be read.
     *
     * @return string the pin
     */
    private function _livePin(): string
    {
        $host = trim((string)$this->obj->get('ip'));
        if ('' === $host) {
            throw new \Exception(
                _('The TLS key of the node could not be read. Check the address and that the node answers on HTTPS.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        $url = 'https://' . self::urlHost($host) . '/';
        // The name, and the address the read connects to (it may be IPv6,
        // which the name check does not see).
        $checked = RemotePull::urlAllowed($url);
        if (static::isThisServer($host)
            || (null !== $checked && static::isThisServer((string)$checked['ip']))
        ) {
            throw new \Exception(
                _('This node is this server. The server does not pin itself this way.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // One name lookup: the read connects to the address checked above.
        $pin = null === $checked ? '' : static::currentPin($checked);
        if (!FosTlsPin::isPin($pin)) {
            throw new \Exception(
                _('The TLS key of the node could not be read. Check the address and that the node answers on HTTPS.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        return $pin;
    }

    /**
     * The two modals of the node key controls: one confirm, with a title,
     * a body and a button for each action (regenerate, remove, set, and
     * hostkey, which removes a saved SSH host key), and
     * the one that shows a regenerated key once. The JS shows the parts
     * that carry the action's data-action. Built like the delete confirm
     * (danger type, Cancel on the left).
     *
     * @return string
     */
    private function _nodeKeyModals()
    {
        // The command goes in <code> outside the msgids.
        $cmd = '<code>php bin/fog-node-key.php --set</code>';
        $newKeyBody = sprintf(
            \Initiator::e(
                _(
                    'This server signs requests to this node with the new '
                    . 'key, and stops accepting the old one, at once. A node '
                    . 'that shares this server\'s database follows on its '
                    . 'own. A standalone FOG server stops working with this '
                    . 'server in both directions until you run %s on it with '
                    . 'the new key; its services pick the change up within '
                    . '5 minutes.'
                )
            ),
            $cmd
        );
        $removeBody = sprintf(
            \Initiator::e(
                _(
                    'This server then signs requests to this node with the '
                    . 'server-wide key, at once. A node that shares this '
                    . 'server\'s database follows on its own. A standalone '
                    . 'FOG server stops working with this server in both '
                    . 'directions until you set its key to the server-wide '
                    . 'key with %s; its services pick the change up within '
                    . '5 minutes. Read the server-wide key on this server '
                    . 'with %s.'
                )
            ),
            $cmd,
            '<code>php bin/fog-node-key.php --show</code>'
        );
        $actions = [
            'regenerate' => [_('Regenerate the node key'), $newKeyBody],
            'remove' => [_('Remove the node key'), $removeBody],
            'set' => [_('Change the node key'), $newKeyBody],
            'hostkey' => [
                _('Remove saved key'),
                \Initiator::e(_('FOG then refuses a server that has only this key at this address. The keys that the node reported still count. If the server answers there again, you can accept its key again on this page.'))
            ]
        ];
        $header = '';
        $body = '';
        $confirms = '';
        foreach ($actions as $action => $parts) {
            $header .= '<h5 class="modal-title d-none" data-action="'
                . $action . '">' . $parts[0] . '</h5>';
            $body .= '<p class="d-none" data-action="' . $action . '">'
                . $parts[1] . '</p>';
            $confirms .= self::makeButton(
                'node-key-confirm-' . $action,
                $parts[0],
                'btn btn-outline-secondary float-end d-none',
                'type="button" data-action="' . $action . '"'
            );
        }

        return self::makeModal(
            'node-key-confirm-modal',
            $header,
            $body,
            self::makeButton(
                'node-key-confirm-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            ) . $confirms,
            '',
            'danger'
        ) . self::makeModal(
            'node-key-reveal-modal',
            '<h5 class="modal-title">' . _('New node key') . '</h5>',
            '<p>'
            . _('Copy the key now. It is shown once and never again.')
            . '</p><div id="node-key-reveal">' . self::codeBlock('', true) . '</div>',
            self::makeButton(
                'node-key-reveal-close',
                _('Close'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            ),
            '',
            'default'
        );
    }

    /**
     * After a successful save: one audit header when the node key was
     * written, and the regenerated key to the response's private slot.
     *
     * The header names the action and never the value. The redacted change
     * row comes from save(). The key goes to $editPostReveal, which is
     * merged into the body after the result hook, so a hook listener and
     * the message never hold it.
     *
     * @return void
     */
    private function _recordNodeKeyChange()
    {
        $action = $this->keyAuditAction;
        $key = $this->regeneratedKey;
        $this->keyAuditAction = '';
        $this->regeneratedKey = '';
        if ('' === $action
            || !isset($this->obj->editBaselineWritten()['fields']['key'])
        ) {
            return;
        }
        // Aside: this header is not the request's gate header, so the
        // change rows of later saves in the request stay with their own.
        Audit::recordAside(
            [
                'type' => 'storagenode.key',
                'subjectType' => 'storagenode',
                'subjectID' => (int)$this->obj->get('id'),
                'subjectLabel' => (string)$this->obj->get('name'),
                'permission' => 'storagenode.edit',
                'renderable' => 1,
                'text' => 'node key ' . $action
            ]
        );
        if ('regenerated' === $action && '' !== $key) {
            $this->editPostReveal = ['nodekey' => $key];
        }
    }

    /**
     * How many storage nodes the Overview's list shows for one search, and
     * how many images its table shows.
     *
     * @var int
     */
    const OVERVIEW_ROWS = 200;

    /**
     * Storage Nodes -> Overview: the nodes on the left, one node's summary on
     * the right. The shape of Storage Groups -> Overview.
     *
     * The page needs storagenode.view, as List All Storage Nodes does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with node N selected.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Storage Nodes Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        echo self::renderOverviewShell(
            [
                'slug' => 'storagenodes',
                'node' => 'storagenode',
                'listSub' => 'getOverviewStoragenodes',
                'itemsKey' => 'nodes',
                'badgeKey' => 'active',
                'selected' => $selected,
                'listTitle' => _('Storage Nodes'),
                'searchLabel' => _('Search storage nodes'),
                'emptyText' => _('Select a storage node to see its summary.'),
                'i18n' => [
                    'noItems' => _('No storage node matches.'),
                    'more' => _('Showing the first %d storage nodes. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this storage node.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every
        // selection. The list the Active Now and Queued counts open.
        echo self::overviewListModal(['host']);
    }

    /**
     * One storage node's summary, as an HTML fragment for the Overview page.
     *
     * The markup ships with empty placeholders. fog.storagenode.overview.js
     * fills it from getOverview() every 10 seconds. The line under the title
     * and the images table do not change in 10 seconds, so they are written
     * here, escaped, and not polled.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        $nodeID = (int)$this->obj->get('id');
        $groupID = (int)$this->obj->get('storagegroupID');
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'noActivity' => sprintf(
                _('No imaging run in the last %d days.'),
                self::OVERVIEW_CHART_DAYS
            ),
            'diskFree' => _('%s free of %s'),
            'unavailable' => _('Unavailable'),
            // The Dashboard's version route skips a node with its graph off.
            'notReported' => _('Not reported')
        ];
        $group = (string)(new StorageGroup($groupID))->get('name');
        echo '<h3 class="h5 mb-1">';
        echo '<a href="?node=storagenode&sub=edit&id=' . $nodeID . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        echo '<p class="text-muted mb-3">'
            . \Initiator::e(
                implode(
                    ' | ',
                    [
                        $group,
                        '1' === (string)$this->obj->get('isMaster')
                            ? _('Master') : _('Member'),
                        '1' === (string)$this->obj->get('isEnabled')
                            ? _('Enabled') : _('Disabled'),
                        (string)$this->obj->get('ip')
                    ]
                )
            )
            . '</p>';
        echo '<div id="storagenode-overview-card" data-storagenode-id="'
            . $nodeID . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        echo self::renderStatTiles(
            [
                [
                    'id' => 'storagenode-overview-tile-used',
                    'value' => '—',
                    'label' => _('Active Now')
                ],
                [
                    'id' => 'storagenode-overview-tile-queued',
                    'value' => '—',
                    'label' => _('Queued')
                ],
                [
                    'id' => 'storagenode-overview-tile-max',
                    'value' => '—',
                    'label' => _('Max Clients')
                ]
            ],
            4
        );
        // 2. Imaging runs over time, one bar per day stacked by kind.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . sprintf(
                _('Imaging Runs, Last %d Days'),
                self::OVERVIEW_CHART_DAYS
            )
            . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="storagenode-overview-chart" '
            . 'class="d-flex align-items-end" style="height:120px;"></div>';
        echo '<p class="small mb-0 mt-2" id="storagenode-overview-legend">'
            . '</p>';
        echo '<p class="form-text mb-0">'
            . _('Runs from before FOG recorded the storage node are not counted.')
            . '</p>';
        echo '</div>';
        echo '</div>';
        // 3. Disk use and version: asked of the node once, when the pane opens.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Disk and Version') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<dl class="row mb-0">';
        echo '<dt class="col-sm-3">' . _('Disk Use') . '</dt>';
        echo '<dd class="col-sm-9" id="storagenode-overview-disk">—</dd>';
        echo '<dt class="col-sm-3">' . _('FOG Version') . '</dt>';
        echo '<dd class="col-sm-9" id="storagenode-overview-version">—</dd>';
        echo '</dl>';
        echo '</div>';
        echo '</div>';
        // 4. The images on the node's storage group.
        $images = self::overviewImages($groupID, $nodeID);
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Images in the Storage Group')
            . '</h4>';
        // The archived generations this node keeps (#2331, S4), the same
        // line as the Storage Group Overview, with the store statistics
        // when the node has them (S6). A node with no archive row shows no
        // line.
        $archive = (new ImageArchiveManager())->nodeSummaries([$nodeID]);
        if (isset($archive[$nodeID])) {
            echo '<span class="float-end text-muted small" '
                . 'id="storagenode-overview-archive">'
                . \Initiator::e(ImageArchiveManager::summaryText($archive[$nodeID]))
                . '</span>';
        }
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="storagenode-overview-images" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach ([_('Image'), _('Size on Server'), _('Integrity')] as $heading) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($images['images'] as $image) {
            // A disabled image has no integrity state: a dash, no badge.
            $badge = '—';
            if (null !== $image['integrity']) {
                $badge = '<a href="?node=image&sub=edit&id=' . $image['id']
                    . '#image-integrity"><span class="badge text-bg-'
                    . \Initiator::e($image['integrity']['color']) . '">'
                    . \Initiator::e($image['integrity']['label'])
                    . '</span></a>';
            }
            echo '<tr><td><a href="?node=image&sub=edit&id=' . $image['id']
                . '">' . \Initiator::e($image['name']) . '</a></td><td>'
                . \Initiator::e($image['size']) . '</td><td>'
                // The badge links to the image's Integrity tab, which the
                // image edit page guards with image.view. The color is one of
                // the fixed ImageIntegrity::STATES values.
                . $badge . '</td></tr>';
        }
        if (!count($images['images'])) {
            echo '<tr><td colspan="3" class="text-muted">'
                . _('No image is assigned to this storage group.')
                . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($images['more']) {
            echo '<p class="form-text mb-0">'
                . \Initiator::e(
                    sprintf(
                        _('Showing the first %d images.'),
                        self::OVERVIEW_ROWS
                    )
                )
                . '</p>';
        }
        echo '</div>';
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p>';
        echo '</div>';
    }

    /**
     * The storage node list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewStoragenodes()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewNodes(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere(
                        'storagenode',
                        '`nfsGroupMembers`.`ngmID`'
                    )
                )
            )
        );
    }

    /**
     * The storage nodes, filtered by name.
     *
     * One query. The name carries the group, "node (group)", because the
     * shared list shows one name. The badge is the node's own used-slot
     * count, the number the Active Now tile shows. That count is one node
     * object per row, which the list can afford because it is not polled.
     *
     * @param string      $search    Text the node name must contain; '' for
     *                               all.
     * @param string|null $nodeWhere The storage node scope fragment, or null
     *                               for none. Core does not scope storage
     *                               nodes; a plugin may.
     *
     * @return array ['nodes' => [id, name, active], 'more' => bool]
     */
    public static function overviewNodes($search, $nodeWhere = null)
    {
        $sql = 'SELECT `nfsGroupMembers`.`ngmID` AS `id`, '
            . '`nfsGroupMembers`.`ngmMemberName` AS `name`, '
            . '`nfsGroups`.`ngName` AS `grp` '
            . 'FROM `nfsGroupMembers` LEFT OUTER JOIN `nfsGroups` ON '
            . '`nfsGroups`.`ngID` = `nfsGroupMembers`.`ngmGroupID` WHERE 1=1'
            . (null === $nodeWhere ? '' : ' AND (' . $nodeWhere . ')');
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `nfsGroupMembers`.`ngmMemberName` LIKE :search "
                . "ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `nfsGroupMembers`.`ngmMemberName` ASC LIMIT '
            . (self::OVERVIEW_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_ROWS) as $row) {
            $group = (string)($row['grp'] ?? '');
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name']
                    . ('' === $group ? '' : ' (' . $group . ')'),
                'active' => (int)(new StorageNode((int)$row['id']))
                    ->getUsedSlotCount()
            ];
        }
        return [
            'nodes' => $out,
            'more' => count($rows) > self::OVERVIEW_ROWS
        ];
    }

    /**
     * The images assigned to a storage group, with their size on the server.
     *
     * The group's, not the node's: FOG assigns an image to a group, and every
     * node of a group holds its images. The integrity state is this node's
     * own (#2429): the state label only, never a failure path or a message.
     *
     * @param int $groupID The storage group.
     * @param int $nodeID  The node whose verification rows are read.
     *
     * @return array ['images' => [id, name, size, integrity], 'more' => bool];
     *               integrity is null for a disabled image
     */
    public static function overviewImages($groupID, $nodeID)
    {
        $rows = self::$DB->query(
            'SELECT `images`.`imageID` AS `id`, `images`.`imageName` AS `name`, '
            . '`images`.`imageServerSize` AS `size`, '
            . '`images`.`imageGeneration` AS `imggen`, '
            . '`images`.`imageEnabled` AS `enabled`, '
            . '`imageVerifications`.`ivState` AS `state`, '
            . '`imageVerifications`.`ivGeneration` AS `gen`, '
            . '`imageVerifications`.`ivReadAt` AS `readat` '
            . 'FROM `imageGroupAssoc` '
            . 'JOIN `images` ON `images`.`imageID` = '
            . '`imageGroupAssoc`.`igaImageID` '
            . 'LEFT OUTER JOIN `imageVerifications` ON '
            . '`imageVerifications`.`ivImageID` = `images`.`imageID` '
            . 'AND `imageVerifications`.`ivNodeID` = :node '
            . 'WHERE `imageGroupAssoc`.`igaStorageGroupID` = :group '
            . 'ORDER BY `images`.`imageName` ASC LIMIT '
            . (self::OVERVIEW_ROWS + 1),
            [],
            [':group' => (int)$groupID, ':node' => (int)$nodeID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        // Once for the whole list: the validity cutoff, so a Verified copy
        // read too long ago shows Expired here as on the Integrity tab.
        $cutoff = ImageIntegrity::validCutoff();
        foreach (array_slice($rows, 0, self::OVERVIEW_ROWS) as $row) {
            // Same derived state as the image's Integrity tab. No row at all
            // (a null state) is Not Verified.
            $state = ImageIntegrity::deriveRow(
                $row,
                (int)($row['imggen'] ?? 0),
                $cutoff
            );
            // A disabled image is listed for its name and size, but no
            // service verifies it, so it has no state to show. The group
            // summary leaves it out for the same reason.
            $enabled = '1' === (string)($row['enabled'] ?? '1');
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'size' => self::formatByteSize($row['size']),
                'integrity' => $enabled ? [
                    'state' => $state,
                    'label' => ImageIntegrity::label($state),
                    'color' => ImageIntegrity::STATES[$state]
                ] : null
            ];
        }
        return [
            'images' => $out,
            'more' => count($rows) > self::OVERVIEW_ROWS
        ];
    }

    /**
     * The slots behind the Active Now or Queued tile, as JSON.
     *
     * The get prefix maps to storagenode.view. The rows name hosts, so the
     * user also needs host.view. A state that is not active or queued is a
     * 400.
     *
     * @return void
     */
    public function getOverviewTasks()
    {
        header('Content-type: application/json');
        $state = (string)self::requestParam('state', '');
        if (!in_array($state, ['active', 'queued'], true)) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Invalid request.')])
            );
        }
        if (Authorization::refuses('host.view')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to list hosts.')])
            );
        }
        // No such node: an empty list, as an invalid id gets everywhere.
        $rows = $this->obj->isValid()
            ? self::overviewSlotRows(
                $this->obj,
                $state,
                Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
            )
            : [];
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['data' => $rows])
        );
    }
    /**
     * One row per slot the node's Active Now or Queued tile counts.
     *
     * Mirrors StorageNode::_slotCount(): a unicast task of a type the node
     * uses (Multicast left out) takes one slot, and a multicast session takes
     * one slot, on the master of its group or on the site node it is pinned
     * to. A unicast row is the host and the task type, and links to the host.
     * A session row is the session's name and links nowhere.
     *
     * With a host scope fragment, a unicast task whose host is outside it,
     * or a hostless one, still takes its slot: it is one row named "A host
     * outside your sites" that links nowhere, so the list matches the tile.
     * A session the user may not see keeps its slot the same way (#3414).
     *
     * @param StorageNode $node  The node.
     * @param string      $state 'active' or 'queued'; anything else has none.
     * @param string|null $where The host scope fragment, or null for none.
     *
     * @return array[] id, name, href. href is 'host' for a host row, else ''.
     */
    public static function overviewSlotRows(StorageNode $node, $state, $where = null)
    {
        if ('active' === $state) {
            $states = StorageNode::getProgressState();
        } elseif ('queued' === $state) {
            $states = StorageNode::getQueuedStates();
        } else {
            return [];
        }
        $nodeID = (int)$node->get('id');
        $usedtasks = (array)$node->get('usedtasks');
        $multicast = array_intersect($usedtasks, TaskType::multicastIDs());
        $taskTypes = array_diff($usedtasks, $multicast);
        $out = [];
        if ($nodeID > 0 && count($taskTypes) > 0) {
            $tasks = StorageNode::slotTasks($states, $taskTypes, $nodeID);
            $hostIDs = [];
            $typeIDs = [];
            foreach ($tasks as $task) {
                $hostIDs[] = (int)$task['taskHostID'];
                $typeIDs[] = (int)$task['taskTypeID'];
            }
            $hostNames = [];
            $hostIDs = array_values(array_unique(array_filter($hostIDs)));
            if (count($hostIDs) > 0) {
                $rows = self::$DB->query(
                    'SELECT `hostID` AS `id`, `hostName` AS `name` FROM `hosts` '
                    . 'WHERE `hostID` IN (' . implode(',', $hostIDs) . ')'
                    . (null === $where ? '' : ' AND (' . $where . ')')
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                // PDODB answers no rows with false, and (array)false is [false].
                foreach (is_array($rows) ? $rows : [] as $row) {
                    $hostNames[(int)$row['id']] = (string)$row['name'];
                }
            }
            $typeNames = [];
            $typeIDs = array_values(array_unique($typeIDs));
            if (count($typeIDs) > 0) {
                $rows = self::$DB->query(
                    'SELECT `ttID` AS `id`, `ttName` AS `name` FROM `taskTypes` '
                    . 'WHERE `ttID` IN (' . implode(',', $typeIDs) . ')'
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                foreach (is_array($rows) ? $rows : [] as $row) {
                    $typeNames[(int)$row['id']] = (string)$row['name'];
                }
            }
            foreach ($tasks as $task) {
                $hostID = (int)$task['taskHostID'];
                // A host outside the user's scope still takes a slot, and the
                // tile counts it: keep the row so the list matches the tile,
                // but name no host and link nowhere.
                if (null !== $where && !isset($hostNames[$hostID])) {
                    $out[] = [
                        'id' => 0,
                        'name' => _('A host outside your sites'),
                        'href' => ''
                    ];
                    continue;
                }
                $typeName = $typeNames[(int)$task['taskTypeID']] ?? '';
                $name = isset($hostNames[$hostID]) ? $hostNames[$hostID] : '#' . (int)$task['taskID'];
                $out[] = [
                    'id' => $hostID,
                    'name' => '' === $typeName ? $name : $name . ' (' . $typeName . ')',
                    'href' => $hostID > 0 && isset($hostNames[$hostID]) ? 'host' : ''
                ];
            }
        }
        foreach (self::overviewSessionRows($node, $states, $multicast) as $row) {
            $out[] = $row;
        }
        return $out;
    }
    /**
     * The multicast sessions that take a slot on the node, one row each.
     *
     * The same test as the second half of StorageNode::_slotCount(): only
     * when a multicast type is used and the node is enabled; a session
     * pinned to a site node counts on that node, and any other on the master
     * of its storage group.
     *
     * @param StorageNode $node      The node.
     * @param int|array   $states    The task state id(s).
     * @param int[]       $multicast The node's used multicast types.
     *
     * @return array[] id, name, href ('')
     */
    private static function overviewSessionRows(StorageNode $node, $states, array $multicast)
    {
        if (count($multicast) < 1
            || '1' !== (string)$node->get('isEnabled')
        ) {
            return [];
        }
        $taskids = array_column(StorageNode::slotTasks($states, $multicast), 'taskID');
        $msids = array_unique(
            (array)Route::getIds(
                'multicastsessionassociation',
                ['taskID' => $taskids],
                'msID'
            )
        );
        if (count($msids) < 1) {
            return [];
        }
        $nodeID = (int)$node->get('id');
        $isMaster = '1' === (string)$node->get('isMaster');
        // The rule of the session list. A read that fails names no session.
        $where = MulticastSession::scopeWhere();
        $visible = null;
        if (null !== $where) {
            $rows = self::$DB->query(
                'SELECT `msID` FROM `multicastSessions` WHERE `msID` IN ('
                . implode(',', array_map('intval', $msids)) . ') AND ' . $where
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $visible = array_map('intval', array_column(is_array($rows) ? $rows : [], 'msID'));
        }
        $out = [];
        foreach ((array)Route::getIds(
            'multicastsession',
            ['id' => array_values($msids)],
            ['id', 'nodeID', 'storagegroupID', 'name']
        ) as $row) {
            $pinned = (int)($row['nodeID'] ?? 0);
            if ($pinned > 0) {
                $mine = $pinned === $nodeID;
            } else {
                $mine = $isMaster
                    && (int)$row['storagegroupID'] === (int)$node->get('storagegroupID');
            }
            if ($mine) {
                $named = null === $visible || in_array((int)$row['id'], $visible, true);
                $out[] = [
                    'id' => $named ? (int)$row['id'] : 0,
                    'name' => $named
                        ? (string)$row['name']
                        : _('A multicast session outside your sites'),
                    'href' => ''
                ];
            }
        }
        return $out;
    }
    /**
     * Sends the overview numbers as JSON.
     *
     * The get prefix maps to the view permission in Authorization.
     *
     * @return void
     */
    public function getOverview()
    {
        header('Content-type: application/json');
        // A request with no id gets no object-not-found redirect, and the
        // storage filter refuses id 0, so answer not found here.
        if (!$this->obj->isValid()) {
            // jsonSend() exits.
            $this->jsonSend(HTTPResponseCodes::HTTP_NOT_FOUND, json_encode([]));
        }
        $nodeID = (int)$this->obj->get('id');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'used' => (int)$this->obj->getUsedSlotCount(),
                    'queued' => (int)$this->obj->getQueuedSlotCount(),
                    'max' => (int)$this->obj->get('maxClients'),
                    // Only the hosts the user's sites reach: the runs.
                    'kinds' => self::overviewImagingKinds(
                        Authorization::scopedObjectWhere(
                            'host',
                            '`taskLog`.`logHostID`'
                        ),
                        null,
                        null,
                        ['node' => $nodeID]
                    )
                ]
            )
        );
    }
}
